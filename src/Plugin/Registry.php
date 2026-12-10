<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\LouException;

/**
 * Everything the enabled plugins add, collected from their register() calls. The list of extension points is fixed:
 * Lou knows exactly what each plugin adds, shows it on Settings → Plugins, and refuses anything else.
 */
final class Registry
{
    private ?Manifest $current = null;
    /** @var array<string, array{plugin: string, class: string}> */
    private array $endpoints = [];
    /** @var array<string, array{plugin: string, file: string}> */
    private array $assets = [];
    /** @var array<string, string> plugin id => helper class */
    private array $helpers = [];
    /** @var array<string, array{plugin: string, method: string}> old $v->method name => the new one under $v-><plugin> */
    private array $deprecated = [];
    /** @var array<string, array<int, string>> plugin id => [version => SQL] */
    private array $migrations = [];
    /** @var array<string, list<string>> plugin id => tables whose rows are its data */
    private array $tables = [];
    /** @var array<string, array{plugin: string, class: string, role: string}> "GET route" => handler */
    private array $routes = [];
    /** @var list<array<string, mixed>> side menu items */
    private array $menu = [];
    /** @var array<string, callable> plugin id => fn(AdminContext): array{glance?: list<string>, widgets?: list<string>} */
    private array $dashboard = [];
    /** @var array<string, string> plugin id => markdown file for describe_site */
    private array $guides = [];
    /** @var array<string, callable> plugin id => fn(Context): array<string, mixed> for describe_site */
    private array $describe = [];
    /** @var array<string, array{plugin: string, help: string, run: callable}> */
    private array $cli = [];
    /** @var array<string, callable> plugin id => fn(Context): list<string> */
    private array $usage = [];
    /** @var array<string, string> extension point => the plugin that offers it */
    private array $points = [];
    /** @var array<string, list<array{plugin: string, value: mixed}>> */
    private array $extensions = [];

    /** Core's own routes and stubs, which plugins may not take. @param list<string> $coreRoutes */
    public function __construct(private readonly array $coreRoutes = [])
    {
    }

    /** @internal Plugins::load() sets the plugin whose register() is running. */
    public function forPlugin(?Manifest $plugin): void
    {
        $this->current = $plugin;
    }

    private function id(): string
    {
        return $this->current?->id ?? throw new LouException('Registry calls belong in a plugin\'s register()');
    }

    /** A public address: <endpoint folder>/<name> (and <name>.php), handled by $class (an Endpoint). */
    public function endpoint(string $name, string $class): void
    {
        if (!preg_match('/^[a-z][a-z-]{1,30}$/', $name) || in_array($name, self::CORE_STUBS, true)) {
            throw new LouException("Plugin {$this->id()} can't use the endpoint name '$name'");
        }
        if (isset($this->endpoints[$name])) {
            throw new LouException("Plugins {$this->endpoints[$name]['plugin']} and {$this->id()} both want the endpoint '$name'");
        }
        $this->endpoints[$name] = ['plugin' => $this->id(), 'class' => $class];
    }

    /** Lou's own stubs and files in the endpoint folder. */
    public const CORE_STUBS = ['admin', 'bar', 'maintenance', 'mcp', 'oauth', 'p', 'site-icon', 'icon'];

    /** A file from the plugin's public/ folder, copied into the endpoint folder by live builds. */
    public function asset(string $file): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]*\.(js|css|svg|png|woff2)$/', $file)) {
            throw new LouException("Plugin {$this->id()}: '$file' is not an asset name (a .js, .css, .svg, .png or .woff2 file in public/)");
        }
        if (isset($this->assets[$file])) {
            throw new LouException("Plugins {$this->assets[$file]['plugin']} and {$this->id()} both have the asset '$file'");
        }
        $this->assets[$file] = ['plugin' => $this->id(), 'file' => $file];
    }

    /** The class templates reach as $v-><plugin id> (constructed with the View and the plugin's Context). */
    public function viewHelpers(string $class): void
    {
        $this->helpers[$this->id()] = $class;
    }

    /**
     * Old $v->name() methods that still work but are deprecated: [old name => new method on $v-><plugin id>].
     * @param array<string, string> $map
     */
    public function deprecatedViewHelpers(array $map): void
    {
        foreach ($map as $old => $new) {
            $this->deprecated[(string) $old] = ['plugin' => $this->id(), 'method' => (string) $new];
        }
    }

    /**
     * Schema changes, numbered from 1, each run once (in order) when the plugin is enabled or its code is updated.
     * @param array<int, string> $sql
     */
    public function migrations(array $sql): void
    {
        ksort($sql);
        $this->migrations[$this->id()] = $sql;
    }

    /** Tables whose rows are this plugin's data: removing it with its data empties them. @param list<string> $tables */
    public function dataTables(array $tables): void
    {
        $this->tables[$this->id()] = $tables;
    }

    /**
     * An admin page or action: r=<route>. $class has a method like Lou's own routes (GET submissions → rGetSubmissions())
     * and gets an AdminContext. $role is the least role that may use it.
     */
    public function adminRoute(string $method, string $route, string $class, string $role = 'editor'): void
    {
        $key = strtoupper($method) . " $route";
        if (!preg_match('/^(GET|POST) [a-z][a-z0-9-]*$/', $key) || in_array($key, $this->coreRoutes, true) || isset($this->routes[$key])) {
            throw new LouException("Plugin {$this->id()} can't add the admin route '$key'");
        }
        if (!in_array($role, ['contributor', 'editor', 'admin'], true)) {
            throw new LouException("Unknown role '$role'");
        }
        $this->routes[$key] = ['plugin' => $this->id(), 'class' => $class, 'role' => $role];
    }

    /**
     * An item in the admin's side menu, among the other plugins' items (after History).
     * @param ?callable $count fn(AdminContext): int, a badge (e.g. unread submissions)
     * @param list<string> $match other routes that mark this item as current
     */
    public function menuItem(string $route, string $label, string $icon, string $role = 'editor', array $match = [], ?callable $count = null, string $countTitle = ''): void
    {
        $this->menu[] = ['plugin' => $this->id(), 'route' => $route, 'label' => $label, 'icon' => $icon, 'role' => $role, 'match' => $match, 'count' => $count, 'countTitle' => $countTitle];
    }

    /** Lines for the Dashboard: fn(AdminContext): array{glance?: list<string html>, widgets?: list<string html>}. */
    public function dashboard(callable $fn): void
    {
        $this->dashboard[$this->id()] = $fn;
    }

    /** A markdown file added to the guide assistants read in describe_site. */
    public function guide(string $file): void
    {
        $this->guides[$this->id()] = $file;
    }

    /** Extra keys for describe_site: fn(Context): array. */
    public function describe(callable $fn): void
    {
        $this->describe[$this->id()] = $fn;
    }

    /** A command for `php lou <name>`: fn(Context, list<string> $args): int (the exit code). */
    public function cli(string $name, string $help, callable $run): void
    {
        if (!preg_match('/^[a-z][a-z0-9-]*$/', $name) || isset($this->cli[$name])) {
            throw new LouException("Plugin {$this->id()} can't add the command '$name'");
        }
        $this->cli[$name] = ['plugin' => $this->id(), 'help' => $help, 'run' => $run];
    }

    /** Where the live site uses the plugin: fn(Context): list<string> (template files). Disabling is refused while it's used. */
    public function usage(callable $fn): void
    {
        $this->usage[$this->id()] = $fn;
    }

    /** Lets other plugins add to this one under $name (e.g. Forms offers "form.action"). */
    public function extensionPoint(string $name): void
    {
        if (isset($this->points[$name])) {
            throw new LouException("The extension point '$name' is already offered by {$this->points[$name]}");
        }
        $this->points[$name] = $this->id();
        $this->extensions[$name] ??= [];
    }

    /** Adds to another plugin's extension point (that plugin must be in "requires"). */
    public function extend(string $name, mixed $value): void
    {
        if (!isset($this->points[$name])) {
            throw new LouException("Plugin {$this->id()} extends '$name', which no enabled plugin offers");
        }
        $this->extensions[$name][] = ['plugin' => $this->id(), 'value' => $value];
    }

    // ------------------------------------------------------------------ reading

    /** @return array<string, array{plugin: string, class: string}> */
    public function endpoints(): array
    {
        return $this->endpoints;
    }

    /** @return array<string, array{plugin: string, file: string}> */
    public function assets(): array
    {
        return $this->assets;
    }

    public function helperClass(string $plugin): ?string
    {
        return $this->helpers[$plugin] ?? null;
    }

    /** @return array<string, array{plugin: string, method: string}> */
    public function deprecatedHelpers(): array
    {
        return $this->deprecated;
    }

    /** @return array<int, string> */
    public function migrationsOf(string $plugin): array
    {
        return $this->migrations[$plugin] ?? [];
    }

    /** @return list<string> */
    public function tablesOf(string $plugin): array
    {
        return $this->tables[$plugin] ?? [];
    }

    /** @return array{plugin: string, class: string, role: string}|null */
    public function route(string $key): ?array
    {
        return $this->routes[$key] ?? null;
    }

    /** @return array<string, array{plugin: string, class: string, role: string}> */
    public function routes(): array
    {
        return $this->routes;
    }

    /** @return list<array<string, mixed>> */
    public function menu(): array
    {
        return $this->menu;
    }

    /** @return array<string, callable> */
    public function dashboards(): array
    {
        return $this->dashboard;
    }

    /** @return array<string, string> */
    public function guides(): array
    {
        return $this->guides;
    }

    /** @return array<string, callable> */
    public function describers(): array
    {
        return $this->describe;
    }

    /** @return array<string, array{plugin: string, help: string, run: callable}> */
    public function commands(): array
    {
        return $this->cli;
    }

    public function usageOf(string $plugin): ?callable
    {
        return $this->usage[$plugin] ?? null;
    }

    /** @return list<mixed> what plugins added to an extension point, in load order */
    public function extensions(string $name): array
    {
        return array_column($this->extensions[$name] ?? [], 'value');
    }

    /**
     * What a plugin actually adds, in the shape of plugin.json's "exposes", so a test can check the two agree.
     * @return array{public_endpoints: list<string>}
     */
    public function exposedBy(string $plugin): array
    {
        return ['public_endpoints' => array_keys(array_filter($this->endpoints, fn (array $e): bool => $e['plugin'] === $plugin))];
    }
}
