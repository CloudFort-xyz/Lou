<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\App;
use Lou\Bridge\McpSwitch;
use Lou\Build\ErrorPages;
use Lou\Build\Maintenance;
use Lou\Content\Page;
use Lou\Content\Workspace;
use Lou\Db\Database;
use Lou\Http\Request;
use Lou\Http\Response;
use Lou\Support\Fs;
use Lou\Support\Html;

/**
 * What <endpoint_dir>/bar.php serves (see AdminBar): the Admin bar plugin's endpoint hands requests here, and run() is
 * what the bar.php of sites built before the bar became a plugin calls, until their next build. Visitors never reach it: the web server only
 * sends page requests here when they carry the admin bar cookie. It answers three things:
 *
 *   - a page of the live site: the same static file, with the bar added when the cookie is valid (otherwise the
 *     plain file, and the cookie is removed). Never cached: Cache-Control private, no-store.
 *   - ?pass=<token>: the admin's site link when the admin is on an unrelated domain. Sets the cookie on the site
 *     address and goes home (or on to maintenance.php when the site is down for maintenance).
 *   - ?hide=1: the bar's "Hide the bar" link. Removes the cookie until the next admin page sets it again.
 */
final class BarEndpoint
{
    public function __construct(private readonly App $app, private readonly ?int $now = null)
    {
    }

    public static function run(string $root): void
    {
        \Lou\Problems\ErrorHandler::install($root, 'bar');
        try {
            $app = new App($root);
            (new self($app))->handle(Request::fromGlobals())->send();
        } catch (\Throwable $e) {
            (new \Lou\Problems\ProblemLog($root))->exception('bar', $e);
            Response::redirect('/')->send();
        }
    }

    public function handle(Request $req): Response
    {
        $bar = new AdminBar($this->app, $this->now);
        $https = $req->https || str_starts_with(strtolower((string) $this->app->config['base_url']), 'https://');
        if (isset($req->query['pass'])) {
            return $this->handOver($bar, (string) (is_string($req->query['pass']) ? $req->query['pass'] : ''), $req, $https);
        }
        if (isset($req->query['hide'])) {
            $back = is_string($req->query['back'] ?? null) ? $req->query['back'] : '/';
            $back = preg_match('#^/(?![/\\\\])[^\s\\\\]*$#', $back) ? $back : '/';
            return new Response(303, '', ['Location' => $back, 'Set-Cookie' => $this->clearing($bar, $req, $https)]);
        }

        $file = $this->file($req->path);
        if ($file === null) {
            return ErrorPages::response($this->app, 404);
        }
        $html = (string) file_get_contents($file);
        $headers = ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'private, no-store', 'Vary' => 'Cookie'];
        $token = AdminBar::fromRequest($req);
        $user = $token !== '' && $bar->enabled() ? $bar->verify($token) : null;
        if ($user === null) {
            // a stale or forged cookie gets the plain page, and loses the cookie so the next request is static again
            return new Response(200, $req->method === 'HEAD' ? '' : $html, $headers + ($token !== '' ? ['Set-Cookie' => $this->clearing($bar, $req, $https)] : []));
        }
        $users = new Users($this->app->varDir . '/users.json');
        $prefs = $users->prefs($user);
        if ($prefs->adminBar === 'off') {
            return new Response(200, $req->method === 'HEAD' ? '' : $html, $headers);
        }
        $html = AdminBar::inject($html, $this->render($user, (string) $users->role($user), $prefs, $req), $this->app->endpoint('bar.css'));
        return new Response(200, $req->method === 'HEAD' ? '' : $html, $headers);
    }

    /** The admin's site link from an unrelated domain: sets the cookie here, then goes on. */
    private function handOver(AdminBar $bar, string $token, Request $req, bool $https): Response
    {
        $m = is_string($req->query['m'] ?? null) ? $req->query['m'] : '';
        // maintenance.php checks its own pass; here it only has to look like one
        $to = preg_match('/^\d{1,12}\.[a-f0-9]{64}$/', $m) ? $this->app->endpoint('maintenance.php') . '?pass=' . $m : '/';
        $headers = ['Location' => $to];
        if ($bar->enabled() && $bar->verify($token) !== null) {
            // and a Lou 0.9.0 cookie goes (its parent-domain copy reached every subdomain)
            $headers['Set-Cookie'] = [AdminBar::cookie($token, (int) strtok($token, '.'), $https), ...$bar->clearLegacy($req, $https)];
        }
        return new Response(303, '', $headers);
    }

    /** Removes the cookie (only ever set for this host), and a Lou 0.9.0 one that holds a token of ours. */
    private function clearing(AdminBar $bar, Request $req, bool $https): array
    {
        return [AdminBar::clear($https), ...$bar->clearLegacy($req, $https)];
    }

    /** The static file of the live site for a URL path, or null when there is none (or it isn't a page). */
    public function file(string $path): ?string
    {
        $path = rawurldecode($path);
        // no dot segments, no dot files, no backslashes or NUL bytes
        if (!str_starts_with($path, '/') || preg_match('#(^|/)\.|[\\\\\x00]#', $path)) {
            return null;
        }
        $endpoint = $this->app->endpoint();
        if ($path === $endpoint || str_starts_with($path, $endpoint . '/')) {
            return null;
        }
        $rel = str_ends_with($path, '/') ? $path . 'index.html' : $path;
        if (!str_ends_with($rel, '.html')) {
            return null;
        }
        $base = realpath($this->app->outputDir());
        $real = realpath($this->app->outputDir() . $rel);
        if ($base === false || $real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real)) {
            return null;
        }
        return $real;
    }

    /** The page id and language at a URL path, from the live build's URL list (var/manifest.json), or null. */
    public function pageAt(string $path): ?array
    {
        $path = rawurldecode($path);
        $path = (string) preg_replace('#/index\.html$#', '/', $path);
        $file = $this->app->varDir . '/manifest.json';
        foreach (is_file($file) ? Fs::readJson($file) : [] as $key => $url) {
            if ($url === $path && str_contains((string) $key, '|')) {
                [$id, $lang] = explode('|', (string) $key, 2);
                return ['id' => Page::stripPageNo($id), 'lang' => $lang];
            }
        }
        return null;
    }

    /** The bar's HTML for this user and page. */
    public function render(string $user, string $role, Prefs $prefs, Request $req): string
    {
        $lang = (string) ($this->app->config['admin_language'] ?? '');
        $t = I18n::load($prefs->lang ?: (isset(I18n::LANGUAGES[$lang]) ? $lang : '') ?: (I18n::negotiate($req->header('accept-language')) ?? 'en'));
        $origin = (new AdminAccess($this->app))->origin();
        $admin = $origin . $this->app->adminPath();
        $page = $this->pageAt($req->path);
        $mcpOn = false;
        if (Users::atLeast($role, 'editor')) {
            try {
                $mcpOn = (new McpSwitch($this->app, new Database($this->app->databaseFile()), $this->now))->state()['enabled'];
            } catch (\Throwable) {
                $mcpOn = false;   // the bar is a convenience: a database problem must not take the page down
            }
        }
        $vars = [
            'e'           => static fn (mixed $s): string => Html::escape((string) $s),
            't'           => $t,
            'user'        => $user,
            'role'        => $role,
            'admin'       => $admin,
            'icon'        => $this->app->endpoint('icon.svg'),
            'editUrl'     => $page !== null ? $admin . '?' . http_build_query(['r' => 'edit', 'page' => $page['id'], 'lang' => $page['lang']], '', '&', PHP_QUERY_RFC3986) : null,
            'staged'      => count(Workspace::staging($this->app)->changedFiles()),
            'drafted'     => count(Workspace::draft($this->app, "user:$user")->changedFiles()),
            'maintenance' => (new Maintenance($this->app, $this->now))->isOn(),
            'mcpOn'       => $mcpOn,
            'hideUrl'     => $this->app->endpoint('bar.php') . '?' . http_build_query(['hide' => 1, 'back' => $req->path ?: '/'], '', '&', PHP_QUERY_RFC3986),
        ];
        $render = static function (string $__file, array $__vars): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            require $__file;
            return (string) ob_get_clean();
        };
        return trim($render(__DIR__ . '/views/site-bar.php', $vars));
    }
}
