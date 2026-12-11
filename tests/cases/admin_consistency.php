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
