<?php

declare(strict_types=1);

use Lou\Content\Workspace;
use Lou\Support\Fs;
use Lou\Support\JsonMerge;

function save_field(Lou\Admin\AdminApp $who, string $field, string $value, string $page = 'about', string $lang = 'hu'): void
{
    $r = $who->handle(admin_req('POST', 'save', ['page' => $page, 'lang' => $lang, 'field' => $field, 'type' => 'text', 'value' => $value]));
    check($r->status === 200, $r->body);
}

function staged_fields(Lou\App $app, string $page = 'about', string $lang = 'hu'): array
{
    return Fs::readJson(Workspace::staging($app)->siteDir() . "/content/pages/$page/$lang.json")['fields'];
}

test('json merge: different keys combine, the same key changed differently is a conflict, choices settle it', function () {
    $j = static fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE);
    $base = ['title' => 'A', 'fields' => ['hero' => ['title' => 'H', 'text' => 'T'], 'cards' => [['t' => '1'], ['t' => '2']], 'tags' => ['x']], 'empty' => new stdClass()];
    $theirs = $base; $theirs['fields']['hero']['title'] = 'H (theirs)'; $theirs['fields']['cards'][0]['t'] = '1 (theirs)'; $theirs['added'] = 'new';
    $mine = $base; $mine['fields']['hero']['text'] = 'T (mine)'; $mine['fields']['cards'][1]['t'] = '2 (mine)'; unset($mine['title']);

    $r = JsonMerge::merge($j($base), $j($theirs), $j($mine));
    check($r['conflicts'] === [], json_encode($r['conflicts']));
    $m = json_decode((string) $r['json'], true);
    check($m['fields']['hero'] === ['title' => 'H (theirs)', 'text' => 'T (mine)'], 'both hero changes');
    check($m['fields']['cards'] === [['t' => '1 (theirs)'], ['t' => '2 (mine)']], 'lists of the same length merge per item');
    check(!isset($m['title']) && $m['added'] === 'new', 'a removed key stays removed, an added one is added');
    contains((string) $r['json'], '"empty": {}', 'an empty object stays an object');
    check(str_ends_with((string) $r['json'], "}\n") && str_contains((string) $r['json'], "\n    \""), 'written like the editor writes JSON');

    // the same value changed on both sides
    $theirs2 = $base; $theirs2['fields']['hero']['title'] = 'Theirs'; $theirs2['fields']['hero']['text'] = 'T2';
    $mine2 = $base; $mine2['fields']['hero']['title'] = 'Mine';
    $r = JsonMerge::merge($j($base), $j($theirs2), $j($mine2));
    check($r['json'] === null && $r['conflicts'] === [['path' => 'fields.hero.title', 'base' => 'H', 'theirs' => 'Theirs', 'mine' => 'Mine']], json_encode($r));
    $m = json_decode((string) JsonMerge::merge($j($base), $j($theirs2), $j($mine2), ['fields.hero.title' => JsonMerge::MINE])['json'], true);
    check($m['fields']['hero'] === ['title' => 'Mine', 'text' => 'T2'], 'mine for the clash, their other change kept');
    $m = json_decode((string) JsonMerge::merge($j($base), $j($theirs2), $j($mine2), ['fields.hero.title' => JsonMerge::THEIRS])['json'], true);
    check($m['fields']['hero'] === ['title' => 'Theirs', 'text' => 'T2'], 'theirs');

    // a list that grew on one side and changed on the other is one value; the same change on both sides is no conflict
    $theirs3 = $base; $theirs3['fields']['tags'] = ['x', 'y'];
    $mine3 = $base; $mine3['fields']['tags'] = ['z'];
    check(JsonMerge::merge($j($base), $j($theirs3), $j($mine3))['conflicts'][0]['path'] === 'fields.tags', 'whole list');
    check(JsonMerge::merge($j($base), $j($theirs3), $j($theirs3))['conflicts'] === [], 'same change');
    check(JsonMerge::merge($j($base), '{oops', $j($mine3))['json'] === null, 'invalid JSON never merges');
});

test('merge: two people changing different texts of one page never see a conflict', function () {
    [$app, , $bence, $kliens] = workflow_setup();
    save_field($bence, 'hero.title', 'Bence címe');
    save_field($kliens, 'hero.text', 'Kliens szövege');
    $bence->handle(admin_req('POST', 'submit', ['summary' => 'cím']));
    // the client's draft takes bence's title as soon as it rebases, and keeps the own text
    $kliens->handle(admin_req('GET', 'pages', [], ['headers' => ['accept' => 'text/html']]));
    $draft = Workspace::draft($app, 'user:kliens');
    check($draft->conflicts() === [], 'no conflict: ' . json_encode($draft->conflicts()));
    $mine = Fs::readJson($draft->siteDir() . '/content/pages/about/hu.json')['fields']['hero'];
    check($mine === ['title' => 'Bence címe', 'text' => 'Kliens szövege'], json_encode($mine));
    $diff = $draft->diffs()['content/pages/about/hu.json'];
    check(preg_match('/^\+.*Kliens szövege/m', $diff) === 1 && preg_match('/^[+-].*Bence címe/m', $diff) === 0,
        'only the own change is the draft\'s change');
    $r = $kliens->handle(admin_req('POST', 'submit', ['summary' => 'szöveg'], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303, $r->body);
    check(staged_fields($app)['hero'] === ['title' => 'Bence címe', 'text' => 'Kliens szövege'], 'staging has both');

    // the same edit made by both: nothing left of the second one's, the draft disappears
    save_field($bence, 'hero.title', 'Közös');
    save_field($kliens, 'hero.title', 'Közös');
    $bence->handle(admin_req('POST', 'submit', ['summary' => 'x']));
    $kliens->handle(admin_req('GET', 'pages', [], ['headers' => ['accept' => 'text/html']]));
    check(!Workspace::draft($app, 'user:kliens')->exists(), 'identical change: nothing of the client\'s left');
});

test('merge: the same text changed by both asks per value; the rest of both sides stays whatever is chosen', function () {
    foreach (['field-theirs', 'field-mine', 'all-theirs', 'all-mine', 'force'] as $how) {
        [$app, , $bence, $kliens] = workflow_setup();
        save_field($bence, 'hero.title', 'Bence címe');
        save_field($bence, 'hero.text', 'Bence szövege');
        save_field($kliens, 'hero.title', 'Kliens címe');
        save_field($kliens, 'body', 'Kliens törzse');
        $bence->handle(admin_req('POST', 'submit', ['summary' => 'x']));

        $page = $kliens->handle(admin_req('POST', 'submit', ['summary' => 'mine'], ['headers' => ['accept' => 'text/html']]));
        check($page->status === 409, "$how: conflict screen");
        contains($page->body, 'Hero › title');
        contains($page->body, '<h2>Rólunk (Hungarian)</h2>');
        contains($page->body, 'Bence címe');
        contains($page->body, 'Kliens címe');
        contains($page->body, 'name="choice[content/pages/about/hu.json][fields.hero.title]" value="theirs"');
        check(!str_contains($page->body, 'Bence szövege'), "$how: values that don't clash aren't asked about");

        $post = ['summary' => 'mine'] + match ($how) {
            'field-theirs' => ['choice' => ['content/pages/about/hu.json' => ['fields.hero.title' => 'theirs']]],
            'field-mine'   => ['choice' => ['content/pages/about/hu.json' => ['fields.hero.title' => 'mine']]],
            'all-theirs'   => ['all' => 'theirs'],
            'all-mine'     => ['all' => 'mine'],
            'force'        => ['force' => '1'],
        };
        $r = $kliens->handle(admin_req('POST', 'submit', $post, ['headers' => ['accept' => 'text/html']]));
        check($r->status === 303, "$how: " . strip_tags($r->body));
        $f = staged_fields($app);
        $title = str_ends_with($how, 'theirs') ? 'Bence címe' : 'Kliens címe';
        check($f['hero'] === ['title' => $title, 'text' => 'Bence szövege'] && $f['body'] === 'Kliens törzse', "$how: " . json_encode($f, JSON_UNESCAPED_UNICODE));
    }
});

test('merge: a file both changed that isn\'t JSON asks about the whole file', function () {
    [$app, , $bence, $kliens] = workflow_setup();
    foreach (['bence' => $bence, 'kliens' => $kliens] as $name => $who) {
        $d = Workspace::draft($app, "user:$name");
        $d->open();
        Fs::write($d->siteDir() . '/assets/css/site.css', "/* $name */\n" . file_get_contents($d->siteDir() . '/assets/css/site.css'));
        $d->touch();
    }
    $bence->handle(admin_req('POST', 'submit', ['summary' => 'x']));
    $page = $kliens->handle(admin_req('POST', 'submit', ['summary' => 'y'], ['headers' => ['accept' => 'text/html']]));
    check($page->status === 409, 'conflict');
    contains($page->body, 'name="choice[assets/css/site.css]" value="mine"');
    $r = $kliens->handle(admin_req('POST', 'submit', ['summary' => 'y', 'choice' => ['assets/css/site.css' => 'mine']], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303, strip_tags($r->body));
    contains((string) file_get_contents(Workspace::staging($app)->siteDir() . '/assets/css/site.css'), '/* kliens */');

    // keeping theirs of the only change leaves nothing to submit
    $d = Workspace::draft($app, 'user:bence');
    $d->open();
    Fs::write($d->siteDir() . '/assets/css/site.css', "/* again */\n");
    $d->touch();
    $k = Workspace::draft($app, 'user:kliens');
    $k->open();
    Fs::write($k->siteDir() . '/assets/css/site.css', "/* client again */\n");
    $k->touch();
    $bence->handle(admin_req('POST', 'submit', ['summary' => 'x']));
    $r = $kliens->handle(admin_req('POST', 'submit', ['summary' => 'y', 'all' => 'theirs'], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303 && !$k->exists(), 'nothing left');
});

test('merge: assistants see the clashing values and settle them with keep', function () {
    [$mcp, $token, $app, $db] = bridge_setup();
    $bence = editor_admin($app, $db);
    $file = 'content/pages/about/hu.json';
    $data = json_decode(call_tool($mcp, $token, 'read_site_file', ['path' => $file])['content'][0]['text'], true);
    $data['fields']['hero']['title'] = 'Assistant title';
    $data['fields']['body'] = '<p>Assistant body</p>';
    call_tool($mcp, $token, 'write_site_file', ['path' => $file, 'content' => json_encode($data, JSON_UNESCAPED_UNICODE)]);
    save_field($bence, 'hero.title', 'Bence címe');
    save_field($bence, 'hero.text', 'Bence szövege');
    $bence->handle(admin_req('POST', 'submit', ['summary' => 'x']));

    $res = call_tool($mcp, $token, 'submit_for_review', ['summary' => 'mine']);
    check(!empty($res['isError']), 'refused');
    $text = $res['content'][0]['text'];
    contains($text, 'content/pages/about/hu.json fields.hero.title: theirs "Bence címe", yours "Assistant title"');
    check(!str_contains($text, 'Bence szövege'), 'only clashes listed');
    $res = call_tool($mcp, $token, 'submit_for_review', ['summary' => 'mine', 'keep' => 'mine']);
    check(empty($res['isError']), json_encode($res));
    $f = staged_fields($app);
    check($f['hero'] === ['title' => 'Assistant title', 'text' => 'Bence szövege'] && $f['body'] === '<p>Assistant body</p>', json_encode($f, JSON_UNESCAPED_UNICODE));
});
