<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\App;
use Lou\Build\ErrorPages;
use Lou\Db\Database;
use Lou\Http\Request;
use Lou\Http\Response;

/** Entry point used by public/<endpoint_dir>/admin.php (and by oauth.php for an assistant's sign-in). */
final class Endpoint
{
    /** @param bool $oauthFlow true when oauth.php shows the sign-in and consent screens (see AdminApp) */
    public static function run(string $root, bool $oauthFlow = false): void
    {
        $app = null;
        try {
            $app = new App($root);
            // also true when the site address is https:// but TLS ends at a proxy or CDN in front of PHP, so the
            // cookie is Secure (and __Host-) there as well. (X-Forwarded-Proto is not trusted: a visitor can send it.)
            $https = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
                || ($app->baseUrlConfigured() && str_starts_with(strtolower((string) $app->config['base_url']), 'https://'));
            $session = new NativeSession($app->varDir . '/sessions', $https);
            $admin = new AdminApp($app, new Database($app->databaseFile()), $session, null, $oauthFlow);
            $admin->handle(Request::fromGlobals())->send();
            self::after($app, $root);
        } catch (\Throwable $e) {
            @file_put_contents($root . '/var/error.log', gmdate('c') . ' admin.php: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n", FILE_APPEND | LOCK_EX);
            // the site's 500 page (details stay in var/error.log)
            ($app !== null ? ErrorPages::response($app, 500)
                : Response::html(500, '<!doctype html><title>Error</title><p>Something went wrong. Please try again in a few minutes.</p>'))->send();
        }
    }

    /** After the response: previews a publish or a submit marked out of date (Previews::afterResponse). Errors only go to the log. */
    public static function after(App $app, string $root): void
    {
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();   // or the person's next click waits for these builds on the session lock
            }
            Previews::afterResponse(new App($root));   // read again: the request may have changed settings (endpoint_dir)
        } catch (\Throwable $e) {
            @file_put_contents($root . '/var/error.log', gmdate('c') . ' preview rebuild: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}
