<?php

declare(strict_types=1);

use Lou\App;
use Lou\LouException;
use Lou\Settings;
use Lou\Support\Fs;

test('files: a write replaces the file in one step, keeps its permissions and leaves no temp files', function () {
    $root = install();
    $file = "$root/var/secret.json";
    Fs::writeJson($file, ['a' => 1]);
    chmod($file, 0600);
    clearstatcache();
    $inode = fileinode($file);
    Fs::writeJson($file, ['a' => 2]);
    clearstatcache();
    check(Fs::readJson($file) === ['a' => 2], 'new contents');
    check(fileinode($file) !== $inode, 'a new file took the old one\'s place (renamed over it, not rewritten)');
    if (PHP_OS_FAMILY !== 'Windows') {
        check((fileperms($file) & 0777) === 0600, sprintf('mode kept: %o', fileperms($file) & 0777));
    }
    Fs::write("$root/var/empty.txt", '');
    check(file_get_contents("$root/var/empty.txt") === '', 'empty files can be written');
    check(glob("$root/var/.*.tmp") === [], 'no temp files left');
});

test('settings: update keeps keys it does not touch, put removes with null, nothing is written when nothing changes', function () {
    $root = install();
    $app = new App($root);
    check(Settings::read($app) === [], 'no file yet');
    check(Settings::put($app, 'csp', null) === false && !is_file(Settings::file($app)), 'removing a missing key writes nothing');
    Fs::writeJson(Settings::file($app), ['base_url' => 'https://example.com', 'from_a_newer_lou' => ['x' => 1]]);
    check(Settings::put($app, 'csp', 'report') === true, 'changed');
    check(Settings::read($app) === ['base_url' => 'https://example.com', 'from_a_newer_lou' => ['x' => 1], 'csp' => 'report'], json_encode(Settings::read($app)));
    check(Settings::put($app, 'csp', 'report') === false, 'same value: no change');
    check(Settings::put($app, 'csp', null) === true && !array_key_exists('csp', Settings::read($app)), 'removed');
    check($app->settings()['base_url'] === 'https://example.com', 'App::settings() reads the same file');
});

test('settings: when the follow-up step fails, only the keys this change touched go back', function () {
    $root = install();
    $app = new App($root);
    Fs::writeJson(Settings::file($app), ['csp' => 'report', 'require_2fa' => false]);
    try {
        Settings::update($app, static function (array $s): array {
            $s['csp'] = 'off';
            $s['indexnow'] = ['enabled' => true, 'key' => 'k'];
            return $s;
        }, static function () use ($app): void {
            check(Settings::read($app)['csp'] === 'off', 'the follow-up sees the new settings');
            Settings::put($app, 'require_2fa', true);   // someone else saves meanwhile
            throw new LouException('build failed');
        });
        check(false, 'the failure goes on');
    } catch (LouException $e) {
        check($e->getMessage() === 'build failed', $e->getMessage());
    }
    check(Settings::read($app) === ['csp' => 'report', 'require_2fa' => true], json_encode(Settings::read($app)));
});

test('settings: a broken settings.json is refused, not overwritten', function () {
    $root = install();
    $app = new App($root);
    Fs::write(Settings::file($app), '{"base_url": "https://example.com",');
    try {
        Settings::put($app, 'csp', 'off');
        check(false, 'refused');
    } catch (LouException $e) {
        contains($e->getMessage(), 'Invalid JSON');
    }
    check(file_get_contents(Settings::file($app)) === '{"base_url": "https://example.com",', 'left as it was');
});

test('settings: parallel changes from several processes all survive', function () {
    if (!function_exists('proc_open')) {
        return;
    }
    $root = install();
    $app = new App($root);
    Fs::writeJson(Settings::file($app), ['base_url' => 'https://example.com']);
    $code = 'require ' . var_export(dirname(__DIR__, 2) . '/src/autoload.php', true) . ';'
        . '$app = new Lou\App(' . var_export($root, true) . ');'
        . 'for ($i = 0; $i < 25; $i++) { Lou\Settings::update($app, function (array $s) use ($i) { $s[$GLOBALS["argv"][1]] = $i; return $s; }); }';
    $procs = [];
    foreach (['p1', 'p2', 'p3', 'p4'] as $key) {
        $procs[] = proc_open([PHP_BINARY, '-r', $code, $key], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    }
    foreach ($procs as $p) {
        check(proc_close($p) === 0, 'process finished');
    }
    $s = Settings::read($app);
    foreach (['p1', 'p2', 'p3', 'p4'] as $key) {
        check(($s[$key] ?? null) === 24, "$key kept its last value: " . json_encode($s));
    }
    check($s['base_url'] === 'https://example.com', 'untouched key kept');
});
