<?php

declare(strict_types=1);

namespace Lou\Bridge;

use Lou\App;
use Lou\Db\Database;
use Lou\Env;
use Lou\Http\Response;
use Lou\Support\Fs;

/**
 * Whether assistants can reach the site at all (mcp.php and oauth.php), and what they may do there.
 * Settings → MCP in the admin, `php lou mcp` on the command line. Stored as 'mcp' in var/settings.json, a server
 * setting: site/config.php and an assistant's draft can't change it.
 *
 *   'mcp' => [
 *     'enabled' => false,          // off by default
 *     'until'   => 1767225600,     // on until then (Unix time), then off by itself; absent = on until turned off
 *     'oauth'   => true,           // signing in (OAuth); false: oauth.php and /.well-known/oauth-* answer 404
 *     'tokens'  => true,           // bridge tokens (lou_…)
 *     'key_param' => true,         // tokens in the address (?key=lou_…), for clients that can only take a URL
 *     'rest'    => true,           // the plain HTTP fallback (mcp.php?tool=…, ?openapi)
 *     'edit'    => true,           // tools that change the draft; false: assistants can only read
 *     'history' => true,           // list_site_updates, get_site_update
 *   ]
 *
 * While it is off, both endpoints answer every request with the site's own 404 page, exactly like an address that
 * doesn't exist, so nobody can tell an assistant bridge is installed. Nothing is deleted: tokens and sign-ins work
 * again as soon as it is turned back on. The timer needs no cron: it is checked on every request.
 *
 * Installs from before this switch existed have no 'mcp' key. The first time it is read, it is written once: on when
 * the site already has assistants (tokens, signed-in apps or app credentials), so an update never cuts off an
 * assistant someone relies on; off otherwise. 'kept_on' records that, so Settings → MCP can explain it.
 *
 * .env.php can pin it off for good: 'mcp' => false.
 */
final class McpSwitch
{
    /** Choices for "turn on for…", in seconds (0 = until turned off). */
    public const DURATIONS = ['1h' => 3600, '4h' => 14400, '1d' => 86400, '7d' => 604800, 'forever' => 0];

    /** The on/off options of the settings page, with their defaults. */
    public const OPTIONS = ['oauth' => true, 'tokens' => true, 'key_param' => true, 'rest' => true, 'edit' => true, 'history' => true];

    /** Tools in each switchable group. The others (describe_site, list/read files, get_changes) are always there. */
    public const GROUPS = [
        'edit'    => ['write_site_file', 'delete_site_file', 'upload_site_image', 'build_preview', 'submit_for_review', 'discard_changes'],
        'history' => ['list_site_updates', 'get_site_update'],
    ];

    public function __construct(
        private readonly App $app,
        private readonly ?Database $db = null,
        private readonly ?int $now = null,
    ) {
    }

    /** True when assistants can connect right now. */
    public function on(): bool
    {
        return $this->state()['enabled'];
    }

    /** True when .env.php keeps it off ('mcp' => false), so the admin can't turn it on. */
    public function lockedOff(): bool
    {
        if ($this->locked === null) {
            try {
                $this->locked = Env::load($this->app)->get('mcp') === false;
            } catch (\Throwable) {
                $this->locked = false;
            }
        }
        return $this->locked;
    }

    private ?bool $locked = null;

    /**
     * The current state, with the timer applied: enabled (bool), until (?int), the OPTIONS, kept_on and expired
     * (?int, when it last turned itself off), changed_at (?int) and changed_by (?string).
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $raw = $this->stored();
        if ($raw === null) {
            $raw = $this->firstState();
        }
        if (!empty($raw['enabled']) && isset($raw['until']) && (int) $raw['until'] <= $this->time()) {
            // the time is up: write it down, so the page and the audit log say when
            $until = (int) $raw['until'];
            $raw = ['enabled' => false, 'expired' => $until] + array_diff_key($raw, ['until' => 1, 'enabled' => 1]);
            $this->store($raw);
            $this->db?->audit('admin', 'mcp', 'off (time was up)', null);
        }
        $state = [
            'enabled'    => !empty($raw['enabled']) && !$this->lockedOff(),
            'until'      => !empty($raw['enabled']) && isset($raw['until']) ? (int) $raw['until'] : null,
            'kept_on'    => isset($raw['kept_on']) ? (int) $raw['kept_on'] : null,
            'expired'    => isset($raw['expired']) ? (int) $raw['expired'] : null,
            'changed_at' => isset($raw['changed_at']) ? (int) $raw['changed_at'] : null,
            'changed_by' => isset($raw['changed_by']) ? (string) $raw['changed_by'] : null,
        ];
        foreach (self::OPTIONS as $k => $default) {
            $state[$k] = (bool) ($raw[$k] ?? $default);
        }
        return $state;
    }

    /** Turns it on, for $seconds (0 = until someone turns it off). */
    public function enable(int $seconds, string $by): void
    {
        $raw = $this->stored() ?? [];
        unset($raw['until'], $raw['expired'], $raw['kept_on']);
        $raw = ['enabled' => true] + ($seconds > 0 ? ['until' => $this->time() + $seconds] : []) + $raw;
        $this->store($this->stamp($raw, $by));
        $this->db?->audit('admin', 'mcp', $seconds > 0 ? 'on for ' . self::durationLabel($seconds) : 'on', $by);
    }

    public function disable(string $by): void
    {
        $raw = $this->stored() ?? [];
        unset($raw['until'], $raw['expired'], $raw['kept_on']);
        $this->store($this->stamp(['enabled' => false] + $raw, $by));
        $this->db?->audit('admin', 'mcp', 'off', $by);
    }

    /** Saves the OPTIONS (missing keys keep their value). Returns the keys that changed. @return list<string> */
    public function configure(array $options, string $by): array
    {
        $raw = $this->stored() ?? $this->firstState();
        $changed = [];
        foreach (self::OPTIONS as $k => $default) {
            if (array_key_exists($k, $options) && (bool) $options[$k] !== (bool) ($raw[$k] ?? $default)) {
                $raw[$k] = (bool) $options[$k];
                $changed[] = $k . ' ' . ($options[$k] ? 'on' : 'off');
            }
        }
        if ($changed) {
            $this->store($raw);
            $this->db?->audit('admin', 'mcp', implode(', ', $changed), $by);
        }
        return $changed;
    }

    /** Whether a tool is switched on in a state() (see GROUPS). */
    public static function toolAllowed(string $name, array $state): bool
    {
        foreach (self::GROUPS as $group => $tools) {
            if (in_array($name, $tools, true) && !$state[$group]) {
                return false;
            }
        }
        return true;
    }

    /** "1 hour", "4 hours", "1 day", "7 days" (English, for the audit log and the CLI). */
    public static function durationLabel(int $seconds): string
    {
        return match (true) {
            $seconds % 86400 === 0 => ($seconds / 86400) . ' day' . ($seconds === 86400 ? '' : 's'),
            $seconds % 3600 === 0 => ($seconds / 3600) . ' hour' . ($seconds === 3600 ? '' : 's'),
            default => (int) ceil($seconds / 60) . ' minutes',
        };
    }

    /** Parses 30m, 2h, 1d, 7d (or a DURATIONS key). Null when it isn't one. */
    public static function parseDuration(string $text): ?int
    {
        $text = strtolower(trim($text));
        if (array_key_exists($text, self::DURATIONS)) {
            return self::DURATIONS[$text];
        }
        if (!preg_match('/^(\d{1,4})\s*(m|min|h|d)$/', $text, $m) || (int) $m[1] === 0) {
            return null;
        }
        $seconds = (int) $m[1] * ['m' => 60, 'min' => 60, 'h' => 3600, 'd' => 86400][$m[2]];
        return $seconds <= 90 * 86400 ? $seconds : null;
    }

    /**
     * What mcp.php and oauth.php answer while they are off: the live site's own 404 page, the same one the web
     * server shows for an address that doesn't exist.
     */
    public static function notFound(App $app): Response
    {
        $prefix = !empty($app->config['prefix_default']) ? '/' . $app->config['default_language'] : '';
        $file = $app->outputDir() . $prefix . '/404.html';
        $html = is_file($file) ? (string) file_get_contents($file) : '';
        return Response::html(404, $html !== '' ? $html : "<!doctype html>\n<title>Not found</title>\n<h1>Not found</h1>\n");
    }

    // ---------------------------------------------------------------- storage

    private function settingsFile(): string
    {
        return $this->app->varDir . '/settings.json';
    }

    /** The 'mcp' entry of var/settings.json, or null when there is none yet. */
    private function stored(): ?array
    {
        $file = $this->settingsFile();
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) && is_array($data['mcp'] ?? null) ? $data['mcp'] : null;
    }

    private function store(array $mcp): void
    {
        $file = $this->settingsFile();
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $data = is_array($data) ? $data : [];
        $data['mcp'] = $mcp;
        Fs::writeJson($file, $data);
    }

    private function stamp(array $raw, string $by): array
    {
        return ['changed_at' => $this->time(), 'changed_by' => $by] + $raw;
    }

    /** First read on this install: on only when assistants are already set up (an update), written down once. */
    private function firstState(): array
    {
        $keep = $this->hasAssistants();
        $raw = $keep ? ['enabled' => true, 'kept_on' => $this->time()] : ['enabled' => false];
        $this->store($raw);
        if ($keep) {
            $this->db?->audit('admin', 'mcp', 'kept on: the site already had assistants', null);
        }
        return $raw;
    }

    /** Any bridge token, signed-in app or app credentials. */
    public function hasAssistants(): bool
    {
        if ((new Tokens($this->app->varDir . '/tokens.json'))->all() !== []) {
            return true;
        }
        $db = $this->db;
        if ($db === null) {
            if (!is_file($this->app->databaseFile())) {
                return false;
            }
            $db = new Database($this->app->databaseFile());
        }
        return (int) $db->run('SELECT (SELECT COUNT(*) FROM oauth_grants) + (SELECT COUNT(*) FROM oauth_clients WHERE dynamic = 0)')->fetchColumn() > 0;
    }

    private function time(): int
    {
        return $this->now ?? time();
    }
}
