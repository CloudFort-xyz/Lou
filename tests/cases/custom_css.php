<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\ArraySession;
use Lou\App;
use Lou\Backup\Backup;
use Lou\Bridge\PathPolicy;
use Lou\Build\Builder;
use Lou\Build\CustomCss;
use Lou\Content\History;
use Lou\Content\Workspace;
use Lou\Setup\ThemeLibrary;
use Lou\Support\Fs;
use Lou\View;

const CSS_RULE = ".hero h1 {\n  letter-spacing: -0.02em;\n}\n";

function css_html(): array
{
    return ['headers' => ['accept' => 'text/html']];
}

test('custom css: HTML and PHP are refused; braces, comments, quotes and other sites are warned about', function () {
    check(CustomCss::check(CSS_RULE) === [], 'plain CSS passes');
    foreach (["<style>body{}</style>", "</style><script>x()</script>", "<?php echo 1; ?>", "<!-- x -->", "a{}<SCRIPT>"] as $bad) {
        check(CustomCss::check($bad) !== [], "refused: $bad");
    }
    check(CustomCss::check("a::after { content: '<' }") === [], 'a lone < in a string is fine');
    check(CustomCss::check(str_repeat('a', CustomCss::MAX_BYTES + 1)) !== [], 'too large');
    check(CustomCss::check("a{}\xff") !== [], 'not UTF-8');

    check(CustomCss::warnings(CSS_RULE) === [], 'no warnings: ' . implode(' ', CustomCss::warnings(CSS_RULE)));
    check(CustomCss::warnings("a { b: '}' }\n/* { */\nc { content: \"\\\"{\" }") === [], 'braces inside strings and comments do not count');
    check(CustomCss::warnings("a {\n  color: red;\n\nb { color: blue; }") === ['The { on line 1 is never closed with }.'], implode(' ', CustomCss::warnings("a {\n  color: red;\n\nb { color: blue; }")));
    check(CustomCss::warnings("a { }\n}\n") === ['The } on line 2 has no { to close.'], 'stray }');
    check(CustomCss::warnings("a {\nb {\n") === ['2 { are never closed with } (the first on line 1).'], 'two open');
    check(CustomCss::warnings("a { }\n/* note") === ['A comment that starts on line 2 is never closed with */.'], 'open comment');
    check(CustomCss::warnings("a { content: 'x;\n}") === ['A text in quotes on line 1 is not closed on the same line.'], implode(' ', CustomCss::warnings("a { content: 'x;\n}")));
    $ext = CustomCss::warnings("@import url('https://fonts.example.com/css?family=X');\nb { background: url(//cdn.example.org/a.png) }\nc { background: url(/assets/img/hero.svg) }");
    check(count($ext) === 1 && str_contains($ext[0], 'fonts.example.com, cdn.example.org'), implode(' ', $ext));
    $tr = fn (string $s, array $v): string => 'HU:' . $s . json_encode($v);
    check(CustomCss::warnings("}", $tr) === ['HU:The } on line {line} has no { to close.{"line":1}'], 'translatable');

    check(CustomCss::clean("a{}\r\nb{}\r\n\r\n") === "a{}\nb{}\n", 'line endings and trailing blank lines');
    check(CustomCss::clean(" \n\t") === '', 'whitespace is nothing');
});

test('custom css: every page links it after the theme stylesheet, in live builds, previews and error pages', function () {
    $root = install();
    $app = new App($root);
    (new Builder($app))->build();
    check(!is_file($app->outputDir() . '/custom.css'), 'no file without custom CSS');
    check(!str_contains((string) file_get_contents($app->outputDir() . '/index.html'), 'custom.css'), 'no link without custom CSS');

    Fs::write("$root/site/custom.css", CSS_RULE);
    $r = (new Builder($app))->build();
    check(!preg_grep('/Custom CSS/', $r['warnings']), implode("\n", $r['warnings']));
    check((string) file_get_contents($app->outputDir() . '/custom.css') === CSS_RULE, 'copied to /custom.css');
    $v = substr(md5(CSS_RULE), 0, 8);
    foreach (['index.html', 'en/about-us/index.html', '404.html'] as $f) {
        $html = (string) file_get_contents($app->outputDir() . "/$f");
        check(preg_match('#css/site\.css\?v=[0-9a-f]+">\s*<link rel="stylesheet" href="/custom\.css\?v=' . $v . '">\n</head>#', $html) === 1, "$f: linked after the theme CSS, right before </head>");
        check(substr_count($html, '/custom.css') === 1, "$f: once");
    }
    // during maintenance /custom.css stays reachable, like /assets/
    contains((string) file_get_contents($app->outputDir() . '/.htaccess'), '# LOU:MAINTENANCE');

    $out = $root . '/preview-css';
    (new Builder($app))->build(View::MODE_PREVIEW, $out, '/_lou/p/abc');
    contains((string) file_get_contents("$out/index.html"), '<link rel="stylesheet" href="/_lou/p/abc/custom.css?v=' . $v . '">');
    check(is_file("$out/custom.css"), 'in the preview too');

    // a broken file still builds, with a warning
    Fs::write("$root/site/custom.css", "a {\n");
    $r = (new Builder($app))->build();
    check((bool) preg_grep('/^Custom CSS: The \{ on line 1/', $r['warnings']), implode("\n", $r['warnings']));
});

test('custom css: admins save it to their draft, it goes live through Review and History; editors cannot open it', function () {
    [$admin, , $app, $db] = admin_setup();
    $page = $admin->handle(admin_req('GET', 'custom-css', [], css_html()));
    check($page->status === 200, (string) $page->status);
    contains($page->body, 'data-tab-indent');
    contains($page->body, 'The live site has no custom CSS yet.');
    contains($admin->handle(admin_req('GET', 'theme', [], css_html()))->body, '?r=custom-css">Custom CSS</a>');

    $r = $admin->handle(admin_req('POST', 'custom-css', ['css' => CSS_RULE, '_csrf' => 'wrong'], css_html()));
    check($r->status === 403 && !is_file(draft_site($app) . '/custom.css'), 'CSRF');

    // HTML is refused and what was typed stays in the box
    $r = $admin->handle(admin_req('POST', 'custom-css', ['css' => "<style>\n.x{color:red}\n</style>"], css_html()));
    check($r->status === 422 && str_contains($r->body, 'Not saved') && str_contains($r->body, '.x{color:red}'), $r->body);
    check(!is_file(draft_site($app) . '/custom.css'), 'nothing saved');

    $r = $admin->handle(admin_req('POST', 'custom-css', ['css' => str_replace("\n", "\r\n", CSS_RULE) . "\r\n"], css_html()));
    check($r->status === 303, $r->body);
    check((string) file_get_contents(draft_site($app) . '/custom.css') === CSS_RULE, 'saved to the draft, cleaned');
    check(!is_file($app->siteDir . '/custom.css') && !str_contains((string) file_get_contents($app->outputDir() . '/index.html'), 'custom.css'), 'not live yet');
    check((string) $db->run("SELECT detail FROM audit_log WHERE action = 'custom-css'")->fetchColumn() !== '', 'audit-logged');
    contains($admin->handle(admin_req('GET', 'custom-css', [], css_html()))->body, 'Your draft changes the custom CSS.');
    contains($admin->handle(admin_req('GET', 'review', [], css_html()))->body, 'Custom CSS (every page)');

    submit_and_publish($admin, $app, 'Tighter headings');
    contains((string) file_get_contents($app->outputDir() . '/index.html'), '/custom.css?v=');
    check(count((new History($app))->all('custom.css')) === 1, 'in History');
    contains($admin->handle(admin_req('GET', 'custom-css', [], css_html()))->body, 'The live site uses custom CSS.');

    // the same again is no change; a mistake is saved with a warning
    $admin->handle(admin_req('POST', 'custom-css', ['css' => CSS_RULE], css_html()));
    check(!Workspace::draft($app, 'user:bence')->exists() || !Workspace::draft($app, 'user:bence')->hasChanges(), 'nothing changed');
    $admin->handle(admin_req('POST', 'custom-css', ['css' => CSS_RULE . "a {\n"], css_html()));
    $page = $admin->handle(admin_req('GET', 'custom-css', [], css_html()))->body;
    contains($page, 'Check the CSS.');
    contains($page, 'The { on line 4 is never closed with }.');

    // an empty box removes it
    $admin->handle(admin_req('POST', 'custom-css', ['css' => "  \n"], css_html()));
    check(!is_file(draft_site($app) . '/custom.css'), 'removed in the draft');
    submit_and_publish($admin, $app, 'No custom CSS');
    check(!is_file($app->siteDir . '/custom.css') && !str_contains((string) file_get_contents($app->outputDir() . '/index.html'), 'custom.css'), 'gone from the site');

    foreach (['editor', 'contributor'] as $role) {
        $other = new AdminApp($app, $db, new ArraySession(['user' => 'kliens', 'sv' => (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('kliens'), 'role' => $role, 'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
        check($other->handle(admin_req('GET', 'custom-css', [], css_html()))->status === 403, "$role GET");
        check($other->handle(admin_req('POST', 'custom-css', ['css' => 'a{}'], css_html()))->status === 403, "$role POST");
    }
});

test('custom css: assistants can write it (with warnings in the answer) and submit it; HTML is refused', function () {
    [$mcp, $token, $app] = bridge_setup();
    check(PathPolicy::checkContent('custom.css', CSS_RULE) === [] && PathPolicy::checkContent('custom.css', '<script>') !== [], 'policy');
    $r = call_tool($mcp, $token, 'write_site_file', ['path' => 'custom.css', 'content' => '<style>a{}</style>']);
    check($r['isError'] === true, 'HTML refused');
    $r = call_tool($mcp, $token, 'write_site_file', ['path' => 'site/custom.css', 'content' => "a {\n"]);
    check($r['isError'] === false && str_contains($r['content'][0]['text'], 'Check the CSS: The { on line 1 is never closed'), $r['content'][0]['text']);
    $r = call_tool($mcp, $token, 'write_site_file', ['path' => 'custom.css', 'content' => CSS_RULE]);
    check($r['isError'] === false && !str_contains($r['content'][0]['text'], 'Check the CSS'), $r['content'][0]['text']);
    $r = call_tool($mcp, $token, 'submit_for_review', ['summary' => 'Headings']);
    check($r['isError'] === false, $r['content'][0]['text']);
    check(Workspace::staging($app)->changedFiles() === ['custom.css'], implode(',', Workspace::staging($app)->changedFiles()));
    contains((string) file_get_contents(dirname(__DIR__, 2) . '/docs/SPEC.md'), 'assistants may');
});

test('custom css: themes leave it alone; it is design in backups and comes with the current theme download', function () {
    $root = install();
    $app = new App($root);
    Fs::write("$root/site/custom.css", CSS_RULE);
    check(Backup::partOf('custom.css') === 'design', 'design part');

    $lib = new ThemeLibrary($app);
    $id = $lib->keepActive('Current', 'bence');
    check(!is_file($lib->siteDir($id) . '/custom.css'), 'not stored with a theme');
    check((string) file_get_contents($lib->composeSite($id) . '/custom.css') === CSS_RULE, 'theme previews keep the site\'s custom CSS');

    $zip = $root . '/t.zip';
    $lib->writeZip(null, $zip);
    $z = new ZipArchive();
    $z->open($zip);
    check($z->getFromName('site/custom.css') === CSS_RULE, 'current theme download includes it');
    $z->close();
    $lib->writeZip($id, $zip);
    $z->open($zip);
    check($z->getFromName('site/custom.css') === false, 'a stored theme has none');
    $z->close();
});
