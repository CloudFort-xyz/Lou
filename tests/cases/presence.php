<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\ArraySession;
use Lou\Admin\Users;
use Lou\Content\Presence;
use Lou\Content\Workspace;

/** An admin app for $user at time $now (presence pings expire with time). */
function presence_admin(Lou\App $app, Lou\Db\Database $db, string $user, int $now, ?ArraySession &$session = null): AdminApp
{
    $users = new Users($app->varDir . '/users.json');
    $session = new ArraySession(['user' => $user, 'role' => $users->role($user), 'sv' => $users->sessionVersion($user), 'started' => $now - 60, 'seen' => $now - 60, 'csrf' => 'tok']);
    return new AdminApp($app, $db, $session, $now);
}

test('presence: pages a file belongs to, pings that expire, and "left" only from the tab that pinged last', function () {
    check(Presence::pageOf('content/pages/about/en.json') === 'about', 'page');
    check(Presence::pageOf('content/entries/jobs/packer/shared.json') === 'jobs/packer', 'entry');
    check(Presence::pageOf('content/strings/en.json') === null && Presence::pageOf('templates/page.php') === null
        && Presence::pageOf('content/site/en.json') === null, 'shared files belong to no page');

    $app = new Lou\App(install());
    $t = 1_800_000_000;
    (new Presence($app, $t))->here('user:anna', 'about', 'en', 'aaaaaaaaaaaaaaaa');
    (new Presence($app, $t + 10))->here('llm:Claude', 'news~2', 'hu', 'bbbbbbbbbbbbbbbb');
    $now = (new Presence($app, $t + 20))->editing('user:bence');
    check(array_keys($now) === ['about', 'news'] || array_keys($now) === ['news', 'about'], 'page numbers are stripped: ' . json_encode($now));
    check((new Presence($app, $t + 20))->editing('user:anna') === ['news' => [['owner' => 'llm:Claude', 'lang' => 'hu', 'at' => $t + 10]]], 'not yourself');

    (new Presence($app, $t + 30))->leave('user:anna', 'cccccccccccccccc');
    check(isset((new Presence($app, $t + 30))->editing('x')['about']), 'a late "left" from another (older) tab changes nothing');
    (new Presence($app, $t + 30))->leave('user:anna', 'aaaaaaaaaaaaaaaa');
    check(!isset((new Presence($app, $t + 30))->editing('x')['about']), 'left');

    check(isset((new Presence($app, $t + 10 + Presence::TTL))->editing('x')['news']), 'still counts within the TTL');
    check((new Presence($app, $t + 11 + Presence::TTL))->editing('x') === [], 'expired');
    check(glob($app->varDir . '/presence/*.json') === [], 'expired pings are deleted when read');
});

test('presence: the editor, entry lists and Pages show who else is on a page or has unsubmitted changes there; nothing is locked', function () {
    [$app, $db] = workflow_setup();
    editor_admin($app, $db, 'kliens', 'editor');
    $t = time();
    $html = ['headers' => ['accept' => 'text/html']];

    $bence = presence_admin($app, $db, 'bence', $t);
    $mine = $bence->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'about', 'lang' => 'hu']]))->body;
    contains($mine, 'data-presence');
    check(str_contains($mine, 'class="presence" data-presence') && str_contains($mine, ' hidden>'), 'nobody else: the notice is there but hidden');
    preg_match('/data-tab="([a-f0-9]{16})"/', $mine, $tab);
    check(isset($tab[1]), 'the editor gets a tab id');

    // the client opens the same page in English: told, and can still edit
    $kliens = presence_admin($app, $db, 'kliens', $t + 5);
    $page = $kliens->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'about', 'lang' => 'en']]))->body;
    contains($page, 'bence is editing the HU version of this page now.');
    contains($page, 'If you both change the same text, whoever submits second chooses');
    save_title($kliens, 'Client title', 'about', 'en');

    // bence's ping answers with the client's presence and changes
    $r = presence_admin($app, $db, 'bence', $t + 30, $session)->handle(admin_req('POST', 'presence', ['page' => 'about', 'lang' => 'hu', 'tab' => $tab[1]]));
    $res = json_decode($r->body, true);
    check($r->status === 200 && $res['lines'] === ['kliens is editing the EN version of this page now, and has changes here that aren’t submitted yet.'], $r->body);
    check($session->get('seen') === $t + 30 - 60, 'a ping does not count as activity, so an idle session still ends');

    // Pages and the dashboard list: a marker on the page, none elsewhere
    $pages = presence_admin($app, $db, 'bence', $t + 40)->handle(admin_req('GET', 'pages', [], $html))->body;
    contains($pages, 'Also on it: kliens');
    check(substr_count($pages, 'badge-busy') === 1, 'one page marked');

    // the client closes the tab: the unsubmitted change is still mentioned, without "editing now"
    $later = presence_admin($app, $db, 'bence', $t + 5 + Presence::TTL + 1);
    $page = $later->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'about', 'lang' => 'hu']]))->body;
    contains($page, 'kliens has changes on this page that aren’t submitted yet.');
    check(!str_contains($page, 'kliens is editing'), 'no longer editing');

    // after submitting, nothing is left to mention
    $kliens->handle(admin_req('POST', 'submit', ['summary' => 'x']));
    $page = presence_admin($app, $db, 'bence', $t + 5 + Presence::TTL + 2)->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'about', 'lang' => 'hu']]))->body;
    check(!str_contains($page, 'kliens'), 'submitted: nothing to say');
    preg_match('/data-tab="([a-f0-9]{16})"/', $page, $tab); // each opened editor is a new tab

    // bad input
    $bad = presence_admin($app, $db, 'bence', $t + 50)->handle(admin_req('POST', 'presence', ['page' => 'about', 'lang' => 'hu', 'tab' => 'x']));
    check($bad->status === 400, 'tab id required');
    $left = presence_admin($app, $db, 'bence', $t + 50)->handle(admin_req('POST', 'presence', ['leave' => '1', 'tab' => $tab[1]]));
    check($left->status === 200 && (new Presence($app, $t + 50))->editing('x') === [], 'left');
});

test('presence: the entry form says who else is on the entry, and the entry list marks it', function () {
    [$bence, $app] = entry_admin();
    $entry = basename((string) (glob($app->siteDir . '/content/entries/news/*', GLOB_ONLYDIR)[0] ?? ''));
    check($entry !== '', 'an entry');
    (new Presence($app, time()))->here('user:anna', "news/$entry", 'en', 'aaaaaaaaaaaaaaaa');
    contains(html_get($bence, 'entry', ['collection' => 'news', 'id' => $entry, 'lang' => 'en'])->body, 'anna is editing this page now.');
    contains(html_get($bence, 'entries', ['collection' => 'news'])->body, 'Also on it: anna');
});

test('presence: assistants get a heads-up when they touch a page someone else works on, and describe_site lists those pages', function () {
    [$mcp, $token, $app, $db] = bridge_setup();
    $bence = editor_admin($app, $db);
    save_title($bence, 'Bence címe');
    $file = 'content/pages/about/hu.json';
    $read = call_tool($mcp, $token, 'read_site_file', ['path' => $file])['content'][0]['text'];
    check(!str_contains($read, 'Heads-up'), 'a file read stays exactly the file');
    $res = call_tool($mcp, $token, 'write_site_file', ['path' => $file, 'content' => $read]);
    contains($res['content'][0]['text'], "Heads-up: bence has changes to this page in their draft that aren't submitted yet.");
    $contact = json_decode(call_tool($mcp, $token, 'read_site_file', ['path' => 'content/pages/contact/hu.json'])['content'][0]['text'], true);
    $contact['title'] .= ' (assistant)';
    $res = call_tool($mcp, $token, 'write_site_file', ['path' => 'content/pages/contact/hu.json', 'content' => json_encode($contact, JSON_UNESCAPED_UNICODE)]);
    check(!str_contains($res['content'][0]['text'], 'Heads-up'), 'other pages: no note');
    $info = json_decode(call_tool($mcp, $token, 'describe_site')['content'][0]['text'], true);
    check(($info['others_working_on']['about'][0] ?? null) === ['who' => 'bence', 'editing_now' => false, 'unsubmitted_files' => 1], json_encode($info['others_working_on']));
    check(!isset($info['others_working_on']['contact']), 'its own draft is not "others"');
    // and people see the assistant's draft
    $page = $bence->handle(admin_req('GET', 'edit', [], ['headers' => ['accept' => 'text/html'], 'query' => ['page' => 'contact', 'lang' => 'hu']]))->body;
    contains($page, 'Claude test (assistant) has changes on this page that aren’t submitted yet.');
});
