<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Content\Site;
use Lou\LouException;
use Lou\Support\Fs;

/** Adds a "news" collection (paged archive, topics) and a "people" collection without pages to a test install. */
function collections_site(string $root, int $perPage = 2): void
{
    $s = "$root/site";
    Fs::writeJson("$s/collections/news.json", [
        'label' => ['en' => 'News', 'hu' => 'Hírek'], 'singular' => ['en' => 'News item', 'hu' => 'Hír'],
        'base' => 'news', 'template' => 'news-item', 'sort' => '-date', 'taxonomies' => ['topic'],
        'fields' => [
            'date'   => ['type' => 'date', 'required' => true, 'translate' => false],
            'lead'   => ['type' => 'textarea', 'max' => 300],
            'body'   => 'rich',
            'author' => ['type' => 'entry', 'collection' => 'people', 'translate' => false],
            'facts'  => ['type' => 'list', 'fields' => ['label' => 'text', 'value' => 'text']],
        ],
    ]);
    Fs::writeJson("$s/collections/people.json", ['label' => 'People', 'sort' => 'title',
        'fields' => ['role' => 'text', 'photo' => ['type' => 'image', 'translate' => false]]]);
    Fs::writeJson("$s/taxonomies/topic.json", ['label' => ['en' => 'Topics', 'hu' => 'Témák'], 'base' => 'news',
        'path' => ['en' => 'topic', 'hu' => 'tema'], 'per_page' => 10]);
    Fs::writeJson("$s/content/terms/topic/en.json", ['company' => ['name' => 'Company'], 'products' => ['name' => 'Products']]);
    Fs::writeJson("$s/content/terms/topic/hu.json", ['company' => ['name' => 'Cég', 'slug' => 'ceg'], 'products' => ['name' => 'Termékek', 'slug' => 'termekek']]);
    foreach (['en' => ['news', 'News'], 'hu' => ['hirek', 'Hírek']] as $lang => [$slug, $title]) {
        Fs::writeJson("$s/content/pages/news/$lang.json", ['slug' => $slug, 'title' => $title, 'template' => 'news',
            'list' => ['collection' => 'news', 'per_page' => $perPage]]);
    }
    $news = [
        'new-office'  => ['2026-03-01', ['company'], 'Our new office', 'Új irodánk'],
        'new-line'    => ['2026-05-10', ['products'], 'A new product line', 'Új termékcsalád'],
        'anniversary' => ['2026-09-20', ['company', 'products'], 'Ten years', 'Tíz év'],
    ];
    foreach ($news as $id => [$date, $topics, $en, $hu]) {
        Fs::writeJson("$s/content/entries/news/$id/shared.json", ['fields' => ['date' => $date, 'author' => 'ann'], 'terms' => ['topic' => $topics]]);
        Fs::writeJson("$s/content/entries/news/$id/en.json", ['slug' => $id, 'title' => $en, 'fields' => ['lead' => "Lead of $en", 'body' => "<p>$en body</p>"]]);
        Fs::writeJson("$s/content/entries/news/$id/hu.json", ['slug' => "$id-hu", 'title' => $hu, 'fields' => ['lead' => "Bevezető: $hu", 'body' => "<p>$hu</p>"]]);
    }
    foreach (['en' => 'Editor', 'hu' => 'Szerkesztő'] as $lang => $role) {
        Fs::writeJson("$s/content/entries/people/ann/$lang.json", ['title' => 'Ann Example', 'fields' => ['role' => $role]]);
    }
    file_put_contents("$s/templates/news.php", <<<'PHP'
<?php /** @var Lou\View $v */ $v->layout('layout') ?>
<h1><?= $v->title() ?></h1>
<ul class="entries"><?php foreach ($v->entries() as $e): ?><li><a href="<?= $e['url'] ?>"><?= $e['title'] ?></a> <?= $v->e($e['fields']['date']) ?><?php foreach ($e['terms']['topic'] ?? [] as $t): ?> [<?= $t['name'] ?>]<?php endforeach ?></li><?php endforeach ?></ul>
<?php $p = $v->pagination(); if ($p['total'] > 1): ?><nav class="pages"><?php foreach ($p['pages'] as $n): ?><a href="<?= $n['url'] ?>"<?= $n['current'] ? ' aria-current="page"' : '' ?>><?= $n['n'] ?></a><?php endforeach ?><?php if ($p['next'] !== ''): ?><a rel="next" href="<?= $p['next'] ?>">next</a><?php endif ?></nav><?php endif ?>
<ul class="topics"><?php foreach ($v->terms('topic', true) as $t): ?><li><a href="<?= $t['url'] ?>"><?= $t['name'] ?></a> (<?= $t['count'] ?>)</li><?php endforeach ?></ul>
PHP);
    file_put_contents("$s/templates/news-item.php", <<<'PHP'
<?php /** @var Lou\View $v */ $v->layout('layout') ?>
<article><h1<?= $v->editable('title') ?>><?= $v->title() ?></h1>
<time datetime="<?= $v->date('date', 'iso') ?>"><?= $v->date('date') ?></time>
<p class="lead"<?= $v->editable('lead') ?>><?= $v->text('lead') ?></p>
<div<?= $v->editable('body', 'html') ?>><?= $v->html('body') ?></div>
<?php if ($a = $v->entry('author')): ?><p class="author"><?= $a['title'] ?>, <?= $v->e($a['fields']['role']) ?></p><?php endif ?>
<?php foreach ($v->terms('topic') as $t): ?><a class="topic" href="<?= $t['url'] ?>"><?= $t['name'] ?></a><?php endforeach ?>
<?php if ($n = $v->next()): ?><a rel="next" href="<?= $n['url'] ?>"><?= $n['title'] ?></a><?php endif ?>
</article>
PHP);
    file_put_contents("$s/templates/term.php", <<<'PHP'
<?php /** @var Lou\View $v */ $v->layout('layout'); $t = $v->term() ?>
<h1 class="term"><?= $t['name'] ?></h1>
<ul class="entries"><?php foreach ($v->entries() as $e): ?><li><a href="<?= $e['url'] ?>"><?= $e['title'] ?></a></li><?php endforeach ?></ul>
PHP);
}

test('collections: entries build as pages under their base page, sorted, with shared fields and linked entries', function () {
    $root = install();
    collections_site($root);
    $r = (new Builder(new App($root)))->build();
    check(!array_filter($r['warnings'], fn ($w) => !str_contains($w, 'base_url')), 'no warnings: ' . implode(' | ', $r['warnings']));
    $item = (string) file_get_contents("$root/public/en/news/new-office/index.html");
    contains($item, '<h1>Our new office</h1>');
    contains($item, 'March 1, 2026', 'long date in English');
    contains($item, 'datetime="2026-03-01"');
    contains($item, 'Ann Example, Editor', 'linked entry from a collection without pages');
    contains($item, 'href="/en/news/topic/company/"', 'term link');
    check(!str_contains($item, 'rel="next"'), 'the oldest entry is the last one');
    contains((string) file_get_contents("$root/public/en/news/anniversary/index.html"), 'rel="next" href="/en/news/new-line/"', 'next entry in date order (newest first)');
    $hu = (string) file_get_contents("$root/public/hirek/new-office-hu/index.html");
    contains($hu, '2026. március 1.', 'Hungarian date');
    contains($hu, 'href="/hirek/tema/ceg/"', 'translated taxonomy path and term slug');
    check(!is_dir("$root/public/en/people"), 'collections without a base page have no pages');
});

test('collections: archives are paged statically, term pages list their entries, the sitemap skips page 2', function () {
    $root = install();
    collections_site($root);
    (new Builder(new App($root)))->build();
    $p1 = (string) file_get_contents("$root/public/en/news/index.html");
    check(strpos($p1, 'Ten years') < strpos($p1, 'A new product line'), 'newest first');
    check(!str_contains($p1, 'Our new office'), 'the third entry is on page 2');
    contains($p1, 'rel="next" href="/en/news/page/2/"');
    contains($p1, 'Company</a> (2)', 'term counts');
    $p2 = (string) file_get_contents("$root/public/en/news/page/2/index.html");
    contains($p2, 'Our new office');
    contains($p2, '<link rel="canonical" href="https://example.com/en/news/page/2/">', 'page 2 is its own canonical');
    contains($p2, 'News – Page 2', 'page 2 has its own title');
    check(is_file("$root/public/hirek/oldal/2/index.html"), 'Hungarian page word');
    $term = (string) file_get_contents("$root/public/en/news/topic/company/index.html");
    contains($term, '<h1 class="term">Company</h1>');
    contains($term, 'Ten years');
    contains($term, 'Our new office');
    check(!str_contains($term, 'A new product line'), 'only entries with the term');
    $map = (string) file_get_contents("$root/public/sitemap.xml");
    contains($map, '/en/news/new-office/');
    contains($map, '/en/news/topic/company/');
    check(!str_contains($map, '/page/2/'), 'paged pages stay out of the sitemap');
});

test('collections: removed entries and dropped list pages redirect to the archive, not the home page', function () {
    $root = install();
    collections_site($root);
    $app = new App($root);
    (new Builder($app))->build();
    Fs::removeDir("$root/site/content/entries/news/new-office");
    $r = (new Builder(new App($root)))->build();
    $by = array_column($r['redirects']['gone'], 'to', 'from');
    check(($by['/en/news/new-office/'] ?? null) === 'news', 'entry → archive: ' . json_encode($r['redirects']));
    check(($by['/en/news/page/2/'] ?? null) === 'news', 'page 2 → page 1');
    check(!array_filter($r['warnings'], fn ($w) => str_contains($w, 'home page')), 'no home page warning: ' . implode(' | ', $r['warnings']));
    $ht = (string) file_get_contents("$root/public/.htaccess");
    contains($ht, 'RedirectMatch 301 "^/en/news/new\-office/?$" "/en/news/"');
});

test('collections: a page that becomes an entry at the same address needs no redirect', function () {
    $root = install();
    collections_site($root);
    Fs::writeJson("$root/site/content/pages/old-news/en.json", ['slug' => 'archive-item', 'parent' => 'news', 'title' => 'Old', 'template' => 'page']);
    Fs::writeJson("$root/site/content/pages/old-news/hu.json", ['slug' => 'regi', 'parent' => 'news', 'title' => 'Régi', 'template' => 'page']);
    (new Builder(new App($root)))->build();
    Fs::removeDir("$root/site/content/pages/old-news");
    Fs::writeJson("$root/site/content/entries/news/archive-item/shared.json", ['fields' => ['date' => '2020-01-01']]);
    Fs::writeJson("$root/site/content/entries/news/archive-item/en.json", ['title' => 'Old']);
    Fs::writeJson("$root/site/content/entries/news/archive-item/hu.json", ['slug' => 'regi', 'title' => 'Régi']);
    $r = (new Builder(new App($root)))->build();
    check(!in_array('/en/news/archive-item/', array_column($r['redirects']['gone'], 'from'), true), json_encode($r['redirects']));
    check(!str_contains((string) file_get_contents("$root/public/.htaccess"), 'archive\-item'), 'no redirect rule');
});

test('collections: schema problems stop the build with plain messages; unknown fields are warnings', function () {
    $root = install();
    collections_site($root);
    editJson("$root/site/content/entries/news/new-line/shared.json", fn ($d) => ['fields' => ['date' => '2026-02-30', 'author' => 'bob']] + $d);
    editJson("$root/site/content/entries/news/new-line/en.json", fn ($d) => array_replace_recursive($d, ['fields' => ['lead' => str_repeat('x', 301), 'facts' => [['label' => 1]]]]));
    try {
        Site::load(new App($root));
        check(false, 'invalid entries must fail');
    } catch (LouException $e) {
        $all = implode("\n", $e->errors);
        contains($all, "'date' must be a date like 2026-12-31");
        contains($all, "'author' links to an entry that isn't in 'people': bob");
        contains($all, "'lead' is longer than 300 characters");
        contains($all, "'facts.0.label' must be text");
    }
    $root = install();
    collections_site($root);
    editJson("$root/site/content/entries/news/new-line/en.json", fn ($d) => array_replace_recursive($d, ['fields' => ['subtitle' => 'x']]));
    $site = Site::load(new App($root));
    contains(implode("\n", $site->warnings()), "'subtitle' is not in the schema");
});

test('collections: definitions are checked (unknown keys, types, taxonomies, base pages, terms)', function () {
    $cases = [
        ['collections/news.json', fn ($d) => $d + ['colour' => 'red'], 'unknown key colour'],
        ['collections/news.json', fn ($d) => array_replace_recursive($d, ['fields' => ['lead' => ['type' => 'markdown']]]), "unknown type 'markdown'"],
        ['collections/news.json', fn ($d) => ['taxonomies' => ['tag']] + $d, "taxonomies/tag.json doesn't exist"],
        ['collections/news.json', fn ($d) => ['base' => 'blog'] + $d, "the base page 'blog' doesn't exist"],
        ['content/entries/news/new-line/shared.json', fn ($d) => ['terms' => ['topic' => ['nope']]] + $d, "'nope' isn't a term of 'topic'"],
        ['content/terms/topic/en.json', fn ($d) => $d + ['sub' => ['name' => 'Sub', 'parent' => 'company']], "isn't nested"],
    ];
    foreach ($cases as [$file, $fn, $expect]) {
        $root = install();
        collections_site($root);
        editJson("$root/site/$file", $fn);
        try {
            Site::load(new App($root));
            check(false, "$file must fail with: $expect");
        } catch (LouException $e) {
            contains($e->getMessage() . "\n" . implode("\n", $e->errors), $expect);
        }
    }
});

test('collections: $v->entries filters by term, field and limit anywhere; children() ignores entries', function () {
    $root = install();
    collections_site($root);
    file_put_contents("$root/site/templates/page.php", '<?php $v->layout(\'layout\') ?><ol class="latest"><?php foreach ($v->entries(\'news\', limit: 2) as $e): ?><li><?= $e[\'title\'] ?></li><?php endforeach ?></ol>'
        . '<ol class="company"><?php foreach ($v->entries(\'news\', term: \'topic:company\', sort: \'title\') as $e): ?><li><?= $e[\'title\'] ?></li><?php endforeach ?></ol>'
        . '<ol class="kids"><?php foreach ($v->children(\'news\') as $c): ?><li><?= $c[\'title\'] ?></li><?php endforeach ?></ol>');
    (new Builder(new App($root)))->build();
    $html = (string) file_get_contents("$root/public/en/about-us/index.html");
    contains($html, '<ol class="latest"><li>Ten years</li><li>A new product line</li></ol>');
    contains($html, '<ol class="company"><li>Our new office</li><li>Ten years</li></ol>');
    contains($html, '<ol class="kids"></ol>');
});

/** The decoded JSON result of an MCP tool call (fails on a tool error). */
function entry_tool($mcp, string $token, string $name, array $args): array
{
    $r = call_tool($mcp, $token, $name, $args);
    check($r['isError'] === false, "$name: " . $r['content'][0]['text']);
    $d = json_decode($r['content'][0]['text'], true);
    return is_array($d) ? $d : ['text' => $r['content'][0]['text']];
}

test('collections: assistants define a collection, add terms and entries, and preview them over MCP', function () {
    [$mcp, $token, $app] = bridge_setup();
    collections_site($app->root);
    $info = entry_tool($mcp, $token, 'describe_site', []);
    check(isset($info['collections']['news']['fields']['date']) && $info['collections']['news']['entries']['en'] === 3, 'describe_site lists collections');
    check(!in_array('news/new-office', array_column($info['pages'], 'id'), true), 'entries are not listed as pages');
    contains($info['guide'], 'save_entry');

    $r = entry_tool($mcp, $token, 'save_schema', ['kind' => 'collection', 'id' => 'jobs', 'definition' => [
        'label' => ['en' => 'Jobs', 'hu' => 'Állások'], 'base' => 'about', 'template' => 'page', 'sort' => 'order',
        'fields' => ['location' => ['type' => 'text', 'required' => true], 'shift' => ['type' => 'select', 'options' => ['day', 'night'], 'translate' => false],
                     'hero' => ['type' => 'list', 'max' => 1, 'fields' => ['title' => 'text']]]]]);
    check($r['created'] === true && $r['problems'] === [], 'schema saved: ' . json_encode($r));
    $bad = call_tool($mcp, $token, 'save_schema', ['kind' => 'collection', 'id' => 'x', 'definition' => ['fields' => ['a' => ['type' => 'colour']]]]);
    check($bad['isError'] === true && str_contains($bad['content'][0]['text'], "unknown type 'colour'"), 'bad schema refused');

    $r = entry_tool($mcp, $token, 'save_entry', ['collection' => 'jobs', 'languages' => [
        'en' => ['title' => 'Machine operator', 'fields' => ['location' => 'Example Town', 'shift' => 'night']],
        'hu' => ['title' => 'Gépkezelő', 'fields' => ['location' => 'Példaváros']]], 'shared' => ['order' => 1]]);
    check($r['created'] && $r['id'] === 'gepkezelo', 'id from the default language title: ' . $r['id']);
    check($r['urls']['en'] === '/en/about-us/machine-operator/', 'URL under the base page: ' . json_encode($r['urls']));
    $e = entry_tool($mcp, $token, 'get_entry', ['collection' => 'jobs', 'id' => 'gepkezelo']);
    check($e['shared'] === ['fields' => ['shift' => 'night'], 'order' => 1], 'shared field moved to shared.json: ' . json_encode($e['shared']));
    check(!isset($e['languages']['en']['fields']['shift']) && $e['languages']['hu']['slug'] === 'gepkezelo', 'language files');

    $r = call_tool($mcp, $token, 'save_entry', ['collection' => 'jobs', 'id' => 'gepkezelo', 'languages' => ['en' => ['fields' => ['location' => null]]]]);
    check($r['isError'] === true && str_contains($r['content'][0]['text'], "'location' is required"), 'a call that breaks the site is not saved: ' . $r['content'][0]['text']);
    $e = entry_tool($mcp, $token, 'get_entry', ['collection' => 'jobs', 'id' => 'gepkezelo']);
    check($e['languages']['en']['fields']['location'] === 'Example Town', 'and the draft is unchanged');

    entry_tool($mcp, $token, 'save_entry', ['collection' => 'jobs', 'id' => 'gepkezelo', 'languages' => ['en' => ['description' => 'Night shifts <b>only</b>', 'fields' => ['hero' => [['title' => '<i>Operator</i>']]]]]]);
    $e = entry_tool($mcp, $token, 'get_entry', ['collection' => 'jobs', 'id' => 'gepkezelo']);
    check($e['languages']['en']['fields']['hero'][0]['title'] === 'Operator' && $e['languages']['en']['fields']['location'] === 'Example Town', 'merged and cleaned: ' . json_encode($e['languages']['en']));

    $t = entry_tool($mcp, $token, 'save_terms', ['taxonomy' => 'topic', 'terms' => ['events' => ['en' => ['name' => 'Events'], 'hu' => ['name' => 'Események']]], 'delete' => ['products']]);
    check($t['terms']['hu'] === ['company' => 'Cég', 'events' => 'Események'], 'terms saved and deleted: ' . json_encode($t['terms']));
    $hu = entry_tool($mcp, $token, 'read_site_file', ['path' => 'content/terms/topic/hu.json']);
    check(($hu['events']['slug'] ?? '') === 'esemenyek', 'slug from the name');
    $ann = entry_tool($mcp, $token, 'get_entry', ['collection' => 'news', 'id' => 'anniversary']);
    check($ann['shared']['terms'] === ['topic' => ['company']], 'a deleted term comes off entries: ' . json_encode($ann['shared']));
    entry_tool($mcp, $token, 'save_entry', ['collection' => 'news', 'id' => 'new-line', 'terms' => ['topic' => ['events']]]);

    $l = entry_tool($mcp, $token, 'list_entries', ['collection' => 'news', 'term' => 'topic:company']);
    check(array_column($l['entries'], 'id') === ['anniversary', 'new-office'] && $l['entries'][0]['date'] === '2026-09-20', 'list by term: ' . json_encode($l['entries']));
    check(str_contains(entry_tool($mcp, $token, 'delete_entry', ['collection' => 'news', 'id' => 'new-office'])['text'], 'redirect'), 'delete');

    $p = entry_tool($mcp, $token, 'build_preview', []);
    check($p['ok'] === true, 'preview: ' . json_encode($p));
    $dir = $app->outputDir() . parse_url($p['url'], PHP_URL_PATH);
    check(is_file($dir . 'en/about-us/machine-operator/index.html') && is_file($dir . 'en/news/topic/events/index.html'), 'entry and term pages in the preview');
    check(!is_file($dir . 'en/news/new-office/index.html'), 'the deleted entry is gone from the preview');
    check(!is_file($app->siteDir . '/collections/jobs.json'), 'the live site is untouched');
});

test('collections: the editor changes entry fields, shared fields go to shared.json, term pages are refused', function () {
    $root = install();
    collections_site($root);
    $store = new Lou\Content\ContentStore(new App($root));
    $store->setField('news/anniversary', 'en', 'lead', 'text', 'New <b>lead</b>');
    check(Fs::readJson("$root/site/content/entries/news/anniversary/en.json")['fields']['lead'] === 'New lead', 'language field');
    $store->setMeta('news/anniversary', 'hu', ['title' => 'Tíz éve'], false);
    check(Fs::readJson("$root/site/content/entries/news/anniversary/hu.json")['title'] === 'Tíz éve', 'title');
    editJson("$root/site/collections/news.json", fn ($d) => array_replace_recursive($d, ['fields' => ['facts' => ['translate' => false]]]));
    editJson("$root/site/content/entries/news/anniversary/shared.json", fn ($d) => array_replace_recursive($d, ['fields' => ['facts' => [['label' => 'Founded', 'value' => '2016'], ['label' => 'Staff', 'value' => '40']]]]));
    $store->setField('news/anniversary', 'hu', 'facts.1.value', 'text', '45');
    $shared = Fs::readJson("$root/site/content/entries/news/anniversary/shared.json");
    check($shared['fields']['facts'][1]['value'] === '45', 'a shared field is changed once, for every language');
    check(!isset(Fs::readJson("$root/site/content/entries/news/anniversary/hu.json")['fields']['facts']), 'not copied into the language file');
    $r = $store->itemAction('news/anniversary', 'en', 'facts.0', 'down');
    check($r['index'] === 1 && Fs::readJson("$root/site/content/entries/news/anniversary/shared.json")['fields']['facts'][0]['label'] === 'Staff', 'list items of shared fields move');
    check($store->read('news/anniversary', 'en')['fields']['date'] === '2026-09-20', 'read() includes shared fields');
    try {
        $store->setField('topic:company', 'en', 'x', 'text', 'y');
        check(false, 'term pages are not edited as pages');
    } catch (LouException $e) {
        contains($e->getMessage(), 'Term pages');
    }
    try {
        $store->setField('news/anniversary', 'en', 'lead', 'text', str_repeat('x', 301));
        check(false, 'schema limits apply to the editor too');
    } catch (LouException $e) {
        contains($e->getMessage(), 'longer than 300');
    }
});

test('collections: Pages links to the entry lists; entries open in the page editor, saves and undoes edits', function () {
    [$admin, , $app] = admin_setup();
    collections_site($app->root);
    $list = $admin->handle(admin_req('GET', 'pages', [], ['headers' => ['accept' => 'text/html']]));
    check($list->status === 200, $list->body);
    contains($list->body, '?r=entries&amp;collection=news">News</a> (3)');
    check(!str_contains($list->body, 'page=news/anniversary'), 'entries have their own list');
    check(!str_contains($list->body, 'page=topic:company'), 'term pages are not in the list');
    $edit = $admin->handle(admin_req('GET', 'edit', [], ['headers' => ['accept' => 'text/html'], 'query' => ['page' => 'news/anniversary', 'lang' => 'en']]));
    check($edit->status === 200 && str_contains($edit->body, 'Ten years'), 'editor opens an entry: ' . substr($edit->body, 0, 300));
    $r = $admin->handle(admin_req('POST', 'save', ['page' => 'news/anniversary', 'lang' => 'en', 'field' => 'lead', 'type' => 'text', 'value' => 'Changed']));
    check($r->status === 200, $r->body);
    $file = fn () => Fs::readJson(\Lou\Content\Workspace::draft($app, 'user:bence')->app()->siteDir . '/content/entries/news/anniversary/en.json')['fields']['lead'];
    check($file() === 'Changed', 'saved to the draft');
    $r = $admin->handle(admin_req('POST', 'undo', ['page' => 'news/anniversary']));
    check($r->status === 200 && $file() === 'Lead of Ten years', 'undo: ' . $r->body);
});

test('collections: Review describes entries, shared fields, terms and definitions in plain words', function () {
    $item = Lou\Content\ChangeList::item('content/entries/news/anniversary/en.json', 'changed',
        json_encode(['title' => 'Ten years', 'fields' => ['lead' => 'Old']]), json_encode(['title' => 'Ten years', 'fields' => ['lead' => 'New']]));
    check($item['label'] === 'news: Ten years (English)' && $item['group'] === 'entries', json_encode($item));
    check($item['page'] === ['id' => 'news/anniversary', 'lang' => 'en'], 'links to the entry page');
    check($item['fields'][0]['old'] === 'Old' && $item['fields'][0]['new'] === 'New', 'field change');
    check(Lou\Content\ChangeList::label('content/entries/news/anniversary/shared.json') === 'news: anniversary, fields shared by every language', 'shared');
    check(Lou\Content\ChangeList::label('content/terms/topic/hu.json') === 'Terms of topic (Hungarian)', 'terms');
    check(Lou\Content\ChangeList::label('collections/news.json') === 'Collection settings and fields: news', 'definition');
    check(Lou\Content\ChangeList::group('taxonomies/topic.json') === 'menu', 'definitions are settings');
});

function entry_admin(string $role = 'admin'): array
{
    [$admin, $session, $app] = admin_setup($role);
    if ($role === 'contributor') {
        (new \Lou\Admin\Users($app->varDir . '/users.json'))->setRole('kliens', 'contributor');
    }
    collections_site($app->root);
    return [$admin, $app, $session];
}

function html_get(\Lou\Admin\AdminApp $admin, string $route, array $query = []): \Lou\Http\Response
{
    return $admin->handle(admin_req('GET', $route, [], ['headers' => ['accept' => 'text/html'], 'query' => $query]));
}

function html_post(\Lou\Admin\AdminApp $admin, string $route, array $post, array $files = []): \Lou\Http\Response
{
    return $admin->handle(admin_req('POST', $route, $post, ['headers' => ['accept' => 'text/html']], $files));
}

test('collections admin: each collection gets a menu section; the entry list filters by term, language and search', function () {
    [$admin, $app] = entry_admin();
    $r = html_get($admin, 'entries', ['collection' => 'news', 'lang' => 'en']);
    check($r->status === 200, $r->body);
    contains($r->body, 'r=entries&amp;collection=news', 'menu: all entries');
    contains($r->body, 'r=entry&amp;collection=news&amp;new=1', 'menu: add new');
    contains($r->body, 'r=terms&amp;taxonomy=topic&amp;collection=news', 'menu: taxonomy');
    contains($r->body, 'r=entries&amp;collection=people', 'list-only collections have a section too');
    foreach (['Ten years', 'A new product line', 'Our new office', '3 entries', 'Edit on the page', 'Fields of this collection'] as $s) {
        contains($r->body, $s);
    }
    check(strpos($r->body, 'Ten years') < strpos($r->body, 'Our new office'), 'sorted like the site (newest first)');
    $f = html_get($admin, 'entries', ['collection' => 'news', 'lang' => 'en', 'term' => 'topic:products']);
    check(str_contains($f->body, 'Ten years') && !str_contains($f->body, 'Our new office'), 'term filter');
    $q = html_get($admin, 'entries', ['collection' => 'news', 'lang' => 'en', 'q' => 'office']);
    check(str_contains($q->body, 'Our new office') && !str_contains($q->body, 'Ten years'), 'search');
    $hu = html_get($admin, 'entries', ['collection' => 'news', 'lang' => 'hu']);
    contains($hu->body, 'Tíz év');
    $people = html_get($admin, 'entries', ['collection' => 'people', 'lang' => 'en']);
    check(str_contains($people->body, 'Ann Example') && !str_contains($people->body, 'Edit on the page'), 'no page editor for list-only entries');
    contains(html_get($admin, 'entries', ['collection' => 'nope'])->body, 'There is no collection “nope”.');
});

test('collections admin: the entry form shows every field and saves a new entry, shared fields, terms and list rows to the draft', function () {
    [$admin, $app] = entry_admin();
    $form = html_get($admin, 'entry', ['collection' => 'news', 'new' => '1', 'lang' => 'en']);
    check($form->status === 200, $form->body);
    foreach (['name="title"', 'name="f[date]"', 'name="f[lead]"', 'data-rich="1"', 'name="f[author]"', 'Ann Example', 'name="f[facts][0][label]"', 'name="terms[topic][]"', 'Company'] as $s) {
        contains($form->body, $s);
    }
    $r = html_post($admin, 'entry', ['collection' => 'news', 'id' => '', 'lang' => 'en', 'title' => 'Summer party', 'f' => [
        'date' => '2026-07-01', 'lead' => ' A lead ', 'body' => '<p>Fun</p>', 'author' => 'ann',
        'facts' => [['label' => 'Guests', 'value' => '120'], ['label' => 'Gone', 'value' => 'x', '_remove' => '1'], ['label' => '', 'value' => '']],
    ], 'terms' => ['topic' => ['company']]]);
    check($r->status === 303 && str_contains((string) ($r->headers['Location'] ?? ''), 'id=summer-party'), json_encode($r->headers) . $r->body);
    $dir = draft_site($app) . '/content/entries/news/summer-party';
    $en = Fs::readJson("$dir/en.json");
    $shared = Fs::readJson("$dir/shared.json");
    check($en['title'] === 'Summer party' && $en['fields']['lead'] === 'A lead' && !isset($en['fields']['date']), json_encode($en));
    check($en['fields']['facts'] === [['label' => 'Guests', 'value' => '120']], 'spare and removed rows are dropped: ' . json_encode($en['fields']['facts']));
    check($shared['fields']['date'] === '2026-07-01' && $shared['fields']['author'] === 'ann' && $shared['terms']['topic'] === ['company'], json_encode($shared));
    check(!is_dir($app->siteDir . '/content/entries/news/summer-party'), 'nothing live before publishing');

    // edit: clear a field, change terms
    html_post($admin, 'entry', ['collection' => 'news', 'id' => 'summer-party', 'lang' => 'en', 'title' => 'Summer party', 'f' => ['date' => '2026-07-02', 'lead' => ''], 'terms' => ['topic' => ['products']]]);
    $en = Fs::readJson("$dir/en.json");
    check(!isset($en['fields']['lead']) && !isset($en['fields']['facts']), 'emptied fields are removed: ' . json_encode($en));
    check(Fs::readJson("$dir/shared.json")['terms']['topic'] === ['products'], 'terms replaced');

    // a missing language opens as a copy of the default one to translate
    $hu = html_get($admin, 'entry', ['collection' => 'news', 'id' => 'summer-party', 'lang' => 'hu']);
    contains($hu->body, 'This entry has no HU version yet.');
    contains($hu->body, 'value="Summer party"');

    // a required field left empty is refused and nothing is written
    $bad = html_post($admin, 'entry', ['collection' => 'news', 'id' => '', 'lang' => 'en', 'title' => 'No date', 'f' => ['date' => '']]);
    check($bad->status !== 303 || !is_dir(draft_site($app) . '/content/entries/news/no-date'), 'required date: ' . $bad->status);
    check(!is_dir(draft_site($app) . '/content/entries/news/no-date'), 'no entry without its required date');
});

test('collections admin: a field name, its * and its note are one grid item, and the form widens on big screens', function () {
    [$admin, $app] = entry_admin();
    editJson($app->root . '/site/collections/news.json', function (array $c) {
        $c['fields']['date']['help'] = 'The day it happened.';
        return $c;
    });
    $body = html_get($admin, 'entry', ['collection' => 'news', 'id' => 'new-office', 'lang' => 'en'])->body;
    // each part of a grid label (.stack label) gets its own row, so the * must not be a direct child of the label
    contains($body, '<label class="title-field"><span class="field-label">Title <span class="req"');
    check(preg_match('#<label><span class="field-label">Date <span class="req"[^>]*>\*</span> <small class="muted shared-note">[^<]+</small></span><small class="muted">The day it happened\.</small><input type="date"#', $body) === 1, 'date field markup');
    check(preg_match('#<label>[^<]*<span class="req"#', $body) === 0, 'no bare * in a label');
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.css');
    contains($css, '.stack.entry-form{max-width:76rem}');
    contains($css, '.entry-form>label:not(.check):not(.title-field):not(:has(textarea)){grid-column:auto}');
});

test('collections admin: image uploads, duplicate and delete work on the draft', function () {
    [$admin, $app] = entry_admin();
    $src = sys_get_temp_dir() . '/lou-up-' . bin2hex(random_bytes(3)) . '.png';
    imagepng(imagecreatetruecolor(400, 300), $src);
    $r = html_post($admin, 'entry', ['collection' => 'people', 'id' => 'ann', 'lang' => 'en', 'title' => 'Ann Example', 'f' => ['role' => 'Editor', 'photo' => ['alt' => 'Ann']]],
        ['file__photo' => ['name' => 'Ann.png', 'tmp_name' => $src, 'error' => UPLOAD_ERR_OK, 'size' => filesize($src)]]);
    check($r->status === 303, $r->body);
    $photo = Fs::readJson(draft_site($app) . '/content/entries/people/ann/shared.json')['fields']['photo'];
    check(str_ends_with($photo['src'], '.webp') && $photo['alt'] === 'Ann' && $photo['width'] === 400, json_encode($photo));
    $form = html_get($admin, 'entry', ['collection' => 'people', 'id' => 'ann', 'lang' => 'hu']);
    contains($form->body, $photo['src'], 'the shared image shows in every language');
    html_post($admin, 'entry', ['collection' => 'people', 'id' => 'ann', 'lang' => 'en', 'title' => 'Ann Example', 'f' => ['role' => 'Editor', 'photo' => ['src' => $photo['src'], 'remove' => '1']]]);
    check(!isset(Fs::readJson(draft_site($app) . '/content/entries/people/ann/shared.json')['fields']['photo']), 'removed');

    $d = html_post($admin, 'entry-duplicate', ['collection' => 'news', 'id' => 'anniversary']);
    check($d->status === 303 && str_contains((string) ($d->headers['Location'] ?? ''), 'id=anniversary-2'), json_encode($d->headers));
    $copy = draft_site($app) . '/content/entries/news/anniversary-2';
    check(Fs::readJson("$copy/en.json")['title'] === 'Ten years (2)' && Fs::readJson("$copy/hu.json")['slug'] === 'anniversary-hu-2', 'copied in every language');
    check(Fs::readJson("$copy/shared.json")['terms']['topic'] === ['company', 'products'], 'shared values copied');

    $x = html_post($admin, 'entry-delete', ['collection' => 'news', 'id' => 'new-line']);
    check($x->status === 303 && !is_dir(draft_site($app) . '/content/entries/news/new-line'), 'deleted in the draft');
    check(is_dir($app->siteDir . '/content/entries/news/new-line'), 'still live until published');
});

test('collections admin: the terms page adds, renames and deletes terms; contributors may add terms unless the taxonomy says no', function () {
    [$admin, $app] = entry_admin();
    $page = html_get($admin, 'terms', ['taxonomy' => 'topic', 'collection' => 'news']);
    check($page->status === 200, $page->body);
    foreach (['Company', 'Termékek', 'name="add[name][en]"', 'Used by: News.'] as $s) {
        contains($page->body, $s);
    }
    $r = html_post($admin, 'terms', ['taxonomy' => 'topic',
        't' => ['company' => ['name' => ['en' => 'Our company', 'hu' => 'Cég']], 'products' => ['name' => ['en' => 'Products', 'hu' => 'Termékek']]],
        'delete' => ['products' => '1'], 'add' => ['name' => ['en' => 'Events', 'hu' => 'Események']]]);
    check($r->status === 303, $r->body);
    $en = Fs::readJson(draft_site($app) . '/content/terms/topic/en.json');
    $hu = Fs::readJson(draft_site($app) . '/content/terms/topic/hu.json');
    check($en['company']['name'] === 'Our company' && isset($en['esemenyek']) && $hu['esemenyek']['name'] === 'Események', json_encode([$en, $hu]));
    check(!isset($en['products']) && !isset($hu['products']), 'deleted');
    check(Fs::readJson(draft_site($app) . '/content/entries/news/anniversary/shared.json')['terms']['topic'] === ['company'], 'a deleted term leaves its entries');

    [$contributor, $capp] = entry_admin('contributor');
    $terms = fn () => is_file(draft_site($capp, 'kliens') . '/content/terms/topic/en.json') ? Fs::readJson(draft_site($capp, 'kliens') . '/content/terms/topic/en.json') : [];
    html_post($contributor, 'terms', ['taxonomy' => 'topic', 'add' => ['name' => ['en' => 'Allowed']], 'delete' => ['company' => '1']]);
    check(isset($terms()['allowed']) && isset($terms()['company']), 'contributors add terms by default, but never delete them');
    editJson($capp->siteDir . '/taxonomies/topic.json', fn ($d) => $d + ['editors_add_terms' => false]);
    $view = html_get($contributor, 'terms', ['taxonomy' => 'topic']);
    check($view->status === 200 && str_contains($view->body, 'Only editors and administrators can change these terms.') && !str_contains($view->body, 'name="add[name][en]"'), 'read-only');
    $no = html_post($contributor, 'terms', ['taxonomy' => 'topic', 'add' => ['name' => ['en' => 'Sneaky']]]);
    check(str_contains($no->body, 'Only editors and administrators') && !isset($terms()['sneaky']), 'refused when the taxonomy says so');
    // and contributors can write entries
    $e = html_post($contributor, 'entry', ['collection' => 'news', 'id' => '', 'lang' => 'en', 'title' => 'By a contributor', 'f' => ['date' => '2026-08-01']]);
    check($e->status === 303 && is_dir(draft_site($capp, 'kliens') . '/content/entries/news/by-a-contributor'), 'contributor entry: ' . $e->status);
});
