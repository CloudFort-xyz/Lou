<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Build\SiteIcon;

/** Put an icon link in the example site's layout, right after <?= $v->head() ?>. */
function site_icon_layout(string $root, string $links): void
{
    $file = $root . '/site/templates/layout.php';
    file_put_contents($file, str_replace('<?= $v->head() ?>', "<?= \$v->head() ?>\n" . $links, (string) file_get_contents($file)));
}

test('site icon: icon links are read from the page, SVG first, apple-touch-icon last', function () {
    $html = '<link rel="stylesheet" href="/a.css"><link rel="apple-touch-icon" href="/t.png">'
        . '<link rel="shortcut icon" href="/f.ico"><LINK REL="icon" type="image/svg+xml" href="/i.svg?v=2&amp;x=1"><link rel=icon href="/p.png">';
    check(SiteIcon::links($html) === ['/i.svg?v=2&x=1', '/f.ico', '/p.png', '/t.png'], implode(' ', SiteIcon::links($html)));
    check(SiteIcon::links('<link rel="preload" href="/x.png">') === [], 'other links are not icons');
});

test('site icon: the admin tabs show the live site\'s icon, copied into the endpoint folder', function () {
    [$admin, , $app, $db] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $lou = '<link rel="icon" href="/_lou/icon.svg" type="image/svg+xml">';
    contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, $lou, 'no icon on the site: Lou\'s');

    $png = "\x89PNG\r\n\x1a\nexample-icon";
    file_put_contents($app->siteDir . '/assets/img/icon.png', $png);
    site_icon_layout($app->root, '<link rel="icon" href="https://example.com/assets/img/icon.png?v=3" sizes="32x32">');
    (new Builder($app))->build();
    $copy = $app->outputDir() . '/_lou/site-icon.png';
    check(is_file($copy) && file_get_contents($copy) === $png, 'the icon is copied next to Lou\'s own');
    check((bool) preg_match('/<FilesMatch "\^site-icon\\\\\.">\s*Header always set Content-Security-Policy "default-src \'none\';[^"]*sandbox"/',
        (string) file_get_contents($app->outputDir() . '/_lou/.htaccess')), 'the copy is sandboxed: an SVG opened directly runs nothing');
    $site = '<link rel="icon" href="/_lou/site-icon.png" type="image/png">';
    contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, $site, 'dashboard');
    contains($admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'home', 'lang' => 'hu']]))->body, $site, 'editor');
    contains(admin_setup(loggedIn: false)[0]->handle(admin_req('GET', 'login', [], $html))->body, '<link rel="icon" href="/_lou/icon.svg"', 'a fresh install has none yet');
    $guest = new \Lou\Admin\AdminApp($app, $db, new \Lou\Admin\ArraySession([]));
    contains($guest->handle(admin_req('GET', 'login', [], $html))->body, $site, 'sign-in screen');
    // the top bar keeps Lou's logo
    contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, '<img class="brand-icon" src="/_lou/icon.svg"', 'Lou logo in the top bar');

    // an icon taken away goes away from the admin with the next build
    file_put_contents($app->root . '/site/templates/layout.php', str_replace('<link rel="icon" href="https://example.com/assets/img/icon.png?v=3" sizes="32x32">' . "\n", '', (string) file_get_contents($app->root . '/site/templates/layout.php')));
    (new Builder($app))->build();
    check(!is_file($copy), 'no stale copy');
    contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, $lou, 'back to Lou\'s icon');
});

test('site icon: icons elsewhere, outside the build, missing or of other types are not used', function () {
    $root = install();
    $app = new App($root);
    file_put_contents($root . '/site/assets/img/icon.php', '<?php echo 1;');
    file_put_contents($root . '/site/secret.svg', '<svg/>');
    site_icon_layout($root, implode("\n", ['<link rel="icon" href="https://other.example.org/icon.png">', '<link rel="icon" href="//cdn.example.net/i.png">',
        '<link rel="icon" href="data:image/png;base64,AAAA">', '<link rel="icon" href="/assets/../../site/secret.svg">', '<link rel="icon" href="/assets/img/icon.php">',
        '<link rel="icon" href="/assets/img/missing.png">', '<link rel="icon" href="assets/img/relative.png">']));
    (new Builder($app))->build();
    check(glob($app->outputDir() . '/_lou/site-icon.*') === [], 'nothing copied');
    check(SiteIcon::forAdmin($app) === ['href' => '/_lou/icon.svg', 'type' => 'image/svg+xml'], 'Lou\'s icon');
});

test('site icon: an SVG icon that could run a script is not copied to the admin\'s address', function () {
    $root = install();
    $app = new App($root);
    file_put_contents($root . '/site/assets/img/bad.svg', '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/2000/svg"><x:script>alert(1)</x:script></svg>');
    file_put_contents($root . '/site/assets/img/ok.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    site_icon_layout($root, '<link rel="icon" href="/assets/img/bad.svg" type="image/svg+xml">' . "\n" . '<link rel="icon" href="/assets/img/ok.png">');
    (new Builder($app))->build();
    check(!is_file($app->outputDir() . '/_lou/site-icon.svg'), 'the SVG stays out');
    check(SiteIcon::forAdmin($app)['href'] === '/_lou/site-icon.png', 'the next usable icon is used');
});
