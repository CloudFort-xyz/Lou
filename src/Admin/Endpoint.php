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
        \Lou\Problems\ErrorHandler::install($root, 'admin');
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
            (new \Lou\Problems\ProblemLog($root))->exception('admin', $e);
            // the site's 500 page (details go to the problem log, Dashboard → Site health)
            ($app !== null ? ErrorPages::response($app, 500)
                : Response::html(500, '<!doctype html><title>Error</title><p>Something went wrong. Please try again in a few minutes.</p>'))->send();
        }
    }

    /**
     * After the response: previews a publish or a submit marked out of date (Previews::afterResponse), then a due
     * problem report email. Errors only go to the problem log.
     */
    public static function after(App $app, string $root): void
    {
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();   // or the person's next click waits for these builds on the session lock
            }
            Previews::afterResponse(new App($root));   // read again: the request may have changed settings (endpoint_dir)
        } catch (\Throwable $e) {
            (new \Lou\Problems\ProblemLog($root))->exception('preview', $e, 'preview-failed');
        }
        // a report email that is due (Dashboard → Site health → Reporting), after the person's page is out
        \Lou\Problems\Reporter::sendDue($root);
    }
}
