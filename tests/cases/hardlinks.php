<?php

declare(strict_types=1);

use Lou\Admin\FileUpload;
use Lou\Admin\ImageProcessor;
use Lou\App;
use Lou\Build\Builder;
use Lou\Content\Workspace;
use Lou\Support\FileHashes;
use Lou\Support\Fs;

/** Whether this file system hard-links (tests that need links skip themselves where it doesn't). */
function links_work(string $dir): bool
{
    Fs::write("$dir/.link-a", 'x');
    $ok = function_exists('link') && @link("$dir/.link-a", "$dir/.link-b") && Fs::sameFile("$dir/.link-a", "$dir/.link-b");
    @unlink("$dir/.link-a");
    @unlink("$dir/.link-b");
    return $ok;
}

/** A site with an upload in it. */
function site_with_upload(): array
{
    $root = install();
    $up = (new FileUpload())->process(media_pdf(), 'Brochure.pdf', "$root/site");
    return [$root, ltrim($up['src'], '/')];
}

test('files: copyFile links or copies, and replacing a linked file never changes its other names', function () {
    $root = install();
    Fs::write("$root/a/x.txt", 'one');
    Fs::copyFile("$root/a/x.txt", "$root/b/x.txt", true);
    Fs::copyFile("$root/a/x.txt", "$root/c/x.txt");
    check(file_get_contents("$root/b/x.txt") === 'one' && file_get_contents("$root/c/x.txt") === 'one', 'copied');
    check(!Fs::sameFile("$root/a/x.txt", "$root/c/x.txt"), 'a plain copy is a file of its own');
    Fs::copyFile("$root/a/x.txt", "$root/b/x.txt", true);   // already linked: nothing to do, no temp file left
    Fs::write("$root/b/x.txt", 'two');
    Fs::copyFile("$root/c/x.txt", "$root/b/x.txt");
    check(file_get_contents("$root/a/x.txt") === 'one', 'writing to one name leaves the other alone');
    Fs::write("$root/a/.x.txt.0123abcd.tmp", 'left by a crash');
    check(Fs::files("$root/a") === ['x.txt'] && Fs::files("$root/b") === ['x.txt'], 'temp files are never part of a tree: ' . json_encode(Fs::files("$root/a")));
    if (links_work($root)) {
        check(!Fs::sameFile("$root/a/x.txt", "$root/b/x.txt"), 'the write made a new file');
        Fs::copyFile("$root/a/x.txt", "$root/d/x.txt", true);
        check(Fs::sameFile("$root/a/x.txt", "$root/d/x.txt"), 'linked');
    }
});

test('drafts: opening one links the site\'s files; changing a draft file, upload or image never touches the live one', function () {
    [$root, $pdf] = site_with_upload();
    if (!links_work($root)) {
        return;
    }
    Fs::copyFile(dirname(__DIR__, 2) . '/site/assets/img/share.png', "$root/site/assets/uploads/photo.png");
    $app = new App($root);
    $live = fn (string $rel): string => (string) file_get_contents("$root/site/$rel");
    $before = ['pdf' => $live($pdf), 'png' => $live('assets/uploads/photo.png'), 'json' => $live('content/pages/about/hu.json')];
    $d = Workspace::draft($app, 'admin');
    $d->open();
    check(Fs::sameFile("$root/site/$pdf", $d->siteDir() . "/$pdf"), 'the draft links the upload instead of copying it');
    check($d->changedFiles() === [], 'and has no changes');

    Fs::writeJson($d->siteDir() . '/content/pages/about/hu.json', ['title' => 'Changed'] + Fs::readJson("$root/site/content/pages/about/hu.json"));
    (new FileUpload())->process(media_tmp("%PDF-1.4\n% another brochure\n%%EOF\n"), 'Other.pdf', $d->siteDir(), 'file', "/$pdf");
    file_put_contents($pngTmp = sys_get_temp_dir() . '/lou-png-' . bin2hex(random_bytes(4)), $live('assets/img/share.png'));
    (new ImageProcessor(100))->process($pngTmp, 'x.png', $d->siteDir(), '/assets/uploads/photo.png');
    $d->touch();

    check($live($pdf) === $before['pdf'], 'replaced upload: live file unchanged');
    check($live('assets/uploads/photo.png') === $before['png'], 'replaced image: live file unchanged');
    check($live('content/pages/about/hu.json') === $before['json'], 'edited content: live file unchanged');
    check($d->changedFiles() === [$pdf, 'assets/uploads/photo.png', 'content/pages/about/hu.json'], 'the draft sees exactly its changes: ' . json_encode($d->changedFiles()));
    $d->revert(['content/pages/about/hu.json']);
    check(Fs::sameFile("$root/site/content/pages/about/hu.json", $d->siteDir() . '/content/pages/about/hu.json'), 'a reverted file is linked again');
});

test('builds: the live site links the assets; changing an asset in site/ shows only after the next build', function () {
    [$root, $pdf] = site_with_upload();
    if (!links_work($root)) {
        return;
    }
    $app = new App($root);
    $r = (new Builder($app))->build();
    $out = $r['output'];
    check(Fs::sameFile("$root/site/$pdf", "$out/$pdf"), 'linked into the build');
    $old = (string) file_get_contents("$out/$pdf");
    Fs::write("$root/site/$pdf", '%PDF-1.4 new');
    check(file_get_contents("$out/$pdf") === $old, 'the live copy is unchanged until the next build');
    (new Builder($app))->build();
    check(file_get_contents("$out/$pdf") === '%PDF-1.4 new', 'rebuilt');
});

test('site hash: file hashes are remembered between requests and forgotten when a file changes', function () {
    [$root, $pdf] = site_with_upload();
    $app = new App($root);
    $first = Builder::siteHash($app);
    $cache = Fs::readJson("$root/var/cache/file-hashes.json");
    check(count($cache) === count(Fs::files("$root/site")) - 1, 'one entry per file (redirects.json left out)');
    check(Builder::siteHash($app) === $first, 'same site, same hash');

    $h = new FileHashes("$root/var/cache/file-hashes.json");
    check($h->hash("$root/site/$pdf") === hash_file('sha256', "$root/site/$pdf"), 'the right hash');
    Fs::write("$root/site/$pdf", '%PDF-1.4 changed by Lou');
    check(Builder::siteHash($app) !== $first, 'a file Lou wrote is a new file: noticed');
    $second = Builder::siteHash($app);
    file_put_contents("$root/site/$pdf", '%PDF-1.4 changed by hand');   // in place, as FTP does
    touch("$root/site/$pdf", time() + 5);
    check(Builder::siteHash($app) !== $second, 'a file changed in place gets a new modification time: noticed');
});
