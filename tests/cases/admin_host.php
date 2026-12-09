<?php

declare(strict_types=1);

use Lou\Admin\AdminAccess;
use Lou\Admin\AdminApp;
use Lou\Admin\ArraySession;
use Lou\Admin\Users;
use Lou\App;
use Lou\Build\ErrorPages;
use Lou\Bridge\OAuthServer;
use Lou\Build\Builder;
use Lou\Db\Database;
use Lou\Http\CloudflareAccess;
use Lou\Http\HttpClient;
use Lou\Http\Request;
use Lou\LouException;
use Lou\Support\Fs;

/** Serves a Cloudflare Access team's public keys (…/cdn-cgi/access/certs), or fails. */
final class FakeAccessCerts implements HttpClient
{
    /** @var array<string, string> kid => PEM */
    public array $certs = [];
    public bool $down = false;
    public int $calls = 0;

    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $this->calls++;
        if ($this->down) {
            throw new LouException('network down');
        }
        $list = [];
        foreach ($this->certs as $kid => $pem) {
            $list[] = ['kid' => $kid, 'cert' => $pem];
        }
        return ['status' => 200, 'body' => json_encode(['keys' => [], 'public_cert' => $list[0] ?? null, 'public_certs' => $list])];
    }
}

const AH_TEAM = 'acme.cloudflareaccess.com';
const AH_AUD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

/** A fresh RSA key pair: [private key, public key PEM]. */
function ah_keys(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    return [$key, openssl_pkey_get_details($key)['key']];
}

/** A Cloudflare Access style token (RS256) with the given claims over sensible defaults. */
function ah_jwt($key, string $kid, array $claims = [], string $alg = 'RS256'): string
{
    $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $h = $b64(json_encode(['alg' => $alg, 'kid' => $kid, 'typ' => 'JWT']));
    $p = $b64(json_encode($claims + ['aud' => [AH_AUD], 'iss' => 'https://' . AH_TEAM, 'email' => 'admin@example.com',
        'iat' => time() - 10, 'nbf' => time() - 10, 'exp' => time() + 3600, 'type' => 'app']));
    openssl_sign("$h.$p", $sig, $key, OPENSSL_ALGO_SHA256);
    return "$h.$p." . $b64($sig);
}

/** A built install with a real site address, an admin and the given server settings. */
function ah_setup(array $settings = [], string $env = ''): array
{
    $root = install();
    Fs::writeJson("$root/var/settings.json", $settings + ['base_url' => 'https://www.acme.test']);
    if ($env !== '') {
        Fs::write("$root/.env.php", "<?php return $env;");
    }
    $app = new App($root);
    (new Builder($app))->build();
    (new Users($app->varDir . '/users.json'))->add('bence', 'correct horse battery', 'admin');
    return [$app, new Database($app->databaseFile())];
}

function ah_admin(App $app, Database $db, ?FakeAccessCerts $http = null, bool $loggedIn = true): AdminApp
{
    $t = time();
    $session = new ArraySession($loggedIn ? ['user' => 'bence', 'role' => 'admin', 'sv' => (new Users($app->varDir . '/users.json'))->sessionVersion('bence'),
        'started' => $t, 'seen' => $t, 'csrf' => 'tok'] : []);
    $admin = new AdminApp($app, $db, $session);
    $admin->useAccess(new AdminAccess($app, $http ?? new FakeAccessCerts()));
    return $admin;
}

function ah_req(string $method, string $route, string $host, array $post = [], array $headers = []): Request
{
    if ($method === 'POST') {
        $post += ['_csrf' => 'tok'];
    }
    return new Request($method, ['r' => $route], $post, $headers + ['host' => $host, 'accept' => 'text/html'], '203.0.113.9', 0, [], '', true);
}

test('admin host: without the setting the admin answers on any address', function () {
    [$app, $db] = ah_setup();
    check(ah_admin($app, $db)->handle(ah_req('GET', 'dashboard', 'www.acme.test'))->status === 200, 'site address');
    check(ah_admin($app, $db)->handle(ah_req('GET', 'dashboard', 'anything.example'))->status === 200, 'any address');
    check(!str_contains((string) file_get_contents($app->outputDir() . '/.htaccess'), 'HTTP_HOST'), 'no host rule in .htaccess');
});

test('admin host: with the setting the admin is a plain 404 everywhere else, also for logged-out pages and posts', function () {
    [$app, $db] = ah_setup(['admin_host' => 'admin.acme.test']);
    $admin = ah_admin($app, $db);
    foreach (['www.acme.test', 'acme.test', 'admin.acme.test.evil.example', ''] as $host) {
        $r = $admin->handle(ah_req('GET', 'dashboard', $host));
        check($r->status === 404 && $r->body === ErrorPages::response($app, 404)->body, "refused on '$host'");
    }
    check(ah_admin($app, $db, null, false)->handle(ah_req('GET', 'login', 'www.acme.test'))->status === 404, 'login page hidden too');
    check(ah_admin($app, $db, null, false)->handle(ah_req('POST', 'login', 'www.acme.test', ['user' => 'bence', 'password' => 'correct horse battery']))->status === 404, 'login post refused');
    check($admin->handle(ah_req('GET', 'dashboard', 'admin.acme.test'))->status === 200, 'own address');
    check($admin->handle(ah_req('GET', 'dashboard', 'ADMIN.acme.test:443'))->status === 200, 'case and port do not matter');
    // the web root's .htaccess serves only the admin folder (and certificate checks) on the admin address
    $ht = (string) file_get_contents($app->outputDir() . '/.htaccess');
    contains($ht, 'RewriteCond %{HTTP_HOST} ^admin\.acme\.test(:\d+)?$ [NC]');
    contains($ht, 'RewriteRule !^(_lou/|\.well-known/) - [R=404,L]');
});

test('admin host: a broken value fails closed, and .env.php wins over the Security page (the way back in)', function () {
    [$app, $db] = ah_setup(['admin_host' => 'not a host/']);
    check(ah_admin($app, $db)->handle(ah_req('GET', 'dashboard', 'www.acme.test'))->status === 404, 'typo does not open the admin everywhere');
    [$app, $db] = ah_setup(['admin_host' => 'admin.acme.test'], "['admin_host' => '']");
    check(ah_admin($app, $db)->handle(ah_req('GET', 'dashboard', 'www.acme.test'))->status === 200, ".env.php '' turns it off without a rebuild");
    [$app, $db] = ah_setup([], "['admin_host' => 'cms.acme.test']");
    check(ah_admin($app, $db)->handle(ah_req('GET', 'dashboard', 'www.acme.test'))->status === 404, '.env.php can set it');
    $page = ah_admin($app, $db)->handle(ah_req('GET', 'security', 'cms.acme.test'));
    contains($page->body, 'name="admin_host" value="cms.acme.test" placeholder="admin.acme.test" autocomplete="off" spellcheck="false" disabled');
    contains($page->body, '(<code>admin_host</code>). Change it there.');
});

test('admin host: site files cannot set it', function () {
    $root = install();
    Fs::write("$root/site/config.php", str_replace('return [', "return [\n    'admin_host' => 'evil.example', 'cloudflare_access' => ['team' => 'x', 'aud' => 'y'],", (string) file_get_contents("$root/site/config.php")));
    $app = new App($root);
    check(!isset($app->config['admin_host']) && (new AdminAccess($app))->host() === '' && (new AdminAccess($app))->cloudflare() === null, 'ignored');
});

test('admin host: emailed links and the assistants\' sign-in go to the admin address, never the request\'s Host', function () {
    [$app, $db] = ah_setup(['admin_host' => 'admin.acme.test']);
    $mailer = new ArrayMailer();
    $admin = ah_admin($app, $db);
    $integrations = new \Lou\Integrations($app, \Lou\Env::load($app));
    $integrations->useMailer($mailer);
    $admin->useIntegrations($integrations);
    $admin->handle(ah_req('POST', 'user-invite', 'admin.acme.test', ['name' => 'anna', 'email' => 'anna@example.com', 'role' => 'editor']));
    check(count($mailer->sent) === 1, 'invite sent');
    contains($mailer->sent[0]->text, 'https://admin.acme.test/_lou/admin.php?r=welcome&t=');
    // oauth.php (on the site address) forwards the person to the consent screen on the admin address
    (new \Lou\Bridge\McpSwitch($app, $db))->enable(0, 'test');
    $r = (new OAuthServer($app, $db))->handle(new Request('GET', ['authorize' => '', 'client_id' => 'x'], [], ['host' => 'www.acme.test'], '', 0, [], '', true));
    check($r->status === 302 && str_starts_with($r->headers['Location'], 'https://admin.acme.test/_lou/oauth.php?r=authorize&'), $r->headers['Location'] ?? '');
    // without the setting it stays a relative link on the same address
    [$app2, $db2] = ah_setup();
    (new \Lou\Bridge\McpSwitch($app2, $db2))->enable(0, 'test');
    $r = (new OAuthServer($app2, $db2))->handle(new Request('GET', ['authorize' => '', 'client_id' => 'x'], [], ['host' => 'www.acme.test'], '', 0, [], '', true));
    check(str_starts_with($r->headers['Location'], '/_lou/oauth.php?r=authorize&'), 'relative without it');
});

test('admin host: the Security page only saves an address you are already using, and never the site address', function () {
    [$app, $db] = ah_setup();
    $admin = ah_admin($app, $db);
    $page = $admin->handle(ah_req('GET', 'security', 'www.acme.test'));
    contains($page->body, 'id="admin-address"');
    contains($page->body, 'You are on <strong>www.acme.test</strong> now.');
    $r = $admin->handle(ah_req('POST', 'admin-access', 'www.acme.test', ['admin_host' => 'admin.acme.test']));
    contains($r->body, 'Open the admin at https://admin.acme.test/_lou/admin.php?r=security and save this setting there.');
    check(!isset($app->settings()['admin_host']), 'not saved from another address');
    contains($admin->handle(ah_req('POST', 'admin-access', 'www.acme.test', ['admin_host' => 'www.acme.test']))->body, 'must be different from the site address');
    contains($admin->handle(ah_req('POST', 'admin-access', 'admin.acme.test', ['admin_host' => 'https://admin.acme.test/x']))->body, 'must be a host name');
    check($admin->handle(ah_req('POST', 'admin-access', 'admin.acme.test', ['admin_host' => 'admin.acme.test', '_csrf' => 'bad']))->status === 403, 'CSRF');
    $r = $admin->handle(ah_req('POST', 'admin-access', 'admin.acme.test', ['admin_host' => 'https://Admin.acme.test/']));
    check($r->status === 303, $r->body);
    check((new App($app->root))->settings()['admin_host'] === 'admin.acme.test', 'saved, normalised');
    contains((string) file_get_contents($app->outputDir() . '/.htaccess'), '^admin\.acme\.test(:\d+)?$', 'live site rebuilt with the rule');
    // turning it off again (from the admin address, the only place it answers now)
    $admin = ah_admin(new App($app->root), $db);
    check($admin->handle(ah_req('POST', 'admin-access', 'admin.acme.test', ['admin_host' => '']))->status === 303, 'off');
    check(!isset((new App($app->root))->settings()['admin_host']), 'removed');
    check(!str_contains((string) file_get_contents($app->outputDir() . '/.htaccess'), 'HTTP_HOST'), 'rule gone');
    // editors can't
    $users = new Users($app->varDir . '/users.json');
    $users->add('kliens', 'kliens-jelszo-12', 'editor');
    $session = new ArraySession(['user' => 'kliens', 'role' => 'editor', 'sv' => $users->sessionVersion('kliens'), 'started' => time(), 'seen' => time(), 'csrf' => 'tok']);
    check((new AdminApp($app, $db, $session))->handle(ah_req('POST', 'admin-access', 'admin.acme.test', ['admin_host' => 'admin.acme.test']))->status === 403, 'admins only');
});

test('admin host: needs a real site address first (previews, share links and assistants keep using it)', function () {
    [$app, $db] = ah_setup(['base_url' => 'https://example.com']);
    contains(ah_admin($app, $db)->handle(ah_req('POST', 'admin-access', 'admin.example.org', ['admin_host' => 'admin.example.org']))->body, 'Set the site address on the Settings page first.');
});

test('cloudflare access: only requests with a valid token for the team and application get in', function () {
    [$key, $pem] = ah_keys();
    [$otherKey] = ah_keys();
    $http = new FakeAccessCerts();
    $http->certs = ['k1' => $pem];
    [$app, $db] = ah_setup(['admin_host' => 'admin.acme.test', 'cloudflare_access' => ['team' => AH_TEAM, 'aud' => AH_AUD]]);
    $admin = ah_admin($app, $db, $http);
    $get = fn (array $h) => $admin->handle(ah_req('GET', 'dashboard', 'admin.acme.test', [], $h))->status;
    check($get([]) === 404, 'no token: someone went straight to the server');
    check($get(['cf-access-jwt-assertion' => ah_jwt($key, 'k1')]) === 200, 'valid token');
    check($get(['cf-access-jwt-assertion' => ah_jwt($otherKey, 'k1')]) === 404, 'signed by someone else');
    check($get(['cf-access-jwt-assertion' => ah_jwt($key, 'k1', ['aud' => ['bbbb']])]) === 404, 'another Access application');
    check($get(['cf-access-jwt-assertion' => ah_jwt($key, 'k1', ['iss' => 'https://evil.cloudflareaccess.com'])]) === 404, 'another team');
    check($get(['cf-access-jwt-assertion' => ah_jwt($key, 'k1', ['exp' => time() - 3600])]) === 404, 'expired');
    check($get(['cf-access-jwt-assertion' => ah_jwt($key, 'k1', [], 'HS256')]) === 404, 'other algorithm');
    check($get(['cf-access-jwt-assertion' => 'garbage']) === 404, 'garbage');
    check($admin->handle(ah_req('GET', 'dashboard', 'www.acme.test', [], ['cf-access-jwt-assertion' => ah_jwt($key, 'k1')]))->status === 404, 'a token does not open the site address');
    contains((string) file_get_contents($app->varDir . '/logs/error.log'), "access-refused: Refused: Cloudflare Access: no Access token");
    // the keys were fetched once and cached
    check($http->calls === 1, 'one fetch');
    check(str_contains((string) file_get_contents($app->varDir . '/cloudflare-access.json'), 'k1'), 'cached in var/');
});

test('cloudflare access: rotated keys are fetched again, and cached keys keep working while Cloudflare is unreachable', function () {
    [$key1, $pem1] = ah_keys();
    [$key2, $pem2] = ah_keys();
    $http = new FakeAccessCerts();
    $http->certs = ['k1' => $pem1];
    [$app] = ah_setup();
    $now = time();
    $v = fn (int $at) => new CloudflareAccess(AH_TEAM, AH_AUD, $app->varDir . '/cf.json', $http, $at);
    check($v($now)->verify(ah_jwt($key1, 'k1')) !== null, 'first key');
    $http->certs = ['k2' => $pem2];
    check($v($now + 10)->verify(ah_jwt($key2, 'k2')) === null, 'new key id: not again within 5 minutes');
    check($v($now + 400)->verify(ah_jwt($key2, 'k2', ['exp' => $now + 3600])) !== null, 'new key id: fetched again after the gap');
    $http->down = true;
    $c = $v($now + 30000);
    check($c->verify(ah_jwt($key2, 'k2', ['exp' => $now + 40000])) !== null, 'stale cache still used when the fetch fails');
    $http2 = new FakeAccessCerts();
    $http2->down = true;
    $none = new CloudflareAccess(AH_TEAM, AH_AUD, $app->varDir . '/none.json', $http2, $now);
    check($none->verify(ah_jwt($key1, 'k1')) === null && str_contains($none->failure(), 'no public key'), 'no keys at all: closed');
});

test('cloudflare access: a verified request gets the visitor\'s IP from CF-Connecting-IP, an unverified one never does', function () {
    [$key, $pem] = ah_keys();
    $http = new FakeAccessCerts();
    $http->certs = ['k1' => $pem];
    [$app] = ah_setup(['cloudflare_access' => ['team' => 'acme', 'aud' => AH_AUD]]);
    $access = new AdminAccess($app, $http);
    $req = ah_req('GET', 'dashboard', 'www.acme.test', [], ['cf-access-jwt-assertion' => ah_jwt($key, 'k1'), 'cf-connecting-ip' => '198.51.100.23']);
    check($access->admit($req)?->ip === '198.51.100.23', 'visitor IP from Cloudflare');
    $req = ah_req('GET', 'dashboard', 'www.acme.test', [], ['cf-access-jwt-assertion' => ah_jwt($key, 'k1'), 'cf-connecting-ip' => 'nonsense']);
    check($access->admit($req)?->ip === '203.0.113.9', 'a malformed header is ignored');
    // without the Access check the header is ignored entirely: anyone can send it
    [$app2] = ah_setup();
    $req = ah_req('GET', 'dashboard', 'www.acme.test', [], ['cf-connecting-ip' => '198.51.100.23']);
    check((new AdminAccess($app2))->admit($req)?->ip === '203.0.113.9', 'not trusted without a verified token');
});

test('cloudflare access: the Security page turns it on only from a request that passed that Access application; .env.php false turns it off', function () {
    [$key, $pem] = ah_keys();
    $http = new FakeAccessCerts();
    $http->certs = ['k1' => $pem];
    [$app, $db] = ah_setup(['admin_host' => 'admin.acme.test']);
    $admin = ah_admin($app, $db, $http);
    $post = ['admin_host' => 'admin.acme.test', 'cf_team' => 'acme', 'cf_aud' => AH_AUD];
    contains($admin->handle(ah_req('POST', 'admin-access', 'admin.acme.test', $post))->body, 'would lock everyone out');
    contains($admin->handle(ah_req('POST', 'admin-access', 'admin.acme.test', ['cf_aud' => 'short'] + $post))->body, '64 letters and digits');
    contains($admin->handle(ah_req('POST', 'admin-access', 'admin.acme.test', ['cf_team' => 'evil.example'] + $post))->body, 'acme.cloudflareaccess.com');
    contains($admin->handle(ah_req('POST', 'admin-access', 'admin.acme.test', $post, ['cf-access-jwt-assertion' => ah_jwt($key, 'k1', ['aud' => ['cccc']])]))->body, 'would lock everyone out');
    check(!isset((new App($app->root))->settings()['cloudflare_access']), 'nothing saved');
    $r = $admin->handle(ah_req('POST', 'admin-access', 'admin.acme.test', $post, ['cf-access-jwt-assertion' => ah_jwt($key, 'k1')]));
    check($r->status === 303, $r->body);
    check((new App($app->root))->settings()['cloudflare_access'] === ['team' => AH_TEAM, 'aud' => AH_AUD], 'saved, normalised');
    $admin = ah_admin(new App($app->root), $db, $http);
    check($admin->handle(ah_req('GET', 'security', 'admin.acme.test'))->status === 404, 'now required');
    $page = $admin->handle(ah_req('GET', 'security', 'admin.acme.test', [], ['cf-access-jwt-assertion' => ah_jwt($key, 'k1')]));
    contains($page->body, 'Every admin page must come through Cloudflare Access (team <strong>acme.cloudflareaccess.com</strong>).');
    contains($page->body, 'This page came to you through Cloudflare Access.');
    // locked out (team changed, say): .env.php turns the check off at once
    Fs::write($app->root . '/.env.php', "<?php return ['cloudflare_access' => false];");
    check(ah_admin(new App($app->root), $db, $http)->handle(ah_req('GET', 'dashboard', 'admin.acme.test'))->status === 200, '.env.php false');
});
