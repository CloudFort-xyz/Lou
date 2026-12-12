<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Build\SearchIndex;
use Lou\Content\ContentStore;
use Lou\Content\Site;
use Lou\Support\Fs;
use Lou\View;

/** The manifest a built page points at, decoded, and its web path. */
function search_manifest(string $root, string $page): array
{
    $html = (string) file_get_contents("$root/public/$page");
    check((bool) preg_match('/<form class="search"[^>]* data-search="([^"]+)"/', $html, $m), "no search box in $page");
    $file = "$root/public" . html_entity_decode($m[1]);
    check(is_file($file), "the index $m[1] of $page was not written");
    return [Fs::readJson($file), $m[1]];
}

/** @return list<string> the URLs in a manifest's page table */
function search_urls(array $manifest): array
{
    return array_column($manifest['pages'], 0);
}

function search_config(string $root, string $php): void
{
    $file = "$root/site/config.php";
    file_put_contents($file, str_replace("    'rate_limit'", "    'search' => $php,\n    'rate_limit'", (string) file_get_contents($file)));
}

test('search: words are lowercase and without accents, with or without intl', function () {
    check(SearchIndex::normalize('Árvíztűrő TÜKÖRFÚRÓGÉP') === 'arvizturo tukorfurogep', SearchIndex::normalize('Árvíztűrő TÜKÖRFÚRÓGÉP'));
    check(SearchIndex::normalize('Straße Œuvre Łódź Ærø') === 'strasse oeuvre lodz aero', SearchIndex::normalize('Straße Œuvre Łódź Ærø'));
    $sample = 'Árvíztűrő tükörfúrógép, Ça été très cool! Grüße aus Köln. Žluťoučký kůň úpěl ďábelské ódy. Pchnąć w tę łódź. Șase țări.';
    check(SearchIndex::normalizeWithoutIntl($sample) === SearchIndex::normalize($sample),
        'the table for hosts without intl gives the same: ' . SearchIndex::normalizeWithoutIntl($sample));
    check(SearchIndex::words('A cég 2005 óta, e-mail: x') === ['ceg', '2005', 'ota', 'mail'], 'one-letter words are dropped: '
        . implode(',', SearchIndex::words('A cég 2005 óta, e-mail: x')));
});

test('search: search.js folds the same special letters as PHP', function () {
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/search.js');
    check((bool) preg_match('/var SPECIAL = (\{[^}]+\})/', $js, $m), 'SPECIAL map not found in search.js');
    $map = json_decode(str_replace("'", '"', $m[1]), true);
    check($map === SearchIndex::SPECIAL, 'search.js SPECIAL differs from SearchIndex::SPECIAL');
    check(str_contains($js, 'W_TITLE = 10, W_HEADING = 4, W_DESC = 3'), 'search.js field weights must match SearchIndex');
    check(!str_contains($js, 'innerHTML'), 'search.js builds results with text nodes only');
});

test('search: text comes from <main>, without scripts, forms, hidden parts and data-search="off"', function () {
    $html = '<!doctype html><html><body><header>Menu text</header><main><h1>Our <b>team</b></h1>'
        . '<p>We are <b>Ár</b>víztűrő.</p><ul><li>one</li><li>two</li></ul><script>var secret = 1;</script>'
        . '<form><label>Your name <input name="n"></label></form><div hidden>hidden text</div>'
        . '<aside data-search="off">cookie banner</aside><h2>Values</h2><img src="x.png" alt="picture"></main>'
        . '<footer>Footer text</footer></body></html>';
    [$headings, $body] = SearchIndex::extract($html);
    check($headings === 'Our team · Values', "headings: $headings");
    check($body === 'We are Árvíztűrő. one two', "body: $body");

    [, $noMain] = SearchIndex::extract('<html><body><header>Logo</header><nav>Menu</nav><div>Page text</div><footer>© Example</footer></body></html>');
    check($noMain === 'Page text', "without <main>, header, nav and footer are left out: $noMain");
});

test('search: the build writes one index per language and puts its address in the pages', function () {
    $root = install();
    editJson("$root/site/content/pages/services/en.json", fn ($d) => $d + ['search' => false]);
    (new Builder(new App($root)))->build();

    [$en, $enUrl] = search_manifest($root, 'en/index.html');
    check(str_starts_with($enUrl, '/_lou/search/en.') && str_ends_with($enUrl, '.json'), "address: $enUrl");
    check($en['mode'] === 'single', 'a small site gets one file');
    $urls = search_urls($en);
    check(in_array('/en/about-us/', $urls, true) && in_array('/en/', $urls, true), 'pages are in: ' . implode(' ', $urls));
    check(!in_array('/en/thank-you/', $urls, true), 'noindex pages are left out');
    check(!in_array('/en/services/', $urls, true), '"search": false pages are left out');
    check(!in_array('/en/search/', $urls, true), 'the results page is left out');
    check(!in_array('/en/404.html', $urls, true), 'the 404 page is left out');
    $about = $en['pages'][array_search('/en/about-us/', $urls, true)];
    check($about[1] === 'About us' && $about[3] !== '' && $about[4] !== '', 'title, headings and body are there');
    check(!str_contains(json_encode($en), 'Main menu'), 'the header is not indexed');

    [$hu] = search_manifest($root, 'rolunk/index.html');
    check(in_array('/rolunk/', search_urls($hu), true), 'each language has its own index');
    check(in_array('/szolgaltatasok/', search_urls($hu), true), '"search": false is per language');

    foreach (Fs::files("$root/public") as $rel) {
        if (str_ends_with($rel, '.html')) {
            check(!str_contains((string) file_get_contents("$root/public/$rel"), SearchIndex::MARKER), "$rel still has the placeholder");
        }
    }
    $page = (string) file_get_contents("$root/public/en/about-us/index.html");
    contains($page, '<script src="/_lou/search.js" defer></script>');
    contains($page, 'action="/en/search/"', 'the box opens the results page');
    contains($page, 'role="combobox"');
    contains($page, 'data-count="{n} results"');
    check(is_file("$root/public/_lou/search.js"), 'search.js is in the endpoint folder');
    contains((string) file_get_contents("$root/public/_lou/search/.htaccess"), 'max-age=31536000', 'the hashed files are cached');
    contains((string) file_get_contents("$root/public/en/search/index.html"), 'data-search-results');
    contains((string) file_get_contents("$root/public/kereses/index.html"), 'Írjon be legalább 2 betűt');
});

test('search: a new publish gets a new index address only when the text changed', function () {
    $root = install();
    $app = new App($root);
    (new Builder($app))->build();
    [, $first] = search_manifest($root, 'en/index.html');
    (new Builder($app))->build();
    [, $same] = search_manifest($root, 'en/index.html');
    check($first === $same, 'same text, same address');
    editJson("$root/site/content/pages/about/en.json", fn ($d) => array_replace_recursive($d, ['fields' => ['hero' => ['title' => 'Quokka experts']]]));
    (new Builder($app))->build();
    [$m, $changed] = search_manifest($root, 'en/index.html');
    check($first !== $changed, 'changed text, new address');
    contains(json_encode($m, JSON_UNESCAPED_UNICODE), 'Quokka experts');
});

test('search: pages without a search box load no search script', function () {
    $root = install();
    file_put_contents("$root/site/templates/partials/header.php", str_replace('<?= $v->search() ?>', '',
        (string) file_get_contents("$root/site/templates/partials/header.php")));
    (new Builder(new App($root)))->build();
    check(!str_contains((string) file_get_contents("$root/public/en/about-us/index.html"), 'search.js'), 'no box, no script');
    contains((string) file_get_contents("$root/public/en/search/index.html"), 'search.js', 'the results page still has it');

    file_put_contents("$root/site/templates/search.php", '<?php $v->layout(\'layout\') ?><h1>Search</h1>');
    (new Builder(new App($root)))->build();
    check(!is_dir("$root/public/_lou/search"), 'a theme without search gets no index');
});

test('search: big indexes are split into shards by the first two letters', function () {
    $root = install();
    search_config($root, "['shard_over_kb' => 0]");
    (new Builder(new App($root)))->build();
    [$m] = search_manifest($root, 'en/index.html');
    check($m['mode'] === 'shards', 'shard_over_kb 0 always shards');
    check(str_starts_with($m['base'], '/_lou/search/en-') && $m['split'] === [], 'base: ' . $m['base']);
    check(count($m['pages'][0]) === 3, 'the page table has url, title and a snippet');
    $urls = search_urls($m);
    $dir = "$root/public" . $m['base'];
    $files = array_map(fn ($f) => hex2bin(basename($f, '.json')), glob("$dir*.json") ?: []);
    sort($files);
    $listed = $m['shards'];
    sort($listed);
    check($files === $listed, 'the manifest lists exactly the shards written');
    $ex = Fs::readJson($dir . bin2hex('ex') . '.json');
    check(isset($ex['example']), 'the "ex" shard holds "example"');
    foreach ($ex['example'] as [$page, $score]) {
        check(isset($urls[$page]) && is_int($score) && $score > 0, 'postings are [page, score]');
    }
    $home = array_search('/en/', $urls, true);
    check($ex['example'][0][0] === $home, 'the page with "Example" in its title ranks first');
});

test('search: a shard that is too big is split by three letters', function () {
    $root = install();
    $site = Site::load(new App($root));
    $ix = new SearchIndex($site, 0, 40);
    $page = $site->page('about', 'en');
    $ix->add($page, '<main><p>Packaging packs packets pa paste pasta</p></main><form data-search="' . SearchIndex::marker('en') . '"></form>', '/en/about-us/');
    $out = $ix->write("$root/out", '/s');
    $m = Fs::readJson("$root/out/" . basename($out['en']));
    check(in_array('pa', $m['split'], true), 'the big "pa" shard is split: ' . json_encode($m['split']));
    check(in_array('pac', $m['shards'], true) && in_array('pas', $m['shards'], true) && in_array('pa', $m['shards'], true), json_encode($m['shards']));
    $pa = Fs::readJson("$root/out/" . substr($m['base'], 3) . bin2hex('pa') . '.json');
    check(array_keys($pa) === ['pa'], 'the two-letter file keeps only the two-letter word');
});

test('search: previews have their own index under the preview address', function () {
    $root = install();
    (new Builder(new App($root)))->build(View::MODE_PREVIEW, "$root/var/pv", '/_lou/p/abc');
    $html = (string) file_get_contents("$root/var/pv/en/about-us/index.html");
    check((bool) preg_match('/data-search="(\/_lou\/p\/abc\/_lou\/search\/en\.[0-9a-f]+\.json)"/', $html, $m), 'the preview box points into the preview');
    $index = Fs::readJson("$root/var/pv" . substr($m[1], strlen('/_lou/p/abc')));
    check(in_array('/_lou/p/abc/en/about-us/', search_urls($index), true), 'result links stay inside the preview');
});

test('search: texts come from the site strings, else Lou\'s defaults', function () {
    $root = install();
    editJson("$root/site/content/strings/en.json", function ($d) {
        unset($d['search.none']);
        $d['search.label'] = 'Find <it>';
        return $d;
    });
    $s = SearchIndex::strings(Site::load(new App($root)), 'en');
    check($s['label'] === 'Find <it>' && $s['none'] === 'No results', json_encode($s));
    (new Builder(new App($root)))->build();
    contains((string) file_get_contents("$root/public/en/index.html"), '>Find &lt;it&gt;</label>', 'texts are escaped');
});

test('search: a placeholder only when the site sets search.placeholder', function () {
    $root = install();
    (new Builder(new App($root)))->build();
    check((bool) preg_match('/<input class="search__input"[^>]*>/', (string) file_get_contents("$root/public/en/index.html"), $m), 'has a box');
    check(!str_contains($m[0], 'placeholder='), 'none by default');
    editJson("$root/site/content/strings/en.json", function ($d) {
        $d['search.placeholder'] = 'Search "here"';
        return $d;
    });
    (new Builder(new App($root)))->build();
    $html = (string) file_get_contents("$root/public/en/index.html");
    contains($html, ' placeholder="Search &quot;here&quot;"', 'set and escaped');
    check(!str_contains($html, 'data-placeholder'), 'not passed to search.js');
});

test('search: the editor can leave a page out of the search', function () {
    $root = install();
    $store = new ContentStore(new App($root));
    $store->setMeta('about', 'en', ['nosearch' => '1'], false);
    check(Fs::readJson("$root/site/content/pages/about/en.json")['search'] === false, 'saved as "search": false');
    $store->setMeta('about', 'en', ['nosearch' => '0'], false);
    check(!array_key_exists('search', Fs::readJson("$root/site/content/pages/about/en.json")), 'and taken off again');
});

test('search: the editor\'s page settings have "Leave this page out of the site search" when the theme has search', function () {
    [$admin, , $app] = admin_setup();
    $edit = fn () => $admin->handle(admin_req('GET', 'edit', [], ['query' => ['page' => 'about', 'lang' => 'en'], 'headers' => ['accept' => 'text/html']]))->body;
    $page = $edit();
    contains($page, 'Leave this page out of the site search');
    contains($page, '<div id="nosearch-box">', 'shown: the starter header has a search box');
    $admin->handle(admin_req('POST', 'meta', ['page' => 'about', 'lang' => 'en', 'nosearch' => '1']));
    check(Fs::readJson(draft_site($app) . '/content/pages/about/en.json')['search'] === false, 'saved into the draft');
    $meta = body($admin->handle(admin_req('GET', 'meta', [], ['query' => ['page' => 'about', 'lang' => 'en']])));
    check($meta['seo']['nosearch'] === true && $meta['seo']['site_search'] === true, json_encode($meta['seo']));

    foreach (['templates/partials/header.php', 'templates/search.php'] as $f) {
        $file = draft_site($app) . "/$f";
        file_put_contents($file, preg_replace('/<\?= \$v->search(Results)?\(\) \?>/', '', (string) file_get_contents($file)));
    }
    contains($edit(), '<div id="nosearch-box" hidden>', 'hidden when no template has a search box');
});
