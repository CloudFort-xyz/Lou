<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\App;
use Lou\Db\Database;
use Lou\LouException;
use Lou\Settings;
use Lou\Setup\Release;
use Lou\Support\Fs;

/**
 * Installing, updating and removing plugin folders. Enabling and disabling (which rebuild the site) are the admin's
 * and the CLI's job; this class only changes files and settings, and never touches an enabled plugin's folder except
 * to update it.
 */
final class Store
{
    public function __construct(private readonly App $app, private readonly ?string $publicKey = null)
    {
    }

    private function key(): ?string
    {
        return $this->publicKey ?? Release::trustedKey();
    }

    /**
     * Installs (or updates) a plugin from a zip. A zip signed with Lou's key goes to plugins/<id>; an unsigned one only
     * when local plugins are allowed (.env.php), to local-plugins/<id>. Returns the installed manifest.
     * @param bool $officialOnly refuse anything without a valid signature (downloads from the official index)
     */
    public function installZip(string $zipFile, bool $officialOnly = false): Manifest
    {
        $plugins = Plugins::of($this->app);
        $scratch = $this->app->varDir . '/plugin-upload-' . bin2hex(random_bytes(4));
        try {
            $key = $this->key();
            $r = Package::extract($zipFile, $scratch, $key, $officialOnly || !$plugins->localAllowed());
            $id = $r['id'];
            $official = $r['signed'];
            if (!$official && in_array($id, Plugins::RESERVED, true)) {
                throw new LouException("'$id' is the id of an official plugin, so its zip must be signed by Lou");
            }
            $current = $plugins->get($id);
            if ($current !== null && $current->official !== $official) {
                throw new LouException($official ? "A local plugin called '$id' is installed: remove it first" : "An official plugin called '$id' is installed");
            }
            if (!$official) {
                $m = Manifest::fromDir("$scratch/$id", false);   // the local namespace, checked again
            }
            self::swapIn($this->app, "$scratch/$id", $id, $official);
        } finally {
            Fs::removeDir($scratch);
        }
        Plugins::forget($this->app);
        return Plugins::of($this->app)->get($id) ?? throw new LouException("The plugin '$id' could not be installed");
    }

    /**
     * Puts a plugin folder in place: copy next to the target, then swap, so a half-copied plugin never runs.
     * @internal also used to install the plugins that come with Lou
     */
    public static function swapIn(App $app, string $src, string $id, bool $official): void
    {
        $base = $app->root . '/' . ($official ? 'plugins' : 'local-plugins');
        Fs::ensureDir($base);
        $tag = bin2hex(random_bytes(4));
        $new = "$base/.new-$id-$tag";
        $old = "$base/.old-$id-$tag";
        Fs::copyDir($src, $new);
        $target = "$base/$id";
        if (is_dir($target) && !@rename($target, $old)) {
            Fs::removeDir($new);
            throw new LouException("Could not replace $id: is its folder writable?");
        }
        if (!@rename($new, $target)) {
            if (is_dir($old)) {
                @rename($old, $target);
            }
            Fs::removeDir($new);
            throw new LouException("Could not install $id");
        }
        Fs::removeDir($old);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    /**
     * Deletes a disabled plugin's folder. With $deleteData also its settings, its schema version and the rows of the
     * tables its plugin.json names under "data".
     */
    public function remove(string $id, bool $deleteData, ?Database $db = null): void
    {
        $plugins = Plugins::of($this->app);
        $m = $plugins->get($id) ?? throw new LouException("The plugin '$id' is not installed");
        if ($plugins->isEnabled($id)) {
            throw new LouException("Disable $m->name before removing it");
        }
        $data = self::dataOf($m);
        Fs::removeDir($m->dir);
        if ($deleteData) {
            Settings::update($this->app, static function (array $s) use ($id): array {
                unset($s['plugins'][$id]);
                return $s;
            });
            $db ??= new Database($this->app->databaseFile());
            foreach ($data['tables'] as $table) {
                $db->pdo->exec('DELETE FROM "' . $table . '"');
            }
            $db->run('DELETE FROM plugin_schema WHERE plugin = ?', [$id]);
            foreach ($data['var'] as $dir) {
                Fs::removeDir($this->app->varDir . '/' . $dir);
            }
        } else {
            Settings::update($this->app, static function (array $s) use ($id): array {
                unset($s['plugins'][$id]['enabled']);
                return $s;
            });
        }
        Plugins::forget($this->app);
    }

    /**
     * What a plugin keeps outside its folder, from plugin.json's "data": {"tables": [...], "var": [...]}.
     * @return array{tables: list<string>, var: list<string>}
     */
    public static function dataOf(Manifest $m): array
    {
        $raw = Fs::readJson("$m->dir/plugin.json")['data'] ?? [];
        // a local plugin may only empty tables named after it (forms_…), never Lou's own
        $prefix = str_replace('-', '_', $m->id) . '_';
        $tables = array_values(array_filter(array_map('strval', (array) ($raw['tables'] ?? [])), fn (string $t): bool =>
            (bool) preg_match('/^[a-z_][a-z0-9_]*$/', $t) && ($m->official || str_starts_with($t, $prefix))));
        $var = array_values(array_filter(array_map('strval', (array) ($raw['var'] ?? [])), fn (string $d): bool => (bool) preg_match('/^plugins\/' . preg_quote($m->id, '/') . '(\/[a-z0-9_-]+)*$/', $d)));
        return ['tables' => $tables, 'var' => $var];
    }
}
