<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\Users;
use Lou\App;
use Lou\Build\Builder;
use Lou\Captcha\ProofOfWork;
use Lou\Captcha\Protection;
use Lou\Db\Database;
use Lou\Env;
use Lou\Http\Request;
use Lou\Integrations;
use Lou\LouException;
use Lou\Support\Fs;

/** Solves a built-in puzzle the way captcha.js does, and returns the answer for the "pow" field. */
function pow_solve(array $c): string
{
    for ($n = 0; $n <= $c['maxnumber']; $n++) {
        if (hash('sha256', $c['salt'] . $n) === $c['challenge']) {
            return base64_encode((string) json_encode(['algorithm' => $c['algorithm'], 'challenge' => $c['challenge'], 'number' => $n, 'salt' => $c['salt'], 'signature' => $c['signature']]));
        }
    }
    throw new RuntimeException('puzzle has no solution');
}

/** The puzzle embedded in an admin page (login, forgot password), or null. */
function pow_from_page(string $html): ?array
{
    return preg_match('/data-pow-challenge="([^"]*)"/', $html, $m) ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : null;
}

function protection_settings(App $app, array $protection): App
{
    Fs::writeJson($app->varDir . '/settings.json', ['protection' => $protection] + $app->settings());
    return new App($app->root);
}

/** A guest (or $user) admin whose emails and outgoing HTTP are captured. @return array{0: AdminApp, 1: ArrayMailer, 2: FakeHttp} */
function protection_admin(App $app, ?string $user = null): array
{
    $mailer = new ArrayMailer();
    $http = new FakeHttp();
    [$admin] = users_admin($app, $user, $mailer);
    $integrations = new Integrations($app, Env::load($app), $http);
    $integrations->useMailer($mailer);
    $admin->useIntegrations($integrations);
    return [$admin, $mailer, $http];
}

function login_req(array $post, string $ip = '203.0.113.9', array $headers = ['accept' => 'text/html']): Request
{
    return new Request('POST', ['r' => 'login'], $post, $headers + ['host' => 'example.com'], $ip, 0, [], https: true);
}

test('protection: built-in puzzles verify once, for their purpose, until they expire', function () {
    $root = install();
    $db = new Database((new App($root))->databaseFile());
    $pow = new ProofOfWork('key', $db, 5000, 'login');
    $c = $pow->challenge();
    check($c['algorithm'] === 'SHA-256' && $c['maxnumber'] === 5000 && strlen($c['challenge']) === 64 && str_contains($c['salt'], '&for=login'), 'challenge format');
    $answer = pow_solve($c);
    check($pow->verify($answer, '1.2.3.4'), 'a solved puzzle passes');
    check(!$pow->verify($answer, '1.2.3.4'), 'but only once');

    $c = $pow->challenge();
    $answer = pow_solve($c);
    check(!(new ProofOfWork('key', $db, 5000, 'form:contact'))->verify($answer, ''), 'a login puzzle is no good for a form');
    check(!(new ProofOfWork('other key', $db, 5000, 'login'))->verify($answer, ''), 'signed with the server key');
    check(!(new ProofOfWork('key', $db, 5000, 'login', time() + ProofOfWork::TTL + 1))->verify($answer, ''), 'puzzles expire');
    $p = json_decode(base64_decode($answer), true);
    $wrong = base64_encode((string) json_encode(['number' => $p['number'] + 1] + $p));
    $longer = base64_encode((string) json_encode(['salt' => str_replace('expires=', 'expires=9', $p['salt'])] + $p));
    foreach ([$wrong, $longer, '', 'bm9wZQ==', base64_encode('{"algorithm":"SHA-1"}'), str_repeat('A', 3000)] as $bad) {
        check(!$pow->verify($bad, ''), 'rejects ' . substr($bad, 0, 20));
    }
    check($pow->verify($answer, ''), 'the real answer still works after the bad ones');
});

test('protection: site files can\'t change login protection; the admin\'s form settings win over site/config.php', function () {
    $root = install();
    $cfg = require "$root/site/config.php";
    $cfg['protection'] = ['login' => ['captcha' => 'off', 'ip_limit' => 1000]];
    $cfg['forms']['contact']['captcha'] = 'turnstile';
    $cfg['forms']['contact']['rate_limit'] = ['max' => 50, 'window' => 60];
    file_put_contents("$root/site/config.php", '<?php return ' . var_export($cfg, true) . ';');
    $app = new App($root);
    $p = new Protection($app);
    check($p->login() === Protection::LOGIN_DEFAULTS, 'protection in site/config.php is ignored');
    check($p->formCaptcha('contact') === 'turnstile' && !$p->formCaptchaFromAdmin('contact'), 'the site file decides until the admin does');
    check($p->formCaptcha('newsletter') === 'builtin', 'forms that choose nothing get the built-in check');
    check($p->formRateLimit('contact') === ['max' => 50, 'window' => 60] && $p->formRateLimit('newsletter') === ['max' => 5, 'window' => 600], 'per-form rate limit from config, else the site-wide one');
    $app = protection_settings($app, ['forms' => ['contact' => ['captcha' => 'none', 'max' => 2, 'window' => 300]]]);
    $p = new Protection($app);
    check($p->formCaptcha('contact') === null && $p->formCaptchaFromAdmin('contact'), 'the admin turned it off');
    check($p->formRateLimit('contact') === ['max' => 2, 'window' => 300], 'the admin\'s limit wins');
    check(Protection::normaliseLogin(['captcha' => 'bogus', 'provider' => 'x', 'ip_limit' => 0, 'after' => 99])
        === ['captcha' => 'after', 'provider' => 'builtin', 'after' => 50, 'ip_limit' => 3, 'account_limit' => 20, 'notify' => true], 'values are kept in range');
});

test('protection: forms with the built-in check get its field and script, the token comes with a puzzle, and answers are checked', function () {
    [$forms, $db, , $mailer, $app] = forms_setup();
    $app = protection_settings($app, ['forms' => ['contact' => ['captcha' => 'builtin']], 'strength' => 'light']);
    (new Builder($app))->build();
    $html = (string) file_get_contents($app->outputDir() . '/kapcsolat/index.html');
    contains($html, '<input type="hidden" name="pow" value="">');
    contains($html, '/captcha.js" defer></script><script src="/_lou/forms.js"');
    check(!str_contains($html, 'cf-turnstile'), 'no widget for the built-in check');
    $home = (string) file_get_contents($app->outputDir() . '/index.html');
    check(!str_contains($home, 'name="pow"'), 'the newsletter form (no check) has no puzzle field');

    $forms = new Lou\Plugin\Forms\FormProcessor($app, $db, new Integrations($app, Env::load($app), new FakeHttp()));
    $integrations = new Integrations($app, Env::load($app), new FakeHttp());
    $integrations->useMailer($mailer);
    $forms = new Lou\Plugin\Forms\FormProcessor($app, $db, $integrations);
    $token = json_decode($forms->handle(new Request('GET', ['token' => 'contact']))->body, true);
    check(isset($token['token'], $token['challenge']) && $token['challenge']['maxnumber'] === Protection::STRENGTHS['light'], 'the token response carries a puzzle');
    check(!isset(json_decode($forms->handle(new Request('GET', ['token' => 'newsletter']))->body, true)['challenge']), 'only for forms that use it');

    $r = $forms->handle(post(contact_data()));
    check($r->status === 422 && str_contains($r->body, 'spam'), 'no answer: refused, got ' . $r->status);
    $answer = pow_solve($token['challenge']);
    $r = $forms->handle(post(contact_data(['pow' => $answer])));
    check($r->status === 200 && count($mailer->sent) === 1, 'a solved puzzle goes through: ' . $r->body);
    check($forms->handle(post(contact_data(['pow' => $answer]), ip: '203.0.113.8'))->status === 422, 'an answer works once');
});

test('protection: the login asks for the built-in check after a few failures, and the check is enforced', function () {
    [, , $app] = admin_setup();
    [$guest] = protection_admin($app);
    check(pow_from_page($guest->handle(admin_req('GET', 'login', [], HTML))->body) === null, 'nobody sees it at first');
    for ($i = 0; $i < 3; $i++) {
        check($guest->handle(login_req(['user' => 'bence', 'password' => 'wrong']))->status === 401, 'wrong password');
    }
    $page = $guest->handle(admin_req('GET', 'login', [], HTML));
    $c = pow_from_page($page->body);
    check($c !== null && str_contains($page->body, '/captcha.js'), 'after 3 failures the login has a puzzle');
    check($page->headers['Content-Security-Policy'] === AdminApp::CSP, 'the built-in check needs no outside scripts');
    $r = $guest->handle(login_req(['user' => 'bence', 'password' => 'correct horse battery']));
    check($r->status === 422 && str_contains($r->body, 'security check'), 'right password but no answer: refused, got ' . $r->status);
    $r = $guest->handle(login_req(['user' => 'bence', 'password' => 'correct horse battery', 'pow' => pow_solve($c)]));
    check($r->status === 303, 'with the answer the login works, got ' . $r->status);

    // the account being guessed triggers it too, from a fresh address
    [, , $app2] = admin_setup();
    [$guest2] = protection_admin($app2);
    foreach (['198.51.100.1', '198.51.100.2', '198.51.100.3'] as $ip) {
        $guest2->handle(login_req(['user' => 'kliens', 'password' => 'wrong'], $ip));
    }
    $r = $guest2->handle(login_req(['user' => 'kliens', 'password' => 'kliens-jelszo-12'], '198.51.100.50'));
    check($r->status === 422 && pow_from_page($r->body) !== null, 'the account asks for the check from any address');
    check($guest2->handle(login_req(['user' => 'bence', 'password' => 'correct horse battery'], '198.51.100.51'))->status === 303, 'other accounts are not affected');

    // always / off
    $app3 = protection_settings($app2, ['login' => ['captcha' => 'always']]);
    [$guest3] = protection_admin($app3);
    check(pow_from_page($guest3->handle(admin_req('GET', 'login', [], HTML))->body) !== null, 'always: on the first visit');
    check(pow_from_page($guest3->handle(admin_req('GET', 'forgot', [], HTML))->body) !== null, 'the forgot password form too');
    $app4 = protection_settings($app2, ['login' => ['captcha' => 'off']]);
    [$guest4] = protection_admin($app4);
    check($guest4->handle(login_req(['user' => 'kliens', 'password' => 'kliens-jelszo-12'], '198.51.100.52'))->status === 303, 'off: never asked');
});

test('protection: the account owner is emailed once when their account is being guessed; limits are configurable', function () {
    [, , $app] = admin_setup();
    (new Users($app->varDir . '/users.json'))->setEmail('kliens', 'kliens@pelda.hu');
    $app = protection_settings($app, ['login' => ['captcha' => 'off', 'account_limit' => 5, 'ip_limit' => 100]]);
    [$guest, $mailer] = protection_admin($app);
    for ($i = 0; $i < 8; $i++) {
        $guest->handle(login_req(['user' => 'KLIENS', 'password' => 'wrong'], "198.51.100.$i"));
    }
    check(count($mailer->sent) === 1 && $mailer->sent[0]->to === ['kliens@pelda.hu'], 'one email, to the owner: ' . count($mailer->sent));
    contains($mailer->sent[0]->text, 'There were 5 failed attempts to log in to your account kliens');
    contains($mailer->sent[0]->text, 'every login to it asks for an extra security check');
    contains($mailer->sent[0]->subject, 'Someone is trying to log in to your account');
    $r = $guest->handle(login_req(['user' => 'kliens', 'password' => 'kliens-jelszo-12'], '198.51.100.99'));
    check($r->status === 422 && pow_from_page($r->body) !== null, 'after 5 it asks for the check, not a pause: ' . $r->status);
    $db = new Database($app->databaseFile());
    check((int) $db->run("SELECT COUNT(*) FROM audit_log WHERE action = 'login-guarded' AND actor = 'kliens'")->fetchColumn() === 1, 'it is in the audit log');

    $app = protection_settings($app, ['login' => ['captcha' => 'off', 'account_limit' => 5, 'notify' => false]]);
    [$guest, $mailer] = protection_admin($app);
    (new Database($app->databaseFile()))->run('DELETE FROM rate_limits');
    for ($i = 0; $i < 5; $i++) {
        $guest->handle(login_req(['user' => 'kliens', 'password' => 'wrong'], "198.51.100.$i"));
    }
    check($mailer->sent === [], 'no email when turned off');
});

/** The known-browser cookie a response sets, as a Cookie request header, or ''. */
function kb_cookie(Lou\Http\Response $r): string
{
    return preg_match('/^(__Host-kb=[^;]+)/', $r->headers['Set-Cookie'] ?? '', $m) ? $m[1] : '';
}

test('protection: strangers\' failed guesses never pause an account; only the guessing address pauses', function () {
    [, , $app] = admin_setup();
    [$guest] = protection_admin($app);
    // one address guessing: it pauses itself, even with the right password, and only itself
    for ($i = 0; $i < 10; $i++) {
        $guest->handle(login_req(['user' => 'bence', 'password' => 'wrong'], '203.0.113.66'));
    }
    check($guest->handle(login_req(['user' => 'bence', 'password' => 'correct horse battery'], '203.0.113.66'))->status === 429, 'the guessing address is paused');
    check($guest->handle(login_req(['user' => 'kliens', 'password' => 'kliens-jelszo-12'], '203.0.113.66'))->status === 429, 'for every account');
    [$owner] = protection_admin($app);
    $page = $owner->handle(admin_req('GET', 'login', [], HTML));
    $r = $owner->handle(login_req(['user' => 'bence', 'password' => 'correct horse battery'], '198.51.100.20'));
    check($r->status === 422, 'the owner, elsewhere, is asked for the check (the account saw 10 failures), not paused: ' . $r->status);
    $r = $owner->handle(login_req(['user' => 'bence', 'password' => 'correct horse battery', 'pow' => pow_solve(pow_from_page($r->body))], '198.51.100.20'));
    check($r->status === 303, 'and gets in with it');

    // many addresses guessing one account (more than the account limit): still never a pause for the account
    for ($i = 0; $i < 40; $i++) {
        $guest->handle(login_req(['user' => 'kliens', 'password' => 'wrong'], '192.0.2.' . $i));
    }
    $r = $owner->handle(login_req(['user' => 'kliens', 'password' => 'kliens-jelszo-12'], '198.51.100.21'));
    check($r->status === 422 && pow_from_page($r->body) !== null, 'asks for the check: ' . $r->status);
    $r = $owner->handle(login_req(['user' => 'kliens', 'password' => 'kliens-jelszo-12', 'pow' => pow_solve(pow_from_page($r->body))], '198.51.100.21'));
    check($r->status === 303, 'the owner gets in');
    check(pow_from_page($owner->handle(admin_req('GET', 'forgot', [], HTML))->body) === null, 'a fresh address\'s forgot password form is not affected');
});

test('protection: a browser that logged in before skips the pause and the check, until it guesses wrong itself', function () {
    [, , $app] = admin_setup();
    [$a] = protection_admin($app);
    $r = $a->handle(login_req(['user' => 'bence', 'password' => 'correct horse battery'], '203.0.113.5'));
    $cookie = kb_cookie($r);
    check($r->status === 303 && $cookie !== '', 'a login sets the known-browser cookie');
    contains($r->headers['Set-Cookie'], 'HttpOnly; SameSite=Lax; Secure');
    contains($r->headers['Set-Cookie'], 'Path=/');

    // someone behind the same address guesses the account (and others) until the address pauses
    [$attacker] = protection_admin($app);
    for ($i = 0; $i < 12; $i++) {
        $attacker->handle(login_req(['user' => 'bence', 'password' => 'wrong'], '203.0.113.5'));
    }
    for ($i = 0; $i < 25; $i++) {
        $attacker->handle(login_req(['user' => 'bence', 'password' => 'wrong'], '192.0.2.' . $i));
    }
    $known = fn (array $post): Lou\Http\Response => protection_admin($app)[0]->handle(login_req($post, '203.0.113.5', ['accept' => 'text/html', 'cookie' => "other=1; $cookie"]));
    check(pow_from_page(protection_admin($app)[0]->handle(new Request('GET', ['r' => 'login'], [], ['accept' => 'text/html', 'host' => 'example.com', 'cookie' => $cookie], '203.0.113.5', 0, [], https: true))->body) === null,
        'the known browser sees no puzzle');
    $r = $known(['user' => 'bence', 'password' => 'correct horse battery']);
    check($r->status === 303, 'the known browser gets straight in: ' . $r->status);
    check(kb_cookie($r) !== '' && explode('.', kb_cookie($r))[1] === explode('.', $cookie)[1], 'and keeps its device id');
    check($attacker->handle(login_req(['user' => 'bence', 'password' => 'correct horse battery'], '203.0.113.5'))->status === 429, 'without the cookie that address is paused');
    check($known(['user' => 'kliens', 'password' => 'kliens-jelszo-12'])->status === 429, 'the cookie is only good for its own account');
    $parts = explode('.', substr($cookie, strlen('__Host-kb=')));
    $forged = '__Host-kb=' . base64_encode('kliens') . ".{$parts[1]}.{$parts[2]}.{$parts[3]}";
    check(protection_admin($app)[0]->handle(login_req(['user' => 'kliens', 'password' => 'kliens-jelszo-12'], '203.0.113.5', ['accept' => 'text/html', 'cookie' => $forged]))->status === 429, 'a changed cookie is worthless');
    $plain = protection_admin($app)[0]->handle(new Request('POST', ['r' => 'login'], ['user' => 'bence', 'password' => 'correct horse battery'], ['accept' => 'text/html', 'host' => 'example.com', 'cookie' => str_replace('__Host-kb', 'kb', $cookie)], '203.0.113.5', 0, [], https: true));
    check($plain->status === 429, 'over HTTPS only the __Host- cookie counts');

    // the known browser guessing wrong itself loses the exemption for the hour
    for ($i = 0; $i < 10; $i++) {
        $known(['user' => 'bence', 'password' => 'wrong']);
    }
    check($known(['user' => 'bence', 'password' => 'correct horse battery'])->status === 429, 'after 10 wrong passwords of its own it is treated like any other browser');

    // a new password (or signing out everywhere) makes old cookies worthless
    (new Database($app->databaseFile()))->run(AdminApp::UNBLOCK_SQL);
    check($known(['user' => 'bence', 'password' => 'correct horse battery'])->status === 303, 'unblock lifts the browser\'s own count too');
    (new Users($app->varDir . '/users.json'))->bumpSessions('bence');
    for ($i = 0; $i < 10; $i++) {
        $attacker->handle(login_req(['user' => 'kliens', 'password' => 'wrong'], '203.0.113.5'));
    }
    check($known(['user' => 'bence', 'password' => 'correct horse battery'])->status === 429, 'after "sign out everywhere" the old cookie no longer helps');
});

test('protection: known-browser cookies expire and are bound to the key, the user and the session version', function () {
    $kb = new Lou\Admin\KnownBrowser('app-key-0123456789abcdef0123456789', 1_000_000);
    $v = $kb->issue('Bence', 3);
    $device = $kb->device($v, 'bence', 3);
    check($device !== null && strlen($device) === 32, 'valid for the same user (any case) and version');
    check($kb->device($v, 'kliens', 3) === null && $kb->device($v, 'bence', 4) === null, 'not for another user or version');
    check((new Lou\Admin\KnownBrowser('another-key-0123456789abcdef012345', 1_000_000))->device($v, 'bence', 3) === null, 'not with another key');
    check((new Lou\Admin\KnownBrowser('app-key-0123456789abcdef0123456789', 1_000_000 + Lou\Admin\KnownBrowser::TTL + 1))->device($v, 'bence', 3) === null, 'expires');
    check($kb->device($kb->issue('bence', 3, $device), 'bence', 3) === $device, 'a new cookie can keep the device id');
    foreach (['', 'a.b.c', 'a.b.c.d', str_repeat('x', 40), "$v.extra"] as $bad) {
        check($kb->device($bad, 'bence', 3) === null, 'rejects ' . $bad);
    }
});

test('protection: Security page saves login protection, refuses outside checks without keys, and lifts pauses', function () {
    [, , $app] = admin_setup();
    [$admin] = protection_admin($app, 'bence');
    $page = $admin->handle(admin_req('GET', 'security', [], HTML));
    contains($page->body, 'id="login-protection"');
    contains($page->body, 'After 10 wrong attempts from one address, logins from there pause for an hour. After 20 wrong attempts for one account');
    $r = $admin->handle(admin_req('POST', 'security-login', ['captcha' => 'always', 'provider' => 'turnstile', 'after' => '3', 'ip_limit' => '10', 'account_limit' => '20', 'notify' => '1']));
    check($r->status === 422 && str_contains(body($r)['message'], 'Spam protection'), 'Turnstile without keys is refused');
    $r = $admin->handle(admin_req('POST', 'security-login', ['captcha' => 'always', 'provider' => 'builtin', 'after' => '2', 'ip_limit' => '15', 'account_limit' => '30', 'notify' => '0'], HTML));
    check($r->status === 303, 'saved');
    check((new Protection(new App($app->root)))->login() === ['captcha' => 'always', 'provider' => 'builtin', 'after' => 2, 'ip_limit' => 15, 'account_limit' => 30, 'notify' => false], 'stored');

    $db = new Database($app->databaseFile());
    $key = 'login|' . substr(hash('sha256', '198.51.100.7'), 0, 32);
    for ($i = 0; $i < 15; $i++) {
        $db->run('INSERT INTO rate_limits (key, ts) VALUES (?, ?)', [$key, time()]);
    }
    [$admin] = protection_admin(new App($app->root), 'bence');
    contains($admin->handle(admin_req('GET', 'security', [], HTML))->body, 'Right now: paused addresses: 1, accounts asking for the check: 0.');
    check($admin->handle(admin_req('POST', 'security-unblock', [], HTML))->status === 303, 'unblocked');
    check((int) $db->run("SELECT COUNT(*) FROM rate_limits WHERE key LIKE 'login|%'")->fetchColumn() === 0, 'pauses gone');
    [$editor] = protection_admin(new App($app->root), 'kliens');
    check($editor->handle(admin_req('POST', 'security-unblock', [], HTML))->status === 403, 'admins only');
});

test('protection: captcha keys are checked with the service, secrets stay out of settings, and Turnstile on the login widens its CSP only there', function () {
    [, , $app] = admin_setup();
    [$admin, , $http] = protection_admin($app, 'bence');
    $http->responses = [['status' => 200, 'body' => '{"success":false,"error-codes":["invalid-input-secret"]}']];
    $r = $admin->handle(admin_req('POST', 'spam-keys', ['service' => 'turnstile', 'site_key' => '0x4AAAAAAAexample', 'secret' => 'wrong-secret']));
    check($r->status === 422 && str_contains(body($r)['message'], 'not valid'), 'a wrong secret is refused');
    check(str_contains((string) $http->requests[0]['url'], 'turnstile') && str_contains((string) $http->requests[0]['body'], 'secret=wrong-secret'), 'asked Cloudflare');
    $http->responses = [['status' => 200, 'body' => '{"success":false,"error-codes":["invalid-input-response"]}']];
    $r = $admin->handle(admin_req('POST', 'spam-keys', ['service' => 'turnstile', 'site_key' => '0x4AAAAAAAexample', 'secret' => 'right-secret'], HTML));
    check($r->status === 303, 'a valid secret is saved');
    $settings = (string) file_get_contents($app->varDir . '/settings.json');
    check(str_contains($settings, '0x4AAAAAAAexample') && !str_contains($settings, 'right-secret'), 'the site key is a setting, the secret is not');
    check(Env::load($app)->get('turnstile_secret') === 'right-secret', 'the secret is in var/secrets.json');
    check((fileperms($app->secretsFile()) & 0777) === 0600, 'owner-only');

    [$admin] = protection_admin(new App($app->root), 'bence');   // the next request sees the saved keys

    $r = $admin->handle(admin_req('POST', 'security-login', ['captcha' => 'always', 'provider' => 'turnstile', 'after' => '3', 'ip_limit' => '10', 'account_limit' => '20', 'notify' => '1'], HTML));
    check($r->status === 303, 'Turnstile can be used once its keys are in');
    [$guest, , $http2] = protection_admin(new App($app->root));
    $page = $guest->handle(admin_req('GET', 'login', [], HTML));
    contains($page->body, 'class="cf-turnstile" data-sitekey="0x4AAAAAAAexample"');
    check($page->headers['Content-Security-Policy'] === AdminApp::CSP_CAPTCHA, 'the login page allows Cloudflare');
    check($guest->handle(admin_req('GET', 'forgot', [], HTML))->headers['Content-Security-Policy'] === AdminApp::CSP_CAPTCHA, 'so does forgot password');
    $http2->responses = [['status' => 200, 'body' => '{"success":false}']];
    check($guest->handle(login_req(['user' => 'bence', 'password' => 'correct horse battery']))->status === 422, 'a failed Turnstile check refuses the login');
    $http2->responses = [['status' => 200, 'body' => '{"success":true}']];
    check($guest->handle(login_req(['user' => 'bence', 'password' => 'correct horse battery', 'cf-turnstile-response' => 'tok']))->status === 303, 'a passed one lets them in');
    check($admin->handle(admin_req('GET', 'dashboard', [], HTML))->headers['Content-Security-Policy'] === AdminApp::CSP, 'other admin pages keep the strict policy');

    [$admin] = protection_admin(new App($app->root), 'bence');
    $r = $admin->handle(admin_req('POST', 'spam-keys', ['service' => 'turnstile', 'remove' => '1']));
    check($r->status === 422, 'keys in use by the login can\'t be removed');
});

test('protection: Spam protection page sets each form\'s check and limit and rebuilds the site', function () {
    [, , $app] = admin_setup();
    [$admin] = protection_admin($app, 'bence');
    $page = $admin->handle(admin_req('GET', 'spam-protection', [], HTML));
    contains($page->body, 'name="captcha_contact"');
    contains($page->body, 'name="captcha_newsletter"');
    contains($page->body, 'Currently set by the site’s files.');
    $post = ['captcha_contact' => 'builtin', 'max_contact' => '3', 'minutes_contact' => '15', 'captcha_newsletter' => 'none', 'max_newsletter' => '5', 'minutes_newsletter' => '10', 'strength' => 'strong'];
    $r = $admin->handle(admin_req('POST', 'spam-protection', ['captcha_newsletter' => 'recaptcha'] + $post));
    check($r->status === 422 && str_contains(body($r)['message'], 'keys'), 'reCAPTCHA without keys is refused');
    check($admin->handle(admin_req('POST', 'spam-protection', ['max_contact' => '0'] + $post))->status === 422, 'limits are checked');
    $r = $admin->handle(admin_req('POST', 'spam-protection', $post, HTML));
    check($r->status === 303, 'saved');
    $p = new Protection(new App($app->root));
    check($p->formCaptcha('contact') === 'builtin' && $p->formRateLimit('contact') === ['max' => 3, 'window' => 900] && $p->powMax() === 500000, 'stored');
    contains((string) file_get_contents((new App($app->root))->outputDir() . '/kapcsolat/index.html'), 'name="pow"', 'the live site was rebuilt');
    [$editor] = protection_admin(new App($app->root), 'kliens');
    check($editor->handle(admin_req('GET', 'spam-protection', [], HTML))->status === 403, 'admins only');
});

test('cli: protection show, unblock and login-captcha', function () {
    $root = install();
    $lou = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/lou') . ' --root=' . escapeshellarg($root);
    $app = new App($root);
    $db = new Database($app->databaseFile());
    $db->run('INSERT INTO rate_limits (key, ts) VALUES (?, ?), (?, ?)', ['login|abc', time(), 'form|x', time()]);
    exec("$lou protection unblock 2>&1", $out, $code);
    check($code === 0 && str_contains(implode("\n", $out), '1 entries'), implode("\n", $out));
    check((int) $db->run('SELECT COUNT(*) FROM rate_limits')->fetchColumn() === 1, 'form limits stay');
    exec("$lou protection login-captcha off 2>&1", $out2, $code2);
    check($code2 === 0 && (new Protection(new App($root)))->login()['captcha'] === 'off', implode("\n", $out2));
    exec("$lou protection 2>&1", $out3);
    contains(implode("\n", $out3), 'Login: security check off');
    contains(implode("\n", $out3), 'Form contact: security check builtin, 5 per 10 min per visitor');
    exec("$lou protection login-captcha maybe 2>&1", $out4, $code4);
    check($code4 === 1, 'unknown mode');
});
