<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Build\Feeds;
use Lou\Content\Site;
use Lou\LouException;
use Lou\Support\Fs;

/** A test install with the news collection, its feed and Article data turned on, built live. @return array{0: string, 1: App} */
function extras_site(array $news = ['feed' => true, 'schema' => 'Article']): array
{
    $root = install();
    collections_site($root);
    editJson("$root/site/collections/news.json", fn ($d) => $news + $d);
    $app = new App($root);
    (new Builder($app))->build();
    return [$root, $app];
}

test('feeds: a collection with "feed" gets an Atom feed per language, newest first, linked from its pages', function () {
    [$root] = extras_site();
    $en = "$root/public/en/news/feed.xml";
    check(is_file($en) && is_file("$root/public/hirek/feed.xml"), 'a feed per language at the list page');
    $xml = simplexml_load_string((string) file_get_contents($en));
    check($xml !== false, 'valid XML');
    check((string) $xml->id === 'https://example.com/en/news/' && (string) $xml->link[1]['href'] === 'https://example.com/en/news/feed.xml', 'ids and self link');
    check(count($xml->entry) === 3, 'every entry: ' . count($xml->entry));
    check((string) $xml->entry[0]->title === 'Ten years' && (string) $xml->entry[2]->title === 'Our new office', 'newest first');
    check(str_starts_with((string) $xml->entry[0]->published, '2026-09-20T00:00:00'), (string) $xml->entry[0]->published);
    check((string) $xml->entry[0]->id === 'https://example.com/en/news/anniversary/', (string) $xml->entry[0]->id);
    check((string) $xml->entry[0]->summary === 'Ten years body' || (string) $xml->entry[0]->summary === 'Lead of Ten years', 'summary: ' . $xml->entry[0]->summary);
    contains((string) file_get_contents("$root/public/en/news/index.html"), '<link rel="alternate" type="application/atom+xml" title="News" href="https://example.com/en/news/feed.xml">');
    contains((string) file_get_contents("$root/public/en/news/anniversary/index.html"), 'type="application/atom+xml"', 'entry pages link the feed too');
    check(!str_contains((string) file_get_contents("$root/public/en/index.html"), 'application/atom+xml'), 'other pages do not');
    check(!str_contains((string) file_get_contents("$root/public/en/news/page/2/index.html"), 'application/atom+xml'), 'nor further list pages');

    // a number limits the feed; hidden entries are left out
    [$root2] = extras_site(['feed' => 2]);
    editJson("$root2/site/content/entries/news/anniversary/en.json", fn ($d) => $d + ['noindex' => true]);
    (new Builder(new App($root2)))->build();
    $xml = simplexml_load_string((string) file_get_contents("$root2/public/en/news/feed.xml"));
    check(count($xml->entry) === 2 && (string) $xml->entry[0]->title === 'A new product line', 'limit and noindex: ' . count($xml->entry));
});

test('feeds: off by default; "feed" and "schema" need a base page and valid values', function () {
    [$root] = extras_site([]);
    check(!is_file("$root/public/en/news/feed.xml"), 'no feed without "feed"');
    foreach ([['feed' => 'yes'], ['feed' => 500], ['schema' => 'Recipe']] as $bad) {
        editJson("$root/site/collections/news.json", fn ($d) => $bad + array_diff_key($d, ['feed' => 1, 'schema' => 1]));
        try {
            Site::load(new App($root));
            check(false, 'accepted ' . json_encode($bad));
        } catch (LouException) {
        }
    }
    editJson("$root/site/collections/news.json", fn ($d) => array_diff_key($d, ['feed' => 1, 'schema' => 1]));
    editJson("$root/site/collections/people.json", fn ($d) => $d + ['feed' => true]);
    try {
        Site::load(new App($root));
        check(false, 'a feed without a base page');
    } catch (LouException $e) {
        contains($e->getMessage(), 'need a "base" page');
    }
    check(Feeds::atomDate('2026-03-01') !== null && Feeds::atomDate('2026-03-01T09:30') !== null && Feeds::atomDate('soon') === null, 'atom dates');
    check(Feeds::atomDate('2026-12-06T22:31:46Z') === '2026-12-06T22:31:46+00:00'
        && Feeds::atomDate('2026-12-06T23:31:46+01:00') === '2026-12-06T23:31:46+01:00', 'atom dates keep a datetime field\'s zone (Z or offset)');
});

test('article data: entries of a collection with "schema" get Article JSON-LD and og:type article', function () {
    [$root] = extras_site();
    $html = (string) file_get_contents("$root/public/en/news/anniversary/index.html");
    preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
    $doc = json_decode($m[1] ?? '', true);
    check(isset($doc['@graph']) && count($doc['@graph']) === 2, 'breadcrumbs and the article: ' . ($m[1] ?? ''));
    [$crumbs, $article] = $doc['@graph'];
    check($crumbs['@type'] === 'BreadcrumbList' && $article['@type'] === 'Article', 'types');
    check($article['headline'] === 'Ten years' && $article['datePublished'] === '2026-09-20' && $article['inLanguage'] === 'en', json_encode($article));
    check($article['url'] === 'https://example.com/en/news/anniversary/' && $article['author'] === ['@type' => 'Person', 'name' => 'Ann Example'], 'url, author from the author field');
    check($article['publisher']['@type'] === 'Organization', 'publisher');
    contains($html, '<meta property="og:type" content="article">');
    $list = (string) file_get_contents("$root/public/en/news/index.html");
    check(!str_contains($list, '"Article"') && str_contains($list, 'content="website"'), 'the list page is no article');

    [$root2] = extras_site(['schema' => 'BlogPosting']);
    contains((string) file_get_contents("$root2/public/hirek/anniversary-hu/index.html"), '"@type":"BlogPosting"');
    [$root3] = extras_site([]);
    check(!str_contains((string) file_get_contents("$root3/public/en/news/anniversary/index.html"), '"Article"'), 'no schema, no article');
});

test('page fields: fields/<template>.json checks the pages with that template; groups describe nested fields', function () {
    $root = install();
    $app = new App($root);
    Fs::writeJson("$root/site/fields/home.json", ['fields' => [
        'hero'     => ['type' => 'group', 'fields' => ['title' => ['type' => 'text', 'required' => true], 'text' => 'textarea', 'image' => 'image', 'cta' => 'link']],
        'features' => ['type' => 'list', 'fields' => ['title' => 'text', 'text' => 'textarea', 'icon' => 'text']],
        'promo'    => ['type' => 'boolean', 'translate' => false],
    ]]);
    $site = Site::load($app);
    check($site->collections()->pageFields('home') !== null && $site->collections()->pageFields('page') === null, 'loaded per template');
    check(!isset($site->collections()->pageFields('home')->defs['promo']['translate']), '"translate" means nothing for pages');
    $notes = implode("\n", $site->warnings());
    check(!str_contains($notes, "'hero.title'"), 'known fields are no notes: ' . $notes);
    editJson("$root/site/content/pages/home/en.json", function ($d) {
        unset($d['fields']['hero']['title']);
        $d['fields']['promo'] = 'yes';
        $d['fields']['extra'] = 1;
        return $d;
    });
    try {
        Site::load($app);
        check(false, 'missing required field accepted');
    } catch (LouException $e) {
        $all = implode("\n", [$e->getMessage(), ...$e->errors]);
        contains($all, "content/pages/home (en): 'hero.title' is required");
        contains($all, "'promo' must be true or false");
    }
    editJson("$root/site/content/pages/home/en.json", function ($d) {
        $d['fields']['hero']['title'] = 'Back';
        unset($d['fields']['promo']);
        return $d;
    });
    contains(implode("\n", Site::load($app)->warnings()), "content/pages/home (en): 'extra' is not in the schema", 'unknown fields are kept and noted');
    check(Lou\Content\ChangeList::label('fields/home.json') === 'Fields of pages with the template home', 'Review wording');
    Fs::writeJson("$root/site/fields/nothing.json", ['fields' => ['x' => 'text']]);
    contains(implode("\n", Site::load($app)->warnings()), 'fields/nothing.json: there is no template templates/nothing.php');
    foreach ([['x' => 'text'], ['fields' => ['x' => ['type' => 'group']]]] as $bad) {
        Fs::writeJson("$root/site/fields/nothing.json", $bad);
        try {
            Site::load($app);
            check(false, 'accepted ' . json_encode($bad));
        } catch (LouException) {
        }
    }
});

test('page fields: assistants write them with save_schema; editors get a form, linked from Pages and the editor', function () {
    [$mcp, $token, $app] = bridge_setup();
    $r = entry_tool($mcp, $token, 'save_schema', ['kind' => 'page_fields', 'id' => 'home', 'definition' => ['fields' => [
        'hero' => ['type' => 'group', 'fields' => ['title' => 'text', 'text' => 'textarea']], 'note' => ['type' => 'text', 'label' => 'Note']]]]);
    check($r['file'] === 'fields/home.json' && $r['problems'] === [], json_encode($r));
    $info = entry_tool($mcp, $token, 'describe_site', []);
    check(isset($info['page_fields']['home']['hero']), 'describe_site lists page fields');
    $bad = call_tool($mcp, $token, 'save_schema', ['kind' => 'page_fields', 'id' => 'home', 'definition' => ['fields' => ['x' => 'nope']]]);
    check($bad['isError'] === true, 'invalid schema refused');

    [$admin, , $app] = admin_setup();
    Fs::writeJson($app->siteDir . '/fields/home.json', ['fields' => [
        'hero' => ['type' => 'group', 'fields' => ['title' => ['type' => 'text', 'required' => true], 'text' => 'textarea', 'image' => 'image']],
        'features' => ['type' => 'list', 'fields' => ['title' => 'text', 'text' => 'textarea', 'icon' => 'text']],
        'note' => ['type' => 'text', 'label' => 'Hidden note'],
    ]]);
    $html = ['headers' => ['accept' => 'text/html']];
    $pages = $admin->handle(admin_req('GET', 'pages', [], $html))->body;
    contains($pages, '?r=page-fields&amp;page=home&amp;lang=', 'Pages links the form');
    $edit = $admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'home', 'lang' => 'en']]))->body;
    contains($edit, 'r=page-fields&amp;page=home&amp;lang=en', 'the editor links the form');
    $about = $admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'about', 'lang' => 'en']]))->body;
    check(!str_contains($about, 'All fields in a form'), 'no form for pages without a schema');

    $form = $admin->handle(admin_req('GET', 'page-fields', [], $html + ['query' => ['page' => 'home', 'lang' => 'en']]));
    check($form->status === 200, $form->body);
    foreach (['name="f[hero][title]"', 'name="f[features][0][title]"', 'Hidden note', 'site/fields/home.json'] as $s) {
        contains($form->body, $s);
    }
    $before = Fs::readJson($app->siteDir . '/content/pages/home/en.json')['fields'];
    $r = $admin->handle(admin_req('POST', 'page-fields', ['page' => 'home', 'lang' => 'en', 'f' => [
        'hero' => ['title' => 'New title', 'text' => '', 'image' => ['src' => $before['hero']['image']['src'] ?? '', 'alt' => 'Alt']],
        'features' => [['title' => 'One', 'text' => 'First', 'icon' => ''], ['title' => '', 'text' => '', 'icon' => '']],
        'note' => 'Only in the form',
    ]], $html));
    check($r->status === 303, $r->body);
    $f = Fs::readJson(draft_site($app) . '/content/pages/home/en.json')['fields'];
    check($f['hero']['title'] === 'New title' && !isset($f['hero']['text']) && $f['note'] === 'Only in the form', json_encode($f));
    check($f['features'] === [['title' => 'One', 'text' => 'First']], 'list rows: ' . json_encode($f['features']));
    check(Fs::readJson($app->siteDir . '/content/pages/home/en.json')['fields'] === $before, 'the live site is untouched');
    $current = fn () => Fs::readJson((is_file(draft_site($app) . '/content/pages/home/en.json') ? draft_site($app) : $app->siteDir) . '/content/pages/home/en.json')['fields'];
    $undo = $admin->handle(admin_req('POST', 'undo', ['page' => 'home']));
    check($undo->status === 200 && $current()['hero']['title'] === $before['hero']['title'], 'undo: ' . $undo->body);

    $no = $admin->handle(admin_req('POST', 'page-fields', ['page' => 'home', 'lang' => 'en', 'f' => ['hero' => ['title' => '', 'text' => 'Still here']]], $html));
    check($no->status !== 303 && $current()['hero']['title'] === $before['hero']['title'], 'a required field left empty is refused');
    contains($admin->handle(admin_req('GET', 'page-fields', [], $html + ['query' => ['page' => 'about', 'lang' => 'en']]))->body, 'This page has no field list.');
});

test('feeds: links to a feed count as existing in the SEO check, in live builds and previews', function () {
    [$root, $app] = extras_site();
    editJson("$root/site/content/pages/about/en.json", function ($d) {
        $d['fields']['body'] = '<p><a href="/en/news/feed.xml">Feed</a> <a href="/en/people/feed.xml">No feed</a></p>';
        return $d;
    });
    foreach (['live' => (new Builder(new App($root)))->build(),
        'preview' => (new Builder(new App($root)))->build(\Lou\View::MODE_PREVIEW, "$root/var/pv", '/_lou/p/abc')] as $kind => $r) {
        $all = implode("\n", $r['seo']);
        check(!str_contains($all, '/en/news/feed.xml'), "$kind: the feed link is fine: $all");
        contains($all, "links to /en/people/feed.xml, which doesn't exist", "$kind: a collection without a feed has none");
    }
    $paths = Feeds::paths(Site::load($app));
    sort($paths);
    check($paths === ['/en/news/feed.xml', '/hirek/feed.xml'], json_encode($paths));
});
