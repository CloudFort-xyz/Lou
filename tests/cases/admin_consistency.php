<?php

declare(strict_types=1);

use Lou\Admin\FileDrop;

// One look for the same thing across the admin (UI audit, part B).

test('file pickers: one drop box that takes a dropped file and still works as a plain file input', function () {
    $html = FileDrop::html('Backup <b>file</b>', 'Drop it', 'Choose file', ['name' => 'backup', 'accept' => '.zip"x', 'required' => true, 'multiple' => false]);
    contains($html, '<label class="media-drop file-drop" data-file-drop>', 'the whole box is the label, so a click opens the file dialog');
    contains($html, '<strong>Backup <b>file</b></strong>', 'label is HTML from $t');
    contains($html, '<input class="visually-hidden" type="file" name="backup" accept=".zip&quot;x" required>', 'attributes escaped, false ones left out');
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.js');
    contains($js, "document.querySelectorAll('[data-file-drop]')");

    // every file picker outside the image fields and the Media page's own upload box uses it
    $root = dirname(__DIR__, 2);
    foreach ([...glob("$root/src/Admin/views/*.php"), ...glob("$root/plugins/*/views/*.php")] as $f) {
        if (in_array(basename($f), ['_field.php', 'media.php', 'edit.php', 'site-details.php'], true)) continue;
        check(!str_contains((string) file_get_contents($f), 'type="file"'), basename($f) . ': a bare file input');
    }

    [$admin] = admin_setup();
    $page = $admin->handle(admin_req('GET', 'backup-restore', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($page, 'data-file-drop><svg class="media-drop-icon"');
    contains($page, 'type="file" name="backup" accept=".zip" required>');
});

test('empty lists show the same empty card, and a page header keeps one main action', function () {
    [$admin] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    foreach (['backups' => 'No backups yet.', 'history' => 'No history yet.', 'redirects' => 'No redirects yet.', 'share-links' => 'None. Create one'] as $route => $text) {
        $page = $admin->handle(admin_req('GET', $route, [], $html))->body;
        contains($page, '<div class="empty"><p class="muted">' . $text, "$route: empty card");
    }
    $review = $admin->handle(admin_req('GET', 'review', [], $html))->body;
    contains($review, '<section class="empty review-empty">');
    $redirects = $admin->handle(admin_req('GET', 'redirects', [], $html))->body;
    contains($redirects, '<div class="page-actions">' . "\n" . '    <a class="btn" href="/_lou/admin.php?r=redirects-import">Import</a>', 'secondary actions sit on the right');
});

test('admin styles: one intro style, one form width, full-width cards, small folds inside cards', function () {
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.css');
    contains($css, '.lead{max-width:75ch;color:var(--muted)}');
    contains($css, '.stack{display:grid;gap:.75rem;max-width:52rem}');
    check(!str_contains($css, 'max-width:44rem;box-shadow'), 'cards are not capped');
    contains($css, '.widget .fold:not(.fold-card):not(.fold-panel)>summary{display:inline-flex');
    contains($css, '.widget .table{border:0;box-shadow:none}');
    check(!preg_match('/\.flow\{[^}]*max-width/', $css), 'Review steps are full width');

    [$admin] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $profile = $admin->handle(admin_req('GET', 'profile', [], $html))->body;
    contains($profile, '<button class="btn btn-primary" type="submit">Change password</button>', 'a form\'s main button is filled');
    $code = $admin->handle(admin_req('GET', 'code', [], $html))->body;
    contains($code, '<details class="fold fold-small before-paste"><summary>Before you paste</summary>', 'one notice, the rest folded');
    check(substr_count($code, '<div class="alert">') === 1, 'Custom code opens with one notice');
    $security = $admin->handle(admin_req('GET', 'security', [], $html))->body;
    contains($security, '<fieldset class="stack plain perm-feature">');
});

test('phones: the editor panel is a slim bar with a ☰ sheet; the top bar shows only the L icon', function () {
    [$admin] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $edit = $admin->handle(admin_req('GET', 'edit', [], ['query' => ['page' => 'home', 'lang' => 'hu']] + $html))->body;
    contains($edit, '<a class="bar-only bar-back" href="/_lou/admin.php?r=pages" aria-label="Pages"');
    contains($edit, '<span class="bar-only langs">');
    contains($edit, 'id="panel-toggle" aria-expanded="false" aria-label="Page options"');
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.css');
    contains($css, '.editor>.panel>:not(.draft-bar):not(.text-box){display:none}', 'only the bar shows until ☰ is pressed');
    contains($css, '.editor>.panel>.text-box:not([hidden]){display:block;position:fixed;left:0;right:0;bottom:0', 'the text box slides up from the bottom');
    contains($css, '.topbar-brand .brand-word{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}', 'the word stays for screen readers');
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin-editor.js');
    contains($js, "panel.classList.toggle('sheet-open')");
});

test('Users and AI assistants are two pages of one menu section, without a second navigation; hints sit under their fields', function () {
    [$admin] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $users = $admin->handle(admin_req('GET', 'users', [], $html))->body;
    $assistants = $admin->handle(admin_req('GET', 'assistants', [], $html))->body;
    check(!str_contains($users . $assistants, '<nav class="tabs"'), 'no People / AI assistants pills');
    contains($assistants, '<h1>AI assistants</h1>');
    contains($users, '<h1>Users</h1>');
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.css');
    contains($css, '.stack>:is(label,.cols,.field-row,.input-prefix)+p.muted{font-size:13px');
});
