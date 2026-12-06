<?php

declare(strict_types=1);

use Lou\Env;

// An empty .env.php, or one with only a comment, makes `require` return 1 (no return statement), not an array.
// That must count as "no overrides", not take the admin down.
foreach (['empty' => '', 'only an open tag' => "<?php\n", 'only a comment' => "<?php // something\n", 'a string, not an array' => "<?php return 'oops';\n"] as $label => $code) {
    test(".env.php that is $label: treated as no overrides, the admin still loads and says so", function () use ($code) {
        [$admin, , $app] = admin_setup();
        file_put_contents($app->envFile(), $code);
        check(Env::load($app)->get('smtp') === null, 'no values');
        check(Env::fileProblem($app) !== null, 'the problem is reported');
        check($app->adminSlug() === null || is_string($app->adminSlug()), 'admin address still resolves');
        $r = $admin->handle(admin_req('GET', 'dashboard', [], ['headers' => ['accept' => 'text/html']]));
        check($r->status === 200, "dashboard answers 200, not $r->status");
        contains($r->body, '<code>.env.php</code> does not return an array');
        $check = array_filter((new \Lou\Setup\Requirements($app->root))->run(), fn ($i) => $i['label'] === '.env.php');
        check(count($check) === 1 && str_contains((string) array_values($check)[0]['detail'], 'returns no array'), 'php lou check warns too');
    });
}

test('.env.php that returns an array (or is missing) raises no notice', function () {
    [$admin, , $app] = admin_setup();
    @unlink($app->envFile());
    check(Env::fileProblem($app) === null, 'missing file is fine');
    file_put_contents($app->envFile(), "<?php return ['update_channel' => 'main'];\n");
    check(Env::fileProblem($app) === null, 'array is fine');
    check(Env::load($app)->get('update_channel') === 'main', 'values are read');
    $r = $admin->handle(admin_req('GET', 'dashboard', [], ['headers' => ['accept' => 'text/html']]));
    check(!str_contains($r->body, 'does not return an array'), 'no notice');
});
