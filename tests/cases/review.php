<?php

declare(strict_types=1);

use Lou\App;
use Lou\Content\ChangeList;
use Lou\Admin\Previews;
use Lou\Content\Workspace;
use Lou\Setup\ThemeLibrary;
use Lou\Support\Diff;
use Lou\Support\Fs;

/** Change files in a user's draft directly. $changes: path => fn(old contents): new contents (null = delete). */
function draft_edit(App $app, string $owner, array $changes): Workspace
{
    $w = Workspace::draft($app, $owner);
    $w->open();
    foreach ($changes as $path => $fn) {
        $f = $w->siteDir() . "/$path";
        $new = $fn(is_file($f) ? (string) file_get_contents($f) : '');
        $new === null ? unlink($f) : Fs::write($f, $new);
    }
    $w->touch();
    return $w;
}

function json_edit(callable $fn): callable
{
    return fn (string $s) => json_encode($fn(json_decode($s, true)), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}

test('diff: word diff keeps whitespace and round-trips', function () {
    $old = 'Fókuszban az ügyfélelégedettség, a hatékonyság és a minőség.';
    $new = 'Fókuszban az ügyfél elégedettség, a hatékonyság és a minőség.';
    $runs = Diff::words($old, $new);
    check($runs === [[' ', 'Fókuszban az '], ['-', 'ügyfélelégedettség, '], ['+', 'ügyfél elégedettség, '], [' ', 'a hatékonyság és a minőség.']], json_encode($runs, JSON_UNESCAPED_UNICODE));
    $join = fn (string $skip) => implode('', array_map(fn ($r) => $r[0] === $skip ? '' : $r[1], $runs));
    check($join('+') === $old && $join('-') === $new, 'joining gives both texts back');
    check(Diff::words('', 'új') === [['+', 'új']] && Diff::words('a b', 'a b') === [[' ', 'a b']], 'edge cases');
});

test('review: changes are described in plain words, with field changes and a short word diff', function () {
    $long = str_repeat('Több mint húsz éve dolgozunk. ', 12);
    $item = ChangeList::item('content/pages/about/hu.json', 'changed',
        json_encode(['slug' => 'rolunk', 'title' => 'Rólunk', 'fields' => ['body' => "<p>{$long}Fókuszban az ügyfélelégedettség.</p>", 'team' => [['name' => 'Kása MSc/MBA']]]]),
        json_encode(['slug' => 'cegunkrol', 'title' => 'Cégünkről', 'fields' => ['body' => "<p>{$long}Fókuszban az ügyfél elégedettség.</p>", 'team' => [['name' => 'Kása MSc MBA']]]]));
    check($item['group'] === 'pages' && $item['label'] === 'Cégünkről (Hungarian)' && $item['page'] === ['id' => 'about', 'lang' => 'hu'], json_encode($item, JSON_UNESCAPED_UNICODE));
    $names = array_column($item['fields'], 'name');
    check($names === ['Web address', 'Title', 'Body', 'Team › item 1 › name'], implode(' | ', $names));
    $body = $item['fields'][2]['diff'];
    check($body[0][0] === ' ' && str_starts_with($body[0][1], '…') && mb_strlen($body[0][1]) < 80, 'long unchanged start is cut: ' . $body[0][1]);
    check(in_array(['-', 'ügyfélelégedettség.'], $body, true) && in_array(['+', 'ügyfél elégedettség.'], $body, true), json_encode($body, JSON_UNESCAPED_UNICODE));
    check(!str_contains(json_encode($item['fields']), '<p>'), 'tags are stripped');

    $markup = ChangeList::item('content/pages/about/en.json', 'changed', '{"fields":{"body":"<p>Hi</p>"}}', "{\n  \"fields\": {\"body\": \"<p>Hi</p>\"}\n}");
    check($markup['fields'] === [], 'reformatting alone is no change');

    $css = ChangeList::item('assets/css/site.css', 'changed', "a{}\n", "a{}\nb{}\n", "@@ -1 +1 @@\n a{}\n+b{}\n");
    check($css['group'] === 'design' && $css['label'] === 'Stylesheet: site.css' && $css['lines'] === [1, 0], json_encode($css));
    $tpl = ChangeList::item('templates/new.php', 'added', null, "<p>a</p>\n<p>b</p>\n", "@@ -1 +1 @@\n+<p>a</p>\n+<p>b</p>\n");
    check($tpl['lines'] === [2, 0], 'a new template counts its lines: ' . json_encode($tpl));
    $page = ChangeList::item('content/pages/x/en.json', 'added', null, '{"title":"X"}', "@@ -1 +1 @@\n+{\"title\":\"X\"}\n");
    check($page['lines'] === null, 'a new page is not shown as raw JSON lines');
    $many = array_combine(array_map(fn ($i) => "f$i", range(1, 10)), range(1, 10));
    $ten = ChangeList::item('content/strings/en.json', 'changed', '{}', json_encode($many));
    check(count($ten['fields']) === 8 && $ten['more'] === 2 && array_column($ten['rest'], 'name') === ['F9', 'F10'], json_encode($ten));
    foreach (['templates/layout.php' => 'Template: layout (every page)', 'templates/partials/footer.php' => 'Template part: footer',
              'content/strings/en.json' => 'Buttons, labels and messages (English)', 'menu.json' => 'Menu', 'assets/img/logo.svg' => 'Image: logo.svg'] as $path => $label) {
        check(ChangeList::label($path) === $label, "$path: " . ChangeList::label($path));
    }
    check(ChangeList::group('assets/img/logo.svg') === 'images' && ChangeList::group('config.php') === 'menu', 'groups');
});

test('review: submitting builds the staging preview; Review shows plain changes, Edit and Undo, diffs under Technical details', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    draft_edit($app, 'user:bence', [
        'content/pages/about/en.json' => json_edit(function ($d) { $d['title'] = 'Who we are'; return $d; }),
        'assets/css/site.css'         => fn ($s) => $s . "body{background:#fdf6e3}\n",
    ]);
    $page = $admin->handle(admin_req('GET', 'review', [], $html))->body;
    contains($page, '2 changes only you can see');
    contains($page, 'Who we are (English)');
    contains($page, '<del>About us</del> → <ins>Who we are</ins>', 'old → new for a short value');
    contains($page, '?r=edit&amp;page=about&amp;lang=en', 'Edit opens the page in the editor');
    check(substr_count($page, '?r=edit&amp;') === 1, 'no Edit link for the stylesheet');
    contains($page, '<summary>Technical details</summary>');
    contains($page, '<details class="fold fold-small change-diff">', 'the stylesheet change unfolds to its line diff');
    contains($page, '1 line added</summary>');
    contains($page, '<span class="add">+body{background:#fdf6e3}</span>', 'the diff shows the added line');
    contains($page, 'data-fold-all="#draft-changes"', 'Expand all');

    $r = $admin->handle(admin_req('POST', 'submit', ['summary' => 'Warmer'], $html));
    check($r->status === 303, 'submit redirects');
    $s = Workspace::staging($app);
    $preview = $s->lastPreview();
    check($preview !== null && (int) $preview['rev'] === (int) $s->meta()['rev'], 'the preview was built on submit and is current');
    check(is_file($app->outputDir() . parse_url($preview['url'], PHP_URL_PATH) . 'en/about-us/index.html'), 'preview files exist');
    $page = $admin->handle(admin_req('GET', 'review', [], $html))->body;
    contains($page, 'Submitted 2 changes to staging. The preview is ready.');
    contains($page, 'Open preview');
    contains($page, '2 changes waiting for review');
    contains($page, 'Publish 2 changes');
    contains($page, 'by bence');
    contains($page, 'r=staging-revert');
    contains($page, '<code>assets/css/site.css</code>', 'paths only in the technical details');
});

test('review: Undo takes one change off staging; undoing the last one closes staging', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    draft_edit($app, 'user:bence', [
        'content/pages/about/en.json' => json_edit(function ($d) { $d['title'] = 'Who we are'; return $d; }),
        'assets/css/site.css'         => fn ($s) => $s . "body{background:#fdf6e3}\n",
    ]);
    $admin->handle(admin_req('POST', 'submit', ['summary' => 'two things']));
    $rev = Workspace::staging($app)->meta()['rev'];

    $r = $admin->handle(admin_req('POST', 'staging-revert', ['files' => ['assets/css/site.css']], $html));
    check($r->status === 303, 'redirects to Review');
    $s = Workspace::staging($app);
    check($s->changedFiles() === ['content/pages/about/en.json'], 'only the page is left: ' . implode(',', $s->changedFiles()));
    check($s->lastPreview()['rev'] === $s->meta()['rev'] && $s->meta()['rev'] > $rev, 'preview rebuilt for what is left');
    check(!str_contains((string) file_get_contents($app->siteDir . '/assets/css/site.css'), 'fdf6e3'), 'live untouched');
    contains($admin->handle(admin_req('GET', 'review', [], $html))->body, 'Took 1 change off staging.');

    check($admin->handle(admin_req('POST', 'staging-revert', ['files' => ['menu.json']]))->status === 422, 'only staged files');
    $admin->handle(admin_req('POST', 'staging-revert', ['files' => ['content/pages/about/en.json']], $html));
    check(!Workspace::staging($app)->exists(), 'staging closed when nothing is left');

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('POST', 'staging-revert', ['files' => ['x']]))->status !== 403, 'editors may undo staged changes');
});

test('review: a design zip goes straight to staging with a preview, unless the draft holds other edits', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $zip = client_zip($app->siteDir, ['assets/css/site.css' => "body{color:#c9a227}\n"]);
    $upload = fn () => $admin->handle(admin_req('POST', 'design-upload', ['review' => '1'], $html,
        ['site' => ['tmp_name' => $zip, 'error' => UPLOAD_ERR_OK, 'name' => '../acme-main.zip']]));

    $r = $upload();
    check($r->status === 303 && str_ends_with($r->headers['Location'], '?r=review'), 'redirects to Review: ' . strip_tags($r->body));
    $s = Workspace::staging($app);
    check($s->changedFiles() === ['assets/css/site.css'] && !Workspace::draft($app, 'user:bence')->exists(), 'on staging, draft empty');
    check($s->meta()['submissions'][0]['summary'] === 'Site design from acme-main.zip', $s->meta()['submissions'][0]['summary']);
    check($s->lastPreview() !== null, 'preview built');
    contains($admin->handle(admin_req('GET', 'review', [], $html))->body, 'The new design from acme-main.zip is on staging (1 change). Check the preview, then publish.');

    // with other edits in the draft, the import waits there
    $admin->handle(admin_req('POST', 'reject'));
    draft_edit($app, 'user:bence', ['content/pages/about/en.json' => json_edit(function ($d) { $d['title'] = 'X'; return $d; })]);
    $r = $upload();
    check($r->status === 200, 'result page');
    contains($r->body, 'Your draft already had other changes');
    check(!Workspace::staging($app)->exists(), 'nothing staged');
    check(count(Workspace::draft($app, 'user:bence')->changedFiles()) === 2, 'both in the draft');

    // unchecked: draft only (the old behaviour)
    Workspace::draft($app, 'user:bence')->discard();
    $r = $admin->handle(admin_req('POST', 'design-upload', [], $html, ['site' => ['tmp_name' => $zip, 'error' => UPLOAD_ERR_OK, 'name' => 'z.zip']]));
    contains($r->body, 'Submit it under Review when you are ready.');
    check(!Workspace::staging($app)->exists(), 'not submitted');
});

test('theme: the design zip upload lives on the Theme page, not on Updates', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $get = fn (string $r) => $admin->handle(admin_req('GET', $r, [], $html));
    $updates = $get('updates')->body;
    check(!str_contains($updates, 'r=design-upload'), 'no design upload on Updates');
    contains($updates, 'look is changed under Theme.</a>');
    $page = $get('theme')->body;
    contains($page, 'action="/_lou/admin.php?r=design-upload"');
    contains($page, 'No theme has been uploaded here yet.');
    contains($page, '?r=theme" aria-current="page"><span>Themes</span>');
    check(!str_contains($page, 'waiting for review'), 'nothing waiting');

    $zip = client_zip($app->siteDir, ['assets/css/site.css' => "body{color:#c9a227}\n"]);
    $r = $admin->handle(admin_req('POST', 'design-upload', [], $html, ['site' => ['tmp_name' => $zip, 'error' => UPLOAD_ERR_OK, 'name' => 'acme-main.zip']]));
    contains($r->body, '?r=theme#upload');
    $page = $get('theme')->body;
    contains($page, 'Last theme upload: <strong>acme-main.zip</strong>');
    contains($page, 'Your draft has theme changes that are not submitted yet (1 file).');
    $admin->handle(admin_req('POST', 'submit', ['summary' => 'theme'], $html));
    contains($get('theme')->body, 'Theme changes are waiting for review on staging (1 file).');

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('GET', 'theme', [], $html))->status === 403, 'admins only');
});

test('theme library: uploads are kept, previewed on live content without touching drafts, switched through Review', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $site = $app->siteDir;
    $original = (string) file_get_contents("$site/assets/css/site.css");
    $publish = fn () => $admin->handle(admin_req('POST', 'publish', ['rev' => (string) Workspace::staging($app)->meta()['rev']], $html));
    $upload = fn (string $zip, string $name) => $admin->handle(admin_req('POST', 'design-upload', ['review' => '1'], $html,
        ['site' => ['tmp_name' => $zip, 'error' => UPLOAD_ERR_OK, 'name' => $name]]));
    $library = new ThemeLibrary($app);

    // an upload keeps both the zip's theme and the one in use before it, and goes live through Review as before
    $upload(client_zip($site, ['assets/css/site.css' => "body{color:#0a7}\n", 'templates/partials/extra.php' => "<p>x</p>\n"]), 'acme-green.zip');
    $publish();
    $themes = $library->all();
    check(array_column($themes, 'name') === ['acme-green.zip', 'Earlier theme (saved automatically)'], json_encode(array_column($themes, 'name')));
    check($library->activeId() === $themes[0]['id'], 'the published upload is the theme in use');
    $old = $themes[1]['id'];
    $page = $admin->handle(admin_req('GET', 'theme', [], $html))->body;
    contains($page, '<strong>acme-green.zip</strong> <span class="badge">In use</span>');
    check(substr_count($page, 'r=theme-activate') === 1 && substr_count($page, 'r=theme-delete') === 1, 'only the other theme can be used or deleted');

    // the same design again is not stored twice
    $upload(client_zip($site, []), 'acme-green-again.zip');
    check(count($library->all()) === 2 && $library->all()[0]['name'] === 'acme-green-again.zip', 'renamed, not duplicated');

    // preview: live content, stored theme, nothing in drafts or staging
    $r = $admin->handle(admin_req('POST', 'theme-preview', ['id' => $old], $html));
    check($r->status === 303 && preg_match('#/_lou/p/[a-f0-9]{32}/$#', $r->headers['Location']), 'built, then opened: ' . strip_tags($r->body));
    check(!Workspace::staging($app)->exists() && !Workspace::draft($app, 'user:bence')->hasChanges(), 'nothing staged or drafted');
    $tokens = array_keys(array_filter((new Previews($app))->all(), fn ($p) => $p['source'] === "theme:$old"));
    check(count($tokens) === 1, 'one stable theme preview');
    $out = (new Previews($app))->baseDir() . '/' . $tokens[0];
    check(is_file("$out/index.html") && file_get_contents("$out/assets/css/site.css") === $original, 'the preview has the old styles');
    check(file_get_contents("$site/assets/css/site.css") === "body{color:#0a7}\n", 'the live site is unchanged');
    contains($admin->handle(admin_req('GET', 'theme', [], $html))->body, 'target="_blank">');

    // switching replaces the design exactly, including a file an assistant changed, and lists that
    file_put_contents("$site/templates/partials/extra.php", "<p>changed on the server</p>\n");
    $r = $admin->handle(admin_req('POST', 'theme-activate', ['id' => $old], $html));
    contains($r->body, 'Replaced changes made on the server (1)');
    $s = Workspace::staging($app);
    check($s->meta()['submissions'][0]['summary'] === 'Switch to the theme Earlier theme (saved automatically)', $s->meta()['submissions'][0]['summary']);
    check($s->changedFiles() === ['assets/css/site.css', 'templates/partials/extra.php'], json_encode($s->changedFiles()));
    contains($admin->handle(admin_req('GET', 'review', [], $html))->body, 'Switch to the theme Earlier theme (saved automatically)');
    $publish();
    check(!is_file("$site/templates/partials/extra.php") && file_get_contents("$site/assets/css/site.css") === $original, 'switched');
    check($library->activeId() === $old, 'the old theme is in use again');
    check(count($library->all()) === 3, 'the edited design was kept before switching: ' . json_encode(array_column($library->all(), 'name')));

    // a theme that lacks a template the content uses cannot be previewed, and says why
    $tmp = temp_dir();
    Fs::copyDir($site, "$tmp/site");
    unlink("$tmp/site/templates/contact.php");
    $broken = $library->add("$tmp/site", 'no-contact', 'bence');
    $r = $admin->handle(admin_req('POST', 'theme-preview', ['id' => $broken], $html));
    contains($r->body, 'This theme cannot show the current content yet.');
    contains($r->body, 'Page &apos;contact&apos; (en) uses missing template &apos;contact&apos;');

    // a switch with nothing to report goes straight to Review with its own notice
    $green = array_column($library->all(), 'id', 'name')['acme-green-again.zip'];
    $r = $admin->handle(admin_req('POST', 'theme-activate', ['id' => $green], $html));
    check($r->status === 303 && str_ends_with($r->headers['Location'], '?r=review'), 'to Review');
    $rv = $admin->handle(admin_req('GET', 'review', [], $html))->body;
    contains($rv, 'The switch to the theme acme-green-again.zip is on staging (2 changes).');
    $admin->handle(admin_req('POST', 'reject', [], $html));

    // delete: not the theme in use; removes its preview too
    contains($admin->handle(admin_req('POST', 'theme-delete', ['id' => $old], $html))->body, 'The theme in use cannot be deleted.');
    $admin->handle(admin_req('POST', 'theme-preview', ['id' => $green], $html));
    $admin->handle(admin_req('POST', 'theme-delete', ['id' => $green], $html));
    check(!is_dir($library->dir() . "/$green"), 'deleted');
    check(!array_filter((new Previews($app))->all(), fn ($p) => $p['source'] === "theme:$green"), 'its preview is gone');
    contains($admin->handle(admin_req('POST', 'theme-activate', ['id' => '../x'], $html))->body, 'That theme is not in the library');
});

test('theme library: any theme, including the one in use, downloads as a design-only zip the upload accepts back', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $site = $app->siteDir;
    Fs::write("$site/assets/uploads/photo.jpg", 'editor photo');
    Fs::write("$site/templates/partials/server-edit.php", "<p>changed on the server</p>\n");
    $entries = function (string $data): array {
        $file = temp_dir() . '/theme.zip';
        file_put_contents($file, $data);
        $zip = new ZipArchive();
        $zip->open($file);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);
        return [$file, $names];
    };

    // the design in use, as it is right now, with nothing but the design in it
    $r = $admin->handle(admin_req('POST', 'theme-download', ['id' => 'current'], $html));
    check($r->status === 200 && $r->headers['Content-Type'] === 'application/zip', $r->status . ' ' . strip_tags($r->body));
    check((bool) preg_match('/^attachment; filename="theme-[a-z0-9-]+-\d{8}\.zip"$/', $r->headers['Content-Disposition']), $r->headers['Content-Disposition']);
    [$file, $names] = $entries($r->body);
    $design = array_map(fn ($rel) => "site/$rel", array_keys(Lou\Setup\Deployer::designHashes($site)));
    check(array_values(array_diff($names, ['site/config.php', 'site/content/'])) === $design, json_encode($names));
    check(in_array('site/templates/partials/server-edit.php', $names, true), 'server edits are part of the current theme');
    check(!preg_grep('#^site/(assets/uploads|content/.|menu\.json|redirects\.json)#', $names), 'no editor uploads, pages, menu or redirects');
    $zip = new ZipArchive();
    $zip->open($file);
    $config = (string) $zip->getFromName('site/config.php');
    check(!str_contains($config, (string) $app->config['name']) && !str_contains($config, 'base_url') && str_contains($config, 'return [];'), 'placeholder config only');
    $zip->close();

    // it uploads straight back, and is the same design
    $r = $admin->handle(admin_req('POST', 'design-upload', [], $html, ['site' => ['tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'name' => 'theme.zip']]));
    check($r->status === 200 || $r->status === 303, strip_tags($r->body));
    $library = new ThemeLibrary($app);
    $current = $library->activeId();
    check($current !== null && $library->all()[0]['id'] === $current, 'the re-uploaded zip is the theme in use');

    // a stored theme that is not in use downloads too, named after it
    $tmp = temp_dir();
    Fs::copyDir($site, "$tmp/site");
    Fs::write("$tmp/site/assets/css/site.css", "body{color:#0a7}\n");
    $other = $library->add("$tmp/site", 'Acme Green.zip', 'bence');
    $r = $admin->handle(admin_req('POST', 'theme-download', ['id' => $other], $html));
    check($r->headers['Content-Disposition'] === 'attachment; filename="theme-acme-green.zip"', $r->headers['Content-Disposition']);
    [$file2] = $entries($r->body);
    $zip->open($file2);
    check($zip->getFromName('site/assets/css/site.css') === "body{color:#0a7}\n", 'the stored theme, not the live one');
    $zip->close();

    $page = $admin->handle(admin_req('GET', 'theme', [], $html))->body;
    check(substr_count($page, 'r=theme-download') === count($library->all()) + 1, 'every theme and the current one have a download button');
    contains($page, 'Download the current theme');

    // admins only, with the CSRF token; unknown ids are refused
    check($admin->handle(admin_req('POST', 'theme-download', ['id' => 'current', '_csrf' => 'wrong'], $html))->status === 403, 'csrf');
    contains($admin->handle(admin_req('POST', 'theme-download', ['id' => '../x'], $html))->body, 'That theme is not in the library');
    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('POST', 'theme-download', ['id' => 'current'], $html))->status === 403, 'admins only');

    // the web installer explains that a theme zip cannot start a new site
    $root = unpacked_release();
    $i = new Lou\Setup\Installer($root, all_ok($root));
    try {
        $i->install(install_form($i, ['starter' => 'upload']), $file, "$root/public");
        check(false, 'theme zip refused by the installer');
    } catch (Lou\LouException $e) {
        contains($e->getMessage(), 'This zip holds only a theme');
    }
    check(!is_dir("$root/site"), 'nothing left behind');
});

test('review: an assistant submitting gets the preview link back', function () {
    [$mcp, $token, $app] = bridge_setup();
    $css = call_tool($mcp, $token, 'read_site_file', ['path' => 'assets/css/site.css'])['content'][0]['text'];
    call_tool($mcp, $token, 'write_site_file', ['path' => 'assets/css/site.css', 'content' => $css . "\nb{}\n"]);
    $r = json_decode(call_tool($mcp, $token, 'submit_for_review', ['summary' => 'bold'])['content'][0]['text'], true);
    check(str_contains((string) $r['preview_url'], '/_lou/p/'), json_encode($r));
    check(Workspace::staging($app)->lastPreview() !== null, 'Review has it too');
});

test('design import: content edited on the server is never touched, and a first import keeps server-only files', function () {
    [$admin, , $app] = admin_setup();
    $site = $app->siteDir;
    $zip = client_zip($site, ['assets/css/site.css' => "x{}\n", 'content/pages/about/hu.json' => '{"title":"repo"}', 'menu.json' => '["home"]']);
    editJson("$site/content/pages/about/hu.json", function ($d) { $d['title'] = 'Szerver'; return $d; });
    Fs::write("$site/assets/css/extra.css", 'y{}');   // added on the server, not in the zip
    $r = (new Lou\Setup\DesignImport($app))->toDraft($zip, Workspace::draft($app, 'user:bence'));
    check($r['first'] && $r['deleted'] === [] && in_array('assets/css/site.css', $r['written'], true), json_encode($r));
    check(Workspace::draft($app, 'user:bence')->changedFiles() === ['assets/css/site.css'], 'only the design file: ' . implode(',', Workspace::draft($app, 'user:bence')->changedFiles()));
    check(is_file(draft_site($app) . '/assets/css/extra.css'), 'server-only file kept');
    check(Fs::readJson(draft_site($app) . '/content/pages/about/hu.json')['title'] === 'Szerver', 'server content kept');
});

test('review: each changed page links straight to itself in the preview', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    draft_edit($app, 'user:bence', [
        'content/pages/about/en.json' => json_edit(function ($d) { $d['slug'] = 'who-we-are'; return $d; }),
        'assets/css/site.css'         => fn ($s) => $s . "b{}\n",
    ]);
    $admin->handle(admin_req('POST', 'submit', ['summary' => 'x']));
    $url = Workspace::staging($app)->lastPreview()['url'];
    $page = $admin->handle(admin_req('GET', 'review', [], $html))->body;
    $link = rtrim($url, '/') . '/en/who-we-are/';
    check(substr_count($page, 'href="' . $link . '"') === 2, 'View link on the change and in "Changed pages": ' . $link);
    contains($page, 'Changed pages:');
    check(is_file($app->outputDir() . parse_url($link, PHP_URL_PATH) . 'index.html'), 'the link points at a built page');

    // a stale preview gives no page links (they could show something else)
    draft_edit($app, 'user:bence', ['content/pages/contact/en.json' => json_edit(function ($d) { $d['title'] = 'Talk'; return $d; })]);
    Workspace::draft($app, 'user:bence')->apply();
    Workspace::staging($app)->touch();
    check(!str_contains($admin->handle(admin_req('GET', 'review', [], $html))->body, 'Changed pages:'), 'no links while stale');
});

test('theme library: a theme preview waits for a running build before it puts its site folder together', function () {
    if (!function_exists('proc_open')) {
        return;
    }
    [, , $app] = admin_setup();
    $library = new ThemeLibrary($app);
    $id = $library->keepActive('acme', 'bence');
    $previews = new Previews($app);
    $previews->stable('theme', "theme:$id", 'bence');
    $folder = $library->dir() . "/$id/preview-site";
    check(is_file("$folder/templates/layout.php"), 'put together for the first build');

    // another request is building from that folder (it holds the build lock) while this one rebuilds the preview
    Fs::write("$folder/in-use.txt", 'x');
    $code = '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\n"; usleep(800000);'
        . ' echo is_file($argv[2]) ? "kept" : "deleted"; flock($h, LOCK_UN);';
    $proc = proc_open([PHP_BINARY, '-r', $code, $app->varDir . '/build.lock', "$folder/in-use.txt"], [1 => ['pipe', 'w']], $pipes);
    check(trim((string) fgets($pipes[1])) === 'locked', 'the other build holds the lock');
    $previews->markStale();
    check($previews->rebuildStale(30.0) === 0, 'rebuilt once the other build is done');
    $seen = trim((string) stream_get_contents($pipes[1]));
    proc_close($proc);
    check($seen === 'kept', 'the folder stayed in place during the other build, but was ' . $seen);
    check(!is_file("$folder/in-use.txt") && is_file("$folder/templates/layout.php"), 'and was put together again afterwards');
});
