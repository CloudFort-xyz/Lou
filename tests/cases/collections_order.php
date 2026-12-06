<?php

declare(strict_types=1);

use Lou\Content\Collections;
use Lou\Content\Site;
use Lou\Support\Fs;

/** Titles of the entries a list page shows, in order (from the draft). @return list<string> */
function listed_titles(Lou\App $app, string $page = 'news', string $lang = 'en', string $user = 'bence'): array
{
    $ws = Lou\Content\Workspace::draft($app, "user:$user");
    $site = Site::load($ws->exists() ? $ws->app() : $app);
    return array_map(fn ($e) => $e->title, $site->listed($site->page($page, $lang)));
}

test('order: the editor sets how a list page orders its entries, in every language; new entries take their place', function () {
    [$admin, $app] = entry_admin();
    $html = ['headers' => ['accept' => 'text/html']];
    $edit = $admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'news', 'lang' => 'en']]))->body;
    foreach (['Order of the list', 'name="sort"', 'value="-date"', 'Newest first', 'value="order"', 'Manual order'] as $s) {
        contains($edit, $s);
    }
    check(!str_contains($edit, 'data-reorder'), 'no reorder list unless the order is manual');
    $about = $admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'about', 'lang' => 'en']]))->body;
    check(!str_contains($about, 'Order of the list'), 'only pages that list entries');

    check(listed_titles($app) === ['Ten years', 'A new product line', 'Our new office'], 'the collection sorts newest first');
    $r = $admin->handle(admin_req('POST', 'list-sort', ['page' => 'news', 'lang' => 'en', 'sort' => 'date'], $html));
    check($r->status === 303, $r->body);
    check(listed_titles($app) === ['Our new office', 'A new product line', 'Ten years'], 'oldest first: ' . json_encode(listed_titles($app)));
    check(Fs::readJson(draft_site($app) . '/content/pages/news/hu.json')['list']['sort'] === 'date', 'every language');
    // a new entry lands where the order puts it
    $admin->handle(admin_req('POST', 'entry', ['collection' => 'news', 'id' => '', 'lang' => 'en', 'title' => 'Spring fair', 'f' => ['date' => '2026-04-01']], $html));
    check(listed_titles($app)[1] === 'Spring fair', 'new entry in place: ' . json_encode(listed_titles($app)));
    $admin->handle(admin_req('POST', 'list-sort', ['page' => 'news', 'lang' => 'en', 'sort' => 'title'], $html));
    check(listed_titles($app)[0] === 'A new product line', 'A to Z');
    $admin->handle(admin_req('POST', 'list-sort', ['page' => 'news', 'lang' => 'en', 'sort' => ''], $html));
    check(!isset(Fs::readJson(draft_site($app) . '/content/pages/news/en.json')['list']['sort']), 'default removes the setting');
    $bad = $admin->handle(admin_req('POST', 'list-sort', ['page' => 'news', 'lang' => 'en', 'sort' => 'lead'], $html));
    contains($bad->body, 'Invalid sort order');
    contains($admin->handle(admin_req('POST', 'list-sort', ['page' => 'about', 'lang' => 'en', 'sort' => 'title'], $html))->body, 'This page lists no entries');
});

test('order: manual order is rearranged in the editor or the entry list, and new entries go last', function () {
    [$admin, $app] = entry_admin();
    $html = ['headers' => ['accept' => 'text/html']];
    $admin->handle(admin_req('POST', 'list-sort', ['page' => 'news', 'lang' => 'en', 'sort' => 'order'], $html));
    $edit = $admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'news', 'lang' => 'en']]))->body;
    foreach (['data-reorder', 'name="ids[]" value="anniversary"', 'Save order'] as $s) {
        contains($edit, $s);
    }
    $r = $admin->handle(admin_req('POST', 'entry-order', ['collection' => 'news', 'ids' => ['new-line', 'anniversary', 'new-office'], 'page' => 'news', 'lang' => 'en'], $html));
    check($r->status === 303 && str_contains((string) $r->headers['Location'], 'r=edit'), json_encode($r->headers));
    check(listed_titles($app) === ['A new product line', 'Ten years', 'Our new office'], 'manual: ' . json_encode(listed_titles($app)));
    check(listed_titles($app, 'news', 'hu')[0] === 'Új termékcsalád', 'the order is shared by every language');
    check(Fs::readJson(draft_site($app) . '/content/entries/news/new-line/shared.json')['order'] === 10, 'numbered 10, 20, 30');
    $admin->handle(admin_req('POST', 'entry', ['collection' => 'news', 'id' => '', 'lang' => 'en', 'title' => 'Late addition', 'f' => ['date' => '2027-01-01']], $html));
    $titles = listed_titles($app);
    check(end($titles) === 'Late addition', 'new entries go last: ' . json_encode(listed_titles($app)));

    // the entry list offers the same, since a page shows the manual order
    $list = $admin->handle(admin_req('GET', 'entries', [], $html + ['query' => ['collection' => 'news', 'lang' => 'en']]))->body;
    contains($list, 'Change the order');
    $r = $admin->handle(admin_req('POST', 'entry-order', ['collection' => 'news', 'ids' => ['new-office', 'late-addition', 'new-line', 'anniversary']], $html));
    check(str_contains((string) $r->headers['Location'], 'r=entries'), 'back to the list');
    check(listed_titles($app) === ['Our new office', 'Late addition', 'A new product line', 'Ten years'], json_encode(listed_titles($app)));
    contains($admin->handle(admin_req('POST', 'entry-order', ['collection' => 'news', 'ids' => ['nope']], $html))->body, 'There is no entry &apos;nope&apos;');

    [$plain] = entry_admin();
    check(!str_contains($plain->handle(admin_req('GET', 'entries', [], $html + ['query' => ['collection' => 'news', 'lang' => 'en']]))->body, 'Change the order'),
        'no reorder where nothing shows the manual order');
});

test('order: assistants reorder entries with reorder_entries; entries without an order sort last', function () {
    [$mcp, $token, $app] = bridge_setup();
    collections_site($app->root);
    $r = entry_tool($mcp, $token, 'reorder_entries', ['collection' => 'news', 'ids' => ['anniversary', 'new-office']]);
    check($r['ok'] === true && $r['changed'] === 2, json_encode($r));
    $again = entry_tool($mcp, $token, 'reorder_entries', ['collection' => 'news', 'ids' => ['anniversary', 'new-office']]);
    check($again['changed'] === 0, 'nothing to change the second time');
    $bad = call_tool($mcp, $token, 'reorder_entries', ['collection' => 'news', 'ids' => []]);
    check($bad['isError'] === true, 'empty list refused');

    $root = install();
    collections_site($root);
    Fs::writeJson("$root/site/content/entries/news/new-line/shared.json", Fs::readJson("$root/site/content/entries/news/new-line/shared.json") + ['order' => 5]);
    $list = Collections::load("$root/site", ['hu', 'en'])->entries('news', 'en');
    Collections::sort($list, 'order');
    check($list[0]->id === 'new-line', 'numbered entries first, the rest after: ' . json_encode(array_map(fn ($e) => $e->id, $list)));
});
