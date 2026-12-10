<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\ArraySession;
use Lou\Admin\Users;
use Lou\App;
use Lou\Db\Database;

function add_submission(Database $db, string $form = 'contact', string $name = 'Ann'): int
{
    $db->run("INSERT INTO submissions (form, lang, data, status, created_at) VALUES (?, 'en', ?, 'ok', '2026-01-01T00:00:00Z')",
        [$form, json_encode(['name' => $name, 'email' => 'ann@example.com'])]);
    return (int) $db->pdo->lastInsertId();
}

function is_read(Database $db, int $id): bool
{
    return $db->run('SELECT read_at FROM submissions WHERE id = ?', [$id])->fetchColumn() !== null;
}

test('submissions: older databases get read state, and their submissions start out read', function () {
    $file = (new App(install()))->databaseFile();
    $db = new Database($file);
    $old = add_submission($db);
    // turn it back into a version 2 database, as installs before read state have it
    $db->pdo->exec('DROP INDEX submissions_unread; ALTER TABLE submissions DROP COLUMN read_at; ALTER TABLE submissions DROP COLUMN read_by; PRAGMA user_version = 2');
    unset($db);
    $db = new Database($file);
    check((int) $db->pdo->query('PRAGMA user_version')->fetchColumn() === 4, 'migrated to the latest version');
    check(is_read($db, $old), 'existing submissions count as read: no surprise badge after an update');
    check(!is_read($db, add_submission($db)), 'new submissions are unread');
});

test('submissions: unread badge in the menu, opening one marks it read, and it can be marked unread again', function () {
    [$admin, , , $db] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $a = add_submission($db);
    add_submission($db, 'contact', 'Bob');
    $page = $admin->handle(admin_req('GET', 'dashboard', [], $html))->body;
    contains($page, '<span class="count" title="2 unread">2</span>', 'badge on Forms');
    check(preg_match('~r=submissions"[^>]*>.*?Forms.*?<span class="count"~s', $page) === 1, 'the menu item is called Forms');
    contains($admin->handle(admin_req('GET', 'submissions', [], $html))->body, '<h1>Forms</h1>', 'the page is called Forms');
    contains($admin->handle(admin_req('GET', 'submissions', [], $html))->body, 'class="unread"', 'unread rows stand out');

    $detail = $admin->handle(admin_req('GET', 'submission', [], ['query' => ['id' => $a]] + $html))->body;
    check(is_read($db, $a), 'opening it marks it read');
    contains($detail, '<span class="count" title="1 unread">1</span>', 'the badge goes down on the same page');
    check($db->run('SELECT read_by FROM submissions WHERE id = ?', [$a])->fetchColumn() === 'bence', 'who read it is kept');

    $r = $admin->handle(admin_req('POST', 'submission-read', ['id' => (string) $a, 'read' => '0', 'back' => 'submissions&form=contact&unread=1']));
    check(!is_read($db, $a), 'marked unread');
    check($r->status === 303 && str_ends_with((string) $r->headers['Location'], '?r=submissions&form=contact&unread=1'), 'back to the filtered list');
    $admin->handle(admin_req('POST', 'submission-read', ['id' => (string) $a, 'read' => '1']));
    check(is_read($db, $a), 'marked read');

    $r = $admin->handle(admin_req('POST', 'submission-read', ['id' => (string) $a, 'read' => '0', 'back' => 'https://evil.example/']));
    check(str_ends_with((string) $r->headers['Location'], '?r=submissions'), 'back never leaves the list');

    $admin->handle(admin_req('POST', 'delete-submission', ['id' => (string) $a]));
    check(!str_contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, 'title="2 unread"'), 'deleted ones do not count');
});

test('submissions: mark all as read, for one form or all of them; editors can, contributors cannot', function () {
    [$editor, , , $db] = admin_setup('editor');
    $html = ['headers' => ['accept' => 'text/html']];
    $c = add_submission($db, 'contact');
    $n = add_submission($db, 'newsletter');
    contains($editor->handle(admin_req('GET', 'submissions', [], $html))->body, 'Mark all as read');
    $editor->handle(admin_req('POST', 'submissions-read-all', ['form' => 'newsletter']));
    check(is_read($db, $n) && !is_read($db, $c), 'only the filtered form');
    $editor->handle(admin_req('POST', 'submissions-read-all', ['form' => '']));
    check(is_read($db, $c), 'all of them');
    $list = $editor->handle(admin_req('GET', 'submissions', [], $html))->body;
    check(!str_contains($list, 'Mark all as read') && !str_contains($list, 'class="count"'), 'no button and no badge when everything is read');

    [, , $app] = admin_setup();
    (new Users($app->varDir . '/users.json'))->add('anna', 'anna jelszava 12', 'contributor');
    $db2 = new Database($app->databaseFile());
    $contributor = new AdminApp($app, $db2, new ArraySession(['user' => 'anna', 'role' => 'contributor', 'sv' => (new Users($app->varDir . '/users.json'))->sessionVersion('anna'),
        'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
    $x = add_submission($db2);
    check($contributor->handle(admin_req('POST', 'submissions-read-all'))->status === 403, 'contributors cannot');
    check(!str_contains($contributor->handle(admin_req('GET', 'dashboard', [], $html))->body, 'unread'), 'and see no badge');
    check(!is_read($db2, $x), 'still unread');
});
