<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\App;
use Lou\Db\Database;
use Lou\Settings;

/**
 * Runs once per install, the first time Lou 0.11 or later looks at its plugins (var/settings.json has no "plugins"
 * yet): features that moved into plugins are turned on for sites that use them, so updating changes nothing for them.
 *
 * - Forms: site/config.php defines forms, or the database holds submissions.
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

    public function run(): void
    {
        try {
            $settings = Settings::read($this->app);
        } catch (\Throwable) {
            return;   // an unreadable settings file is reported elsewhere; don't make it worse
        }
        if (array_key_exists('plugins', $settings)) {
            return;
        }
        $want = $this->needed();
        $state = [];
        foreach ($want as $id) {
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
            Settings::update($this->app, static function (array $s) use ($state): array {
                if (!array_key_exists('plugins', $s)) {   // someone else may have got here first
                    $s['plugins'] = $state;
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
        if (!empty($this->app->config['forms']) || $this->hasRows('submissions')) {
            $out[] = 'forms';
        }
        return $out;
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
