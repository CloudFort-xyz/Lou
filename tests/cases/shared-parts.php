<?php

declare(strict_types=1);

use Lou\Admin\Previews;
use Lou\App;
use Lou\Build\Builder;
use Lou\Content\Site;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\View;

/** Gives the example site a logo in Site details (an image file plus {"logo": {...}} in every language). */
function shared_with_logo(App $app): void
{
    $img = imagecreatetruecolor(40, 20);
    Fs::write($app->siteDir . '/assets/img/logo.png', '');
    imagepng($img, $app->siteDir . '/assets/img/logo.png');
    foreach (['en' => 'Example Ltd. logo', 'hu' => 'Example Kft. logó'] as $lang => $alt) {
        editJson($app->siteDir . "/content/site/$lang.json", fn ($d) => $d + ['logo' => ['src' => '/assets/img/logo.png', 'alt' => $alt, 'width' => 40, 'height' => 20]]);
    }
    (new Builder($app))->build();
}

function shared_png(int $w = 300, int $h = 100): string
{
    $src = sys_get_temp_dir() . '/lou-up-' . bin2hex(random_bytes(3)) . '.png';
    imagepng(imagecreatetruecolor($w, $h), $src);
    return $src;
}

test('view: Site details texts and images are marked for the editor only in edit previews', function () {
    [, , $app] = admin_setup();
    shared_with_logo($app);
    $live = (string) file_get_contents($app->outputDir() . '/en/index.html');
    contains($live, 'alt="Example Ltd. logo" width="40" height="20">', 'the header shows the logo, not lazy');
    contains($live, '<a class="logo" href="/en/"><img src="/assets/img/logo.png');
    check(!str_contains($live, 'data-lou-site') && !str_contains($live, 'site:'), 'live HTML has no editor markers');
    $token = (new Previews($app))->editor('user:bence', true);
    $edit = (string) file_get_contents($app->outputDir() . "/_lou/p/$token/en/index.html");
    contains($edit, 'data-lou-field="site:logo" data-lou-type="image" data-lou-site="1"');
    contains($edit, 'data-lou-field="site:footer" data-lou-site="1"');

    $site = Site::load($app);
    $v = new View($site, $site->page('home', 'en'), View::MODE_EDIT);
    check($v->hasGlobal('logo') && $v->hasGlobal('company') && !$v->hasGlobal('nothing'), 'hasGlobal');
    check($v->global('logo') === '', 'global() is text only');
    check($v->globalImage('nothing') === '', 'a missing image prints nothing');
    try {
        $v->editableGlobal('a.b.c');
        check(false, 'only two levels');
    } catch (LouException) {
    }
});

test('editor: clicking a Site details text edits it for every page, in the draft, with undo', function () {
    [$admin, , $app] = admin_setup();
    $r = $admin->handle(admin_req('POST', 'save', ['page' => 'about', 'lang' => 'en', 'field' => 'site:footer', 'type' => 'html', 'value' => 'All <b>rights</b>   kept.']));
    check($r->status === 200, $r->body);
    check(body($r)['history']['undo'] === 'Text on every page', $r->body);
    check(Fs::readJson(draft_site($app) . '/content/site/en.json')['footer'] === 'All rights kept.', 'plain text, even when sent as html');
    check(Fs::readJson($app->siteDir . '/content/site/en.json')['footer'] === 'All rights reserved.', 'live untouched');
    check(Fs::readJson(draft_site($app) . '/content/site/hu.json') === Fs::readJson($app->siteDir . '/content/site/hu.json'), 'other language untouched');
    $r = $admin->handle(admin_req('POST', 'undo', ['page' => 'about', 'lang' => 'en']));
    check($r->status === 200, $r->body);
    check(!is_file(draft_site($app) . '/content/site/en.json') || Fs::readJson(draft_site($app) . '/content/site/en.json')['footer'] === 'All rights reserved.', 'undone');
    check($admin->handle(admin_req('POST', 'save', ['page' => 'about', 'lang' => 'en', 'field' => 'site:new_key', 'value' => 'x']))->status === 422, 'only existing texts');
    check($admin->handle(admin_req('POST', 'save', ['page' => 'about', 'lang' => 'en', 'field' => 'site:../../config', 'value' => 'x']))->status === 422, 'no paths');
});

test('site details: shared images are replaced in every language, descriptions per language', function () {
    [$admin, , $app] = admin_setup('editor');
    shared_with_logo($app);
    $html = ['headers' => ['accept' => 'text/html']];
    $page = $admin->handle(admin_req('GET', 'site-details', [], $html + ['query' => ['lang' => 'en']]))->body;
    contains($page, 'name="key" value="logo"');
    contains($page, 'value="Example Ltd. logo"');
    check(!str_contains($page, 'details[logo.src]'), 'an image is not shown as text fields');

    $r = $admin->handle(admin_req('POST', 'site-image', ['lang' => 'en', 'key' => 'logo', 'alt' => 'New <i>logo</i>'], $html,
        ['file' => ['name' => 'Logo.png', 'tmp_name' => shared_png(), 'error' => UPLOAD_ERR_OK, 'size' => 1]]));
    check($r->status === 303 && str_contains($r->headers['Location'], 'r=site-details&lang=en#images'), (string) $r->status);
    $en = Fs::readJson(draft_site($app, 'kliens') . '/content/site/en.json')['logo'];
    $hu = Fs::readJson(draft_site($app, 'kliens') . '/content/site/hu.json')['logo'];
    check(preg_match('#^/assets/uploads/\d{4}/logo-[a-f0-9]{8}\.webp$#', $en['src']) === 1, $en['src']);
    check($hu['src'] === $en['src'] && $hu['width'] === 300 && $en['height'] === 100, 'the file is used in every language');
    check($en['alt'] === 'New logo' && $hu['alt'] === 'Example Kft. logó', 'the description is per language');

    $r = $admin->handle(admin_req('POST', 'site-image', ['lang' => 'hu', 'key' => 'logo', 'alt' => 'Új logó'], $html));
    check($r->status === 303, 'alt-only change');
    check(Fs::readJson(draft_site($app, 'kliens') . '/content/site/hu.json')['logo'] === array_merge($hu, ['alt' => 'Új logó']), 'only the alt changed');
    check($admin->handle(admin_req('POST', 'site-image', ['lang' => 'en', 'key' => 'company', 'alt' => 'x']))->status === 422, 'texts are not images');

    // the editor's image dialog does the same for a clicked shared image
    $r = $admin->handle(admin_req('POST', 'image', ['page' => 'contact', 'lang' => 'en', 'field' => 'site:logo', 'alt' => 'Clicked'], [],
        ['file' => ['name' => 'other.png', 'tmp_name' => shared_png(200, 50), 'error' => UPLOAD_ERR_OK, 'size' => 1]]));
    check($r->status === 200 && body($r)['history']['undo'] === 'Image on every page', $r->body);
    check(Fs::readJson(draft_site($app, 'kliens') . '/content/site/hu.json')['logo']['width'] === 200, 'every language');

    submit_and_publish($admin, $app, 'Logo');
    $live = (string) file_get_contents($app->outputDir() . '/kapcsolat/index.html');
    contains($live, 'width="200" height="50"', 'published on every page');
});

test('menu editor: reorders, nests and removes pages and sets labels in the draft', function () {
    [$admin, , $app] = admin_setup('editor');
    $html = ['headers' => ['accept' => 'text/html']];
    Fs::writeJson($app->siteDir . '/menu.json', ['home', 'about', ['page' => 'services', 'icon' => 'star'], 'contact']);
    $page = $admin->handle(admin_req('GET', 'site-menu', [], $html + ['query' => ['lang' => 'en']]));
    check($page->status === 200, 'editors can open the menu editor');
    contains($page->body, 'The menu appears on every page.');
    contains($page->body, 'data-page="services" data-extra="{&quot;icon&quot;:&quot;star&quot;}"');
    contains($page->body, 'name="labels[about]"');
    contains($page->body, '?r=site-menu" aria-current="page"', 'listed under Pages in the side menu');

    $menu = [
        ['page' => 'home'],
        ['page' => 'services', 'extra' => ['icon' => 'star'], 'children' => [['page' => 'about']]],
    ];
    $r = $admin->handle(admin_req('POST', 'site-menu', ['lang' => 'en', 'menu' => json_encode($menu), 'labels' => ['about' => 'Who <b>we</b> are', 'home' => '']], $html));
    check($r->status === 303 && str_contains($r->headers['Location'], 'r=site-menu&lang=en'), (string) $r->status);
    check(Fs::readJson(draft_site($app, 'kliens') . '/menu.json') === ['home', ['page' => 'services', 'icon' => 'star', 'children' => ['about']]],
        json_encode(Fs::readJson(draft_site($app, 'kliens') . '/menu.json')));
    check(Fs::readJson(draft_site($app, 'kliens') . '/content/pages/about/en.json')['menu_label'] === 'Who we are', 'label saved, plain text');
    check(Fs::readJson($app->siteDir . '/menu.json')[3] === 'contact', 'live untouched');

    $post = fn (array $menu) => $admin->handle(admin_req('POST', 'site-menu', ['lang' => 'en', 'menu' => json_encode($menu)]));
    check($post([['page' => 'nope']])->status === 422, 'unknown pages are refused');
    check($post([['page' => 'home'], ['page' => 'about', 'children' => [['page' => 'home']]]])->status === 422, 'a page only once');
    check($post([['page' => 'home', 'children' => [['page' => 'about', 'children' => [['page' => 'contact', 'children' => [['page' => 'services']]]]]]]])->status === 422, 'depth limit');
    check($admin->handle(admin_req('POST', 'site-menu', ['lang' => 'en', 'menu' => 'not json']))->status === 422, 'broken JSON');

    $r = $admin->handle(admin_req('POST', 'site-menu', ['lang' => 'en', 'menu' => json_encode([])], $html));
    check(Fs::readJson(draft_site($app, 'kliens') . '/menu.json') === [], 'an empty menu is allowed');

    $post([['page' => 'contact'], ['page' => 'home']]);
    submit_and_publish($admin, $app, 'Menu');
    $live = (string) file_get_contents($app->outputDir() . '/en/index.html');
    $nav = strstr(strstr($live, '<ul class="menu">') ?: '', '</ul>', true) ?: '';
    check(strpos($nav, '/en/contact/') < strpos($nav, '"/en/"') && !str_contains($nav, 'about'), 'the published menu has the new order: ' . $nav);
});
