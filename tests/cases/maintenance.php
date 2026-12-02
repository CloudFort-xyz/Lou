<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Build\Maintenance;
use Lou\Http\MaintenanceEndpoint;
use Lou\Support\Fs;

/** A built install with a real site address. */
function maint_setup(): App
{
    $root = install();
    Fs::writeJson("$root/var/settings.json", ['base_url' => 'https://www.acme.test']);
    $app = new App($root);
    (new Builder($app))->build();
    return $app;
}

function maint_htaccess(App $app): string
{
    return (string) file_get_contents($app->outputDir() . '/.htaccess');
}

test('maintenance: off by default, the live .htaccess has the empty region and nothing rewrites to maintenance.php', function () {
    $app = maint_setup();
    $ht = maint_htaccess($app);
    contains($ht, Maintenance::START);
    contains($ht, '# (maintenance mode is off)');
    check(!str_contains($ht, 'maintenance.php'), 'no rule while off');
    check(is_file($app->outputDir() . '/_lou/maintenance.php'), 'the stub is in the endpoint folder');
    contains((string) file_get_contents($app->outputDir() . '/_lou/maintenance.php'), var_export($app->root, true), 'stub points at Lou core');
    check(!(new Maintenance($app))->isOn(), 'off');
});

test('maintenance: turning it on rewrites only the region of the live .htaccess, without a build, and off puts it back', function () {
    $app = maint_setup();
    $before = maint_htaccess($app);
    $live = Fs::readJson($app->varDir . '/live.json')['build'];
    (new Maintenance($app))->turnOn('bence', null);
    $ht = maint_htaccess($app);
    contains($ht, 'RewriteRule !^(_lou/|assets/|\.well-known/) _lou/maintenance.php [L]');
    contains($ht, 'RewriteCond %{ENV:REDIRECT_STATUS} ^$');
    check(Fs::readJson($app->varDir . '/live.json')['build'] === $live, 'no rebuild');
    check(strpos($ht, 'RewriteEngine On') < strpos($ht, '_lou/maintenance.php'), 'inside the rewrite block');
    // a publish while it is on keeps it on
    (new Builder(new App($app->root)))->build();
    contains(maint_htaccess($app), '_lou/maintenance.php [L]', 'rebuild keeps the rule');
    (new Maintenance($app))->turnOff();
    check(maint_htaccess($app) === $before, 'off restores the file exactly');
    check(Maintenance::replaceRegion("no region here\n", 'x') === null, 'older builds have no region');
});

test('maintenance: a site built before it existed is rebuilt once to get the region', function () {
    $app = maint_setup();
    $file = $app->outputDir() . '/.htaccess';
    Fs::write($file, (string) preg_replace('/^.*LOU:MAINTENANCE-START.*?LOU:MAINTENANCE-END\n/ms', '', (string) file_get_contents($file)));
    check(!str_contains(maint_htaccess($app), Maintenance::START), 'region removed');
    (new Maintenance($app))->turnOn('bence', null);
    contains(maint_htaccess($app), '_lou/maintenance.php [L]');
});

test('maintenance: visitors get 503 with Retry-After and the page in the site design, in the language of the address', function () {
    $app = maint_setup();
    $now = time();
    (new Maintenance($app, $now))->turnOn('bence', $now + 1800, ['en' => 'Back after the <b>upgrade</b>.']);
    $ep = new MaintenanceEndpoint($app, $now);
    $r = $ep->handle('GET', '/rolunk/', [], [], true);
    check($r->status === 503, 'status ' . $r->status);
    check($r->headers['Retry-After'] === '1800', 'Retry-After ' . ($r->headers['Retry-After'] ?? ''));
    contains($r->body, 'Hamarosan visszatérünk', 'default language, the site\'s own text');
    contains($r->body, 'site.css', 'in the site\'s layout');
    contains($r->body, 'name="robots" content="noindex"');
    $en = $ep->handle('GET', '/en/about/', [], [], true);
    contains($en->body, 'Back after the &lt;b&gt;upgrade&lt;/b&gt;.', 'English message, escaped');
    check($ep->handle('HEAD', '/', [], [], true)->body === '', 'HEAD has no body');
    check($ep->handle('GET', '/no-such-page/', [], [], true)->status === 503, 'unknown addresses too');
    // without an end time search engines are asked to come back in an hour
    (new Maintenance($app, $now))->turnOn('bence', null);
    check($ep->handle('GET', '/', [], [], true)->headers['Retry-After'] === '3600', 'default Retry-After');
});

test('maintenance: without a maintenance template it falls back to error.php, then to a plain page', function () {
    $app = maint_setup();
    unlink($app->siteDir . '/templates/maintenance.php');
    (new Maintenance($app))->turnOn('bence', null);
    $plain = (new MaintenanceEndpoint($app))->handle('GET', '/', [], [], true)->body;
    contains($plain, '/_lou/message.css', 'plain page with the endpoint\'s stylesheet');
    check(!str_contains($plain, 'style=') && !str_contains($plain, '<script'), 'nothing the CSP blocks');
    contains($plain, 'Hamarosan visszatérünk');
    Fs::write($app->siteDir . '/templates/error.php', '<?php /** @var Lou\View $v */ ?><p class="err"><?= $v->text(\'status\') ?> <?= $v->text(\'title\') ?></p>');
    (new Maintenance($app))->turnOn('bence', null);
    contains((new MaintenanceEndpoint($app))->handle('GET', '/', [], [], true)->body, '<p class="err">503 Hamarosan visszatérünk</p>');
});

test('maintenance: a signed pass shows the live site; forged, expired or missing passes do not', function () {
    $app = maint_setup();
    $now = time();
    $m = new Maintenance($app, $now);
    $m->turnOn('bence', null);
    $ep = new MaintenanceEndpoint($app, $now);
    $pass = $m->pass();
    // the admin's site link: sets the cookie and goes home
    $r = $ep->handle('GET', '/_lou/maintenance.php?pass=' . $pass, ['pass' => $pass], [], true);
    check($r->status === 303 && $r->headers['Location'] === '/', 'redirect home');
    contains($r->headers['Set-Cookie'], "__Host-pass=$pass;");
    contains($r->headers['Set-Cookie'], 'HttpOnly; SameSite=Lax; Secure');
    $cookie = ['__Host-pass' => $pass];
    $page = $ep->handle('GET', '/rolunk/', [], $cookie, true);
    check($page->status === 200, 'live page for the admin, got ' . $page->status);
    check($page->body === file_get_contents($app->outputDir() . '/rolunk/index.html'), 'the built page');
    check($ep->handle('GET', '/rolunk', [], $cookie, true)->status === 301, 'adds the slash like the web server');
    check($ep->handle('GET', '/sitemap.xml', [], $cookie, true)->headers['Content-Type'] === 'application/xml; charset=utf-8', 'sitemap type');
    foreach (['/nope/', '/../var/users.json', '/.htaccess', '/en/.htaccess', "/%2e%2e/var/app.key", '/assets/../../var/app.key'] as $bad) {
        check($ep->handle('GET', $bad, [], $cookie, true)->status === 404, "404 for $bad");
    }
    check($ep->handle('GET', '/_lou/../.htaccess', [], $cookie, true)->status === 303, 'endpoint paths only hand out passes');
    // forged and stale passes
    [$exp] = explode('.', $pass);
    foreach (["$exp." . str_repeat('a', 64), ($now - 5) . '.' . explode('.', (new Maintenance($app, $now - 43300))->pass())[1], 'junk', ''] as $bad) {
        check($ep->handle('GET', '/', [], ['__Host-pass' => $bad], true)->status === 503, "refused pass '$bad'");
        $r = $ep->handle('GET', '/_lou/maintenance.php', ['pass' => $bad], [], true);
        check(!isset($r->headers['Set-Cookie']), 'no cookie for a bad pass');
    }
    check((new MaintenanceEndpoint($app, $now + 43300))->handle('GET', '/', [], $cookie, true)->status === 503, 'expires after 12 hours');
    check($ep->handle('GET', '/', [], ['pass' => $pass], false)->status === 200, 'plain name over http');
    check($ep->handle('GET', '/_lou/maintenance.php?show', ['show' => ''], $cookie, true)->status === 503, '?show: what visitors see');
});

test('maintenance: with an end time the site comes back by itself on the first request after it', function () {
    $app = maint_setup();
    $now = time();
    (new Maintenance($app, $now))->turnOn('bence', $now + 600);
    check((new MaintenanceEndpoint($app, $now + 599))->handle('GET', '/', [], [], true)->status === 503, 'still down');
    $r = (new MaintenanceEndpoint($app, $now + 601))->handle('GET', '/', [], [], true);
    check($r->status === 200, 'back up, got ' . $r->status);
    check(!str_contains(maint_htaccess($app), '_lou/maintenance.php'), 'rule removed');
    check(!Fs::readJson($app->varDir . '/maintenance.json')['on'], 'state off');
});

test('maintenance: admin page turns it on and off, the top bar shows it, and only admins may switch it', function () {
    [$admin, , $app, $db] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $page = $admin->handle(admin_req('GET', 'dashboard', [], $html))->body;
    contains($page, 'class="topbar-maint hide-sm" href="/_lou/admin.php?r=maintenance"', 'off: the switch in the top bar');
    contains($admin->handle(admin_req('POST', 'maintenance', ['for' => '7'], $html))->body, 'Choose how long', 'odd length refused');
    check(!(new Maintenance($app))->isOn(), 'not turned on by an odd length');
    $r = $admin->handle(admin_req('POST', 'maintenance', ['for' => '60', 'message' => ['hu' => 'Fejlesztés miatt zárva.', 'en' => 'The site is down for maintenance for a short while. Please come back a little later.']], $html));
    check($r->status === 303, 'redirect, got ' . $r->status);
    $state = (new Maintenance($app))->state();
    check($state['on'] && $state['by'] === 'bence' && $state['until'] > time() + 3500, 'on for an hour by bence');
    check($state['messages'] === ['hu' => 'Fejlesztés miatt zárva.'], 'only changed messages are stored: ' . json_encode($state['messages']));
    $page = $admin->handle(admin_req('GET', 'maintenance', [], $html))->body;
    contains($page, 'topbar-maint is-on');
    contains($page, '/_lou/maintenance.php?pass=', 'site link hands out a pass');
    contains($page, 'Fejlesztés miatt zárva.', 'message shown for editing');
    // changing the message keeps the end time
    $until = $state['until'];
    $admin->handle(admin_req('POST', 'maintenance', ['for' => 'keep', 'message' => ['hu' => 'Új szöveg.']], $html));
    check((new Maintenance($app))->state()['until'] === $until, 'end time kept');
    contains((new MaintenanceEndpoint($app))->handle('GET', '/', [], [], true)->body, 'Új szöveg.', 'new message live at once');
    $admin->handle(admin_req('POST', 'maintenance', ['action' => 'off'], $html));
    check(!(new Maintenance($app))->isOn(), 'off');
    check(count($db->run("SELECT * FROM audit_log WHERE action = 'maintenance'")->fetchAll()) === 3, 'audited');
    // editors see that it is on, but can't switch it
    (new Maintenance($app))->turnOn('bence', null);
    $editor = new Lou\Admin\AdminApp($app, $db, new Lou\Admin\ArraySession(['user' => 'kliens', 'role' => 'editor', 'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
    $page = $editor->handle(admin_req('GET', 'dashboard', [], $html))->body;
    contains($page, '<span class="topbar-maint is-on"', 'editor sees the state');
    check($editor->handle(admin_req('POST', 'maintenance', ['action' => 'off'], $html))->status === 403, 'editor cannot switch');
    check((new Maintenance($app))->isOn(), 'still on');
});

test('maintenance: site files cannot turn it on or off, and the endpoint folder hides nothing from search engines on the 503', function () {
    $app = maint_setup();
    Fs::write($app->siteDir . '/config.php', "<?php return array_replace(require '" . dirname(__DIR__, 2) . "/site/config.php', ['maintenance' => true]);");
    check(!(new Maintenance(new App($app->root)))->isOn(), 'not a site setting');
    $ep = (string) file_get_contents($app->outputDir() . '/_lou/.htaccess');
    contains($ep, "<Files \"maintenance.php\">\n        Header always unset X-Robots-Tag");
});
