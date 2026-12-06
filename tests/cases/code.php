<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\ArraySession;
use Lou\App;
use Lou\Bridge\PathPolicy;
use Lou\Build\Builder;
use Lou\Build\CustomCode;
use Lou\Content\History;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\View;

const CODE_HEAD = "<script async src=\"https://www.googletagmanager.com/gtag/js?id=G-TEST\"></script>\r\n<script>\r\n  window.dataLayer = window.dataLayer || [];\r\n  gtag('config', 'G-TEST');\r\n</script>";
const CODE_BODY = '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-TEST" height="0" width="0"></iframe></noscript>';

function code_html(): array
{
    return ['headers' => ['accept' => 'text/html']];
}

test('custom code: goes before </head> and </body> of live pages only, and the CSP allows exactly what it needs', function () {
    $root = install();
    $app = new App($root);
    Fs::write("$root/site/code.json", CustomCode::fromInput(CODE_HEAD, CODE_BODY, ['connect-src' => "https://*.google-analytics.com\nhttps://*.analytics.google.com"])->json());
    $r = (new Builder($app))->build();
    check($r['warnings'] === [] || !preg_grep('/ustom code/', $r['warnings']), implode("\n", $r['warnings']));
    foreach (['index.html', 'en/about-us/index.html', '404.html'] as $f) {
        $html = (string) file_get_contents($app->outputDir() . "/$f");
        check(preg_match('#gtag/js\?id=G-TEST"></script>\n<script>\n  window.dataLayer.*</script>\n</head>#s', $html) === 1, "$f: head code just before </head>, with LF line endings");
        check(str_contains($html, CODE_BODY . "\n</body>"), "$f: body code just before </body>");
        check(substr_count($html, 'G-TEST') === 2 && substr_count($html, 'GTM-TEST') === 1, "$f: injected once");
    }
    $htaccess = (string) file_get_contents($app->outputDir() . '/.htaccess');
    preg_match('/Content-Security-Policy "([^"]*)"/', $htaccess, $m);
    $csp = $m[1];
    $inline = "\n  window.dataLayer = window.dataLayer || [];\n  gtag('config', 'G-TEST');\n";
    contains($csp, "script-src 'self' https://challenges.cloudflare.com https://www.google.com https://www.gstatic.com 'sha256-" . base64_encode(hash('sha256', $inline, true)) . "' https://www.googletagmanager.com;");
    contains($csp, 'frame-src https://challenges.cloudflare.com https://www.google.com https://www.googletagmanager.com;');
    contains($csp, "connect-src 'self' https://*.google-analytics.com https://*.analytics.google.com;");
    check(!str_contains($csp, 'unsafe-inline'), 'no unsafe-inline');
    contains($csp, "default-src 'self';");

    // previews (editor, share links, staging) never run it, and the admin folder keeps its own strict policy
    $out = $root . '/preview-test';
    (new Builder($app))->build(View::MODE_PREVIEW, $out);
    check(!str_contains((string) file_get_contents("$out/index.html"), 'G-TEST'), 'not in previews');
});

test('custom code: without code.json the build and the CSP are unchanged', function () {
    $root = install();
    $app = new App($root);
    (new Builder($app))->build();
    $stub = (string) file_get_contents($app->stubsDir . '/.htaccess');
    preg_match('/Content-Security-Policy "([^"]*)"/', $stub, $m);
    contains((string) file_get_contents($app->outputDir() . '/.htaccess'), $m[1]);
    Fs::write("$root/site/code.json", CustomCode::fromInput('', '', [])->json());
    (new Builder($app))->build();
    contains((string) file_get_contents($app->outputDir() . '/.htaccess'), $m[1]);
});

test('custom code: CSP sources are checked, so nothing can break out of the .htaccess header', function () {
    foreach (['https://example.com', '*.example.com', 'https://*.example.com:443/path/', 'wss://live.example.com', 'https:', 'data:',
        "'unsafe-eval'", "'sha256-AbC+/9=='", 'example.com'] as $ok) {
        check(CustomCode::validSource($ok), "should accept $ok");
    }
    foreach (['"', 'https://x.com" always', "https://x.com\nHeader set X y", 'https://x.com;script-src *', '*', "'unsafe-hashes'", 'javascript:',
        'https://x.com/%{HTTP_COOKIE}e', 'localhost', "'none'", 'https://a..b'] as $bad) {
        check(!CustomCode::validSource($bad), 'should reject ' . json_encode($bad));
    }
    try {
        CustomCode::fromInput('', '', ['script-src' => 'https://ok.example.com https://x.com";']);
        check(false, 'bad source accepted');
    } catch (LouException $e) {
        contains($e->getMessage(), 'https://x.com";');
    }
    // a hand-edited code.json (or one from a backup or design zip) is checked too, and the build re-checks every source
    check(PathPolicy::checkContent('code.json', '{"head": "", "csp": {"script-src": ["x.com\" always"]}}') !== [], 'bridge rejects it');
    check(PathPolicy::checkContent('code.json', '{"head": "<body>x", "csp": {}}') !== [], 'no <body> in the snippet');
    check(PathPolicy::checkContent('code.json', '{"head": "", "csp": {"default-src": ["*"]}}') !== [], 'only known directives');
    check(PathPolicy::checkContent('code.json', CustomCode::fromInput(CODE_HEAD, '', [])->json()) === [], 'valid file passes');
    PathPolicy::checkWrite('code.json');
    $policy = CustomCode::extendPolicy("default-src 'self'; script-src 'self'", ['script-src' => ['https://ok.example.com', 'x" always set'], 'default-src' => ['*']]);
    check($policy === "default-src 'self'; script-src 'self' https://ok.example.com", $policy);
    check(CustomCode::extendPolicy("default-src 'self'", ['font-src' => ['https://fonts.example.com']]) === "default-src 'self'; font-src 'self' https://fonts.example.com", 'missing directive starts from self');
});

test('custom code: notes what the CSP blocks whatever is allowed', function () {
    $c = new CustomCode('<img src="https://px.example.com/p.gif" onload="go()" style="display:none">', '<a href="javascript:void(0)">x</a>');
    check(count($c->blocked()) === 3, 'handlers, style attributes and javascript: links');
    check((new CustomCode(CODE_HEAD, CODE_BODY))->blocked() === [], 'a plain snippet is fine');
    check(($c->sources()['img-src'] ?? []) === ['https://px.example.com'], 'pixel origin found');
});

test('custom code: admins save it to their draft, it goes live through Review and History, with CSRF and the admin role', function () {
    [$admin, , $app, $db] = admin_setup();
    $page = $admin->handle(admin_req('GET', 'code', [], code_html()));
    check($page->status === 200, (string) $page->status);
    contains($page->body, 'name="head"');
    contains($page->body, 'The live site has no custom code yet.');

    // CSRF and same-origin are enforced like every other POST
    $r = $admin->handle(admin_req('POST', 'code', ['head' => CODE_HEAD, '_csrf' => 'wrong'], code_html()));
    check($r->status === 403, "bad CSRF: {$r->status}");
    check(!is_file(draft_site($app) . '/code.json'), 'nothing saved without CSRF');

    // a bad source keeps the typed code on the page and saves nothing
    $r = $admin->handle(admin_req('POST', 'code', ['head' => CODE_HEAD, 'body' => '', 'csp' => ['connect-src' => 'nope"']], code_html()));
    check($r->status === 422 && str_contains($r->body, 'Not saved') && str_contains($r->body, 'G-TEST'), $r->body);
    check(!is_file(draft_site($app) . '/code.json'), 'nothing saved with a bad source');

    $r = $admin->handle(admin_req('POST', 'code', ['head' => CODE_HEAD, 'body' => CODE_BODY, 'csp' => ['connect-src' => 'https://*.google-analytics.com']], code_html()));
    check($r->status === 303, $r->body);
    check(!str_contains((string) file_get_contents($app->outputDir() . '/index.html'), 'G-TEST'), 'not live before publishing');
    $saved = Fs::readJson(draft_site($app) . '/code.json');
    check($saved['csp'] === ['connect-src' => ['https://*.google-analytics.com']] && !str_contains($saved['head'], "\r"), json_encode($saved));
    check(str_contains((string) $db->run("SELECT detail FROM audit_log WHERE action = 'code'")->fetchColumn(), 'head'), 'audit-logged');

    $review = $admin->handle(admin_req('GET', 'review', [], code_html()));
    contains($review->body, 'Custom code (analytics, tracking)');

    submit_and_publish($admin, $app, 'Analytics');
    contains((string) file_get_contents($app->outputDir() . '/index.html'), 'G-TEST');
    contains((string) file_get_contents($app->outputDir() . '/.htaccess'), 'https://www.googletagmanager.com');
    $entry = (new History($app))->all('code.json');
    check(count($entry) === 1, 'publish recorded in History');
    contains($admin->handle(admin_req('GET', 'code', [], code_html()))->body, 'The live site has custom code.');

    // saving the same again is "nothing changed", not an empty draft
    $admin->handle(admin_req('POST', 'code', ['head' => CODE_HEAD, 'body' => CODE_BODY, 'csp' => ['connect-src' => 'https://*.google-analytics.com']], code_html()));
    check(!is_file(draft_site($app) . '/code.json') || !\Lou\Content\Workspace::draft($app, 'user:bence')->hasChanges(), 'no draft change');

    // editors and contributors can't open it, save it, or bring an old version back from History
    foreach (['editor', 'contributor'] as $role) {
        $other = new AdminApp($app, $db, new ArraySession(['user' => 'kliens', 'sv' => (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('kliens'), 'role' => $role, 'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
        check($other->handle(admin_req('GET', 'code', [], code_html()))->status === 403, "$role GET");
        check($other->handle(admin_req('POST', 'code', ['head' => '<script>x()</script>'], code_html()))->status === 403, "$role POST");
        $other->handle(admin_req('POST', 'history-restore', ['id' => $entry[0]['id'], 'side' => 'before'], code_html()));
        check(!in_array('code.json', \Lou\Content\Workspace::draft($app, 'user:kliens')->changedFiles(), true), "$role can't restore code.json");
    }
    $menu = (new AdminApp($app, $db, new ArraySession(['user' => 'kliens', 'sv' => (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('kliens'), 'role' => 'editor', 'started' => time(), 'seen' => time(), 'csrf' => 'tok'])))
        ->handle(admin_req('GET', 'pages', [], code_html()))->body;
    check(!str_contains($menu, '?r=code"'), 'not in the editor menu');
    contains($admin->handle(admin_req('GET', 'pages', [], code_html()))->body, '?r=code"');
});

test('security: the live CSP can be strict, report-only or off; admins only, CSRF-checked, previews stay strict', function () {
    [$admin, , $app, $db] = admin_setup();
    $htaccess = fn (): string => (string) file_get_contents((new App($app->root))->outputDir() . '/.htaccess');
    contains($htaccess(), 'Header always set Content-Security-Policy "default-src');
    $page = $admin->handle(admin_req('GET', 'security', [], code_html()));
    check($page->status === 200 && str_contains($page->body, 'value="strict" checked'), (string) $page->status);

    check($admin->handle(admin_req('POST', 'security', ['csp' => 'off', '_csrf' => 'bad'], code_html()))->status === 403, 'CSRF');
    check($admin->handle(admin_req('POST', 'security', ['csp' => 'whatever'], code_html()))->status !== 303, 'unknown mode rejected');
    check(!isset($app->settings()['csp']), 'nothing stored for an unknown mode');

    check($admin->handle(admin_req('POST', 'security', ['csp' => 'report-only'], code_html()))->status === 303, 'report-only saved');
    check(Fs::readJson($app->varDir . '/settings.json')['csp'] === 'report-only', 'stored as a server setting');
    contains($htaccess(), 'Header always set Content-Security-Policy-Report-Only "default-src');

    check($admin->handle(admin_req('POST', 'security', ['csp' => 'off'], code_html()))->status === 303, 'off saved');
    check(!preg_match('/Header always set Content-Security-Policy/', $htaccess()), 'no CSP header when off');
    contains($htaccess(), 'X-Content-Type-Options', 'other headers stay');
    $endpoint = (string) file_get_contents((new App($app->root))->outputDir() . '/_lou/.htaccess');
    contains($endpoint, 'Content-Security-Policy "default-src', 'admin folder (and previews) keep their own policy');
    contains($admin->handle(admin_req('GET', 'code', [], code_html()))->body, 'The security policy is off');
    check(str_contains((string) $db->run("SELECT detail FROM audit_log WHERE detail = 'csp off'")->fetchColumn(), 'csp off'), 'audit-logged');

    check($admin->handle(admin_req('POST', 'security', ['csp' => 'strict'], code_html()))->status === 303, 'strict again');
    check(!isset(Fs::readJson($app->varDir . '/settings.json')['csp']), 'strict is the default, not stored');
    contains($htaccess(), 'Header always set Content-Security-Policy "default-src');

    // site/config.php (which assistants can edit) can't turn it off
    file_put_contents($app->siteDir . '/config.php', str_replace('return [', "return [\n    'csp' => 'off',", (string) file_get_contents($app->siteDir . '/config.php')));
    (new Builder(new App($app->root)))->build();
    contains($htaccess(), 'Header always set Content-Security-Policy "default-src');

    $editor = new AdminApp($app, $db, new ArraySession(['user' => 'kliens', 'sv' => (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('kliens'), 'role' => 'editor', 'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
    check($editor->handle(admin_req('GET', 'security', [], code_html()))->status === 403, 'editor GET');
    check($editor->handle(admin_req('POST', 'security', ['csp' => 'off'], code_html()))->status === 403, 'editor POST');
});

test('custom code: the editor and Review say previews leave it out, only when there is custom code', function () {
    [$admin, , $app] = admin_setup();
    $note = "Previews don't include the custom code";
    $edit = fn (): string => $admin->handle(admin_req('GET', 'edit', [], ['query' => ['page' => 'home', 'lang' => 'hu']] + code_html()))->body;
    check(!str_contains(html_entity_decode($edit(), ENT_QUOTES), $note), 'no note without code');
    $admin->handle(admin_req('POST', 'code', ['head' => CODE_HEAD, 'body' => ''], code_html()));
    contains(html_entity_decode($edit(), ENT_QUOTES), $note);
    contains(html_entity_decode($admin->handle(admin_req('GET', 'review', [], code_html()))->body, ENT_QUOTES), $note);
});
