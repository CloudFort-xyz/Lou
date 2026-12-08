<?php

declare(strict_types=1);

use Lou\Admin\Previews;
use Lou\App;
use Lou\Build\BuildLock;
use Lou\Build\Builder;
use Lou\Content\Site;
use Lou\LouException;
use Lou\Support\Fs;

test('build: the page list and the search page are worked out once per build, not once per page', function () {
    $app = new App(install());
    $site = Site::load($app);
    $first = $site->allPages();
    check($first !== [] && $site->allPages() === $first, 'the same list every time');
    check($site->firstWithTemplate('search', 'en')?->id === 'search', 'the search results page');
    check($site->firstWithTemplate('search', 'en') === $site->firstWithTemplate('search', 'en'), 'remembered');
    check($site->firstWithTemplate('no-such-template', 'en') === null, 'none');
});

test('build: one build at a time; the lock is re-entrant and goes away with its holder', function () {
    $app = new App(install());
    Fs::ensureDir($app->varDir);
    $other = fopen($app->varDir . '/build.lock', 'c');   // another request holding it (flock is per open file)
    check(flock($other, LOCK_EX | LOCK_NB), 'taken');
    try {
        BuildLock::run($app, fn () => null, 0);
        check(false, 'a second build must not start');
    } catch (LouException $e) {
        contains($e->getMessage(), 'Another publish or rebuild is running');
    }
    flock($other, LOCK_UN);
    fclose($other);

    $got = BuildLock::run($app, fn () => BuildLock::run($app, fn () => BuildLock::held($app) ? 'nested' : 'no', 0), 0);
    check($got === 'nested', 'the holder can build again inside (a publish builds the live site, then previews)');
    check(!BuildLock::held($app), 'released');

    try {
        BuildLock::run($app, function (): void {
            throw new LouException('boom');
        }, 0);
    } catch (LouException) {
    }
    check(!BuildLock::held($app), 'released after an error too');
    check(BuildLock::run($app, fn () => 'free', 0) === 'free', 'and can be taken again');
});

test('build: a publish leaves the other previews for after the response; opening one in the editor rebuilds it', function () {
    [$app, , $bence, $kliens] = workflow_setup();
    $res = body($bence->handle(admin_req('POST', 'share', ['path' => '/en/about-us/'])));
    $dir = $app->outputDir() . dirname(parse_url($res['url'], PHP_URL_PATH), 2);
    $token = basename($dir);
    contains(file_get_contents("$dir/en/about-us/index.html"), 'About us');

    save_title($kliens, 'Published title', 'about', 'en');
    $r = submit_and_publish($kliens, $app);
    check($r->status === 200, strip_tags($r->body));
    contains(file_get_contents($app->outputDir() . '/en/about-us/index.html'), 'Published title');

    $previews = new Previews($app);
    check(in_array($token, $previews->stale(), true), 'the share link is marked out of date');
    check(!str_contains(file_get_contents("$dir/en/about-us/index.html"), 'Published title'), 'and not rebuilt during the publish');

    check($previews->rebuildStale(30.0) === 0, 'all rebuilt after the response');
    contains(file_get_contents("$dir/en/about-us/index.html"), 'Published title');
    check($previews->stale() === [], 'nothing waits');

    // the editor's own preview: opened while out of date, it is rebuilt first
    $editor = $previews->editor('user:bence');
    $previews->markStale();
    check(in_array($editor, $previews->stale(), true), 'marked');
    check($previews->editor('user:bence') === $editor, 'same link');
    check(!in_array($editor, $previews->stale(), true), 'rebuilt on open');
    check(in_array($token, $previews->stale(), true), 'the others still wait');
    check($previews->rebuildStale(0.0) === 0, 'a zero budget still rebuilds one');
});

/** Every file of a preview folder, path => contents; version.json and the search index left out. */
function preview_files(string $dir): array
{
    $out = [];
    foreach (Fs::files($dir) as $rel) {
        if ($rel !== 'version.json' && !str_contains($rel, '/search/') && !str_starts_with($rel, '_lou/search/')) {
            // the search index's address carries a hash of its contents: a partial update keeps the old index
            $out[$rel] = (string) preg_replace('#/search/([a-z]+)\.[0-9a-f]+\.json#', '/search/$1.json', (string) file_get_contents("$dir/$rel"));
        }
    }
    return $out;
}

test('build: an edit re-renders only the pages that show it, and the preview matches a full build', function () {
    $root = install();
    collections_site($root);
    $app = new App($root);
    (new Builder($app))->build();
    $previews = new Previews($app);
    $token = $previews->create('share', 'site', 3600, 'test');
    $dir = $previews->baseDir() . "/$token";
    $s = "$root/site";

    // [what to change, should it be partial, pages that must be re-rendered, pages that must not]
    $steps = [
        'a page field' => [fn () => editJson("$s/content/pages/about/en.json", fn ($d) => array_replace_recursive($d, ['fields' => ['hero' => ['title' => 'Changed hero']]])),
            true, ['about|en'], ['home|en', 'about|hu', 'news|en']],
        'a page title (shown in menus)' => [fn () => editJson("$s/content/pages/about/en.json", fn ($d) => ['title' => 'About Example', 'menu_label' => 'Who we are'] + $d),
            true, ['about|en', 'home|en', 'contact|en'], []],
        'an entry field' => [fn () => editJson("$s/content/entries/news/new-office/en.json", fn ($d) => array_replace_recursive($d, ['fields' => ['lead' => 'New lead']])),
            true, ['news/new-office|en', 'news|en'], ['about|en', 'news/new-office|hu']],
        'an entry without a page, shown by others' => [fn () => editJson("$s/content/entries/people/ann/en.json", fn ($d) => array_replace_recursive($d, ['fields' => ['role' => 'Chief editor']])),
            true, ['news/new-office|en', 'news/anniversary|en'], ['about|en']],
        'an entry title (lists, next links)' => [fn () => editJson("$s/content/entries/news/new-line/en.json", fn ($d) => ['title' => 'Renamed line'] + $d),
            true, ['news/new-line|en', 'news|en'], ['about|en']],
        'a shared entry field (every language)' => [fn () => editJson("$s/content/entries/news/anniversary/shared.json", fn ($d) => array_replace_recursive($d, ['fields' => ['date' => '2026-10-01']])),
            true, ['news/anniversary|en', 'news/anniversary|hu', 'news|hu'], []],
        'an image added' => [fn () => Fs::write("$s/assets/uploads/new.txt", 'x'), true, [], ['about|en']],
        'a slug' => [fn () => editJson("$s/content/pages/contact/en.json", fn ($d) => ['slug' => 'get-in-touch'] + $d), false, [], []],
        'a template' => [fn () => file_put_contents("$s/templates/page.php", file_get_contents("$s/templates/page.php") . "\n<!-- changed -->"), false, [], []],
    ];
    foreach ($steps as $what => [$edit, $partial, $must, $mustNot]) {
        clearstatcache();
        $state = Fs::readJson($app->varDir . "/preview-state/$token.json");
        $edit();
        clearstatcache();
        $before = preview_files($dir);
        $rendered = $previews->refresh($token, $previews->all()[$token]);
        check(($rendered !== null) === $partial, "$what: " . ($partial ? 'partial' : 'full'));
        if ($partial) {
            check(!array_diff($must, $rendered), "$what: re-rendered " . implode(', ', $rendered));
            check(!array_intersect($mustNot, $rendered), "$what: left alone, but re-rendered " . implode(', ', array_intersect($mustNot, $rendered)));
            $after = Fs::readJson($app->varDir . "/preview-state/$token.json");
            check($after['files'] !== $state['files'], "$what: file state moves on");
        }
        $full = sys_get_temp_dir() . '/lou-full-' . bin2hex(random_bytes(4));
        (new Builder(new App($root)))->build(Lou\View::MODE_PREVIEW, $full, Previews::urlPrefix($app, $token), '');
        $got = preview_files($dir);
        $want = preview_files($full);
        Fs::removeDir($full);
        check(array_keys($got) === array_keys($want), "$what: same files\n" . implode(', ', array_diff(array_keys($want), array_keys($got))) . ' | ' . implode(', ', array_diff(array_keys($got), array_keys($want))));
        foreach ($want as $rel => $html) {
            check($got[$rel] === $html, "$what: $rel differs from a full build");
        }
    }
});
