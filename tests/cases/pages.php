<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\ArraySession;
use Lou\Admin\Users;
use Lou\App;
use Lou\Build\Builder;
use Lou\Content\PageMaker;
use Lou\Content\Site;
use Lou\Db\Database;
use Lou\LouException;
use Lou\Support\Fs;

test('pages: a new page starts hidden in every language, from the blank type, a page type or a copy', function () {
    $root = install();
    $app = new App($root);
    $m = new PageMaker($app);
    check(array_keys($m->types()) === ['blank'], 'a site without page types gets the blank page');

    $id = $m->create(['hu' => 'Nyári ajánlat', 'en' => 'Summer offer'], 'blank', parent: 'services', menu: true);
    check($id === 'nyari-ajanlat', $id);
    $hu = Fs::readJson("$root/site/content/pages/$id/hu.json");
    $en = Fs::readJson("$root/site/content/pages/$id/en.json");
    check($hu['slug'] === 'nyari-ajanlat' && $en['slug'] === 'summer-offer' && $en['title'] === 'Summer offer', json_encode([$hu, $en], JSON_UNESCAPED_UNICODE));
    check($hu['parent'] === 'services' && $hu['template'] === 'page' && $hu['visibility'] === 'hidden' && $en['visibility'] === 'hidden', 'hidden, under services');
    $menu = Fs::readJson("$root/site/menu.json");
    check(in_array(['page' => 'services', 'children' => [$id]], $menu, true), 'in the menu under its parent: ' . json_encode($menu));

    // a second page with the same title gets its own id and slugs
    $two = $m->create(['hu' => 'Nyári ajánlat'], 'blank', parent: 'services');
    check($two === 'nyari-ajanlat-2' && Fs::readJson("$root/site/content/pages/$two/hu.json")['slug'] === 'nyari-ajanlat-2', $two);
    check(Fs::readJson("$root/site/content/pages/$two/en.json")['title'] === 'Nyári ajánlat', 'other languages start with the default title');

    // page types replace the blank page
    Fs::writeJson("$root/site/page-types/offer.json", ['label' => ['en' => 'Offer', 'hu' => 'Ajánlat'], 'template' => 'page', 'parent' => 'services',
        'fields' => ['hero' => ['title' => 'New offer']]]);
    check(array_keys($m->types()) === ['offer'], 'own types only');
    $o = $m->create(['hu' => 'Téli ajánlat'], 'offer');
    $d = Fs::readJson("$root/site/content/pages/$o/hu.json");
    check($d['parent'] === 'services' && $d['fields']['hero']['title'] === 'New offer', json_encode($d));

    // a copy keeps the content, not the title, slug or settings
    $c = $m->create(['hu' => 'Rólunk 2', 'en' => 'About 2'], copy: 'about', parent: '');
    $d = Fs::readJson("$root/site/content/pages/$c/en.json");
    $about = Fs::readJson("$root/site/content/pages/about/en.json");
    check($d['fields'] === $about['fields'] && $d['title'] === 'About 2' && !isset($d['menu_label']) && !isset($d['parent']), json_encode($d));

    foreach ([[['en' => 'x'], 'offer'], [['hu' => 'x'], 'nope'], [['hu' => 'x'], null]] as [$titles, $type]) {
        try {
            $m->create($titles, $type);
            check(false, 'must fail: ' . json_encode([$titles, $type]));
        } catch (LouException) {
        }
    }

    // hidden: not built live, but the build works
    (new Builder($app))->build();
    $file = "$root/public/szolgaltatasok/nyari-ajanlat/index.html";
    check(!is_file($file) || !str_contains((string) file_get_contents($file), 'Nyári ajánlat'), 'not live while hidden');
    check(!(new PageMaker($app))->wasLive($id), 'never live');
});

test('pages: duplicate any page as a hidden copy; delete writes the redirects and leaves the menu', function () {
    $root = install();
    $app = new App($root);
    (new Builder($app))->build();
    $m = new PageMaker($app);

    $copy = $m->duplicate('about');
    $d = Fs::readJson("$root/site/content/pages/$copy/en.json");
    check($copy === 'about-2' && $d['slug'] === 'about-us-2' && $d['title'] === 'About us (2)' && $d['visibility'] === 'hidden', json_encode($d));
    foreach (['home', 'not-found', 'nope'] as $bad) {
        try {
            $m->duplicate($bad);
            check(false, "$bad must not be copied");
        } catch (LouException) {
        }
    }

    check($m->blocker('home') !== null && $m->blocker('contact') !== null && $m->blocker('thank-you') !== null, 'home, pages in templates and config stay');
    check($m->blocker('about') === null, 'about can go');
    check(!$m->wasLive('about-2') && $m->wasLive('about'), 'live state comes from the last publish');

    $m->delete('about');
    check(!is_dir("$root/site/content/pages/about"), 'deleted');
    check(!in_array('about', Fs::readJson("$root/site/menu.json"), true), 'out of the menu');
    $redirects = Fs::readJson("$root/site/redirects.json");
    $froms = array_column($redirects, 'to', 'from');
    check(($froms['/rolunk/'] ?? null) === ['page' => 'home', 'lang' => 'hu'] && ($froms['/en/about-us/'] ?? null) === ['page' => 'home', 'lang' => 'en'], json_encode($redirects));
    $r = (new Builder($app))->build();
    check(!array_filter($r['warnings'], fn ($w) => str_contains($w, 'Removed page')), 'no "removed page" warning: ' . json_encode($r['warnings']));

    // a copy that was never live leaves no redirect; 410 on request
    $m->delete('about-2');
    check(count(Fs::readJson("$root/site/redirects.json")) === 2, 'nothing to redirect');
    $m->delete('services', 'gone');
    $gone = array_filter(Fs::readJson("$root/site/redirects.json"), fn ($e) => ($e['status'] ?? 0) === 410);
    check(count($gone) === 2, json_encode(Fs::readJson("$root/site/redirects.json")));
    (new Builder($app))->build();
    contains((string) file_get_contents("$root/public/.htaccess"), '/szolgaltatasok');
});

test('pages: the admin adds, copies and deletes pages in the draft; contributors may add but not delete; slugs stay editable until live', function () {
    [$admin, , $app] = admin_setup('editor');
    $html = ['headers' => ['accept' => 'text/html']];
    $list = $admin->handle(admin_req('GET', 'pages', [], $html))->body;
    contains($list, 'r=page-new');
    contains($list, 'r=page-delete&amp;page=about');
    $form = $admin->handle(admin_req('GET', 'page-new', [], $html));
    contains($form->body, '<li><a href="/_lou/admin.php?r=pages" aria-current="page"><span>All pages</span>', 'the menu marks Pages → All pages');
    check($form->status === 200, $form->body);
    contains($form->body, 'name="title[hu]"');
    contains($form->body, 'value="copy:"');

    $r = $admin->handle(admin_req('POST', 'page-new', ['title' => ['hu' => 'Kampány', 'en' => 'Campaign'], 'from' => 'blank', 'parent' => '-', 'menu' => '1'], $html));
    check($r->status === 303 && str_contains($r->headers['Location'] ?? '', 'page=kampany'), json_encode($r->headers) . $r->body);
    $draft = draft_site($app, 'kliens');
    check(Fs::readJson("$draft/content/pages/kampany/hu.json")['visibility'] === 'hidden', 'hidden in the draft');
    check(in_array('kampany', Fs::readJson("$draft/menu.json"), true), 'in the menu');
    check(!is_dir("$app->siteDir/content/pages/kampany"), 'site/ untouched');

    $edit = $admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'kampany', 'lang' => 'hu']]))->body;
    contains($edit, 'data-can-slug="1"', 'an editor may change the slug of a page that was never live');
    $edit = $admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'about', 'lang' => 'hu']]))->body;
    contains($edit, 'data-can-slug=""', 'but not of a live page');
    $admin->handle(admin_req('POST', 'meta', ['page' => 'kampany', 'lang' => 'hu', 'slug' => 'nyari-kampany']));
    check(Fs::readJson("$draft/content/pages/kampany/hu.json")['slug'] === 'nyari-kampany', 'slug changed');
    $admin->handle(admin_req('POST', 'meta', ['page' => 'about', 'lang' => 'hu', 'slug' => 'rolunk-uj']));
    check(Fs::readJson("$draft/content/pages/about/hu.json")['slug'] === 'rolunk', 'live slug kept');

    // the list shows pages as a tree: a page right below its parent, with a link to add one under it
    $admin->handle(admin_req('POST', 'page-new', ['title' => ['hu' => 'Tanácsadás'], 'from' => 'blank', 'parent' => 'services'], $html));
    $list = $admin->handle(admin_req('GET', 'pages', [], $html))->body;
    preg_match_all('#id: <code>([a-z0-9-]+)</code>#', $list, $m);
    $order = $m[1];
    check($order[0] === 'home' && $order[array_search('services', $order, true) + 1] === 'tanacsadas', 'tree order: ' . implode(', ', $order));
    contains($list, 'r=page-new&amp;parent=services');
    contains($admin->handle(admin_req('GET', 'page-new', [], $html + ['query' => ['parent' => 'services']]))->body, '<option value="services" selected');

    $r = $admin->handle(admin_req('POST', 'page-duplicate', ['page' => 'about'], $html));
    check($r->status === 303 && str_contains($r->headers['Location'] ?? '', 'page=about-2'), json_encode($r->headers));

    $confirm = $admin->handle(admin_req('GET', 'page-delete', [], $html + ['query' => ['page' => 'about']]));
    contains($confirm->body, 'name="to" value="gone"');
    $blocked = $admin->handle(admin_req('GET', 'page-delete', [], $html + ['query' => ['page' => 'contact']]))->body;
    check(!str_contains($blocked, 'name="to"'), 'no delete form for a page the design links to');
    $r = $admin->handle(admin_req('POST', 'page-delete', ['page' => 'about', 'to' => 'page', 'to_page' => 'services'], $html));
    check($r->status === 303 && !is_dir("$draft/content/pages/about"), 'deleted in the draft');
    $to = array_column(Fs::readJson("$draft/redirects.json"), 'to', 'from');
    check(($to['/rolunk/'] ?? null) === ['page' => 'services', 'lang' => 'hu'], json_encode($to));

    // contributors may add and copy, but delete only repeatable pages
    (new Users($app->varDir . '/users.json'))->add('helper', 'helper-password-1', 'contributor');
    $contrib = new AdminApp($app, new Database($app->databaseFile()), new ArraySession(['user' => 'helper', 'role' => 'contributor',
        'sv' => (new Users($app->varDir . '/users.json'))->sessionVersion('helper'), 'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
    check(!str_contains($contrib->handle(admin_req('GET', 'pages', [], $html))->body, 'r=page-delete'), 'no Delete for contributors');
    $r = $contrib->handle(admin_req('POST', 'page-delete', ['page' => 'services']));
    check($r->status === 422 && is_dir(draft_site($app, 'helper') . '/content/pages/services') === false && is_dir("$app->siteDir/content/pages/services"), $r->body);
    $r = $contrib->handle(admin_req('POST', 'page-new', ['title' => ['hu' => 'Segéd'], 'from' => 'copy:', 'copy' => 'kapcsolat-nincs', 'parent' => ''], $html));
    check($r->status !== 303, 'an unknown page to copy is refused');
    $r = $contrib->handle(admin_req('POST', 'page-new', ['title' => ['hu' => 'Segéd'], 'from' => 'copy:', 'copy' => 'services', 'parent' => 'services'], $html));
    check($r->status === 303 && Fs::readJson(draft_site($app, 'helper') . '/content/pages/seged/hu.json')['parent'] === 'services', $r->body);
});

test('pages: assistants list page types and create, copy and delete pages in their draft', function () {
    [$mcp, $token, $app] = bridge_setup();
    (new Builder($app))->build();
    $res = call_tool($mcp, $token, 'list_page_types', []);
    check(empty($res['isError']) && str_contains(json_encode($res), 'blank'), json_encode($res));
    $res = call_tool($mcp, $token, 'create_page', ['titles' => ['en' => 'Pricing', 'hu' => 'Árak'], 'type' => 'blank', 'menu' => true]);
    check(empty($res['isError']), json_encode($res));
    $dir = (glob($app->varDir . '/drafts/*', GLOB_ONLYDIR) ?: [])[0] . '/site';
    check(Fs::readJson("$dir/content/pages/arak/en.json")['visibility'] === 'hidden', 'hidden in the draft');
    $res = call_tool($mcp, $token, 'duplicate_page', ['id' => 'services']);
    check(empty($res['isError']) && is_dir("$dir/content/pages/services-2"), json_encode($res));
    $res = call_tool($mcp, $token, 'delete_page', ['id' => 'about', 'redirect_to' => 'gone']);
    check(empty($res['isError']) && !is_dir("$dir/content/pages/about"), json_encode($res));
    $res = call_tool($mcp, $token, 'delete_page', ['id' => 'home']);
    check(!empty($res['isError']), 'home stays');
});

test('menu: page settings put a page in the menu or take it out; the menu editor marks pages that are not live', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $edit = $admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'thank-you', 'lang' => 'hu']]))->body;
    check(str_contains($edit, 'name="in_menu" value="1">'), 'not ticked: thank-you is not in the menu');
    $admin->handle(admin_req('POST', 'meta', ['page' => 'thank-you', 'lang' => 'hu', 'title' => 'Köszönjük!', 'in_menu_sent' => '1', 'in_menu' => '1']));
    $draft = draft_site($app);
    check(in_array('thank-you', Fs::readJson("$draft/menu.json"), true), 'added: ' . json_encode(Fs::readJson("$draft/menu.json")));
    $meta = json_decode($admin->handle(admin_req('GET', 'meta', [], ['query' => ['page' => 'thank-you', 'lang' => 'hu']]))->body, true);
    check($meta['in_menu'] === true && $meta['menuable'] === true, json_encode($meta));
    $admin->handle(admin_req('POST', 'meta', ['page' => 'services', 'lang' => 'hu', 'in_menu_sent' => '1']));
    check(!(new PageMaker(new App($app->root, $draft)))->inMenu('services'), 'services taken out');
    $admin->handle(admin_req('POST', 'meta', ['page' => 'about', 'lang' => 'hu', 'title' => 'Rólunk']));
    check((new PageMaker(new App($app->root, $draft)))->inMenu('about'), 'a save without the menu box leaves the menu alone');

    $admin->handle(admin_req('POST', 'visibility', ['id' => 'about', 'visibility' => 'hidden', 'back' => 'pages']));
    $menu = $admin->handle(admin_req('GET', 'site-menu', [], $html))->body;
    contains($menu, 'class="menu-grip" draggable="true"');
    check((bool) preg_match('#data-page="about".*?badge-warn#s', $menu), 'hidden badge on about');
});

test('menu: assistants read the menu with get_menu and replace it with save_menu', function () {
    [$mcp, $token, $app] = bridge_setup();
    $res = call_tool($mcp, $token, 'get_menu', []);
    $data = json_decode($res['content'][0]['text'] ?? '{}', true);
    check(array_column($data['menu'] ?? [], 'page') === ['home', 'about', 'services', 'contact'], json_encode($res));
    check(in_array('thank-you', array_column($data['not_in_menu'], 'page'), true), 'pages outside the menu');
    $res = call_tool($mcp, $token, 'save_menu', ['menu' => ['home', ['page' => 'services', 'children' => ['about']], 'contact'], 'labels' => ['en' => ['contact' => 'Say hello']]]);
    check(empty($res['isError']), json_encode($res));
    $dir = (glob($app->varDir . '/drafts/*', GLOB_ONLYDIR) ?: [])[0] . '/site';
    check(Fs::readJson("$dir/menu.json") === ['home', ['page' => 'services', 'children' => ['about']], 'contact'], json_encode(Fs::readJson("$dir/menu.json")));
    check(Fs::readJson("$dir/content/pages/contact/en.json")['menu_label'] === 'Say hello', 'label set');
    $res = call_tool($mcp, $token, 'save_menu', ['menu' => ['home', 'nope']]);
    check(!empty($res['isError']), 'unknown pages are refused');
});
