<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\App;
use Lou\Content\Page;
use Lou\Content\Seo;
use Lou\Content\Site;
use Lou\Env;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\Support\Html;
use Lou\View;

/**
 * Maintenance mode: takes the public site down for visitors for a while (Admin → top bar, `php lou maintenance`).
 *
 * Everything visitors get is static. Every live build writes a marked region into the web root's .htaccess
 * (stubs/.htaccess, `# LOU:MAINTENANCE`). While maintenance mode is on, that region rewrites every request outside
 * the endpoint folder, assets/ and .well-known/ to <endpoint>/m/<lang>/, a folder holding the maintenance page and
 * an .htaccess that answers with status 503 (ErrorDocument = that page) and a Retry-After header. Search engines
 * keep the pages and come back later, unlike with a 404. Turning it on or off rewrites only that region and the
 * m/ folder in the live site, so it takes effect at once and needs no publish. No PHP runs for visitors.
 *
 * - The page is rendered in the site's design: templates/maintenance.php, or templates/error.php, or a plain page.
 * - People signed in to the admin get past it with a cookie holding a random key that the rule names; the key is
 *   new every time maintenance mode is turned on. maintenance.php hands the cookie out for a signed, short-lived
 *   link from the admin (see pass()), so it works on a separate admin address too. It is the only PHP involved,
 *   and only admins open it.
 * - With an end time the rule also checks %{TIME} (the web server's local time), so it stops matching by itself,
 *   without cron. The admin, the CLI and the next publish then tidy it away (heal()).
 *
 * State: var/maintenance.json (a server setting: site files and assistants can't change it).
 */
final class Maintenance
{
    public const START = '# LOU:MAINTENANCE-START';
    public const END = '# LOU:MAINTENANCE-END';
    /** Retry-After when no end time is set. */
    public const RETRY_DEFAULT = 3600;
    /** How long a pass to see the site stays valid (the admin's own session lasts at most this long too). */
    public const PASS_TTL = 43200;

    /** Lou's wording, used when the site's strings don't have it. Other languages get the English text. */
    private const DEFAULTS = [
        'en' => ['We’ll be back soon', 'The site is down for maintenance for a short while. Please come back a little later.'],
        'hu' => ['Hamarosan visszatérünk', 'Az oldalt rövid ideig karbantartjuk. Kérjük, nézzen vissza egy kicsit később.'],
    ];

    public function __construct(private readonly App $app, private readonly ?int $now = null)
    {
    }

    // ---------------------------------------------------------------- state

    public function file(): string
    {
        return $this->app->varDir . '/maintenance.json';
    }

    /**
     * What var/maintenance.json says. 'on' is false once the end time has passed (see expired()).
     * @return array{on: bool, since: int, until: ?int, by: string, messages: array<string, string>, key: string}
     */
    public function state(): array
    {
        $d = is_file($this->file()) ? json_decode((string) file_get_contents($this->file()), true) : null;
        $d = is_array($d) ? $d : [];
        $until = isset($d['until']) && is_int($d['until']) ? $d['until'] : null;
        $messages = [];
        foreach ((array) ($d['messages'] ?? []) as $lang => $text) {
            if (is_string($lang) && is_string($text) && trim($text) !== '') {
                $messages[$lang] = $text;
            }
        }
        return [
            'on'       => !empty($d['on']) && ($until === null || $until > $this->time()),
            'since'    => (int) ($d['since'] ?? 0),
            'until'    => $until,
            'by'       => (string) ($d['by'] ?? ''),
            'messages' => $messages,
            'key'      => is_string($d['key'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $d['key']) ? $d['key'] : '',
        ];
    }

    public function isOn(): bool
    {
        return $this->state()['on'];
    }

    /** On in the file, but the end time has passed: the next look at it turns it off (see heal()). */
    public function expired(): bool
    {
        $d = is_file($this->file()) ? json_decode((string) file_get_contents($this->file()), true) : null;
        return is_array($d) && !empty($d['on']) && !$this->state()['on'];
    }

    /** Turns an expired maintenance mode off. Returns true when it did. */
    public function heal(): bool
    {
        if (!$this->expired()) {
            return false;
        }
        $this->turnOff();
        return true;
    }

    /**
     * Turns maintenance mode on, or changes its end time and message while it is on.
     * @param ?int                  $until    Unix time when the site comes back by itself, null = until turned off
     * @param array<string, string> $messages per language; empty = the site's own text (strings maintenance.text)
     */
    public function turnOn(string $by, ?int $until, array $messages = []): void
    {
        if ($until !== null && $until <= $this->time()) {
            throw new LouException('The end time has already passed.');
        }
        $languages = (array) $this->app->config['languages'];
        $clean = [];
        foreach ($messages as $lang => $text) {
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));
            if (in_array($lang, $languages, true) && $text !== '') {
                $clean[$lang] = mb_substr($text, 0, 1000);
            }
        }
        $was = $this->state();
        $keep = $was['on'] && $was['key'] !== '';
        Fs::writeJson($this->file(), ['on' => true, 'since' => $keep ? $was['since'] : $this->time(), 'until' => $until,
            'by' => $keep && $was['by'] !== '' ? $was['by'] : $by, 'messages' => $clean,
            // the admins' cookie: a new key each time, so an old cookie never gets past a later maintenance
            'key' => $keep ? $was['key'] : bin2hex(random_bytes(16))]);
        $this->writePages(Site::load($this->app), $this->app->outputDir());
        $this->apply();
    }

    public function turnOff(): void
    {
        $was = is_file($this->file()) ? (json_decode((string) file_get_contents($this->file()), true) ?: []) : [];
        // keep the messages, so turning it on again offers the same text
        Fs::writeJson($this->file(), ['on' => false, 'messages' => (array) ($was['messages'] ?? [])]);
        $this->apply();
        Fs::removeDir($this->app->outputDir() . $this->app->endpoint('m'));
    }

    // ---------------------------------------------------------------- .htaccess

    /** The marked region for the web root's .htaccess, with the rules while maintenance mode is on. */
    public function region(): string
    {
        $state = $this->state();
        if (!$state['on'] || $state['key'] === '') {
            return self::START . "\n    # (maintenance mode is off)\n    " . self::END;
        }
        $dir = (string) $this->app->config['endpoint_dir'];
        $conds = "    RewriteCond %{ENV:REDIRECT_STATUS} ^\$\n"
            . "    RewriteCond %{HTTP_COOKIE} !(^|;\\s*)" . self::COOKIE . "={$state['key']}(;|\$)\n"
            . ($state['until'] !== null ? '    RewriteCond %{TIME} <' . $this->serverTime($state['until']) . "\n" : '');
        $out = "    # Maintenance mode is on: visitors get the maintenance page (status 503), people signed in to the admin\n"
            . "    # (with the cookie) see the site. Turned on and off in the admin, which rewrites only this part.\n";
        $default = (string) $this->app->config['default_language'];
        foreach ((array) $this->app->config['languages'] as $lang) {
            if ($lang !== $default || $this->app->config['prefix_default']) {
                $out .= $conds . '    RewriteRule ^' . preg_quote((string) $lang, '/') . "(/|\$) $dir/m/$lang/ [L]\n";
            }
        }
        $out .= $conds . '    RewriteRule !^(' . preg_quote($dir, '/') . "/|assets/|\\.well-known/) $dir/m/$default/ [L]\n";
        return self::START . "\n" . $out . '    ' . self::END;
    }

    /**
     * The admins' cookie. Neutral: it doesn't say which software runs the site. No __Host- prefix: nginx can't name
     * a cookie with a dash in its $cookie_ variables. It has no Domain, so it stays on this exact host anyway.
     */
    public const COOKIE = 'pass';

    /**
     * $at as %{TIME} shows it: YYYYMMDDHHMMSS in the web server's local time zone. PHP's own default zone can be set
     * differently in php.ini, so the system zone (TZ, /etc/localtime) is preferred.
     */
    public function serverTime(int $at): string
    {
        $zone = getenv('TZ') ?: '';
        if ($zone === '' && is_link('/etc/localtime')) {
            $zone = (string) preg_replace('#^.*/zoneinfo/#', '', (string) readlink('/etc/localtime'));
        }
        try {
            $tz = new \DateTimeZone($zone !== '' ? ltrim($zone, ':') : date_default_timezone_get());
        } catch (\Exception) {
            $tz = new \DateTimeZone(date_default_timezone_get());
        }
        return (new \DateTimeImmutable('@' . $at))->setTimezone($tz)->format('YmdHis');
    }

    /** $htaccess with its maintenance region replaced, or null when it has none (built by an older Lou). */
    public static function replaceRegion(string $htaccess, string $region): ?string
    {
        $re = '/' . preg_quote(self::START, '/') . '.*?' . preg_quote(self::END, '/') . '/s';
        if (!preg_match($re, $htaccess)) {
            return null;
        }
        return (string) preg_replace_callback($re, static fn (): string => $region, $htaccess, 1);
    }

    /**
     * Puts the current state into the live .htaccess. A site built before maintenance mode existed has no region
     * yet, so it is rebuilt once (from the live content, like Admin → Updates → Rebuild).
     */
    private function apply(): void
    {
        $file = $this->app->outputDir() . '/.htaccess';
        $now = is_file($file) ? (string) file_get_contents($file) : '';
        $new = self::replaceRegion($now, $this->region());
        if ($new === null) {
            (new Builder(new App($this->app->root)))->build();
            return;
        }
        if ($new !== $now) {
            // write next to it and rename: the web server never reads a half-written file
            $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
            Fs::write($tmp, $new);
            @chmod($tmp, 0644);
            if (!rename($tmp, $file)) {
                @unlink($tmp);
                throw new LouException("Cannot write $file");
            }
        }
    }

    // ---------------------------------------------------------------- the page visitors see

    /** @return array{title: string, text: string} the wording before the admin's own message */
    public function defaults(Site $site, string $lang): array
    {
        $d = self::DEFAULTS[$lang] ?? self::DEFAULTS['en'];
        return [
            'title' => $site->string($lang, 'maintenance.title') ?? $d[0],
            'text'  => $site->string($lang, 'maintenance.text') ?? $d[1],
        ];
    }

    /** The maintenance page of one language, in the site's design when it has a template for it. */
    public function render(Site $site, string $lang): string
    {
        $s = $this->defaults($site, $lang);
        $s['text'] = $this->state()['messages'][$lang] ?? $s['text'];
        foreach (['maintenance', 'error'] as $template) {
            if (is_file($this->app->siteDir . "/templates/$template.php")) {
                // error.php (the error pages' template) also expects a status and the home link's text
                $fields = $s + ['status' => 503, 'home' => $site->string($lang, 'error.home') ?? ''];
                $page = new Page(Page::MAINTENANCE, $lang, '', $s['title'], '', '', $template, null, $fields,
                    ['title' => $s['title'], 'noindex' => true, 'fields' => $fields]);
                return (new View($site, $page))->render();
            }
        }
        $e = static fn (string $v): string => Html::escape($v);
        $name = (new Seo($site))->siteName($lang);
        return "<!doctype html>\n<html lang=\"{$e($lang)}\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . '<title>' . $e($s['title']) . ($name !== '' ? ' | ' . $e($name) : '') . "</title>\n"
            . '<link rel="stylesheet" href="' . $e($this->app->endpoint('message.css') . '?v=' . App::VERSION) . "\">\n</head>\n<body>\n<main>\n"
            . ($name !== '' ? "<p>{$e($name)}</p>\n" : '')
            . "<h1>{$e($s['title'])}</h1>\n<p>{$e($s['text'])}</p>\n</main>\n</body>\n</html>\n";
    }

    /**
     * Writes the maintenance page of every language, with the .htaccess that answers 503, into <endpoint>/m/<lang>/
     * of a web root (the live one, or a build before it is swapped in).
     */
    public function writePages(Site $site, string $webRoot): void
    {
        $base = $webRoot . $this->app->endpoint('m');
        Fs::write("$base/.htaccess", "Options -Indexes\n");
        // for nginx and Caddy, which don't read .htaccess: their one-time config only checks that these files exist
        // (see nginx() and caddy()). The second one's name is the admins' cookie value.
        Fs::write("$base/on", '');
        foreach (glob("$base/pass-*") ?: [] as $old) {
            @unlink($old);
        }
        Fs::write("$base/pass-" . $this->state()['key'], '');
        foreach ($site->languages() as $lang) {
            $web = $this->app->endpoint("m/$lang/index.html");
            Fs::write("$base/$lang/index.html", $this->render($site, $lang));
            Fs::write("$base/$lang/.htaccess", "# Generated by Lou while maintenance mode is on: everything here answers 503 with this page.\n"
                . "ErrorDocument 503 $web\n"
                . "<IfModule mod_rewrite.c>\n    RewriteEngine On\n    RewriteCond %{ENV:REDIRECT_STATUS} !=503\n    RewriteRule ^ - [R=503,L]\n</IfModule>\n"
                . "<IfModule mod_headers.c>\n    Header always set Retry-After \"{$this->retryAfter()}\"\n"
                . "    # the endpoint folder's noindex must not tell search engines to drop the site's pages\n"
                . "    Header always unset X-Robots-Tag\n</IfModule>\n");
        }
    }

    /** Retry-After: the end time as an HTTP date (so the static file stays right), else an hour in seconds. */
    public function retryAfter(): string
    {
        $until = $this->state()['until'];
        return $until === null ? (string) self::RETRY_DEFAULT : gmdate('D, d M Y H:i:s', $until) . ' GMT';
    }

    // ---------------------------------------------------------------- other web servers

    /** Path prefixes visitors still reach, for the nginx and Caddy snippets. */
    private function prefixedLanguages(): array
    {
        $default = (string) $this->app->config['default_language'];
        return array_values(array_filter((array) $this->app->config['languages'],
            fn ($l) => $l !== $default || $this->app->config['prefix_default']));
    }

    /**
     * The lines for nginx's server block (once; nginx doesn't read .htaccess). nginx only checks whether
     * <endpoint>/m/on exists and whether a file is named after the visitor's cookie, so turning maintenance mode on
     * and off needs no reload. An end time is not checked by nginx: the admin or `php lou maintenance` (e.g. from
     * cron) turns it off after that time.
     */
    public function nginx(): string
    {
        $dir = (string) $this->app->config['endpoint_dir'];
        $out = "# Maintenance mode (Lou admin → Maintenance mode). Inside server { }, before the location blocks.\n"
            . "set \$maint \"\";\n"
            . "if (-f \$document_root/$dir/m/on) { set \$maint \"on\"; }\n"
            . "if (-f \$document_root/$dir/m/pass-\$cookie_" . self::COOKIE . ") { set \$maint \"\"; }\n"
            . "if (\$uri ~ \"^/($dir|assets|\\.well-known)/\") { set \$maint \"\"; }\n"
            . "set \$maint_lang {$this->app->config['default_language']};\n";
        foreach ($this->prefixedLanguages() as $lang) {
            $out .= "if (\$uri ~ \"^/$lang(/|\$)\") { set \$maint_lang $lang; }\n";
        }
        return $out . "if (\$maint = \"on\") { return 503; }\n"
            . "error_page 503 @maintenance;\n"
            . "location @maintenance {\n"
            . "    rewrite ^ /$dir/m/\$maint_lang/index.html break;\n"
            . "    add_header Retry-After " . self::RETRY_DEFAULT . " always;\n"
            . "    add_header Cache-Control \"no-store\" always;\n"
            . "}\n";
    }

    /** The same for a Caddyfile site block (once). Caddy checks the same two files. */
    public function caddy(): string
    {
        $dir = (string) $this->app->config['endpoint_dir'];
        $out = "# Maintenance mode (Lou admin → Maintenance mode). Inside the site block, before file_server.\n"
            . "@maintenance {\n"
            . "    file /$dir/m/on\n"
            . "    not file /$dir/m/pass-{http.request.cookie." . self::COOKIE . "}\n"
            . "    not path /$dir/* /assets/* /.well-known/*\n"
            . "}\n"
            . "handle @maintenance {\n"
            . "    header Retry-After " . self::RETRY_DEFAULT . "\n"
            . "    header Cache-Control no-store\n";
        foreach ($this->prefixedLanguages() as $lang) {
            $out .= "    @maintenance_$lang path /$lang /$lang/*\n    rewrite @maintenance_$lang /$dir/m/$lang/index.html\n";
        }
        return $out . "    rewrite * /$dir/m/{$this->app->config['default_language']}/index.html\n"
            . "    file_server {\n        status 503\n    }\n"
            . "}\n";
    }

    // ---------------------------------------------------------------- passes for signed-in people

    /** A signed pass to see the site while it is down: "<expiry>.<signature>". The admin hands it out. */
    public function pass(int $ttl = self::PASS_TTL): string
    {
        $exp = $this->time() + $ttl;
        return $exp . '.' . $this->sign($exp);
    }

    /** The expiry of a valid pass, or null. */
    public function passExpiry(string $pass): ?int
    {
        if (!preg_match('/^(\d{1,12})\.([a-f0-9]{64})$/', $pass, $m)) {
            return null;
        }
        $exp = (int) $m[1];
        return $exp > $this->time() && $exp <= $this->time() + self::PASS_TTL && hash_equals($this->sign($exp), $m[2]) ? $exp : null;
    }

    private function sign(int $exp): string
    {
        return hash_hmac('sha256', "maintenance-pass|$exp", Env::load($this->app)->appKey());
    }

    private function time(): int
    {
        return $this->now ?? time();
    }
}
