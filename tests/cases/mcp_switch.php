<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\ArraySession;
use Lou\Admin\Users;
use Lou\App;
use Lou\Bridge\McpServer;
use Lou\Bridge\McpSwitch;
use Lou\Bridge\OAuth;
use Lou\Bridge\OAuthServer;
use Lou\Bridge\Tokens;
use Lou\Build\Builder;
use Lou\Db\Database;
use Lou\Http\Request;
use Lou\Support\Fs;

/** A built site with an admin, an editor and a contributor, and nothing else: as a fresh install. */
function mcp_setup(): array
{
    $root = install();
    $app = new App($root);
    (new Builder($app))->build();
    $users = new Users($app->varDir . '/users.json');
    $users->add('bence', 'correct horse battery', 'admin');
    $users->add('kliens', 'kliens-jelszo-12', 'editor');
    $users->add('anna', 'anna-jelszo-1234', 'contributor');
    return [$app, new Database($app->databaseFile())];
}

function mcp_call(App $app, Database $db, string $token, array $msg = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], array $query = [], ?int $now = null, string $method = 'POST'): Lou\Http\Response
{
    $body = json_encode($msg);
    $headers = ['content-type' => 'application/json'] + ($token !== '' ? ['authorization' => "Bearer $token"] : []);
    return (new McpServer($app, $db, $now))->handle(new Request($method, $query, [], $headers, '198.51.100.9', strlen($body), [], $body));
}

function mcp_admin(App $app, Database $db, string $user = 'bence'): AdminApp
{
    $users = new Users($app->varDir . '/users.json');
    return new AdminApp($app, $db, new ArraySession(['user' => $user, 'role' => (string) $users->role($user), 'sv' => $users->sessionVersion($user),
        'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
}

function mcp_req(string $method, string $route, array $post = [], array $query = []): Request
{
    return new Request($method, ['r' => $route] + $query, $method === 'POST' ? $post + ['_csrf' => 'tok'] : [], ['host' => 'example.com'], '203.0.113.5');
}

function mcp_stored(App $app): ?array
{
    return Fs::readJson($app->varDir . '/settings.json')['mcp'] ?? null;
}

test('mcp: a new site starts with MCP off, and both endpoints answer with the site\'s own 404 page', function () {
    [$app, $db] = mcp_setup();
    (new McpSwitch($app, $db))->state();
    check(mcp_stored($app) === ['enabled' => false], 'written down once: ' . json_encode(mcp_stored($app)));
    $token = (new Tokens($app->varDir . '/tokens.json'))->create('Later');   // made after the first look: still off
    $notFound = (string) file_get_contents($app->outputDir() . '/404.html');
    check($notFound !== '', 'the build has a 404 page');
    foreach ([
        mcp_call($app, $db, $token),
        mcp_call($app, $db, ''),
        mcp_call($app, $db, '', [], ['openapi' => ''], null, 'GET'),
        mcp_call($app, $db, $token, [], ['tool' => 'describe_site']),
        mcp_call($app, $db, '', [], [], null, 'GET'),
    ] as $i => $r) {
        check($r->status === 404 && $r->body === $notFound, "request $i: $r->status");
        check(!isset($r->headers['WWW-Authenticate']), 'nothing hints at a sign-in');
    }
    $oauth = new OAuthServer($app, $db);
    foreach ([new Request('GET', ['well-known' => 'oauth-authorization-server']), new Request('GET', ['well-known' => 'oauth-protected-resource']),
              new Request('GET', ['authorize' => '', 'client_id' => 'x']), new Request('POST', ['register' => ''], [], [], '', 2, [], '{}'),
              new Request('OPTIONS', ['token' => ''])] as $req) {
        $r = $oauth->handle($req);
        check($r->status === 404 && $r->body === $notFound, 'oauth.php is a 404 too: ' . json_encode($req->query));
    }
    // turning it on brings everything back, nothing was deleted
    (new McpSwitch($app, $db))->enable(0, 'bence');
    check(mcp_call($app, $db, $token)->status === 200, 'the token works again');
    check($oauth->handle(new Request('GET', ['well-known' => 'oauth-authorization-server']))->status === 200, 'and the sign-in metadata');
});

test('mcp: an install updated from before keeps MCP on when it already has assistants, and says why', function () {
    [$app, $db] = mcp_setup();
    $token = (new Tokens($app->varDir . '/tokens.json'))->create('Claude');
    check(mcp_call($app, $db, $token)->status === 200, 'the existing assistant keeps working right after the update');
    $s = mcp_stored($app);
    check($s['enabled'] === true && is_int($s['kept_on']), json_encode($s));
    check((string) $db->run("SELECT detail FROM audit_log WHERE action = 'mcp'")->fetchColumn() === 'kept on: the site already had assistants', 'logged');
    $page = mcp_admin($app, $db)->handle(mcp_req('GET', 'mcp'));
    contains($page->body, 'MCP stayed on when Lou was updated, because this site already had connected assistants.');
    // app credentials made by an admin count too; self-registered apps without a grant don't
    [$app2, $db2] = mcp_setup();
    (new OAuth($db2, new Users($app2->varDir . '/users.json')))->register(['client_name' => 'Studio', 'redirect_uris' => []], false, 'bence');
    check((new McpSwitch($app2, $db2))->on(), 'app credentials keep it on');
    [$app3, $db3] = mcp_setup();
    (new OAuth($db3, new Users($app3->varDir . '/users.json')))->register(['client_name' => 'Stray', 'redirect_uris' => ['https://x.test/cb']], true);
    check(!(new McpSwitch($app3, $db3))->on(), 'a registration nobody approved does not');
    // once turned off, the next look doesn't bring it back
    (new McpSwitch($app, $db))->disable('bence');
    check(!(new McpSwitch($app, $db))->on() && !isset(mcp_stored($app)['kept_on']), 'stays off');
});

test('mcp: a time limit turns MCP off by itself, and the page says when', function () {
    [$app, $db] = mcp_setup();
    $token = (new Tokens($app->varDir . '/tokens.json'))->create('Claude');
    $t0 = 1_800_000_000;
    (new McpSwitch($app, $db, $t0))->enable(3600, 'bence');
    check(mcp_stored($app)['until'] === $t0 + 3600, 'until stored');
    check(mcp_call($app, $db, $token, now: $t0 + 3599)->status === 200, 'on before the time is up');
    check(mcp_call($app, $db, $token, now: $t0 + 3600)->status === 404, 'off when it is');
    $s = mcp_stored($app);
    check($s['enabled'] === false && $s['expired'] === $t0 + 3600 && !isset($s['until']), json_encode($s));
    check((int) $db->run("SELECT COUNT(*) FROM audit_log WHERE action = 'mcp' AND detail = 'off (time was up)'")->fetchColumn() === 1, 'logged once');
    contains(mcp_admin($app, $db)->handle(mcp_req('GET', 'mcp'))->body, 'MCP turned itself off at');
    check(McpSwitch::parseDuration('2h') === 7200 && McpSwitch::parseDuration('30m') === 1800 && McpSwitch::parseDuration('forever') === 0, 'durations');
    check(McpSwitch::parseDuration('0h') === null && McpSwitch::parseDuration('100d') === null && McpSwitch::parseDuration('soon') === null, 'bad durations');
});

test('mcp: settings switch tool groups, sign-in, tokens, ?key= and the REST fallback', function () {
    [$app, $db] = mcp_setup();
    $token = (new Tokens($app->varDir . '/tokens.json'))->create('Claude');
    $switch = new McpSwitch($app, $db);
    $switch->enable(0, 'bence');
    $names = fn (): array => array_column(json_decode(mcp_call($app, $db, $token)->body, true)['result']['tools'], 'name');
    check(in_array('write_site_file', $names(), true) && in_array('list_site_updates', $names(), true), 'all tools by default');

    $switch->configure(['edit' => false, 'history' => false], 'bence');
    $list = $names();
    check(!array_intersect($list, array_merge(McpSwitch::GROUPS['edit'], McpSwitch::GROUPS['history'])), 'switched-off groups are not listed: ' . implode(', ', $list));
    check(in_array('describe_site', $list, true) && in_array('read_site_file', $list, true) && in_array('get_changes', $list, true), 'reading stays');
    $r = json_decode(mcp_call($app, $db, $token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'write_file', 'arguments' => ['path' => 'content/x.json', 'content' => '{}']]])->body, true);
    check($r['result']['isError'] === true && str_contains($r['result']['content'][0]['text'], 'switched this tool off'), 'old names are refused too');
    check(!is_file($app->root . '/var/drafts') || !glob($app->root . '/var/drafts/*/content/x.json'), 'nothing written');
    $init = json_decode(mcp_call($app, $db, $token, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'initialize', 'params' => []])->body, true);
    contains($init['result']['instructions'], 'you can read the site, but not change it');
    check(mcp_call($app, $db, $token, [], ['tool' => 'delete_site_file'])->status === 403, 'REST refuses it as well');
    $paths = array_keys(json_decode(mcp_call($app, $db, '', [], ['openapi' => ''], null, 'GET')->body, true)['paths']);
    check(!array_filter($paths, fn ($p) => str_contains($p, 'write_site_file')) && $paths !== [], 'OpenAPI lists only what is on');

    $switch->configure(['rest' => false], 'bence');
    check(mcp_call($app, $db, $token, [], ['tool' => 'describe_site'])->status === 404, 'REST off');
    check(mcp_call($app, $db, '', [], ['openapi' => ''], null, 'GET')->status === 404, 'OpenAPI off');
    check(mcp_call($app, $db, $token)->status === 200, 'MCP itself still answers');

    check(mcp_call($app, $db, '', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['key' => $token])->status === 200, '?key= on by default');
    $switch->configure(['key_param' => false], 'bence');
    check(mcp_call($app, $db, '', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['key' => $token])->status === 401, '?key= off');
    check(mcp_call($app, $db, $token)->status === 200, 'the header still works');

    $switch->configure(['tokens' => false], 'bence');
    check(mcp_call($app, $db, $token)->status === 401, 'tokens off');
    $switch->configure(['tokens' => true, 'oauth' => false], 'bence');
    $r = mcp_call($app, $db, '');
    check($r->status === 401 && !str_contains($r->headers['WWW-Authenticate'], 'resource_metadata'), 'no sign-in hint: ' . $r->headers['WWW-Authenticate']);
    check((new OAuthServer($app, $db))->handle(new Request('GET', ['well-known' => 'oauth-authorization-server']))->status === 404, 'oauth.php is a 404 with signing in off');
    check(str_contains((string) $db->run("SELECT GROUP_CONCAT(detail, ' | ') FROM audit_log WHERE action = 'mcp'")->fetchColumn(), 'edit off, history off'), 'changes are logged');
});

test('mcp: site/config.php can\'t turn it on, and .env.php can keep it off for good', function () {
    [$app, $db] = mcp_setup();
    file_put_contents($app->siteDir . '/config.php', str_replace('return [', "return [\n    'mcp' => ['enabled' => true],", (string) file_get_contents($app->siteDir . '/config.php')));
    $app = new App($app->root);
    check(!isset($app->config['mcp']['enabled']) || $app->config['mcp']['enabled'] === false, 'site config is ignored');
    check(!(new McpSwitch($app, $db))->on(), 'still off');

    (new McpSwitch($app, $db))->enable(0, 'bence');
    file_put_contents($app->root . '/.env.php', "<?php return ['mcp' => false];\n");
    $switch = new McpSwitch($app, $db);
    check($switch->lockedOff() && !$switch->on(), 'locked off');
    $token = (new Tokens($app->varDir . '/tokens.json'))->create('Claude');
    check(mcp_call($app, $db, $token)->status === 404, '404 while locked');
    $admin = mcp_admin($app, $db);
    $r = $admin->handle(mcp_req('POST', 'mcp-switch', ['mcp' => 'on', 'duration' => '1h']));
    contains($r->body, 'Remove that line to turn it on here.');
    contains($admin->handle(mcp_req('GET', 'mcp'))->body, '<code>.env.php</code>');
});

test('mcp: Settings → MCP turns it on for a while or until turned off, and the top bar switch opens it', function () {
    [$app, $db] = mcp_setup();
    $admin = mcp_admin($app, $db);
    $page = $admin->handle(mcp_req('GET', 'mcp'));
    check($page->status === 200, 'renders');
    contains($page->body, 'class="topbar-mcp"');
    contains($page->body, '<span class="switch" aria-hidden="true"></span><span class="label-long">MCP access</span><span class="label-short">MCP</span><span class="sr">: Off</span>');
    contains($page->body, 'name="duration"');
    contains($page->body, 'href="/_lou/admin.php?r=mcp" aria-current="page"');

    $r = $admin->handle(mcp_req('POST', 'mcp-switch', ['mcp' => 'on', 'duration' => '4h', 'back' => 'r=mcp']));
    check($r->status === 303 && $r->headers['Location'] === '/_lou/admin.php?r=mcp', 'back to the page');
    $s = (new McpSwitch($app, $db))->state();
    check($s['enabled'] && $s['until'] > time() + 14000 && $s['changed_by'] === 'bence', json_encode($s));
    $page = mcp_admin($app, $db)->handle(mcp_req('GET', 'pages'));
    contains($page->body, 'class="topbar-mcp is-on"');
    contains($page->body, '<span class="switch" aria-hidden="true"></span><span class="label-long">MCP access</span><span class="label-short">MCP</span><span class="sr">: On</span>');
    check(!str_contains($page->body, 'name="back" value="r=pages"'), 'no Turn off button in the top bar: the switch opens Settings → MCP');

    // Settings → MCP can send back to any admin page (with its query)
    $r = $admin->handle(mcp_req('POST', 'mcp-switch', ['mcp' => 'off', 'back' => 'r=edit&page=about&lang=en']));
    check($r->headers['Location'] === '/_lou/admin.php?r=edit&page=about&lang=en', $r->headers['Location']);
    check(!(new McpSwitch($app, $db))->on(), 'off');
    foreach (['r=login', 'r=nope', 'https://evil.test/', 'r=mcp-switch'] as $bad) {
        $r = $admin->handle(mcp_req('POST', 'mcp-switch', ['mcp' => 'off', 'back' => $bad]));
        check($r->headers['Location'] === '/_lou/admin.php?r=mcp', "$bad → " . $r->headers['Location']);
    }
    $r = $admin->handle(mcp_req('POST', 'mcp-switch', ['mcp' => 'on', 'duration' => 'forever']));
    check((new McpSwitch($app, $db))->state()['until'] === null && (new McpSwitch($app, $db))->on(), 'until turned off');
    contains($admin->handle(mcp_req('POST', 'mcp-switch', ['mcp' => 'on', 'duration' => '3y']))->body, 'Unknown setting');

    // settings: at least one way to connect
    $r = $admin->handle(mcp_req('POST', 'mcp-settings', ['oauth' => '0', 'tokens' => '0', 'key_param' => '1', 'rest' => '1', 'edit' => '1', 'history' => '1']));
    contains($r->body, 'Leave at least one way to connect on');
    $admin->handle(mcp_req('POST', 'mcp-settings', ['oauth' => '1', 'tokens' => '1', 'key_param' => '0', 'rest' => '0', 'edit' => '1', 'history' => '1']));
    $s = (new McpSwitch($app, $db))->state();
    check(!$s['key_param'] && !$s['rest'] && $s['edit'] && $s['oauth'], json_encode($s));

    // editors see that it is on, without the switch; contributors see nothing
    $editor = mcp_admin($app, $db, 'kliens')->handle(mcp_req('GET', 'dashboard'))->body;
    contains($editor, 'class="topbar-mcp is-on"');
    check(!str_contains($editor, 'r=mcp-switch') && !str_contains($editor, '?r=mcp"'), 'no switch for editors');
    check(mcp_admin($app, $db, 'kliens')->handle(mcp_req('POST', 'mcp-switch', ['mcp' => 'off']))->status === 403, 'editors can\'t switch it');
    check(!str_contains(mcp_admin($app, $db, 'anna')->handle(mcp_req('GET', 'dashboard'))->body, 'topbar-mcp'), 'contributors see nothing');
    (new McpSwitch($app, $db))->disable('bence');
    check(!str_contains(mcp_admin($app, $db, 'kliens')->handle(mcp_req('GET', 'dashboard'))->body, 'topbar-mcp'), 'editors don\'t see it while off');
});

test('mcp: creating a token or app credentials offers to turn MCP on', function () {
    [$app, $db] = mcp_setup();
    $admin = mcp_admin($app, $db);
    $page = $admin->handle(mcp_req('GET', 'assistants'))->body;
    contains($page, 'MCP is off, so assistants can’t connect.');
    contains($page, 'name="mcp_on" value="1" checked');
    check(substr_count($page, 'name="duration"') === 3, 'top, token form, app credentials form');
    $admin->handle(mcp_req('POST', 'token-add', ['name' => 'Kept off', 'mcp_on' => '0']));
    check(!(new McpSwitch($app, $db))->on(), 'unticked: stays off');
    $admin->handle(mcp_req('POST', 'token-add', ['name' => 'Claude', 'mcp_on' => '1', 'duration' => '1d']));
    $s = (new McpSwitch($app, $db))->state();
    check($s['enabled'] && $s['until'] !== null, 'on for a day');
    $page = mcp_admin($app, $db)->handle(mcp_req('GET', 'assistants'))->body;
    check(!str_contains($page, 'name="mcp_on"'), 'no offer while it is on');
    contains($page, 'MCP is on until');
    (new McpSwitch($app, $db))->disable('bence');
    $admin->handle(mcp_req('POST', 'oauth-client-add', ['name' => 'Studio', 'mcp_on' => '1', 'duration' => 'forever']));
    check((new McpSwitch($app, $db))->on(), 'app credentials too');
});

test('mcp: the consent screen explains that MCP is off instead of connecting', function () {
    [$app, $db] = mcp_setup();
    $r = mcp_admin($app, $db, 'kliens')->handle(mcp_req('GET', 'authorize', [], ['client_id' => 'x', 'redirect_uri' => 'https://claude.ai/cb', 'response_type' => 'code']));
    check($r->status === 403, (string) $r->status);
    contains($r->body, 'Ask an administrator to turn it on.');
    $r = mcp_admin($app, $db)->handle(mcp_req('POST', 'authorize', ['client_id' => 'x', 'decision' => 'approve']));
    contains($r->body, 'Turn it on under Settings → MCP');
    // oauth.php's own sign-in and consent screens don't exist while it is off
    $flow = new AdminApp($app, $db, new ArraySession(['after_login' => ['query' => [], 'at' => time()]]), null, true);
    foreach (['login', 'authorize'] as $route) {
        $r = $flow->handle(new Request('GET', ['r' => $route, 'client_id' => 'x'], [], ['host' => 'example.com'], '203.0.113.5'));
        check($r->status === 404, "oauth.php?r=$route: $r->status");
    }
    (new McpSwitch($app, $db))->enable(0, 'bence');
    $r = $flow->handle(new Request('GET', ['r' => 'login'], [], ['host' => 'example.com'], '203.0.113.5'));
    check($r->status === 200, 'the sign-in screen is back: ' . $r->status);
});

test('mcp: php lou mcp shows, turns on for a while, and turns off', function () {
    [$app] = mcp_setup();
    $lou = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/lou') . ' mcp';
    $root = ' --root=' . escapeshellarg($app->root) . ' 2>&1';
    exec("$lou status$root", $out, $code);
    check($code === 0 && implode("\n", $out) === 'MCP is off', implode("\n", $out));
    exec("$lou on --for=2h$root", $out2, $code2);
    check($code2 === 0 && str_starts_with($out2[0] ?? '', 'MCP is on until '), implode("\n", $out2));
    check((new McpSwitch($app))->state()['until'] > time() + 7000, 'two hours');
    exec("$lou on --for=soon$root", $out3, $code3);
    check($code3 !== 0, 'bad duration refused');
    exec("$lou off$root", $out4, $code4);
    check($code4 === 0 && ($out4[0] ?? '') === 'MCP is off' && !(new McpSwitch($app))->on(), implode("\n", $out4));
});

test('mcp: mcp.php and oauth.php are on the live site only while MCP is on, and go when the time is up', function () {
    [$app, $db] = mcp_setup();
    $dir = $app->outputDir() . '/_lou';
    $has = static fn (string $n): bool => is_file("$dir/$n.php");
    check($has('mcp') && $has('oauth'), 'not decided yet on a fresh build: both stay and answer 404');
    (new McpSwitch($app, $db))->disable('bence');
    check(!$has('mcp') && !$has('oauth'), 'off: deleted at once');
    (new Builder(new App($app->root)))->build();
    check(!$has('mcp') && !$has('oauth'), 'and live builds leave them out');
    check($has('admin') && $has('maintenance'), 'the other stubs stay');

    $t0 = 1_800_000_000;
    (new McpSwitch($app, $db, $t0))->enable(3600, 'bence');
    check($has('mcp') && $has('oauth'), 'on: written at once, without a build');
    contains((string) file_get_contents("$dir/mcp.php"), 'Lou\Bridge\Endpoint::run(' . var_export($app->root, true) . ')', 'pointing at Lou core');
    (new Builder(new App($app->root)))->build();
    check($has('mcp') && $has('oauth'), 'builds keep them while on');
    (new McpSwitch($app, $db, $t0))->configure(['oauth' => false], 'bence');
    check($has('mcp') && !$has('oauth'), 'signing in off: no oauth.php');
    (new McpSwitch($app, $db, $t0))->configure(['oauth' => true], 'bence');
    check($has('oauth'), 'back');

    $token = (new Tokens($app->varDir . '/tokens.json'))->create('Claude');
    check(mcp_call($app, $db, $token, now: $t0 + 3600)->status === 404, 'the first request after the time is up gets 404');
    check(!$has('mcp') && !$has('oauth'), 'and deletes both');
});
