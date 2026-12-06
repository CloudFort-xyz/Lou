<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\ArraySession;
use Lou\Admin\Users;
use Lou\App;
use Lou\Bridge\OAuthServer;
use Lou\Build\Builder;
use Lou\Build\ErrorPages;
use Lou\Db\Database;
use Lou\Http\Request;
use Lou\Support\Fs;

/** Turn on a secret admin address and return a logged-in admin for it. */
function secret_admin(string $slug = 'k3jx9q2mzt7v4pw8ra1c', ?string $user = 'bence'): array
{
    [, , $app, $db] = admin_setup();
    $file = $app->varDir . '/settings.json';
    Fs::writeJson($file, ['admin_slug' => $slug] + (is_file($file) ? Fs::readJson($file) : []));
    $app = new App($app->root);
    $session = new ArraySession($user === null ? [] : ['user' => $user, 'role' => 'admin', 'sv' => (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion($user), 'started' => time(), 'seen' => time(), 'csrf' => 'tok']);
    return [new AdminApp($app, $db, $session), $session, $app, $db];
}

/** An admin request to a given web path (what the browser asked for, before .htaccess rewrote it). */
function path_req(string $method, string $path, array $query = [], array $post = [], string $accept = 'text/html'): Request
{
    if ($method === 'POST') {
        $post += ['_csrf' => 'tok'];
    }
    return new Request($method, $query, $post, ['host' => 'example.com', 'accept' => $accept], '203.0.113.9', 0, [], '', true, $path);
}

test('error pages: 403, 500 and 503 in every language use the site\'s error template; ErrorDocument points at them', function () {
    $root = install();
    (new Builder(new App($root)))->build();
    $out = "$root/public";
    $hu = (string) file_get_contents("$out/403.html");
    contains($hu, 'Hozzáférés megtagadva', 'the site\'s Hungarian wording');
    contains($hu, '<p class="error-status">403</p>');
    contains($hu, '/assets/css/site.css', 'inside the site\'s layout, so it looks like the site');
    contains($hu, '<meta name="robots" content="noindex">', 'never indexed');
    check(!str_contains($hu, 'rel="canonical"'), 'no canonical link to a page that does not exist');
    contains((string) file_get_contents("$out/en/500.html"), 'Something went wrong');
    contains((string) file_get_contents("$out/en/503.html"), 'Temporarily unavailable');
    contains((string) file_get_contents("$out/404.html"), 'Az oldal nem található', 'the 404 page is still the editable not-found page');
    foreach (['403.html', '500.html', '503.html', '404.html'] as $f) {
        check(!preg_match('/\bLou\b|LiteSpeed|Apache/', (string) file_get_contents("$out/$f")), "$f names the software");
    }
    $htaccess = (string) file_get_contents("$out/.htaccess");
    foreach (['403 /403.html', '404 /404.html', '410 /404.html', '500 /500.html', '503 /503.html'] as $line) {
        contains($htaccess, "ErrorDocument $line");
    }
    check(!str_contains($htaccess, 'LOU:ERROR-PAGES'), 'marker replaced');
    contains((string) file_get_contents("$out/en/.htaccess"), "ErrorDocument 403 /en/403.html\n", 'English visitors get English pages');
    check(!str_contains((string) file_get_contents("$out/sitemap.xml"), '403'), 'not in the sitemap');
});

test('error pages: without an error template or not-found page, plain neutral pages with Lou\'s wording', function () {
    $root = install();
    unlink("$root/site/templates/error.php");
    Fs::removeDir("$root/site/content/pages/not-found");
    foreach (['hu', 'en'] as $lang) {
        editJson("$root/site/content/strings/$lang.json", fn (array $s) => array_filter($s, fn ($k) => !str_starts_with($k, 'error.'), ARRAY_FILTER_USE_KEY));
    }
    $app = new App($root);
    (new Builder($app))->build();
    $page = (string) file_get_contents("$root/public/500.html");
    contains($page, '<p class="error-code">500</p>');
    contains($page, 'Hiba történt', 'Lou\'s own Hungarian text');
    contains($page, 'href="/_lou/error.css?v=', 'styled by a file, with a cache-busting hash');
    contains($page, '<p class="error-site">Példa Kft.</p>');
    check(!preg_match('/\sstyle=|<style|<script|\bLou\b/', $page), 'no inline style or script (CSP), no software name');
    contains((string) file_get_contents("$root/public/en/404.html"), 'Page not found', 'a 404 page even without a not-found page');
    contains((string) file_get_contents("$root/public/en/403.html"), 'href="/en/"', 'home link of that language');
    check(is_file("$root/public/_lou/error.css"), 'stylesheet shipped');
});

test('error pages: with every language prefixed, the web root uses the default language\'s folder', function () {
    $root = install();
    $cfg = (string) file_get_contents("$root/site/config.php");
    file_put_contents("$root/site/config.php", str_replace("'prefix_default'   => false", "'prefix_default'   => true", $cfg));
    $app = new App($root);
    check($app->config['prefix_default'] === true, 'config changed');
    (new Builder($app))->build();
    contains((string) file_get_contents("$root/public/.htaccess"), 'ErrorDocument 404 /hu/404.html');
    check(is_file("$root/public/hu/503.html"), 'built in the language folder');
    check(ErrorPages::response($app, 503)->status === 503 && str_contains(ErrorPages::response($app, 503)->body, 'Átmenetileg'), 'the endpoints find it there');
});

test('error pages: the endpoints send the built page, or a plain one before the first build', function () {
    $root = install();
    $app = new App($root);
    $r = ErrorPages::response($app, 404);
    check($r->status === 404 && str_contains($r->body, 'Az oldal nem található') && str_contains($r->body, 'error.css'), 'plain fallback: ' . $r->body);
    (new Builder($app))->build();
    $r = ErrorPages::response($app, 404);
    check($r->body === file_get_contents("$root/public/404.html"), 'the built 404 page, exactly');
});

test('admin url: with a secret address only it opens the admin; admin.php and other names get the site\'s 404 page', function () {
    [$admin, , $app] = secret_admin();
    $notFound = (string) file_get_contents($app->outputDir() . '/404.html');
    foreach (['/_lou/admin.php', '/_lou/wrong-secret-name-1', '/_lou/K3JX9Q2MZT7V4PW8RA1C', ''] as $path) {
        $r = $admin->handle(path_req('GET', $path, ['r' => 'login']));
        check($r->status === 404 && $r->body === $notFound, "$path: {$r->status}");
    }
    $r = $admin->handle(path_req('POST', '/_lou/admin.php', ['r' => 'login'], ['user' => 'bence', 'password' => 'correct horse battery']));
    check($r->status === 404, 'no login through admin.php either');
    $r = $admin->handle(path_req('GET', '/_lou/k3jx9q2mzt7v4pw8ra1c', ['r' => 'pages']));
    check($r->status === 200, "secret address: {$r->status}");
    contains($r->body, 'href="/_lou/k3jx9q2mzt7v4pw8ra1c?r=dashboard"', 'links stay on the secret address');
    contains($r->body, 'data-self="/_lou/k3jx9q2mzt7v4pw8ra1c"', 'admin.js posts there too');
    contains($r->body, 'href="/_lou/admin.css"', 'assets are next to it');
    $r = $admin->handle(path_req('GET', '/_lou/k3jx9q2mzt7v4pw8ra1c/', ['r' => 'pages']));
    check($r->status === 303 && $r->headers['Location'] === '/_lou/k3jx9q2mzt7v4pw8ra1c?r=pages', 'trailing slash dropped, so relative links work');
    check($app->adminPath() === '/_lou/k3jx9q2mzt7v4pw8ra1c', 'adminPath');
    // the endpoint folder's .htaccess sends secret-shaped names to admin.php and hides the folder itself
    $ht = (string) file_get_contents($app->outputDir() . '/_lou/.htaccess');
    contains($ht, 'RewriteRule ^[a-z0-9][a-z0-9_-]{11,63}/?$ admin.php [L]');
    contains($ht, 'RewriteRule ^$ - [R=404,L]');
    // without a secret address nothing changes (installs from before 0.4)
    [$old, , $oldApp] = admin_setup();
    check($old->handle(path_req('GET', '/_lou/admin.php', ['r' => 'pages']))->status === 200 && $oldApp->adminPath() === '/_lou/admin.php', 'old address keeps working');
});

test('admin url: Security makes, sets and turns off the address, admins only, and keeps it out of the audit log', function () {
    [$admin, $session, $app, $db] = admin_setup();
    $page = $admin->handle(admin_req('GET', 'security', [], ['headers' => ['accept' => 'text/html']]));
    contains($page->body, 'The admin is at an address anyone can guess.');
    contains($page->body, 'Use a secret address');
    $r = $admin->handle(admin_req('POST', 'admin-url', ['action' => 'new'], ['headers' => ['accept' => 'text/html']]));
    $slug = (string) (Fs::readJson($app->varDir . '/settings.json')['admin_slug'] ?? '');
    check(App::validAdminSlug($slug) && strlen($slug) === 20, "random address: $slug");
    check($r->status === 303 && $r->headers['Location'] === "/_lou/$slug?r=security#admin-address", 'taken straight to the new address');
    contains((string) $session->get('flash'), "https://example.com/_lou/$slug", 'the new address is shown once more');
    check(!str_contains(json_encode($db->run('SELECT * FROM audit_log')->fetchAll()), $slug), 'not in the audit log');

    $fresh = new AdminApp(new App($app->root), $db, $session);
    $page = $fresh->handle(path_req('GET', "/_lou/$slug", ['r' => 'security']));
    contains($page->body, 'value="https://example.com/_lou/' . $slug . '"');
    contains($page->body, 'data-copy="admin-url"');
    contains($page->body, 'Make a new secret address');
    $r = $fresh->handle(path_req('POST', "/_lou/$slug", ['r' => 'admin-url'], ['action' => 'custom', 'admin_slug' => 'short'], 'application/json'));
    check($r->status === 422, 'too short');
    $r = $fresh->handle(path_req('POST', "/_lou/$slug", ['r' => 'admin-url'], ['action' => 'custom', 'admin_slug' => 'Our-Own-Secret-2026']));
    check($r->status === 303 && $r->headers['Location'] === '/_lou/our-own-secret-2026?r=security#admin-address', 'own address, lowercased');
    $fresh = new AdminApp(new App($app->root), $db, $session);
    $r = $fresh->handle(path_req('POST', '/_lou/our-own-secret-2026', ['r' => 'admin-url'], ['action' => 'off']));
    check($r->status === 303 && $r->headers['Location'] === '/_lou/admin.php?r=security#admin-address' && !isset(Fs::readJson($app->varDir . '/settings.json')['admin_slug']), 'off again');

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('POST', 'admin-url', ['action' => 'new']))->status === 403, 'admin-only');
});

test('admin url: .env.php wins over the Security page (and can turn it off), so a lost address can be recovered', function () {
    [$admin, $session, $app, $db] = secret_admin();
    file_put_contents($app->envFile(), "<?php return ['admin_slug' => 'recovered-by-ftp-42'];\n");
    $app = new App($app->root);
    check($app->adminSlug() === 'recovered-by-ftp-42' && $app->adminSlugFromEnv(), '.env.php wins');
    $admin = new AdminApp($app, $db, $session);
    $page = $admin->handle(path_req('GET', '/_lou/recovered-by-ftp-42', ['r' => 'security']));
    contains($page->body, 'can only be changed there');
    check(!str_contains($page->body, '?r=admin-url'), 'no forms to change it');
    $r = $admin->handle(path_req('POST', '/_lou/recovered-by-ftp-42', ['r' => 'admin-url'], ['action' => 'new'], 'application/json'));
    check($r->status === 422, 'refused');
    file_put_contents($app->envFile(), "<?php return ['admin_slug' => false];\n");
    check((new App($app->root))->adminPath() === '/_lou/admin.php', 'false brings back admin.php');
    file_put_contents($app->envFile(), "<?php return ['admin_slug' => 'bad'];\n");
    try {
        (new App($app->root))->adminSlug();
        check(false, 'an invalid address is an error, not silently public');
    } catch (Lou\LouException) {
    }
    // site/config.php (and so an assistant's draft) can't set it
    $cfg = (string) file_get_contents($app->siteDir . '/config.php');
    file_put_contents($app->siteDir . '/config.php', str_replace("return [\n", "return [\n    'admin_slug' => 'set-by-the-site-123',\n", $cfg));
    unlink($app->envFile());
    check((new App($app->root))->adminSlug() === 'k3jx9q2mzt7v4pw8ra1c', 'site config ignored');
});

test('admin url: the dashboard suggests a secret address on installs without one', function () {
    [$admin] = admin_setup();
    contains($admin->handle(admin_req('GET', 'dashboard', [], ['headers' => ['accept' => 'text/html']]))->body, 'Hide the admin login.');
    [$editor] = admin_setup('editor');
    check(!str_contains($editor->handle(admin_req('GET', 'dashboard', [], ['headers' => ['accept' => 'text/html']]))->body, 'Hide the admin login.'), 'admins only');
    [$secret] = secret_admin();
    check(!str_contains($secret->handle(path_req('GET', '/_lou/k3jx9q2mzt7v4pw8ra1c', ['r' => 'dashboard']))->body, 'Hide the admin login.'), 'not once it has one');
});

test('admin url: assistants sign in at oauth.php and never see the secret address', function () {
    [, , $app, $db] = secret_admin();
    $slug = 'k3jx9q2mzt7v4pw8ra1c';
    (new Users($app->varDir . '/users.json'))->add('bence', 'correct horse battery', 'admin');
    (new Lou\Bridge\McpSwitch($app, $db))->enable(0, 'test');   // off by default on a new site
    $server = new OAuthServer($app, $db);
    $reg = $server->handle(new Request('POST', ['register' => ''], [], ['content-type' => 'application/json'], '198.51.100.7', 0, [], (string) json_encode(['client_name' => 'Claude',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'none'])));
    $client = json_decode($reg->body, true)['client_id'];
    $q = ['client_id' => $client, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'response_type' => 'code', 'state' => 's1',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', 'verifier-verifier-verifier-verifier-verifier', true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256'];
    $r = $server->handle(new Request('GET', ['authorize' => ''] + $q));
    check($r->status === 302 && str_starts_with($r->headers['Location'], '/_lou/oauth.php?r=authorize&'), 'to the consent screen at oauth.php');

    $session = new ArraySession([]);
    $flow = new AdminApp($app, $db, $session, null, true);
    $get = fn (array $query) => $flow->handle(path_req('GET', '/_lou/oauth.php', $query));
    $notFound = (string) file_get_contents($app->outputDir() . '/404.html');
    foreach ([['r' => 'login'], ['r' => 'dashboard'], ['r' => 'forgot'], []] as $query) {
        $r = $get($query);
        check($r->status === 404 && $r->body === $notFound, 'nothing else at oauth.php: ' . json_encode($query));
    }
    $r = $get(['r' => 'authorize', 'client_id' => 'louc_nope'] + $q);
    check($r->status === 400 && !str_contains($r->body, 'name="password"'), 'no login form for a made-up request');
    $r = $get(['r' => 'authorize'] + $q);
    check($r->status === 303 && $r->headers['Location'] === '/_lou/oauth.php?r=login', 'a real request: log in first');
    $login = $get(['r' => 'login']);
    check($login->status === 200 && str_contains($login->body, 'action="/_lou/oauth.php?r=login"'), 'login form at oauth.php');
    check(!str_contains($login->body, 'Forgot your password') && !str_contains($login->body, 'login-brand'), 'no reset link, no product name');
    $r = $flow->handle(path_req('POST', '/_lou/oauth.php', ['r' => 'login'], ['user' => 'bence', 'password' => 'correct horse battery']));
    check($r->status === 303 && str_starts_with($r->headers['Location'], '/_lou/oauth.php?r=authorize&'), 'back to consent: ' . ($r->headers['Location'] ?? ''));
    $consent = $get(['r' => 'authorize'] + $q);
    check($consent->status === 200 && str_contains($consent->body, 'Connect Claude to'), 'consent shown');
    check(!str_contains($consent->body, 'class="sidebar"') && !str_contains($consent->body, 'action="/_lou/oauth.php?r=logout"'), 'no admin menu');
    $r = $flow->handle(path_req('POST', '/_lou/oauth.php', ['r' => 'authorize'], $q + ['_csrf' => $session->get('csrf'), 'decision' => 'approve']));
    check($r->status === 200 && str_starts_with($r->headers['Refresh'], '0; url=https://claude.ai/api/mcp/auth_callback?code='), 'approved');
    foreach ([$login, $consent, $r] as $resp) {
        check(!str_contains($resp->body, $slug), 'the secret address never shows up');
    }
});

test('admin url: new installs get one at random; cli prints, changes and turns it off', function () {
    $a = App::newAdminSlug();
    check(App::validAdminSlug($a) && strlen($a) === 20 && $a !== App::newAdminSlug(), 'random, valid, 20 characters');
    foreach (['short', 'UPPER-case-secret', '-starts-with-dash', 'has.dot.in.it.here', str_repeat('a', 65)] as $bad) {
        check(!App::validAdminSlug($bad), "accepted $bad");
    }
    $root = install();
    (new Builder(new App($root)))->build();
    $lou = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/lou');
    exec("$lou admin-url --root=" . escapeshellarg($root) . ' 2>&1', $out, $code);
    check($code === 0 && end($out) === 'https://example.com/_lou/admin.php', implode("\n", $out));
    exec("$lou admin-url --new --root=" . escapeshellarg($root) . ' 2>&1', $out, $code);
    $slug = (string) Fs::readJson("$root/var/settings.json")['admin_slug'];
    check($code === 0 && end($out) === "https://example.com/_lou/$slug", implode("\n", $out));
    exec("$lou admin-url --set=bad --root=" . escapeshellarg($root) . ' 2>&1', $out, $code);
    check($code !== 0, 'invalid refused');
    exec("$lou admin-url --off --root=" . escapeshellarg($root) . ' 2>&1', $out, $code);
    check($code === 0 && end($out) === 'https://example.com/_lou/admin.php', implode("\n", $out));
});
