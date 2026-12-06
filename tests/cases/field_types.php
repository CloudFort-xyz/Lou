<?php

declare(strict_types=1);

use Lou\Admin\FileUpload;
use Lou\Admin\ImageProcessor;
use Lou\App;
use Lou\Build\Builder;
use Lou\Content\Embeds;
use Lou\Content\Fields;
use Lou\Content\Workspace;
use Lou\Http\HttpClient;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\Support\Html;

/** oEmbed answers and thumbnails, by URL prefix; anything else is a 404. Records every request. */
final class FakeEmbedHttp implements HttpClient
{
    public array $requests = [];

    /** @param array<string, array{status: int, body: string}> $answers */
    public function __construct(public array $answers = [])
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $this->requests[] = $url;
        foreach ($this->answers as $prefix => $answer) {
            if (str_starts_with($url, $prefix)) {
                return $answer;
            }
        }
        return ['status' => 404, 'body' => ''];
    }
}

function png_bytes(int $w = 480, int $h = 360): string
{
    ob_start();
    imagepng(imagecreatetruecolor($w, $h));
    return (string) ob_get_clean();
}

function fake_mp4(): string
{
    return "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2mp41" . str_repeat("\x00", 64);
}

function fake_pdf(): string
{
    return "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
}

/** The people collection with one field of each new type, a template using the helpers, and files in assets. */
function media_fields_site(string $root): void
{
    collections_site($root);
    editJson("$root/site/collections/people.json", fn ($d) => array_replace_recursive($d, ['base' => 'news', 'template' => 'person', 'fields' => [
        'clip'    => ['type' => 'oembed', 'translate' => false],
        'cv'      => ['type' => 'file', 'accept' => ['pdf']],
        'intro'   => ['type' => 'video', 'translate' => false],
        'snippet' => 'html',
    ]]));
    Fs::write("$root/site/assets/uploads/2026/cv.pdf", fake_pdf() . str_repeat('x', 1500));
    Fs::write("$root/site/assets/uploads/2026/intro.mp4", fake_mp4());
    Fs::write("$root/site/assets/uploads/2026/poster.png", png_bytes(64, 36));
    Fs::writeJson("$root/site/content/entries/people/ann/shared.json", ['fields' => [
        'clip'  => ['url' => 'https://youtu.be/dQw4w9WgXcQ'],
        'intro' => ['src' => '/assets/uploads/2026/intro.mp4', 'poster' => ['src' => '/assets/uploads/2026/poster.png', 'width' => 64, 'height' => 36]],
    ]]);
    editJson("$root/site/content/entries/people/ann/en.json", fn ($d) => array_replace_recursive($d, ['fields' => [
        'cv' => ['src' => '/assets/uploads/2026/cv.pdf', 'label' => 'My CV'],
        'snippet' => '<div class="card" data-x="1"><p onclick="x()">Hi</p><script>alert(1)</script></div>',
    ]]));
    file_put_contents("$root/site/templates/person.php", <<<'PHP'
<?php /** @var Lou\View $v */ $v->layout('layout') ?>
<h1><?= $v->title() ?></h1>
<?= $v->embed('clip') ?>
<?= $v->video('intro', 'intro') ?>
<p class="cv"><?= $v->file('cv') ?> (<?= $v->fileType('cv') ?>, <?= $v->fileSize('cv') ?>)</p>
<div class="snippet"><?= $v->markup('snippet') ?></div>
PHP);
}

test('field types: video, file, oembed and html are checked and cleaned', function () {
    $f = Fields::parse(['v' => 'video', 'f' => ['type' => 'file', 'accept' => ['pdf']], 'o' => ['type' => 'oembed', 'providers' => ['vimeo']], 'h' => 'html'], 'test');
    $exists = fn () => true;
    $ok = $f->check([
        'v' => ['src' => '/assets/uploads/a.mp4', 'poster' => ['src' => '/assets/p.webp']],
        'f' => ['src' => '/assets/uploads/a.pdf', 'label' => 'Price list'],
        'o' => ['url' => 'https://vimeo.com/123456789'],
        'h' => '<div>x</div>',
    ], 'e', $exists);
    check($ok['problems'] === [], json_encode($ok));
    $bad = $f->check([
        'v' => ['src' => '/assets/uploads/a.exe'],
        'f' => ['src' => '/assets/uploads/a.docx'],
        'o' => ['url' => 'https://youtu.be/dQw4w9WgXcQ'],
        'h' => ['x'],
    ], 'e', $exists)['problems'];
    check(count($bad) === 4, json_encode($bad));
    contains(implode(' ', $bad), "'f' must be one of these file types: pdf");
    contains(implode(' ', $bad), "'o' must be from Vimeo");
    $other = $f->check(['v' => ['src' => 'https://example.com/a.mp4'], 'o' => ['url' => 'https://example.com/watch']], 'e', $exists)['problems'];
    contains(implode(' ', $other), 'must point to a file under /assets/');
    contains(implode(' ', $other), 'must be a YouTube, Vimeo, Spotify or SoundCloud address');

    $clean = $f->clean(['o' => ' https://vimeo.com/123456789 ', 'h' => '<section class="x"><script>1</script><p style="color:red">a</p></section>',
        'f' => ['src' => '/assets/a.pdf', 'label' => ' <b>Price</b>  list ']]);
    check($clean['o'] === ['url' => 'https://vimeo.com/123456789'], 'an address alone becomes {url}: ' . json_encode($clean['o']));
    check($clean['h'] === '<section class="x"><p>a</p></section>', 'html sanitised: ' . $clean['h']);
    check($clean['f']['label'] === 'Price list', 'file labels are plain text');

    foreach ([['type' => 'text', 'accept' => ['pdf']], ['type' => 'file', 'accept' => ['php']], ['type' => 'oembed', 'providers' => ['tiktok']], ['type' => 'video', 'providers' => ['youtube']]] as $def) {
        try {
            Fields::parse(['x' => $def], 'test');
            check(false, 'accepted ' . json_encode($def));
        } catch (LouException) {
        }
    }
    check(array_keys(FileUpload::VIDEO) === Fields::VIDEO_TYPES && array_keys(FileUpload::FILES) === Fields::FILE_TYPES, 'upload allow-lists match the field types');
});

test('field types: html fields keep layout markup but never scripts, styles, frames, forms or unsafe URLs', function () {
    $out = Html::markup('<figure class="hero" id="top" data-id="7" aria-label="x" data-lou-field="t"><picture><source srcset="/assets/a.webp 1x, https://cdn.example.com/b.webp 2x" type="image/webp">'
        . '<img src="/assets/a.jpg" alt="A" width="10" height="5" onerror="x()" style="border:0"></picture><figcaption>Cap</figcaption></figure>'
        . '<iframe src="https://example.com"></iframe><form action="/x"><input name="a"></form><style>p{}</style>'
        . '<a href="javascript:alert(1)">bad</a><a href="/ok" target="_blank" data-embed="https://example.com/x">ok</a><img src="data:image/png;base64,AAA" alt="d"><svg><script>1</script></svg>'
        . '<details open><summary>More</summary><table><tr><td colspan="2">c</td></tr></table></details>');
    contains($out, '<figure class="hero" id="top" data-id="7" aria-label="x">');
    contains($out, '<source srcset="/assets/a.webp 1x, https://cdn.example.com/b.webp 2x" type="image/webp">');
    contains($out, '<img src="/assets/a.jpg" alt="A" width="10" height="5">');
    contains($out, '<a>bad</a>');
    contains($out, '<a href="/ok" target="_blank" rel="noopener noreferrer">ok</a>');
    contains($out, '<img alt="d">');
    contains($out, '<details open><summary>More</summary><table><tr><td colspan="2">c</td></tr></table></details>');
    foreach (['iframe', '<form', '<input', '<style', 'onerror', 'style=', 'javascript:', 'data-lou', 'data-embed', '<svg', '<script'] as $no) {
        check(!str_contains($out, $no), "$no removed: $out");
    }
    check(Html::sanitise('<div class="card"><p>x</p></div>') === '<p>x</p>', 'rich text keeps its small allow-list');
});

test('field types: embed addresses of YouTube, Vimeo, Spotify and SoundCloud are recognised', function () {
    $yt = Embeds::parse('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=42s');
    check($yt['provider'] === 'youtube' && $yt['frame'] === 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1&start=42', json_encode($yt));
    foreach (['https://youtu.be/dQw4w9WgXcQ', 'https://m.youtube.com/shorts/dQw4w9WgXcQ', 'https://www.youtube.com/embed/dQw4w9WgXcQ'] as $u) {
        check((Embeds::parse($u)['id'] ?? '') === 'dQw4w9WgXcQ', $u);
    }
    check(Embeds::parse('https://vimeo.com/123456789/abcdef1234')['frame'] === 'https://player.vimeo.com/video/123456789?dnt=1&autoplay=1&h=abcdef1234', 'unlisted vimeo');
    check(Embeds::parse('https://open.spotify.com/intl-de/track/4uLU6hMCjMI75M1A2tKUQC')['frame'] === 'https://open.spotify.com/embed/track/4uLU6hMCjMI75M1A2tKUQC', 'spotify');
    check(str_starts_with(Embeds::parse('https://soundcloud.com/acme/song')['frame'], 'https://w.soundcloud.com/player/?url=https%3A%2F%2Fsoundcloud.com%2Facme%2Fsong'), 'soundcloud');
    foreach (['https://example.com/watch?v=dQw4w9WgXcQ', 'javascript:alert(1)', 'https://www.youtube.com/watch?v=short', 'https://youtu.be/dQw4w9WgXcQ"onload', 'https://vimeo.com/about'] as $u) {
        check(Embeds::parse($u) === null, "not an embed: $u");
    }
});

test('field types: templates print players, videos, file links and html; live builds allow only the players in use', function () {
    $root = install();
    media_fields_site($root);
    $http = new FakeEmbedHttp([
        'https://www.youtube.com/oembed' => ['status' => 200, 'body' => json_encode(['title' => 'Our <b>story</b>', 'width' => 200, 'height' => 113, 'thumbnail_url' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg'])],
        'https://i.ytimg.com/' => ['status' => 200, 'body' => png_bytes()],
    ]);
    $r = (new Builder(new App($root), $http))->build();
    $html = (string) file_get_contents("$root/public/en/news/ann/index.html");
    preg_match('#/assets/embeds/([a-f0-9]{16}\.\w+)#', $html, $m);
    check(isset($m[1]) && is_file("$root/public/assets/embeds/{$m[1]}"), 'the thumbnail is in the build: ' . $html);
    contains($html, '<figure class="embed embed-youtube"><a class="embed-link" href="https://www.youtube.com/watch?v=dQw4w9WgXcQ" data-embed="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1" data-embed-title="Our story" data-embed-width="200" data-embed-height="113">');
    contains($html, '<span class="embed-play">Our story</span></a></figure>');
    contains($html, 'embed.js" defer></script>');
    contains($html, '<video controls preload="metadata" playsinline poster="/assets/uploads/2026/poster.png?v=');
    contains($html, 'width="64" height="36" class="intro"><source src="/assets/uploads/2026/intro.mp4?v=');
    contains($html, 'type="video/mp4">');
    contains($html, '>My CV</a> (PDF, 1.5 KB)');
    contains($html, '<div class="snippet"><div class="card" data-x="1"><p>Hi</p></div></div>');
    check(!str_contains($html, 'alert(1)'), 'no script from the html field');
    contains((string) file_get_contents("$root/public/.htaccess"), 'https://www.youtube-nocookie.com', 'frame-src for the player');
    check(!str_contains((string) file_get_contents("$root/public/.htaccess"), 'player.vimeo.com'), 'only providers in use');
    check(is_file("$root/public/_lou/embed.js") || is_file("$root/public/" . (new App($root))->config['endpoint_dir'] . '/embed.js'), 'embed.js is published');
    check(!str_contains((string) file_get_contents("$root/public/en/news/new-office/index.html"), 'embed.js'), 'pages without embeds skip the script');
    check($r['warnings'] === [] || !preg_grep('/Embedded/', $r['warnings']), json_encode($r['warnings']));

    // cached: the next build asks nobody
    $again = new FakeEmbedHttp();
    (new Builder(new App($root), $again))->build();
    check($again->requests === [], 'cached: ' . json_encode($again->requests));
    contains((string) file_get_contents("$root/public/en/news/ann/index.html"), 'data-embed-title="Our story"');

    // the entry's own title wins
    editJson("$root/site/content/entries/people/ann/shared.json", fn ($d) => array_replace_recursive($d, ['fields' => ['clip' => ['title' => 'Watch Ann']]]));
    (new Builder(new App($root), $again))->build();
    contains((string) file_get_contents("$root/public/en/news/ann/index.html"), '<span class="embed-play">Watch Ann</span>');
});

test('field types: an embed whose details cannot be fetched is a plain link and a warning, tried again later', function () {
    $root = install();
    media_fields_site($root);
    editJson("$root/site/content/entries/people/ann/shared.json", fn ($d) => array_replace_recursive($d, ['fields' => ['clip' => ['url' => 'https://vimeo.com/123456789']]]));
    $r = (new Builder(new App($root), new FakeEmbedHttp()))->build();
    check((bool) preg_grep('/Embedded Vimeo address https:\/\/vimeo.com\/123456789: the title and thumbnail could not be fetched/', $r['warnings']), json_encode($r['warnings']));
    $html = (string) file_get_contents("$root/public/en/news/ann/index.html");
    contains($html, 'data-embed="https://player.vimeo.com/video/123456789?dnt=1&amp;autoplay=1"');
    contains($html, '<span class="embed-play">Vimeo</span>');
    $later = new FakeEmbedHttp();
    (new Builder(new App($root), $later))->build();
    check($later->requests === [], 'not asked again right away');
    // a thumbnail from a host that isn't the provider's is not downloaded
    $root2 = install();
    media_fields_site($root2);
    $evil = new FakeEmbedHttp(['https://www.youtube.com/oembed' => ['status' => 200, 'body' => json_encode(['title' => 'T', 'thumbnail_url' => 'https://example.com/x.png'])]]);
    (new Builder(new App($root2), $evil))->build();
    check(!in_array('https://example.com/x.png', $evil->requests, true), 'foreign thumbnail host refused');
});

test('field types: the entry form uploads videos and files to the draft and refuses other kinds of files', function () {
    [$admin, $app] = entry_admin();
    media_fields_site($app->root);
    $form = html_get($admin, 'entry', ['collection' => 'people', 'id' => 'ann', 'lang' => 'en']);
    foreach (['name="f[clip][url]"', 'name="file__cv"', 'accept=".pdf"', 'name="file__intro"', 'name="file__intro__poster"', 'name="f[snippet]"'] as $needle) {
        contains($form->body, $needle);
    }
    $tmp = fn (string $bytes) => tap_file($bytes);
    $r = html_post($admin, 'entry', ['collection' => 'people', 'id' => 'ann', 'lang' => 'en', 'title' => 'Ann Example',
        'f' => ['role' => 'Editor', 'cv' => ['label' => 'CV 2026'], 'clip' => ['url' => 'https://vimeo.com/123456789', 'title' => ''], 'intro' => [], 'snippet' => '<div>x</div>']],
        ['file__cv' => ['name' => 'Ann CV.pdf', 'tmp_name' => $tmp(fake_pdf()), 'error' => UPLOAD_ERR_OK],
         'file__intro' => ['name' => 'Intro.mp4', 'tmp_name' => $tmp(fake_mp4()), 'error' => UPLOAD_ERR_OK],
         'file__intro__poster' => ['name' => 'Cover.png', 'tmp_name' => $tmp(png_bytes(80, 45)), 'error' => UPLOAD_ERR_OK]]);
    check($r->status === 303, $r->body);
    $draft = draft_site($app) . '/content/entries/people/ann';
    $cv = Fs::readJson("$draft/en.json")['fields']['cv'];
    check(preg_match('#^/assets/uploads/\d{4}/ann-cv-[0-9a-f]{8}\.pdf$#', $cv['src']) === 1 && $cv['label'] === 'CV 2026' && $cv['size'] === strlen(fake_pdf()), json_encode($cv));
    check(is_file(draft_site($app) . $cv['src']), 'the pdf is in the draft');
    $shared = Fs::readJson("$draft/shared.json")['fields'];
    check(str_ends_with($shared['intro']['src'], '.mp4') && str_ends_with($shared['intro']['poster']['src'], '.webp') && $shared['intro']['poster']['width'] === 80, json_encode($shared['intro']));
    check($shared['clip'] === ['url' => 'https://vimeo.com/123456789'], json_encode($shared['clip']));

    // a script renamed to .pdf, and a type the field doesn't accept
    foreach ([['evil.pdf', '<?php echo 1; ?>', "doesn't look like a .pdf file"], ['notes.docx', 'x', 'not allowed here']] as [$name, $bytes, $msg]) {
        $bad = html_post($admin, 'entry', ['collection' => 'people', 'id' => 'ann', 'lang' => 'en', 'title' => 'Ann Example', 'f' => ['role' => 'Editor', 'cv' => ['src' => $cv['src']]]],
            ['file__cv' => ['name' => $name, 'tmp_name' => $tmp($bytes), 'error' => UPLOAD_ERR_OK]]);
        check($bad->status !== 303, "$name refused");
        contains(html_entity_decode($bad->body, ENT_QUOTES | ENT_HTML5), $msg);
    }
    check(Fs::readJson("$draft/en.json")['fields']['cv']['src'] === $cv['src'], 'the old file stays');
});

function tap_file(string $bytes): string
{
    $f = sys_get_temp_dir() . '/lou-ft-' . bin2hex(random_bytes(4));
    file_put_contents($f, $bytes);
    return $f;
}

test('field types: uploads can replace a file in place, only under uploads and with the same type', function () {
    $site = sys_get_temp_dir() . '/lou-rep-' . bin2hex(random_bytes(3));
    $up = new FileUpload();
    $first = $up->process(tap_file(fake_pdf()), 'list.pdf', $site);
    $again = $up->process(tap_file(fake_pdf() . '% v2'), 'new list.pdf', $site, 'file', $first['src']);
    check($again['src'] === $first['src'] && str_ends_with((string) file_get_contents($site . $first['src']), '% v2'), 'same address, new content');
    foreach ([['list.docx', $first['src']], ['x.pdf', '/assets/css/site.pdf'], ['x.pdf', '/assets/uploads/../config.pdf']] as [$name, $path]) {
        try {
            $up->process(tap_file(fake_pdf()), $name, $site, 'file', $path);
            check(false, "replaced $path with $name");
        } catch (LouException) {
        }
    }
    $img = (new ImageProcessor())->process(tap_file(png_bytes(20, 10)), 'a.png', $site);
    $img2 = (new ImageProcessor())->process(tap_file(png_bytes(30, 15)), 'b.png', $site, $img['src']);
    check($img2['src'] === $img['src'] && $img2['width'] === 30, 'images replace in place too');
    try {
        $up->process(tap_file(fake_mp4()), 'clip.mp4', $site, 'file');
        check(false, 'a video is not a download');
    } catch (LouException $e) {
        contains($e->getMessage(), 'not allowed');
    }
});

test('field types: assistants upload videos and files over MCP', function () {
    [$mcp, $token, $app] = bridge_setup();
    $r = call_tool($mcp, $token, 'upload_site_file', ['filename' => 'Price list.pdf', 'data_base64' => base64_encode(fake_pdf())]);
    check($r['isError'] === false, $r['content'][0]['text']);
    $res = json_decode($r['content'][0]['text'], true);
    check(str_ends_with($res['src'], '.pdf') && $res['type'] === 'pdf' && is_file(Workspace::draft($app, 'llm:Claude test')->siteDir() . $res['src']), json_encode($res));
    contains($res['note'], 'in a file field');
    $v = json_decode(call_tool($mcp, $token, 'upload_site_file', ['filename' => 'intro.mp4', 'data_base64' => base64_encode(fake_mp4())])['content'][0]['text'], true);
    contains($v['note'], 'in a video field');
    check(call_tool($mcp, $token, 'upload_site_file', ['filename' => 'x.html', 'data_base64' => base64_encode('<html></html>')])['isError'] === true, 'markup refused');
    check(call_tool($mcp, $token, 'upload_site_file', ['filename' => 'x.svg', 'data_base64' => base64_encode('<svg/>')])['isError'] === true, 'svg refused');
});
