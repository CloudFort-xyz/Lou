<?php

declare(strict_types=1);

use Lou\Admin\Previews;
use Lou\App;
use Lou\Build\BuildLock;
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
