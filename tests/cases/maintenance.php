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

test('maintenance: off by default, the live .htaccess has the empty region and no maintenance folder', function () {
    $app = maint_setup();
    $ht = maint_htaccess($app);
    contains($ht, Maintenance::START);
    contains($ht, '# (maintenance mode is off)');
    check(!str_contains($ht, '/m/'), 'no rule while off');
    check(!is_dir($app->outputDir() . '/_lou/m'), 'no maintenance folder');
    check(is_file($app->outputDir() . '/_lou/maintenance.php'), 'the stub is in the endpoint folder');
    contains((string) file_get_contents($app->outputDir() . '/_lou/maintenance.php'), var_export($app->root, true), 'stub points at Lou core');
    check(!(new Maintenance($app))->isOn(), 'off');
});

test('maintenance: turning it on rewrites only the region of the live .htaccess, without a build, and off puts it back', function () {
    $app = maint_setup();
    $before = maint_htaccess($app);
    $live = Fs::readJson($app->varDir . '/live.json')['build'];
    (new Maintenance($app))->turnOn('bence', null);
    $key = (new Maintenance($app))->state()['key'];
    check((bool) preg_match('/^[a-f0-9]{32}$/', $key), 'a random key');
    $ht = maint_htaccess($app);
    contains($ht, "RewriteCond %{HTTP_COOKIE} !(^|;\\s*)pass=$key(;|$)");
    contains($ht, 'RewriteRule ^en(/|$) _lou/m/en/ [L]');
    contains($ht, 'RewriteRule !^(_lou/|assets/|custom\.css$|\.well-known/) _lou/m/hu/ [L]');
    contains($ht, 'RewriteCond %{ENV:REDIRECT_STATUS} ^$');
    check(!str_contains($ht, '%{TIME}'), 'no end time');
    check(Fs::readJson($app->varDir . '/live.json')['build'] === $live, 'no rebuild');
    check(strpos($ht, 'RewriteEngine On') < strpos($ht, '_lou/m/hu/'), 'inside the rewrite block');
    // a publish while it is on keeps it on, with the same key and the page in the new build
    (new Builder(new App($app->root)))->build();
    contains(maint_htaccess($app), "pass=$key(", 'rebuild keeps the rule');
    check(is_file($app->outputDir() . '/_lou/m/hu/index.html') && is_file($app->outputDir() . "/_lou/m/pass-$key"), 'rebuild keeps the page and files');
    (new Maintenance($app))->turnOff();
    check(maint_htaccess($app) === $before, 'off restores the file exactly');
    check(!is_dir($app->outputDir() . '/_lou/m'), 'folder removed');
    (new Maintenance($app))->turnOn('bence', null);
    check((new Maintenance($app))->state()['key'] !== $key, 'a new key each time it is turned on');
    check(Maintenance::replaceRegion("no region here\n", 'x') === null, 'older builds have no region');
});

test('maintenance: a site built before it existed is rebuilt once to get the region', function () {
    $app = maint_setup();
    $file = $app->outputDir() . '/.htaccess';
    Fs::write($file, (string) preg_replace('/^.*LOU:MAINTENANCE-START.*?LOU:MAINTENANCE-END\n/ms', '', (string) file_get_contents($file)));
    check(!str_contains(maint_htaccess($app), Maintenance::START), 'region removed');
    (new Maintenance($app))->turnOn('bence', null);
    contains(maint_htaccess($app), '_lou/m/hu/ [L]');
});

test('maintenance: the static folder answers 503 with Retry-After and the page in the site design, per language', function () {
    $app = maint_setup();
    $now = time();
    (new Maintenance($app, $now))->turnOn('bence', $now + 1800, ['en' => 'Back after the <b>upgrade</b>.']);
    $m = $app->outputDir() . '/_lou/m';
    $hu = (string) file_get_contents("$m/hu/index.html");
    contains($hu, 'Hamarosan visszatérünk', 'default language, the site\'s own text');
    contains($hu, 'site.css', 'in the site\'s layout');
    contains($hu, 'name="robots" content="noindex"');
    contains((string) file_get_contents("$m/en/index.html"), 'Back after the &lt;b&gt;upgrade&lt;/b&gt;.', 'English message, escaped');
    $ht = (string) file_get_contents("$m/en/.htaccess");
    contains($ht, 'ErrorDocument 503 /_lou/m/en/index.html');
    contains($ht, "RewriteCond %{ENV:REDIRECT_STATUS} !=503\n    RewriteRule ^ - [R=503,L]");
    contains($ht, 'Header always set Retry-After "' . gmdate('D, d M Y H:i:s', $now + 1800) . ' GMT"', 'end time as an HTTP date');
    contains($ht, 'Header always unset X-Robots-Tag');
    check(is_file("$m/on"), 'flag file for nginx and Caddy');
    // the end time is part of the Apache rule, in the server's local time
    contains(maint_htaccess($app), 'RewriteCond %{TIME} <' . (new Maintenance($app))->serverTime($now + 1800));
    $tz = date_default_timezone_get();
    putenv('TZ=Europe/Budapest');
    check((new Maintenance($app))->serverTime(1764709200) === '20251202220000', 'system zone: ' . (new Maintenance($app))->serverTime(1764709200));
    putenv('TZ');
    date_default_timezone_set($tz);
    // without an end time search engines are asked to come back in an hour
    (new Maintenance($app, $now))->turnOn('bence', null);
    contains((string) file_get_contents("$m/hu/.htaccess"), 'Header always set Retry-After "3600"');
});

test('maintenance: without a maintenance template it falls back to error.php, then to a plain page', function () {
    $app = maint_setup();
    unlink($app->siteDir . '/templates/maintenance.php');
    unlink($app->siteDir . '/templates/error.php');
    (new Maintenance($app))->turnOn('bence', null);
    $plain = (string) file_get_contents($app->outputDir() . '/_lou/m/hu/index.html');
    contains($plain, '/_lou/error.css', 'plain page with the error pages\' stylesheet');
    check(!str_contains($plain, 'error-home') && !str_contains($plain, 'error-code'), 'no home link or status number');
    check(!str_contains($plain, 'style=') && !str_contains($plain, '<script'), 'nothing the CSP blocks');
    contains($plain, 'Hamarosan visszatérünk');
    Fs::write($app->siteDir . '/templates/error.php', '<?php /** @var Lou\View $v */ ?><p class="err"><?= $v->text(\'status\') ?> <?= $v->text(\'title\') ?></p>');
    (new Maintenance($app))->turnOn('bence', null);
    contains((string) file_get_contents($app->outputDir() . '/_lou/m/hu/index.html'), '<p class="err">503 Hamarosan visszatérünk</p>');
});

test('maintenance: the admin\'s signed link sets the cookie the rule lets through; forged or expired links do not', function () {
    $app = maint_setup();
    $now = time();
    $m = new Maintenance($app, $now);
    $m->turnOn('bence', null);
    $key = $m->state()['key'];
    $ep = new MaintenanceEndpoint($app, $now);
    $pass = $m->pass();
    $r = $ep->handle(['pass' => $pass], true);
    check($r->status === 303 && $r->headers['Location'] === '/', 'redirect home');
    contains($r->headers['Set-Cookie'], "pass=$key; Expires=");
    contains($r->headers['Set-Cookie'], 'HttpOnly; SameSite=Lax; Secure');
    check(!str_contains($ep->handle(['pass' => $pass], false)->headers['Set-Cookie'], 'Secure'), 'no Secure over http');
    [$exp] = explode('.', $pass);
    foreach (["$exp." . str_repeat('a', 64), ($now - 5) . '.' . explode('.', (new Maintenance($app, $now - 43300))->pass())[1], 'junk', ''] as $bad) {
        check(!isset($ep->handle(['pass' => $bad], true)->headers['Set-Cookie']), "no cookie for '$bad'");
    }
    check(!isset((new MaintenanceEndpoint($app, $now + 43300))->handle(['pass' => $pass], true)->headers['Set-Cookie']), 'link expires after 12 hours');
    $m->turnOff();
    check(!isset($ep->handle(['pass' => $pass], true)->headers['Set-Cookie']), 'nothing to hand out while off');
});

test('maintenance: nginx and Caddy get one-time snippets that only check files', function () {
    $app = maint_setup();
    $m = new Maintenance($app);
    $n = $m->nginx();
    contains($n, 'if (-f $document_root/_lou/m/on) { set $maint "on"; }');
    contains($n, 'if (-f $document_root/_lou/m/pass-$cookie_pass) { set $maint ""; }');
    contains($n, 'if ($uri ~ "^/en(/|$)") { set $maint_lang en; }');
    contains($n, 'rewrite ^ /_lou/m/$maint_lang/index.html break;');
    $c = $m->caddy();
    contains($c, 'not file /_lou/m/pass-{http.request.cookie.pass}');
    contains($c, 'rewrite @maintenance_en /_lou/m/en/index.html');
    contains($c, "file_server {\n        status 503");
});

test('maintenance: with an end time the Apache rule stops by itself, and the next look tidies it away', function () {
    $app = maint_setup();
    $now = time();
    (new Maintenance($app, $now))->turnOn('bence', $now + 600);
    check((new Maintenance($app, $now + 599))->isOn(), 'still on');
    check(!(new Maintenance($app, $now + 601))->isOn(), 'off after the end time');
    check((new Maintenance($app, $now + 601))->heal(), 'healed');
    check(!str_contains(maint_htaccess($app), '/m/hu/'), 'rule removed');
    check(!is_dir($app->outputDir() . '/_lou/m'), 'folder removed');
    check(!Fs::readJson($app->varDir . '/maintenance.json')['on'], 'state off');
});

test('maintenance: admin page turns it on and off, the top bar shows it, and only admins may switch it', function () {
    [$admin, , $app, $db] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $page = $admin->handle(admin_req('GET', 'dashboard', [], $html))->body;
    contains($page, 'class="topbar-maint" href="/_lou/admin.php?r=maintenance"', 'off: the switch in the top bar');
    contains($page, '<button class="side-logout" type="submit">Log out', 'phones: Log out at the end of the menu');
    contains($admin->handle(admin_req('POST', 'maintenance', ['for' => '7'], $html))->body, 'Choose how long', 'odd length refused');
    check(!(new Maintenance($app))->isOn(), 'not turned on by an odd length');
    $r = $admin->handle(admin_req('POST', 'maintenance', ['for' => '60', 'message' => ['hu' => 'Fejlesztés miatt zárva.', 'en' => 'The site is down for maintenance for a short while. Please come back a little later.']], $html));
    check($r->status === 303, 'redirect, got ' . $r->status);
    $state = (new Maintenance($app))->state();
    check($state['on'] && $state['by'] === 'bence' && $state['until'] > time() + 3500, 'on for an hour by bence');
    check($state['messages'] === ['hu' => 'Fejlesztés miatt zárva.'], 'only changed messages are stored: ' . json_encode($state['messages']));
    $page = $admin->handle(admin_req('GET', 'maintenance', [], $html))->body;
    contains($page, 'topbar-maint is-on');
    contains($page, '<span class="label-long">Maintenance on</span><span class="label-short">Maintenance</span>', 'a short label for phones');
    contains($page, '<li><a href="/_lou/admin.php?r=maintenance" aria-current="page"><span>Maintenance mode</span>', 'Settings → Maintenance mode is in the menu, so phones reach it while it is off');
    contains($page, '/_lou/maintenance.php?pass=', 'site link hands out a pass');
    contains($page, 'Fejlesztés miatt zárva.', 'message shown for editing');
    // changing the message keeps the end time
    $until = $state['until'];
    $admin->handle(admin_req('POST', 'maintenance', ['for' => 'keep', 'message' => ['hu' => 'Új szöveg.']], $html));
    check((new Maintenance($app))->state()['until'] === $until, 'end time kept');
    contains((string) file_get_contents($app->outputDir() . '/_lou/m/hu/index.html'), 'Új szöveg.', 'new message live at once');
    $admin->handle(admin_req('POST', 'maintenance', ['action' => 'off'], $html));
    check(!(new Maintenance($app))->isOn(), 'off');
    check(count($db->run("SELECT * FROM audit_log WHERE action = 'maintenance'")->fetchAll()) === 3, 'audited');
    // editors see that it is on, but can't switch it
    (new Maintenance($app))->turnOn('bence', null);
    $editor = new Lou\Admin\AdminApp($app, $db, new Lou\Admin\ArraySession(['user' => 'kliens', 'sv' => (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('kliens'), 'role' => 'editor', 'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
    $page = $editor->handle(admin_req('GET', 'dashboard', [], $html))->body;
    contains($page, '<span class="topbar-maint is-on"', 'editor sees the state');
    check($editor->handle(admin_req('POST', 'maintenance', ['action' => 'off'], $html))->status === 403, 'editor cannot switch');
    check((new Maintenance($app))->isOn(), 'still on');
});

test('maintenance: site files cannot turn it on or off', function () {
    $app = maint_setup();
    Fs::write($app->siteDir . '/config.php', "<?php return array_replace(require '" . dirname(__DIR__, 2) . "/site/config.php', ['maintenance' => true]);");
    check(!(new Maintenance(new App($app->root)))->isOn(), 'not a site setting');
});

test('maintenance: on nginx or Caddy the page warns that the server needs the lines once', function () {
    check(Lou\Admin\AdminApp::serverWithoutHtaccess('nginx/1.24.0') === 'nginx', 'nginx');
    check(Lou\Admin\AdminApp::serverWithoutHtaccess('Caddy') === 'Caddy', 'Caddy');
    check(Lou\Admin\AdminApp::serverWithoutHtaccess('Apache/2.4.58 (Ubuntu)') === null && Lou\Admin\AdminApp::serverWithoutHtaccess('LiteSpeed') === null, 'Apache and LiteSpeed read .htaccess');
    [$admin] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    check(!str_contains($admin->handle(admin_req('GET', 'maintenance', [], $html))->body, 'doesn’t read'), 'no warning on Apache');
    $was = $_SERVER['SERVER_SOFTWARE'] ?? null;
    $_SERVER['SERVER_SOFTWARE'] = 'nginx/1.24.0';
    try {
        $page = $admin->handle(admin_req('GET', 'maintenance', [], $html))->body;
    } finally {
        if ($was === null) { unset($_SERVER['SERVER_SOFTWARE']); } else { $_SERVER['SERVER_SOFTWARE'] = $was; }
    }
    contains($page, 'This site runs on nginx, which doesn’t read <code>.htaccess</code>.');
    contains($page, '<details class="fold fold-small" open>', 'snippets shown');
});

test('maintenance: under open_basedir /etc/localtime is not looked at, so PHP logs no warning', function () {
    check(Fs::reachable('/etc/localtime', ''), 'no open_basedir: anything goes');
    check(!Fs::reachable('/etc/localtime', '/home/acme/www' . PATH_SEPARATOR . '/tmp'), 'outside the allowed folders');
    check(Fs::reachable('/tmp/x', '/home/acme/www' . PATH_SEPARATOR . '/tmp'), 'inside an allowed folder');
    check(Fs::reachable(getcwd() . '/x', '.'), '"." is the working folder');
    // in a child PHP with open_basedir set, the check itself warns about nothing and says no
    $script = 'require ' . var_export(dirname(__DIR__, 2) . '/src/Support/Fs.php', true) . ';'
        . 'set_error_handler(function ($n, $m) { echo "WARN:$m"; return true; });'
        . 'echo Lou\Support\Fs::reachable("/etc/localtime") ? "yes" : "no";'
        . 'if (Lou\Support\Fs::reachable("/etc/localtime")) { is_link("/etc/localtime"); }';
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -d open_basedir=' . escapeshellarg(sys_get_temp_dir() . PATH_SEPARATOR . dirname(__DIR__, 2) . '/src')
        . ' -r ' . escapeshellarg($script) . ' 2>&1');
    check($out === 'no', 'child output: ' . $out);
});
