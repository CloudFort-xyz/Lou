<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\App;
use Lou\Build\Builder;
use Lou\Db\Database;
use Lou\Http\CurlHttpClient;
use Lou\Http\HttpClient;
use Lou\LouException;
use Lou\Settings;
use Lou\Setup\Updater;

/**
 * Settings → Plugins and `php lou plugin …`: install, enable, disable, update and remove. Enabling and disabling save
 * the setting and rebuild the live site (stubs in or out); a failed rebuild puts the setting back.
 */
final class Manager
{
    /** @var \Closure(): void */
    private \Closure $rebuild;

    public function __construct(
        private readonly App $app,
        private readonly ?HttpClient $http = null,
        private readonly ?string $publicKey = null,
        ?callable $rebuild = null,
    ) {
        $root = $app->root;
        $this->rebuild = $rebuild !== null ? \Closure::fromCallable($rebuild) : static function () use ($root): void {
            (new Builder(new App($root)))->build();
        };
    }

    private function plugins(): Plugins
    {
        return Plugins::of($this->app);
    }

    public function index(): Index
    {
        return new Index($this->app, $this->http ?? new CurlHttpClient(60, true), (new Updater($this->app))->trustedRepos(), $this->publicKey);
    }

    public function store(): Store
    {
        return new Store($this->app, $this->publicKey);
    }

    public function enable(string $id): Manifest
    {
        $plugins = $this->plugins();
        $m = $plugins->get($id) ?? throw new LouException("The plugin '$id' is not installed");
        if (!$m->fitsLou(App::VERSION)) {
            throw new LouException("$m->name $m->version needs Lou $m->lou (this is " . App::VERSION . ')');
        }
        foreach ($m->requires as $need) {
            if (!$plugins->isEnabled($need)) {
                $name = $plugins->get($need)?->name ?? $need;
                throw new LouException("$m->name needs $name: " . ($plugins->get($need) ? 'enable it first' : 'install and enable it first'));
            }
        }
        $app = $this->app;
        try {
            Settings::update($app, static function (array $s) use ($id): array {
                $s['plugins'] = (array) ($s['plugins'] ?? []);
                $s['plugins'][$id] = ['enabled' => true] + (array) ($s['plugins'][$id] ?? []);
                return $s;
            }, function () use ($app, $id): void {
                Plugins::forget($app);
                $plugins = Plugins::of($app);
                if (!$plugins->isActive($id)) {
                    throw new LouException($plugins->problems()[$id] ?? "The plugin '$id' could not be loaded");
                }
                $plugins->context($id)?->db();   // its migrations
                ($this->rebuild)();
            });
        } finally {
            Plugins::forget($app);
        }
        return $m;
    }

    /**
     * Where the live site uses an enabled plugin (template files), for the Plugins page and to refuse disabling it.
     * @return list<string>
     */
    public function usage(string $id): array
    {
        $plugins = $this->plugins();
        $fn = $plugins->registry()->usageOf($id);
        $ctx = $plugins->context($id);
        return $fn !== null && $ctx !== null ? array_values(array_unique(array_map('strval', $fn($ctx)))) : [];
    }

    /** Enabled plugins that need this one. @return list<Manifest> */
    public function dependents(string $id): array
    {
        $plugins = $this->plugins();
        return array_values(array_filter($plugins->installed(), fn (Manifest $m): bool => in_array($id, $m->requires, true) && $plugins->isEnabled($m->id)));
    }

    /** @param bool $withDependents also disable the enabled plugins that need it (after the person confirmed) */
    public function disable(string $id, bool $withDependents = false): Manifest
    {
        $plugins = $this->plugins();
        $m = $plugins->get($id) ?? throw new LouException("The plugin '$id' is not installed");
        $used = $this->usage($id);
        if ($used) {
            throw new LouException("$m->name can't be disabled yet: the site uses it in " . implode(', ', $used) . '. Remove it from there first, or ask your assistant to.');
        }
        $off = [$id];
        foreach ($this->dependents($id) as $d) {
            if (!$withDependents) {
                throw new LouException("$d->name needs $m->name: disable it too");
            }
            if ($this->usage($d->id)) {
                throw new LouException("$d->name needs $m->name and the site uses it in " . implode(', ', $this->usage($d->id)));
            }
            $off[] = $d->id;
        }
        $app = $this->app;
        try {
            Settings::update($app, static function (array $s) use ($off): array {
                foreach ($off as $o) {
                    if (isset($s['plugins'][$o])) {
                        $s['plugins'][$o]['enabled'] = false;
                    }
                }
                return $s;
            }, function () use ($app): void {
                Plugins::forget($app);
                ($this->rebuild)();
            });
        } finally {
            Plugins::forget($app);
        }
        return $m;
    }

    /** Downloads the newest fitting version from the official index and installs it (disabled unless it was enabled). */
    public function installFromIndex(string $id): Manifest
    {
        $index = $this->index();
        $list = $index->fetch();
        $v = Index::best($list, $id) ?? throw new LouException("The plugin list has no version of '$id' for Lou " . App::VERSION);
        $zip = $index->download($v);
        try {
            return $this->installZip($zip, true);
        } finally {
            @unlink($zip);
        }
    }

    /** Installs or updates from a zip; an update of an enabled plugin runs its migrations and rebuilds. */
    public function installZip(string $zip, bool $officialOnly = false): Manifest
    {
        $wasEnabled = false;
        try {
            $peek = $this->peek($zip);
            $wasEnabled = $peek !== null && $this->plugins()->isEnabled($peek);
        } catch (\Throwable) {
        }
        $m = $this->store()->installZip($zip, $officialOnly);
        if ($wasEnabled && $this->plugins()->isEnabled($m->id)) {
            $this->plugins()->context($m->id)?->db();
            ($this->rebuild)();
        }
        return $m;
    }

    private function peek(string $zip): ?string
    {
        $z = new \ZipArchive();
        if ($z->open($zip, \ZipArchive::RDONLY) !== true) {
            return null;
        }
        $id = explode('/', (string) ($z->getNameIndex(0) ?: ''))[0];
        $z->close();
        return $id !== '' ? $id : null;
    }

    public function remove(string $id, bool $deleteData, ?Database $db = null): void
    {
        $this->store()->remove($id, $deleteData, $db);
    }

    /**
     * Official plugins in the last fetched index that are not installed, and installed ones with a newer fitting version.
     * @return array{available: array<string, array<string, mixed>>, updates: array<string, string>}
     */
    public function offers(): array
    {
        $index = $this->index()->cached();
        $out = ['available' => [], 'updates' => []];
        if ($index === null) {
            return $out;
        }
        foreach ((array) $index['plugins'] as $id => $p) {
            $best = Index::best($index, (string) $id);
            if ($best === null) {
                continue;
            }
            $have = $this->plugins()->get((string) $id);
            if ($have === null) {
                $out['available'][$id] = (array) $p + ['version' => $best['version']];
            } elseif ($have->official && version_compare($best['version'], $have->version, '>')) {
                $out['updates'][$id] = $best['version'];
            }
        }
        return $out;
    }
}
