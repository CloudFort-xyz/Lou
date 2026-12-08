<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\AdminBar;
use Lou\Admin\I18n;
use Lou\Admin\KnownBrowser;
use Lou\Admin\Users;
use Lou\Captcha\ProofOfWork;
use Lou\Captcha\Protection;
use Lou\Env;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Mail\Message;

/**
 * Signing in: login, two-step code, forgotten passwords, invite links, logout.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait AuthRoutes
{
    private function rGetLogin(): Response
    {
        if ($this->user()) {
            return Response::redirect($this->self());
        }
        return $this->loginPage(null);
    }

    /** The login form, with the spam check when one is due (see loginCaptcha()). */
    private function loginPage(?string $error, int $status = 200, string $name = ''): Response
    {
        // before a name is typed, a known browser is asked about the account it knows
        $for = $name !== '' ? $name : KnownBrowser::user(KnownBrowser::fromRequest($this->req));
        return $this->page($this->tr('Log in'), 'login', ['error' => $error, 'captcha' => $this->captchaView($this->loginCaptcha($for, $this->knownDevice($for)), 'login'), 'name' => $name], $status);
    }

    private function loginIpKey(): string
    {
        return 'login|' . substr(hash('sha256', $this->req->ip), 0, 32);
    }

    /** Guessing one account from many IPs is counted too (the key is a hash, so the table holds no user names). */
    private function loginAccountKey(string $name): string
    {
        return 'login-user|' . substr(hash('sha256', strtolower($name)), 0, 32);
    }

    /** Wrong two-step codes for an account. Only someone who has the password can make these. */
    private function loginCodeKey(string $name): string
    {
        return 'login-code|' . substr(hash('sha256', strtolower($name)), 0, 32);
    }

    /** Wrong passwords typed in one known browser. */
    private function loginDeviceKey(string $device): string
    {
        return 'login-device|' . substr(hash('sha256', $device), 0, 32);
    }

    private function knownBrowsers(): KnownBrowser
    {
        return new KnownBrowser(Env::load($this->app)->appKey(), $this->time());
    }

    /**
     * The device id when this request comes from a browser that logged in to $name before (a valid "known browser"
     * cookie for it), unless that browser used up its own failures this hour (the per-address limit). Null otherwise.
     */
    private function knownDevice(string $name): ?string
    {
        $value = KnownBrowser::fromRequest($this->req);
        $user = $name !== '' ? $this->users()->get(strtolower($name)) : null;
        if ($value === '' || $user === null) {
            return null;
        }
        $device = $this->knownBrowsers()->device($value, $name, (int) ($user['sv'] ?? 0));
        $p = (new Protection($this->app))->login();
        return $device !== null && $this->hits($this->loginDeviceKey($device)) < $p['ip_limit'] ? $device : null;
    }

    /**
     * True when this IP has used up its failed logins for the hour. A known browser is never paused. At the two-step
     * code ($codeFor), the account's wrong codes count too: whoever makes those already has the password.
     */
    private function loginPaused(?string $device, ?string $codeFor = null): bool
    {
        if ($device !== null) {
            return false;
        }
        $p = (new Protection($this->app))->login();
        return $this->hits($this->loginIpKey()) >= $p['ip_limit'] || ($codeFor !== null && $this->hits($this->loginCodeKey($codeFor)) >= $p['account_limit']);
    }

    /** Record a failed login against the IP, the account and (if any) the known browser. */
    private function countLoginFailure(?string $name, ?string $device, ?string $codeFor = null): void
    {
        $t = $this->time();
        $keys = [$this->loginIpKey()];
        if ($name !== null) {
            $keys[] = $this->loginAccountKey($name);
        }
        if ($codeFor !== null) {
            $keys[] = $this->loginCodeKey($codeFor);
        }
        if ($device !== null) {
            $keys[] = $this->loginDeviceKey($device);
        }
        $this->db->run('INSERT INTO rate_limits (key, ts) VALUES ' . implode(', ', array_fill(0, count($keys), '(?, ?)')),
            array_merge(...array_map(static fn (string $k): array => [$k, $t], $keys)));
    }

    /**
     * The spam check the login asks for now, or null. Set to always: every time. Otherwise a known browser for the
     * account isn't asked. An account with the account limit of failures this hour (from anywhere) always asks, with
     * the built-in check even when the check is off, because that replaces pausing the account. Set to "after a few
     * failed attempts": also once this IP or the account has that many failures this hour.
     */
    private function loginCaptcha(string $name = '', ?string $device = null): ?string
    {
        $p = (new Protection($this->app))->login();
        if ($p['captcha'] === 'always') {
            return $p['provider'];
        }
        if ($device !== null) {
            return null;
        }
        $account = $name !== '' ? $this->hits($this->loginAccountKey($name)) : 0;
        if ($account >= $p['account_limit']) {
            return $p['captcha'] === 'off' ? 'builtin' : $p['provider'];
        }
        if ($p['captcha'] === 'after' && ($this->hits($this->loginIpKey()) >= $p['after'] || $account >= $p['after'])) {
            return $p['provider'];
        }
        return null;
    }

    /**
     * What a login-type form needs to show its spam check: the type, the site key of an outside service, or the
     * built-in puzzle. Null when there is none.
     * @return array{type: string, siteKey: string, challenge: string}|null
     */
    private function captchaView(?string $type, string $purpose): ?array
    {
        if ($type === null) {
            return null;
        }
        $protection = new Protection($this->app);
        $siteKey = $type === 'builtin' ? '' : $protection->siteKey($type);
        if ($type !== 'builtin' && $siteKey === '') {
            return null;   // keys removed after the login was set to use them; the setting can't be saved without them
        }
        $challenge = '';
        if ($type === 'builtin') {
            $pow = $this->integrations()->captcha('builtin', $purpose, null, $this->now);
            $challenge = $pow instanceof ProofOfWork ? (string) json_encode($pow->challenge(), JSON_UNESCAPED_SLASHES) : '';
        } else {
            $this->externalCaptcha = true;
        }
        return ['type' => $type, 'siteKey' => $siteKey, 'challenge' => $challenge];
    }

    /** Checks the spam check's answer in this request. Each built-in puzzle works once. */
    private function captchaPassed(string $type, string $purpose): bool
    {
        if ($type !== 'builtin' && (new Protection($this->app))->siteKey($type) === '') {
            return true;   // see captchaView(): nothing was shown, so there is nothing to check
        }
        try {
            $captcha = $this->integrations()->captcha($type, $purpose, $this->db, $this->now);
            return $captcha->verify($this->req->input($captcha->field()), $this->req->ip);
        } catch (LouException $e) {
            // e.g. the secret key is missing: log it, and don't lock everyone out of the admin
            @file_put_contents($this->app->varDir . '/error.log', gmdate('c') . " login captcha: {$e->getMessage()}\n", FILE_APPEND | LOCK_EX);
            return true;
        }
    }

    private function rPostLogin(): Response
    {
        $name = trim($this->req->input('user'));
        $device = $this->knownDevice($name);
        if ($this->loginPaused($device)) {
            return $this->page($this->tr('Log in'), 'login', ['error' => $this->tr('Too many attempts. Try again in an hour.'), 'captcha' => null, 'name' => $name], 429);
        }
        $captcha = $this->loginCaptcha($name, $device);
        if ($captcha !== null && !$this->captchaPassed($captcha, 'login')) {
            // the password isn't even checked; this doesn't count against the account
            $this->countLoginFailure(null, $device);
            $this->db->audit('admin', 'login-captcha-failed', null, mb_substr($name, 0, 64));
            return $this->loginPage($this->tr('Please wait for the security check to finish, then log in again.'), 422, $name);
        }
        $role = $this->users()->verify($name, $this->req->input('password'));
        if ($role === null) {
            $this->countLoginFailure($name, $device);
            $this->db->audit('admin', 'login-failed', null, mb_substr($name, 0, 64));
            $this->afterLoginFailure($name);
            return $this->loginPage($this->tr('Wrong user name or password.'), 401, $name);
        }
        if ($this->users()->hasTotp($name)) {
            return $this->askForCode($name);
        }
        return $this->signIn($name);
    }

    /**
     * Start a session for a user whose password (and code, if they use two-step login) was right, and remember the
     * browser (KnownBrowser) so strangers' failed guesses never keep this user out of it.
     */
    private function signIn(string $name, ?string $flash = null): Response
    {
        $r = $this->startSession($name, $flash);
        $name = strtolower($name);
        $sv = $this->users()->sessionVersion($name);
        $known = $this->knownBrowsers();
        $old = KnownBrowser::fromRequest($this->req);
        $value = $known->issue($name, $sv, $old !== '' ? $known->device($old, $name, $sv) : null);
        return new Response($r->status, $r->body, $r->headers + ['Set-Cookie' => $known->header($value, $this->req->https)]);
    }

    private function startSession(string $name, ?string $flash): Response
    {
        $name = strtolower($name);
        $t = $this->time();
        $users = $this->users();
        $this->session->regenerate();
        foreach (['pending' => null, 'user' => $name, 'role' => $users->role($name), 'sv' => $users->sessionVersion($name), 'started' => $t, 'seen' => $t,
            'csrf' => bin2hex(random_bytes(32))] as $k => $v) {
            $this->session->set($k, $v);
        }
        $users->touchLogin($name, $t);
        $this->db->audit('admin', 'login', null, $name);
        $after = $this->session->get('after_login');
        $this->session->set('after_login', null);
        if (is_array($after) && $t - (int) $after['at'] < 1800 && !$this->mustSetUpTotp()) {
            if ($flash !== null) {
                $this->session->set('flash', $flash);
            }
            return Response::redirect($this->self() . '?' . http_build_query(['r' => 'authorize'] + (array) $after['query'], '', '&', PHP_QUERY_RFC3986));
        }
        if ($this->oauthFlow) {
            // signed in, but the assistant's request expired or the site requires two-step login first: the admin
            // address is fine to hand out now
            return Response::redirect($this->app->adminPath() . ($this->mustSetUpTotp() ? '?r=profile' : ''));
        }
        if ($flash !== null) {
            return $this->done('dashboard', $flash);
        }
        $start = $users->prefs($name)->startPage;
        return Response::redirect($this->self() . ($start !== '' ? "?r=$start" : ''));
    }

    /** The password was right: remember that for five minutes (not signed in yet) and ask for the app's code. */
    private function askForCode(string $name, ?string $error = null, int $status = 200): Response
    {
        if ($error === null) {
            $this->session->regenerate();
            $this->session->set('pending', ['user' => strtolower($name), 'at' => $this->time()]);
        }
        return $this->page($this->tr('Two-step login'), 'login-code', ['error' => $error], $status);
    }

    private function rPostLoginCode(): Response
    {
        $pending = $this->session->get('pending');
        if (!is_array($pending) || $this->time() - (int) $pending['at'] > 300 || $this->users()->get((string) $pending['user']) === null) {
            $this->session->set('pending', null);
            return $this->loginPage($this->tr('That took too long. Log in again.'), 401);
        }
        $name = (string) $pending['user'];
        $device = $this->knownDevice($name);
        if ($this->loginPaused($device, $name)) {
            $this->session->set('pending', null);
            return $this->page($this->tr('Log in'), 'login', ['error' => $this->tr('Too many attempts. Try again in an hour.'), 'captcha' => null, 'name' => ''], 429);
        }
        $how = $this->users()->verifySecondFactor($name, $this->req->input('code'), $this->time());
        if ($how === null) {
            $this->countLoginFailure($name, $device, $name);
            $this->db->audit('admin', 'login-code-failed', null, $name);
            $this->afterLoginFailure($name);
            return $this->askForCode($name, $this->tr('That code is not right. Codes change every 30 seconds: use the one your app shows now.'), 401);
        }
        if ($how === 'recovery') {
            $this->db->audit('admin', 'login-recovery-code', $this->users()->recoveryLeft($name) . ' left', $name);
            return $this->signIn($name, $this->tr('You used a recovery code. {n} left: make new ones on your Profile page if you are running low.', ['n' => $this->users()->recoveryLeft($name)]));
        }
        return $this->signIn($name);
    }

    /**
     * When a failed login uses up the account's limit (so every login to it now asks for the security check), tell the
     * account's owner by email, if they have an address and the Security page has this on. Once per hour at most:
     * only the failure that reaches the limit sends it. Unknown user names have nobody to tell.
     */
    private function afterLoginFailure(string $name): void
    {
        $p = (new Protection($this->app))->login();
        $users = $this->users();
        $user = $users->find($name);
        if ($user === null || $this->hits($this->loginAccountKey($user)) !== $p['account_limit']) {
            return;
        }
        $this->db->audit('admin', 'login-guarded', "{$p['account_limit']} failed attempts in an hour", $user);
        $email = (string) ($users->get($user)['email'] ?? '');
        if (!$p['notify'] || $email === '') {
            return;
        }
        $site = (string) $this->app->config['name'];
        $t = I18n::load($users->prefs($user)->lang ?: $this->siteAdminLanguage() ?: 'en');
        $text = $t->plain('There were {n} failed attempts to log in to your account {name} on {site} in the last hour, so for up to an hour every login to it asks for an extra security check.', ['n' => $p['account_limit'], 'name' => $user, 'site' => $site])
            . "\n\n" . $t->plain('If this was you, you can still log in: browsers you logged in with before are not affected, and in others the login page runs the check by itself. Or use “Forgot your password?” on the login page.')
            . "\n\n" . $t->plain('If it wasn’t you, someone may be guessing your password. Nothing was changed. Choose a long password you use nowhere else, and turn on two-step login on your Profile page.');
        try {
            $this->integrations()->mailer()->send(new Message([$email], "[$site] " . $t->plain('Someone is trying to log in to your account'), $text));
        } catch (\Throwable) {
            // the pause itself is what protects the account; the email is a courtesy
        }
    }

    /** Rate-limit entries for a key within the last LOGIN_WINDOW seconds. */
    private function hits(string $key): int
    {
        return (int) $this->db->run('SELECT COUNT(*) FROM rate_limits WHERE key = ? AND ts > ?', [$key, $this->time() - self::LOGIN_WINDOW])->fetchColumn();
    }

    private function rGetForgot(): Response
    {
        return $this->page($this->tr('Forgot your password?'), 'forgot', ['sent' => false, 'error' => null, 'captcha' => $this->captchaView($this->forgotCaptcha(), 'forgot')]);
    }

    /** The "forgot password" form asks for the spam check when the login page would ask this visitor for it. */
    private function forgotCaptcha(): ?string
    {
        return $this->loginCaptcha();
    }

    /**
     * Email a one-hour link to set a new password. The answer is the same whether or not the account exists (or has
     * an email address), so the form can't be used to find out who has an account.
     */
    private function rPostForgot(): Response
    {
        $ipKey = 'forgot|' . substr(hash('sha256', $this->req->ip), 0, 32);
        if ($this->hits($ipKey) >= self::FORGOT_PER_IP) {
            return $this->page($this->tr('Forgot your password?'), 'forgot', ['sent' => false, 'error' => $this->tr('Too many attempts. Try again in an hour.'), 'captcha' => null], 429);
        }
        $t = $this->time();
        $this->db->run('INSERT INTO rate_limits (key, ts) VALUES (?, ?)', [$ipKey, $t]);
        $captcha = $this->forgotCaptcha();
        if ($captcha !== null && !$this->captchaPassed($captcha, 'forgot')) {
            return $this->page($this->tr('Forgot your password?'), 'forgot', ['sent' => false, 'error' => $this->tr('Please wait for the security check to finish, then try again.'),
                'captcha' => $this->captchaView($captcha, 'forgot')], 422);
        }
        $users = $this->users();
        $name = $users->find($this->req->input('user'));
        $email = $name !== null ? (string) ($users->get($name)['email'] ?? '') : '';
        $accountKey = 'forgot-user|' . substr(hash('sha256', (string) $name), 0, 32);
        // an invite or reset link an administrator sent is still good: "forgot" must not replace it (or spend the quota)
        $adminLink = $name !== null ? ($users->get($name)['link'] ?? null) : null;
        $adminLink = is_array($adminLink) && (int) ($adminLink['expires'] ?? 0) >= $t && (string) ($adminLink['by'] ?? '') !== $name;
        if ($name !== null && $email !== '' && !$adminLink && $this->hits($accountKey) < self::FORGOT_PER_ACCOUNT) {
            $this->db->run('INSERT INTO rate_limits (key, ts) VALUES (?, ?)', [$accountKey, $t]);
            $token = $users->link($name, 'reset', $name, $t, Users::FORGOT_TTL);
            $sent = $this->sendLinkEmail($name, $email, 'reset', $token, Users::FORGOT_TTL);
            $this->db->audit('admin', 'password-forgot', $sent ? 'link emailed' : 'email failed', $name);
        }
        return $this->page($this->tr('Forgot your password?'), 'forgot', ['sent' => true, 'error' => null, 'captcha' => null]);
    }

    /** The page an invite or reset link opens: choose a password. */
    private function rGetWelcome(): Response
    {
        $token = (string) ($this->req->query['t'] ?? '');
        $name = $this->users()->findByToken($token, $this->time());
        $purpose = $name !== null ? (string) ($this->users()->get($name)['link']['purpose'] ?? 'reset') : '';
        return $this->page($purpose === 'invite' ? $this->tr('Welcome') : $this->tr('Choose a new password'), 'welcome',
            ['token' => $token, 'name' => $name, 'purpose' => $purpose, 'error' => null], $name === null ? 410 : 200);
    }

    private function rPostWelcome(): Response
    {
        $token = $this->req->input('t');
        $users = $this->users();
        $name = $users->findByToken($token, $this->time());
        $purpose = $name !== null ? (string) ($users->get($name)['link']['purpose'] ?? 'reset') : '';
        $fail = fn (string $error): Response => $this->page($this->tr('Choose a new password'), 'welcome',
            ['token' => $token, 'name' => $name, 'purpose' => $purpose, 'error' => $error], 422);
        if ($this->req->input('password') !== $this->req->input('password2')) {
            return $fail($this->tr('The two new passwords are not the same.'));
        }
        try {
            $name = $users->setPasswordWithToken($token, $this->req->input('password'), $this->time());
        } catch (LouException $e) {
            return $fail($this->trError($e));
        }
        $this->db->audit('admin', $purpose === 'invite' ? 'invite-accepted' : 'password-reset', null, $name);
        // the link proves the email address, not the phone: with two-step login on, the app's code is still needed
        if ($users->hasTotp($name)) {
            return $this->askForCode($name);
        }
        return $this->signIn($name, $this->tr('Your password is set. You are signed in.'));
    }

    private function rPostLogout(): Response
    {
        $user = $this->session->get('user');
        $this->session->destroy();
        $response = Response::redirect($this->self() . '?r=login');
        if (!is_string($user)) {
            return $response;
        }
        // the admin bar ends too: on this browser's site tabs, and (tokens issued before now) on other addresses
        $this->users()->signOutBar($user, $this->time());
        $response = $this->withoutLegacyBarCookie($response);
        $domain = $this->adminBar()->cookieDomain();
        return $domain !== null && AdminBar::fromRequest($this->req) !== '' ? $response->withCookie(AdminBar::clear($this->req->https, $domain)) : $response;
    }
}
