<?php

declare(strict_types=1);

use Lou\Admin\EntryForm;
use Lou\Admin\ImageProcessor;
use Lou\Content\Fields;
use Lou\Content\Site;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\View;

/** A PNG whose left half is red and right half blue, with a transparent top-left pixel. */
function crop_png(int $w, int $h): string
{
    $img = imagecreatetruecolor($w, $h);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    imagefilledrectangle($img, 0, 0, intdiv($w, 2) - 1, $h - 1, (int) imagecolorallocate($img, 255, 0, 0));
    imagefilledrectangle($img, intdiv($w, 2), 0, $w - 1, $h - 1, (int) imagecolorallocate($img, 0, 0, 255));
    imagesetpixel($img, 0, 0, (int) imagecolorallocatealpha($img, 0, 0, 0, 127));
    $f = sys_get_temp_dir() . '/lou-crop-' . bin2hex(random_bytes(4)) . '.png';
    imagepng($img, $f);
    return $f;
}

/** [red, green, blue, alpha] of one pixel of an image file. */
function crop_pixel(string $file, int $x, int $y): array
{
    $img = imagecreatefromstring((string) file_get_contents($file));
    $c = imagecolorsforindex($img, imagecolorat($img, $x, $y));
    return [$c['red'], $c['green'], $c['blue'], $c['alpha']];
}

test('crop: the rectangle a form sends is checked; the whole picture means no crop', function () {
    check(ImageProcessor::crop('') === null && ImageProcessor::crop('0,0,1,1') === null && ImageProcessor::crop('0.000000,0.000000,1.000000,1.000000') === null, 'no crop');
    check(ImageProcessor::crop('0.25,0,0.5,1') === [0.25, 0.0, 0.5, 1.0], 'fractions');
    foreach (['1,2,3', '0,0,0,0', '-0.1,0,0.5,0.5', '0.6,0,0.5,1', '0,0,0.005,1', 'a,b,c,d', '0,0,1,1,1', '0.5, 0, 0.5, 1', '0,0,2,1'] as $bad) {
        try {
            ImageProcessor::crop($bad);
            check(false, "refused: $bad");
        } catch (LouException) {
        }
    }
});

test('crop: GD cuts before scaling, keeps transparency, and works when replacing in place', function () {
    $site = install() . '/site';
    $img = (new ImageProcessor(100))->process(crop_png(400, 200), 'a.png', $site, null, [0.0, 0.0, 0.5, 1.0]);
    check($img['width'] === 100 && $img['height'] === 100, 'the left half (200×200), then scaled to 100 wide: ' . json_encode($img));
    [$r, , $b] = crop_pixel($site . $img['src'], 60, 50);
    check($r > 200 && $b < 50, 'only red is left');
    check(crop_pixel($site . $img['src'], 0, 0)[3] > 100, 'the transparent corner stays transparent');

    $right = (new ImageProcessor())->process(crop_png(400, 200), 'b.png', $site, null, [0.5, 0.0, 0.5, 1.0]);
    [$r, , $b] = crop_pixel($site . $right['src'], 100, 100);
    check($right['width'] === 200 && $right['height'] === 200 && $b > 200 && $r < 50, 'the right half');

    $same = (new ImageProcessor())->process(crop_png(300, 300), 'c.png', $site, $img['src'], [0.0, 0.0, 1.0, 0.5]);
    check($same['src'] === $img['src'] && $same['width'] === 300 && $same['height'] === 150, 'in place, same address: ' . json_encode($same));
});

test('crop: the editor crops a new file, a Media pick (as a copy) or the current picture; Media crops as a copy or in place', function () {
    [$admin, , $app] = admin_setup();
    $photo = body(media_upload($admin, ['photo.png' => media_png(800, 400)]))['added'][0];
    $draft = draft_site($app);
    $field = fn () => Fs::readJson("$draft/content/pages/home/en.json")['fields']['hero']['image'];
    $post = fn (array $p, array $files = []) => $admin->handle(admin_req('POST', 'image', $p + ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image', 'alt' => 'Hero'], [], $files));

    $r = $post(['crop' => '0,0,0.5,1'], ['file' => ['name' => 'new.png', 'tmp_name' => media_png(600, 300), 'error' => UPLOAD_ERR_OK]]);
    check($r->status === 200, $r->body);
    check($field()['width'] === 300 && $field()['height'] === 300, 'an uploaded file is cut to a square: ' . json_encode($field()));

    $r = $post(['media' => $photo, 'crop' => '0.25,0,0.5,1']);
    check($r->status === 200, $r->body);
    $img = $field();
    check($img['src'] !== $photo && $img['width'] === 400 && $img['height'] === 400 && is_file($draft . $img['src']), 'a picked image becomes a new, cut file: ' . json_encode($img));
    check(getimagesize($draft . $photo)[0] === 800, 'the original in Media is unchanged');

    // the crop box sends the current picture's address as "media" when no new picture was chosen
    $r = $post(['media' => $img['src'], 'crop' => '0,0,1,0.5']);
    check($r->status === 200 && $field()['width'] === 400 && $field()['height'] === 200, 'the current picture cut again: ' . json_encode($field()));

    check($post(['media' => $photo, 'crop' => '0.9,0,0.5,1'])->status === 422, 'a crop outside the picture is refused');
    check($post(['media' => '/assets/img/hero.svg', 'crop' => '0,0,0.5,0.5'])->status === 422, 'SVGs are not cropped');

    // Media → an image → Crop
    $copy = $admin->handle(admin_req('POST', 'media-crop', ['src' => $photo, 'crop' => '0,0,0.5,0.5']));
    check($copy->status === 303, $copy->body);
    $loc = $copy->headers['Location'];
    check(str_contains($loc, 'r=media-item') && !str_contains($loc, rawurlencode($photo)), 'goes to the new image: ' . $loc);
    check(getimagesize($draft . $photo)[0] === 800, 'a copy leaves the original');
    $meta = Fs::readJson("$draft/media.json");
    $copySrc = rawurldecode((string) preg_replace('/^.*src=/', '', $loc));
    check(isset($meta['files'][$copySrc]) && preg_match('#/photo-[a-f0-9]{8}\.webp$#', $copySrc) === 1, 'the copy is listed in Media, named after the original: ' . json_encode(array_keys($meta['files'])));

    $admin->handle(admin_req('POST', 'image', ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image', 'alt' => 'Hero', 'media' => $photo]));
    $r = $admin->handle(admin_req('POST', 'media-crop', ['src' => $photo, 'crop' => '0,0,0.5,1', 'as' => 'replace']));
    check($r->status === 303 && str_contains($r->headers['Location'], rawurlencode($photo)), $r->body);
    check(getimagesize($draft . $photo)[0] === 400, 'cut in place');
    check($field()['src'] === $photo && $field()['width'] === 400 && $field()['height'] === 400, 'pages that use it get the new size: ' . json_encode($field()));

    check($admin->handle(admin_req('POST', 'media-crop', ['src' => $photo, 'crop' => '']))->status === 422, 'a crop is needed');
    $pdf = body(media_upload($admin, ['doc.pdf' => media_pdf()]))['added'][0];
    check($admin->handle(admin_req('POST', 'media-crop', ['src' => $pdf, 'crop' => '0,0,0.5,0.5']))->status === 422, 'only images');

    // Replace on the Media page takes a crop too
    $r = $admin->handle(admin_req('POST', 'media-replace', ['src' => $photo, 'crop' => '0,0,0.5,1'], [], ['file' => ['name' => 'x.png', 'tmp_name' => media_png(200, 100), 'error' => UPLOAD_ERR_OK]]));
    check($r->status === 303 && getimagesize($draft . $photo)[0] === 100 && getimagesize($draft . $photo)[1] === 100, 'replaced with the cut part');

    $html = ['headers' => ['accept' => 'text/html']];
    $item = $admin->handle(admin_req('GET', 'media-item', [], $html + ['query' => ['src' => $photo]]))->body;
    contains($item, '?r=media-crop', 'the Crop section');
    contains($item, 'data-crop-only');
    $edit = $admin->handle(admin_req('GET', 'edit', [], $html + ['query' => ['page' => 'home', 'lang' => 'en']]))->body;
    contains($edit, 'data-image-slot');
    contains($edit, 'name="crop" data-slot-crop');
});

test('crop: entry forms pass the crop to the upload or the Media pick, and an image field can name its ratio', function () {
    $calls = [];
    $form = new EntryForm(
        ['file__photo' => ['name' => 'p.png', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK]],
        function (array $file, ?array $crop = null) use (&$calls): array { $calls[] = ['upload', $crop]; return ['src' => '/assets/uploads/2026/p.webp', 'width' => 10, 'height' => 10]; },
        null,
        function (string $src, string $kind, ?array $crop = null) use (&$calls): array { $calls[] = ['media', $src, $crop]; return ['src' => '/assets/uploads/2026/cut.webp', 'width' => 5, 'height' => 5]; },
    );
    $defs = ['photo' => ['type' => 'image', 'ratio' => '4:3'], 'other' => ['type' => 'image']];
    $out = $form->values($defs, ['photo' => ['alt' => 'A', 'crop' => '0,0,0.5,0.5'], 'other' => ['src' => '/assets/a.webp', 'media' => '/assets/a.webp', 'crop' => '0.5,0,0.5,1']]);
    check($calls[0] === ['upload', [0.0, 0.0, 0.5, 0.5]], json_encode($calls));
    check($calls[1] === ['media', '/assets/a.webp', [0.5, 0.0, 0.5, 1.0]], json_encode($calls));
    check($out['other']['src'] === '/assets/uploads/2026/cut.webp' && $out['other']['width'] === 5, json_encode($out));

    check(Fields::parse(['photo' => ['type' => 'image', 'ratio' => '16:9']], 'x')->defs['photo']['ratio'] === '16:9', 'ratio kept');
    foreach ([['type' => 'image', 'ratio' => 'wide'], ['type' => 'text', 'ratio' => '1:1'], ['type' => 'image', 'ratio' => '0:1']] as $bad) {
        try {
            Fields::parse(['photo' => $bad], 'x');
            check(false, 'refused: ' . json_encode($bad));
        } catch (LouException) {
        }
    }
});

test('crop: templates can give the editor an image shape; the editor gets the address, live pages get nothing', function () {
    [, , $app] = admin_setup();
    $site = Site::load($app);
    $edit = new View($site, $site->page('home', 'en'), View::MODE_EDIT);
    $html = $edit->image('hero.image', ratio: '16:9');
    contains($html, 'data-lou-ratio="16:9"');
    contains($html, 'data-lou-src="/assets/');
    contains($edit->editable('hero.image', 'image', '4:3'), 'data-lou-ratio="4:3"');
    $live = new View($site, $site->page('home', 'en'));
    $out = $live->image('hero.image', ratio: '16:9');
    check(!str_contains($out, 'data-lou'), 'no editor markers live: ' . $out);
    try {
        $live->image('hero.image', ratio: 'wide');
        check(false, 'a bad ratio fails the build');
    } catch (LouException) {
    }
});
