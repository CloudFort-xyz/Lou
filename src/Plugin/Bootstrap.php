<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\App;
use Lou\Db\Database;
use Lou\Settings;

/**
 * Runs once for each feature that moved into a plugin (MOVED; var/settings.json "plugins_seen" lists those done): a
 * site that uses the feature gets the plugin turned on, so updating changes nothing for it.
 *
 * - Forms: site/config.php defines forms, or the database holds submissions.
 * - Newsletter: a form has a subscribe action, or the database holds subscribers.
 * - Admin bar: the old switch ("admin_bar" in var/settings.json) is on. The switch itself goes.
 *
 * A plugin the site needs but that isn't installed is installed from the copy that came with this Lou (release zips
 * carry the official plugins in starters/plugins/, see Release::build()), with no download. New installs go through
 * the same step, so a site zip with forms gets the Forms plugin enabled.
 */
final class Bootstrap
{
    public function __construct(private readonly App $app)
    {
    }

    /** Features that became plugins, in the order they did. Each is looked at once per install. */
    public const MOVED = ['forms', 'newsletter', 'admin-bar'];

    public function run(): void
    {
        try {
            $settings = Settings::read($this->app);
        } catch (\Throwable) {
            return;   // an unreadable settings file is reported elsewhere; don't make it worse
        }
        // installs that went through this before Newsletter became a plugin have "plugins" but no "plugins_seen"
        $seen = (array) ($settings['plugins_seen'] ?? (array_key_exists('plugins', $settings) ? ['forms'] : []));
        $todo = array_values(array_diff(self::MOVED, $seen));
        if ($todo === []) {
            return;
        }
        $state = [];
        foreach (array_intersect($this->needed(), $todo) as $id) {
            try {
                if (!is_file($this->app->root . "/plugins/$id/plugin.json")) {
                    Plugins::installSeed($this->app, $id);
                }
                $state[$id] = ['enabled' => true];
            } catch (\Throwable) {
                // no copy came with this Lou: Settings → Plugins offers to install it
            }
        }
        try {
            Settings::update($this->app, static function (array $s) use ($state, $todo): array {
                $s['plugins'] = (array) ($s['plugins'] ?? []);
                foreach ($state as $id => $st) {
                    $s['plugins'][$id] ??= $st;   // never override a choice someone made meanwhile
                }
                $s['plugins_seen'] = array_values(array_unique([...(array) ($s['plugins_seen'] ?? []), ...self::MOVED]));
                if (isset($state['admin-bar'])) {
                    unset($s['admin_bar']);   // now the plugin's switch
                }
                return $s;
            });
        } catch (\Throwable) {
        }
    }

    /** @return list<string> the plugins this site uses */
    public function needed(): array
    {
        $out = [];
        $forms = (array) ($this->app->config['forms'] ?? []);
        if ($forms || $this->hasRows('submissions')) {
            $out[] = 'forms';
        }
        if (self::subscribes($forms) || $this->hasRows('subscribers')) {
            $out[] = 'newsletter';
        }
        if (!empty($this->app->settings()['admin_bar'])) {
            $out[] = 'admin-bar';
        }
        return $out;
    }

    /** Whether any form has a subscribe action. @param array<string, mixed> $forms */
    private static function subscribes(array $forms): bool
    {
        foreach ($forms as $def) {
            foreach ((array) (is_array($def) ? ($def['actions'] ?? []) : []) as $a) {
                if (is_array($a) && ($a[0] ?? $a['type'] ?? '') === 'subscribe') {
                    return true;
                }
            }
        }
        return false;
    }

    private function hasRows(string $table): bool
    {
        if (!is_file($this->app->databaseFile())) {
            return false;
        }
        try {
            return (bool) (new Database($this->app->databaseFile()))->run("SELECT 1 FROM $table LIMIT 1")->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }
}
