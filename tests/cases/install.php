<?php

declare(strict_types=1);

use Lou\Admin\Users;
use Lou\App;
use Lou\Build\Builder;
use Lou\Http\HttpClient;
use Lou\Http\Request;
use Lou\LouException;
use Lou\Setup\Deployer;
use Lou\Setup\Installer;
use Lou\Setup\InstallerApp;
use Lou\Setup\Release;
use Lou\Setup\Requirements;
use Lou\Setup\SiteArchive;
use Lou\Setup\Updater;
use Lou\Support\Fs;

/** A release zip of this checkout. $keys: a key pair to sign with (installs then trust its public key). */
function release_zip(string $version = '9.0.0', ?array $keys = null): string
{
    return (new Release(dirname(__DIR__, 2), $keys['public'] ?? false))->build(temp_dir(), $version, $keys['secret'] ?? null);
}

/** What a fresh unzip of a release looks like: <dir>/lou with public/install.php in it. */
function unpacked_release(): string
{
    $dir = temp_dir();
    $zip = new ZipArchive();
    $zip->open(release_zip(App::VERSION));
    $zip->extractTo($dir);
    $zip->close();
    return "$dir/lou";
}

/** Every requirement met, whatever this PHP has. */
function all_ok(string $root): Requirements
{
    return new Requirements($root, fn () => true, fn () => true, 80300, '256M');
}

function install_form(Installer $i, array $over = []): array
{
    return $over + [
        'key' => $i->key(), 'base_url' => 'https://www.pelda.hu/', 'starter' => 'example',
        'admin_user' => 'bence', 'admin_password' => 'jelszo-12345', 'admin_password2' => 'jelszo-12345',
        'mail_transport' => 'log', 'mail_from' => 'web@pelda.hu', 'mail_port' => '587', 'mail_secure' => 'tls',
    ];
}

/** Rewrites one entry of a zip. */
function zip_put(string $file, string $name, string $data): void
{
    $zip = new ZipArchive();
    $zip->open($file);
    $zip->addFromString($name, $data);
    $zip->close();
}

final class FakeReleaseHttp implements HttpClient
{
    /** @var list<string> */
    public array $urls = [];

    /** @param array<string, array{status: int, body: string}> $responses by URL */
    public function __construct(private readonly array $responses)
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $this->urls[] = $url;
        return $this->responses[$url] ?? ['status' => 404, 'body' => ''];
    }
}

// ------------------------------------------------------------------------- release zips

test('release: the zip holds code, a starter and the installer, never site/, var/ or secrets', function () {
    $file = release_zip('1.2.3');
    check(basename($file) === 'lou-1.2.3.zip' && is_file("$file.sha256"), 'zip + checksum file');
    contains((string) file_get_contents("$file.sha256"), hash_file('sha256', $file));
    $zip = new ZipArchive();
    $zip->open($file);
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    foreach (['lou/lou', 'lou/src/App.php', 'lou/stubs/_lou/admin.php', 'lou/vendor-bundled/phpmailer/PHPMailer.php',
              'lou/starters/example/config.php', 'lou/public/install.php', 'lou/public/index.php', 'lou/release.json'] as $n) {
        check(in_array($n, $names, true), "missing $n");
    }
    foreach ($names as $n) {
        check(!preg_match('#^lou/(site|var|tests|public/_lou|\.git)/|\.env\.php$#', $n), "must not ship $n");
    }
    contains((string) $zip->getFromName('lou/src/App.php'), "public const VERSION = '1.2.3';");
    $manifest = json_decode((string) $zip->getFromName('lou/release.json'), true);
    check($manifest['version'] === '1.2.3' && isset($manifest['files']['src/App.php']), 'manifest lists the files');
    check($zip->locateName('lou/release.sig') === false, 'not signed without a key');
    $zip->getExternalAttributesName('lou/src/App.php', $os, $attr);
    check(($attr >> 16) === 0100644, 'files are not world-writable');
    $zip->close();
});

test('release: signed zips verify; a changed, extra or unsigned file is refused', function () {
    if (!function_exists('sodium_crypto_sign_keypair')) {
        return;
    }
    $keys = Release::keyPair();
    $file = release_zip('2.0.0', $keys);
    $r = Release::extract($file, temp_dir() . '/x', $keys['public']);
    check($r['signed'] && $r['version'] === '2.0.0', 'signed release accepted');

    $other = Release::keyPair();
    try {
        Release::extract($file, temp_dir() . '/x', $other['public']);
        check(false, 'another key must fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'signature is not valid');
    }

    $cases = [
        'changed file'  => fn ($f) => zip_put($f, 'lou/src/App.php', '<?php // evil'),
        'extra file'    => fn ($f) => zip_put($f, 'lou/src/Evil.php', '<?php // evil'),
        'outside lou/'  => fn ($f) => zip_put($f, 'evil.php', '<?php'),
        'new manifest'  => function ($f) {
            $zip = new ZipArchive();
            $zip->open($f);
            $m = json_decode((string) $zip->getFromName('lou/release.json'), true);
            $m['files']['src/App.php'] = hash('sha256', '<?php // evil');
            $zip->addFromString('lou/release.json', json_encode($m));
            $zip->addFromString('lou/src/App.php', '<?php // evil');
            $zip->close();
        },
    ];
    foreach ($cases as $label => $tamper) {
        $copy = temp_dir() . '/t.zip';
        copy($file, $copy);
        $tamper($copy);
        $into = temp_dir() . '/x';
        try {
            Release::extract($copy, $into, $keys['public']);
            check(false, "$label must be refused");
        } catch (LouException) {
        }
        check(!is_dir($into), "$label: nothing left behind");
    }

    $unsigned = release_zip('2.0.0');
    try {
        Release::extract($unsigned, temp_dir() . '/x', $keys['public']);
        check(false, 'unsigned must fail when a key is trusted');
    } catch (LouException $e) {
        contains($e->getMessage(), 'not signed');
    }
    try {
        (new Release(dirname(__DIR__, 2), $keys['public']))->build(temp_dir(), '2.0.0', null);
        check(false, 'building unsigned with a trusted key must fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'LOU_SIGNING_KEY');
    }
    $smoke = (new Release(dirname(__DIR__, 2), $keys['public']))->build(temp_dir(), '2.0.0', null, true);
    check(is_file($smoke), 'an explicitly unsigned build (CI smoke test) is allowed');
    try {
        (new Release(dirname(__DIR__, 2), $keys['public']))->build(temp_dir(), '2.0.0', $other['secret']);
        check(false, 'signing with the wrong key must fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'does not match');
    }
});

// ------------------------------------------------------------------------- updates

test('update: swaps in the code from a release zip, keeps site/, var/ and .env.php, asks for a rebuild', function () {
    $target = temp_dir() . '/lou';
    (new Deployer(dirname(__DIR__, 2)))->deploy($target);
    (new Builder(new App($target)))->build();
    Fs::write("$target/site/content/marker", 'edited on the server');
    Fs::write("$target/.env.php", "<?php return [];\n");
    Fs::write("$target/src/Stale.php", 'gone in the new version');

    $u = new Updater(new App($target), new FakeReleaseHttp([]), false);
    check(!Updater::needsRebuild(new App($target)), 'fresh build matches the code');
    $r = $u->apply(release_zip('9.0.0'));
    check($r['to'] === '9.0.0' && !$r['signed'], 'updated');
    contains((string) file_get_contents("$target/src/App.php"), "'9.0.0'");
    check(!is_file("$target/src/Stale.php"), 'code replaced whole');
    check(is_file("$target/site/content/marker") && is_file("$target/.env.php") && is_file("$target/public/index.html"), 'site, secrets and live build kept');
    check(is_dir("$target/starters/example"), 'starters come along');
    check(!is_dir("$target/site/../var/updates") || glob("$target/var/updates/.unpacked-*") === [], 'nothing left unpacked');
    // (needsRebuild is seen by the next request, which loads the new App class: covered in the admin test)

    try {
        $u->apply(release_zip('0.0.1'));
        check(false, 'older versions need force');
    } catch (LouException $e) {
        contains($e->getMessage(), 'older');
    }
    $u->apply(release_zip('0.0.1'), true);

    Fs::writeJson("$target/var/deployed-from.json", ['source' => dirname(__DIR__, 2)]);
    try {
        $u->apply(release_zip('9.0.0'));
        check(false, 'installs deployed from a clone update from the clone');
    } catch (LouException $e) {
        contains($e->getMessage(), 'deployed from the Git clone');
    }
    unlink("$target/var/deployed-from.json");

    mkdir("$target/.git");
    try {
        $u->apply(release_zip('9.0.0'));
        check(false, 'git checkouts update with git');
    } catch (LouException $e) {
        contains($e->getMessage(), 'Git checkout');
    }
});

test('update: before the repository moves, asks the former address and trusts its downloads; afterwards, either address', function () {
    $root = install();
    $zip = release_zip('9.1.0');
    $former = Updater::FORMER_REPOS[0];
    check(Updater::REPO === 'Lou-CMS/Lou' && $former === 'CloudFort-xyz/Lou', 'current and former address');
    $release = fn (string $asset) => ['status' => 200, 'body' => json_encode(['tag_name' => 'v9.1.0', 'assets' => [['name' => 'lou-9.1.0.zip', 'browser_download_url' => $asset]]])];

    // before the move: the new address has no releases yet (404), the former one answers with its own links
    $oldAsset = "https://github.com/$former/releases/download/v9.1.0/lou-9.1.0.zip";
    $http = new FakeReleaseHttp([
        "https://api.github.com/repos/$former/releases/latest" => $release($oldAsset),
        $oldAsset => ['status' => 200, 'body' => (string) file_get_contents($zip)],
    ]);
    $u = new Updater(new App($root), $http, false);
    $c = $u->check();
    check($c['url'] === $oldAsset && $http->urls === ['https://api.github.com/repos/' . Updater::REPO . '/releases/latest', "https://api.github.com/repos/$former/releases/latest"], 'asked the new address first, then the former one');
    check(hash_file('sha256', $u->download()) === hash_file('sha256', $zip), 'downloaded from the former address');

    // an install that names its own repository trusts only that one
    file_put_contents("$root/site/config.php", "<?php return ['updates' => ['repo' => 'acme/lou-fork']];");
    $own = new Updater(new App($root), new FakeReleaseHttp(['https://api.github.com/repos/acme/lou-fork/releases/latest' => $release($oldAsset)]), false);
    check($own->trustedRepos() === ['acme/lou-fork'], 'no former addresses for a configured repository');
    check($own->releasesPage() === 'https://github.com/acme/lou-fork/releases', 'the releases page follows a configured repository');
    try {
        $own->check();
        check(false, 'a download outside the configured repository is refused');
    } catch (LouException $e) {
        contains($e->getMessage(), 'no lou-9.1.0.zip');
    }
});

test('update: checks GitHub for the latest release only when asked, then downloads that asset', function () {
    $root = install();
    $zip = release_zip('9.1.0');
    $api = 'https://api.github.com/repos/' . Updater::REPO . '/releases/latest';
    $asset = 'https://github.com/' . Updater::REPO . '/releases/download/v9.1.0/lou-9.1.0.zip';
    $http = new FakeReleaseHttp([
        $api   => ['status' => 200, 'body' => json_encode(['tag_name' => 'v9.1.0', 'html_url' => 'https://github.com/x', 'published_at' => '2026-11-25T00:00:00Z',
                   'assets' => [['name' => 'lou-9.1.0.zip.sha256', 'browser_download_url' => "$asset.sha256"], ['name' => 'lou-9.1.0.zip', 'browser_download_url' => $asset]]])],
        $asset => ['status' => 200, 'body' => (string) file_get_contents($zip)],
    ]);
    $u = new Updater(new App($root), $http, false);
    check($http->urls === [], 'no request until asked');
    try {
        $u->download();
        check(false, 'download needs a check first');
    } catch (LouException) {
    }
    $c = $u->check();
    check($c['version'] === '9.1.0' && $c['newer'] && $c['url'] === $asset, 'latest release found');
    check($u->lastCheck()['version'] === '9.1.0', 'remembered');
    $file = $u->download();
    check(hash_file('sha256', $file) === hash_file('sha256', $zip), 'downloaded the zip');

    $none = new Updater(new App($root), new FakeReleaseHttp([$api => ['status' => 200, 'body' => json_encode(['tag_name' => 'v9.2.0', 'assets' => []])]]), false);
    try {
        $none->check();
        check(false, 'a release without the zip fails');
    } catch (LouException $e) {
        contains($e->getMessage(), 'no lou-9.2.0.zip');
    }
});

test('update: the main channel (.env.php) follows the latest-main pre-release by build time, signed like releases', function () {
    $root = install();
    $build = '0.2.0-main.20261126101500';
    $tagApi = 'https://api.github.com/repos/' . Updater::REPO . '/releases/tags/' . Updater::MAIN_TAG;
    $asset = 'https://github.com/' . Updater::REPO . '/releases/download/' . Updater::MAIN_TAG . "/lou-$build.zip";
    $release = fn (string $v) => ['status' => 200, 'body' => json_encode(['tag_name' => Updater::MAIN_TAG, 'html_url' => 'https://github.com/x', 'prerelease' => true,
        'assets' => [['name' => "lou-$v.zip.sha256", 'browser_download_url' => "$asset.sha256"], ['name' => "lou-$v.zip", 'browser_download_url' => $asset]]])];
    $http = new FakeReleaseHttp([$tagApi => $release($build)]);

    $u = new Updater(new App($root), $http, false);
    check($u->channel() === 'stable', 'releases by default');
    Fs::write("$root/.env.php", "<?php return ['update_channel' => 'main'];\n");
    check($u->channel() === 'main', '.env.php switches to main');
    $c = $u->check();
    check($http->urls === [$tagApi], 'asks for the latest-main release, not releases/latest');
    check($c['channel'] === 'main' && $c['version'] === $build && $c['newer'] && $c['url'] === $asset, 'the build is named by its zip: ' . json_encode($c));

    check(Updater::isMainBuild($build) && !Updater::isMainBuild('0.2.0-rc.1') && !Updater::isMainBuild('0.2.0-main.1'), 'main build versions');
    check(version_compare('0.2.0', $build, '>') && version_compare('0.2.1-main.20200101000000', '0.2.0', '>'), 'the next release sorts above main builds');

    Fs::write("$root/.env.php", "<?php return ['update_channel' => 'nightly'];\n");
    try {
        $u->channel();
        check(false, 'unknown channels are refused');
    } catch (LouException $e) {
        contains($e->getMessage(), "'stable' or 'main'");
    }

    // applying: main builds sort below release candidates, so only the main channel lets them in without force
    $target = temp_dir() . '/lou';
    (new Deployer(dirname(__DIR__, 2)))->deploy($target);
    (new Builder(new App($target)))->build();
    $keys = Release::keyPair();
    $build = '0.0.1-main.20261126101500';   // below this process's App::VERSION, like a main build below an rc
    $signed = release_zip($build, $keys);
    $stable = new Updater(new App($target), new FakeReleaseHttp([]), $keys['public']);
    try {
        $stable->apply($signed);
        check(false, 'on the stable channel a main build is an older version');
    } catch (LouException $e) {
        contains($e->getMessage(), 'older');
    }
    Fs::write("$target/.env.php", "<?php return ['update_channel' => 'main'];\n");
    $r = $stable->apply($signed);
    check($r['to'] === $build && $r['signed'], 'main build installed, signature checked');
    $zip = new ZipArchive();
    $zip->open($signed);
    $manifest = str_replace('20261126101500', '20991231235959', (string) $zip->getFromName('lou/release.json'));
    $zip->close();
    zip_put($signed, 'lou/release.json', $manifest);
    try {
        $stable->apply($signed);
        check(false, 'a main build with a changed release.json is refused');
    } catch (LouException $e) {
        contains($e->getMessage(), 'signature');
    }
});

test('update: the main channel refuses an older main build (a replayed, genuinely signed zip), unless forced', function () {
    $target = temp_dir() . '/lou';
    (new Deployer(dirname(__DIR__, 2)))->deploy($target);
    (new Builder(new App($target)))->build();
    Fs::write("$target/.env.php", "<?php return ['update_channel' => 'main'];\n");
    $keys = Release::keyPair();
    $older = release_zip('0.5.1-main.20261201100000', $keys);
    $running = new Updater(new App($target), new FakeReleaseHttp([]), $keys['public'], '', '', '0.5.1-main.20261204120000');
    try {
        $running->apply($older);
        check(false, 'an older main build must be refused');
    } catch (LouException $e) {
        contains($e->getMessage(), 'older than the installed');
    }
    $newer = release_zip('0.5.1-main.20261205090000', $keys);
    check($running->apply($newer)['to'] === '0.5.1-main.20261205090000', 'a newer main build installs');
});

test('update: a main build of a released commit records the release, and main installs skip builds of their own commit', function () {
    $sha = str_repeat('ab12', 10);
    $zipFile = (new Release(dirname(__DIR__, 2), false))->build(temp_dir(), '0.5.1-main.20261204120000', null, false, $sha, '0.5.0');
    $zip = new ZipArchive();
    $zip->open($zipFile);
    $app = (string) $zip->getFromName('lou/src/App.php');
    $manifest = json_decode((string) $zip->getFromName('lou/release.json'), true);
    $zip->close();
    contains($app, "public const COMMIT = '$sha';", 'the commit is in the packaged App.php');
    contains($app, "public const SAME_AS_RELEASE = '0.5.0';", 'so is the release it equals');
    check($manifest['commit'] === $sha && $manifest['same_as_release'] === '0.5.0', 'and in the signed manifest: ' . json_encode($manifest));

    $plain = (new Release(dirname(__DIR__, 2), false))->build(temp_dir(), '9.0.0');
    $zip->open($plain);
    $manifest = json_decode((string) $zip->getFromName('lou/release.json'), true);
    contains((string) $zip->getFromName('lou/src/App.php'), "public const SAME_AS_RELEASE = '';", 'builds without them leave the constants empty');
    $zip->close();
    check(!isset($manifest['commit']) && !isset($manifest['same_as_release']), 'and the manifest without the keys');
    foreach ([['nope', null], [null, 'next']] as [$c, $v]) {
        try {
            (new Release(dirname(__DIR__, 2), false))->build(temp_dir(), '9.0.0', null, false, $c, $v);
            check(false, 'bad commit or release refused: ' . json_encode([$c, $v]));
        } catch (LouException $e) {
            contains($e->getMessage(), 'is not a');
        }
    }

    check(Updater::sameCommit($sha, $sha) && Updater::sameCommit(strtoupper(substr($sha, 0, 7)), $sha) && Updater::sameCommit($sha, substr($sha, 0, 12)), 'full and short ids match');
    check(!Updater::sameCommit('main', $sha) && !Updater::sameCommit($sha, '') && !Updater::sameCommit(str_repeat('cd34', 10), $sha) && !Updater::sameCommit(null, $sha), 'branch names, unknown or other commits do not');

    // the check: latest-main built from the commit this install runs is not an update; another commit is
    $root = install();
    Fs::write("$root/.env.php", "<?php return ['update_channel' => 'main'];\n");
    $build = '0.5.1-main.20261204120000';
    $tagApi = 'https://api.github.com/repos/' . Updater::REPO . '/releases/tags/' . Updater::MAIN_TAG;
    $asset = 'https://github.com/' . Updater::REPO . '/releases/download/' . Updater::MAIN_TAG . "/lou-$build.zip";
    $answer = fn (string $target) => [$tagApi => ['status' => 200, 'body' => json_encode(['tag_name' => Updater::MAIN_TAG, 'target_commitish' => $target,
        'html_url' => 'https://github.com/x', 'assets' => [['name' => "lou-$build.zip", 'browser_download_url' => $asset]]])]];
    $http = new FakeReleaseHttp($answer($sha));
    $c = (new Updater(new App($root), $http, false, $sha))->check();
    check(!$c['newer'], 'a build of the installed commit (e.g. release 0.5.0 on main) is not offered: ' . json_encode($c));
    check($http->urls === [$tagApi], 'main installs ask only for latest-main, never for a release');
    $c = (new Updater(new App($root), new FakeReleaseHttp($answer(str_repeat('cd34', 10))), false, $sha))->check();
    check($c['newer'], 'a build of a newer commit is');
});

test('admin: Updates applies an uploaded release, then the banner asks for a rebuild', function () {
    [$admin, , $app] = admin_setup();
    $admin->useUpdater(new Updater($app, new FakeReleaseHttp([]), false));
    $html = ['headers' => ['accept' => 'text/html']];
    contains($admin->handle(admin_req('GET', 'updates', [], $html))->body, 'Check for updates');
    $zip = release_zip('9.0.0');
    $r = $admin->handle(admin_req('POST', 'update-upload', [], $html, ['release' => ['tmp_name' => $zip, 'error' => UPLOAD_ERR_OK, 'name' => 'lou-9.0.0.zip']]));
    check($r->status === 303, 'redirects after updating: ' . $r->status . ' ' . strip_tags($r->body));
    contains((string) file_get_contents($app->root . '/src/App.php'), "'9.0.0'");
    contains($admin->handle(admin_req('GET', 'updates', [], $html))->body, 'Updated from');
    // this process still runs the old App class, so it sees the live build as current: fake an older build
    editJson($app->varDir . '/live.json', fn ($d) => ['lou' => '0.0.1'] + $d);
    contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, 'Rebuild now');
    $admin->handle(admin_req('POST', 'rebuild', [], $html));
    check(!Updater::needsRebuild($app), 'rebuilt');

    check(!str_contains($admin->handle(admin_req('GET', 'updates', [], $html))->body, 'main branch'), 'no channel note on releases');
    Fs::write($app->root . '/.env.php', "<?php return ['update_channel' => 'main'];\n");
    contains($admin->handle(admin_req('GET', 'updates', [], $html))->body, '<strong>main branch</strong>', 'the main channel is shown');
    check(!str_contains($admin->handle(admin_req('GET', 'updates', [], $html))->body, 'same as release'), 'no release label on a checkout build');
    $admin->useUpdater(new Updater($app, new FakeReleaseHttp([]), false, str_repeat('ab12', 10), '0.5.0'));
    $body = $admin->handle(admin_req('GET', 'updates', [], $html))->body;
    contains($body, 'same as release 0.5.0', 'a main build of a released commit shows the release next to its version');
    contains($body, 'Built from commit ab12ab12ab12.', 'the commit is in the technical details');
    contains($body, 'never offered a release', 'and why no release is offered');

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('GET', 'updates', [], $html))->status === 403, 'editors cannot update');
});

test('admin: unsigned release zips need the .env.php switch, a security warning and the typed version', function () {
    if (!function_exists('sodium_crypto_sign_keypair')) {
        return;
    }
    [$admin, $session, $app] = admin_setup();
    $keys = Release::keyPair();
    $admin->useUpdater(new Updater($app, new FakeReleaseHttp([]), $keys['public']));
    $html = ['headers' => ['accept' => 'text/html']];
    $upload = fn (string $zip) => $admin->handle(admin_req('POST', 'update-upload', [], $html, ['release' => ['tmp_name' => $zip, 'error' => UPLOAD_ERR_OK, 'name' => basename($zip)]]));
    $installed = fn () => is_file($app->root . '/src/App.php') ? (string) file_get_contents($app->root . '/src/App.php') : '';

    // switched off (the default): refused, with how to allow it
    $r = $upload(release_zip('9.0.1'));
    check($r->status === 200 && str_contains($r->body, 'not signed') && str_contains($r->body, 'allow_unsigned_updates'), strip_tags($r->body));
    check(!str_contains($installed(), "'9.0.1'"), 'not installed');
    check(Release::inspect(release_zip('9.0.1', Release::keyPair()), $keys['public'])['signature'] === 'invalid', 'other key = invalid');

    // switched on in .env.php: warning page, nothing installed yet
    file_put_contents($app->envFile(), "<?php return ['allow_unsigned_updates' => true];");
    $r = $upload(release_zip('9.0.1'));
    contains($r->body, 'Security warning');
    contains($r->body, '<code>9.0.1</code>');
    check(!str_contains($installed(), "'9.0.1'"), 'still not installed before confirming');
    preg_match('/name="token" value="([a-f0-9]{32})"/', $r->body, $m);
    $token = $m[1] ?? '';
    check(is_file($app->varDir . "/updates/unsigned-$token.zip"), 'zip parked');

    $confirm = fn (string $typed, string $t) => $admin->handle(admin_req('POST', 'update-unsigned', ['token' => $t, 'confirm' => $typed], $html));
    check(str_contains($confirm('yes', $token)->body, 'type the version') && !str_contains($installed(), "'9.0.1'"), 'wrong confirmation refused');
    check(str_contains($confirm('9.0.1', str_repeat('a', 32))->body, 'expired'), 'unknown token refused');
    $r = $confirm('9.0.1', $token);
    check($r->status === 303 && str_contains($installed(), "'9.0.1'"), 'installed after confirming: ' . strip_tags($r->body));
    check(!is_file($app->varDir . "/updates/unsigned-$token.zip") && $session->get('unsignedUpload') === null, 'parked zip removed');
    check(str_contains($confirm('9.0.1', $token)->body, 'expired'), 'a token works once');

    // signed zips still go straight through
    $r = $upload(release_zip('9.0.2', $keys));
    check($r->status === 303 && str_contains($installed(), "'9.0.2'"), 'signed zip installs without the warning');

    // the switch lives in .env.php only: without it, the confirm step refuses too
    $r = $upload(release_zip('9.0.3'));
    preg_match('/name="token" value="([a-f0-9]{32})"/', $r->body, $m);
    unlink($app->envFile());
    check(str_contains($confirm('9.0.3', $m[1])->body, 'not allowed') && !str_contains($installed(), "'9.0.3'"), 'switch checked again on confirm');
});

// ------------------------------------------------------------------------- installer

test('installer: needs the setup key, builds the site, creates the admin last and locks itself', function () {
    $root = unpacked_release();
    $i = new Installer($root, all_ok($root));
    check(!$i->installed() && isset($i->starters()['example']), 'example starter offered');
    check(!$i->buildsIntoDocroot("$root/public"), 'served from lou/public');

    try {
        $i->install(install_form($i, ['key' => 'AAAA-BBBB-CCCC-DDDD']), null, "$root/public");
        check(false, 'a wrong key must fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'setup key');
    }
    try {
        $i->install(install_form($i, ['admin_password2' => 'something-else']), null, "$root/public");
        check(false, 'mismatched passwords must fail');
    } catch (LouException) {
    }
    try {
        $i->install(install_form($i, ['mail_transport' => 'smtp', 'mail_host' => 'mail.example.com', 'mail_from' => '']), null, "$root/public");
        check(false, 'SMTP without a sender address must fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'sender address');
    }
    try {
        $i->install(install_form($i, ['mail_transport' => 'smtp', 'mail_host' => '']), null, "$root/public");
        check(false, 'SMTP without a server must fail');
    } catch (LouException) {
    }
    check(!is_dir("$root/site") && !$i->installed(), 'failed attempts change nothing');

    $key = $i->key();
    $r = $i->install(install_form($i, ['key' => strtolower(str_replace('-', ' ', $key)), 'mail_from' => '']), null, "$root/public");
    check($r['site'] === 'https://www.pelda.hu', 'address normalised');
    check(is_file("$root/site/config.php") && is_file("$root/public/index.html") && is_file("$root/public/_app/admin.php"), 'site seeded and built');
    check(Fs::readJson("$root/var/settings.json")['endpoint_dir'] === '_app' && $r['endpoint'] === '/_app' && !is_dir("$root/public/_lou"),
        'new installs put the endpoints in a neutral folder');
    $slug = (string) (Fs::readJson("$root/var/settings.json")['admin_slug'] ?? '');
    check(App::validAdminSlug($slug) && $r['admin'] === "/_app/$slug", 'new installs get a secret admin address');
    check(!is_file("$root/public/install.php"), 'the build replaced the installer');
    check(glob("$root/var/builds/before-*") === [], 'the installer is not kept as a build to roll back to');
    check((new Users("$root/var/users.json"))->verify('bence', 'jelszo-12345') === 'admin', 'admin created');
    check(Fs::readJson("$root/var/settings.json")['base_url'] === 'https://www.pelda.hu', 'address saved');
    check((Fs::readJson("$root/var/settings.json")['plugins']['forms']['enabled'] ?? false) === true && is_file("$root/plugins/forms/plugin.json")
        && is_file("$root/public/_app/submit.php"), 'the starter site uses forms, so Forms is installed and on');
    check(!isset(Fs::readJson("$root/var/settings.json")['mail']['from']), 'log mode installs without a sender address');
    check(!is_file($i->keyFile()) && $i->installed(), 'key removed, installer locked');
    try {
        $i->install(install_form($i), null, "$root/public");
        check(false, 'second install must fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'already installed');
    }
});

test('installer: a fixed public_html gets the site built into it, the host files stay', function () {
    $root = unpacked_release();
    $docroot = dirname($root) . '/public_html';
    Fs::write("$docroot/cgi-bin/x.cgi", 'host');
    Fs::write("$docroot/index.html", 'default page');
    Fs::write("$docroot/.htaccess", "# BEGIN cPanel-generated php ini directives, do not edit\nAddHandler application/x-httpd-ea-php83 .php\n# END cPanel-generated php ini directives, do not edit\n");
    copy("$root/public/install.php", "$docroot/install.php");

    $i = new Installer($root, all_ok($root));
    check($i->buildsIntoDocroot($docroot), 'detects the fixed docroot');
    $r = $i->install(install_form($i), null, $docroot);
    $settings = Fs::readJson("$root/var/settings.json");
    check($settings['output_swap'] === 'contents' && $settings['output_dir'] === realpath($docroot), 'builds into public_html');
    check(is_file("$docroot/rolunk/index.html") && is_file("$docroot/cgi-bin/x.cgi"), 'site built, host files kept');
    check(str_contains((string) file_get_contents("$docroot/index.html"), '<html'), 'the default page was replaced');
    check(glob("$root/var/replaced/*/index.html") !== [], '…and kept in var/replaced/');
    check((bool) array_filter($r['warnings'], fn ($w) => str_contains($w, 'var/replaced')), 'and reported');

    // rebuilds keep the panel block once, and drop pages Lou no longer builds
    $app = new App($root);
    Fs::removeDir("$root/site/content/pages/services");
    file_put_contents("$root/site/menu.json", '["home", "about", "contact"]');
    (new Builder($app))->build();
    (new Builder($app))->build();
    $ht = (string) file_get_contents("$docroot/.htaccess");
    check(substr_count($ht, 'AddHandler application/x-httpd-ea-php83') === 1, "panel block kept once:\n$ht");
    contains($ht, 'DirectoryIndex index.html');
    check(!is_dir("$docroot/szolgaltatasok") || is_file("$docroot/szolgaltatasok/index.html") && str_contains((string) file_get_contents("$docroot/szolgaltatasok/index.html"), 'refresh'), 'removed page is only a redirect stub');
    check(is_file("$docroot/cgi-bin/x.cgi") && is_file("$docroot/install.php"), 'foreign files survive rebuilds (the web installer deletes itself)');
    check(Requirements::passed(array_filter((new Requirements($root))->run(), fn ($c) => $c['label'] === 'output folder')), 'check accepts the contents mode');
});

test('installer: seeds site/ from an uploaded GitHub-style zip or a Lou backup', function () {
    // "Download ZIP" of a client repository: example.com-site-main/site/…, plus files that are not the site
    $zipFile = temp_dir() . '/example.com-site-main.zip';
    $zip = new ZipArchive();
    $zip->open($zipFile, ZipArchive::CREATE);
    $zip->addFromString('example.com-site-main/README.md', 'client repo');
    $zip->addFromString('example.com-site-main/lou/site/config.php', '<?php return [];');   // the submodule's example: deeper, ignored
    $zip->addFromString('example.com-site-main/lou/site/content/x', 'x');
    foreach (Fs::files(dirname(__DIR__, 2) . '/site') as $rel) {
        $zip->addFromString("example.com-site-main/site/$rel", (string) file_get_contents(dirname(__DIR__, 2) . "/site/$rel"));
    }
    $zip->close();

    $root = unpacked_release();
    $i = new Installer($root, all_ok($root));
    $i->install(install_form($i, ['starter' => 'upload']), $zipFile, "$root/public");
    check(is_file("$root/site/menu.json") && !is_file("$root/site/README.md") && !is_dir("$root/site/lou"), 'took the shallowest site folder only');
    check(is_file("$root/public/rolunk/index.html"), 'built');

    // a Lou backup brings its submissions database along
    $app = new App($root);
    (new Lou\Db\Database($app->databaseFile()))->run("INSERT INTO submissions (form, lang, data, status, created_at) VALUES ('contact', 'hu', '{}', 'ok', '2026-01-01')");
    $backup = (new Lou\Backup\Backup($app))->create();
    $root2 = unpacked_release();
    $i2 = new Installer($root2, all_ok($root2));
    $i2->install(install_form($i2, ['starter' => 'upload']), $backup, "$root2/public");
    check((int) (new PDO("sqlite:$root2/var/lou.sqlite"))->query('SELECT COUNT(*) FROM submissions')->fetchColumn() === 1, 'database restored');

    // a backup of only the pages can't seed a site
    $partial = (new Lou\Backup\Backup($app))->create(null, null, null, ['content', 'database']);
    try {
        SiteArchive::extract($partial, temp_dir() . '/site', temp_dir());
        check(false, 'partial backup refused');
    } catch (LouException $e) {
        contains($e->getMessage(), 'only part of the site');
    }

    foreach (['no site' => ['readme.txt' => 'x'], 'traversal' => ['site/config.php' => '<?php return [];', 'site/content/x' => 'x', 'site/../../evil.php' => 'x']] as $label => $entries) {
        $bad = temp_dir() . '/bad.zip';
        $zip = new ZipArchive();
        $zip->open($bad, ZipArchive::CREATE);
        foreach ($entries as $n => $d) {
            $zip->addFromString($n, $d);
        }
        $zip->close();
        $dest = temp_dir() . '/site';
        try {
            SiteArchive::extract($bad, $dest, temp_dir());
            check(false, "$label must fail");
        } catch (LouException) {
        }
        check(!is_dir($dest), "$label: nothing left behind");
    }
});

test('installer web page: cookie-bound form, strict CSP, no script; locked after installing', function () {
    $root = unpacked_release();
    $installer = new Installer($root, all_ok($root));
    $app = new InstallerApp($root, "$root/public", "$root/public/install.php", $installer);
    $get = $app->handle(new Request('GET', [], [], ['host' => 'pelda.hu']));
    check($get->status === 200, 'form shown');
    contains($get->headers['Content-Security-Policy'], "default-src 'none'");
    check(!str_contains($get->body, '<script') && !str_contains($get->body, 'style='), 'no inline script or style');
    contains($get->body, 'install-key.txt');
    check(preg_match('/<input type="email" name="mail_from"(?![^>]*required)[^>]*>/', $get->body) === 1, 'the sender address is optional (log mode needs none)');
    preg_match('/lou_install=([a-f0-9]{64})/', $get->headers['Set-Cookie'], $m);
    $token = $m[1];
    contains($get->body, 'value="' . $token . '"');
    check(str_contains($app->handle(new Request('GET', ['asset' => 'admin.css']))->body, '.install-wrap'), 'stylesheet served');
    $icon = $app->handle(new Request('GET', ['asset' => 'icon.svg']));
    check(str_starts_with($icon->body, '<svg') && $icon->headers['Content-Type'] === 'image/svg+xml', 'icon served');
    contains($get->body, '<link rel="icon" href="install.php?asset=icon.svg"', 'tab icon before the site exists');

    $post = install_form($installer) + ['_csrf' => $token];
    $noCookie = $app->handle(new Request('POST', [], $post, ['host' => 'pelda.hu']));
    check($noCookie->status === 403 && !$installer->installed(), 'no cookie, no install');
    $cross = $app->handle(new Request('POST', [], $post, ['host' => 'pelda.hu', 'cookie' => "lou_install=$token", 'origin' => 'https://evil.example']));
    check($cross->status === 403, 'cross-site post refused');
    $bad = $app->handle(new Request('POST', [], ['admin_password' => 'x'] + $post, ['host' => 'pelda.hu', 'cookie' => "a=b; lou_install=$token"]));
    check($bad->status === 422 && !str_contains($bad->body, 'jelszo-12345'), 'errors shown, passwords not echoed');
    $ok = $app->handle(new Request('POST', [], $post, ['host' => 'pelda.hu', 'cookie' => "a=b; lou_install=$token", 'origin' => 'https://pelda.hu']));
    check($ok->status === 200 && str_contains($ok->body, 'Open the admin'), 'installed: ' . strip_tags($ok->body));
    $slug = (string) Fs::readJson("$root/var/settings.json")['admin_slug'];
    contains($ok->body, "https://www.pelda.hu/_app/$slug", 'the secret admin address is shown to bookmark');
    $locked = $app->handle(new Request('GET', [], [], ['host' => 'pelda.hu']));
    check($locked->status === 404 && !str_contains($locked->body, $slug) && !str_contains($locked->body, 'admin.php'), 'locked afterwards, without saying where the admin is');
});

test('installer web page: names folders relative to Lou\'s parent folder, no absolute paths or PHP build', function () {
    $root = unpacked_release();
    $installer = new Installer($root, all_ok($root));
    $app = new InstallerApp($root, "$root/public", "$root/public/install.php", $installer);
    $get = $app->handle(new Request('GET', [], [], ['host' => 'pelda.hu']));
    contains($get->body, 'open <code>lou/var/install-key.txt</code>', 'the key file, relative');
    contains($get->body, "Lou's files: <code>lou</code>");
    check(!str_contains($get->body, dirname($root)), 'no absolute path on the page');
    check(!str_contains($get->body, PHP_VERSION) && !str_contains($get->body, PHP_BINARY), 'no PHP version or binary');
    check(!str_contains($get->body, 'ext-'), 'extensions that are there are not listed');
    contains($get->body, 'This server has everything Lou needs.');

    $token = preg_match('/lou_install=([a-f0-9]{64})/', $get->headers['Set-Cookie'], $m) ? $m[1] : '';
    $wrong = $app->handle(new Request('POST', [], ['key' => 'NOPE-NOPE'] + install_form($installer) + ['_csrf' => $token], ['host' => 'pelda.hu', 'cookie' => "lou_install=$token"]));
    check($wrong->status === 422, 'wrong key refused');
    contains($wrong->body, 'Open lou/var/install-key.txt with FTP');
    check(!str_contains($wrong->body, dirname($root)), 'no absolute path in errors');

    // a web root next to Lou's folder (cPanel's public_html)
    $html = dirname($root) . '/public_html';
    mkdir($html);
    $side = (new InstallerApp($root, $html, "$html/install.php", $installer))->handle(new Request('GET', [], [], ['host' => 'pelda.hu']));
    contains($side->body, 'this web folder: <code>public_html</code>');
    check(!str_contains($side->body, dirname($root)), 'no absolute path for the web root either');
});

test('installer: display() and redact() hide absolute paths; visitor PHP checks drop the patch version and binary', function () {
    $i = new Installer('/home/acme/lou');
    check($i->display('/home/acme/lou/var/install-key.txt') === 'lou/var/install-key.txt', 'inside Lou\'s folder');
    check($i->display('/home/acme/public_html/') === 'public_html', 'next to it');
    check($i->display('/var/www/html') === 'html', 'elsewhere: only the folder name');
    check($i->display('/home/acme/lou') === 'lou', 'the folder itself');
    $msg = $i->redact('cannot write /home/acme/lou/site/x.json or /var/www/html/a or /home/acme/other', '/var/www/html');
    check($msg === 'cannot write lou/site/x.json or html/a or other', $msg);
    check((new Installer('/lou'))->display('/lou/var/a.txt') === 'lou/var/a.txt', 'Lou at the file system root');
    check((new Installer('/lou'))->display('/srv/www') === 'www', 'and a folder elsewhere');

    $php = (new Requirements('/x', fn () => true, fn () => true, 80314, '256M'))->php(true);
    check(check_item($php, 'PHP 8.3') !== null && check_item($php, 'PHP 8.3')['detail'] === '', 'major.minor only, no binary path');
    check(check_item((new Requirements('/x', fn () => true, fn () => true, 80314))->php(), 'PHP 8.3.14') !== null, 'the CLI keeps the full version');
});

// ------------------------------------------------------------------------- site design from a zip

/** A GitHub-style zip of a client repo: <top>/site/… with $changes applied (path => contents, null = delete). */
function client_zip(string $siteDir, array $changes): string
{
    $file = temp_dir() . '/client-main.zip';
    $zip = new ZipArchive();
    $zip->open($file, ZipArchive::CREATE);
    $files = [];
    foreach (Fs::files($siteDir) as $rel) {
        $files[$rel] = (string) file_get_contents("$siteDir/$rel");
    }
    foreach ($changes as $rel => $data) {
        if ($data === null) {
            unset($files[$rel]);
        } else {
            $files[$rel] = $data;
        }
    }
    foreach ($files as $rel => $data) {
        $zip->addFromString("client-main/site/$rel", $data);
    }
    $zip->close();
    return $file;
}

test('admin: a client site zip puts template and asset changes into the draft, content stays, then publish records them', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $site = $app->siteDir;
    $page = (string) file_get_contents("$site/templates/page.php");
    $zip = client_zip($site, [
        'templates/page.php'           => $page . "\n<!-- v2 -->\n",
        'assets/css/new.css'           => 'body{color:red}',
        'templates/evil.php'           => '<?php system("id"); ?>',
        'content/pages/about/hu.json'  => '{"title":"from the repo"}',
        'menu.json'                    => '["home"]',
        'assets/uploads/photo.webp'    => 'repo copy of an upload',
    ]);
    $r = $admin->handle(admin_req('POST', 'design-upload', [], $html, ['site' => ['tmp_name' => $zip, 'error' => UPLOAD_ERR_OK, 'name' => 'client-main.zip']]));
    check($r->status === 200, strip_tags($r->body));
    contains($r->body, 'The new design is in your draft');
    contains($r->body, 'templates/evil.php', 'unsafe template reported');
    $draft = draft_site($app);
    contains((string) file_get_contents("$draft/templates/page.php"), '<!-- v2 -->');
    check(is_file("$draft/assets/css/new.css") && !is_file("$draft/templates/evil.php"), 'safe files in, unsafe out');
    check(!str_contains((string) file_get_contents("$draft/content/pages/about/hu.json"), 'from the repo'), 'content untouched');
    check((string) file_get_contents("$draft/menu.json") !== '["home"]' && !is_file("$draft/assets/uploads/photo.webp"), 'menu and uploads untouched');
    check(!str_contains((string) file_get_contents("$site/templates/page.php"), 'v2'), 'nothing live yet');

    $res = submit_and_publish($admin, $app, 'design from zip');
    check($res->status === 200, strip_tags($res->body));
    contains((string) file_get_contents("$site/templates/page.php"), '<!-- v2 -->');
    $manifest = Fs::readJson($app->varDir . '/deploy-design.json');
    check(($manifest['templates/page.php'] ?? '') === sha1_file("$site/templates/page.php"), 'published files become the baseline');
    check(!is_file($app->varDir . '/deploy-design.pending.json'), 'nothing pending');

    // a later zip: a template changed on the server since is kept, untouched ones follow the zip
    file_put_contents("$site/templates/home.php", (string) file_get_contents("$site/templates/home.php") . "\n<!-- server edit -->\n");
    $zip2 = client_zip($site, ['templates/home.php' => '<?php $v->layout("layout") ?>repo', 'assets/css/new.css' => 'body{color:blue}', 'templates/evil.php' => null]);
    $r = $admin->handle(admin_req('POST', 'design-upload', [], $html, ['site' => ['tmp_name' => $zip2, 'error' => UPLOAD_ERR_OK, 'name' => 'z.zip']]));
    contains($r->body, 'Skipped');
    check(str_contains((string) file_get_contents("$draft/templates/home.php"), 'server edit'), 'server change kept');
    check((string) file_get_contents("$draft/assets/css/new.css") === 'body{color:blue}', 'unchanged-on-server asset updated');

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('POST', 'design-upload', [], $html, ['site' => ['tmp_name' => $zip, 'error' => UPLOAD_ERR_OK, 'name' => 'z.zip']]))->status === 403, 'admins only');
});

test('design import: a rejected import does not move the baseline; an installer seeded from a zip records one', function () {
    $root = install();
    $app = new App($root);
    Fs::writeJson("$root/var/deploy-design.json", Lou\Setup\Deployer::designHashes($app->siteDir));
    $before = (string) file_get_contents("$root/var/deploy-design.json");
    $draft = Lou\Content\Workspace::draft($app, 'user:bence');
    $r = (new Lou\Setup\DesignImport($app))->toDraft(client_zip($app->siteDir, ['assets/css/site.css' => 'x{}']), $draft);
    check($r['written'] === ['assets/css/site.css'] && !$r['first'], 'one change');
    $draft->discard();
    Lou\Setup\DesignImport::confirm($app);   // someone publishes something else
    check((string) file_get_contents("$root/var/deploy-design.json") === $before, 'baseline unchanged while the import is not live');
    $r = (new Lou\Setup\DesignImport($app))->toDraft(client_zip($app->siteDir, ['assets/css/site.css' => 'x{}']), Lou\Content\Workspace::draft($app, 'user:bence'));
    check($r['written'] === ['assets/css/site.css'] && $r['skipped'] === [], 'the same zip can be imported again');

    $zipRoot = unpacked_release();
    $i = new Installer($zipRoot, all_ok($zipRoot));
    $i->install(install_form($i, ['starter' => 'upload']), client_zip(dirname(__DIR__, 2) . '/site', []), "$zipRoot/public");
    check(isset(Fs::readJson("$zipRoot/var/deploy-design.json")['templates/page.php']), 'installer records the design baseline');
});

test('update: admins get a daily background check (at most once a day, failures too) and a badge on Updates', function () {
    [$admin, , $app] = admin_setup();
    $api = 'https://api.github.com/repos/' . Updater::REPO . '/releases/latest';
    $asset = 'https://github.com/' . Updater::REPO . '/releases/download/v9.1.0/lou-9.1.0.zip';
    $down = new FakeReleaseHttp([]);   // 404: no answer
    $admin->useUpdater(new Updater($app, $down, false));
    $html = fn () => $admin->handle(admin_req('GET', 'dashboard', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($html(), ' data-update-check', 'a check is due: the page asks admin.js for one');
    check($down->urls === [], 'rendering never waits for GitHub');
    $r = $admin->handle(admin_req('POST', 'update-auto', [], ['headers' => ['accept' => 'application/json']]));
    check($r->status === 200 && json_decode($r->body, true) === ['ok' => true, 'available' => false], $r->body);
    check(count($down->urls) === 1 + count(Updater::FORMER_REPOS), 'one attempt (each address asked once)');
    $admin->handle(admin_req('POST', 'update-auto', [], ['headers' => ['accept' => 'application/json']]));
    check(count($down->urls) === 1 + count(Updater::FORMER_REPOS), 'a failed check is not retried on every page');
    check(!str_contains($html(), ' data-update-check'), 'nothing due until tomorrow');

    touch($app->varDir . '/update-check.attempt', time() - Updater::AUTO_CHECK_EVERY - 1);
    $http = new FakeReleaseHttp([$api => ['status' => 200, 'body' => json_encode(['tag_name' => 'v9.1.0', 'assets' => [['name' => 'lou-9.1.0.zip', 'browser_download_url' => $asset]]])]]);
    $admin->useUpdater(new Updater($app, $http, false));
    $r = $admin->handle(admin_req('POST', 'update-auto', [], ['headers' => ['accept' => 'application/json']]));
    check(json_decode($r->body, true)['available'] === true && count($http->urls) === 1, $r->body);
    $page = $html();
    contains($page, '<a href="/_lou/admin.php?r=dashboard" aria-current="page"><span>Home</span>', 'Home is the current sub-page');
    contains($page, '<span class="count" title="Update available">1</span></a>', 'badge on Dashboard');
    contains($page, '<span>Updates</span><span class="count" title="Update available">1</span>', 'and on Updates');

    $last = Fs::readJson($app->varDir . '/update-check.json');
    Fs::writeJson($app->varDir . '/update-check.json', ['current' => '0.0.1'] + $last);
    check(!str_contains($html(), 'title="Update available"'), 'a check made before updating Lou no longer counts');

    [$editor] = admin_setup('editor');
    $page = $editor->handle(admin_req('GET', 'dashboard', [], ['headers' => ['accept' => 'text/html']]))->body;
    check(!str_contains($page, 'data-update-check') && !str_contains($page, '?r=updates'), 'editors: no check, no Updates');
    check($editor->handle(admin_req('POST', 'update-auto'))->status === 403, 'admins only');
});

test('release: notes come from this version\'s CHANGELOG.md section, which every release has', function () {
    $log = "# Changelog\n\nIntro.\n\n## 1.2.0\n\n### New\n\n- Thing\n\n## [1.1.0] - 2026-01-01\n\n- Old\n\n## 1.0.0\n";
    check(Release::notes($log, '1.2.0') === "### New\n\n- Thing\n", 'the section up to the next version');
    check(Release::notes($log, '1.1.0') === "- Old\n", 'a [version] heading with a date');
    check(Release::notes($log, '1.0.0') === null, 'an empty section is no notes');
    check(Release::notes($log, '1.2') === null && Release::notes($log, '1.2.0.1') === null, 'only the exact version');
    check(Release::notes($log, '9.9.9') === null, 'no section');
    $root = dirname(__DIR__, 2);
    if (!str_contains(App::VERSION, '-')) {
        check(Release::notes((string) file_get_contents("$root/CHANGELOG.md"), App::VERSION) !== null, 'CHANGELOG.md has a section for ' . App::VERSION);
    }
    $zip = new ZipArchive();
    $zip->open(release_zip('1.2.4'));
    check($zip->locateName('lou/CHANGELOG.md') !== false, 'the zip ships the changelog');
    check($zip->locateName('lou/LICENSE') !== false && $zip->locateName('lou/vendor-bundled/phpmailer/LICENSE') !== false, 'the zip ships Lou\'s and PHPMailer\'s licenses');
    $zip->close();
});

test('updates: the upload section links the releases page in a new tab', function () {
    [$admin] = admin_setup();
    $page = $admin->handle(admin_req('GET', 'updates', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($page, 'from the <a href="https://github.com/' . Updater::REPO . '/releases" target="_blank" rel="noopener">releases page</a> and upload it here', 'linked releases page');
    $root = install();
    file_put_contents("$root/site/config.php", "<?php return ['updates' => ['repo' => 'not a repo']];");
    check((new Updater(new App($root), null, false))->releasesPage() === 'https://github.com/' . Updater::REPO . '/releases', 'a bad updates.repo falls back to the default page');
});
