<?php

declare(strict_types=1);

use Lou\Build\Builder;
use Lou\Support\Fs;

/** Ids made of digits only ("10") are valid, but PHP turns them into int array keys. */
function numeric_ids_site(string $root): void
{
    $s = "$root/site";
    collections_site($root);
    foreach (['10' => ['2026-10-01', 'Tenth'], '18' => ['2026-11-01', 'Eighteenth']] as $id => [$date, $title]) {
        Fs::writeJson("$s/content/entries/news/$id/shared.json", ['fields' => ['date' => $date, 'author' => '7'], 'terms' => ['topic' => ['2026']]]);
        Fs::writeJson("$s/content/entries/news/$id/en.json", ['slug' => $id, 'title' => $title, 'fields' => ['lead' => "Lead $title", 'body' => "<p>$title</p>"]]);
        Fs::writeJson("$s/content/entries/news/$id/hu.json", ['slug' => $id, 'title' => "$title hu", 'fields' => ['lead' => 'x', 'body' => '<p>x</p>']]);
    }
    foreach (['en' => 'Editor', 'hu' => 'Szerkesztő'] as $lang => $role) {
        Fs::writeJson("$s/content/entries/people/7/$lang.json", ['title' => 'Seven Example', 'fields' => ['role' => $role]]);
    }
    editJson("$s/content/terms/topic/en.json", fn ($t) => $t + ['2026' => ['name' => 'Year 2026']]);
    editJson("$s/content/terms/topic/hu.json", fn ($t) => $t + ['2026' => ['name' => '2026-os év']]);
    foreach (['en' => ['history-2025', 'Year 2025'], 'hu' => ['2025', '2025-ös év']] as $lang => [$slug, $title]) {
        Fs::writeJson("$s/content/pages/2025/$lang.json", ['slug' => $slug, 'title' => $title, 'template' => 'page']);
    }
    // a collection and a taxonomy whose ids are digits too
    Fs::writeJson("$s/collections/42.json", ['label' => 'Forty-two', 'sort' => 'title', 'taxonomies' => ['9'], 'fields' => ['note' => 'text']]);
    Fs::writeJson("$s/taxonomies/9.json", ['label' => 'Nine']);
    foreach (['en', 'hu'] as $lang) {
        Fs::writeJson("$s/content/terms/9/$lang.json", ['3' => ['name' => "Three $lang"]]);
        Fs::writeJson("$s/content/entries/42/5/$lang.json", ['title' => "Five $lang", 'fields' => ['note' => 'n']]);
    }
    Fs::writeJson("$s/content/entries/42/5/shared.json", ['terms' => ['9' => ['3']]]);
}

test('numeric ids: entries, terms, pages, collections and taxonomies named only with digits work in the admin and over MCP', function () {
    [$admin, , $app] = admin_setup();
    numeric_ids_site($app->root);
    (new Builder($app))->build();

    $list = html_get($admin, 'entries', ['collection' => 'news', 'lang' => 'en']);
    check($list->status === 200, $list->body);
    foreach (['Tenth', 'Eighteenth', 'Our new office', '5 entries'] as $s) {
        contains($list->body, $s);
    }
    $f = html_get($admin, 'entries', ['collection' => 'news', 'lang' => 'en', 'term' => 'topic:2026']);
    check(str_contains($f->body, 'Tenth') && !str_contains($f->body, 'Our new office'), 'filter by a digit-only term');
    contains(html_get($admin, 'entries', ['collection' => 'news', 'lang' => 'en', 'q' => '18'])->body, 'Eighteenth', 'search by id');
    contains(html_get($admin, 'terms', ['taxonomy' => 'topic', 'collection' => 'news'])->body, 'Year 2026');
    contains(html_get($admin, 'pages')->body, 'Year 2025');
    contains(html_get($admin, 'entries', ['collection' => '42', 'lang' => 'en'])->body, 'Five en');
    contains(html_get($admin, 'terms', ['taxonomy' => '9', 'collection' => '42'])->body, 'Three en');

    $r = html_post($admin, 'entry', ['collection' => 'news', 'id' => '10', 'lang' => 'en', 'title' => 'Tenth, edited',
        'f' => ['date' => '2026-10-02', 'author' => '7'], 'terms' => ['topic' => ['2026']]]);
    check($r->status === 303, 'saving entry 10: ' . $r->status . ' ' . $r->body);
    check(Fs::readJson(draft_site($app) . '/content/entries/news/10/en.json')['title'] === 'Tenth, edited', 'saved to the draft');

    [$mcp, $token, $mapp] = bridge_setup();
    numeric_ids_site($mapp->root);
    $l = entry_tool($mcp, $token, 'list_entries', ['collection' => 'news']);
    $ids = array_column($l['entries'] ?? [], 'id');
    check(in_array('10', $ids, true) && in_array('18', $ids, true), 'list_entries returns ids as strings: ' . json_encode($ids));
    check(entry_tool($mcp, $token, 'get_entry', ['collection' => 'news', 'id' => '10'])['languages']['en']['title'] === 'Tenth', 'get_entry');
});

test('numeric ids: no admin page fails with digit-only ids anywhere in the site', function () {
    [$admin, , $app] = admin_setup();
    numeric_ids_site($app->root);
    (new Builder($app))->build();
    $queries = [[], ['collection' => 'news'], ['collection' => 'news', 'id' => '10'], ['collection' => 'people', 'id' => '7'],
        ['collection' => 'news', 'term' => 'topic:2026'], ['taxonomy' => 'topic', 'collection' => 'news'], ['page' => 'news/10'],
        ['collection' => '42', 'id' => '5'], ['taxonomy' => '9', 'collection' => '42'], ['page' => '2025'], ['id' => '2025']];
    $bad = [];
    foreach (array_keys((new ReflectionClassConstant(\Lou\Admin\AdminApp::class, 'ROUTES'))->getValue()) as $key) {
        [$method, $route] = explode(' ', $key, 2);
        if ($method !== 'GET' || in_array($route, ['login', 'logout'], true)) {
            continue;
        }
        foreach ($queries as $q) {
            try {
                if (($status = html_get($admin, $route, $q)->status) >= 500) {
                    $bad[] = "$route " . json_encode($q) . ": $status";
                }
            } catch (Throwable $e) {
                $bad[] = "$route " . json_encode($q) . ': ' . $e->getMessage();
            }
        }
    }
    check($bad === [], implode("\n", array_unique($bad)));
});
