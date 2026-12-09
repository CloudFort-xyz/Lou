<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Build\PermissionsPolicy;
use Lou\LouException;
use Lou\Support\Fs;

function pp_html(): array
{
    return ['headers' => ['accept' => 'text/html']];
}

function pp_header(string $htaccess, string $name = 'Permissions-Policy'): string
{
    preg_match('/Header always set ' . preg_quote($name, '/') . ' "((?:[^"\\\\]|\\\\.)*)"/', $htaccess, $m);
    return $m[1] ?? '';
}

test('permissions policy: origins are strict https origins, cut down from full addresses', function () {
    check(PermissionsPolicy::origin('https://Chat.Example.com/widget.js?x=1') === 'https://chat.example.com', 'path and case dropped');
    check(PermissionsPolicy::origin('https://maps.example.com:8443') === 'https://maps.example.com:8443', 'port kept');
    check(PermissionsPolicy::origin('https://maps.example.com:443/') === 'https://maps.example.com', 'default port dropped');
    foreach (['http://chat.example.com', 'chat.example.com', 'https://localhost', 'https://*.example.com', 'https://chat.example.com:99999',
        'https://a.example.com" always set X-Evil "1', "https://a.example.com\nHeader set X 1", 'https://a.example.com/\\"', "'self'", '*', 'https://exa mple.com'] as $bad) {
        check(PermissionsPolicy::origin($bad) === null, "rejected: $bad");
    }
});

test('permissions policy: the form turns into settings, and settings into the header', function () {
    $p = PermissionsPolicy::fromInput(['camera' => 'origins', 'microphone' => 'self', 'geolocation' => 'off'],
        ['camera' => "https://chat.example.com/embed\nhttps://chat.example.com, https://video.example.org", 'microphone' => 'https://ignored.example.com']);
    check($p->toSettings() === ['camera' => ['https://chat.example.com', 'https://video.example.org'], 'microphone' => 'self'], json_encode($p->toSettings()));
    check($p->frameOrigins() === ['https://chat.example.com', 'https://video.example.org'], 'frame origins');
    check(PermissionsPolicy::fromInput([], [])->toSettings() === null, 'all off stores nothing');
    check(PermissionsPolicy::fromInput(['camera' => 'origins'], ['camera' => ''])->toSettings() === ['camera' => 'self'], 'no addresses: this site only');

    $h = $p->apply('    Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), payment=()"' . "\n");
    check($h === '    Header always set Permissions-Policy "camera=(self \"https://chat.example.com\" \"https://video.example.org\"), microphone=(self), geolocation=(), payment=()"' . "\n", $h);
    check($p->apply($h) === $h, 'applying twice changes nothing');
    check(PermissionsPolicy::fromInput([], [])->apply($h) === '    Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), payment=()"' . "\n", 'back to off');
    check(str_contains(PermissionsPolicy::fromSettings(['camera' => 'self'])->apply('Header always set Permissions-Policy "payment=()"'), '"payment=(), camera=(self), microphone=(), geolocation=()"'), 'missing features are added');

    // anything odd in var/settings.json counts as off, and never reaches the header unchecked
    $odd = PermissionsPolicy::fromSettings(['camera' => 'all', 'microphone' => ['https://a.example.com" X', 42], 'usb' => 'self', 'geolocation' => ['https://ok.example.com']]);
    check($odd->toSettings() === ['microphone' => 'self', 'geolocation' => ['https://ok.example.com']], json_encode($odd->toSettings()));
    check(PermissionsPolicy::fromSettings('nonsense')->toSettings() === null, 'not an array');

    foreach ([[['camera' => 'origins'], ['camera' => 'http://chat.example.com']], [['camera' => 'everyone'], []],
        [['camera' => 'origins'], ['camera' => implode("\n", array_map(fn ($i) => "https://a$i.example.com", range(1, 11)))]]] as [$modes, $origins]) {
        try {
            PermissionsPolicy::fromInput($modes, $origins);
            check(false, 'should throw: ' . json_encode([$modes, $origins]));
        } catch (LouException) {
        }
    }
});

test('permissions policy: off by default; admins allow features on Security, the live .htaccess follows, the admin folder stays off', function () {
    [$admin, , $app, $db] = admin_setup();
    $out = fn (string $f = '.htaccess'): string => (string) file_get_contents((new App($app->root))->outputDir() . '/' . $f);
    check(pp_header($out()) === 'camera=(), microphone=(), geolocation=()', pp_header($out()));
    check(!str_contains($out(), 'interest-cohort'), 'the retired FLoC feature is gone (browsers warn about it)');
    $page = $admin->handle(admin_req('GET', 'security', [], pp_html()));
    check($page->status === 200, (string) $page->status);
    contains($page->body, 'id="permissions"');
    contains($page->body, 'name="mode[camera]" value="off" checked');

    check($admin->handle(admin_req('POST', 'security-permissions', ['mode' => ['camera' => 'self'], '_csrf' => 'bad'], pp_html()))->status === 403, 'CSRF');
    check($admin->handle(admin_req('POST', 'security-permissions', ['mode' => ['camera' => 'origins'], 'origins' => ['camera' => 'http://chat.example.com']], pp_html()))->status !== 303, 'http refused');
    check(!isset($app->settings()['permissions']), 'nothing stored for a bad address');

    $r = $admin->handle(admin_req('POST', 'security-permissions', [
        'mode' => ['camera' => 'origins', 'microphone' => 'origins', 'geolocation' => 'self'],
        'origins' => ['camera' => "https://chat.example.com/widget\n", 'microphone' => 'https://chat.example.com'],
    ], pp_html()));
    check($r->status === 303, (string) $r->status);
    check(Fs::readJson($app->varDir . '/settings.json')['permissions'] === ['camera' => ['https://chat.example.com'], 'microphone' => ['https://chat.example.com'], 'geolocation' => 'self'], 'stored as a server setting');
    check(pp_header($out()) === 'camera=(self \"https://chat.example.com\"), microphone=(self \"https://chat.example.com\"), geolocation=(self)', pp_header($out()));
    contains(pp_header($out(), 'Content-Security-Policy'), 'frame-src https://challenges.cloudflare.com https://www.google.com https://chat.example.com;', 'the widget may be framed');
    check(pp_header($out('_lou/.htaccess')) === 'camera=(), microphone=(), geolocation=()', 'admin folder and previews keep everything off');
    contains($admin->handle(admin_req('GET', 'security', [], pp_html()))->body, 'name="mode[geolocation]" value="self" checked');
    check(str_contains((string) $db->run("SELECT detail FROM audit_log WHERE detail LIKE 'permissions %'")->fetchColumn(), 'geolocation=(self)'), 'audit-logged');

    // report-only and off CSP modes still carry the header
    \Lou\Settings::put($app, 'csp', 'off', fn () => (new Builder(new App($app->root)))->build());
    contains($out(), 'geolocation=(self)');

    check($admin->handle(admin_req('POST', 'security-permissions', ['mode' => ['camera' => 'off', 'microphone' => 'off', 'geolocation' => 'off']], pp_html()))->status === 303, 'all off');
    check(!isset(Fs::readJson($app->varDir . '/settings.json')['permissions']), 'all off is the default, not stored');
    check(pp_header($out()) === 'camera=(), microphone=(), geolocation=()', pp_header($out()));
});

test('permissions policy: only admins change it; site/config.php can\'t set it', function () {
    [$editor, , $app] = admin_setup('editor');
    $r = $editor->handle(admin_req('POST', 'security-permissions', ['mode' => ['camera' => 'self']], pp_html()));
    check($r->status === 403, (string) $r->status);
    check(!isset($app->settings()['permissions']), 'nothing stored');

    $config = (string) file_get_contents($app->siteDir . '/config.php');
    Fs::write($app->siteDir . '/config.php', preg_replace('/return \[/', "return [\n    'permissions' => ['camera' => 'self'],", $config, 1));
    $fresh = new App($app->root);
    check(!isset($fresh->config['permissions']), 'site files can\'t open the camera');
    (new Builder($fresh))->build();
    check(pp_header((string) file_get_contents($fresh->outputDir() . '/.htaccess')) === 'camera=(), microphone=(), geolocation=()', 'still off');
});
