<?php

declare(strict_types=1);

use Lou\Admin\FileUpload;
use Lou\Admin\MediaLibrary;
use Lou\Backup\Backup;
use Lou\Bridge\PathPolicy;
use Lou\Content\ChangeList;
use Lou\Content\History;
use Lou\LouException;
use Lou\Support\Fs;

/** A real PNG of the given size in a temp file. */
function media_png(int $w = 400, int $h = 200): string
{
    $f = sys_get_temp_dir() . '/lou-media-' . bin2hex(random_bytes(4)) . '.png';
    imagepng(imagecreatetruecolor($w, $h), $f);
    return $f;
}

/** A small file with the given contents in a temp file. */
function media_tmp(string $contents): string
{
    $f = sys_get_temp_dir() . '/lou-media-' . bin2hex(random_bytes(4));
    file_put_contents($f, $contents);
    return $f;
}

function media_pdf(): string
{
    return media_tmp("%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
}

/** Upload files on the Media page (name => temp file), as one multi-file form post. */
function media_upload(\Lou\Admin\AdminApp $admin, array $files, string $folder = ''): \Lou\Http\Response
{
    $f = ['name' => [], 'tmp_name' => [], 'error' => [], 'size' => []];
    foreach ($files as $name => $tmp) {
        $f['name'][] = $name;
        $f['tmp_name'][] = $tmp;
        $f['error'][] = UPLOAD_ERR_OK;
        $f['size'][] = filesize($tmp);
    }
    return $admin->handle(admin_req('POST', 'media-upload', ['folder' => $folder], [], ['files' => $f]));
}

test('media: uploads go to the draft, images re-encoded, other files kept, scripts refused', function () {
    [$admin, , $app] = admin_setup('editor');
    $r = media_upload($admin, ['Price list.pdf' => media_pdf(), 'Team photo.png' => media_png(), 'shell.php' => media_tmp('<?php echo 1;'),
        'logo.svg' => media_tmp('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'fake.pdf' => media_tmp('<html><script>alert(1)</script></html>')]);
    $res = body($r);
    check($r->status === 200 && count($res['added']) === 2, $r->body);
    check(count($res['errors']) === 3, 'php, svg and an html file named .pdf are refused: ' . json_encode($res['errors']));
    [$pdf, $png] = $res['added'];
    check(preg_match('#^/assets/uploads/\d{4}/price-list-[a-f0-9]{8}\.pdf$#', $pdf) === 1, $pdf);
    check(preg_match('#^/assets/uploads/\d{4}/team-photo-[a-f0-9]{8}\.webp$#', $png) === 1, $png);
    check(is_file(draft_site($app, 'kliens') . $pdf) && !is_file($app->siteDir . $pdf), 'in the draft, not live');
    $meta = Fs::readJson(draft_site($app, 'kliens') . '/media.json');
    check(isset($meta['files'][$pdf]['added']), 'upload date kept in media.json');

    $html = ['headers' => ['accept' => 'text/html']];
    $page = $admin->handle(admin_req('GET', 'media', [], $html))->body;
    contains($page, 'price-list-');
    contains($page, 'team-photo-');
    contains($page, 'Unused');
    contains($page, 'Theme images', 'the theme\'s images are listed separately');
    $pdfs = $admin->handle(admin_req('GET', 'media', [], $html + ['query' => ['type' => 'pdf']]))->body;
    check(str_contains($pdfs, 'price-list-') && !str_contains($pdfs, 'team-photo-'), 'filter by type');
    $theme = $admin->handle(admin_req('GET', 'media', [], $html + ['query' => ['folder' => ':theme']]))->body;
    check(str_contains($theme, 'share.png') && !str_contains($theme, 'price-list-'), 'theme images');
});

test('media: folders are virtual, so moving, renaming and removing them never changes an address', function () {
    [$admin, , $app] = admin_setup();
    $src = body(media_upload($admin, ['a.pdf' => media_pdf()]))['added'][0];
    $ok = fn ($r) => check($r->status === 303, $r->body);
    $ok($admin->handle(admin_req('POST', 'media-folder', ['action' => 'add', 'name' => 'Products'])));
    $ok($admin->handle(admin_req('POST', 'media-folder', ['action' => 'add', 'name' => 'Bottles', 'parent' => 'Products'])));
    $ok($admin->handle(admin_req('POST', 'media-folder', ['action' => 'add', 'name' => 'Small', 'parent' => 'Products/Bottles'])));
    check($admin->handle(admin_req('POST', 'media-folder', ['action' => 'add', 'name' => 'Deeper', 'parent' => 'Products/Bottles/Small']))->status === 422, 'three levels at most');
    check($admin->handle(admin_req('POST', 'media-folder', ['action' => 'add', 'name' => 'a/b']))->status === 422, 'no slashes in a name');
    check($admin->handle(admin_req('POST', 'media-folder', ['action' => 'add', 'name' => 'Products']))->status === 422, 'no duplicates');

    $ok($admin->handle(admin_req('POST', 'media-move', ['src' => [$src], 'folder' => 'Products/Bottles'])));
    $lib = new MediaLibrary(draft_site($app));
    check($lib->item($src)['folder'] === 'Products/Bottles' && is_file(draft_site($app) . $src), 'moved, same file');
    check(count($lib->filter($lib->items(), '', 'Products')) === 1, 'a folder shows its subfolders\' files');

    $ok($admin->handle(admin_req('POST', 'media-folder', ['action' => 'rename', 'folder' => 'Products', 'name' => 'Packaging'])));
    $lib = new MediaLibrary(draft_site($app));
    check($lib->folders() === ['Packaging', 'Packaging/Bottles', 'Packaging/Bottles/Small'], json_encode($lib->folders()));
    check($lib->item($src)['folder'] === 'Packaging/Bottles', 'files follow a renamed folder');

    $ok($admin->handle(admin_req('POST', 'media-folder', ['action' => 'delete', 'folder' => 'Packaging/Bottles'])));
    $lib = new MediaLibrary(draft_site($app));
    check($lib->folders() === ['Packaging'] && $lib->item($src)['folder'] === 'Packaging', 'files move up a level');
    check(is_file(draft_site($app) . $src), 'the file stays');
    check($admin->handle(admin_req('POST', 'media-move', ['src' => ['/assets/img/share.png'], 'folder' => 'Packaging']))->status === 422, 'theme images have no folder');
    check($admin->handle(admin_req('POST', 'media-move', ['src' => ['/content/pages/home/en.json'], 'folder' => '']))->status === 422, 'only library files');
});

test('media: usage is counted, replacing keeps the address and updates image sizes in content', function () {
    [$admin, , $app] = admin_setup();
    $up = $admin->handle(admin_req('POST', 'image', ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image', 'alt' => 'Hero'], [],
        ['file' => ['name' => 'hero.png', 'tmp_name' => media_png(400, 200), 'error' => UPLOAD_ERR_OK]]));
    check($up->status === 200, $up->body);
    $src = Fs::readJson(draft_site($app) . '/content/pages/home/en.json')['fields']['hero']['image']['src'];
    $lib = new MediaLibrary(draft_site($app));
    check($lib->usage($src) === ['content/pages/home/en.json'], json_encode($lib->usage($src)));
    $items = array_column($lib->withUsage($lib->items()), null, 'src');
    check($items[$src]['uses'] === 1, 'used once');
    check($items['/assets/img/hero.svg']['uses'] === 1, 'theme images are counted too (the Hungarian home page still uses it)');

    $html = ['headers' => ['accept' => 'text/html']];
    $item = $admin->handle(admin_req('GET', 'media-item', [], $html + ['query' => ['src' => $src]]))->body;
    contains($item, 'Used in 1 place');
    contains($item, '?r=edit&amp;page=home&amp;lang=en', 'links to the page that uses it');

    $r = $admin->handle(admin_req('POST', 'media-replace', ['src' => $src], [], ['file' => ['name' => 'new.jpg', 'tmp_name' => media_png(300, 300), 'error' => UPLOAD_ERR_OK]]));
    check($r->status === 303, $r->body);
    $field = Fs::readJson(draft_site($app) . '/content/pages/home/en.json')['fields']['hero']['image'];
    check($field['src'] === $src && $field['width'] === 300 && $field['height'] === 300 && $field['alt'] === 'Hero', json_encode($field));
    check(getimagesize(draft_site($app) . $src)[2] === IMAGETYPE_WEBP, 'converted to the file\'s own format');

    check($admin->handle(admin_req('POST', 'media-replace', ['src' => $src], [], ['file' => ['name' => 'x.pdf', 'tmp_name' => media_pdf(), 'error' => UPLOAD_ERR_OK]]))->status === 422, 'an image is replaced by an image');
    $pdf = body(media_upload($admin, ['doc.pdf' => media_pdf()]))['added'][0];
    check($admin->handle(admin_req('POST', 'media-replace', ['src' => $pdf], [], ['file' => ['name' => 'x.docx', 'tmp_name' => media_tmp("PK\x03\x04 zip"), 'error' => UPLOAD_ERR_OK]]))->status === 422, 'same extension');
    $r = $admin->handle(admin_req('POST', 'media-replace', ['src' => $pdf], [], ['file' => ['name' => 'Other name.PDF', 'tmp_name' => media_pdf(), 'error' => UPLOAD_ERR_OK]]));
    check($r->status === 303 && is_file(draft_site($app) . $pdf), 'a PDF replaced in place');
    $r = $admin->handle(admin_req('POST', 'media-replace', ['src' => '/assets/img/share.png'], [], ['file' => ['name' => 'new.jpg', 'tmp_name' => media_png(120, 60), 'error' => UPLOAD_ERR_OK]]));
    check($r->status === 303 && getimagesize(draft_site($app) . '/assets/img/share.png')[2] === IMAGETYPE_PNG, 'a theme image is replaced in its own format');
    check($admin->handle(admin_req('POST', 'media-replace', ['src' => '/assets/img/hero.svg'], [], ['file' => ['name' => 'x.png', 'tmp_name' => media_png(), 'error' => UPLOAD_ERR_OK]]))->status === 422, 'not SVGs');
    check($admin->handle(admin_req('POST', 'media-replace', ['src' => '/assets/css/site.css'], [], ['file' => ['name' => 'x.css', 'tmp_name' => media_tmp('body{}'), 'error' => UPLOAD_ERR_OK]]))->status === 422, 'not stylesheets');
});

test('media: the picker lists files as JSON, and the editor and Site details take an image from it', function () {
    [$admin, , $app] = admin_setup();
    $res = body(media_upload($admin, ['photo.png' => media_png(640, 480), 'list.pdf' => media_pdf()]));
    [$photo, $pdf] = [$res['added'][0], $res['added'][1]];
    $list = body($admin->handle(admin_req('GET', 'media-list', [], ['query' => ['type' => 'image']])));
    $srcs = array_column($list['items'], 'src');
    check(in_array($photo, $srcs, true) && !in_array($pdf, $srcs, true), json_encode($srcs));
    check(!in_array('/assets/img/hero.svg', $srcs, true), 'no SVGs for image fields');
    $files = array_column(body($admin->handle(admin_req('GET', 'media-list', [], ['query' => ['type' => 'file']])))['items'], 'src');
    check($files === [$pdf], json_encode($files));

    $r = $admin->handle(admin_req('POST', 'image', ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image', 'alt' => 'Picked', 'media' => $photo]));
    check($r->status === 200, $r->body);
    $field = Fs::readJson(draft_site($app) . '/content/pages/home/en.json')['fields']['hero']['image'];
    check($field === ['src' => $photo, 'alt' => 'Picked', 'width' => 640, 'height' => 480] || ($field['src'] === $photo && $field['width'] === 640 && $field['height'] === 480), json_encode($field));
    check($admin->handle(admin_req('POST', 'image', ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image', 'media' => $pdf]))->status === 422, 'only images');
    check($admin->handle(admin_req('POST', 'image', ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image', 'media' => '/assets/uploads/../../config.php']))->status === 422, 'only library files');
    $html = ['headers' => ['accept' => 'text/html']];
    contains($admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'home', 'lang' => 'en']]))->body, 'data-media-pick="image"');
});

test('media: files are served from the draft only from the library, typed by extension', function () {
    [$admin, , $app] = admin_setup();
    $res = body(media_upload($admin, ['photo.png' => media_png(), 'sheet.xlsx' => media_tmp("PK\x03\x04" . str_repeat("\0", 30))]));
    $img = $admin->handle(admin_req('GET', 'media-file', [], ['query' => ['src' => $res['added'][0]]]));
    check($img->status === 200 && $img->headers['Content-Type'] === 'image/webp' && str_starts_with($img->headers['Content-Disposition'], 'inline'), json_encode($img->headers));
    check(str_contains($img->headers['Content-Security-Policy'], 'sandbox'), 'sandboxed');
    if (isset($res['added'][1])) {
        $doc = $admin->handle(admin_req('GET', 'media-file', [], ['query' => ['src' => $res['added'][1]]]));
        check($doc->headers['Content-Type'] === 'application/octet-stream' && str_starts_with($doc->headers['Content-Disposition'], 'attachment'), 'documents download');
    }
    foreach (['/config.php', '/content/pages/home/en.json', '/assets/../config.php', '/assets/css/site.css', 'assets/uploads/nothing.pdf'] as $bad) {
        check($admin->handle(admin_req('GET', 'media-file', [], ['query' => ['src' => $bad]]))->status === 404, "refused: $bad");
    }
    [$guest] = admin_setup('admin', false);
    check($guest->handle(admin_req('GET', 'media-file', [], ['query' => ['src' => '/assets/img/share.png']]))->status === 401, 'signed-in people only');
});

test('media: cleanup deletes only unused uploads, through Review, and History keeps them', function () {
    [$admin, , $app] = admin_setup();
    $res = body(media_upload($admin, ['used.png' => media_png(), 'old.pdf' => media_pdf(), 'older.pdf' => media_pdf()]));
    [$used, $old, $older] = $res['added'];
    $admin->handle(admin_req('POST', 'image', ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image', 'media' => $used]));
    $publish = submit_and_publish($admin, $app, 'Uploads');
    check($publish->status === 200 && is_file($app->siteDir . $old), 'published: ' . strip_tags($publish->body));
    check(is_file($app->outputDir() . $old), 'uploads are part of the live site');

    $html = ['headers' => ['accept' => 'text/html']];
    $page = $admin->handle(admin_req('GET', 'media-cleanup', [], $html))->body;
    check(str_contains($page, basename($old)) && str_contains($page, basename($older)) && !str_contains($page, basename($used)), 'lists the unused uploads only');
    check(!str_contains($page, 'share.png'), 'theme images are never cleaned up');

    // the used one is skipped even when sent
    $r = $admin->handle(admin_req('POST', 'media-cleanup', ['src' => [$old, $used, '/assets/img/share.png']]));
    check($r->status === 303, $r->body);
    check(!is_file(draft_site($app) . $old) && is_file(draft_site($app) . $used) && is_file(draft_site($app) . '/assets/img/share.png'), 'only the unused upload');
    check(is_file($app->siteDir . $old), 'live until published');
    $changes = \Lou\Content\Workspace::draft($app, 'user:bence')->changedFiles();
    check(in_array(ltrim($old, '/'), $changes, true), 'the deletion is a change for Review: ' . json_encode($changes));
    submit_and_publish($admin, $app, 'Cleanup');
    check(!is_file($app->siteDir . $old) && is_file($app->siteDir . $older), 'deleted after publishing');
    $entry = (new History($app))->all(ltrim($old, '/'))[0] ?? null;
    check($entry !== null && is_file($app->varDir . '/history/' . $entry['id'] . '/before' . $old), 'History keeps the deleted file, so it can be brought back');
});

test('media: deleting asks first and warns when the file is in use', function () {
    [$admin, , $app] = admin_setup();
    $src = body(media_upload($admin, ['x.png' => media_png()]))['added'][0];
    $admin->handle(admin_req('POST', 'image', ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image', 'media' => $src]));
    $html = ['headers' => ['accept' => 'text/html']];
    contains($admin->handle(admin_req('GET', 'media-item', [], $html + ['query' => ['src' => $src]]))->body, 'This file is used in 1 place. Delete it anyway?');
    check($admin->handle(admin_req('POST', 'media-delete', ['src' => [$src]]))->status === 303, 'deleted');
    check(!is_file(draft_site($app) . $src), 'gone from the draft');
    check($admin->handle(admin_req('POST', 'media-delete', ['src' => ['/assets/img/share.png']]))->status === 422, 'theme images stay');
});

test('media: uploaded files are binary for Review and History, media.json belongs to the media backup part', function () {
    check(PathPolicy::isBinary('assets/uploads/2026/list.pdf') && PathPolicy::isBinary('assets/uploads/2026/notes.txt'), 'uploads are binary');
    check(!PathPolicy::isBinary('assets/css/site.css'), 'styles are text');
    check(Backup::partOf('media.json') === 'media' && Backup::partOf('assets/uploads/2026/a.pdf') === 'media', 'media part');
    check(ChangeList::group('media.json') === 'images' && ChangeList::label('media.json') === 'Media folders', 'Review names it');
    check(ChangeList::label('assets/uploads/2026/list.pdf') === 'File: list.pdf', ChangeList::label('assets/uploads/2026/list.pdf'));
});

test('media: FileUpload checks the extension, the sniffed type and where a replacement goes', function () {
    $root = install();
    $up = new FileUpload();
    $r = $up->process(media_pdf(), 'Brochure 2026.pdf', "$root/site");
    check($r['type'] === 'pdf' && str_starts_with($r['src'], '/assets/uploads/') && is_file("$root/site" . $r['src']), json_encode($r));
    foreach (['x.php' => '<?php', 'x.html' => '<p>', 'x.svg' => '<svg/>', 'x.pdf.php' => '%PDF-1.4', 'x' => '%PDF-1.4'] as $name => $data) {
        try {
            $up->process(media_tmp($data), $name, "$root/site");
            check(false, "$name must be refused");
        } catch (LouException) {
        }
    }
    try {
        $up->process(media_tmp('<html><script>x</script></html>'), 'x.pdf', "$root/site");
        check(false, 'contents must match the extension');
    } catch (LouException) {
    }
    try {
        $up->process(media_pdf(), 'x.pdf', "$root/site", 'video');
        check(false, 'videos only');
    } catch (LouException) {
    }
    $again = $up->process(media_pdf(), 'other.pdf', "$root/site", 'file', $r['src']);
    check($again['src'] === $r['src'], 'replaced in place');
    foreach (['/assets/img/share.pdf', '/assets/uploads/../config.pdf', '/assets/uploads/2026/a.docx'] as $bad) {
        try {
            $up->process(media_pdf(), 'x.pdf', "$root/site", 'file', $bad);
            check(false, "replace target $bad must be refused");
        } catch (LouException) {
        }
    }
    try {
        (new FileUpload(10))->process(media_pdf(), 'x.pdf', "$root/site");
        check(false, 'size limit');
    } catch (LouException) {
    }
});

test('media: entry forms take videos and files from the Media picker, within the field\'s types', function () {
    [$admin, $app] = entry_admin();
    media_fields_site($app->root);
    $form = html_get($admin, 'entry', ['collection' => 'people', 'id' => 'ann', 'lang' => 'en'])->body;
    contains($form, 'data-media-pick="file"');
    contains($form, 'data-media-pick="video"');
    contains($form, 'name="f[cv][media]"');
    Fs::write($app->siteDir . '/assets/uploads/2026/price-list.pdf', fake_pdf());
    Fs::write($app->siteDir . '/assets/uploads/2026/notes.txt', 'notes');
    Fs::write($app->siteDir . '/assets/uploads/2026/other.mp4', fake_mp4());
    $post = fn (array $f) => html_post($admin, 'entry', ['collection' => 'people', 'id' => 'ann', 'lang' => 'en', 'title' => 'Ann Example', 'f' => ['role' => 'Editor'] + $f]);
    $r = $post(['cv' => ['src' => '/assets/uploads/2026/cv.pdf', 'media' => '/assets/uploads/2026/price-list.pdf'], 'intro' => ['media' => '/assets/uploads/2026/other.mp4']]);
    check($r->status === 303, $r->body);
    $draft = draft_site($app) . '/content/entries/people/ann';
    $cv = Fs::readJson("$draft/en.json")['fields']['cv'];
    check($cv['src'] === '/assets/uploads/2026/price-list.pdf' && $cv['size'] === strlen(fake_pdf()), json_encode($cv));
    check(Fs::readJson("$draft/shared.json")['fields']['intro']['src'] === '/assets/uploads/2026/other.mp4', 'video picked');
    check($post(['cv' => ['media' => '/assets/uploads/2026/notes.txt']])->status !== 303, 'the field accepts PDFs only');
    check($post(['intro' => ['media' => '/assets/uploads/2026/price-list.pdf']])->status !== 303, 'a video field takes videos');
    check($post(['cv' => ['media' => '/assets/img/share.png']])->status !== 303, 'theme images are not downloads');
});
