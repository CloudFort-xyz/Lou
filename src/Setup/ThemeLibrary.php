<?php

declare(strict_types=1);

namespace Lou\Setup;

use Lou\App;
use Lou\Build\CustomCss;
use Lou\LouException;
use Lou\Support\Fs;

/**
 * Stored themes: the design (templates/, assets/ minus editor uploads) of every uploaded site zip, kept in
 * var/themes/<id>/site/ with a theme.json, so an admin can preview one or switch back to it later.
 *
 * The theme in use is never read from here: it stays in site/templates and site/assets, where the builder,
 * the editor and assistants work. Previewing builds the live content with a stored theme in place of the
 * live one (Previews source "theme:<id>"); switching copies the theme into a draft (DesignImport::themeToDraft)
 * so it goes live through Review like any other change. Nothing under var/ is web-accessible.
 */
final class ThemeLibrary
{
    private const ID = '/^\d{8}-\d{6}-[a-f0-9]{4}$/';

    public function __construct(private readonly App $app)
    {
    }

    public function dir(): string
    {
        return $this->app->varDir . '/themes';
    }

    /**
     * Unpack a site zip and keep its design. Returns the theme's id (an existing one if the design is the same).
     */
    public function addZip(string $zipFile, string $name, ?string $by): string
    {
        $scratch = $this->app->varDir . '/.theme-' . bin2hex(random_bytes(4));
        try {
            SiteArchive::extract($zipFile, "$scratch/site", $scratch);
            return $this->add("$scratch/site", $name, $by);
        } finally {
            Fs::removeDir($scratch);
        }
    }

    /**
     * Keep the design of a site folder. A design already in the library is not stored twice: that theme gets the
     * new name, date and uploader instead.
     */
    public function add(string $siteDir, string $name, ?string $by): string
    {
        $hashes = Deployer::designHashes($siteDir);
        if ($hashes === []) {
            throw new LouException('The zip has no templates or assets');
        }
        $fingerprint = self::fingerprint($hashes);
        // seq orders themes added within the same second
        $meta = ['name' => mb_substr(trim($name), 0, 100) ?: 'theme', 'at' => gmdate('c'), 'by' => $by, 'seq' => hrtime(true)];
        foreach ($this->all() as $t) {
            if ($t['fingerprint'] === $fingerprint) {
                Fs::writeJson($this->path($t['id']) . '/theme.json', $meta + $t);
                return $t['id'];
            }
        }
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $dir = $this->path($id);
        $bytes = 0;
        foreach (array_keys($hashes) as $rel) {
            Fs::ensureDir(dirname("$dir/site/$rel"));
            if (!copy("$siteDir/$rel", "$dir/site/$rel")) {
                throw new LouException("Cannot store $rel in the theme library");
            }
            $bytes += (int) filesize("$dir/site/$rel");
        }
        Fs::writeJson("$dir/theme.json", $meta + ['id' => $id, 'fingerprint' => $fingerprint, 'files' => count($hashes), 'bytes' => $bytes]);
        return $id;
    }

    /**
     * Every stored theme, newest first.
     * @return list<array{id: string, name: string, at: string, by: ?string, fingerprint: string, files: int, bytes: int}>
     */
    public function all(): array
    {
        $out = [];
        foreach (glob($this->dir() . '/*/theme.json') ?: [] as $f) {
            $t = Fs::readJson($f);
            if (preg_match(self::ID, (string) ($t['id'] ?? '')) && basename(dirname($f)) === $t['id']) {
                $out[] = $t;
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']) ?: ((int) ($b['seq'] ?? 0) <=> (int) ($a['seq'] ?? 0)));
        return $out;
    }

    public function get(string $id): array
    {
        if (!preg_match(self::ID, $id) || !is_file($this->path($id) . '/theme.json')) {
            throw new LouException('That theme is not in the library');
        }
        return Fs::readJson($this->path($id) . '/theme.json');
    }

    /** The theme's own site folder (templates/ and assets/ only). */
    public function siteDir(string $id): string
    {
        $this->get($id);
        return $this->path($id) . '/site';
    }

    public function delete(string $id): void
    {
        $this->get($id);
        Fs::removeDir($this->path($id));
    }

    /**
     * Write a theme as a zip that Admin → Theme accepts back, here or on another Lou site: site/templates/ and
     * site/assets/ (without editor uploads), plus the placeholder site/config.php and empty site/content/ that
     * the upload looks for to find the site folder. Nothing else of the site goes in: no pages, menu, settings,
     * database or secrets. The design in use also brings its custom CSS (site/custom.css). An upload only ever reads
     * templates/ and assets/ from it: custom CSS belongs to the site and is never replaced by a theme.
     * @param ?string $id a stored theme, or null for the design in use
     * @return int the number of theme files in the zip
     */
    public function writeZip(?string $id, string $out): int
    {
        $site = $id === null ? $this->app->siteDir : $this->siteDir($id);
        $files = array_keys(Deployer::designHashes($site));
        if ($files === []) {
            throw new LouException('The theme has no templates or assets');
        }
        $zip = new \ZipArchive();
        if ($zip->open($out, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new LouException('Cannot create the theme zip');
        }
        $zip->addFromString('site/config.php', self::ZIP_CONFIG);
        $zip->addEmptyDir('site/content');
        foreach ($files as $rel) {
            $zip->addFile("$site/$rel", "site/$rel");
        }
        // the design in use includes its custom CSS (Admin → Theme → Custom CSS), so the zip looks like the site
        if ($id === null && ($css = CustomCss::read($site)) !== '') {
            $zip->addFromString('site/' . CustomCss::FILE, $css);
        }
        if (!$zip->close()) {
            throw new LouException('Cannot write the theme zip');
        }
        return count($files);
    }

    private const ZIP_CONFIG = <<<'PHP'
        <?php

        // A theme zip downloaded from Lou (Admin → Theme). Upload it in Admin → Theme on any Lou site: only
        // templates/ and assets/ are used (custom.css, when there is one, is for reference: copy it into Admin → Theme →
        // Custom CSS or into the theme). This file and the empty content/ folder are placeholders, so the
        // upload finds the site folder; the site's own settings and pages are never part of a theme.
        return [];

        PHP;

    /** The stored theme that matches the design in use, if any. */
    public function activeId(): ?string
    {
        $live = self::fingerprint(Deployer::designHashes($this->app->siteDir));
        foreach ($this->all() as $t) {
            if ($t['fingerprint'] === $live) {
                return $t['id'];
            }
        }
        return null;
    }

    /** Keep the design in use, unless the library already has it. Returns its id. */
    public function keepActive(string $name, ?string $by): string
    {
        return $this->activeId() ?? $this->add($this->app->siteDir, $name, $by);
    }

    /**
     * A site folder with the live content and this theme's design in place of the live one, to build a preview
     * from. Remade on every call, so the preview always shows today's content.
     */
    public function composeSite(string $id): string
    {
        $theme = $this->siteDir($id);
        $out = $this->path($id) . '/preview-site';
        Fs::removeDir($out);
        $live = $this->app->siteDir;
        foreach (Fs::files($live) as $rel) {
            if (preg_match('#^(templates|assets)/#', $rel) && !self::kept($rel)) {
                continue;
            }
            Fs::ensureDir(dirname("$out/$rel"));
            copy("$live/$rel", "$out/$rel");
        }
        Fs::copyDir($theme, $out);
        return $out;
    }

    /** @param array<string, string> $hashes */
    private static function fingerprint(array $hashes): string
    {
        ksort($hashes);
        return sha1((string) json_encode($hashes));
    }

    private static function kept(string $rel): bool
    {
        foreach (Deployer::KEEP as $keep) {
            if (str_starts_with($rel, "$keep/")) {
                return true;
            }
        }
        return false;
    }

    private function path(string $id): string
    {
        return $this->dir() . '/' . $id;
    }
}
