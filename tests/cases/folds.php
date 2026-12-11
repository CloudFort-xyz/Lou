<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\FoldCard;
use Lou\App;
use Lou\Support\Fs;

test('fold cards: a native <details> with title, badge and summary; bad ids and badge kinds are refused', function () {
    $html = FoldCard::open('csp', 'Policy', 'What may load', ['Strict', 'ok']) . '<p>body</p>' . FoldCard::close();
    contains($html, '<details class="widget settings-section fold-card" id="csp">');
    contains($html, '<summary><span class="fold-card-head"><h2>Policy</h2> <span class="badge">Strict</span></span><span class="fold-card-sum">What may load</span></summary>');
    check(str_ends_with($html, '<div class="fold-card-body"><p>body</p></div></details>'), $html);
    contains(FoldCard::open('x', 'T', '', ['Off', 'err'], true), 'id="x" open data-open>', 'starts open, and admin.js knows that is the default');
    check(!str_contains(FoldCard::open('x', 'T'), 'fold-card-sum') && !str_contains(FoldCard::open('x', 'T'), 'badge'), 'summary and badge are optional');
    foreach ([fn () => FoldCard::open('a"b', 'T'), fn () => FoldCard::open('a', 'T', '', ['x', 'pink'])] as $bad) {
        try {
            $bad();
            check(false, 'refused');
        } catch (InvalidArgumentException) {
        }
    }
});

test('security page: folding sections with a status each, and one Admin address section for the secret address, own address and Cloudflare Access', function () {
    [$admin, $session, $app, $db] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $body = $admin->handle(admin_req('GET', 'security', [], $html))->body;
    foreach (['admin-address', 'login-protection', 'two-step-policy', 'csp', 'permissions'] as $id) {
        contains($body, 'class="widget settings-section fold-card" id="' . $id . '"', $id);
    }
    check(substr_count($body, 'fold-card" id=') === 5, 'five sections');
    check(!str_contains($body, 'Secret login address'), 'the two address sections are one');
    check(strpos($body, '?r=admin-url') > strpos($body, 'id="admin-address"') && strpos($body, '?r=admin-access') < strpos($body, 'id="login-protection"'), 'both address forms are in it');
    contains($body, '<span class="badge badge-warn">Easy to guess</span>');
    contains($body, '<span class="badge">Strict</span>');
    contains($body, '<span class="badge badge-muted">Optional</span>');
    contains($body, 'data-fold-all=".fold-cards"', 'expand all');
    contains($body, 'id="admin-url" readonly', 'the address with a copy button');

    Fs::writeJson($app->varDir . '/settings.json', ['admin_slug' => 'a-long-secret-2026', 'csp' => 'off']);
    $fresh = new AdminApp(new App($app->root), $db, $session);
    $r = $fresh->handle(path_req('GET', '/_lou/a-long-secret-2026', ['r' => 'security'], [], 'text/html'));
    contains($r->body, '<span class="badge">Protected</span>');
    contains($r->body, 'Secret address</span>', 'the summary says how');
    contains($r->body, '<span class="badge badge-err">Off</span>');
});

test('settings pages: MCP, spam protection and general settings fold their sections too', function () {
    [$admin] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $mcp = $admin->handle(admin_req('GET', 'mcp', [], $html))->body;
    contains($mcp, 'id="status" open data-open>', 'MCP status starts open');
    contains($mcp, '<span class="badge badge-muted">Off</span>');
    contains($mcp, 'id="options">');
    $spam = $admin->handle(admin_req('GET', 'spam-protection', [], $html))->body;
    contains($spam, 'fold-card" id="forms"');
    contains($spam, 'fold-card" id="keys"');
    contains($spam, 'Cloudflare Turnstile: Not set up');
    $settings = $admin->handle(admin_req('GET', 'settings', [], $html))->body;
    foreach (['site-address', 'admin-language', 'endpoint-dir'] as $id) {
        contains($settings, 'fold-card" id="' . $id . '"', $id);
    }
});

test('settings pages: Email and Custom code fold their sections, and open the ones that need attention', function () {
    [$admin] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $email = $admin->handle(admin_req('GET', 'email', [], $html))->body;
    contains($email, 'fold-card" id="email" open data-open>', 'not sending yet, so it starts open');
    contains($email, '<span class="badge badge-err">Not sending</span>');
    contains($email, 'fold-card" id="mail-test">');
    contains($email, '?r=mail-test#mail-test');
    $code = $admin->handle(admin_req('GET', 'code', [], $html))->body;
    contains($code, 'fold-card" id="head" open data-open>', 'no code yet: the head card shows where to paste');
    contains($code, 'fold-card" id="body">');
    contains($code, 'fold-card" id="csp">');
    contains($code, '<span class="badge badge-muted">Empty</span>');
    contains($code, '<span class="badge">Strict</span>');
    check(strpos($code, 'name="head"') > strpos($code, 'id="head"') && strpos($code, 'name="csp[script-src]"') > strpos($code, 'id="csp"'), 'fields are in their cards');
});

test('admin views: every small fold also has the fold class, so it shows its arrow', function () {
    $files = [...glob(dirname(__DIR__, 2) . '/src/Admin/views/*.php'), ...glob(dirname(__DIR__, 2) . '/plugins/*/views/*.php')];
    check(count($files) > 20, 'views found');
    foreach ($files as $f) {
        check(!preg_match('/class="fold-small/', (string) file_get_contents($f)), basename($f) . ': fold-small without fold');
    }
});

test('phones: list tables stack as cards with their column names, and the top bar leaves the account to the menu', function () {
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.css');
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.js');
    contains($css, '@media(max-width:40rem){' . "\n" . '  .table.list:not(.media-list){display:block');
    contains($css, 'td::before{content:attr(data-label)', 'each value shows its column name');
    contains($js, "td.setAttribute('data-label', names[i].text)", 'admin.js copies the names from the header row');
    contains($css, '.topbar-user,.topbar>form.inline,.topbar-maint:not(.is-on),.topbar-mcp:not(.is-on){display:none!important}', 'only what is on stays in the phone top bar');
    contains($css, 'body.menu-open .sidebar{transform:none;box-shadow:', 'the closed menu casts no shadow');
});
