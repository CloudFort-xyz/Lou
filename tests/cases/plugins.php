<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\App;
use Lou\Build\Builder;
use Lou\Http\Request;
use Lou\LouException;
use Lou\Plugin\Constraint;
use Lou\Plugin\Deprecations;
use Lou\Plugin\Index;
use Lou\Plugin\Manager;
use Lou\Plugin\Manifest;
use Lou\Plugin\Package;
use Lou\Plugin\Plugins;
use Lou\Plugin\Store;
use Lou\Plugin\Stub;
use Lou\Settings;
use Lou\Setup\Release;
use Lou\Support\Fs;

/** A minimal local plugin folder: an endpoint that says hello and a template helper. */
function plugin_fixture(string $id = 'hello', string $namespace = 'LouLocal\\Hello', string $version = '1.0.0'): string
{
    $dir = temp_dir() . "/$id";
    Fs::ensureDir("$dir/src");
    Fs::writeJson("$dir/plugin.json", ['id' => $id, 'name' => 'Hello', 'version' => $version, 'lou' => '>=0.10 <1.0',
        'summary' => 'Says hello.', 'exposes' => ['public_endpoints' => ['hello']], 'data' => ['tables' => ['hello_rows', 'submissions']]]);
    file_put_contents("$dir/Plugin.php", "<?php\nnamespace $namespace;\nfinal class Plugin implements \\Lou\\Plugin\\Plugin {\n"
        . "  public function register(\\Lou\\Plugin\\Registry \$r): void {\n"
        . "    \$r->endpoint('hello', Hello::class);\n    \$r->viewHelpers(Helpers::class);\n"
        . "    \$r->migrations([1 => 'CREATE TABLE hello_rows (id INTEGER PRIMARY KEY)']);\n  }\n}\n");
    file_put_contents("$dir/src/Hello.php", "<?php\nnamespace $namespace;\nfinal class Hello implements \\Lou\\Plugin\\Endpoint {\n"
        . "  public function handle(\\Lou\\Plugin\\Context \$c, \\Lou\\Http\\Request \$r): \\Lou\\Http\\Response { \$c->db(); return \\Lou\\Http\\Response::json(200, ['hello' => 'world']); }\n}\n");
    file_put_contents("$dir/src/Helpers.php", "<?php\nnamespace $namespace;\nfinal class Helpers {\n"
        . "  public function __construct(private readonly \\Lou\\View \$v, private readonly \\Lou\\Plugin\\Context \$c) {}\n"
        . "  public function greet(string \$n): string { return 'Hello ' . \$this->v->e(\$n); }\n}\n");
    return $dir;
}

/** A plugin manager for $app that rebuilds the live site, with a fake HTTP client and these keys. */
function plugin_manager(App $app, ?FakeHttp $http = null, ?string $publicKey = null): Manager
{
    return new Manager($app, $http ?? new FakeHttp(), $publicKey);
}

test('plugins: plugin.json is checked, and versions of Lou are matched by range', function () {
    check(Constraint::parse('>=0.11 <1.0') !== [], 'a range parses');
    $m = Manifest::fromDir(plugin_fixture(), false);
    check($m->namespace() === 'LouLocal\\Hello' && $m->fitsLou('0.10.1') && !$m->fitsLou('1.0.0'), 'local namespace and range');
    check(Manifest::fromDir(dirname(__DIR__, 2) . '/plugins/forms', true)->namespace() === 'Lou\\Plugin\\Forms', 'official namespace');
    foreach (['Bad_Id' => ['id' => 'Bad_Id'], 'no version' => ['version' => 'one']] as $what => $change) {
        $dir = plugin_fixture('bad');
        Fs::writeJson("$dir/plugin.json", $change + Fs::readJson("$dir/plugin.json"));
        try {
            Manifest::fromDir($dir, false);
            check(false, "$what accepted");
        } catch (LouException) {
        }
    }
    try {
        Constraint::parse('whenever');
        check(false, 'nonsense range accepted');
    } catch (LouException) {
    }
});

test('plugins: zips are signed like releases; a changed or unsigned zip is not official', function () {
    if (!function_exists('sodium_crypto_sign_keypair')) {
        return;
    }
    $keys = Release::keyPair();
    $zip = Package::build(dirname(__DIR__, 2) . '/plugins/forms', temp_dir(), $keys['secret']);
    check(basename($zip) === Package::fileName('forms', Manifest::fromDir(dirname(__DIR__, 2) . '/plugins/forms', true)->version), basename($zip));
    $r = Package::extract($zip, temp_dir(), $keys['public'], true);
    check($r['id'] === 'forms' && $r['signed'], 'signed zip accepted');
    check(!is_dir(temp_dir() . '/forms/tests'), 'tests are left out');

    $z = new ZipArchive();
    $z->open($zip);
    $z->addFromString('forms/src/Evil.php', '<?php // evil');
    $z->close();
    try {
        Package::extract($zip, temp_dir(), $keys['public'], true);
        check(false, 'an extra file must fail');
    } catch (LouException) {
    }
    $unsigned = Package::build(plugin_fixture(), temp_dir(), null);
    try {
        Package::extract($unsigned, temp_dir(), $keys['public'], true);
        check(false, 'unsigned must fail when a signature is required');
    } catch (LouException $e) {
        contains($e->getMessage(), 'not signed');
    }
});

test('plugins: the plugin list must be signed, and an older list than one seen before is refused', function () {
    if (!function_exists('sodium_crypto_sign_keypair')) {
        return;
    }
    $keys = Release::keyPair();
    $app = new App(install());
    $zip = Package::build(dirname(__DIR__, 2) . '/plugins/forms', temp_dir(), $keys['secret']);
    $new = Index::build([$zip], null, 'https://github.com/Lou-CMS/Lou/releases/download/plugins', $keys['secret']);
    $old = $new;
    $old['json'] = str_replace(json_decode($new['json'], true)['generated'], '2020-01-01T00:00:00+00:00', $new['json']);
    $old['sig'] = Release::sign($old['json'], $keys['secret']);
    $http = new FakeHttp();
    $index = new Index($app, $http, ['Lou-CMS/Lou'], $keys['public']);

    $http->responses = [['status' => 200, 'body' => $new['json']], ['status' => 200, 'body' => 'bad-signature']];
    try {
        $index->fetch();
        check(false, 'a wrong signature must fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'not signed');
    }
    $http->responses = [['status' => 200, 'body' => $new['json']], ['status' => 200, 'body' => (string) $new['sig']]];
    check(Index::best($index->fetch(), 'forms')['version'] === Manifest::fromDir(dirname(__DIR__, 2) . '/plugins/forms', true)->version, 'newest fitting version');
    $http->responses = [['status' => 200, 'body' => $old['json']], ['status' => 200, 'body' => $old['sig']]];
    try {
        $index->fetch();
        check(false, 'a replayed older list must fail');
    } catch (LouException $e) {
        contains($e->getMessage(), 'older');
    }
    try {
        Index::verify($new['json'], (string) $new['sig'], null);
        check(false, 'without a trusted key nothing is accepted');
    } catch (LouException) {
    }
});

test('plugins: updating turns Forms on for a site with forms, from the copy that came with Lou', function () {
    $app = new App(install());
    $plugins = Plugins::of($app);
    check($plugins->isEnabled('forms') && $plugins->isActive('forms'), 'forms on: ' . json_encode($plugins->problems()));
    check(is_file($app->root . '/plugins/forms/plugin.json'), 'installed from the seed copy');
    check(isset(Settings::read($app)['plugins']['forms']), 'remembered in var/settings.json');

    $root = install();
    file_put_contents("$root/site/config.php", preg_replace("/'forms'\s*=>/", "'old_forms' =>", (string) file_get_contents("$root/site/config.php"), 1));
    $bare = new App($root);
    check(!Plugins::of($bare)->isEnabled('forms') && Settings::read($bare)['plugins'] === [], 'a site without forms gets no plugins');
});

test('plugins: a disabled plugin leaves nothing in the endpoint folder, and its old stub answers 404', function () {
    $root = install();
    $app = new App($root);
    (new Builder($app))->build();
    check(is_file("$root/public/_lou/submit.php") && is_file("$root/public/_lou/forms.js"), 'forms stubs while on');
    contains((string) file_get_contents("$root/public/_lou/submit.php"), "Lou\\Plugin\\Stub::run(");
    check(Plugins::stubAllows($root, 'forms'), 'the stub may run');

    Settings::update($app, static fn (array $s): array => ['plugins' => ['forms' => ['enabled' => false]]] + $s);
    check(!Plugins::stubAllows($root, 'forms'), 'a left-behind stub refuses once it is off');
    Plugins::forget($app);
    $r = Stub::handle(new App($root), 'forms', 'submit', new Request('POST', [], ['form' => 'contact']));
    check($r->status === 404, 'no forms endpoint while off');
    try {
        (new Builder(new App($root)))->build();
        check(false, 'templates with forms must not build while Forms is off');
    } catch (LouException $e) {
        contains($e->getMessage(), 'Forms plugin is disabled');
    }
    // without forms in the templates, the build has no forms files at all
    foreach (['templates/contact.php', 'templates/partials/footer.php'] as $f) {
        file_put_contents("$root/site/$f", preg_replace('/<form.*?<\/form>/s', '', (string) file_get_contents("$root/site/$f")));
    }
    (new Builder(new App($root)))->build();
    check(!is_file("$root/public/_lou/submit.php") && !is_file("$root/public/_lou/forms.js"), 'no submit.php or forms.js');
    check(!str_contains((string) file_get_contents("$root/public/_lou/.htaccess"), 'RewriteRule ^submit'), 'no rewrite for submit');
});

test('plugins: disabling is refused while the live site uses it; enabling and disabling rebuild', function () {
    $root = install();
    $app = new App($root);
    $manager = plugin_manager($app);
    try {
        $manager->disable('forms');
        check(false, 'disable must be refused');
    } catch (LouException $e) {
        contains($e->getMessage(), 'contact.php');
    }
    foreach (['templates/contact.php', 'templates/partials/footer.php'] as $f) {
        file_put_contents("$root/site/$f", preg_replace('/<form.*?<\/form>/s', '', (string) file_get_contents("$root/site/$f")));
    }
    $manager->disable('forms');
    check(!Plugins::of($app)->isEnabled('forms') && !is_file("$root/public/_lou/submit.php"), 'off and rebuilt');
    $manager->enable('forms');
    check(Plugins::of($app)->isActive('forms') && is_file("$root/public/_lou/submit.php"), 'on again and rebuilt');
});

test('plugins: old form helpers still work, and the build, Site health and Review point them out', function () {
    $root = install();
    file_put_contents("$root/site/templates/contact.php", str_replace(['$v->forms->attrs(', '$v->forms->fields('], ['$v->formAttrs(', '$v->formFields('], (string) file_get_contents("$root/site/templates/contact.php")));
    $app = new App($root);
    $found = Deprecations::find($app);
    check(count($found) === 2 && $found[0]['file'] === 'templates/contact.php' && $found[0]['new'] === '$v->forms->attrs()', json_encode($found));
    contains(Deprecations::prompt($found), '$v->forms->fields(');
    $report = (new Builder($app))->build();
    contains((string) file_get_contents("$root/public/en/contact/index.html"), 'name="_token"');
    contains(implode("\n", $report['warnings']), 'Deprecated template helpers in templates/contact.php');
    [$admin, , $adminApp] = admin_setup();
    file_put_contents($adminApp->siteDir . '/templates/contact.php', (string) file_get_contents("$root/site/templates/contact.php"));
    foreach (['site-health', 'review', 'plugins'] as $route) {
        $page = $admin->handle(admin_req('GET', $route, [], ['headers' => ['accept' => 'text/html']]));
        contains($page->body, 'old form helpers', "$route: " . substr($page->body, 0, 300));
        contains($page->body, 'data-copy="deprecation-prompt"', $route);
    }
});

test('plugins: Settings → Plugins is for admins; plugin pages vanish with the plugin', function () {
    [$admin, , $app] = admin_setup();
    $page = $admin->handle(admin_req('GET', 'plugins', [], ['headers' => ['accept' => 'text/html']]));
    check($page->status === 200, $page->body);
    contains($page->body, 'Forms');
    contains($page->body, 'Enabled');
    contains($page->body, 'Used in: contact.php');
    contains($page->body, '?r=plugins');
    $r = $admin->handle(admin_req('POST', 'plugin-disable', ['id' => 'forms'], ['headers' => ['accept' => 'text/html']]));
    contains($r->body, 'be disabled yet', $r->body);
    check($admin->handle(admin_req('GET', 'submissions', [], ['headers' => ['accept' => 'text/html']]))->status === 200, 'Forms page while on');
    contains($admin->handle(admin_req('GET', 'dashboard', [], ['headers' => ['accept' => 'text/html']]))->body, 'Latest submissions');

    Settings::update($app, static function (array $s): array {
        $s['plugins']['forms']['enabled'] = false;
        return $s;
    });
    Plugins::forget($app);
    [$admin2] = [new AdminApp($app, new Lou\Db\Database($app->databaseFile()), new Lou\Admin\ArraySession(['user' => 'bence', 'role' => 'admin',
        'sv' => (new Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('bence'), 'started' => time(), 'seen' => time(), 'csrf' => 'tok']))];
    check($admin2->handle(admin_req('GET', 'submissions', [], ['headers' => ['accept' => 'text/html']]))->status === 404, 'no Forms page while off');
    $dash = $admin2->handle(admin_req('GET', 'dashboard', [], ['headers' => ['accept' => 'text/html']]))->body;
    check(!str_contains($dash, 'Latest submissions') && !str_contains($dash, '?r=submissions'), 'no Forms in the dashboard or menu');

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('GET', 'plugins', [], ['headers' => ['accept' => 'text/html']]))->status === 403, 'editors may not');
});

test('plugins: local plugins need the .env.php switch, run under LouLocal\\, and are removed with or without data', function () {
    $root = install();
    $app = new App($root);
    $zip = Package::build(plugin_fixture(), temp_dir(), null);
    try {
        (new Store($app))->installZip($zip);
        check(false, 'unsigned zip without the switch');
    } catch (LouException $e) {
        contains($e->getMessage(), 'not signed');
    }
    file_put_contents("$root/.env.php", "<?php return ['local_plugins' => true];\n");
    $app = new App($root);
    try {
        (new Store($app))->installZip($zip, true);
        check(false, 'officialOnly refuses unsigned zips');
    } catch (LouException) {
    }
    $m = (new Store($app))->installZip($zip);
    check(!$m->official && is_file("$root/local-plugins/hello/Plugin.php"), 'installed as a local plugin');
    $reserved = Package::build(plugin_fixture('forms', 'LouLocal\\Forms'), temp_dir(), null);
    try {
        (new Store($app))->installZip($reserved);
        check(false, 'an official id must be signed');
    } catch (LouException $e) {
        contains($e->getMessage(), 'official');
    }

    $manager = plugin_manager($app);
    $manager->enable('hello');
    check(is_file("$root/public/_lou/hello.php"), 'endpoint stub written');
    $r = Stub::handle(new App($root), 'hello', 'hello', new Request('GET'));
    check($r->status === 200 && json_decode($r->body, true) === ['hello' => 'world'], $r->body);
    $db = new Lou\Db\Database($app->databaseFile());
    $db->run('INSERT INTO hello_rows (id) VALUES (1)');
    try {
        $manager->remove('hello', true);
        check(false, 'an enabled plugin cannot be removed');
    } catch (LouException) {
    }
    $manager->disable('hello');
    check(!is_file("$root/public/_lou/hello.php"), 'stub gone');
    $count = (int) $db->run('SELECT COUNT(*) FROM submissions')->fetchColumn();
    $manager->remove('hello', true, $db);
    check(!is_dir("$root/local-plugins/hello"), 'folder gone');
    check((int) $db->run('SELECT COUNT(*) FROM hello_rows')->fetchColumn() === 0, 'its own table emptied');
    check((int) $db->run('SELECT COUNT(*) FROM submissions')->fetchColumn() === $count, 'a local plugin can never empty Lou\'s tables');
    check(!isset(Settings::read($app)['plugins']['hello']), 'its settings gone');
});

test('plugins: the admin upload of a plugin not made by Lou needs the password again', function () {
    [$admin, , $app] = admin_setup();
    file_put_contents($app->root . '/.env.php', "<?php return ['local_plugins' => true];\n");
    [$admin] = [new AdminApp(new App($app->root), new Lou\Db\Database($app->databaseFile()), new Lou\Admin\ArraySession(['user' => 'bence', 'role' => 'admin',
        'sv' => (new Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('bence'), 'started' => time(), 'seen' => time(), 'csrf' => 'tok']))];
    $zip = Package::build(plugin_fixture(), temp_dir(), null);
    $files = ['plugin' => ['tmp_name' => $zip, 'error' => UPLOAD_ERR_OK, 'name' => 'hello.zip', 'size' => filesize($zip)]];
    $r = $admin->handle(admin_req('POST', 'plugin-upload', [], ['headers' => ['accept' => 'text/html']], $files));
    contains($r->body, 'type your password', strip_tags(preg_replace('/.*<main/s', '', $r->body)));
    $r = $admin->handle(admin_req('POST', 'plugin-upload', ['password' => 'wrong'], ['headers' => ['accept' => 'text/html']], $files));
    contains($r->body, 'password or the two-step code is wrong');
    check(!is_dir($app->root . '/local-plugins/hello'), 'nothing installed yet');
    $r = $admin->handle(admin_req('POST', 'plugin-upload', ['password' => 'correct horse battery'], ['headers' => ['accept' => 'text/html']], $files));
    check($r->status === 303 && is_dir($app->root . '/local-plugins/hello'), 'installed after the password: ' . $r->body);
    $page = $admin->handle(admin_req('GET', 'plugins', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($page, 'Local plugins are allowed on this server.');
    contains($page, 'Not from Lou');
    $remove = $admin->handle(admin_req('GET', 'plugin-remove', [], ['headers' => ['accept' => 'text/html'], 'query' => ['id' => 'hello']]));
    contains($remove->body, 'Delete its data too');
    $r = $admin->handle(admin_req('POST', 'plugin-remove', ['id' => 'hello', 'data' => 'keep'], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303 && !is_dir($app->root . '/local-plugins/hello'), 'removed');
});

test('plugins: describe_site lists the enabled plugins and their part of the guide', function () {
    $root = install();
    $app = new App($root);
    $tools = new Lou\Bridge\Tools($app, new Lou\Db\Database($app->databaseFile()), 'llm:test');
    $d = $tools->call('describe_site', []);
    check(($d['enabled_plugins'] ?? null) === ['forms'], json_encode($d['enabled_plugins'] ?? null));
    check(isset($d['forms']['contact']), 'forms with their fields');
    contains($d['guide'], '$v->forms->fields(');
});

test('plugins: release zips carry a copy of each official plugin, without its tests', function () {
    if (!function_exists('sodium_crypto_sign_keypair')) {
        return;
    }
    $keys = Release::keyPair();
    $dir = temp_dir() . '/x';
    Release::extract(release_zip('2.0.0', $keys), $dir, $keys['public']);
    check(is_file("$dir/" . Release::DIR . '/starters/plugins/forms/plugin.json'), 'forms seed copy');
    check(is_file("$dir/" . Release::DIR . '/starters/plugins/forms/public/forms.js'), 'with its public files');
    check(!is_dir("$dir/" . Release::DIR . '/starters/plugins/forms/tests'), 'no tests');
    check(!is_file("$dir/" . Release::DIR . '/stubs/_lou/submit.php'), 'no submit stub in core');
});

test('plugins: the installer offers the plugins that came with Lou, and Updates lists plugin updates', function () {
    check(isset(Plugins::seeds(install())['forms']), 'forms is a seed');
    [$admin, , $app] = admin_setup();
    $m = Plugins::of($app)->get('forms');
    Fs::writeJson($app->varDir . '/plugin-index.json', ['generated' => gmdate('c'), 'plugins' => ['forms' => ['name' => 'Forms', 'versions' => [
        ['version' => '9.0.0', 'lou' => '>=0.1 <99.0', 'sha256' => str_repeat('a', 64), 'url' => 'https://github.com/Lou-CMS/Lou/releases/download/plugins/x.zip'],
    ]]]]);
    $html = ['headers' => ['accept' => 'text/html']];
    $updates = $admin->handle(admin_req('GET', 'updates', [], $html))->body;
    contains($updates, 'Plugin updates');
    contains($updates, "Forms: $m->version → 9.0.0");
    $plugins = $admin->handle(admin_req('GET', 'plugins', [], $html))->body;
    contains($plugins, '9.0.0 available');
    contains($plugins, '1 plugin update');
    // plugins not installed yet: name, version and description, nothing else (the description says what it adds)
    Fs::writeJson($app->varDir . '/plugin-index.json', ['generated' => gmdate('c'), 'plugins' => ['acme-extra' => ['name' => 'Acme extra', 'summary' => 'Adds acme things.',
        'exposes' => ['stores_visitor_data' => true], 'versions' => [['version' => '1.0.0', 'lou' => '>=0.1 <99.0', 'sha256' => str_repeat('a', 64), 'url' => 'https://github.com/Lou-CMS/Lou/releases/download/plugins/y.zip']]]]]);
    $plugins = $admin->handle(admin_req('GET', 'plugins', [], $html))->body;
    contains($plugins, 'Adds acme things.');
    check(!str_contains($plugins, '<th>Adds</th>'), 'no "Adds" column');
});

test('plugins: right after an update from 0.10, a cached old AdminApp still finds its traits', function () {
    // 0.10's AdminApp used Routes\SubmissionRoutes; PHP's opcode cache can serve it for a moment after the update
    check(trait_exists(Lou\Admin\Routes\SubmissionRoutes::class) && (new ReflectionClass(Lou\Admin\Routes\SubmissionRoutes::class))->getMethods() === [], 'empty stand-in trait');
    contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/Setup/Deployer.php'), 'self::clearOpcache();');
});
