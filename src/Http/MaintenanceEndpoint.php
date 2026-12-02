<?php

declare(strict_types=1);

namespace Lou\Http;

use Lou\App;
use Lou\Build\Maintenance;

/**
 * Entry point used by public/<endpoint_dir>/maintenance.php. Visitors never reach it: the maintenance page itself
 * is static (see Build\Maintenance). Only people signed in to the admin open it, through the site link in the
 * admin's top bar: for a valid signed link (?pass=…) it sets the cookie that the web server's rule lets through,
 * then goes to the home page.
 */
final class MaintenanceEndpoint
{
    public function __construct(private readonly App $app, private readonly ?int $now = null)
    {
    }

    public static function run(string $root): void
    {
        try {
            $app = new App($root);
            $https = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true) || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
            (new self($app))->handle($_GET, $https)->send();
        } catch (\Throwable $e) {
            @file_put_contents($root . '/var/error.log', gmdate('c') . ' maintenance.php: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n", FILE_APPEND | LOCK_EX);
            Response::redirect('/')->send();
        }
    }

    /** @param array<string, mixed> $query */
    public function handle(array $query, bool $https): Response
    {
        $m = new Maintenance($this->app, $this->now);
        $m->heal();
        $state = $m->state();
        $exp = $m->passExpiry(is_string($query['pass'] ?? null) ? $query['pass'] : '');
        if ($exp === null || !$state['on']) {
            return Response::redirect('/');
        }
        return new Response(303, '', ['Location' => '/', 'Set-Cookie' => Maintenance::COOKIE . '=' . $state['key'] . '; Expires='
            . gmdate('D, d M Y H:i:s', $exp) . ' GMT; Path=/; HttpOnly; SameSite=Lax' . ($https ? '; Secure' : '')]);
    }
}
