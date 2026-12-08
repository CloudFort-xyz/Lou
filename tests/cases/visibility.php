<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\ArraySession;
use Lou\Admin\Users;
use Lou\App;
use Lou\Build\Builder;
use Lou\Content\ContentStore;
use Lou\Content\Site;
use Lou\Db\Database;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\View;

/** Sets "visibility" in every language file of a page of a test install. */
function visibility_set(string $root, string $page, ?string $vis): void
{
    foreach (['hu', 'en'] as $lang) {
        editJson("$root/site/content/pages/$page/$lang.json", function (array $d) use ($vis): array {
            unset($d['visibility']);
            return $vis === null ? $d : $d + ['visibility' => $vis];
        });
    }
}

/** A child page under "services" (/szolgaltatasok/tanacsadas/, /en/services/consulting/) that links to its parent. */
function visibility_child(string $root): void
{
    foreach (['hu' => 'tanacsadas', 'en' => 'consulting'] as $lang => $slug) {
        Fs::writeJson("$root/site/content/pages/consulting/$lang.json", ['slug' => $slug, 'title' => ucfirst($slug), 'parent' => 'services',
            'template' => 'page', 'fields' => ['hero' => ['title' => ucfirst($slug)]]]);
    }
}

test('visibility: a hidden page is not built live, leaves the menu and sitemap, and its address redirects (302) to the parent', function () {
    $root = install();
    visibility_child($root);
    $app = new App($root);
    (new Builder($app))->build();
    check(is_file("$root/public/szolgaltatasok/index.html"), 'live at first');

    visibility_set($root, 'services', 'hidden');
    $r = (new Builder($app))->build();
    foreach (['szolgaltatasok', 'en/services', 'szolgaltatasok/tanacsadas', 'en/services/consulting'] as $path) {
        $file = "$root/public/$path/index.html";
        check(is_file($file) && str_contains((string) file_get_contents($file), 'http-equiv="refresh"'), "$path: only a redirect page is left");
    }
    $ht = (string) file_get_contents("$root/public/.htaccess");
    contains($ht, 'RedirectMatch 302 "^/szolgaltatasok/?$" "/"', 'the hidden page goes to its parent (here: home) with a temporary redirect');
    contains($ht, 'RedirectMatch 302 "^/szolgaltatasok/tanacsadas/?$" "/"', 'its child is hidden with it');
    contains($ht, 'RedirectMatch 302 "^/en/services/?$" "/en/"');
    $home = (string) file_get_contents("$root/public/index.html");
    check(!str_contains($home, '/szolgaltatasok/'), 'not in the menu');
    check(!str_contains((string) file_get_contents("$root/public/sitemap.xml"), 'szolgaltatasok'), 'not in the sitemap');
    $redirects = Fs::readJson("$root/site/redirects.json");
    check(!array_filter($redirects, fn ($e) => str_contains((string) $e['from'], 'szolgaltatasok')), 'no permanent redirect written: ' . json_encode($redirects));
    check(isset(Fs::readJson("$root/var/manifest.json")['services|hu']), 'its address stays in the manifest');
    check(!array_filter($r['warnings'], fn ($w) => str_contains($w, 'Removed page')), 'not reported as a removed page');

    // shown again: back as it was, the 302s are gone, and still no 301
    visibility_set($root, 'services', null);
    (new Builder($app))->build();
    contains((string) file_get_contents("$root/public/szolgaltatasok/tanacsadas/index.html"), 'Tanacsadas');
    check(!str_contains((string) file_get_contents("$root/public/.htaccess"), 'RedirectMatch 302'), 'temporary redirects removed');
    check(Fs::readJson("$root/site/redirects.json") === $redirects, 'redirects.json unchanged');
    contains((string) file_get_contents("$root/public/index.html"), '/szolgaltatasok/', 'back in the menu');
});

test('visibility: previews and the editor still build a hidden page, marked noindex, but lists and the menu skip it', function () {
    $root = install();
    visibility_child($root);
    visibility_set($root, 'services', 'hidden');
    $out = "$root/var/preview";
    (new Builder(new App($root)))->build(View::MODE_PREVIEW, $out);
    $page = (string) file_get_contents("$out/szolgaltatasok/index.html");
    contains($page, '<meta name="robots" content="noindex">');
    check(!str_contains((string) file_get_contents("$out/index.html"), 'href="/szolgaltatasok/"'), 'the preview menu shows what the live site will');
    check(is_file("$out/szolgaltatasok/tanacsadas/index.html"), 'its child too');
});

test('visibility: an unlisted page is built and reachable but left out of the menu, children(), sitemap and search', function () {
    $root = install();
    visibility_child($root);
    foreach (['hu', 'en'] as $lang) {
        editJson("$root/site/content/pages/consulting/$lang.json", fn ($d) => $d + ['visibility' => 'unlisted']);
    }
    visibility_set($root, 'about', 'unlisted');
    Fs::write("$root/site/templates/page.php", '<?php /** @var Lou\View $v */ $v->layout("layout") ?>'
        . '<ul class="kids"><?php foreach ($v->children("services") as $c): ?><li><?= $c["title"] ?></li><?php endforeach ?></ul>');
    (new Builder(new App($root)))->build();
    $about = (string) file_get_contents("$root/public/rolunk/index.html");
    contains($about, '<meta name="robots" content="noindex">');
    check(!str_contains($about, '<link rel="alternate" hreflang='), 'no hreflang links for an unlisted page');
    check(!str_contains((string) file_get_contents("$root/public/index.html"), 'href="/rolunk/"'), 'not in the menu');
    check(!str_contains((string) file_get_contents("$root/public/sitemap.xml"), '/rolunk/'), 'not in the sitemap');
    contains((string) file_get_contents("$root/public/szolgaltatasok/index.html"), '<ul class="kids"></ul>', 'children() skips unlisted pages');
    check(is_file("$root/public/szolgaltatasok/tanacsadas/index.html"), 'but it is built');
    $index = implode('', array_map('file_get_contents', glob("$root/public/_lou/search/*.json") ?: []));
    check(!str_contains($index, 'rolunk'), 'not in the site search');
});

test('visibility: hidden collection entries leave lists, term pages, feeds and neighbours; unlisted ones only when asked', function () {
    $root = install();
    collections_site($root, 10);
    editJson("$root/site/collections/news.json", fn ($c) => $c + ['feed' => true]);
    editJson("$root/site/content/entries/news/anniversary/shared.json", fn ($d) => $d + ['visibility' => 'hidden']);
    editJson("$root/site/content/entries/news/new-line/en.json", fn ($d) => $d + ['visibility' => 'unlisted']);
    file_put_contents("$root/site/templates/home.php", '<?php /** @var Lou\View $v */ $v->layout("layout") ?>'
        . '<ul class="all"><?php foreach ($v->entries("news", unlisted: true) as $e): ?><li><?= $e["title"] ?></li><?php endforeach ?></ul>');
    $app = new App($root);
    (new Builder($app))->build();
    $list = (string) file_get_contents("$root/public/en/news/index.html");
    check(!str_contains($list, 'Ten years') && !str_contains($list, 'A new product line') && str_contains($list, 'Our new office'), "list: $list");
    check(!is_file("$root/public/en/news/anniversary/index.html") || str_contains((string) file_get_contents("$root/public/en/news/anniversary/index.html"), 'http-equiv="refresh"'), 'hidden entry not built');
    contains((string) file_get_contents("$root/public/.htaccess"), 'RedirectMatch 302 "^/en/news/anniversary/?$" "/en/news/"');
    contains((string) file_get_contents("$root/public/en/news/new-line/index.html"), 'noindex', 'unlisted entry built, noindex');
    contains((string) file_get_contents("$root/public/hirek/new-line-hu/index.html"), 'Új termékcsalád', 'unlisted only in English');
    $hu = (string) file_get_contents("$root/public/hirek/index.html");
    contains($hu, 'Új termékcsalád', 'the Hungarian entry is still listed');
    $home = (string) file_get_contents("$root/public/en/index.html");
    contains($home, '<li>A new product line</li>', 'entries(unlisted: true) includes it');
    check(!str_contains($home, 'Ten years'), 'never a hidden one');
    check(!str_contains((string) file_get_contents("$root/public/en/news/feed.xml"), 'Ten years'), 'not in the feed');
    check(!str_contains((string) file_get_contents("$root/public/sitemap.xml"), 'anniversary'), 'not in the sitemap');
    // the products term only has hidden/unlisted entries in English now: no term page
    check(!is_file("$root/public/en/news/topic/products/index.html"), 'a term page with only hidden or unlisted entries is not built');
    check(!str_contains((string) file_get_contents("$root/public/en/news/new-office/index.html"), 'rel="next"'), 'next() skips entries that are not listed');
});

test('visibility: entries follow their base page, and the home and not-found pages cannot be hidden', function () {
    $root = install();
    collections_site($root);
    visibility_set($root, 'news', 'hidden');
    $site = Site::load(new App($root), '', true);
    check($site->page('news/new-office', 'en')?->isHidden() === true, 'an entry of a hidden base page is hidden');
    check(!in_array('news/new-office', array_map(fn ($p) => $p->id, $site->allPages()), true), 'not built live');
    check(in_array('news/new-office', array_map(fn ($p) => $p->id, Site::load(new App($root))->allPages()), true), 'but the admin sees it');

    visibility_set($root, 'news', null);
    editJson("$root/site/content/pages/home/en.json", fn ($d) => $d + ['visibility' => 'hidden']);
    try {
        Site::load(new App($root));
        check(false, 'a hidden home page must fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'always live');
    }
    editJson("$root/site/content/pages/home/en.json", fn ($d) => array_diff_key($d, ['visibility' => 1]));
    editJson("$root/site/content/entries/news/new-office/shared.json", fn ($d) => $d + ['visibility' => 'secret']);
    try {
        Site::load(new App($root));
        check(false, 'an unknown visibility must fail');
    } catch (LouException $e) {
        contains($e->getMessage(), '"visibility" must be');
    }
});

test('visibility: ContentStore sets it for pages and entries, in every language or one, and keeps the site loadable', function () {
    $root = install();
    collections_site($root);
    $c = new ContentStore(new App($root));
    check($c->setVisibility(['about', 'news/new-office'], 'hidden') === ['about', 'news/new-office'], 'both changed');
    check(Fs::readJson("$root/site/content/pages/about/en.json")['visibility'] === 'hidden', 'page: in every language file');
    check(Fs::readJson("$root/site/content/entries/news/new-office/shared.json")['visibility'] === 'hidden', 'entry: in shared.json');
    check($c->setVisibility(['about'], 'hidden') === [], 'nothing to change the second time');

    $c->setVisibility(['news/new-office'], 'live', ['en']);
    check(!isset(Fs::readJson("$root/site/content/entries/news/new-office/shared.json")['visibility']), 'per language: moved out of shared.json');
    check(Fs::readJson("$root/site/content/entries/news/new-office/hu.json")['visibility'] === 'hidden', 'Hungarian stays hidden');
    check(!isset(Fs::readJson("$root/site/content/entries/news/new-office/en.json")['visibility']), 'English is live');

    $c->setVisibility(['about'], 'live');
    check(!isset(Fs::readJson("$root/site/content/pages/about/hu.json")['visibility']), 'live removes the key');
    foreach ([['home'], ['nope'], ['topic:company']] as $bad) {
        try {
            $c->setVisibility($bad, 'hidden');
            check(false, implode(',', $bad) . ' must be refused');
        } catch (LouException) {
        }
    }
});

test('visibility: the admin hides and shows entries with one click through the draft, and lists them in tabs', function () {
    [$admin, , $app] = admin_setup();
    collections_site($app->root);
    (new Builder($app))->build();
    $html = ['headers' => ['accept' => 'text/html']];
    $r = $admin->handle(admin_req('POST', 'visibility', ['id' => 'news/anniversary', 'visibility' => 'hidden', 'back' => 'entries', 'collection' => 'news'], $html));
    check($r->status === 303 && str_contains($r->headers['Location'] ?? '', 'r=entries&collection=news'), 'back to the list: ' . json_encode($r->headers));
    check(Fs::readJson(draft_site($app) . '/content/entries/news/anniversary/shared.json')['visibility'] === 'hidden', 'written to the draft');
    check(!isset(Fs::readJson("$app->root/site/content/entries/news/anniversary/shared.json")['visibility']), 'not to the live site');

    $list = $admin->handle(admin_req('GET', 'entries', [], ['query' => ['collection' => 'news'], 'headers' => ['accept' => 'text/html']]))->body;
    contains($list, 'Hidden (1)');
    contains($list, 'Show on the site');
    $tab = $admin->handle(admin_req('GET', 'entries', [], ['query' => ['collection' => 'news', 'tab' => 'hidden'], 'headers' => ['accept' => 'text/html']]))->body;
    check(str_contains($tab, 'Tíz év') && !str_contains($tab, 'Új irodánk'), 'the Hidden tab lists only hidden entries');

    // several at once, then publish
    $admin->handle(admin_req('POST', 'visibility', ['ids' => ['news/new-office', 'news/new-line'], 'visibility' => 'hidden', 'back' => 'entries', 'collection' => 'news'], $html));
    $review = $admin->handle(admin_req('GET', 'review', [], $html))->body;
    contains($review, 'On the site');
    submit_and_publish($admin, $app, 'hide news');
    check(!str_contains((string) file_get_contents("$app->root/public/en/news/index.html"), 'Ten years'), 'gone from the live list after publishing');

    $admin->handle(admin_req('POST', 'visibility', ['id' => 'news/anniversary', 'visibility' => 'live', 'back' => 'entries', 'collection' => 'news'], $html));
    check(!isset(Fs::readJson(draft_site($app) . '/content/entries/news/anniversary/shared.json')['visibility']), 'shown again in the draft');
    submit_and_publish($admin, $app, 'show it');
    contains((string) file_get_contents("$app->root/public/en/news/index.html"), 'Ten years', 'back on the live list');
});

test('visibility: contributors can hide pages in their draft; the editor shows the choice; copies of entries start hidden', function () {
    [$admin, , $app] = admin_setup();
    collections_site($app->root);
    (new Users($app->varDir . '/users.json'))->add('helper', 'helper-password-1', 'contributor');
    $contrib = new AdminApp($app, new Database($app->databaseFile()), new ArraySession(['user' => 'helper', 'role' => 'contributor',
        'sv' => (new Users($app->varDir . '/users.json'))->sessionVersion('helper'), 'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
    $html = ['headers' => ['accept' => 'text/html']];
    $r = $contrib->handle(admin_req('POST', 'visibility', ['id' => 'about', 'visibility' => 'unlisted', 'back' => 'pages'], $html));
    check($r->status === 303, 'contributors may: ' . $r->body);
    check(Fs::readJson(draft_site($app, 'helper') . '/content/pages/about/hu.json')['visibility'] === 'unlisted', 'in their draft');
    $pages = $contrib->handle(admin_req('GET', 'pages', [], $html))->body;
    contains($pages, 'Only with the link');
    $edit = $contrib->handle(admin_req('GET', 'edit', [], ['query' => ['page' => 'about', 'lang' => 'hu'], 'headers' => ['accept' => 'text/html']]))->body;
    contains($edit, 'id="visibility-box" open');
    contains($edit, 'value="unlisted" checked');

    $r = $admin->handle(admin_req('POST', 'entry-duplicate', ['collection' => 'news', 'id' => 'new-office'], $html));
    check($r->status === 303, 'duplicated');
    check(Fs::readJson(draft_site($app) . '/content/entries/news/new-office-2/shared.json')['visibility'] === 'hidden', 'the copy starts hidden');
});

test('visibility: assistants use set_visibility and save_entry, and builds list links to hidden pages', function () {
    [$mcp, $token, $app] = bridge_setup();
    collections_site($app->root);
    (new Builder($app))->build();
    $res = call_tool($mcp, $token, 'set_visibility', ['ids' => ['news/anniversary', 'services'], 'visibility' => 'hidden']);
    check(empty($res['isError']), json_encode($res));
    $drafts = glob($app->varDir . '/drafts/*', GLOB_ONLYDIR) ?: [];
    check(count($drafts) === 1, 'one draft');
    $dir = $drafts[0] . '/site';
    check(Fs::readJson("$dir/content/entries/news/anniversary/shared.json")['visibility'] === 'hidden', 'entry hidden in the draft');
    check(Fs::readJson("$dir/content/pages/services/en.json")['visibility'] === 'hidden', 'page hidden in the draft');

    $res = call_tool($mcp, $token, 'save_entry', ['collection' => 'news', 'id' => 'new-line', 'visibility' => 'unlisted']);
    check(empty($res['isError']), json_encode($res));
    check(Fs::readJson("$dir/content/entries/news/new-line/shared.json")['visibility'] === 'unlisted', 'save_entry sets it');
    $res = call_tool($mcp, $token, 'set_visibility', ['ids' => ['home'], 'visibility' => 'hidden']);
    check(!empty($res['isError']), 'home is refused');

    // a template link to a hidden page is reported, not an error
    file_put_contents("$app->root/site/templates/home.php", '<?php /** @var Lou\View $v */ $v->layout("layout") ?><a href="<?= $v->url("services") ?>">x</a>');
    visibility_set($app->root, 'services', 'hidden');
    $r = (new Builder($app))->build();
    check(in_array('services', array_column($r['hidden_links'], 'to'), true) && in_array('home', array_column($r['hidden_links'], 'from'), true), json_encode($r['hidden_links']));
});
