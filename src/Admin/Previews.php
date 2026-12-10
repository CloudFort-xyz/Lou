<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\App;
use Lou\Build\BuildLock;
use Lou\Build\Builder;
use Lou\Content\Workspace;
use Lou\LouException;
use Lou\Setup\ThemeLibrary;
use Lou\Support\Fs;
use Lou\View;

/**
 * Preview builds as static files at secret URLs: /<endpoint_dir>/p/<token>/. They need no PHP to view, never get
 * indexed, and survive publishing. Each shows a source: a person's draft, staging, or site/. Kinds:
 *   - "editor":  a person's inline-editing preview of their draft (editor script injected), rotated daily
 *   - "share":   a read-only link to show the client, expires after N days, revocable
 *   - "live":    like share, but reloads by itself whenever its source changes (show the client edits as you make them)
 *   - "draft":   an assistant's preview of its draft (stable link)
 *   - "staging": the review preview of everything on staging (stable link)
 *   - "theme":   the live content with a stored theme (ThemeLibrary) in place of the live one (stable link)
 */
final class Previews
{
    private ?array $lastResult = null;

    public function __construct(private readonly App $app)
    {
    }

    public function baseDir(): string
    {
        return $this->app->outputDir() . $this->app->endpoint('p');
    }

    public static function urlPrefix(App $app, string $token): string
    {
        return $app->endpoint('p/' . $token);
    }

    /** @return array<string, array{kind: string, created: string, expires: int, by: ?string}> */
    public function all(): array
    {
        $f = $this->registry();
        return is_file($f) ? Fs::readJson($f) : [];
    }

    /** A person's inline-editing preview of their own draft (brought up to date with $rebuild). $owner: "user:bence". */
    public function editor(string $owner, bool $rebuild = false): string
    {
        $this->cleanup();
        foreach ($this->all() as $token => $p) {
            if ($p['kind'] === 'editor' && ($p['source'] ?? '') === "draft:$owner") {
                if (!is_dir($this->baseDir() . '/' . $token)) {
                    $this->build($token, $p);
                } elseif ($rebuild || !empty($p['stale'])) {
                    $this->refresh($token, $p);   // only what changed since its last build (a rebase, an edit elsewhere)
                }
                return $token;
            }
        }
        return $this->create('editor', "draft:$owner", 86400, $owner);
    }

    /**
     * $source: "site", "staging", "draft:<owner>" (that person's draft, or what they see if they have none) or
     * "theme:<id>" (a stored theme on the live content).
     */
    public function create(string $kind, string $source, int $ttl, ?string $by = null): string
    {
        $token = bin2hex(random_bytes(16));
        $entry = ['kind' => $kind, 'source' => $source, 'created' => gmdate('c'), 'expires' => time() + $ttl, 'by' => $by];
        $this->build($token, $entry);
        $all = $this->all();
        $all[$token] = $entry;
        Fs::writeJson($this->registry(), $all);
        return $token;
    }

    /**
     * (Re)build the one stable preview of a kind + source (e.g. the staging review preview, an assistant's draft).
     * @return array{token: string, result: array}
     */
    public function stable(string $kind, string $source, ?string $by = null, int $ttl = 7 * 86400): array
    {
        $this->cleanup();
        foreach ($this->all() as $token => $p) {
            if ($p['kind'] === $kind && ($p['source'] ?? '') === $source) {
                return ['token' => $token, 'result' => $this->build($token, $p)];
            }
        }
        $token = $this->create($kind, $source, $ttl, $by);
        return ['token' => $token, 'result' => $this->lastResult];
    }

    /**
     * Files just went onto staging (a draft submitted from the admin or by an assistant, a restored backup):
     * record who sent them and why, build the staging preview so the reviewer finds it ready, and rebuild the
     * other previews that show staging. Returns the staging preview, or null when there is none (see staging()).
     * @param list<string> $files
     * @return ?array{token: string, result: array}
     */
    public function submitted(string $by, string $summary, array $files, string $siteUrl, ?string $viewer = null): ?array
    {
        Workspace::staging($this->app)->addSubmission($by, $summary, $files);
        $p = $this->staging($siteUrl, $viewer);
        $this->rebuild(null, $p ? [$p['token']] : []);
        return $p;
    }

    /**
     * (Re)build the review preview of staging and remember it (link, page count, warnings, URL changes) for the
     * Review screen. Submitting builds it straight away, so the reviewer finds a ready preview. Returns null and
     * builds nothing when staging is empty, has problems (Review lists them) or fails to build.
     * @return ?array{token: string, result: array}
     */
    public function staging(string $siteUrl, ?string $by = null): ?array
    {
        $s = Workspace::staging($this->app);
        if (!$s->exists() || $s->validate()) {
            return null;
        }
        try {
            $p = $this->stable('staging', 'staging', $by);
        } catch (LouException) {
            return null; // "Build preview" on Review shows the error
        }
        $s->recordPreview(rtrim($siteUrl, '/') . self::urlPrefix($this->app, $p['token']) . '/', $p['result']);
        return $p;
    }

    /**
     * Rebuild the previews that show $source; null = all of them (after staging or site/ changed).
     * @param list<string> $skip tokens just built
     */
    public function rebuild(?string $source = null, array $skip = []): void
    {
        // previews are static files, so an expired link is only really gone once its folder is deleted: do it
        // here (every save, submit and publish comes through) and not only when someone opens the editor
        $this->cleanup();
        if ($source === null) {
            // all of them (a publish, a submit, a setting): each is a full build, so they are only marked here and
            // rebuilt after the response is sent (afterResponse), or when someone opens one in the editor
            $this->markStale($skip);
            return;
        }
        foreach ($this->all() as $token => $p) {
            if (in_array($token, $skip, true) || ($source !== null && ($p['source'] ?? 'site') !== $source)) {
                continue;
            }
            try {
                $this->refresh($token, $p);
            } catch (LouException) {
                // a broken draft must not break everyone else's previews; its owner sees the error when saving
            }
        }
    }

    public function rebuildAll(): void
    {
        $this->rebuild();
    }

    /**
     * Mark every preview (but $skip) out of date. Its files still show the content of its last build.
     * @param list<string> $skip tokens just built
     */
    public function markStale(array $skip = []): void
    {
        $all = $this->all();
        $changed = false;
        foreach ($all as $token => $p) {
            if (!in_array($token, $skip, true) && empty($p['stale'])) {
                $all[$token]['stale'] = true;
                $changed = true;
            }
        }
        if ($changed) {
            Fs::writeJson($this->registry(), $all);
        }
    }

    /** @return list<string> tokens of the previews waiting for a rebuild, oldest link first */
    public function stale(): array
    {
        return array_keys(array_filter($this->all(), fn (array $p): bool => !empty($p['stale'])));
    }

    /**
     * Rebuild out-of-date previews until $seconds have passed (at least one when there is any).
     * Returns how many are still waiting.
     */
    public function rebuildStale(float $seconds): int
    {
        $until = microtime(true) + $seconds;
        foreach ($this->stale() as $i => $token) {
            if ($i > 0 && microtime(true) >= $until) {
                break;
            }
            $p = $this->all()[$token] ?? null;   // read again: another request may have rebuilt or revoked it
            if ($p === null || empty($p['stale'])) {
                continue;
            }
            try {
                $this->build($token, $p);
            } catch (LouException) {
                $this->clearStale($token);   // a broken draft must not be retried on every request; saving it shows the error
            }
        }
        return count($this->stale());
    }

    /**
     * After the admin or the assistant bridge has answered: rebuild out-of-date previews. Where PHP can end the
     * response first (PHP-FPM, LiteSpeed), the person doesn't wait for them; elsewhere each request does one.
     */
    public static function afterResponse(App $app): void
    {
        $previews = new self($app);
        if ($previews->stale() === []) {
            return;
        }
        ignore_user_abort(true);
        $flushed = function_exists('fastcgi_finish_request') ? fastcgi_finish_request()
            : (function_exists('litespeed_finish_request') ? litespeed_finish_request() : false);
        $previews->rebuildStale($flushed ? 60.0 : 0.0);
    }

    private function clearStale(string $token): void
    {
        $all = $this->all();
        if (!empty($all[$token]['stale'])) {
            unset($all[$token]['stale']);
            Fs::writeJson($this->registry(), $all);
        }
    }

    public function revokeSource(string $source): void
    {
        foreach ($this->all() as $token => $p) {
            if (($p['source'] ?? '') === $source) {
                $this->revoke($token);
            }
        }
    }

    public function revoke(string $token): void
    {
        $all = $this->all();
        unset($all[$token]);
        Fs::writeJson($this->registry(), $all);
        if (preg_match('/^[a-f0-9]{32}$/', $token)) {
            Fs::removeDir($this->baseDir() . '/' . $token);
            @unlink($this->stateFile($token));
        }
    }

    public function cleanup(): void
    {
        foreach ($this->all() as $token => $p) {
            if ($p['expires'] < time()) {
                $this->revoke($token);
            }
        }
        // remove orphaned dirs (e.g. from a crashed build)
        foreach (glob($this->baseDir() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (!isset($this->all()[basename($dir)])) {
                Fs::removeDir($dir);
            }
        }
    }

    private function sourceApp(string $source): App
    {
        if ($source === 'staging') {
            return Workspace::staging($this->app)->app();
        }
        if (str_starts_with($source, 'draft:')) {
            return Workspace::draft($this->app, substr($source, 6))->app();
        }
        if (str_starts_with($source, 'theme:')) {
            return new App($this->app->root, (new ThemeLibrary($this->app))->composeSite(substr($source, 6)));
        }
        return $this->app;
    }

    private function build(string $token, array $entry): array
    {
        // hold the build lock from the start: a theme preview first puts its site folder together
        // (ThemeLibrary::composeSite), and a second request doing that while the first builds from it would delete
        // the folder under that build ("Failed opening required .../preview-site/templates/layout.php")
        return BuildLock::run($this->app, fn (): array => $this->buildLocked($token, $entry));
    }

    private function buildLocked(string $token, array $entry): array
    {
        $editor = $entry['kind'] === 'editor';
        $inject = $this->inject($token, $entry);
        $source = $this->sourceApp((string) ($entry['source'] ?? 'site'));
        $result = (new Builder($source))->build($editor ? View::MODE_EDIT : View::MODE_PREVIEW, $this->baseDir() . '/' . $token, self::urlPrefix($this->app, $token), $inject);
        if (!is_file($this->baseDir() . '/.htaccess')) {
            Fs::write($this->baseDir() . '/.htaccess', "Options -Indexes\n<IfModule mod_headers.c>\n    Header always set X-Robots-Tag \"noindex, nofollow\"\n</IfModule>\n");
        }
        Fs::write($this->baseDir() . "/$token/version.json", (string) json_encode(['v' => $result['id'] . '-' . bin2hex(random_bytes(4))]));
        if (str_starts_with((string) ($entry['source'] ?? ''), 'theme:')) {
            @unlink($this->stateFile($token));   // a theme preview is put together in a temp folder each time: always built whole
        } else {
            Fs::writeJson($this->stateFile($token), ['lou' => App::VERSION, 'files' => self::fileState($source->siteDir), 'deps' => $result['deps'] ?? [], 'hashes' => $result['hashes'] ?? [], 'search' => $result['search'] ?? []]);
        }
        $this->clearStale($token);
        return $this->lastResult = $result;
    }

    /**
     * Bring a preview up to date after its source changed: re-render only the pages the change touched
     * (Builder::partial()) when every changed file is page or entry content or an asset, else build it whole.
     * Returns the pages re-rendered ("<id>|<lang>") after a partial update, or null after a full build.
     * @return ?list<string>
     */
    public function refresh(string $token, array $entry): ?array
    {
        $stateFile = $this->stateFile($token);
        $dir = $this->baseDir() . '/' . $token;
        if (!empty($entry['stale']) || !is_file($stateFile) || !is_dir($dir) || str_starts_with((string) ($entry['source'] ?? ''), 'theme:')) {
            $this->build($token, $entry);
            return null;
        }
        $state = Fs::readJson($stateFile);
        if (($state['lou'] ?? '') !== App::VERSION) {
            $this->build($token, $entry);   // Lou was updated: its template helpers may render differently now
            return null;
        }
        $source = $this->sourceApp((string) ($entry['source'] ?? 'site'));
        $files = self::fileState($source->siteDir);
        $changed = [];
        $assets = [];
        foreach (array_keys(array_diff_assoc($files, $state['files'] ?? []) + array_diff_key($state['files'] ?? [], $files)) as $rel) {
            $rel = (string) $rel;
            if (preg_match('#^content/(?:pages/([^/]+)|entries/([^/]+/[^/]+))/([^/]+)\.json$#', $rel, $m)) {
                $changed[$m[1] !== '' ? $m[1] : $m[2]][] = $m[3] === 'shared' ? '*' : $m[3];
            } elseif (str_starts_with($rel, 'assets/')) {
                $assets[] = $rel;
            } else {
                $this->build($token, $entry);   // templates, settings, menu, shared texts, definitions: everything
                return null;
            }
        }
        if ($changed === [] && $assets === []) {
            return [];   // nothing to do
        }
        $result = (new Builder($source))->partial($entry['kind'] === 'editor' ? View::MODE_EDIT : View::MODE_PREVIEW, $dir,
            self::urlPrefix($this->app, $token), $this->inject($token, $entry), $state, $changed, $assets);
        if ($result === null) {
            $this->build($token, $entry);
            return null;
        }
        Fs::writeJson($stateFile, ['lou' => App::VERSION, 'files' => $files, 'deps' => $result['deps'], 'hashes' => $result['hashes'], 'search' => $result['search']]);
        Fs::write("$dir/version.json", (string) json_encode(['v' => $result['id'] . '-' . bin2hex(random_bytes(4))]));
        return $result['rendered'];
    }

    /** @return array<string, string> every file under $dir => "size:mtime:inode", to see what changed since a build */
    private static function fileState(string $dir): array
    {
        $out = [];
        foreach (Fs::files($dir) as $rel) {
            $st = @stat("$dir/$rel");
            $out[$rel] = $st === false ? '' : $st['size'] . ':' . $st['mtime'] . ':' . $st['ino'];
        }
        return $out;
    }

    /** What a preview adds before </body>: the editor's scripts, or the live viewer's. */
    private function inject(string $token, array $entry): string
    {
        return match ($entry['kind']) {
            'editor' => '<link rel="stylesheet" href="' . $this->app->endpoint('editor.css') . '"><script src="' . $this->app->endpoint('rich.js') . '" defer></script><script src="' . $this->app->endpoint('editor.js') . '" defer data-page="{page}" data-lang="{lang}"></script>',
            // live viewer: polls version.json (a static file rewritten on every rebuild) and reloads on change
            'live'   => '<script src="' . $this->app->endpoint('viewer.js') . '" defer data-version="' . self::urlPrefix($this->app, $token) . '/version.json"></script>',
            default  => '',
        };
    }

    private function stateFile(string $token): string
    {
        return $this->app->varDir . "/preview-state/$token.json";
    }

    private function registry(): string
    {
        return $this->app->varDir . '/previews.json';
    }
}
