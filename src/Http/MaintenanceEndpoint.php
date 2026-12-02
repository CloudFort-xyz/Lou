<?php

declare(strict_types=1);

namespace Lou\Http;

use Lou\App;
use Lou\Build\Maintenance;

/**
 * Entry point used by public/<endpoint_dir>/maintenance.php. It only runs while maintenance mode is on: the web
 * root's .htaccess then rewrites page requests here (see Build\Maintenance).
 *
 * - Visitors get the maintenance page with status 503 and Retry-After.
 * - People with a pass (a signed cookie the admin hands out through ?pass=…) get the page they asked for.
 * - Once the end time has passed, maintenance mode is turned off and everyone gets the page they asked for.
 * - Opened directly: ?pass=… sets the cookie and goes to the home page, ?show shows the maintenance page.
 */
final class MaintenanceEndpoint
{
    /** Types of the files a build writes outside assets/ (pages, sitemap, robots.txt, the IndexNow key, icons). */
    private const TYPES = [
        'html' => 'text/html; charset=utf-8', 'xml' => 'application/xml; charset=utf-8', 'txt' => 'text/plain; charset=utf-8',
        'json' => 'application/json', 'ico' => 'image/x-icon', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'webp' => 'image/webp',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'pdf' => 'application/pdf', 'webmanifest' => 'application/manifest+json',
    ];

    public function __construct(private readonly App $app, private readonly ?int $now = null)
    {
    }

    public static function run(string $root): void
    {
        try {
            $app = new App($root);
            $https = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true) || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
            (new self($app))->handle(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), (string) ($_SERVER['REQUEST_URI'] ?? '/'), $_GET, $_COOKIE, $https)->send();
        } catch (\Throwable $e) {
            @file_put_contents($root . '/var/error.log', gmdate('c') . ' maintenance.php: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n", FILE_APPEND | LOCK_EX);
            (new Response(503, '<!doctype html><title>Service unavailable</title><p>Please try again in a few minutes.</p>',
                ['Content-Type' => 'text/html; charset=utf-8', 'Retry-After' => (string) Maintenance::RETRY_DEFAULT]))->send();
        }
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $cookies
     */
    public function handle(string $method, string $uri, array $query, array $cookies, bool $https): Response
    {
        $m = new Maintenance($this->app, $this->now);
        $path = '/' . ltrim((string) parse_url($uri, PHP_URL_PATH), '/');
        $cookie = self::cookieName($https);

        if ($path === $this->app->endpoint('maintenance.php') || str_starts_with($path, $this->app->endpoint() . '/')) {
            // opened directly: hand out the pass, or show the maintenance page (for the admin's "see what visitors see")
            if (isset($query['show'])) {
                return $this->unavailable($m, '/');
            }
            $pass = is_string($query['pass'] ?? null) ? $query['pass'] : '';
            $exp = $m->passExpiry($pass);
            if ($exp === null) {
                return Response::redirect('/');
            }
            return new Response(303, '', ['Location' => '/', 'Set-Cookie' => "$cookie=$pass; Expires=" . gmdate('D, d M Y H:i:s', $exp)
                . ' GMT; Path=/; HttpOnly; SameSite=Lax' . ($https ? '; Secure' : '')]);
        }

        $m->heal();   // the end time has passed: the site comes back for everyone
        if ($m->isOn() && $m->passExpiry(is_string($cookies[$cookie] ?? null) ? $cookies[$cookie] : '') === null) {
            return $this->unavailable($m, $path, $method === 'HEAD');
        }
        return $this->serve($path, $method === 'HEAD');
    }

    /** Neutral name: it doesn't say which software runs the site. __Host- keeps it to this exact site address. */
    public static function cookieName(bool $https): string
    {
        return $https ? '__Host-pass' : 'pass';
    }

    private function unavailable(Maintenance $m, string $path, bool $head = false): Response
    {
        return new Response(503, $head ? '' : $m->pageFor($path), [
            'Content-Type' => 'text/html; charset=utf-8',
            'Retry-After'  => (string) $m->retryAfter(),
        ]);
    }

    /** The built file for a path, as the web server would have served it; the not-found page when there is none. */
    private function serve(string $path, bool $head): Response
    {
        $root = realpath($this->app->outputDir());
        $rel = rawurldecode($path);
        if ($root === false || str_contains($rel, "\0") || preg_match('#(^|/)\.#', $rel)) {
            return $this->notFound($root ?: '', $head);
        }
        $file = $root . $rel;
        if (is_dir($file)) {
            if (!str_ends_with($rel, '/')) {
                return new Response(301, '', ['Location' => $path . '/']);
            }
            $file .= '/index.html';
        }
        $real = realpath($file);
        $ext = strtolower(pathinfo((string) $real, PATHINFO_EXTENSION));
        if ($real === false || !is_file($real) || !str_starts_with($real, $root . '/') || !isset(self::TYPES[$ext])) {
            return $this->notFound($root, $head);
        }
        return new Response(200, $head ? '' : (string) file_get_contents($real), ['Content-Type' => self::TYPES[$ext]]);
    }

    private function notFound(string $root, bool $head): Response
    {
        $file = $root . '/404.html';
        $html = $root !== '' && is_file($file) ? (string) file_get_contents($file) : '<!doctype html><title>Not found</title><p>Not found</p>';
        return Response::html(404, $head ? '' : $html);
    }
}
