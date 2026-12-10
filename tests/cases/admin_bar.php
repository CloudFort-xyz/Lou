<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\AdminBar;
use Lou\Admin\ArraySession;
use Lou\Admin\BarEndpoint;
use Lou\Admin\Prefs;
use Lou\Admin\Users;
use Lou\App;
use Lou\Build\Builder;
use Lou\Build\Maintenance;
use Lou\Db\Database;
use Lou\Http\Request;
use Lou\Http\Response;
use Lou\Plugin\Plugins;
use Lou\Plugin\Stub;
use Lou\Support\Fs;

/** A built install with a real site address and two users. @return array{0: App, 1: Database} */
function bar_setup(array $settings = []): array
{
    $root = install();
    Fs::writeJson("$root/var/settings.json", $settings + ['base_url' => 'https://www.acme.test']);
    $app = new App($root);
    (new Builder($app))->build();
    (new Users($app->varDir . '/users.json'))->add('bence', 'correct horse battery', 'admin');
    (new Users($app->varDir . '/users.json'))->add('kliens', 'kliens-jelszo-12', 'contributor');
    return [$app, new Database($app->databaseFile())];
}

function bar_admin(App $app, Database $db, string $user = 'bence', string $role = 'admin'): AdminApp
{
    $t = time();
    return new AdminApp($app, $db, new ArraySession(['user' => $user, 'role' => $role, 'sv' => (new Users($app->varDir . '/users.json'))->sessionVersion($user),
        'started' => $t, 'seen' => $t, 'csrf' => 'tok']));
}

function bar_get(string $route, string $host = 'www.acme.test', string $cookie = ''): Request
{
    return new Request('GET', ['r' => $route], [], ['host' => $host, 'accept' => 'text/html'] + ($cookie !== '' ? ['cookie' => $cookie] : []), '203.0.113.9', 0, [], '', true);
}

function bar_post(string $route, array $post, string $host = 'www.acme.test', string $cookie = ''): Request
{
    return new Request('POST', ['r' => $route], $post + ['_csrf' => 'tok'], ['host' => $host, 'origin' => "https://$host", 'accept' => 'text/html']
        + ($cookie !== '' ? ['cookie' => $cookie] : []), '203.0.113.9', 0, [], '', true);
}

/** A page request as the web server hands it to bar.php. */
function bar_page(string $path, string $cookie = '', array $query = []): Request
{
    return new Request('GET', $query, [], ['host' => 'www.acme.test', 'accept-language' => 'en'] + ($cookie !== '' ? ['cookie' => $cookie] : []), '203.0.113.9', 0, [], '', true, $path);
}

/** @return list<string> the Set-Cookie values of a response */
function bar_cookies(Response $r): array
{
    return array_values((array) ($r->headers['Set-Cookie'] ?? []));
}

/** The bar cookie's token from a response, or ''. */
function bar_token(Response $r): string
{
    foreach (bar_cookies($r) as $c) {
        if (preg_match('/^ebt=([^;]+);/', $c, $m)) {
            return $m[1];
        }
    }
    return '';
}

function bar_htaccess(App $app): string
{
    return (string) file_get_contents($app->outputDir() . '/.htaccess');
}

test('admin bar: off by default, no rule in .htaccess, no cookie from the admin, no bar.php or bar.css on the site', function () {
    [$app, $db] = bar_setup();
    $ht = bar_htaccess($app);
    contains($ht, AdminBar::START);
    contains($ht, '# (the admin bar is off)');
    check(!str_contains($ht, 'bar.php'), 'no rule while off');
    check(!is_file($app->outputDir() . '/_lou/bar.php') && !is_file($app->outputDir() . '/_lou/bar.css'), 'the plugin is off: no public files');
    check(!is_dir($app->root . '/plugins/admin-bar'), 'and not installed');
    $r = bar_admin($app, $db)->handle(bar_get('dashboard'));
    check($r->status === 200 && bar_cookies($r) === [], 'no cookie while the bar is off');
});

test('admin bar: switching it on rewrites only its region of the live .htaccess, without a build, and off puts it back', function () {
    [$app, $db] = bar_setup();
    $before = bar_htaccess($app);
    $live = Fs::readJson($app->varDir . '/live.json')['build'];
    $r = bar_admin($app, $db)->handle(bar_post('admin-bar', ['admin_bar' => 'on']));
    check($r->status === 303 && str_contains($r->headers['Location'], 'bar-saved=1'), 'saved');
    check((new AdminBar($app))->enabled(), 'on');
    check(Plugins::of($app)->isEnabled('admin-bar') && is_file($app->root . '/plugins/admin-bar/plugin.json'), 'the plugin came with Lou and is enabled');
    $stub = (string) file_get_contents($app->outputDir() . '/_lou/bar.php');
    contains($stub, "Lou\\Plugin\\Stub::run(" . var_export($app->root, true) . ", 'admin-bar', 'bar')", 'the plugin stub, pointing at Lou core');
    check(is_file($app->outputDir() . '/_lou/bar.css'), 'and its stylesheet');
    $ht = bar_htaccess($app);
    contains($ht, 'RewriteCond %{HTTP_COOKIE} (^|;\s*)ebt=' . AdminBar::TOKEN_RE . '(;|$)');
    // only a cookie of the token's exact shape reaches PHP: a stray "ab=1" or "ebt=1" of another tool never does
    $cond = '/(^|;\s*)ebt=' . AdminBar::TOKEN_RE . '(;|$)/';
    $real = '1700000000.1699990000.YmVuY2U.' . str_repeat('a', 64);
    check(preg_match($cond, "sid=x; ebt=$real") === 1 && preg_match($cond, "ebt=$real; x=1") === 1, 'a token matches');
    foreach (['ab=1', 'ebt=1', "ab=$real", 'ebt=1.2.x.y', "xebt=$real", "ebt=$real" . 'zz'] as $no) {
        check(preg_match($cond, $no) === 0, "does not reach PHP: $no");
    }
    contains($ht, 'RewriteCond %{REQUEST_URI} !^/(_lou|assets)/');
    contains($ht, "RewriteCond %{REQUEST_FILENAME} -f\n    RewriteRule \\.html$ _lou/bar.php [L]");
    contains($ht, "RewriteCond %{REQUEST_FILENAME}/index.html -f\n    RewriteRule (^|/)$ _lou/bar.php [L]");
    contains($ht, 'RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$');
    check(strpos($ht, Maintenance::END) < strpos($ht, AdminBar::START), 'after maintenance mode, so its 503 page wins for visitors');
    check(Fs::readJson($app->varDir . '/live.json')['build'] === $live, 'no rebuild');
    (new Builder(new App($app->root)))->build();
    contains(bar_htaccess($app), '_lou/bar.php [L]', 'a publish keeps the rule');
    bar_admin($app, $db)->handle(bar_post('admin-bar', ['admin_bar' => 'off']));
    check(bar_htaccess($app) === $before, 'off restores the file exactly');
    check(!is_file($app->outputDir() . '/_lou/bar.php') && !is_file($app->outputDir() . '/_lou/bar.css'), 'off removes the public files at once');
    check(!(new AdminBar(new App($app->root)))->enabled() && Plugins::of(new App($app->root))->get('admin-bar') !== null, 'the plugin stays installed, disabled');
    check(AdminBar::replaceRegion("no region\n", 'x') === null, 'older builds have no region');
});

test('admin bar: visitors get untouched static pages; signed-in people get the bar from bar.php with the right edit link', function () {
    [$app, $db] = bar_setup(['admin_bar' => true]);
    $static = (string) file_get_contents($app->outputDir() . '/en/about-us/index.html');
    foreach (['louab', 'bar.css', 'bar.php', 'admin.php'] as $trace) {
        check(!str_contains($static, $trace), "the static page names $trace");
    }
    $r = bar_admin($app, $db)->handle(bar_get('dashboard'));
    $token = bar_token($r);
    check($token !== '', 'an admin page sets the cookie');
    $cookie = bar_cookies($r)[0];
    contains($cookie, 'HttpOnly');
    contains($cookie, 'Secure');
    contains($cookie, 'SameSite=Lax');
    check(!str_contains($cookie, 'Domain='), 'admin on the site address: a cookie for this host only');
    check((new AdminBar($app))->verify($token) === 'bence', 'the token is valid');

    $end = new BarEndpoint($app);
    $page = $end->handle(bar_page('/en/about-us/', "sid=x; ebt=$token"));
    check($page->status === 200, 'page served');
    contains($page->body, '<div id="louab"');
    contains($page->body, '_lou/bar.css');
    contains($page->body, '?r=edit&amp;page=about&amp;lang=en', 'edit link for this page and language');
    contains($page->body, 'Edit this page');
    contains($page->body, '?r=review');
    check($page->headers['Cache-Control'] === 'private, no-store', 'never cached');
    check(strpos($page->body, '<div id="louab"') > strpos($page->body, '<body'), 'the bar is inside <body>');
    check(strpos($page->body, 'bar.css') < strpos($page->body, '</head>'), 'the stylesheet is in <head>');

    // without the cookie (or with a forged one) the same static file
    $plain = $end->handle(bar_page('/en/about-us/'));
    check($plain->body === $static && bar_cookies($plain) === [], 'no cookie: the static file');
    $forged = $end->handle(bar_page('/en/about-us/', 'ebt=1.1.YmVuY2U.' . str_repeat('a', 64)));
    check($forged->body === $static, 'forged token: the static file');
    contains(bar_cookies($forged)[0], 'ebt=;', 'and the cookie is removed');
    // the home page, a page in the default language, and a missing page
    contains($end->handle(bar_page('/', "ebt=$token"))->body, 'page=home&amp;lang=hu');
    check($end->handle(bar_page('/nincs-ilyen/', "ebt=$token"))->status === 404, 'missing page: 404');
});

test('admin bar: tokens die with logout, sign out everywhere, a changed name and old age', function () {
    [$app, $db] = bar_setup(['admin_bar' => true]);
    $token = bar_token(bar_admin($app, $db)->handle(bar_get('dashboard')));
    $bar = new AdminBar($app);
    check($bar->verify($token) === 'bence', 'valid');
    check($bar->verify($token . 'x') === null && $bar->verify('') === null, 'malformed');
    check((int) explode('.', $token)[0] <= time() + 7200, 'it lives as long as the admin session would without more activity: 2 hours');
    check((new AdminBar($app, time() + 7205))->verify($token) === null, 'so it is worthless after the idle sign-out');
    $late = new AdminApp($app, $db, new Lou\Admin\ArraySession(['user' => 'bence', 'role' => 'admin', 'sv' => (new Users($app->varDir . '/users.json'))->sessionVersion('bence'),
        'started' => time() - 43200 + 600, 'seen' => time(), 'csrf' => 'tok']));
    check((int) explode('.', bar_token($late->handle(bar_get('dashboard'))))[0] <= time() + 600, 'and never after the session\'s 12 hours');
    $parts = explode('.', $token);
    check($bar->verify(implode('.', [$parts[0], $parts[1], rtrim(base64_encode('kliens'), '='), $parts[3]])) === null, 'another user name breaks the signature');

    $out = bar_admin($app, $db)->handle(bar_post('logout', [], 'www.acme.test', "ebt=$token"));
    check($out->status === 303, 'logged out');
    contains(bar_cookies($out)[0] ?? '', 'ebt=;', 'logout removes the cookie');
    check($bar->verify($token) === null, 'logging out ends tokens issued before it');

    sleep(1);
    $fresh = bar_token(bar_admin($app, $db)->handle(bar_get('dashboard')));
    check($bar->verify($fresh) === 'bence', 'a later admin page gives a working token');
    (new Users($app->varDir . '/users.json'))->bumpSessions('bence');
    check($bar->verify($fresh) === null, 'sign out everywhere ends it');
});

test('admin bar: hidden on the Profile, the admin removes the cookie and bar.php serves the plain page', function () {
    [$app, $db] = bar_setup(['admin_bar' => true]);
    $token = bar_token(bar_admin($app, $db)->handle(bar_get('dashboard')));
    contains(bar_admin($app, $db)->handle(bar_get('profile'))->body, 'name="admin_bar"', 'the Profile has the choice while the bar is on');
    bar_admin($app, $db)->handle(bar_post('profile', ['admin_bar_field' => '1']));
    check((new Users($app->varDir . '/users.json'))->prefs('bence')->adminBar === 'off', 'unticked: hidden');
    $r = bar_admin($app, $db)->handle(bar_get('dashboard', 'www.acme.test', "ebt=$token"));
    contains(bar_cookies($r)[0] ?? '', 'ebt=;', 'the admin removes the cookie');
    check(!str_contains((new BarEndpoint($app))->handle(bar_page('/en/', "ebt=$token"))->body, 'louab'), 'no bar for this user');
    // saving the Profile without the checkbox (the bar off for the site) keeps the choice
    bar_admin($app, $db)->handle(bar_post('admin-bar', ['admin_bar' => 'off']));
    check(!str_contains(bar_admin($app, $db)->handle(bar_get('profile'))->body, 'name="admin_bar"'), 'no choice while the bar is off for the site');
    bar_admin($app, $db)->handle(bar_post('profile', ['theme' => 'dark']));
    check((new Users($app->varDir . '/users.json'))->prefs('bence')->adminBar === 'off', 'kept');
    check(Prefs::fromArray(['admin_bar' => 'yes'])->adminBar === '' && Prefs::fromArray(['admin_bar' => 'off'])->toArray() === ['admin_bar' => 'off'], 'stored only when hidden');
});

test('admin bar: any separate admin address hands the cookie over via bar.php, never for a whole domain; old parent-domain cookies go', function () {
    [$app, $db] = bar_setup(['admin_bar' => true, 'admin_host' => 'admin.acme.test']);
    $bar = new AdminBar($app);
    check($bar->cookieDomain() === null, 'a subdomain admin address hands it over too');
    check($bar->legacyDomain() === 'acme.test', 'www.acme.test + admin.acme.test: the domain Lou 0.9.0 used');
    $admin = bar_admin($app, $db);
    $admin->useAccess(new Lou\Admin\AdminAccess($app));
    $r = $admin->handle(bar_get('dashboard', 'admin.acme.test'));
    check($r->status === 200 && bar_cookies($r) === [], 'no cookie from the admin, so other subdomains never receive one');
    check((bool) preg_match('#href="https://www\.acme\.test/_lou/bar\.php\?pass=([^"&]+)"#', $r->body, $m), 'the site link goes through bar.php');
    $token = rawurldecode(html_entity_decode($m[1]));
    $hop = (new BarEndpoint($app))->handle(bar_page('/_lou/bar.php', '', ['pass' => $token]));
    $cookies = bar_cookies($hop);
    contains($cookies[0], "ebt=$token;", 'set on the site address');
    check(!str_contains($cookies[0], 'Domain='), 'for this host only');
    check(count($cookies) === 1, 'nothing else without an old cookie');
    // a Lou 0.9.0 cookie ("ab", for the parent domain) is removed wherever it shows up, but only when it holds our token
    $hop = (new BarEndpoint($app))->handle(bar_page('/_lou/bar.php', "ab=$token", ['pass' => $token]));
    $cookies = bar_cookies($hop);
    check(count($cookies) === 3 && str_starts_with($cookies[1], 'ab=;') && str_contains($cookies[2], 'ab=;') && str_contains($cookies[2], 'Domain=acme.test'), 'the hand-over removes it');
    $r = $admin->handle(bar_get('dashboard', 'admin.acme.test', "ab=$token"));
    check(count(bar_cookies($r)) === 2 && str_contains(bar_cookies($r)[1], 'Domain=acme.test'), 'the admin removes an old parent-domain cookie it is sent');
    check(bar_cookies($admin->handle(bar_get('dashboard', 'admin.acme.test', 'ab=1')))  === [], 'an A/B tool\'s "ab" cookie stays');
    $stale = (new BarEndpoint($app))->handle(bar_page('/en/', "ebt=1.2.YmVuY2U." . str_repeat('0', 64) . "; ab=$token"));
    check(count(bar_cookies($stale)) === 3, 'an invalid cookie goes, and an old one with it');
    $out = $admin->handle(bar_post('logout', [], 'admin.acme.test', "ab=$token"));
    check(str_contains(implode("\n", bar_cookies($out)), 'Domain=acme.test'), 'logging out removes it too');

    Fs::writeJson($app->varDir . '/settings.json', ['base_url' => 'https://acme.test', 'admin_bar' => true, 'admin_host' => 'cms.acme.test']);
    check((new AdminBar(new App($app->root)))->legacyDomain() === 'acme.test', 'a subdomain of the site address itself');
    Fs::writeJson($app->varDir . '/settings.json', ['base_url' => 'https://www.acme.test', 'admin_bar' => true, 'admin_host' => 'admin.example.org']);
    $app = new App($app->root);
    check((new AdminBar($app))->cookieDomain() === null && (new AdminBar($app))->legacyDomain() === null, 'unrelated domain');
    Fs::writeJson($app->varDir . '/settings.json', ['base_url' => 'https://www.acme.test', 'admin_bar' => true]);
    check((new AdminBar(new App($app->root)))->cookieDomain() === '', 'no admin address: this host');
});

test('admin bar: with an unrelated admin domain the site link goes through bar.php, which sets the cookie (and passes maintenance on)', function () {
    [$app, $db] = bar_setup(['admin_bar' => true, 'admin_host' => 'admin.example.org']);
    $admin = bar_admin($app, $db);
    $admin->useAccess(new Lou\Admin\AdminAccess($app));
    $r = $admin->handle(bar_get('dashboard', 'admin.example.org'));
    check($r->status === 200 && bar_cookies($r) === [], 'the admin sets no cookie it could not set');
    check((bool) preg_match('#href="(https://www\.acme\.test/_lou/bar\.php\?pass=([^"&]+))"#', $r->body, $m), 'the site link goes through bar.php');
    $token = rawurldecode(html_entity_decode($m[2]));
    $end = new BarEndpoint($app);
    $hop = $end->handle(bar_page('/_lou/bar.php', '', ['pass' => $token]));
    check($hop->status === 303 && $hop->headers['Location'] === '/', 'goes home');
    contains(bar_cookies($hop)[0], "ebt=$token;", 'sets the cookie on the site address');
    check(!str_contains(bar_cookies($hop)[0], 'Domain='), 'for this host');
    $bad = $end->handle(bar_page('/_lou/bar.php', '', ['pass' => 'nope']));
    check($bad->status === 303 && bar_cookies($bad) === [], 'a bad pass sets nothing');

    (new Maintenance($app))->turnOn('bence', null);
    $r = $admin->handle(bar_get('dashboard', 'admin.example.org'));
    check((bool) preg_match('#href="https://www\.acme\.test/_lou/bar\.php\?pass=[^"&]+&amp;m=([^"]+)"#', $r->body, $m), 'maintenance pass rides along');
    $hop = $end->handle(bar_page('/_lou/bar.php', '', ['pass' => $token, 'm' => rawurldecode(html_entity_decode($m[1]))]));
    check(str_starts_with($hop->headers['Location'], '/_lou/maintenance.php?pass='), 'then on to maintenance.php');
});

test('admin bar: bar.php serves only pages of the live site, and Hide removes the cookie and goes back to a local page', function () {
    [$app] = bar_setup(['admin_bar' => true]);
    $end = new BarEndpoint($app);
    check($end->file('/en/about-us/') !== null && $end->file('/en/404.html') !== null, 'pages and .html files');
    foreach (['/../var/users.json', '/en/../../var/x.html', '/_lou/admin.php', '/_lou/', '/.htaccess', '/assets/css/site.css', '/en/%2e%2e/x.html', 'en/', "/en/\0.html"] as $bad) {
        check($end->file($bad) === null, "refused: $bad");
    }
    check($end->pageAt('/en/about-us/index.html') === ['id' => 'about', 'lang' => 'en'], 'index.html maps to its page');
    $hide = $end->handle(bar_page('/_lou/bar.php', 'ebt=1', ['hide' => '1', 'back' => '/en/about-us/']));
    check($hide->status === 303 && $hide->headers['Location'] === '/en/about-us/', 'back to the page');
    contains(bar_cookies($hide)[0], 'ebt=;');
    foreach (['//evil.example/', 'https://evil.example/', '/\\evil.example', "/x\r\nSet-Cookie: a=b"] as $back) {
        check($end->handle(bar_page('/_lou/bar.php', '', ['hide' => '1', 'back' => $back]))->headers['Location'] === '/', "no open redirect: $back");
    }
});

test('admin bar: shows contributors no MCP badge, shows maintenance and MCP to admins', function () {
    [$app, $db] = bar_setup(['admin_bar' => true]);
    $end = new BarEndpoint($app);
    $kliens = bar_token(bar_admin($app, $db, 'kliens', 'contributor')->handle(bar_get('dashboard')));
    (new Lou\Bridge\McpSwitch($app, $db))->enable(0, 'bence');
    $body = $end->handle(bar_page('/en/', "ebt=$kliens"))->body;
    contains($body, 'kliens');
    check(!str_contains($body, 'MCP on'), 'contributors don\'t see the MCP state');
    $bence = bar_token(bar_admin($app, $db)->handle(bar_get('dashboard')));
    (new Maintenance($app))->turnOn('bence', null);
    $body = $end->handle(bar_page('/en/', "ebt=$bence"))->body;
    contains($body, 'MCP on');
    contains($body, 'Maintenance on');
    contains($body, '?r=maintenance');
    $hu = $end->handle(new Request('GET', [], [], ['host' => 'www.acme.test', 'accept-language' => 'hu', 'cookie' => "ebt=$bence"], '', 0, [], '', true, '/'))->body;
    contains($hu, 'Lap szerkesztése', 'in the admin language');
    check(str_contains(AdminBar::inject('<p>no head or body</p>', '<div id="louab"></div>', '/x.css'), '<div id="louab"></div>'), 'works on a page without <head> and <body>');
    $two = (new Response(200))->withCookie('a=1')->withCookie('b=2');
    check($two->headers['Set-Cookie'] === ['a=1', 'b=2'], 'several cookies');
});

test('admin bar: nginx and Caddy snippets send cookie-carrying page requests to bar.php', function () {
    [$app] = bar_setup();
    $bar = new AdminBar($app);
    contains($bar->nginx(), 'if ($cookie_ebt ~ "^' . AdminBar::TOKEN_RE . '$") { set $adminbar "1"; }');
    contains($bar->nginx(), 'rewrite ^ /_lou/bar.php last;');
    contains($bar->caddy(), 'header_regexp Cookie (^|;\s*)ebt=' . AdminBar::TOKEN_RE . '(;|$)');
    contains($bar->caddy(), 'rewrite @adminbar /_lou/bar.php');
    contains($bar->caddy(), 'not path /_lou/* /assets/*');
});

test('admin bar: sites that had the old switch on get the plugin enabled once, and the switch goes', function () {
    [$app] = bar_setup(['admin_bar' => true]);
    $s = Fs::readJson($app->varDir . '/settings.json');
    check(($s['plugins']['admin-bar']['enabled'] ?? null) === true && !isset($s['admin_bar']), json_encode($s));
    check(in_array('admin-bar', $s['plugins_seen'], true), 'looked at once');
    check(is_file($app->outputDir() . '/_lou/bar.php') && is_file($app->outputDir() . '/_lou/bar.css'), 'the build writes its files');
    // after that, the old switch alone turns nothing on
    [$off] = bar_setup(['admin_bar' => true, 'plugins_seen' => ['admin-bar']]);
    check(!(new AdminBar($off))->enabled(), 'off without the plugin');
});

test('admin bar: the plugin endpoint serves the bar, and answers 404 once the plugin is disabled', function () {
    [$app, $db] = bar_setup(['admin_bar' => true]);
    $r = bar_admin($app, $db)->handle(bar_get('dashboard'));
    $cookie = explode(';', bar_cookies($r)[0])[0];
    $page = Stub::handle($app, 'admin-bar', 'bar', bar_page('/', $cookie));
    check($page->status === 200 && str_contains($page->body, '_lou/bar.css'), 'the bar through the plugin');
    bar_admin($app, $db)->handle(bar_post('admin-bar', ['admin_bar' => 'off']));
    check(!Plugins::stubAllows($app->root, 'admin-bar'), 'a stub left behind answers 404');
});
