<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\App;
use Lou\Db\Database;
use Lou\Env;
use Lou\LouException;
use Lou\Settings;
use Lou\Support\Fs;

/**
 * The plugins of one install: which are installed, which are enabled, and the registry of what the enabled ones add.
 *
 *   plugins/<id>/          official plugins, installed from signed zips (Settings → Plugins, php lou plugin install)
 *   local-plugins/<id>/    plugins not made by Lou; only looked at with 'local_plugins' => true in .env.php
 *   var/settings.json      "plugins": {"forms": {"enabled": true, "settings": {…}}, …}
 *
 * A disabled plugin is unreachable: its classes are not autoloaded, it registers nothing (no admin page, command or
 * assistant tool), live builds leave its stubs out of the endpoint folder, and a stub left behind checks again
 * (stubAllows()) before loading anything. Only admins change the state; var/settings.json is out of assistants' reach.
 */
final class Plugins
{
    /** @var \WeakMap<App, self>|null */
    private static ?\WeakMap $cache = null;
    /** @var array<string, string> namespace prefix => plugin folder, for the autoloader */
    private static array $autoload = [];
    private static bool $autoloaderOn = false;

    private ?array $installed = null;
    private ?Registry $registry = null;
    /** @var array<string, Manifest> the plugins whose register() ran, in load order */
    private array $loaded = [];
    /** @var array<string, string> plugin id => why it was not loaded */
    private array $problems = [];
    /** @var array<string, Context> */
    private array $contexts = [];
    /** @var array<string, true> "<db file>|<plugin>" whose migrations ran in this process */
    private static array $migrated = [];

    private function __construct(public readonly App $app)
    {
    }

    /** The plugins of this install (one instance per App). The first call after an update turns on what the site uses. */
    public static function of(App $app): self
    {
        self::$cache ??= new \WeakMap();
        if (!isset(self::$cache[$app])) {
            self::$cache[$app] = new self($app);
            (new Bootstrap($app))->run();
        }
        return self::$cache[$app];
    }

    /** Forget cached state after a change (enable, install…), so the next of() reads it again. */
    public static function forget(App $app): void
    {
        if (self::$cache !== null) {
            unset(self::$cache[$app]);
        }
    }

    public function officialDir(): string
    {
        return $this->app->root . '/plugins';
    }

    public function localDir(): string
    {
        return $this->app->root . '/local-plugins';
    }

    /** Whether .env.php lets this install load (and upload) plugins not made by Lou. */
    public function localAllowed(): bool
    {
        return (bool) Env::load($this->app)->get('local_plugins');
    }

    /**
     * Installed plugins by id (official first; a local plugin can't take an official id). Folders that aren't valid
     * plugins are left out and listed in problems().
     * @return array<string, Manifest>
     */
    public function installed(): array
    {
        if ($this->installed !== null) {
            return $this->installed;
        }
        $out = [];
        foreach ([[$this->officialDir(), true], [$this->localDir(), false]] as [$dir, $official]) {
            if (!$official && !$this->localAllowed()) {
                continue;
            }
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
                if ($name[0] === '.' || !is_dir("$dir/$name")) {
                    continue;
                }
                try {
                    $m = Manifest::fromDir("$dir/$name", $official);
                    if (isset($out[$m->id])) {
                        throw new LouException("The local plugin '$m->id' has the id of an official plugin");
                    }
                    if (!$official && in_array($m->id, self::RESERVED, true)) {
                        throw new LouException("'$m->id' is reserved for an official plugin");
                    }
                    $out[$m->id] = $m;
                } catch (LouException $e) {
                    $this->problems[$name] = $e->getMessage();
                }
            }
        }
        return $this->installed = $out;
    }

    /** Ids of official plugins (published or planned): local plugins can't use them. */
    public const RESERVED = ['forms', 'newsletter', 'form-uploads', 'admin-bar'];

    public function get(string $id): ?Manifest
    {
        return $this->installed()[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> plugins.<id> from var/settings.json */
    public function state(): array
    {
        $s = Settings::read($this->app)['plugins'] ?? [];
        return is_array($s) ? array_filter($s, 'is_array') : [];
    }

    /** Enabled in the settings (whether or not it could be loaded). */
    public function isEnabled(string $id): bool
    {
        return ($this->state()[$id]['enabled'] ?? false) === true && $this->get($id) !== null;
    }

    /** Enabled and loaded (its code runs). */
    public function isActive(string $id): bool
    {
        $this->registry();
        return isset($this->loaded[$id]);
    }

    /** @return array<string, Manifest> */
    public function active(): array
    {
        $this->registry();
        return $this->loaded;
    }

    /** @return array<string, string> why plugins were skipped (folder or id => message) */
    public function problems(): array
    {
        $this->registry();
        return $this->problems;
    }

    /**
     * Loads the enabled plugins (dependencies first) and returns what they add. A plugin that doesn't fit this Lou
     * version, lacks a required plugin or fails to load is skipped and listed in problems().
     */
    public function registry(): Registry
    {
        if ($this->registry !== null) {
            return $this->registry;
        }
        $this->registry = $r = new Registry();
        $installed = $this->installed();
        $want = array_keys(array_filter($this->state(), fn (array $s): bool => ($s['enabled'] ?? false) === true));
        $want = array_values(array_filter($want, fn (string $id): bool => isset($installed[$id])));
        $pending = [];
        foreach ($want as $id) {
            $m = $installed[$id];
            if (!$m->fitsLou(App::VERSION)) {
                $this->problems[$id] = "$m->name $m->version needs Lou $m->lou (this is " . App::VERSION . ')';
                continue;
            }
            $pending[$id] = $m;
        }
        // dependencies first; a plugin whose requirement isn't loaded is skipped
        while ($pending) {
            $progress = false;
            foreach ($pending as $id => $m) {
                $missing = array_diff($m->requires, array_keys($this->loaded));
                if ($missing && !array_intersect($missing, array_keys($pending))) {
                    $this->problems[$id] = "$m->name needs " . implode(', ', $missing) . ' enabled';
                    unset($pending[$id]);
                    $progress = true;
                    continue;
                }
                if ($missing) {
                    continue;
                }
                unset($pending[$id]);
                $progress = true;
                $this->load($m, $r);
            }
            if (!$progress) {
                foreach ($pending as $id => $m) {
                    $this->problems[$id] = "$m->name has a circular requirement";
                }
                break;
            }
        }
        return $r;
    }

    private function load(Manifest $m, Registry $r): void
    {
        self::autoload($m);
        $class = $m->className();
        try {
            if (!class_exists($class)) {
                throw new LouException("Plugin.php of $m->id defines no $class");
            }
            $plugin = new $class();
            if (!$plugin instanceof Plugin) {
                throw new LouException("$class does not implement Lou\\Plugin\\Plugin");
            }
            $r->forPlugin($m);
            $plugin->register($r);
            $this->loaded[$m->id] = $m;
        } catch (\Throwable $e) {
            $this->problems[$m->id] = $e->getMessage();
        } finally {
            $r->forPlugin(null);
        }
    }

    /** Makes a plugin's classes loadable: <namespace>\Plugin → Plugin.php, <namespace>\X\Y → src/X/Y.php. */
    public static function autoload(Manifest $m): void
    {
        self::$autoload[$m->namespace() . '\\'] = $m->dir;
        if (self::$autoloaderOn) {
            return;
        }
        self::$autoloaderOn = true;
        spl_autoload_register(static function (string $class): void {
            foreach (self::$autoload as $prefix => $dir) {
                if (str_starts_with($class, $prefix)) {
                    $rest = substr($class, strlen($prefix));
                    $file = $rest === 'Plugin' ? "$dir/Plugin.php" : "$dir/src/" . str_replace('\\', '/', $rest) . '.php';
                    if (is_file($file)) {
                        require $file;
                    }
                    return;
                }
            }
        });
    }

    /** The context an active plugin's code runs with, or null when it is not active. */
    public function context(string $id): ?Context
    {
        $m = $this->active()[$id] ?? null;
        return $m === null ? null : ($this->contexts[$id] ??= new Context($this->app, $m, $this));
    }

    /** Runs a plugin's pending migrations (once per process and database). */
    public function migrate(Database $db, string $id): void
    {
        $key = spl_object_id($db->pdo) . "|$id";
        if (isset(self::$migrated[$key])) {
            return;
        }
        self::$migrated[$key] = true;
        $sql = $this->registry()->migrationsOf($id);
        if (!$sql) {
            return;
        }
        $have = (int) ($db->run('SELECT version FROM plugin_schema WHERE plugin = ?', [$id])->fetchColumn() ?: 0);
        foreach ($sql as $v => $statements) {
            if ($v <= $have) {
                continue;
            }
            $db->pdo->beginTransaction();
            try {
                $db->pdo->exec($statements);
                $db->run('INSERT INTO plugin_schema (plugin, version) VALUES (?, ?) ON CONFLICT(plugin) DO UPDATE SET version = excluded.version', [$id, $v]);
                $db->pdo->commit();
            } catch (\Throwable $e) {
                $db->pdo->rollBack();
                throw $e;
            }
        }
    }

    /**
     * For an endpoint stub, before anything else is loaded: is this plugin enabled and installed? Reads only
     * var/settings.json, so a stub left behind by a failed rebuild still answers 404 once the plugin is off.
     */
    public static function stubAllows(string $root, string $id): bool
    {
        $file = "$root/var/settings.json";
        $s = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($s) && (($s['plugins'][$id]['enabled'] ?? false) === true)
            && (is_file("$root/plugins/$id/plugin.json") || is_file("$root/local-plugins/$id/plugin.json"));
    }

    /**
     * Where the official plugins that came with this Lou are: starters/plugins/ in a release zip, plugins/ in a
     * checkout (when the install root is elsewhere, as in tests). Null when there are none.
     */
    public static function seedDir(App $app): ?string
    {
        return self::seedDirFor($app->root);
    }

    /** seedDir() for an install root without an App yet (the web installer). */
    public static function seedDirFor(string $root): ?string
    {
        $code = dirname(__DIR__, 2);
        if (is_dir("$code/starters/plugins")) {
            return "$code/starters/plugins";
        }
        return realpath($code) !== realpath($root) && is_dir("$code/plugins") ? "$code/plugins" : null;
    }

    /** The official plugins that came with this Lou (for the web installer). @return array<string, Manifest> */
    public static function seeds(string $root): array
    {
        $dir = self::seedDirFor($root);
        $out = [];
        foreach ($dir !== null ? (glob("$dir/*/plugin.json") ?: []) : [] as $json) {
            try {
                $m = Manifest::fromDir(dirname($json), true);
                $out[$m->id] = $m;
            } catch (LouException) {
            }
        }
        ksort($out);
        return $out;
    }

    /** Installs the plugin that came with this Lou (seedDir()) into plugins/<id>, replacing what is there. */
    public static function installSeed(App $app, string $id): Manifest
    {
        $seed = self::seedDir($app);
        if ($seed === null || !is_file("$seed/$id/plugin.json")) {
            throw new LouException("This Lou has no copy of the plugin '$id'");
        }
        $m = Manifest::fromDir("$seed/$id", true);
        Store::swapIn($app, "$seed/$id", $id, true);
        return $m;
    }
}
