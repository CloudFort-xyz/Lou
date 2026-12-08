<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Content\ContentStore;
use Lou\Support\Fs;
use Lou\Support\Html;
use Lou\View;

// Rich text from the editors (rich.js): lines typed in a browser, pasted documents, and links to pages by id.

test('rich text: lines typed as <div> become paragraphs instead of running together', function () {
    check(Html::sanitise('Line one<div>Line two</div><div>Line three</div>') === '<p>Line one</p><p>Line two</p><p>Line three</p>', 'divs');
    check(Html::sanitise('<b>One</b><div><b>Two<br>soft</b></div>') === '<p><b>One</b></p><p><b>Two<br>soft</b></p>', 'formatting and line breaks stay');
    check(Html::sanitise('<div><p>Kept</p><ul><li>a</li></ul></div>') === '<p>Kept</p><ul><li>a</li></ul>', 'a div around blocks is unwrapped');
    check(Html::sanitise('Text<p>Next</p>tail<br>') === '<p>Text</p><p>Next</p><p>tail</p>', 'loose text next to a paragraph gets its own');
    check(Html::sanitise('Just text with <b>bold</b>') === 'Just text with <b>bold</b>', 'text without blocks stays inline (the template may wrap it in <p>)');
    check(Html::sanitise("<p>a</p>\n<p>b</p>") === "<p>a</p>\n<p>b</p>", 'whitespace between paragraphs is not a paragraph');
});

test('rich text: empty formatting, empty paragraphs and bare spans go', function () {
    check(Html::sanitise('<b style="font-weight:normal" id="docs-internal-guid-1"><p dir="ltr"><span style="font-weight:400">Hello</span></p></b>') === '<p>Hello</p>', 'a pasted document wrapper');
    check(Html::sanitise('<p>x<b> </b>y</p><p><br></p><p></p>') === '<p>x y</p>', 'empty bold keeps its space, empty paragraphs go');
    check(Html::sanitise('<p><ul><li>a</li></ul></p>') === '<ul><li>a</li></ul>', 'a list the browser put in a paragraph');
    check(Html::sanitise('<code class="language-sh"><span class="hl-x">a</span><span>b</span></code>') === '<code class="language-sh"><span class="hl-x">a</span>b</code>', 'highlighting spans stay');
});

test('rich text: links to pages by id are kept, other unusable addresses go', function () {
    $out = Html::sanitise('<p><a href="page:contact">a</a> <a href="page:news/launch#top">b</a> <a href="page:tax:term">c</a> <a href="page:bad id">d</a> <a href="contact/">e</a> <a href="www.example.com">f</a></p>');
    contains($out, '<a href="page:contact">a</a>');
    contains($out, '<a href="page:news/launch#top">b</a>');
    contains($out, '<a href="page:tax:term">c</a>');
    contains($out, '<a>d</a> <a>e</a> <a>f</a>', "unusable addresses go: $out");
    contains(Html::markup('<a href="page:contact">x</a>'), 'href="page:contact"', 'HTML fields too');
});

test('rich text: a page link shows the page address in each language, follows a slug change, and in the editor keeps the id', function () {
    $root = install();
    $app = new App($root);
    $store = new ContentStore($app);
    $store->setField('about', 'en', 'body', 'html', '<p>Write to <a href="page:contact">us</a> or see <a href="page:contact#map">the map</a>.</p>');
    $store->setField('about', 'hu', 'body', 'html', '<p>Írjon <a href="page:contact">nekünk</a>.</p>');
    $r = (new Builder($app))->build();
    check($r['warnings'] === [] || !preg_grep('/links to page/', $r['warnings']), 'no warning for existing pages');
    contains((string) file_get_contents("$root/public/en/about-us/index.html"), '<a href="/en/contact/">us</a>');
    contains((string) file_get_contents("$root/public/en/about-us/index.html"), '<a href="/en/contact/#map">the map</a>');
    contains((string) file_get_contents("$root/public/rolunk/index.html"), '<a href="/kapcsolat/">nekünk</a>');

    editJson("$root/site/content/pages/contact/en.json", function (array $d): array { $d['slug'] = 'write-to-us'; return $d; });
    (new Builder($app))->build();
    contains((string) file_get_contents("$root/public/en/about-us/index.html"), '<a href="/en/write-to-us/">us</a>', 'follows the new slug');

    $out = "$root/var/edit-preview";
    (new Builder($app))->build(View::MODE_EDIT, $out);
    contains((string) file_get_contents("$out/en/about-us/index.html"), '<a href="/en/write-to-us/" data-lou-page="contact">us</a>', 'the editor knows it is a page link');
});

test('rich text: a link to a missing page is left out with a build warning, and the editor still keeps the id', function () {
    $root = install();
    $app = new App($root);
    (new ContentStore($app))->setField('about', 'en', 'body', 'html', '<p>See <a href="page:gone">the old page</a>.</p>');
    $r = (new Builder($app))->build();
    check((bool) preg_grep("/'about' \\(en\\).*'body'.*page 'gone'/", $r['warnings']), 'warning: ' . implode(' | ', $r['warnings']));
    $html = (string) file_get_contents("$root/public/en/about-us/index.html");
    contains($html, 'See <a>the old page</a>.');
    check(!str_contains($html, 'page:gone'), 'no page: address on the live site');
    $out = "$root/var/edit-preview";
    (new Builder($app))->build(View::MODE_EDIT, $out);
    contains((string) file_get_contents("$out/en/about-us/index.html"), '<a href="#" data-lou-page="gone">the old page</a>');
});

test('rich text: the link dialog lists the draft\'s pages and entries of the page language', function () {
    [$admin] = admin_setup();
    $res = $admin->handle(admin_req('GET', 'link-pages', [], ['query' => ['lang' => 'en']]));
    check($res->status === 200, "status {$res->status}");
    $data = json_decode($res->body, true);
    check($data['ok'] === true && $data['lang'] === 'en', 'ok');
    $ids = array_column($data['pages'], 'id');
    check(in_array('home', $ids, true) && in_array('contact', $ids, true), 'pages: ' . implode(', ', $ids));
    check(!in_array('not-found', $ids, true), 'not the 404 page');
    $contact = $data['pages'][array_search('contact', $ids, true)];
    check($contact['title'] === 'Contact' && $contact['path'] === '/en/contact/' && $contact['group'] === '', 'contact: ' . json_encode($contact));
    $hu = json_decode($admin->handle(admin_req('GET', 'link-pages', [], ['query' => ['lang' => 'xx']]))->body, true);
    check($hu['lang'] === 'hu', 'an unknown language falls back to the default');
});

test('rich text: the page editor opens rich text in the sidebar, and its preview loads the shared editor', function () {
    [$admin, , $app] = admin_setup();
    $html = $admin->handle(admin_req('GET', 'edit', [], ['query' => ['page' => 'about', 'lang' => 'en'], 'headers' => ['accept' => 'text/html']]))->body;
    contains($html, 'id="text-box"');
    contains($html, 'id="text-done"');
    check(strpos($html, '/rich.js"') < strpos($html, '/admin-editor.js"'), 'rich.js loads before the editor');
    $found = false;
    foreach (glob((new \Lou\Admin\Previews($app))->baseDir() . '/*/en/about-us/index.html') ?: [] as $f) {
        $p = (string) file_get_contents($f);
        $found = $found || (str_contains($p, '/rich.js" defer></script><script src="') && str_contains($p, '/editor.js"'));
    }
    check($found, 'the edit preview loads rich.js before editor.js');
});
