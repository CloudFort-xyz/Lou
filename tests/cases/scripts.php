<?php

declare(strict_types=1);

use Lou\Admin\Scripts;

test('admin scripts: every page gets admin.js, and only pages that use them get the media, field and editor scripts', function () {
    check(Scripts::for('<p>nothing</p>') === [], 'plain page');
    check(Scripts::for('<button data-media-pick="image">') === ['admin-media.js'], 'picker');
    check(Scripts::for('<textarea data-rich="1"></textarea><div class="list-field">') === ['rich.js', 'admin-fields.js'], 'rich text needs the shared editor first');
    check(Scripts::for('<div class="list-field">') === ['admin-fields.js'], 'fields without rich text');
    check(Scripts::for('<div class="editor" data-page="home">') === ['rich.js', 'admin-media.js', 'admin-editor.js'], 'the editor needs the text editor and the media script first');
    foreach (array_keys(Scripts::OPTIONAL) as $js) {
        check(is_file(dirname(__DIR__, 2) . "/stubs/_lou/$js"), "$js exists");
    }

    [$admin] = admin_setup();
    $page = fn (string $route, array $query = []): string => $admin->handle(admin_req('GET', $route, [], ['query' => $query, 'headers' => ['accept' => 'text/html']]))->body;
    $dash = $page('dashboard');
    contains($dash, '/admin.js" defer></script>');
    check(!str_contains($dash, 'admin-media.js') && !str_contains($dash, 'admin-editor.js'), 'the dashboard loads only admin.js');
    contains($page('media'), '/admin-media.js" defer></script>');
    $edit = $page('edit', ['page' => 'home']);
    check(strpos($edit, '/admin.js"') < strpos($edit, '/admin-media.js"') && strpos($edit, '/admin-media.js"') < strpos($edit, '/admin-editor.js"'), 'the editor page loads admin.js, then media, then the editor');
});
