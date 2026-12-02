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
 * The pages are static, so the switch lives in the web root's .htaccess. Every live build writes a marked region
 * into it (stubs/.htaccess, `# LOU:MAINTENANCE`). While maintenance mode is on, that region holds a rewrite rule
 * that sends every request outside the endpoint folder, assets/ and .well-known/ to maintenance.php in the
 * endpoint folder. Turning it on or off only rewrites that region of the live file, so it takes effect at once
 * and needs no publish. When it is off, nothing runs per request.
 *
 * maintenance.php answers visitors with status 503 and Retry-After (search engines keep the pages and come back
 * later, unlike a 404), and the page rendered here in the site's design: templates/maintenance.php, or
 * templates/error.php, or a plain page. People who are signed in to the admin get a pass (a signed cookie, see
 * pass()) and see the live site as usual. Previews, forms and the admin live in the endpoint folder and keep
 * working.
 *
 * State: var/maintenance.json (a server setting: site files and assistants can't change it). With an end time the
 * site comes back by itself: the first request after it turns maintenance mode off again.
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
     * @return array{on: bool, since: int, until: ?int, by: string, messages: array<string, string>}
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
        Fs::writeJson($this->file(), ['on' => true, 'since' => $was['on'] ? $was['since'] : $this->time(), 'until' => $until,
            'by' => $was['on'] && $was['by'] !== '' ? $was['by'] : $by, 'messages' => $clean]);
        $this->writePages(Site::load($this->app));
        $this->apply();
    }

    public function turnOff(): void
    {
        $was = is_file($this->file()) ? (json_decode((string) file_get_contents($this->file()), true) ?: []) : [];
        // keep the messages, so turning it on again offers the same text
        Fs::writeJson($this->file(), ['on' => false, 'messages' => (array) ($was['messages'] ?? [])]);
        $this->apply();
    }

    // ---------------------------------------------------------------- .htaccess

    /** The marked region for the web root's .htaccess, with the rule while maintenance mode is on. */
    public function region(): string
    {
        $dir = preg_quote((string) $this->app->config['endpoint_dir'], '/');
        $body = $this->isOn()
            ? "    # Maintenance mode is on: visitors get the maintenance page (status 503); the endpoint folder, assets and\n"
                . "    # certificate checks stay reachable. Turned on and off in the admin, which rewrites only this part.\n"
                . "    RewriteCond %{ENV:REDIRECT_STATUS} ^\$\n"
                . "    RewriteRule !^($dir/|assets/|\\.well-known/) $dir/maintenance.php [L]\n"
            : "    # (maintenance mode is off)\n";
        return self::START . "\n" . $body . '    ' . self::END;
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

    /** Folder of the rendered pages (outside the web root: only maintenance.php reads them). */
    public function pagesDir(): string
    {
        return $this->app->varDir . '/maintenance';
    }

    /** Renders the page of every language. Called when turned on, when the message changes and after every live build. */
    public function writePages(Site $site): void
    {
        foreach ($site->languages() as $lang) {
            Fs::write($this->pagesDir() . "/$lang.html", $this->render($site, $lang));
        }
    }

    /** The rendered page for a request path: the language whose folder it is in, else the default language. */
    public function pageFor(string $path): string
    {
        $languages = (array) $this->app->config['languages'];
        $lang = (string) $this->app->config['default_language'];
        if (preg_match('#^/([a-z]{2,3}(?:-[a-z0-9]+)?)(/|$)#i', $path, $m) && in_array($m[1], $languages, true)) {
            $lang = $m[1];
        }
        $file = $this->pagesDir() . "/$lang.html";
        if (!is_file($file)) {
            $this->writePages(Site::load($this->app));
        }
        return (string) file_get_contents($file);
    }

    /** Seconds for Retry-After: until the end time, else an hour. */
    public function retryAfter(): int
    {
        $until = $this->state()['until'];
        return $until === null ? self::RETRY_DEFAULT : max(60, $until - $this->time());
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
