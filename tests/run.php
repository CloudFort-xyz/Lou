<?php

declare(strict_types=1);

/**
 * Dependency-free test runner: php tests/run.php [part of a test name, to run only matching tests] [--jobs=N]
 * Each test gets a fresh copy of the example site in a temp install root.
 *
 * Tests run in several PHP processes at once, one per CPU core (--jobs=1 runs them all in this process,
 * one after the other). Each process takes every Nth test, so a test must not depend on one that ran before it.
 */

use Lou\App;
use Lou\Backup\Backup;
use Lou\Build\Builder;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\Support\Html;
use Lou\View;

require dirname(__DIR__) . '/src/autoload.php';

$tests = [];
$failures = 0;

// Lou must run warning-free on every supported PHP version (8.3 to 8.6), so any warning, notice or
// deprecation that isn't silenced with @ fails the test that caused it.
error_reporting(E_ALL);
set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) {
        return false; // silenced with @
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

function test(string $name, callable $fn): void
{
    $GLOBALS['tests'][$name] = $fn;
}

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function contains(string $haystack, string $needle, string $msg = ''): void
{
    check(str_contains($haystack, $needle), $msg ?: "Expected to find: $needle");
}

/** Fresh install root with a copy of the example site. */
function install(): string
{
    $root = sys_get_temp_dir() . '/lou-test-' . bin2hex(random_bytes(4));
    register_shutdown_function(fn () => Fs::removeDir($root));
    Fs::copyDir(dirname(__DIR__) . '/site', "$root/site");
    return $root;
}

function editJson(string $file, callable $fn): void
{
    Fs::writeJson($file, $fn(Fs::readJson($file)));
}

// ------------------------------------------------------------------------- tests

test('a PHP deprecation or warning fails the test that raised it', function () {
    try {
        trigger_error('old API', E_USER_DEPRECATED);
    } catch (ErrorException $e) {
        check($e->getSeverity() === E_USER_DEPRECATED, 'deprecation turned into an exception');
        check(@file_get_contents('/nonexistent/lou') === false, '@ still silences a warning');
        return;
    }
    throw new RuntimeException('a deprecation did not fail the test');
});

test('builds every page in both languages with pretty URLs', function () {
    $root = install();
    $r = (new Builder(new App($root)))->build();
    check($r['pages'] === 14, "expected 14 pages, got {$r['pages']}");
    foreach (['index.html', 'rolunk/index.html', 'kapcsolat/index.html', 'en/index.html',
              'en/about-us/index.html', 'en/contact/index.html', '404.html', 'en/404.html',
              'sitemap.xml', 'robots.txt', '.htaccess', 'en/.htaccess', 'assets/css/site.css', '_lou/.htaccess'] as $f) {
        check(is_file("$root/public/$f"), "missing public/$f");
    }
});

test('escapes text, sanitises rich text, adds lang + hreflang', function () {
    $root = install();
    (new Builder(new App($root)))->build();
    $en = file_get_contents("$root/public/en/index.html");
    contains($en, '<html lang="en">');
    contains($en, 'Simple, fast &amp; secure');
    contains($en, 'hreflang="hu" href="https://example.com/"');
    contains($en, 'hreflang="x-default"');
    $hu = file_get_contents("$root/public/rolunk/index.html");
    contains($hu, 'Árvíztűrő tükörfúrógép', 'UTF-8 content must survive');
    contains($hu, 'href="/en/about-us/"', 'language switcher links to the same page');
    check(!str_contains($en, 'data-lou-field'), 'live build must not contain editor markers');
});

test('edit previews carry editor markers and noindex', function () {
    $root = install();
    $out = "$root/var/preview";
    (new Builder(new App($root)))->build(View::MODE_EDIT, $out);
    contains(file_get_contents("$out/index.html"), 'data-lou-field="hero.title"');
    contains(file_get_contents("$out/robots.txt"), 'Disallow: /');
    contains(file_get_contents("$out/.htaccess"), 'X-Robots-Tag');
    check(!is_file("$root/var/manifest.json"), 'preview must not touch the live manifest');
});

test('children() lists child pages of the current language, sorted by order then title, escaped', function () {
    $root = install();
    foreach (['b' => [2, 'Bé <b>'], 'a' => [1, 'A job'], 'c' => [1, 'Ce job']] as $id => [$order, $title]) {
        foreach (['hu', 'en'] as $lang) {
            if ($id === 'c' && $lang === 'en') {
                continue;   // missing translations are skipped, not fatal
            }
            Fs::writeJson("$root/site/content/pages/job-$id/$lang.json", ['title' => $title, 'slug' => "job-$id",
                'parent' => 'about', 'order' => $order, 'template' => 'page', 'fields' => ['hero' => ['title' => $title], 'place' => 'Pécs']]);
        }
    }
    Fs::write("$root/site/templates/page.php", '<?php /** @var Lou\View $v */ $v->layout("layout") ?>'
        . '<?php foreach ($v->children() as $c): ?><a href="<?= $c["url"] ?>"><?= $c["title"] ?>|<?= $v->e($c["fields"]["place"]) ?></a><?php endforeach ?>');
    (new Builder(new App($root)))->build();
    $hu = file_get_contents("$root/public/rolunk/index.html");
    contains($hu, '<a href="/rolunk/job-a/">A job|Pécs</a><a href="/rolunk/job-c/">Ce job|Pécs</a><a href="/rolunk/job-b/">Bé &lt;b&gt;|Pécs</a>');
    $en = file_get_contents("$root/public/en/about-us/index.html");
    check(!str_contains($en, 'job-c') && str_contains($en, '/en/about-us/job-a/'), 'English lists only English pages');
});

test('html sanitiser strips scripts, handlers and js: links', function () {
    $out = Html::sanitise('<p onclick="x()">Hi <script>alert(1)</script><a href="javascript:alert(1)">x</a><a href="/ok" target="_blank">ok</a><img src=x onerror=alert(1)></p>');
    check(!str_contains($out, 'script') && !str_contains($out, 'onclick') && !str_contains($out, 'onerror'), "unsafe output: $out");
    check(!str_contains($out, 'javascript:'), "js link kept: $out");
    contains($out, 'rel="noopener noreferrer"');
    contains(Html::sanitise('<p>Árvíz</p>'), 'Árvíz');
});

test('html sanitiser keeps code samples and simple tables', function () {
    $code = Html::sanitise("<pre><code>php lou build\n  --root=.</code></pre><p>Run <code>php lou check</code>.</p><hr>");
    contains($code, "<pre><code>php lou build\n  --root=.</code></pre>", "code block lost: $code");
    contains($code, '<code>php lou check</code>');
    contains($code, '<hr>');
    $table = Html::sanitise('<table class="x" style="color:red"><thead><tr><th scope="col" onclick="x()">A</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>');
    contains($table, '<table><thead><tr><th scope="col">A</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>', "table: $table");
});

test('html sanitiser keeps syntax highlighting classes and nothing else', function () {
    $out = Html::sanitise('<pre><code class="language-sh evil"><span class="hl-comment">#</span> <span class="hl-string x" style="color:red">a</span><span class="big">b</span></code></pre><p class="hl-key">p</p>');
    contains($out, '<code class="language-sh">', "language class: $out");
    contains($out, '<span class="hl-comment">#</span>');
    contains($out, '<span class="hl-string">a</span>', "token class: $out");
    contains($out, '</span>b</code>', "a span whose class goes has nothing left to say and is unwrapped: $out");
    contains($out, '<p>p</p>', "class on p kept: $out");
});

test('renaming a slug creates a redirect, renaming back removes it', function () {
    $root = install();
    $build = fn () => (new Builder(new App($root)))->build();
    $build();
    editJson("$root/site/content/pages/about/hu.json", fn ($d) => ['slug' => 'cegunkrol'] + $d);
    $r = $build();
    check(count($r['redirects']['moved']) === 1, 'one move expected');
    check(is_file("$root/public/cegunkrol/index.html"), 'new URL built');
    $ht = file_get_contents("$root/public/.htaccess");
    contains($ht, 'RedirectMatch 301 "^/rolunk/?$" "/cegunkrol/"');
    contains(file_get_contents("$root/public/rolunk/index.html"), 'http-equiv="refresh"', 'static fallback for non-Apache hosts');
    $entries = Fs::readJson("$root/site/redirects.json");
    check($entries[0]['to'] === ['page' => 'about', 'lang' => 'hu'], 'redirect targets the page id');

    // rename again: the old redirect follows the page (no chains)
    editJson("$root/site/content/pages/about/hu.json", fn ($d) => ['slug' => 'rolunk-uj'] + $d);
    $build();
    $ht = file_get_contents("$root/public/.htaccess");
    contains($ht, '"^/rolunk/?$" "/rolunk-uj/"');
    contains($ht, '"^/cegunkrol/?$" "/rolunk-uj/"');

    // back to the original: that redirect must disappear
    editJson("$root/site/content/pages/about/hu.json", fn ($d) => ['slug' => 'rolunk'] + $d);
    $build();
    check(!str_contains(file_get_contents("$root/public/.htaccess"), '"^/rolunk/?$"'), 'redirect from a live URL must be removed');
});

test('moving a page under a parent redirects its old URL', function () {
    $root = install();
    $build = fn () => (new Builder(new App($root)))->build();
    $build();
    editJson("$root/site/content/pages/contact/en.json", fn ($d) => ['parent' => 'about'] + $d);
    $build();
    contains(file_get_contents("$root/public/.htaccess"), '"^/en/contact/?$" "/en/about-us/contact/"');
});

test('deleting a page redirects to home and warns', function () {
    $root = install();
    $build = fn () => (new Builder(new App($root)))->build();
    $build();
    Fs::removeDir("$root/site/content/pages/services");
    file_put_contents("$root/site/menu.json", '["home", "about", "contact"]');
    $r = $build();
    check(count($r['redirects']['gone']) === 2, 'two removed URLs expected');
    check((bool) array_filter($r['warnings'], fn ($w) => str_contains($w, "Removed page 'services'")), 'warning expected');
    contains(file_get_contents("$root/public/.htaccess"), '"^/en/services/?$" "/en/"');
});

test('invalid content fails the build and leaves the live site untouched', function () {
    $root = install();
    (new Builder(new App($root)))->build();
    $before = file_get_contents("$root/public/index.html");
    file_put_contents("$root/site/menu.json", '["home", "nope"]');
    try {
        (new Builder(new App($root)))->build();
        check(false, 'build should have failed');
    } catch (LouException $e) {
        contains($e->getMessage(), "unknown page 'nope'");
    }
    check(file_get_contents("$root/public/index.html") === $before, 'live site changed');
    check(glob("$root/.lou-tmp-*") === [], 'temp dir left behind');
});

test('unknown page id in a template link fails the build', function () {
    $root = install();
    file_put_contents("$root/site/templates/page.php", '<?php $v->layout("layout") ?><a href="<?= $v->url("missing") ?>">x</a>');
    try {
        (new Builder(new App($root)))->build();
        check(false, 'build should have failed');
    } catch (LouException $e) {
        contains($e->getMessage(), "unknown page 'missing'");
    }
});

test('previous builds are archived for rollback', function () {
    $root = install();
    $b = new Builder(new App($root));
    $b->build();
    $b->build();
    check(count(glob("$root/var/builds/before-*") ?: []) === 1, 'one archived build expected');
});

test('backup + restore round-trips content, UTF-8 names and the database', function () {
    $root = install();
    $app = new App($root);
    file_put_contents("$root/site/assets/img/árvíztűrő tükör.txt", 'ő');
    Fs::ensureDir("$root/var");
    $pdo = new PDO("sqlite:$root/var/lou.sqlite");
    $pdo->exec('CREATE TABLE t (v TEXT); INSERT INTO t VALUES (\'eredeti\')');
    $pdo = null;

    $file = (new Backup($app))->create();
    check(is_file($file), 'backup file missing');

    // damage things
    editJson("$root/site/content/pages/about/hu.json", fn ($d) => ['title' => 'ELRONTVA'] + $d);
    unlink("$root/site/assets/img/árvíztűrő tükör.txt");
    (new PDO("sqlite:$root/var/lou.sqlite"))->exec("UPDATE t SET v = 'rossz'");

    $safety = (new Backup($app))->restore($file);
    check(is_file($safety), 'safety backup missing');
    check(Fs::readJson("$root/site/content/pages/about/hu.json")['title'] === 'Rólunk', 'content not restored');
    check(is_file("$root/site/assets/img/árvíztűrő tükör.txt"), 'UTF-8 file name not restored');
    $v = (new PDO("sqlite:$root/var/lou.sqlite"))->query('SELECT v FROM t')->fetchColumn();
    check($v === 'eredeti', "database not restored ($v)");
});

test('encrypted backups need the password and include secrets', function () {
    $root = install();
    $app = new App($root);
    file_put_contents("$root/.env.php", "<?php return ['smtp_pass' => 'titok'];");
    $file = (new Backup($app))->create(null, 'jelszó');
    $zip = new ZipArchive();
    $zip->open($file);
    check($zip->locateName('.env.php') !== false, '.env.php should be included');
    check($zip->statName('site/config.php')['encryption_method'] === ZipArchive::EM_AES_256, 'not encrypted');
    $zip->close();
    try {
        (new Backup($app))->restore($file);
        check(false, 'restore without password should fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'password');
    }
    try {
        (new Backup($app))->restore($file, 'wrong');
        check(false, 'restore with wrong password should fail');
    } catch (LouException) {
    }
    (new Backup($app))->restore($file, 'jelszó');

    $plain = (new Backup($app))->create();
    $zip->open($plain);
    check($zip->locateName('.env.php') === false, 'secrets must be excluded without a password');
    $zip->close();
});

test('tampered backups are rejected', function () {
    $root = install();
    $app = new App($root);
    $file = (new Backup($app))->create();
    $zip = new ZipArchive();
    $zip->open($file);
    $zip->addFromString('site/config.php', '<?php return [];');
    $zip->close();
    try {
        (new Backup($app))->restore($file);
        check(false, 'tampered backup should fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'Checksum mismatch');
    }
});

test('backups hold the chosen parts, and restoring a partial backup keeps everything else', function () {
    $root = install();
    $app = new App($root);
    $b = new Backup($app);
    Fs::write("$root/site/assets/uploads/2026/kep.jpg", 'jpg');
    Fs::write("$root/var/history/20261130-120000-000000/meta.json", '{}');
    $pdo = new PDO("sqlite:$root/var/lou.sqlite");
    $pdo->exec("CREATE TABLE t (v TEXT); INSERT INTO t VALUES ('eredeti')");
    $pdo = null;
    $names = function (string $file): array {
        $zip = new ZipArchive();
        $zip->open($file);
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $out[] = $zip->getNameIndex($i);
        }
        $zip->close();
        return $out;
    };
    $has = fn (array $names, string $prefix) => (bool) array_filter($names, fn ($n) => str_starts_with($n, $prefix));

    check(Backup::partOf('assets/uploads/2026/a.jpg') === 'media' && Backup::partOf('assets/css/site.css') === 'design'
        && Backup::partOf('templates/page.php') === 'design' && Backup::partOf('content/pages/home/en.json') === 'content'
        && Backup::partOf('config.php') === 'content' && Backup::partOf('menu.json') === 'content', 'site/ is split into content, media and design');

    $full = $names($b->create("$root/full.zip"));
    check($has($full, 'site/content/') && $has($full, 'site/templates/') && $has($full, 'site/assets/uploads/') && in_array('lou.sqlite', $full, true), 'the default holds the site and the database');
    check(!$has($full, 'history/'), 'but not the edit history');
    check(Backup::manifest("$root/full.zip")['parts'] === ['content', 'media', 'design', 'database'], 'stored themes are listed only when there are some: ' . json_encode(Backup::manifest("$root/full.zip")['parts']));

    $only = $names($b->create("$root/content.zip", null, null, ['content']));
    check($has($only, 'site/content/') && in_array('site/config.php', $only, true), 'content is in');
    check(!$has($only, 'site/templates/') && !$has($only, 'site/assets/') && !in_array('lou.sqlite', $only, true), 'nothing else: ' . json_encode($only));
    check(in_array('history/20261130-120000-000000/meta.json', $names($b->create("$root/history.zip", null, null, ['history'])), true), 'history on request');

    foreach ([[], ['nope']] as $bad) {
        try {
            $b->create(null, null, null, $bad);
            check(false, 'refused: ' . json_encode($bad));
        } catch (LouException) {
        }
    }

    // change everything, then restore only parts of it
    editJson("$root/site/content/pages/about/hu.json", fn ($d) => ['title' => 'ELRONTVA'] + $d);
    file_put_contents("$root/site/templates/page.php", file_get_contents("$root/site/templates/page.php") . "\n<!-- új -->");
    unlink("$root/site/assets/uploads/2026/kep.jpg");
    (new PDO("sqlite:$root/var/lou.sqlite"))->exec("UPDATE t SET v = 'rossz'");
    $db = fn () => (new PDO("sqlite:$root/var/lou.sqlite"))->query('SELECT v FROM t')->fetchColumn();

    $b->restore("$root/content.zip");
    check(Fs::readJson("$root/site/content/pages/about/hu.json")['title'] === 'Rólunk', 'content restored');
    check(str_contains((string) file_get_contents("$root/site/templates/page.php"), '<!-- új -->'), 'design the backup does not hold stays');
    check(!is_file("$root/site/assets/uploads/2026/kep.jpg") && $db() === 'rossz', 'so do media and the database');

    $b->restore("$root/full.zip", null, ['media']);
    check(is_file("$root/site/assets/uploads/2026/kep.jpg"), 'media restored on its own');
    check(str_contains((string) file_get_contents("$root/site/templates/page.php"), '<!-- új -->') && $db() === 'rossz', 'parts left out stay');

    // a database-only backup has no site/ at all
    $dbOnly = $b->create("$root/db.zip", null, null, ['database']);
    (new PDO("sqlite:$root/var/lou.sqlite"))->exec("UPDATE t SET v = 'harmadik'");
    $b->restore($dbOnly);
    check($db() === 'rossz' && is_file("$root/site/config.php"), 'database restored, site untouched');
    try {
        $b->restore($dbOnly, null, ['content']);
        check(false, 'nothing to restore');
    } catch (LouException $e) {
        contains($e->getMessage(), 'none of the parts');
    }

    // edit history is replaced as a whole
    Fs::write("$root/var/history/20261201-000000-000000/meta.json", '{}');
    $b->restore("$root/history.zip");
    check(is_dir("$root/var/history/20261130-120000-000000") && !is_dir("$root/var/history/20261201-000000-000000"), 'history restored');

    // stored themes are a part once there are some, and come back on restore
    Fs::write("$root/var/themes/t1/theme.json", '{"id":"t1"}');
    Fs::write("$root/var/themes/t1/site/templates/page.php", '<?= $v->text("x") ?>');
    $withThemes = $b->create("$root/themes.zip");
    check(in_array('themes', Backup::manifest($withThemes)['parts'], true), 'themes listed');
    Fs::removeDir("$root/var/themes");
    $b->restore($withThemes, null, ['themes']);
    check(is_file("$root/var/themes/t1/site/templates/page.php"), 'themes restored');

    // backups from before parts existed hold the site, plus the database when there was one
    check(Backup::partsOf(['files' => ['site/config.php' => 'x', 'lou.sqlite' => 'y']]) === ['content', 'media', 'design', 'database'], 'old backup');
    check(Backup::partsOf(['files' => ['site/config.php' => 'x']]) === ['content', 'media', 'design'], 'old backup without a database');

    // the zip may only hold what Lou writes
    $zip = new ZipArchive();
    $zip->open("$root/odd.zip", ZipArchive::CREATE);
    $zip->addFromString('elsewhere/x.txt', 'x');
    $zip->addFromString('manifest.json', json_encode(['format' => 1, 'parts' => ['content'], 'files' => ['elsewhere/x.txt' => hash('sha256', 'x')]]));
    $zip->close();
    try {
        $b->restore("$root/odd.zip");
        check(false, 'unknown entries refused');
    } catch (LouException $e) {
        contains($e->getMessage(), 'Unsafe path');
    }
});

test('cli: backup --parts / --exclude and restore --parts', function () {
    $root = install();
    $lou = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/lou') . ' --root=' . escapeshellarg($root);
    $out = (string) shell_exec("$lou backup --exclude=media,database --out=" . escapeshellarg("$root/a.zip") . ' 2>&1');
    contains($out, '(content, design)');
    check(Backup::manifest("$root/a.zip")['parts'] === ['content', 'design'], 'excluded');
    Fs::write("$root/var/history/1/meta.json", '{}');
    shell_exec("$lou backup --parts=content,history --out=" . escapeshellarg("$root/b.zip"));
    check(Backup::manifest("$root/b.zip")['parts'] === ['content', 'history'], 'chosen');
    contains((string) shell_exec("$lou backup --parts=pictures 2>&1"), 'Unknown backup part: pictures');
    editJson("$root/site/content/pages/about/hu.json", fn ($d) => ['title' => 'ELRONTVA'] + $d);
    shell_exec("$lou restore " . escapeshellarg("$root/a.zip") . ' --parts=design');
    check(Fs::readJson("$root/site/content/pages/about/hu.json")['title'] === 'ELRONTVA', 'content left out stays');
    shell_exec("$lou restore " . escapeshellarg("$root/a.zip") . ' --no-db');
    check(Fs::readJson("$root/site/content/pages/about/hu.json")['title'] === 'Rólunk', 'restored');
});

test('cli: backup cleanup lists, and deletes only with --yes', function () {
    $root = install();
    $lou = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/lou') . ' --root=' . escapeshellarg($root);
    $src = (new Backup(new App($root)))->create();
    foreach (['20261101-100000', '20261110-100000', '20261120-100000'] as $at) {
        copy($src, "$root/var/backups/lou-backup-site-$at.zip");
    }
    unlink($src);
    $out = (string) shell_exec("$lou backup cleanup --keep=1 2>&1");
    contains($out, '2 backups would be deleted');
    contains($out, 'Run again with --yes');
    check(count(glob("$root/var/backups/*.zip")) === 3, 'a dry run by default');
    $out = (string) shell_exec("$lou backup cleanup --before=2026-11-15T00:00:00Z --yes 2>&1");
    contains($out, 'Deleted  lou-backup-site-20261101-100000.zip');
    contains($out, '2 backups deleted');
    check(array_map('basename', glob("$root/var/backups/*.zip")) === ['lou-backup-site-20261120-100000.zip'], 'the newer one stays');
    contains((string) shell_exec("$lou backup cleanup 2>&1"), 'Usage: php lou backup cleanup');
    contains((string) shell_exec("$lou backup cleanup --before=someday 2>&1"), '--before needs a date');
    contains((string) shell_exec("$lou backup cleanup --keep=0 2>&1"), 'Keep at least one backup.');
});

test('slugs and file names are transliterated to ASCII', function () {
    check(Lou\Support\Str::slug('Példa Kft. – Árvíztűrő tükörfúrógép') === 'pelda-kft-arvizturo-tukorfurogep', Lou\Support\Str::slug('Példa Kft. – Árvíztűrő tükörfúrógép'));
    check(Lou\Support\Str::fileName('Árvíz KÉP.JPG') === 'arviz-kep.jpg', Lou\Support\Str::fileName('Árvíz KÉP.JPG'));
});

// the official plugins' classes (their own tests sit in plugins/<id>/tests/)
foreach (glob(dirname(__DIR__) . '/plugins/*/plugin.json') ?: [] as $json) {
    Lou\Plugin\Plugins::autoload(Lou\Plugin\Manifest::fromDir(dirname($json), true));
}
foreach ([...(glob(__DIR__ . '/cases/*.php') ?: []), ...(glob(dirname(__DIR__) . '/plugins/*/tests/*.php') ?: [])] as $case) {
    require $case;
}

// ------------------------------------------------------------------------- run

$opts = ['only' => '', 'jobs' => null, 'shard' => null, 'report' => null];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(jobs|shard|report)=(.*)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    } else {
        $opts['only'] = $arg;
    }
}
if ($opts['only'] !== '') {
    $tests = array_filter($tests, fn ($name) => str_contains($name, $opts['only']), ARRAY_FILTER_USE_KEY);
}

/** One test: null when it passed, else what went wrong. */
function run_test(callable $fn): ?string
{
    try {
        $fn();
        return null;
    } catch (Throwable $e) {
        return get_class($e) . ': ' . $e->getMessage() . "\n    at " . $e->getFile() . ':' . $e->getLine();
    }
}

function print_result(string $name, ?string $error): void
{
    echo $error === null ? "  ✓ $name\n" : "  ✗ $name\n    $error\n";
}

/** CPU cores, for the default number of processes. */
function cpu_count(): int
{
    $n = (int) (getenv('NUMBER_OF_PROCESSORS') ?: 0);   // Windows
    if ($n < 1 && is_readable('/proc/cpuinfo')) {
        $n = substr_count((string) file_get_contents('/proc/cpuinfo'), "\nprocessor");
        $n = $n ?: substr_count((string) file_get_contents('/proc/cpuinfo'), 'processor');
    }
    if ($n < 1 && function_exists('shell_exec')) {
        $n = (int) @shell_exec('sysctl -n hw.ncpu 2>/dev/null');   // macOS, BSD
    }
    return max(1, $n);
}

// a worker started by the parent below: run every Nth test and write the results to a file
if ($opts['shard'] !== null) {
    [$i, $n] = array_map('intval', explode('/', $opts['shard']));
    $results = [];
    foreach (array_keys($tests) as $k => $name) {
        if ($k % $n === $i) {
            $results[$name] = run_test($tests[$name]);
        }
    }
    file_put_contents((string) $opts['report'], json_encode($results));
    exit(0);
}

$jobs = $opts['jobs'] !== null ? max(1, (int) $opts['jobs']) : min(cpu_count(), 8);
$jobs = function_exists('proc_open') ? min($jobs, intdiv(count($tests), 4) ?: 1) : 1;   // a handful of tests: not worth a process
$errors = [];
if ($jobs === 1) {
    foreach ($tests as $name => $fn) {
        print_result($name, $errors[$name] = run_test($fn));
    }
} else {
    $procs = [];
    for ($i = 0; $i < $jobs; $i++) {
        $base = sys_get_temp_dir() . '/lou-tests-' . getmypid() . "-$i";
        $cmd = [PHP_BINARY, __FILE__, "--shard=$i/$jobs", "--report=$base.json"];
        if ($opts['only'] !== '') {
            $cmd[] = $opts['only'];
        }
        // output goes to a file, not a pipe: a chatty worker can't block on a full pipe
        $procs[$i] = ['proc' => proc_open($cmd, [1 => ['file', "$base.out", 'w'], 2 => ['file', "$base.out", 'a']], $pipes), 'base' => $base];
    }
    $results = [];
    foreach ($procs as $i => $p) {
        $code = proc_close($p['proc']);
        $out = (string) @file_get_contents("{$p['base']}.out");
        $report = is_file("{$p['base']}.json") ? json_decode((string) file_get_contents("{$p['base']}.json"), true) : null;
        @unlink("{$p['base']}.out");
        @unlink("{$p['base']}.json");
        if (trim($out) !== '') {
            echo "  (output of worker $i)\n$out\n";
        }
        if (!is_array($report)) {
            // the worker died (a fatal error): its tests count as failed
            foreach (array_keys($tests) as $k => $name) {
                if ($k % $jobs === $i) {
                    $results[$name] = "worker $i stopped (exit code $code) before reporting";
                }
            }
            continue;
        }
        $results += $report;
    }
    foreach (array_keys($tests) as $name) {   // in the usual order
        print_result($name, $errors[$name] = array_key_exists($name, $results) ? $results[$name] : 'not run');
    }
}
$failures = count(array_filter($errors, fn ($e) => $e !== null));
echo "\n" . (count($tests) - $failures) . '/' . count($tests) . " passed\n";
exit($failures ? 1 : 0);
