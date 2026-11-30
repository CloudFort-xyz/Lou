<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Build\LastMod;
use Lou\Content\Seo;
use Lou\Content\Site;
use Lou\Support\Fs;

/** Change the 'seo' block of site/config.php. */
function seo_config(string $root, array $seo): void
{
    $file = "$root/site/config.php";
    $code = (string) file_get_contents($file);
    $block = "    'seo' => [\n";
    foreach ($seo as $k => $v) {
        $block .= '        ' . var_export($k, true) . ' => ' . str_replace("\n", '', var_export($v, true)) . ",\n";
    }
    $code = preg_replace("/    'seo' => \[.*?\n    \],\n/s", str_replace(['\\', '$'], ['\\\\', '\\$'], $block) . "    ],\n", $code, 1, $n);
    check($n === 1, 'the example config should have a seo block');
    file_put_contents($file, $code);
}

test('seo: title pattern, own search engine title, and no site name twice', function () {
    contains(Seo::applyPattern('{page} | {site}', 'About us', 'Example Ltd.'), 'About us | Example Ltd.');
    check(Seo::applyPattern('{page} | {site}', 'Example Ltd. – Home', 'example ltd.') === 'Example Ltd. – Home', 'a title naming the site stays as it is');
    check(Seo::applyPattern('', 'About us', 'Example Ltd.') === 'About us', 'an empty pattern turns it off');
    check(Seo::applyPattern('{site}', 'About us', 'Example Ltd.') === 'About us', 'a pattern without {page} is ignored');

    $root = install();
    editJson("$root/site/content/pages/services/en.json", fn ($d) => $d + ['seo_title' => 'What we do for <you>']);
    (new Builder(new App($root)))->build();
    contains(file_get_contents("$root/public/en/about-us/index.html"), '<title>About us | Example Ltd.</title>');
    contains(file_get_contents("$root/public/rolunk/index.html"), '<title>Rólunk | Példa Kft.</title>', 'the site name is per language');
    contains(file_get_contents("$root/public/en/index.html"), '<title>Example Ltd. – Reliable solutions</title>');
    $services = file_get_contents("$root/public/en/services/index.html");
    contains($services, '<title>What we do for &lt;you&gt;</title>', 'seo_title is used as the whole title, escaped');
    contains($services, '<meta property="og:title" content="What we do for &lt;you&gt;">');
});

test('seo: Open Graph and Twitter tags with the share image, and they can be turned off', function () {
    $root = install();
    (new Builder(new App($root)))->build();
    $about = file_get_contents("$root/public/en/about-us/index.html");
    contains($about, '<meta property="og:url" content="https://example.com/en/about-us/">');
    contains($about, '<meta property="og:site_name" content="Example Ltd.">');
    contains($about, '<meta property="og:image" content="https://example.com/assets/img/share.png">');
    contains($about, '<meta property="og:image:width" content="1200">');
    contains($about, '<meta name="twitter:card" content="summary_large_image">');

    // a page's own image (not SVG) beats the site default; share_image beats both
    Fs::write("$root/site/assets/img/team.png", (string) file_get_contents("$root/site/assets/img/share.png"));
    editJson("$root/site/content/pages/about/en.json", function ($d) {
        $d['fields']['hero']['image'] = ['src' => '/assets/img/team.png', 'alt' => 'Our team', 'width' => 800, 'height' => 420];
        return $d;
    });
    editJson("$root/site/content/pages/contact/en.json", fn ($d) => $d + ['share_image' => '/assets/img/team.png']);
    (new Builder(new App($root)))->build();
    $about = file_get_contents("$root/public/en/about-us/index.html");
    contains($about, 'og:image" content="https://example.com/assets/img/team.png"');
    contains($about, '<meta property="og:image:width" content="800">');
    contains($about, '<meta property="og:image:alt" content="Our team">');
    contains(file_get_contents("$root/public/en/contact/index.html"), 'og:image" content="https://example.com/assets/img/team.png"');

    seo_config($root, ['social_tags' => false]);
    (new Builder(new App($root)))->build();
    $about = file_get_contents("$root/public/en/about-us/index.html");
    check(!str_contains($about, 'og:') && !str_contains($about, 'twitter:'), 'social_tags => false leaves them out');
    contains($about, '<title>About us | Example Ltd.</title>', 'the other settings keep their defaults');
});

test('seo: hidden pages get noindex and leave the sitemap and hreflang', function () {
    $root = install();
    editJson("$root/site/content/pages/services/hu.json", fn ($d) => $d + ['noindex' => true]);
    (new Builder(new App($root)))->build();
    $thanks = file_get_contents("$root/public/en/thank-you/index.html");
    contains($thanks, '<meta name="robots" content="noindex">');
    check(!str_contains($thanks, '<link rel="alternate"'), 'a hidden page has no hreflang links');
    check(!str_contains($thanks, 'application/ld+json'), 'nor structured data');
    check(!str_contains(file_get_contents("$root/public/en/about-us/index.html"), 'name="robots"'), 'other pages stay indexable');

    $servicesEn = file_get_contents("$root/public/en/services/index.html");
    check(!str_contains($servicesEn, '<link rel="alternate" hreflang="hu"'), 'a hidden translation is not named as an alternate');
    check(!str_contains($servicesEn, 'hreflang="x-default"'), 'nor as x-default');

    $map = file_get_contents("$root/public/sitemap.xml");
    check(!str_contains($map, 'thank-you') && !str_contains($map, 'koszonjuk'), 'hidden pages are not in the sitemap');
    check(!str_contains($map, 'https://example.com/szolgaltatasok/'), 'the hidden translation is not in the sitemap');
    contains($map, '<loc>https://example.com/en/services/</loc>');

    // the old "sitemap": false still keeps a page out of the sitemap, without noindex
    editJson("$root/site/content/pages/contact/en.json", fn ($d) => $d + ['sitemap' => false]);
    (new Builder(new App($root)))->build();
    check(!str_contains(file_get_contents("$root/public/sitemap.xml"), '/en/contact/'), 'sitemap: false still works');
    check(!str_contains(file_get_contents("$root/public/en/contact/index.html"), 'name="robots"'), 'and adds no noindex');

    // without base_url, hidden pages still say noindex
    editJson("$root/site/content/pages/about/en.json", fn ($d) => $d + ['noindex' => true]);
    $code = str_replace("'base_url'         => 'https://example.com',", "'base_url' => '',", (string) file_get_contents("$root/site/config.php"));
    file_put_contents("$root/site/config.php", $code);
    (new Builder(new App($root)))->build();
    contains(file_get_contents("$root/public/en/about-us/index.html"), '<meta name="robots" content="noindex">');
});

test('seo: JSON-LD has Organization and WebSite on home pages and breadcrumbs elsewhere, safely encoded', function () {
    $root = install();
    seo_config($root, ['logo' => '/assets/img/share.png', 'same_as' => ['https://www.linkedin.com/company/example', 'javascript:alert(1)']]);
    editJson("$root/site/content/site/en.json", fn ($d) => ['company' => 'Example </script><script>alert(1)</script> Ltd.'] + $d);
    Fs::copyDir("$root/site/content/pages/services", "$root/site/content/pages/consulting");
    editJson("$root/site/content/pages/consulting/en.json", fn ($d) => ['slug' => 'consulting', 'title' => 'Consulting', 'parent' => 'services'] + $d);
    editJson("$root/site/content/pages/consulting/hu.json", fn ($d) => ['slug' => 'tanacsadas', 'title' => 'Tanácsadás', 'parent' => 'services'] + $d);
    (new Builder(new App($root)))->build();

    $ld = function (string $file): array {
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', (string) file_get_contents($file), $m);
        check(isset($m[1]), "$file has no JSON-LD");
        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
    };
    $home = file_get_contents("$root/public/en/index.html");
    check(!str_contains($home, '</script><script>alert'), 'a closing script tag in content must not break out of the JSON-LD block');
    $doc = $ld("$root/public/en/index.html");
    [$org, $web] = $doc['@graph'];
    check($org['@type'] === 'Organization' && $org['name'] === 'Example </script><script>alert(1)</script> Ltd.', json_encode($org));
    check($org['logo'] === 'https://example.com/assets/img/share.png' && $org['email'] === 'info@example.com', json_encode($org));
    check($org['sameAs'] === ['https://www.linkedin.com/company/example'], 'only https profiles are listed');
    check($web['@type'] === 'WebSite' && $web['url'] === 'https://example.com/en/' && $web['inLanguage'] === 'en', json_encode($web));

    $crumbs = $ld("$root/public/en/services/consulting/index.html");
    check($crumbs['@type'] === 'BreadcrumbList', json_encode($crumbs));
    check(array_column($crumbs['itemListElement'], 'item') === ['https://example.com/en/', 'https://example.com/en/services/', 'https://example.com/en/services/consulting/'],
        json_encode($crumbs));
    check(array_column($crumbs['itemListElement'], 'position') === [1, 2, 3], 'positions count from 1');
    check(!str_contains(file_get_contents("$root/public/en/404.html"), 'ld+json'), 'the 404 page has none');

    seo_config($root, ['structured_data' => false]);
    (new Builder(new App($root)))->build();
    check(!str_contains(file_get_contents("$root/public/en/index.html"), 'ld+json'), 'structured_data => false leaves it out');
});

test('seo: sitemap lastmod keeps the date of unchanged pages and moves on change', function () {
    $root = install();
    $app = new App($root);
    touch("$root/site/content/pages/about/en.json", strtotime('2026-01-15 12:00 UTC'));
    $first = LastMod::update([], Site::load($app), '2026-11-30');
    check($first['about|en']['date'] === '2026-01-15', 'the first build uses the file date: ' . json_encode($first['about|en']));
    check(!isset($first['not-found|en']), 'the 404 page has no entry');

    $same = LastMod::update($first, Site::load($app), '2026-12-05');
    check($same['about|en']['date'] === '2026-01-15', 'unchanged pages keep their date');
    editJson("$root/site/content/pages/about/en.json", fn ($d) => ['description' => 'Something new about the team and how we work every day.'] + $d);
    $changed = LastMod::update($same, Site::load($app), '2026-12-05');
    check($changed['about|en']['date'] === '2026-12-05', 'a changed page gets the build date');
    check($changed['about|hu']['date'] === $same['about|hu']['date'], 'its translation keeps its own');

    (new Builder($app))->build();
    check(is_file("$root/var/lastmod.json"), 'live builds keep the state');
    contains(file_get_contents("$root/public/sitemap.xml"), '<lastmod>' . gmdate('Y-m-d') . '</lastmod>');
});

test('seo: the build audit lists what to improve, apart from the warnings', function () {
    $root = install();
    $r = (new Builder(new App($root)))->build();
    check($r['seo'] === [], 'the example site passes: ' . implode(' | ', $r['seo']));

    editJson("$root/site/content/pages/about/en.json", function ($d) {
        unset($d['description']);
        $d['fields']['hero']['image'] = ['src' => '/assets/img/hero.svg', 'alt' => ''];
        $d['fields']['body'] = '<h1>Second heading</h1><p><a href="/en/nowhere/">x</a> <a href="/en/contact/#form">ok</a> <a href="https://example.org/">ext</a></p>';
        return $d;
    });
    editJson("$root/site/content/pages/services/en.json", fn ($d) => ['title' => 'Contact', 'description' => str_repeat('Long text. ', 20)] + $d);
    Fs::write("$root/site/assets/img/huge.jpg", random_bytes(450 * 1024));
    editJson("$root/site/content/pages/contact/en.json", fn ($d) => ['share_image' => '/assets/img/missing.png'] + $d);
    $r = (new Builder(new App($root)))->build();
    $all = implode("\n", $r['seo']);
    contains($all, 'about (en): the page has no description for search engines');
    contains($all, "about (en): image 'hero.image' has no description (alt text)");
    contains($all, 'about (en): links to /en/nowhere/, which doesn\'t exist');
    check(!str_contains($all, '/en/contact/'), 'links to existing pages, with a fragment, are fine: ' . $all);
    check(!str_contains($all, 'example.org'), 'external links are not checked');
    contains($all, "Pages 'contact', 'services' (en) have the same title");
    contains($all, 'services (en): the description is 219 characters long');
    contains($all, 'contact (en): the share image /assets/img/missing.png doesn\'t exist');
    check(!str_contains(implode("\n", $r['warnings']), 'description'), 'suggestions are not build warnings');

    // a layout that prints the plain page title is pointed to $v->head()
    $layout = "$root/site/templates/layout.php";
    file_put_contents($layout, str_replace('<?= $v->head() ?>', '<title><?= $v->title() ?></title>' . "\n" . '<?= $v->seoLinks() ?>', (string) file_get_contents($layout)));
    $r = (new Builder(new App($root)))->build();
    contains(implode("\n", $r['seo']), 'print a <title> without the title pattern: use <?= $v->head() ?>');
    contains(file_get_contents("$root/public/en/contact/index.html"), 'og:url', 'old layouts with seoLinks() still get the new tags');
});

test('seo: preview builds run the audit with the preview prefix and record it for Review', function () {
    $root = install();
    $r = (new Builder(new App($root)))->build(\Lou\View::MODE_PREVIEW, "$root/var/pv", '/_lou/p/abc');
    check($r['seo'] === [], 'links inside the preview resolve: ' . implode(' | ', $r['seo']));
});

test('admin: search engine title and hiding a page are page settings; the editor shows the previews', function () {
    [$admin, , $app] = admin_setup('editor');
    $r = $admin->handle(admin_req('POST', 'meta', ['page' => 'about', 'lang' => 'en', 'seo_title' => '  Our <b>team</b> ', 'noindex' => '1']));
    check($r->status === 200, $r->body);
    $d = Fs::readJson(draft_site($app, 'kliens') . '/content/pages/about/en.json');
    check($d['seo_title'] === 'Our team' && $d['noindex'] === true, json_encode($d));

    $m = body($admin->handle(admin_req('GET', 'meta', [], ['query' => ['page' => 'about', 'lang' => 'en']])));
    check($m['seo']['title'] === 'Our team' && $m['seo']['noindex'] === true, json_encode($m['seo']));
    check($m['seo']['url'] === 'https://example.com/en/about-us/' && $m['seo']['image'] === '/assets/img/share.png' && $m['seo']['image_from'] === 'site', json_encode($m['seo']));

    $admin->handle(admin_req('POST', 'meta', ['page' => 'about', 'lang' => 'en', 'seo_title' => '', 'noindex' => '0']));
    $file = draft_site($app, 'kliens') . '/content/pages/about/en.json';   // a draft back to the live version is dropped
    $d = Fs::readJson(is_file($file) ? $file : $app->siteDir . '/content/pages/about/en.json');
    check(!isset($d['seo_title']) && !isset($d['noindex']), 'clearing removes both keys: ' . json_encode($d));

    $r = $admin->handle(admin_req('GET', 'edit', [], ['query' => ['page' => 'about', 'lang' => 'en'], 'headers' => ['accept' => 'text/html']]));
    contains($r->body, 'id="seo-box"');
    contains($r->body, 'name="seo_title" form="meta-form"');
    contains($r->body, 'data-seo="');
});
