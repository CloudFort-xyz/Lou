<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\App;
use Lou\Env;
use Lou\Integrations;
use Lou\Mail\MailSettings;
use Lou\Mail\Message;
use Lou\Backup\Backup;
use Lou\Bridge\OAuth;
use Lou\Bridge\OAuthError;
use Lou\Bridge\EntryTools;
use Lou\Bridge\McpSwitch;
use Lou\Bridge\OAuthServer;
use Lou\Bridge\Tokens;
use Lou\Captcha\ProofOfWork;
use Lou\Captcha\Protection;
use Lou\Captcha\RecaptchaCaptcha;
use Lou\Captcha\TurnstileCaptcha;
use Lou\Build\Builder;
use Lou\Build\CustomCode;
use Lou\Build\CustomCss;
use Lou\Build\ErrorPages;
use Lou\Build\IndexNow;
use Lou\Build\Maintenance;
use Lou\Build\Output;
use Lou\Content\ChangeList;
use Lou\Content\Collection;
use Lou\Content\Collections;
use Lou\Content\Fields;
use Lou\Content\Taxonomy;
use Lou\Content\ContentStore;
use Lou\Content\History;
use Lou\Content\Page;
use Lou\Content\RedirectTable;
use Lou\Content\Seo;
use Lou\Content\Site;
use Lou\Content\Workspace;
use Lou\Db\Database;
use Lou\Http\CloudflareAccess;
use Lou\Http\Request;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Setup\Deployer;
use Lou\Setup\DesignImport;
use Lou\Setup\ThemeLibrary;
use Lou\Setup\Updater;
use Lou\Support\Csv;
use Lou\Support\Fs;
use Lou\Support\Git;
use Lou\Support\Html;
use Lou\Support\Str;
use Lou\Support\QrCode;
use Lou\Support\Xlsx;

/**
 * The admin at /<endpoint_dir>/<secret> (App::adminPath(); /<endpoint_dir>/admin.php on installs without a secret
 * address). Routes by ?r=…; GET renders pages, POST changes things (always with a CSRF token and a same-origin check).
 *
 * With a secret address, admin.php and every other address answer with the site's 404 page, so nobody can tell
 * an admin is there. Assistants still sign in: oauth.php runs the login and consent screens itself (the "OAuth
 * flow" mode below), only for a valid sign-in request, so the secret address never shows up for them.
 */
final class AdminApp
{
    /**
     * The admin's own policy: it frames preview pages from this origin. stubs/_lou/.htaccess (copied into the endpoint folder) repeats it,
     * because the site-wide policy set there would otherwise win (or be combined) and block the frame.
     */
    public const CSP = "default-src 'self'; img-src 'self' data: blob:; style-src 'self'; script-src 'self'; frame-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'self'";

    /**
     * CSP for the login and "forgot password" pages when they show Cloudflare Turnstile or Google reCAPTCHA. stubs/_lou/.htaccess
     * sends this one for admin.php (browsers enforce both headers, so every other admin page still gets CSP).
     */
    public const CSP_CAPTCHA = "default-src 'self'; img-src 'self' data: blob:; style-src 'self'; script-src 'self' https://challenges.cloudflare.com https://www.google.com https://www.gstatic.com; frame-src 'self' https://challenges.cloudflare.com https://www.google.com; connect-src 'self' https://challenges.cloudflare.com https://www.google.com; form-action 'self'; base-uri 'none'; frame-ancestors 'self'";

    private const IDLE_TIMEOUT = 7200;
    /**
     * Failed logins are counted per IP, per account (from any number of IPs) and per known browser within LOGIN_WINDOW
     * seconds; the limits are on the Security page (Captcha\Protection::login(), 10 and 20 by default). Only an IP is
     * ever paused, so strangers' guesses can't keep the real user out: an account that is being guessed asks for the
     * security check instead (see loginCaptcha()), and a known browser (KnownBrowser) skips both. Never a permanent lock.
     */
    private const LOGIN_WINDOW = 3600;
    /** Lifts every login pause and check (Security page, php lou protection unblock). Form limits stay. */
    public const UNBLOCK_SQL = "DELETE FROM rate_limits WHERE key LIKE 'login|%' OR key LIKE 'login-user|%' OR key LIKE 'login-code|%' OR key LIKE 'login-device|%' OR key LIKE 'forgot|%' OR key LIKE 'forgot-user|%'";
    /** "Forgot password?" requests allowed per IP, and emails per account, within LOGIN_WINDOW. */
    private const FORGOT_PER_IP = 5;
    private const FORGOT_PER_ACCOUNT = 3;
    private const ABSOLUTE_TIMEOUT = 43200;

    /** Routes and the minimum role they need (null = public). */
    private const ROUTES = [
        'GET login'           => null,
        'POST login'          => null,
        'GET forgot'          => null,
        'POST forgot'         => null,
        'GET welcome'         => null,
        'POST welcome'        => null,
        'POST login-code'     => null,
        'POST totp-start'     => 'contributor',
        'POST totp-enable'    => 'contributor',
        'POST totp-disable'   => 'contributor',
        'POST totp-recovery'  => 'contributor',
        'POST logout'         => 'contributor',
        'GET profile'         => 'contributor',
        'POST profile'        => 'contributor',
        'POST password'       => 'contributor',
        'GET dashboard'       => 'contributor',
        'GET pages'           => 'contributor',
        'GET site-details'    => 'contributor',
        'POST site-details'   => 'contributor',
        'POST site-image'     => 'contributor',
        'GET site-menu'       => 'contributor',
        'POST site-menu'      => 'contributor',
        'GET edit'            => 'contributor',
        'GET meta'            => 'contributor',
        'POST save'           => 'contributor',
        'POST image'          => 'contributor',
        'POST meta'           => 'contributor',
        'POST item'           => 'contributor',
        'POST undo'           => 'contributor',
        'POST redo'           => 'contributor',
        'POST page-duplicate' => 'contributor',
        'POST page-delete'    => 'contributor',
        'GET entries'         => 'contributor',
        'GET entry'           => 'contributor',
        'POST entry'          => 'contributor',
        'POST entry-delete'   => 'contributor',
        'POST entry-duplicate' => 'contributor',
        'GET terms'           => 'contributor',
        'POST terms'          => 'contributor',
        'POST entry-order'    => 'contributor',
        'POST list-sort'      => 'contributor',
        'GET page-fields'     => 'contributor',
        'POST page-fields'    => 'contributor',
        'GET media'           => 'contributor',
        'GET media-item'      => 'contributor',
        'GET media-file'      => 'contributor',
        'GET media-list'      => 'contributor',
        'POST media-upload'   => 'contributor',
        'POST media-replace'  => 'contributor',
        'POST media-crop'     => 'contributor',
        'POST media-move'     => 'contributor',
        'POST media-delete'   => 'contributor',
        'POST media-folder'   => 'contributor',
        'GET media-cleanup'   => 'contributor',
        'POST media-cleanup'  => 'contributor',
        'POST publish'        => 'editor',
        'POST share'          => 'contributor',
        'GET submissions'     => 'editor',
        'GET submission'      => 'editor',
        'GET export'          => 'editor',
        'GET subscribers'     => 'editor',
        'POST delete-submission' => 'admin',
        'POST submission-read' => 'editor',
        'POST submissions-read-all' => 'editor',
        'GET builds'          => 'admin',
        'GET share-links'     => 'admin',
        'POST rollback'       => 'admin',
        'GET backups'         => 'admin',
        'GET backup-new'      => 'admin',
        'GET backup-restore'  => 'admin',
        'GET backup-cleanup'  => 'admin',
        'POST backup-cleanup' => 'admin',
        'POST backup'         => 'admin',
        'GET download'        => 'admin',
        'POST backup-delete'  => 'admin',
        'POST restore'        => 'admin',
        'GET redirects'       => 'admin',
        'POST redirect'       => 'admin',
        'GET redirects-export' => 'admin',
        'GET redirects-import' => 'admin',
        'POST redirects-import' => 'admin',
        'POST redirects-import-apply' => 'admin',
        'POST redirects-import-undo' => 'admin',
        'POST revoke'         => 'admin',
        'POST submit'         => 'contributor',
        'POST revert'         => 'contributor',
        'GET review'          => 'contributor',
        'POST review-preview' => 'contributor',
        'POST reject'         => 'editor',
        'POST staging-revert' => 'editor',
        'GET history'         => 'contributor',
        'GET history-entry'   => 'contributor',
        'POST history-restore' => 'contributor',
        'GET assistants'      => 'admin',
        'POST token-add'      => 'admin',
        'POST token-revoke'   => 'admin',
        // OAuth consent (Lou\Bridge\OAuth): signed-in people only; who may approve is checked inside (editor+)
        'GET authorize'       => 'contributor',
        'POST authorize'      => 'contributor',
        'POST oauth-revoke'   => 'admin',
        'POST oauth-client-add' => 'admin',
        'POST oauth-client-redirect' => 'admin',
        'POST oauth-client-delete' => 'admin',
        'GET code'            => 'admin',
        'POST code'           => 'admin',
        'GET security'        => 'admin',
        'POST security'       => 'admin',
        'GET settings'        => 'admin',
        'POST settings'       => 'admin',
        'GET email'           => 'admin',
        'POST mail-settings'  => 'admin',
        'POST mail-test'      => 'admin',
        'POST admin-language' => 'admin',
        'POST endpoint-dir'   => 'admin',
        'GET search-engines'  => 'admin',
        'POST indexnow'       => 'admin',
        'GET updates'         => 'admin',
        'POST update-check'   => 'admin',
        'POST update-auto'    => 'admin',
        'POST update'         => 'admin',
        'POST update-upload'  => 'admin',
        'POST update-unsigned' => 'admin',
        'POST rebuild'        => 'admin',
        'GET maintenance'     => 'admin',
        'POST maintenance'    => 'admin',
        'GET theme'           => 'admin',
        'GET custom-css'      => 'admin',
        'POST custom-css'     => 'admin',
        'POST design-upload'  => 'admin',
        'POST theme-preview'  => 'admin',
        'POST theme-activate' => 'admin',
        'POST theme-delete'   => 'admin',
        'POST theme-download' => 'admin',
        'GET users'           => 'admin',
        'GET user'            => 'admin',
        'POST user-invite'    => 'admin',
        'POST user-update'    => 'admin',
        'POST user-link'      => 'admin',
        'POST user-signout'   => 'admin',
        'POST user-remove'    => 'admin',
        'POST user-2fa-reset' => 'admin',
        'POST security-2fa'   => 'admin',
        'POST admin-url'      => 'admin',
        'POST admin-access'   => 'admin',
        'POST security-login' => 'admin',
        'POST security-unblock' => 'admin',
        'GET spam-protection' => 'admin',
        'POST spam-protection' => 'admin',
        'POST spam-keys'      => 'admin',
        'GET mcp'             => 'admin',
        'POST mcp-switch'     => 'admin',
        'POST mcp-settings'   => 'admin',
    ];

    private Request $req;
    private ?Integrations $integrations = null;
    private ?Updater $updater = null;
    private ?I18n $i18n = null;
    private ?Prefs $prefs = null;
    private ?AdminAccess $access = null;
    /** Set when the page shows Turnstile or reCAPTCHA, so it gets CSP_CAPTCHA. */
    private bool $externalCaptcha = false;

    public function __construct(
        private readonly App $app,
        private Database $db,
        private readonly SessionStore $session,
        private readonly ?int $now = null,
        /** true when oauth.php runs the admin for an assistant's sign-in: only FLOW_ROUTES, at oauth.php */
        private readonly bool $oauthFlow = false,
    ) {
    }

    /** What oauth.php may show: logging in (with two-step login) and the consent screen. */
    private const FLOW_ROUTES = ['GET login', 'POST login', 'POST login-code', 'GET authorize', 'POST authorize'];

    /** The admin's own URL path, e.g. /_app/k3j…, or oauth.php during an assistant's sign-in. */
    private function self(): string
    {
        return $this->oauthFlow ? $this->app->endpoint('oauth.php') : $this->app->adminPath();
    }

    /**
     * With a secret admin address, anything but that address gets the site's 404 page (admin.php included);
     * the address with a trailing slash is sent to the address without one, so relative links keep working.
     * In the OAuth flow only the sign-in and consent screens exist, and logging in only after a valid request.
     */
    private function hidden(Request $req, string $key): ?Response
    {
        if ($this->oauthFlow) {
            // oauth.php doesn't exist while MCP or signing in is off (Settings → MCP), its screens included
            $mcp = $this->mcp()->state();
            if (!$mcp['enabled'] || !$mcp['oauth']) {
                return ErrorPages::response($this->app, 404);
            }
            $signingIn = in_array($key, ['GET login', 'POST login', 'POST login-code'], true);
            if (!in_array($key, self::FLOW_ROUTES, true) || ($signingIn && !is_array($this->session->get('after_login')))) {
                return ErrorPages::response($this->app, 404);
            }
            return null;
        }
        $slug = $this->app->adminSlug();
        if ($slug === null) {
            return null;
        }
        $want = $this->app->endpoint($slug);
        if ($req->path === $want . '/' && $req->method === 'GET') {
            return Response::redirect($want . ($req->query ? '?' . http_build_query($req->query, '', '&', PHP_QUERY_RFC3986) : ''));
        }
        return $req->path === $want ? null : ErrorPages::response($this->app, 404);
    }

    /** Tests pass one with a fake HTTP client (for Cloudflare's keys). */
    public function useAccess(AdminAccess $access): void
    {
        $this->access = $access;
    }

    private function access(): AdminAccess
    {
        return $this->access ??= new AdminAccess($this->app, null, $this->now);
    }

    public function handle(Request $req): Response
    {
        // the admin's own address and Cloudflare Access (Admin → Security): refused requests get the same 404 as
        // any unknown page, so nobody learns that an admin lives here
        $admitted = $this->access()->admit($req);
        if ($admitted === null) {
            $this->logRefusal();
            return ErrorPages::response($this->app, 404);
        }
        $req = $admitted;
        $this->req = $req;
        $this->i18n = null;
        $this->prefs = null;
        $route = (string) ($req->query['r'] ?? ($this->oauthFlow ? '' : 'dashboard'));
        $key = "{$req->method} $route";
        if (($hide = $this->hidden($req, $key)) !== null) {
            return $hide;
        }
        if (!array_key_exists($key, self::ROUTES)) {
            return Response::html(404, 'Not found');
        }
        $need = self::ROUTES[$key];

        if ($need !== null) {
            if (!$this->user()) {
                if ($key === 'GET authorize') {
                    // an assistant sent the person here to sign in: check the request first (so the login form only
                    // shows for a real one), then come back to the consent screen after login
                    $q = array_diff_key($req->query, ['r' => 1]);
                    $urls = OAuthServer::urls($this->app, $req);
                    try {
                        $this->oauth()->checkRequest($q, $urls['mcp']);
                    } catch (OAuthError $e) {
                        return $this->consentError($e, $urls['issuer']);
                    }
                    $this->session->set('after_login', ['query' => $q, 'at' => $this->time()]);
                }
                return $req->wantsJson() ? Response::json(401, ['ok' => false, 'message' => $this->tr('Please log in again')])
                    : Response::redirect($this->self() . '?r=login');
            }
            if (!Users::atLeast($this->role(), $need)) {
                return $this->deny();
            }
            // when the site requires two-step login, people without it can only set it up (or log out)
            if ($this->mustSetUpTotp() && !in_array($key, ['GET profile', 'POST totp-start', 'POST totp-enable', 'POST logout'], true)) {
                return $req->wantsJson() ? Response::json(403, ['ok' => false, 'message' => $this->tr('Set up two-step login on your Profile page first.')])
                    : Response::redirect($this->app->adminPath() . '?r=profile');
            }
        }
        if ($req->method === 'POST') {
            if (!$this->sameOrigin() || (!in_array($route, ['login', 'forgot', 'welcome', 'login-code'], true) && !hash_equals($this->csrf(), $req->input('_csrf') ?: $req->header('x-lou-csrf')))) {
                return $req->wantsJson() ? Response::json(403, ['ok' => false, 'message' => $this->tr('Security check failed, reload the page')]) : $this->deny();
            }
        }

        try {
            $method = 'r' . str_replace('-', '', ucwords(strtolower($req->method) . '-' . $route, '-'));
            return $this->$method();
        } catch (LouException $e) {
            return $req->wantsJson()
                ? Response::json(422, ['ok' => false, 'message' => $this->trError($e)])
                : $this->page($this->tr('Error'), 'message', ['message' => $this->trError($e), 'error' => true]);
        }
    }

    // ---------------------------------------------------------------- auth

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

    private function integrations(): Integrations
    {
        if ($this->integrations === null) {
            $app = new App($this->app->root);
            $this->integrations = new Integrations($app, Env::load($app));
        }
        return $this->integrations;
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

    /** True when the site requires two-step login and the signed-in user hasn't set it up yet. */
    private function mustSetUpTotp(): bool
    {
        $user = $this->session->get('user');
        return !empty($this->app->settings()['require_2fa']) && is_string($user) && !$this->users()->hasTotp($user);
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

    // ---------------------------------------------------------------- forgotten passwords and invite links (no login)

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

    /**
     * The full URL of an invite or reset link. Shown to the admin who made it, it may use the address of their own
     * request. Emailed, it must come from the configured base_url: the request's Host header is chosen by whoever
     * sends the request, so "forgot password" with a forged Host would email a valid link to their own domain.
     */
    private function linkUrl(string $token, bool $forEmail = false): ?string
    {
        if ($this->access()->origin() !== '') {
            return $this->access()->origin() . $this->self() . '?r=welcome&t=' . $token;   // the admin's own address (Security), never the request's
        }
        if ($forEmail && !$this->app->baseUrlConfigured()) {
            return null;
        }
        $base = $forEmail ? rtrim((string) $this->app->config['base_url'], '/') : rtrim($this->app->siteUrl($this->req), '/');
        return $base . $this->self() . '?r=welcome&t=' . $token;
    }

    /** Email an invite or reset link. @return bool false when the email could not be sent (the caller decides what to say) */
    private function sendLinkEmail(string $name, string $email, string $purpose, string $token, int $ttl): bool
    {
        $site = (string) $this->app->config['name'];
        $url = $this->linkUrl($token, true);
        if ($url === null) {
            // no site address yet (Settings → Site address): the admin gets the link to pass on, nobody gets an email
            @file_put_contents($this->app->varDir . '/error.log', gmdate('c') . " $purpose link for $name not emailed: set the site address (base_url) first\n", FILE_APPEND | LOCK_EX);
            return false;
        }
        $hours = intdiv($ttl, 3600);
        // in the user's own admin language when they have one, else the site's
        $lang = $this->users()->prefs($name)->lang ?: $this->siteAdminLanguage() ?: 'en';
        $t = I18n::load($lang);
        [$subject, $intro] = $purpose === 'invite'
            ? [$t->plain('You are invited to edit {site}', ['site' => $site]),
               $t->plain('You have been given access to edit the website {site}. Your user name is {name}. Open this link to choose your password:', ['site' => $site, 'name' => $name])]
            : [$t->plain('Set a new password for {site}', ['site' => $site]),
               $t->plain('Someone asked for a new password for your account {name} on {site}. Open this link to choose one:', ['site' => $site, 'name' => $name])];
        $text = "$intro\n\n$url\n\n" . $t->plain('The link works once and expires in {n} hour.|The link works once and expires in {n} hours.', ['n' => $hours])
            . ($purpose === 'invite' ? '' : "\n" . $t->plain('If you did not ask for this, ignore this email: your password stays the same.'));
        try {
            $this->integrations()->mailer()->send(new Message([$email], "[$site] $subject", $text));
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function rPostLogout(): Response
    {
        $this->session->destroy();
        return Response::redirect($this->self() . '?r=login');
    }

    // ---------------------------------------------------------------- profile (every user, their own)

    private function rGetProfile(array $extra = []): Response
    {
        $site = Site::load($this->app);
        return $this->page($this->tr('Profile'), 'profile', [
            'prefs'         => $this->prefs(),
            'languages'     => I18n::LANGUAGES,
            'siteLanguage'  => $this->siteAdminLanguage(),
            'contentLanguages' => $site->languages(),
            'defaultContentLanguage' => $site->defaultLanguage(),
            'timezones'     => \DateTimeZone::listIdentifiers(),
            'formats'       => Prefs::DATE_FORMATS,
            'sample'        => $this->time(),
        ] + $extra + $this->totpState() + ['totpError' => null]);
    }

    /** What the Profile page's two-step login section shows. */
    private function totpState(): array
    {
        $me = (string) $this->session->get('user');
        $users = $this->users();
        $setup = $this->session->get('totp_setup');
        $codes = $this->session->get('new_recovery');
        $this->session->set('new_recovery', null);
        $uri = is_string($setup) ? Totp::uri($setup, $me, (string) $this->app->config['name']) : null;
        return [
            'totpOn'       => $users->hasTotp($me),
            'totpSince'    => (string) ($users->get($me)['totp']['since'] ?? ''),
            'totpRequired' => !empty($this->app->settings()['require_2fa']),
            'recoveryLeft' => $users->recoveryLeft($me),
            'totpSecret'   => is_string($setup) ? Totp::grouped($setup) : null,
            'totpUri'      => $uri,
            'totpQr'       => $uri !== null ? QrCode::encode($uri)->svg(220, $this->tr('QR code for your authenticator app')) : null,
            'newRecovery'  => is_array($codes) ? $codes : null,
        ];
    }

    /** Step 1: a new secret, kept in the session until the app proves it has it. */
    private function rPostTotpStart(): Response
    {
        $this->session->set('totp_setup', Totp::newSecret());
        return Response::redirect($this->self() . '?r=profile#two-step');
    }

    /** Step 2: the code from the app is right, so two-step login is on. Recovery codes are shown once. */
    private function rPostTotpEnable(): Response
    {
        $me = (string) $this->user();
        $secret = $this->session->get('totp_setup');
        if (!is_string($secret)) {
            throw new LouException($this->tr('Start the setup again.'));
        }
        $step = Totp::verify($secret, $this->req->input('code'), $this->time());
        if ($step === null) {
            return $this->rGetProfile(['totpError' => $this->tr('That code is not right. Check that the time on your phone is set automatically, and type the code your app shows now.')]);
        }
        $codes = $this->users()->enableTotp($me, $secret, $step, $this->time());
        $this->session->set('totp_setup', null);
        $this->session->set('new_recovery', $codes);
        $this->db->audit('admin', '2fa-on', null, $me);
        return $this->done('profile#two-step', $this->tr('Two-step login is on. From now on you need your app’s code after your password.'));
    }

    /** Turning it off (or making new recovery codes) needs the password, so a borrowed session can't do it. */
    private function rPostTotpDisable(): Response
    {
        $me = (string) $this->user();
        if (!empty($this->app->settings()['require_2fa'])) {
            throw new LouException($this->tr('Two-step login is required on this site, so it can’t be turned off.'));
        }
        if ($this->users()->verify($me, $this->req->input('password')) === null) {
            throw new LouException($this->tr('The current password is wrong.'));
        }
        $this->users()->disableTotp($me);
        $this->db->audit('admin', '2fa-off', null, $me);
        return $this->done('profile#two-step', $this->tr('Two-step login is off.'));
    }

    private function rPostTotpRecovery(): Response
    {
        $me = (string) $this->user();
        if ($this->users()->verify($me, $this->req->input('password')) === null) {
            throw new LouException($this->tr('The current password is wrong.'));
        }
        $this->session->set('new_recovery', $this->users()->renewRecoveryCodes($me));
        $this->db->audit('admin', '2fa-recovery-codes', null, $me);
        return $this->done('profile#two-step', $this->tr('New recovery codes are ready. The old ones no longer work.'));
    }

    private function rPostProfile(): Response
    {
        $in = fn (string $k): string => $this->req->input($k);
        $prefs = Prefs::fromArray(['lang' => $in('lang'), 'timezone' => $in('timezone'), 'date_format' => $in('date_format'),
            'edit_lang' => $in('edit_lang'), 'start_page' => $in('start_page'), 'theme' => $in('theme'),
            'accent' => $in('accent')]);
        if ($in('timezone') !== '' && $prefs->timezone === '') {
            throw new LouException($this->tr('Unknown time zone: {tz}', ['tz' => $in('timezone')]));
        }
        $this->users()->setPrefs((string) $this->user(), $prefs);
        $this->db->audit('admin', 'profile', implode(', ', array_map(fn ($k, $v) => "$k=$v", array_keys($prefs->toArray()), $prefs->toArray())) ?: 'defaults', $this->user());
        // the notice is shown in the newly chosen language
        $this->prefs = $prefs;
        $this->i18n = null;
        return $this->done('profile', $this->tr('Your preferences were saved.'));
    }

    private function rPostPassword(): Response
    {
        $new = $this->req->input('new_password');
        if ($new !== $this->req->input('new_password2')) {
            throw new LouException($this->tr('The two new passwords are not the same.'));
        }
        $me = (string) $this->user();
        $this->users()->changePassword($me, $this->req->input('current_password'), $new);
        // other sessions of this user are signed out; this one carries on
        $this->session->set('sv', $this->users()->sessionVersion($me));
        $this->db->audit('admin', 'password', null, $me);
        return $this->done('profile', $this->tr('Your password was changed.'));
    }

    private function users(): Users
    {
        return new Users($this->app->varDir . '/users.json');
    }

    /** The signed-in user's preferences (defaults when logged out). */
    private function prefs(): Prefs
    {
        if ($this->prefs === null) {
            $user = $this->session->get('user');
            $this->prefs = is_string($user) ? $this->users()->prefs($user) : new Prefs();
        }
        return $this->prefs;
    }

    /** The site-wide admin language: 'admin_language' in site/config.php or Settings, else none. */
    private function siteAdminLanguage(): string
    {
        $lang = (string) ($this->app->config['admin_language'] ?? '');
        return isset(I18n::LANGUAGES[$lang]) ? $lang : '';
    }

    /** The user's language, else the site's, else the browser's (Accept-Language), else English. */
    private function i18n(): I18n
    {
        return $this->i18n ??= I18n::load($this->prefs()->lang ?: $this->siteAdminLanguage()
            ?: (I18n::negotiate($this->req->header('accept-language')) ?? 'en'));
    }

    /** Translated plain text (see I18n): escape it where it is output. */
    private function tr(string $message, array $vars = []): string
    {
        return $this->i18n()->plain($message, $vars);
    }

    /** A LouException's message in the admin language: its text with its {vars}, then its list of problems. */
    private function trError(LouException $e): string
    {
        $text = $this->tr($e->text, $e->vars);
        return $e->errors ? $text . "\n  - " . implode("\n  - ", $e->errors) : $text;
    }

    /** The content language the editor opens in: the user's choice if the site has it, else the site default. */
    private function editLang(Site $site): string
    {
        $l = $this->prefs()->editLang;
        return $l !== '' && in_array($l, $site->languages(), true) ? $l : $site->defaultLanguage();
    }

    private function user(): ?string
    {
        $user = $this->session->get('user');
        if (!is_string($user)) {
            return null;
        }
        $t = $this->time();
        if ($t - (int) $this->session->get('seen', 0) > self::IDLE_TIMEOUT || $t - (int) $this->session->get('started', 0) > self::ABSOLUTE_TIMEOUT) {
            $this->session->destroy();
            return null;
        }
        // removed users, and sessions from before a password change or "sign out everywhere", end here
        $record = $this->users()->get($user);
        if ($record === null || (int) ($record['sv'] ?? 0) !== (int) $this->session->get('sv', 0)) {
            $this->session->destroy();
            return null;
        }
        $this->session->set('role', $record['role']);
        $this->session->set('seen', $t);
        return $user;
    }

    private function role(): string
    {
        return (string) $this->session->get('role', 'editor');
    }

    private function csrf(): string
    {
        return (string) $this->session->get('csrf', '');
    }

    private function sameOrigin(): bool
    {
        $source = $this->req->header('origin') ?: $this->req->header('referer');
        if ($source === '') {
            return true;
        }
        $host = explode(':', $this->req->header('host'))[0];
        return strtolower((string) parse_url($source, PHP_URL_HOST)) === strtolower($host);
    }

    // ---------------------------------------------------------------- dashboard

    private function rGetDashboard(): Response
    {
        (new Previews($this->app))->cleanup(); // also deletes expired share links when nobody is editing
        $site = Site::load($this->app);
        $ids = [];
        foreach ($site->allPages() as $p) {
            if ($p->kind === Page::KIND_PAGE) {
                $ids[$p->id] = true;
            }
        }
        $staging = Workspace::staging($this->app);
        $since = gmdate('Y-m-d', $this->time() - 7 * 86400);
        $live = is_file($this->app->varDir . '/live.json') ? Fs::readJson($this->app->varDir . '/live.json') : null;
        return $this->page($this->tr('Dashboard'), 'dashboard', [
            'site'        => $site,
            'pageCount'   => count($ids),
            'submissions' => (int) $this->db->run('SELECT COUNT(*) FROM submissions')->fetchColumn(),
            'recentCount' => (int) $this->db->run('SELECT COUNT(*) FROM submissions WHERE created_at >= ?', [$since])->fetchColumn(),
            'latest'      => Users::atLeast($this->role(), 'editor')
                ? $this->db->run('SELECT id, form, lang, status, created_at, data, read_at FROM submissions ORDER BY id DESC LIMIT 5')->fetchAll() : [],
            'subscribers' => (int) $this->db->run('SELECT COUNT(*) FROM subscribers')->fetchColumn(),
            'stagingOpen' => $staging->exists(),
            'stagingSubs' => $staging->exists() ? count($staging->meta()['submissions']) : 0,
            'history'     => array_slice((new History($this->app))->all(), 0, 5),
            'live'        => $live,
            // installs from before 0.4 keep the old admin address until an admin gives it a secret one
            'adminUrlHint' => $this->role() === 'admin' && $this->app->adminSlug() === null && !$this->app->adminSlugFromEnv(),
            'envProblem'   => $this->role() === 'admin' && Env::fileProblem($this->app) !== null,
        ]);
    }

    // ---------------------------------------------------------------- pages + editor

    private function rGetPages(): Response
    {
        $this->draft()->rebase();
        $site = Site::load($this->draft()->app());
        $rows = [];
        $ids = [];
        foreach ($site->allPages() as $p) {
            if ($p->kind === Page::KIND_PAGE) {
                $ids[$p->id] = true;
            }
        }
        foreach (array_keys($ids) as $id) {
            $id = (string) $id; // PHP turns digit-only keys ("2025") into ints
            $t = $site->translations($id);
            $rows[] = ['id' => $id, 'translations' => $t, 'missing' => array_values(array_diff($site->languages(), array_keys($t)))];
        }
        $store = new ContentStore($this->draft()->app());
        foreach ($rows as &$row) {
            $row['repeatable'] = $store->isRepeatable($row['id']);
            $main = reset($row['translations']);
            $row['schema'] = $main !== false && $site->collections()->pageFields($main->template) !== null;
        }
        unset($row);
        // entries of collections with pages, grouped by collection (each opens in the editor like a page)
        $collections = [];
        foreach ($site->collections()->collections() as $col) {
            if ($col->base === null) {
                continue;
            }
            $entries = [];
            foreach ($site->allPages() as $p) {
                if ($p->kind === Page::KIND_ENTRY && str_starts_with($p->id, $col->id . '/')) {
                    $entries[$p->id] = $site->translations($p->id);
                }
            }
            $collections[] = ['label' => Collection::in($col->label, $this->i18n()->lang), 'id' => $col->id, 'entries' => $entries];
        }
        return $this->page($this->tr('Pages'), 'pages', ['rows' => $rows, 'site' => $site, 'warnings' => $site->warnings(), 'collections' => $collections]);
    }

    private function rGetEdit(): Response
    {
        $this->draft()->rebase();
        $site = Site::load($this->draft()->app());
        $lang = (string) ($this->req->query['lang'] ?? $this->editLang($site));
        $id = (string) ($this->req->query['page'] ?? Page::HOME);
        $page = $site->page($id, $lang) ?? throw new LouException($this->tr("Page '{page}' does not exist in '{lang}'", ['page' => $id, 'lang' => $lang]));
        $token = (new Previews($this->app))->editor($this->owner(), true);
        // entries and pages with a field schema also have a form with every field (for fields not shown on the page)
        $base = Page::stripPageNo($page->id);
        $form = match (true) {
            $page->kind === Page::KIND_ENTRY => ['r' => 'entry', 'collection' => explode('/', $base, 2)[0], 'id' => explode('/', $base, 2)[1], 'lang' => $lang],
            $page->kind === Page::KIND_PAGE && $site->collections()->pageFields($page->template) !== null => ['r' => 'page-fields', 'page' => $base, 'lang' => $lang],
            default => null,
        };
        return $this->page($this->tr('Edit: {title}', ['title' => $page->title]), 'edit', [
            'site'    => $site,
            'page'    => $page,
            'formLink' => $form !== null ? $this->self() . '?' . http_build_query($form, '', '&', PHP_QUERY_RFC3986) : null,
            'listPanel' => $this->listPanel($site, $page),
            'preview' => Previews::urlPrefix($this->app, $token) . $site->path($id, $lang),
            'assets'  => Previews::urlPrefix($this->app, $token),
            'seo'     => $this->seoInfo($site, $page),
            'history' => $this->historyState($id),
        ], 200, 'edit-layout');
    }

    /** Site details: the shared texts every page uses (header, footer, contact details, labels), per language. */
    private function rGetSiteDetails(): Response
    {
        $this->draft()->rebase();
        $app = $this->draft()->app();
        $site = Site::load($app);
        $lang = (string) ($this->req->query['lang'] ?? $this->editLang($site));
        if (!in_array($lang, $site->languages(), true)) {
            $lang = $this->editLang($site);
        }
        $store = new ContentStore($app);
        return $this->page($this->tr('Site details'), 'site-details', [
            'languages' => $site->languages(),
            'lang'      => $lang,
            'details'   => $store->shared('site', $lang),
            'strings'   => $store->shared('strings', $lang),
            'images'    => $images = $store->sharedImages($lang),
            // thumbnails come from the person's editor preview, which also has images that are only in the draft
            'assets'    => $images ? Previews::urlPrefix($this->app, (new Previews($this->app))->editor($this->owner())) : '',
        ]);
    }

    private function rPostSiteDetails(): Response
    {
        $lang = $this->req->input('lang');
        $changed = [];
        $this->inDraft(function (ContentStore $c) use ($lang, &$changed): void {
            foreach (['site' => 'details', 'strings' => 'strings'] as $kind => $input) {
                $values = $this->req->post[$input] ?? [];
                if (is_array($values) && $values) {
                    $changed = array_merge($changed, $c->setShared($kind, $lang, array_map('strval', $values)));
                }
            }
        });
        $this->db->audit('editor', 'site-details', "$lang " . implode(',', $changed), $this->user());
        if ($changed) {
            (new Previews($this->app))->rebuild('draft:' . $this->owner());
        }
        $this->session->set('flash', $changed
            ? $this->tr('Saved {n} change to your draft. It shows on every page once it is published: submit it on the Review page.|Saved {n} changes to your draft. They show on every page once they are published: submit them on the Review page.', ['n' => count($changed)])
            : $this->tr('Nothing changed.'));
        return Response::redirect($this->self() . '?r=site-details&lang=' . rawurlencode($lang));
    }

    /** Site details: replace a shared image (logo…) and/or its description. A new file is used in every language. */
    private function rPostSiteImage(): Response
    {
        $lang = $this->req->input('lang');
        $key = $this->req->input('key');
        $image = $this->sharedImageInput();
        $this->inDraft(fn (ContentStore $c) => $c->setSharedImage($lang, $key, $image));
        $this->db->audit('editor', 'site-image', "$lang $key", $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        $this->session->set('flash', isset($image['src'])
            ? $this->tr('Image replaced in your draft, in every language. It shows on every page once it is published.')
            : $this->tr('Saved to your draft. It shows on every page once it is published.'));
        return Response::redirect($this->self() . '?r=site-details&lang=' . rawurlencode($lang) . '#images');
    }

    /** Stores the video or download of a video / file field in the draft (EntryForm's $uploadFile). */
    private function fileUploader(): \Closure
    {
        return function (array $file, string $kind, ?array $accept): ?array {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                return null;
            }
            if ($file['error'] !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            return (new FileUpload())->process((string) $file['tmp_name'], (string) $file['name'], $this->draftDir(), $kind, null, $accept);
        };
    }

    /** The uploaded image (re-encoded into the draft) and alt text of an image form, as setImage/setSharedImage take it. */
    private function sharedImageInput(): array
    {
        $image = array_key_exists('alt', $this->req->post) ? ['alt' => $this->req->input('alt')] : [];
        $file = $this->req->files['file'] ?? null;
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ($file['error'] !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            $image += $this->images()
                ->process((string) $file['tmp_name'], (string) $file['name'], $this->draftDir(), null, $this->cropInput());
        } elseif ($this->req->input('media') !== '') {
            $image += $this->mediaImage($this->req->input('media'), $this->cropInput());
        }
        if ($image === []) {
            throw new LouException($this->tr('Choose an image to upload'));
        }
        return $image;
    }

    /**
     * Menu editor (Pages → Menu): the order and nesting of menu.json, which pages are in it, and the menu labels
     * of one language. The structure is the same in every language; labels are each page's menu_label.
     */
    private function rGetSiteMenu(): Response
    {
        $this->draft()->rebase();
        $app = $this->draft()->app();
        $site = Site::load($app);
        $lang = (string) ($this->req->query['lang'] ?? $this->editLang($site));
        if (!in_array($lang, $site->languages(), true)) {
            $lang = $this->editLang($site);
        }
        $store = new ContentStore($app);
        $menu = $store->menu();
        $inMenu = [];
        $walk = function (array $items) use (&$walk, &$inMenu): void {
            foreach ($items as $i) {
                $inMenu[$i['page']] = true;
                $walk($i['children']);
            }
        };
        $walk($menu);
        $pages = [];
        foreach ($site->allPages() as $p) {
            if ($p->id === Page::NOT_FOUND || isset($pages[$p->id]) || $p->kind !== Page::KIND_PAGE) {
                continue;
            }
            $shown = $site->page($p->id, $lang);
            $pages[$p->id] = [
                'title'   => $shown?->title ?? $p->title,
                'label'   => $shown !== null ? (string) ($shown->data['menu_label'] ?? '') : '',
                'missing' => $shown === null,
            ];
        }
        $depth = function (array $items) use (&$depth): int {
            $max = 0;
            foreach ($items as $i) {
                $max = max($max, 1 + $depth($i['children']));
            }
            return $max;
        };
        return $this->page($this->tr('Menu'), 'site-menu', [
            'languages' => $site->languages(),
            'lang'      => $lang,
            'menu'      => $menu,
            'pages'     => $pages,
            'outside'   => array_values(array_diff(array_keys($pages), array_keys($inMenu))),
            'maxDepth'  => min(ContentStore::MENU_MAX_DEPTH, max(2, $depth($menu))),
        ]);
    }

    private function rPostSiteMenu(): Response
    {
        $lang = $this->req->input('lang');
        $menu = json_decode($this->req->input('menu'), true);
        if (!is_array($menu)) {
            throw new LouException($this->tr('The menu could not be read. Reload the page and try again.'));
        }
        $labels = $this->req->post['labels'] ?? [];
        $labels = is_array($labels) ? $labels : [];
        $changed = [];
        $this->inDraft(function (ContentStore $c) use ($menu, $labels, $lang, &$changed): void {
            $before = $c->menu();
            $c->setMenu($menu);
            if ($c->menu() !== $before) {
                $changed[] = 'menu';
            }
            foreach ($labels as $id => $label) {
                $id = (string) $id;
                $label = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $label)) ?? '');
                $current = $c->read($id, $lang);
                if ($label !== (string) ($current['menu_label'] ?? '')) {
                    $c->setMeta($id, $lang, ['menu_label' => $label], false);
                    $changed[] = $id;
                }
            }
        });
        $this->db->audit('editor', 'site-menu', "$lang " . implode(',', $changed), $this->user());
        if ($changed) {
            (new Previews($this->app))->rebuild('draft:' . $this->owner());
        }
        $this->session->set('flash', $changed
            ? $this->tr('The menu is saved in your draft. It shows on every page once it is published: submit it on the Review page.')
            : $this->tr('Nothing changed.'));
        return Response::redirect($this->self() . '?r=site-menu&lang=' . rawurlencode($lang));
    }

    /**
     * Custom code: HTML that live builds put before </head> and </body> on every page (analytics, tag managers),
     * with the extra Content-Security-Policy sources it needs. Kept in site/code.json, so it goes through the draft,
     * Review and History like every other change. Admins only: it runs for every visitor.
     */
    private function rGetCode(array $extra = []): Response
    {
        $d = $this->draft();
        $d->rebase();
        $siteDir = $d->app()->siteDir;
        $problems = [];
        try {
            $code = CustomCode::load($siteDir);
        } catch (LouException $e) {
            $code = new CustomCode();
            $problems[] = $e->getMessage();
        }
        $code = $extra['code'] ?? $code;
        $stub = (string) file_get_contents($this->app->stubsDir . '/.htaccess');
        $policy = preg_match('/Content-Security-Policy\s+"([^"]*)"/i', $stub, $m) ? $m[1] : '';
        return $this->page($this->tr('Custom code'), 'code', [
            'code'     => $code,
            'problems' => array_merge($problems, $extra['problems'] ?? []),
            'blocked'  => array_map(fn (string $n): string => $this->tr($n), $code->blocked()),
            'found'    => (new CustomCode($code->head, $code->body))->sources(),
            'policy'   => $policy !== '' ? CustomCode::extendPolicy($policy, $code->sources()) : '',
            'live'     => $this->liveCode(),
            'cspMode'  => CustomCode::validMode($this->app->config['csp'] ?? null),
        ], $extra ? 422 : 200);
    }

    /** Security: the live site's Content-Security-Policy (strict, report-only or off). A server setting, so it rebuilds at once. */
    private function rGetSecurity(): Response
    {
        $access = $this->access();
        $base = $access->origin() ?: $this->app->siteUrl($this->req);   // the admin's own address (below), when it has one
        return $this->page($this->tr('Security'), 'security', [
            'cspMode'    => CustomCode::validMode($this->app->config['csp'] ?? null),
            'require2fa' => !empty($this->app->settings()['require_2fa']),
            'adminSlug'  => $this->app->adminSlug(),
            'adminUrl'   => $base . $this->app->adminPath(),
            'oldAdminUrl' => $base . $this->app->endpoint('admin.php'),
            'adminFromEnv' => $this->app->adminSlugFromEnv(),
            'endpointUrl' => $base . $this->app->endpoint() . '/',
            'login'      => (new Protection($this->app))->login(),
            'keysReady'  => $this->captchaKeysReady(),
            'activity'   => $this->loginActivity(),
            'adminHost'  => $access->host(),
            'adminHostEnv' => $access->fromEnv('admin_host'),
            'cloudflare' => $access->cloudflare(),
            'cloudflareEnv' => $access->fromEnv('cloudflare_access'),
            'requestHost' => strtolower($this->req->header('host')),
            'siteHost'   => (string) parse_url((string) $this->app->config['base_url'], PHP_URL_HOST),
            'hasAccessToken' => $this->req->header(CloudflareAccess::HEADER) !== '',
        ]);
    }

    /**
     * Saves the admin's own address and the Cloudflare Access check. Both are only accepted from a request that
     * already meets them: the admin must be open on the new address, and that request must carry a valid Access
     * token for the team and AUD tag typed. So a typo, a missing DNS record or an Access policy that leaves you out
     * can't be saved, and nobody locks themselves out from this page. (.env.php is the way back in regardless.)
     */
    private function rPostAdminAccess(): Response
    {
        $access = $this->access();
        $before = $this->app->settings();
        $settings = $before;
        $log = [];

        if (!$access->fromEnv('admin_host')) {
            $host = trim($this->req->input('admin_host'));
            if ($host === '') {
                unset($settings['admin_host']);
                $log[] = 'admin_host off';
            } else {
                $host = AdminAccess::normalizeHost($host);
                if (!$this->app->baseUrlConfigured()) {
                    throw new LouException($this->tr('Set the site address on the Settings page first. Previews, share links and the assistants\' connection keep using it.'));
                }
                $siteHost = strtolower((string) parse_url((string) $this->app->config['base_url'], PHP_URL_HOST));
                if ((string) preg_replace('/:\d+$/', '', $host) === $siteHost) {
                    throw new LouException($this->tr('The admin address must be different from the site address.'));
                }
                if (!AdminAccess::sameHost($host, $this->req->header('host'))) {
                    throw new LouException($this->tr('Open the admin at {url} and save this setting there. That proves the address works, so nobody gets locked out.', ['url' => $this->originFor($host) . $this->self() . '?r=security']));
                }
                $settings['admin_host'] = $host;
                $log[] = "admin_host $host";
            }
        }

        if (!$access->fromEnv('cloudflare_access')) {
            $team = trim($this->req->input('cf_team'));
            $aud = trim($this->req->input('cf_aud'));
            if ($team === '' && $aud === '') {
                unset($settings['cloudflare_access']);
                $log[] = 'cloudflare_access off';
            } else {
                $team = CloudflareAccess::normalizeTeam($team);
                $aud = CloudflareAccess::normalizeAud($aud);
                $verifier = new CloudflareAccess($team, $aud, $this->app->varDir . '/cloudflare-access.json', $access->http(), $this->time());
                if ($verifier->verify($this->req->header(CloudflareAccess::HEADER)) === null) {
                    throw new LouException($this->tr('This page was not opened through Cloudflare Access with that team and application, so the check would lock everyone out. Reason: {reason}', ['reason' => $verifier->failure()]));
                }
                $settings['cloudflare_access'] = ['team' => $team, 'aud' => $aud];
                $log[] = "cloudflare_access $team";
            }
        }

        if ($settings == $before) {
            return $this->done('security#admin-host', $this->tr('Nothing changed.'));
        }
        $file = $this->app->varDir . '/settings.json';
        Fs::writeJson($file, $settings);
        try {
            // the web root's .htaccess limits the admin address to the admin folder
            (new Builder(new App($this->app->root)))->build();
        } catch (\Throwable $e) {
            Fs::writeJson($file, $before);
            throw $e;
        }
        $this->db->audit('admin', 'settings', implode(', ', $log), $this->user());
        return $this->done('security#admin-host', $this->tr('Saved. The live site was rebuilt.'));
    }

    private function originFor(string $host): string
    {
        return (parse_url((string) $this->app->config['base_url'], PHP_URL_SCHEME) === 'http' ? 'http' : 'https') . '://' . $host;
    }

    /** Refusals that someone may need to fix (a Cloudflare Access mismatch) go to var/error.log, at most once a minute. */
    private function logRefusal(): void
    {
        $why = $this->access()->failure();
        if (!str_starts_with($why, 'Cloudflare')) {
            return;   // the wrong address: scanners and old bookmarks, nothing to fix
        }
        $mark = $this->app->varDir . '/cloudflare-access.logged';
        if (is_file($mark) && time() - (int) filemtime($mark) < 60) {
            return;
        }
        @touch($mark);
        @file_put_contents($this->app->varDir . '/error.log', gmdate('c') . " admin.php refused: $why. To turn the check off, put 'cloudflare_access' => false in .env.php\n", FILE_APPEND | LOCK_EX);
    }

    /** @return array{turnstile: bool, recaptcha: bool} whether each outside captcha has both its keys */
    private function captchaKeysReady(): array
    {
        $protection = new Protection($this->app);
        $env = Env::load($this->app);
        $out = [];
        foreach (Protection::EXTERNAL as $type) {
            $out[$type] = $protection->siteKey($type) !== '' && (string) $env->get("{$type}_secret", '') !== '';
        }
        return $out;
    }

    /**
     * Failed logins in the last 24 hours (from the audit log), and the IPs and accounts paused right now.
     * @return array{failed: int, ips: int, accounts: int}
     */
    private function loginActivity(): array
    {
        $p = (new Protection($this->app))->login();
        $failed = (int) $this->db->run("SELECT COUNT(*) FROM audit_log WHERE action IN ('login-failed', 'login-code-failed', 'login-captcha-failed') AND at >= ?",
            [gmdate('c', $this->time() - 86400)])->fetchColumn();
        $paused = static fn (array $rows, int $limit): int => count(array_filter($rows, static fn (array $r): bool => (int) $r['n'] >= $limit));
        $rows = fn (string $prefix): array => $this->db->run('SELECT key, COUNT(*) AS n FROM rate_limits WHERE key LIKE ? AND ts > ? GROUP BY key',
            [$prefix . '%', $this->time() - self::LOGIN_WINDOW])->fetchAll();
        return ['failed' => $failed, 'ips' => $paused($rows('login|'), $p['ip_limit']), 'accounts' => $paused($rows('login-user|'), $p['account_limit'])];   // accounts: asking for the check
    }

    /** Login protection: limits, the login spam check and the "your account is being guessed" email. A server setting. */
    private function rPostSecurityLogin(): Response
    {
        $in = Protection::normaliseLogin([
            'captcha'       => $this->req->input('captcha'),
            'provider'      => $this->req->input('provider'),
            'after'         => $this->req->input('after'),
            'ip_limit'      => $this->req->input('ip_limit'),
            'account_limit' => $this->req->input('account_limit'),
            'notify'        => $this->req->input('notify') === '1',
        ]);
        if ($in['captcha'] !== 'off' && in_array($in['provider'], Protection::EXTERNAL, true) && !$this->captchaKeysReady()[$in['provider']]) {
            throw new LouException($this->tr('Add the keys for {service} on the Spam protection page first.', ['service' => $this->captchaName($in['provider'])]));
        }
        $settings = $this->app->settings();
        $settings['protection'] = ['login' => $in] + (array) ($settings['protection'] ?? []);
        Fs::writeJson($this->app->varDir . '/settings.json', $settings);
        $this->db->audit('admin', 'settings', "login protection: captcha {$in['captcha']} ({$in['provider']}), limits {$in['ip_limit']}/{$in['account_limit']}", $this->user());
        return $this->done('security#login-protection', $this->tr('Login protection saved.'));
    }

    /** Lift every login pause now (e.g. a colleague locked themselves out). Also: php lou protection unblock */
    private function rPostSecurityUnblock(): Response
    {
        $n = $this->db->run(self::UNBLOCK_SQL)->rowCount();
        $this->db->audit('admin', 'login-unblock', "$n entries", $this->user());
        return $this->done('security#login-protection', $this->tr('All login pauses were lifted. Everyone can try again now.'));
    }

    private function captchaName(string $type): string
    {
        return match ($type) {
            'builtin'   => $this->tr('Built-in check'),
            'turnstile' => 'Cloudflare Turnstile',
            'recaptcha' => 'Google reCAPTCHA',
            default     => $type,
        };
    }

    /** Spam protection for the site's forms (contact, newsletter…), and the keys of the outside captcha services. */
    private function rGetSpamProtection(array $extra = []): Response
    {
        $protection = new Protection($this->app);
        $forms = [];
        foreach (array_keys((array) ($this->app->config['forms'] ?? [])) as $id) {
            $id = (string) $id;
            $forms[$id] = [
                'captcha' => $protection->formCaptcha($id) ?? 'none',
                'fromAdmin' => $protection->formCaptchaFromAdmin($id),
                'limit' => $protection->formRateLimit($id),
                'fields' => array_keys((array) ($this->app->config['forms'][$id]['fields'] ?? [])),
            ];
        }
        $env = Env::load($this->app);
        $keys = [];
        foreach (Protection::EXTERNAL as $type) {
            $keys[$type] = ['siteKey' => $protection->siteKey($type), 'hasSecret' => (string) $env->get("{$type}_secret", '') !== ''];
        }
        return $this->page($this->tr('Spam protection'), 'spam-protection', $extra + [
            'forms'     => $forms,
            'keys'      => $keys,
            'keysReady' => $this->captchaKeysReady(),
            'minScore'  => $protection->recaptchaMinScore(),
            'strength'  => $protection->strength(),
            'loginProvider' => $protection->login()['captcha'] !== 'off' ? $protection->login()['provider'] : null,
            'captchaName' => fn (string $t): string => $this->captchaName($t),
        ]);
    }

    /** Save each form's spam check and limit, and the built-in check's strength. Rebuilds the live site (the forms change). */
    private function rPostSpamProtection(): Response
    {
        $ready = $this->captchaKeysReady();
        $forms = [];
        foreach (array_keys((array) ($this->app->config['forms'] ?? [])) as $id) {
            $id = (string) $id;
            $type = Protection::validCaptcha($this->req->input("captcha_$id") ?: 'none');
            if ($type !== null && in_array($type, Protection::EXTERNAL, true) && !$ready[$type]) {
                throw new LouException($this->tr('Add the keys for {service} below first.', ['service' => $this->captchaName($type)]));
            }
            $max = (int) $this->req->input("max_$id");
            $minutes = (int) $this->req->input("minutes_$id");
            if ($max < 1 || $max > 1000 || $minutes < 1 || $minutes > 1440) {
                throw new LouException($this->tr('Limits must be between 1 and 1000 submissions in 1 to 1440 minutes.'));
            }
            $forms[$id] = ['captcha' => $type ?? 'none', 'max' => $max, 'window' => $minutes * 60];
        }
        $strength = $this->req->input('strength');
        $file = $this->app->varDir . '/settings.json';
        $before = $this->app->settings();
        $settings = $before;
        $settings['protection'] = ['forms' => $forms, 'strength' => isset(Protection::STRENGTHS[$strength]) ? $strength : 'normal'] + (array) ($settings['protection'] ?? []);
        Fs::writeJson($file, $settings);
        try {
            (new Builder(new App($this->app->root)))->build();
        } catch (\Throwable $e) {
            Fs::writeJson($file, $before);
            throw $e;
        }
        $this->db->audit('admin', 'settings', 'spam protection: ' . implode(', ', array_map(static fn (string $id, array $f): string => "$id {$f['captcha']} {$f['max']}/" . ($f['window'] / 60) . 'min', array_keys($forms), $forms)), $this->user());
        return $this->done('spam-protection', $this->tr('Spam protection saved. The live site was rebuilt.'));
    }

    /**
     * Keys of Cloudflare Turnstile and Google reCAPTCHA. Site keys are public (var/settings.json), secrets go to
     * var/secrets.json. A new secret is checked with the service first, so a typo can't lock people out of the login.
     */
    private function rPostSpamKeys(): Response
    {
        $type = $this->req->input('service');
        if (!in_array($type, Protection::EXTERNAL, true)) {
            throw new LouException($this->tr('Unknown setting'));
        }
        $siteKey = trim($this->req->input('site_key'));
        $secret = trim($this->req->input('secret'));
        $remove = $this->req->input('remove') === '1';
        if (!$remove && ($siteKey === '' || !preg_match('/^[A-Za-z0-9_\-.]{10,200}$/', $siteKey))) {
            throw new LouException($this->tr('The site key doesn’t look right. Copy it again from the service’s dashboard.'));
        }
        $protection = new Protection($this->app);
        if ($remove) {
            $inUse = array_filter(array_keys((array) ($this->app->config['forms'] ?? [])), fn ($id): bool => $protection->formCaptcha((string) $id) === $type);
            if ($inUse || ($protection->login()['captcha'] !== 'off' && $protection->login()['provider'] === $type)) {
                throw new LouException($this->tr('{service} is still in use. Choose another check for the login and the forms first.', ['service' => $this->captchaName($type)]));
            }
        }
        if ($secret !== '') {
            $captcha = $this->integrations()->http;
            $check = $type === 'turnstile' ? (new TurnstileCaptcha($captcha, $secret))->checkSecret() : (new RecaptchaCaptcha($captcha, $secret))->checkSecret();
            if ($check !== null) {
                throw new LouException($this->tr($check));
            }
        } elseif (!$remove && (string) Env::load($this->app)->get("{$type}_secret", '') === '') {
            throw new LouException($this->tr('Enter the secret key too.'));
        }
        $file = $this->app->varDir . '/settings.json';
        $before = $this->app->settings();
        $settings = $before;
        $keys = (array) ($settings['protection']['keys'] ?? []);
        if ($remove) {
            unset($keys[$type]);
            Env::storeAdminSecret($this->app, "{$type}_secret", null);
        } else {
            $keys[$type] = $siteKey;
            if ($secret !== '') {
                Env::storeAdminSecret($this->app, "{$type}_secret", $secret);
            }
        }
        if ($type === 'recaptcha' && !$remove) {
            $keys['recaptcha_min_score'] = max(0.1, min(0.9, round((float) $this->req->input('min_score'), 1)));
        }
        $settings['protection'] = ['keys' => $keys] + (array) ($settings['protection'] ?? []);
        Fs::writeJson($file, $settings);
        // forms that use this service carry its site key in their HTML
        if (array_filter(array_keys((array) ($this->app->config['forms'] ?? [])), fn ($id): bool => $protection->formCaptcha((string) $id) === $type)) {
            try {
                (new Builder(new App($this->app->root)))->build();
            } catch (\Throwable $e) {
                Fs::writeJson($file, $before);
                throw $e;
            }
        }
        $this->db->audit('admin', 'settings', "captcha keys $type " . ($remove ? 'removed' : 'saved'), $this->user());
        return $this->done('spam-protection#keys', $remove ? $this->tr('The {service} keys were removed.', ['service' => $this->captchaName($type)])
            : $this->tr('The {service} keys were checked and saved.', ['service' => $this->captchaName($type)]));
    }

    /**
     * Security → Admin address: a new random secret address, one the admin typed, or none (admin.php). Stored as
     * admin_slug in var/settings.json; .env.php wins over it. Takes effect at once (admin.php checks it on every
     * request, no rebuild), so the response goes straight to the new address, where the session still works.
     */
    private function rPostAdminUrl(): Response
    {
        if ($this->app->adminSlugFromEnv()) {
            throw new LouException($this->tr('The admin address is set in .env.php on the server. Change it there.'));
        }
        $slug = match ($this->req->input('action')) {
            'new'    => App::newAdminSlug(),
            'custom' => strtolower(trim($this->req->input('admin_slug'))),
            'off'    => null,
            default  => throw new LouException($this->tr('Unknown setting')),
        };
        if ($slug !== null && !App::validAdminSlug($slug)) {
            throw new LouException($this->tr('The address may use lowercase letters, digits, _ and -, 12 to 64 characters, and must start with a letter or digit.'));
        }
        $settings = $this->app->settings();
        if ($slug === null) {
            unset($settings['admin_slug']);
        } else {
            $settings['admin_slug'] = $slug;
        }
        Fs::writeJson($this->app->varDir . '/settings.json', $settings);
        // the address itself stays out of the audit log
        $this->db->audit('admin', 'settings', 'admin_slug ' . ($slug === null ? 'off' : 'changed'), $this->user());
        $app = new App($this->app->root);
        $url = ($this->access()->origin() ?: $app->siteUrl($this->req)) . $app->adminPath();
        $this->session->set('flash', $slug === null
            ? $this->tr('The secret admin address is off. The admin is at {url} again.', ['url' => $url])
            : $this->tr('The admin has a new address: {url}. Bookmark it now and tell the other people who use the admin. Every other address shows “page not found” from now on.', ['url' => $url]));
        return Response::redirect($app->adminPath() . '?r=security#admin-address');
    }

    private function rPostSecurity(): Response
    {
        $mode = $this->req->input('csp');
        if (!in_array($mode, CustomCode::CSP_MODES, true)) {
            throw new LouException($this->tr('Unknown setting'));
        }
        $file = $this->app->varDir . '/settings.json';
        $before = $this->app->settings();
        $settings = $before;
        if ($mode === CustomCode::CSP_STRICT) {
            unset($settings['csp']);
        } else {
            $settings['csp'] = $mode;
        }
        Fs::writeJson($file, $settings);
        try {
            (new Builder(new App($this->app->root)))->build();
        } catch (\Throwable $e) {
            Fs::writeJson($file, $before);
            throw $e;
        }
        $this->db->audit('admin', 'settings', "csp $mode", $this->user());
        return $this->done('security', match ($mode) {
            CustomCode::CSP_STRICT => $this->tr('The strict security policy is on again. The live site was rebuilt.'),
            CustomCode::CSP_REPORT => $this->tr('The security policy now only reports problems in the browser console. The live site was rebuilt.'),
            default                => $this->tr('The security policy is off. The live site was rebuilt.'),
        });
    }

    /** Whether the person's draft (or else the live site) has custom code, for the "previews don't run it" notes. */
    private function customCodeInUse(): bool
    {
        $d = $this->draft();
        try {
            return !CustomCode::load($d->exists() ? $d->siteDir() : $this->app->siteDir)->isEmpty();
        } catch (LouException) {
            return false;
        }
    }

    /** Whether the live site has custom code (a broken file counts as none: the build would have failed). */
    private function liveCode(): bool
    {
        try {
            return !CustomCode::load($this->app->siteDir)->isEmpty();
        } catch (LouException) {
            return false;
        }
    }

    private function rPostCode(): Response
    {
        $csp = array_map('strval', array_filter((array) ($this->req->post['csp'] ?? []), 'is_string'));
        try {
            $code = CustomCode::fromInput($this->req->input('head'), $this->req->input('body'), $csp);
        } catch (LouException $e) {
            // keep what was typed, so a typo in one address doesn't lose the pasted snippets
            return $this->rGetCode(['problems' => [$this->trError($e)],
                'code' => new CustomCode($this->req->input('head'), $this->req->input('body'))]);
        }
        $d = $this->draft();
        $d->open();
        $file = $d->siteDir() . '/' . CustomCode::FILE;
        $before = is_file($file) ? (string) file_get_contents($file) : null;
        $changed = $before === null ? !$code->isEmpty() : $before !== $code->json();
        if ($changed) {
            Fs::write($file, $code->json());
            $d->touch();
        }
        if (!$d->hasChanges()) {
            $d->discard();
        }
        $this->db->audit('admin', 'code', $changed ? sprintf('head %d bytes, body %d bytes, %d extra CSP sources', strlen($code->head), strlen($code->body),
            array_sum(array_map('count', $code->csp))) : 'unchanged', $this->user());
        $this->session->set('flash', $changed
            ? $this->tr('Saved to your draft. The code goes live when the change is published on the Review page.')
            : $this->tr('Nothing changed.'));
        return Response::redirect($this->self() . '?r=code');
    }

    /**
     * Theme → Custom CSS: site-wide CSS in site/custom.css, linked after the theme's stylesheets on every page, previews
     * and the editor included. Not part of the theme, so switching themes keeps it. It goes through the draft, Review
     * and History like every other change. Admins in the admin; assistants may change it too (unlike custom code):
     * a stylesheet can't run code, and design work is what assistants are for.
     */
    private function rGetCustomCss(array $extra = []): Response
    {
        $d = $this->draft();
        $d->rebase();
        $css = $extra['css'] ?? CustomCss::read($d->app()->siteDir);
        $live = CustomCss::read($this->app->siteDir);
        return $this->page($this->tr('Custom CSS'), 'custom-css', [
            'css'      => $css,
            'problems' => $extra['problems'] ?? [],
            'warnings' => isset($extra['problems']) ? [] : CustomCss::warnings($css, fn (string $s, array $v): string => $this->tr($s, $v)),
            'live'     => $live !== '',
            'drafted'  => in_array(CustomCss::FILE, $d->changedFiles(), true),
            'staged'   => in_array(CustomCss::FILE, Workspace::staging($this->app)->changedFiles(), true),
            'lines'    => $css === '' ? 0 : substr_count(rtrim($css), "\n") + 1,
        ], isset($extra['problems']) ? 422 : 200);
    }

    private function rPostCustomCss(): Response
    {
        $css = CustomCss::clean($this->req->input('css'));
        if ($problems = CustomCss::check($css)) {
            // keep what was typed, so nothing is lost
            return $this->rGetCustomCss(['problems' => array_map(fn (string $p): string => $this->tr($p), $problems), 'css' => $css]);
        }
        $d = $this->draft();
        $d->open();
        $file = $d->siteDir() . '/' . CustomCss::FILE;
        $before = CustomCss::read($d->siteDir());
        $changed = $before !== $css;
        if ($changed) {
            $css === '' ? @unlink($file) : Fs::write($file, $css);
            $d->touch();
        }
        if (!$d->hasChanges()) {
            $d->discard();
        }
        $this->db->audit('admin', 'custom-css', $changed ? sprintf('%d bytes', strlen($css)) : 'unchanged', $this->user());
        $this->session->set('flash', match (true) {
            !$changed     => $this->tr('Nothing changed.'),
            $css === ''   => $this->tr('The custom CSS is removed in your draft. It is gone from the site once the change is published on the Review page.'),
            default       => $this->tr('Saved to your draft. Check it in the preview, then publish it on the Review page.'),
        });
        return Response::redirect($this->self() . '?r=custom-css');
    }

    /** JSON: page meta for the settings panel (when the editor navigates inside the preview). */
    private function rGetMeta(): Response
    {
        $site = Site::load($this->draft()->app());
        $page = $site->page((string) ($this->req->query['page'] ?? ''), (string) ($this->req->query['lang'] ?? ''))
            ?? throw new LouException($this->tr('Unknown page'));
        return Response::json(200, ['ok' => true, 'page' => $page->id, 'lang' => $page->lang, 'title' => $page->title,
            'description' => $page->description, 'menu_label' => $page->data['menu_label'] ?? '', 'slug' => $page->slug,
            'special' => in_array($page->id, [Page::HOME, Page::NOT_FOUND], true),
            'seo' => $this->seoInfo($site, $page),
            'history' => $this->historyState($page->id)]);
    }

    /**
     * What the page settings' "Search engines" box shows: the result and share card previews and the technical details.
     * @return array{title: string, seo_title: string, noindex: bool, nosearch: bool, site_search: bool, site_name: string,
     *               pattern: string, url: string, image: string, image_from: string, social: bool, structured: string}
     * site_search: the site's templates have a search box, so "Leave out of the site search" means something.
     */
    private function seoInfo(Site $site, Page $page): array
    {
        $seo = new Seo($site);
        $img = $seo->shareImage($page);
        $doc = $seo->enabled('structured_data') ? $seo->jsonLd($page) : null;
        $types = $doc === null ? [] : (isset($doc['@graph']) ? array_column($doc['@graph'], '@type') : [$doc['@type']]);
        return [
            'title'      => $seo->title($page),
            'seo_title'  => $seo->ownTitle($page),
            'noindex'    => $seo->noindex($page),
            'nosearch'   => ($page->data['search'] ?? true) === false,
            'site_search' => self::siteHasSearch($site->app->siteDir),
            'site_name'  => $seo->siteName($page->lang),
            'pattern'    => (string) $seo->config()['title_pattern'],
            'url'        => rtrim((string) $site->app->config['base_url'], '/') . $site->path($page->id, $page->lang),
            'image'      => $img['src'] ?? '',
            'image_from' => $img['from'] ?? '',
            'social'     => $seo->enabled('social_tags'),
            'structured' => implode(', ', $types),
        ];
    }

    /** Whether any template calls $v->search() or $v->searchResults(). */
    private static function siteHasSearch(string $siteDir): bool
    {
        foreach (is_dir("$siteDir/templates") ? Fs::files("$siteDir/templates") : [] as $rel) {
            if (str_ends_with($rel, '.php') && preg_match('/->search(Results)?\s*\(/', (string) file_get_contents("$siteDir/templates/$rel"))) {
                return true;
            }
        }
        return false;
    }

    private function rPostSave(): Response
    {
        [$id, $lang] = $this->pageParams();
        $field = $this->req->input('field');
        if (str_starts_with($field, 'site:')) {
            // a Site details text marked with $v->editableGlobal(): shared by every page
            $key = substr($field, 5);
            $this->inDraft(fn (ContentStore $c) => $c->setShared('site', $lang, [$key => $this->req->input('value')]),
                [$id, $lang, 'Text on every page']);
            $this->db->audit('editor', 'site-details', "$lang $key", $this->user());
            return $this->afterChange(['field' => $field], $id);
        }
        $this->inDraft(fn (ContentStore $c) => $c->setField($id, $lang, $field, $this->req->input('type') ?: 'text', $this->req->input('value')),
            [$id, $lang, 'Text edit']);
        $this->db->audit('editor', 'save', "$id/$lang $field", $this->user());
        return $this->afterChange(['field' => $field], $id);
    }

    private function rPostImage(): Response
    {
        [$id, $lang] = $this->pageParams();
        $field = $this->req->input('field');
        if (str_starts_with($field, 'site:')) {
            // a Site details image ($v->globalImage()): the new file is used on every page, in every language
            $key = substr($field, 5);
            $image = $this->sharedImageInput();
            $this->inDraft(fn (ContentStore $c) => $c->setSharedImage($lang, $key, $image),
                [$id, $lang, isset($image['src']) ? 'Image on every page' : 'Image description']);
            $this->db->audit('editor', 'site-image', "$lang $key", $this->user());
            return $this->afterChange([], $id);
        }
        $image = ['alt' => $this->req->input('alt')];
        $file = $this->req->files['file'] ?? null;
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ($file['error'] !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            $image += $this->images()
                ->process((string) $file['tmp_name'], (string) $file['name'], $this->draftDir(), null, $this->cropInput());
        } elseif ($this->req->input('media') !== '') {
            $image += $this->mediaImage($this->req->input('media'), $this->cropInput());
        }
        $this->inDraft(function (ContentStore $c) use ($id, $lang, $field, $image): void {
            $current = $c->read($id, $lang);
            if (!isset($image['src']) && !is_array(\Lou\Support\Arr::get($current['fields'] ?? [], $field))) {
                throw new LouException($this->tr('Choose an image to upload'));
            }
            $c->setImage($id, $lang, $field, $image + (isset($image['src']) ? [] : ['src' => (string) \Lou\Support\Arr::get($current['fields'], "$field.src")]));
        }, [$id, $lang, isset($image['src']) ? 'Image change' : 'Image description']);
        $this->db->audit('editor', 'image', "$id/$lang $field", $this->user());
        return $this->afterChange([], $id);
    }

    private function rPostMeta(): Response
    {
        [$id, $lang] = $this->pageParams();
        $meta = [];
        foreach (['title', 'description', 'menu_label', 'seo_title', 'noindex', 'nosearch', 'slug'] as $k) {
            if (array_key_exists($k, $this->req->post)) {
                $meta[$k] = $this->req->input($k);
            }
        }
        $this->inDraft(fn (ContentStore $c) => $c->setMeta($id, $lang, $meta, $this->role() === 'admin'), [$id, $lang, 'Page settings']);
        $this->db->audit('editor', 'meta', "$id/$lang " . implode(',', array_keys($meta)), $this->user());
        $site = Site::load($this->draft()->app());
        return $this->afterChange(['path' => $site->path($id, $lang)], $id);
    }

    /** Duplicate, delete or move one item of a list field (data-lou-item in the editor preview). */
    private function rPostItem(): Response
    {
        [$id, $lang] = $this->pageParams();
        $item = $this->req->input('item');
        $action = $this->req->input('action');
        $labels = ['duplicate' => 'Duplicate', 'delete' => 'Delete', 'up' => 'Move', 'down' => 'Move'];
        $result = ['index' => 0, 'skipped' => []];
        $this->inDraft(function (ContentStore $c) use ($id, $lang, $item, $action, &$result): void {
            $result = $c->itemAction($id, $lang, $item, $action);
        }, [$id, $lang, $labels[$action] ?? 'Change']);
        $this->db->audit('editor', 'item-' . $action, "$id/$lang $item", $this->user());
        $list = substr($item, 0, (int) strrpos($item, '.'));
        return $this->afterChange(['item' => $list . '.' . $result['index'], 'action' => $action, 'skipped' => $result['skipped']], $id);
    }

    private function rPostUndo(): Response
    {
        return $this->undoRedo(true);
    }

    private function rPostRedo(): Response
    {
        return $this->undoRedo(false);
    }

    private function undoRedo(bool $undo): Response
    {
        [$id] = $this->pageParams();
        $h = new EditHistory($this->app, $this->draft());
        $this->draft()->rebase();
        $done = $undo ? $h->undo($id) : $h->redo($id);
        $this->db->audit('editor', $undo ? 'undo' : 'redo', "$id/{$done['lang']} {$done['label']}", $this->user());
        $done['label'] = $this->tr($done['label']);
        return $this->afterChange(['done' => $done], $id);
    }

    /** Copy a repeatable page (e.g. a job ad) in the draft and open the copy in the editor. */
    private function rPostPageDuplicate(): Response
    {
        $id = $this->req->input('page');
        $new = '';
        $this->inDraft(function (ContentStore $c) use ($id, &$new): void {
            $new = $c->duplicatePage($id);
        });
        $this->db->audit('editor', 'duplicate', "$id → $new", $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return Response::redirect($this->self() . '?r=edit&page=' . rawurlencode($new) . '&lang=' . rawurlencode($this->editLang(Site::load($this->draft()->app()))));
    }

    /** Delete a repeatable page in the draft; it goes live through review and publish like any edit. */
    private function rPostPageDelete(): Response
    {
        $id = $this->req->input('page');
        $this->inDraft(fn (ContentStore $c) => $c->deletePage($id));
        $this->db->audit('editor', 'delete', $id, $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->done('pages', $this->tr('The page was deleted in your draft. It disappears from the site when your changes are published.'));
    }

    /** The next undo/redo steps of a page, labelled in the admin language (labels: see inDraft() callers). */
    private function historyState(string $page): array
    {
        return array_map(fn (?string $l) => $l === null ? null : $this->tr($l), (new EditHistory($this->app, $this->draft()))->state($page));
    }

    private function afterChange(array $extra = [], ?string $page = null): Response
    {
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        if ($page !== null) {
            $extra['history'] = $this->historyState($page);
        }
        return Response::json(200, ['ok' => true, 'draft' => $this->draft()->hasChanges()] + $extra);
    }

    // ---------------------------------------------------------------- collections (SPEC 4.1, 8)

    /** Collections and taxonomies as this person sees them (their draft). */
    private function collectionsInDraft(): Collections
    {
        $app = $this->draft()->app();
        return Collections::load($app->siteDir, $app->config['languages']);
    }

    private function collectionParam(Collections $c): Collection
    {
        $id = (string) ($this->req->query['collection'] ?? $this->req->post['collection'] ?? '');
        return $c->collection($id) ?? throw new LouException($this->tr('There is no collection “{name}”.', ['name' => $id]));
    }

    /** Where an entry stands: in my draft, waiting for review, or live (and whether it is new). */
    private function entryStates(): array
    {
        $d = $this->draft();
        $s = Workspace::staging($this->app);
        $dirs = static function (array $files): array {
            $out = [];
            foreach ($files as $f) {
                if (preg_match('#^content/entries/([^/]+/[^/]+)/#', $f, $m)) {
                    $out[$m[1]] = true;
                }
            }
            return $out;
        };
        return ['draft' => $d->exists() ? $dirs($d->changedFiles()) : [], 'staging' => $s->exists() ? $dirs($s->changedFiles()) : []];
    }

    /** The menu entries for each collection (see views/_menu.php). @return list<array{id: string, label: string, singular: string, taxonomies: array<string, string>}> */
    private function collectionMenu(): array
    {
        try {
            $c = $this->collectionsInDraft();
        } catch (LouException) {
            return []; // a broken definition: the Pages and Review screens say what is wrong
        }
        $lang = $this->i18n()->lang;
        $out = [];
        foreach ($c->collections() as $col) {
            $tax = [];
            foreach ($col->taxonomies as $t) {
                $tax[$t] = Collection::in($c->taxonomy($t)->label, $lang);
            }
            $out[] = ['id' => $col->id, 'label' => Collection::in($col->label, $lang), 'singular' => Collection::in($col->singular, $lang), 'taxonomies' => $tax];
        }
        return $out;
    }

    private function rGetEntries(): Response
    {
        $this->draft()->rebase();
        $app = $this->draft()->app();
        $c = $this->collectionsInDraft();
        $col = $this->collectionParam($c);
        $langs = $app->config['languages'];
        $lang = $this->editLangFor($langs);
        $term = (string) ($this->req->query['term'] ?? '');
        $q = mb_strtolower(trim((string) ($this->req->query['q'] ?? '')));
        $ids = [];
        foreach ([$lang, ...$langs] as $l) {
            foreach ($c->entries($col->id, $l) as $e) {
                $ids[$e->id] ??= true;
            }
        }
        try {
            $site = Site::load($app);
        } catch (LouException $ex) {
            $site = null;
            $siteError = $this->trError($ex);
        }
        $states = $this->entryStates();
        $sortField = ltrim($col->sort, '-');
        $rows = [];
        foreach (array_keys($ids) as $id) {
            $id = (string) $id; // PHP turns digit-only keys ("10") into ints
            $tr = [];
            foreach ($langs as $l) {
                if (($e = $c->entry($col->id, $id, $l)) !== null) {
                    $tr[$l] = $e;
                }
            }
            $main = $tr[$lang] ?? reset($tr);
            if ($term !== '' && !in_array(explode(':', $term, 2)[1] ?? '', $main->terms[explode(':', $term, 2)[0]] ?? [], true)) {
                continue;
            }
            if ($q !== '' && !str_contains(mb_strtolower(implode(' ', array_map(fn ($e) => $e->title, $tr)) . ' ' . $id), $q)) {
                continue;
            }
            $key = "{$col->id}/$id";
            $rows[] = ['id' => $id, 'main' => $main, 'translations' => $tr,
                'sort' => in_array($sortField, ['title', 'order'], true) ? null : ($main->fields[$sortField] ?? null),
                'state' => isset($states['draft'][$key]) ? 'draft' : (isset($states['staging'][$key]) ? 'staging' : 'live'),
                'new' => !is_dir($this->app->siteDir . "/content/entries/$key"),
                'url' => $site?->entryPage($main) !== null ? $site->path($key, $main->lang) : null];
        }
        // the manual order, where something shows it: the collection sorts by order, or a list page does
        $manual = ltrim($col->sort, '-') === 'order';
        foreach ($site?->allPages() ?? [] as $p) {
            $spec = $p->kind === Page::KIND_PAGE ? $site->listSpec($p) : null;
            $manual = $manual || ($spec !== null && $spec['collection'] === $col->id && $spec['sort'] === 'order');
        }
        $reorder = null;
        if ($manual && $term === '' && $q === '') {
            $list = $c->entries($col->id, $lang);
            Collections::sort($list, 'order');
            $reorder = ['collection' => $col->id, 'entries' => array_column(array_map(fn ($e) => ['id' => $e->id, 'title' => $e->title], $list), 'title', 'id')];
        }
        $perPage = 50;
        $page = max(1, (int) ($this->req->query['p'] ?? 1));
        $terms = [];
        foreach ($col->taxonomies as $t) {
            $terms[$t] = ['label' => Collection::in($c->taxonomy($t)->label, $this->i18n()->lang), 'terms' => $c->terms($t, $lang)];
        }
        return $this->page(Collection::in($col->label, $this->i18n()->lang), 'entries', [
            'collection' => $col, 'label' => Collection::in($col->label, $this->i18n()->lang), 'singular' => Collection::in($col->singular, $this->i18n()->lang),
            'rows' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'total' => count($rows), 'pageNo' => $page, 'pages' => max(1, (int) ceil(count($rows) / $perPage)),
            'languages' => $langs, 'lang' => $lang, 'term' => $term, 'q' => (string) ($this->req->query['q'] ?? ''), 'terms' => $terms,
            'sortField' => in_array($sortField, ['title', 'order'], true) ? null : $sortField,
            'sortLabel' => isset($col->fields->defs[$sortField]) ? Fields::label($col->fields->defs[$sortField], $sortField, $this->i18n()->lang) : '',
            'siteError' => $siteError ?? null, 'uiLang' => $this->i18n()->lang, 'reorder' => $reorder,
        ]);
    }

    /** The content language for a screen: ?lang=, else the person's editor language, else the default. */
    private function editLangFor(array $langs): string
    {
        $lang = (string) ($this->req->query['lang'] ?? '');
        if (in_array($lang, $langs, true)) {
            return $lang;
        }
        $pref = $this->prefs()->editLang;
        return in_array($pref, $langs, true) ? $pref : (string) $this->app->config['default_language'];
    }

    private function rGetEntry(): Response
    {
        $this->draft()->rebase();
        $app = $this->draft()->app();
        $c = $this->collectionsInDraft();
        $col = $this->collectionParam($c);
        $langs = $app->config['languages'];
        $lang = $this->editLangFor($langs);
        $id = (string) ($this->req->query['id'] ?? '');
        $data = null;
        $shared = [];
        if ($id !== '') {
            $dir = $app->siteDir . "/content/entries/{$col->id}/" . (preg_match(Collections::ID_RE, $id) ? $id : '-');
            if (!is_dir($dir)) {
                throw new LouException($this->tr('There is no entry “{id}” in this collection.', ['id' => $id]));
            }
            $data = is_file("$dir/$lang.json") ? Fs::readJson("$dir/$lang.json") : null;
            $shared = is_file("$dir/shared.json") ? Fs::readJson("$dir/shared.json") : [];
            $existing = array_values(array_filter($langs, fn ($l) => is_file("$dir/$l.json")));
            // a missing language starts as a copy of the default language (or the first there is), to translate
            if ($data === null && $existing !== []) {
                $from = in_array($app->config['default_language'], $existing, true) ? $app->config['default_language'] : $existing[0];
                $data = Fs::readJson("$dir/$from.json");
                unset($data['slug']);
                $copiedFrom = $from;
            }
        }
        $fields = $data['fields'] ?? [];
        try {
            $site = Site::load($app);
        } catch (LouException) {
            $site = null;
        }
        $pages = [];
        foreach ($site?->allPages() ?? [] as $p) {
            if ($p->kind === Page::KIND_PAGE && $p->lang === $lang && !$p->isSpecial()) {
                $pages[$p->id] = $p->title;
            }
        }
        $linked = [];
        foreach ($col->fields->defs as $def) {
            $this->linkedCollections($def, $c, $lang, $linked);
        }
        $terms = [];
        foreach ($col->taxonomies as $t) {
            $tax = $c->taxonomy($t);
            $terms[$t] = ['label' => Collection::in($tax->label, $this->i18n()->lang), 'terms' => $c->terms($t, $lang), 'nested' => $tax->nested];
        }
        $label = Collection::in($col->singular, $this->i18n()->lang);
        return $this->page($id === '' ? $this->tr('New: {type}', ['type' => $label]) : $this->tr('Edit: {title}', ['title' => (string) ($data['title'] ?? $id)]), 'entry', [
            'collection' => $col, 'collectionLabel' => Collection::in($col->label, $this->i18n()->lang), 'singular' => $label,
            'id' => $id, 'lang' => $lang, 'languages' => $langs, 'data' => $data ?? [], 'fields' => $fields, 'shared' => $shared,
            'copiedFrom' => $copiedFrom ?? null, 'existing' => $existing ?? [], 'pages' => $pages, 'linked' => $linked, 'terms' => $terms,
            'canSlug' => $this->role() === 'admin', 'uiLang' => $this->i18n()->lang,
            'url' => $id !== '' && $site?->page("{$col->id}/$id", $lang) !== null ? $site->path("{$col->id}/$id", $lang) : null,
            'assets' => Previews::urlPrefix($this->app, (new Previews($this->app))->editor($this->owner())),
            'history' => $id !== '' ? $this->historyState("{$col->id}/$id") : null,
        ]);
    }

    /** Saves the manual order of a collection's entries (the reorder list on the entry list and in the editor). */
    private function rPostEntryOrder(): Response
    {
        $col = $this->collectionParam($this->collectionsInDraft());
        $ids = is_array($this->req->post['ids'] ?? null) ? array_values(array_map('strval', $this->req->post['ids'])) : [];
        $page = $this->req->input('page');
        $this->inDraft(fn () => (new EntryTools($this->draft()))->reorder(['collection' => $col->id, 'ids' => $ids]),
            $page !== '' ? [$page, $this->req->input('lang') ?: (string) $this->app->config['default_language'], 'Order of the list'] : null);
        $this->db->audit('editor', 'entry-order', $col->id, $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        $back = $page !== '' ? ['r' => 'edit', 'page' => $page, 'lang' => $this->req->input('lang')] : ['r' => 'entries', 'collection' => $col->id];
        return $this->doneAt(http_build_query($back, '', '&', PHP_QUERY_RFC3986), $this->tr('The new order is saved in your draft.'));
    }

    /** The order setting of a page that lists entries (page editor → List). */
    private function rPostListSort(): Response
    {
        [$id, $lang] = $this->pageParams();
        $site = Site::load($this->draft()->app());
        $page = $site->page($id, $lang);
        $spec = $page !== null ? $site->listSpec($page) : null;
        if ($page === null || $page->kind !== Page::KIND_PAGE || $spec === null || $spec['collection'] === '') {
            throw new LouException($this->tr('This page lists no entries'));
        }
        $sort = $this->req->input('sort');
        $col = $site->collections()->collection($spec['collection']);
        if ($col === null || !array_key_exists($sort, self::sortChoices($col))) {
            throw new LouException($this->tr('Invalid sort order'));
        }
        $this->inDraft(fn (ContentStore $c) => $c->setListSort($id, $sort), [$id, $lang, 'Order of the list']);
        $this->db->audit('editor', 'list-sort', "$id $sort", $this->user());
        return $this->doneAt(http_build_query(['r' => 'edit', 'page' => $id, 'lang' => $lang], '', '&', PHP_QUERY_RFC3986),
            $this->tr('Saved to your draft. It goes live once it is published on the Review page.'));
    }

    /**
     * The orders an editor can pick for a list of a collection's entries: sort value => kind (views/_list-order.php
     * names them). '' is the collection's own order; newest/oldest first use its date field; "order" is manual.
     * @return array<string, string>
     */
    public static function sortChoices(Collection $col): array
    {
        $out = ['' => 'default'];
        if (($date = $col->dateField()) !== null) {
            $out["-$date"] = 'newest';
            $out[$date] = 'oldest';
        }
        return $out + ['title' => 'az', '-title' => 'za', 'order' => 'manual'];
    }

    /** What the editor's "Order of the list" panel needs for a page that lists a collection, or null. */
    private function listPanel(Site $site, Page $page): ?array
    {
        $spec = $page->kind === Page::KIND_PAGE ? $site->listSpec($page) : null;
        $col = $spec !== null && $spec['collection'] !== '' ? $site->collections()->collection($spec['collection']) : null;
        if ($col === null) {
            return null;
        }
        $sort = array_key_exists($spec['sort'], self::sortChoices($col)) ? $spec['sort'] : '';
        $manual = ($sort === '' ? $col->sort : $sort) === 'order';
        $entries = [];
        if ($manual) {
            foreach ($site->collections()->query($col->id, $page->lang, '', [], 'order') as $e) {
                $entries[$e->id] = $e->title;
            }
        }
        return ['collection' => $col->id, 'label' => Collection::in($col->label, $this->i18n()->lang), 'sort' => $spec['sort'],
            'choices' => self::sortChoices($col), 'manual' => $manual, 'entries' => $entries];
    }

    /** The page fields form: a form built from fields/<template>.json for a page with that template. */
    private function rGetPageFields(): Response
    {
        $this->draft()->rebase();
        [$site, $page, $schema] = $this->schemaPage((string) ($this->req->query['page'] ?? ''), (string) ($this->req->query['lang'] ?? ''));
        $c = $site->collections();
        $pages = [];
        foreach ($site->allPages() as $p) {
            if ($p->kind === Page::KIND_PAGE && $p->lang === $page->lang && !$p->isSpecial()) {
                $pages[$p->id] = $p->title;
            }
        }
        $linked = [];
        foreach ($schema->defs as $def) {
            $this->linkedCollections($def, $c, $page->lang, $linked);
        }
        $data = (new ContentStore($this->draft()->app()))->read($page->id, $page->lang);
        return $this->page($this->tr('Fields: {title}', ['title' => $page->title]), 'page-fields', [
            'pageId' => $page->id, 'pageTitle' => $page->title, 'lang' => $page->lang, 'languages' => array_keys($site->translations($page->id)),
            'schema' => $schema, 'fields' => is_array($data['fields'] ?? null) ? $data['fields'] : [], 'pages' => $pages, 'linked' => $linked,
            'uiLang' => $this->i18n()->lang, 'template' => $page->template,
            'assets' => Previews::urlPrefix($this->app, (new Previews($this->app))->editor($this->owner())),
        ]);
    }

    private function rPostPageFields(): Response
    {
        [, $page, $schema] = $this->schemaPage($this->req->input('page'), $this->req->input('lang'));
        $form = new EntryForm($this->req->files, function (array $file, ?array $crop = null): ?array {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                return null;
            }
            if ($file['error'] !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            return $this->images()
                ->process((string) $file['tmp_name'], (string) $file['name'], $this->draftDir(), null, $crop);
        }, $this->fileUploader(), $this->mediaPicker());
        $values = $form->values($schema->defs, is_array($this->req->post['f'] ?? null) ? $this->req->post['f'] : []);
        $this->inDraft(fn (ContentStore $cs) => $cs->setFields($page->id, $page->lang, $values, $schema), [$page->id, $page->lang, 'Page fields']);
        $this->db->audit('editor', 'page-fields', "{$page->id}/{$page->lang}", $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt(http_build_query(['r' => 'page-fields', 'page' => $page->id, 'lang' => $page->lang], '', '&', PHP_QUERY_RFC3986),
            $this->tr('Saved to your draft. It goes live once it is published on the Review page.'));
    }

    /**
     * A page of the person's draft whose template has a field schema.
     * @return array{0: Site, 1: Page, 2: Fields}
     */
    private function schemaPage(string $id, string $lang): array
    {
        $site = Site::load($this->draft()->app());
        $page = $site->page($id, $lang);
        if ($page === null || $page->kind !== Page::KIND_PAGE) {
            throw new LouException($this->tr('Invalid page or language'));
        }
        $schema = $site->collections()->pageFields($page->template)
            ?? throw new LouException($this->tr('This page has no field list. Its fields are changed on the page itself.'));
        return [$site, $page, $schema];
    }

    /** Entries of the collections that entry fields link to (for their pickers), by collection id. */
    private function linkedCollections(array $def, Collections $c, string $lang, array &$out): void
    {
        if ($def['type'] === 'entry' && !isset($out[$def['collection']])) {
            $out[$def['collection']] = [];
            foreach ($c->entries($def['collection'], $lang) as $e) {
                $out[$def['collection']][$e->id] = $e->title;
            }
        }
        foreach ($def['fields'] ?? [] as $sub) {
            $this->linkedCollections($sub, $c, $lang, $out);
        }
    }

    private function rPostEntry(): Response
    {
        $c = $this->collectionsInDraft();
        $col = $this->collectionParam($c);
        $lang = $this->req->input('lang');
        if (!in_array($lang, $this->app->config['languages'], true)) {
            throw new LouException($this->tr('Invalid page or language'));
        }
        $id = $this->req->input('id');
        $form = new EntryForm($this->req->files, function (array $file, ?array $crop = null): ?array {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                return null;
            }
            if ($file['error'] !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            return $this->images()
                ->process((string) $file['tmp_name'], (string) $file['name'], $this->draftDir(), null, $crop);
        }, $this->fileUploader(), $this->mediaPicker());
        $posted = is_array($this->req->post['f'] ?? null) ? $this->req->post['f'] : [];
        $sharedNames = array_flip($col->fields->sharedNames());
        $own = $form->values(array_diff_key($col->fields->defs, $sharedNames), $posted);
        $sharedValues = $form->values(array_intersect_key($col->fields->defs, $sharedNames), $posted);
        $language = ['title' => $this->req->input('title'), 'fields' => $own];
        foreach (['description', 'seo_title'] as $k) {
            $language[$k] = trim($this->req->input($k)) === '' ? null : trim($this->req->input($k));
        }
        $language['noindex'] = $this->req->input('noindex') === '1' ? true : null;
        if ($this->role() === 'admin' && trim($this->req->input('slug')) !== '') {
            $language['slug'] = trim($this->req->input('slug'));
        }
        $shared = ['fields' => $sharedValues];
        if ($col->taxonomies !== []) {
            $terms = [];
            foreach ($col->taxonomies as $t) {
                $picked = $this->req->post['terms'][$t] ?? [];
                $terms[$t] = is_array($picked) ? array_values(array_filter(array_map('strval', $picked))) : [];
            }
            $shared['terms'] = $terms;
        }
        if (array_key_exists('order', $this->req->post)) {
            $shared['order'] = trim($this->req->input('order')) === '' ? null : (int) $this->req->input('order');
        }
        $args = ['collection' => $col->id, 'languages' => [$lang => $language], 'shared' => $shared] + ($id !== '' ? ['id' => $id] : []);
        $result = null;
        $this->inDraft(function () use ($args, &$result): void {
            $result = (new EntryTools($this->draft()))->save($args);
        }, $id !== '' ? ["{$col->id}/$id", $lang, 'Entry form'] : null);
        $this->db->audit('editor', 'entry', "{$col->id}/{$result['id']}/$lang", $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt(http_build_query(['r' => 'entry', 'collection' => $col->id, 'id' => $result['id'], 'lang' => $lang], '', '&', PHP_QUERY_RFC3986),
            $result['created'] ? $this->tr('Created in your draft. It goes live once it is published on the Review page.')
                : $this->tr('Saved to your draft. It goes live once it is published on the Review page.'));
    }

    private function rPostEntryDelete(): Response
    {
        $col = $this->collectionParam($this->collectionsInDraft());
        $id = $this->req->input('id');
        $this->inDraft(fn () => (new EntryTools($this->draft()))->delete(['collection' => $col->id, 'id' => $id]));
        $this->db->audit('editor', 'entry-delete', "{$col->id}/$id", $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt('r=entries&collection=' . rawurlencode($col->id),
            $this->tr('Deleted in your draft. It disappears from the site when your changes are published.'));
    }

    /** Copies an entry in every language, with "(2)" added to the titles and "-2" to the slugs, and opens the copy. */
    private function rPostEntryDuplicate(): Response
    {
        $col = $this->collectionParam($this->collectionsInDraft());
        $id = $this->req->input('id');
        $new = null;
        $this->inDraft(function () use ($col, $id, &$new): void {
            $tools = new EntryTools($this->draft());
            $src = $tools->get(['collection' => $col->id, 'id' => $id]);
            $root = $this->draft()->app()->siteDir . "/content/entries/{$col->id}";
            $base = preg_replace('/-\d+$/', '', $id) ?? $id;
            for ($n = 2; is_dir("$root/$base-$n"); $n++) {
            }
            $languages = [];
            foreach ($src['languages'] as $l => $d) {
                $d['title'] = trim((string) ($d['title'] ?? '')) . " ($n)";
                $d['slug'] = (preg_replace('/-\d+$/', '', (string) ($d['slug'] ?? $base)) ?? $base) . "-$n";
                $languages[$l] = $d;
            }
            $new = $tools->save(['collection' => $col->id, 'id' => "$base-$n", 'languages' => $languages, 'shared' => $src['shared'] ?? []])['id'];
        });
        $this->db->audit('editor', 'entry-duplicate', "{$col->id}/$id → $new", $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt('r=entry&collection=' . rawurlencode($col->id) . '&id=' . rawurlencode((string) $new),
            $this->tr('Copied in your draft. Change the copy and publish it on the Review page.'));
    }

    private function taxonomyParam(Collections $c): Taxonomy
    {
        $id = (string) ($this->req->query['taxonomy'] ?? $this->req->post['taxonomy'] ?? '');
        return $c->taxonomy($id) ?? throw new LouException($this->tr('There is no taxonomy “{name}”.', ['name' => $id]));
    }

    /** Whether this person may add and rename terms (editors and admins; contributors when the taxonomy allows it). */
    private function canEditTerms(Taxonomy $tax): bool
    {
        return Users::atLeast($this->role(), 'editor') || $tax->editorsAddTerms;
    }

    private function rGetTerms(): Response
    {
        $this->draft()->rebase();
        $app = $this->draft()->app();
        $c = $this->collectionsInDraft();
        $tax = $this->taxonomyParam($c);
        $langs = $app->config['languages'];
        $ids = [];
        foreach ($langs as $l) {
            foreach ($c->terms($tax->id, $l) as $t) {
                $ids[$t->id] ??= true;
            }
        }
        $rows = [];
        foreach (array_keys($ids) as $id) {
            $id = (string) $id; // PHP turns digit-only keys ("10") into ints
            $row = ['id' => $id, 'names' => [], 'slugs' => [], 'parent' => null, 'count' => 0];
            foreach ($langs as $l) {
                if (($t = $c->term($tax->id, $id, $l)) !== null) {
                    $row['names'][$l] = $t->name;
                    $row['slugs'][$l] = $t->slug;
                    $row['parent'] ??= $t->parent;
                    $row['count'] = max($row['count'], count($c->withTerm($tax->id, $id, $l)));
                }
            }
            $rows[] = $row;
        }
        $used = [];
        foreach ($c->collections() as $col) {
            if (in_array($tax->id, $col->taxonomies, true)) {
                $used[$col->id] = Collection::in($col->label, $this->i18n()->lang);
            }
        }
        return $this->page(Collection::in($tax->label, $this->i18n()->lang), 'terms', [
            'taxonomy' => $tax, 'label' => Collection::in($tax->label, $this->i18n()->lang), 'rows' => $rows, 'languages' => $langs,
            'canEdit' => $this->canEditTerms($tax), 'canDelete' => Users::atLeast($this->role(), 'editor'), 'usedBy' => $used,
            'back' => (string) ($this->req->query['collection'] ?? array_key_first($used) ?? ''),
        ]);
    }

    private function rPostTerms(): Response
    {
        $c = $this->collectionsInDraft();
        $tax = $this->taxonomyParam($c);
        if (!$this->canEditTerms($tax)) {
            throw new LouException($this->tr('Only editors and administrators can change these terms.'));
        }
        $langs = $this->app->config['languages'];
        $terms = [];
        foreach (is_array($this->req->post['t'] ?? null) ? $this->req->post['t'] : [] as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $entry = [];
            foreach ($langs as $l) {
                $name = trim((string) ($row['name'][$l] ?? ''));
                $slug = trim((string) ($row['slug'][$l] ?? ''));
                if ($name !== '') {
                    $entry[$l] = ['name' => $name] + ($slug !== '' ? ['slug' => $slug] : []);
                }
            }
            if ($tax->nested && array_key_exists('parent', $row)) {
                $entry['parent'] = (string) $row['parent'] === '' ? null : (string) $row['parent'];
            }
            if (count(array_intersect_key($entry, array_flip($langs))) > 0) {
                $terms[(string) $id] = $entry;
            }
        }
        // the "add a term" row: its id comes from the first name given
        $add = is_array($this->req->post['add'] ?? null) ? $this->req->post['add'] : [];
        $first = '';
        $entry = [];
        foreach ($langs as $l) {
            $name = trim((string) ($add['name'][$l] ?? ''));
            if ($name !== '') {
                $entry[$l] = ['name' => $name];
                $first = $first !== '' ? $first : $name;
            }
        }
        if ($first !== '') {
            $newId = \Lou\Support\Str::slug($first, 'term');
            for ($base = $newId, $n = 2; isset($terms[$newId]) || $this->termExists($c, $tax, $newId); $n++) {
                $newId = "$base-$n";
            }
            if ($tax->nested && (string) ($add['parent'] ?? '') !== '') {
                $entry['parent'] = (string) $add['parent'];
            }
            $terms[$newId] = $entry;
        }
        $delete = [];
        if (Users::atLeast($this->role(), 'editor')) {
            $delete = array_values(array_map('strval', array_keys(array_filter(is_array($this->req->post['delete'] ?? null) ? $this->req->post['delete'] : []))));
            $terms = array_diff_key($terms, array_flip($delete));
        }
        if ($terms === [] && $delete === []) {
            return $this->doneAt('r=terms&taxonomy=' . rawurlencode($tax->id), $this->tr('Nothing changed.'));
        }
        $this->inDraft(fn () => (new EntryTools($this->draft()))->saveTerms(['taxonomy' => $tax->id, 'terms' => $terms, 'delete' => $delete]));
        $this->db->audit('editor', 'terms', $tax->id, $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt('r=terms&taxonomy=' . rawurlencode($tax->id), $this->tr('Saved to your draft. It goes live once it is published on the Review page.'));
    }

    private function termExists(Collections $c, Taxonomy $tax, string $id): bool
    {
        foreach ($this->app->config['languages'] as $l) {
            if ($c->term($tax->id, $id, $l) !== null) {
                return true;
            }
        }
        return false;
    }

    // ---------------------------------------------------------------- drafts, staging, publishing

    private function owner(): string
    {
        return 'user:' . $this->user();
    }

    private function draft(): Workspace
    {
        return Workspace::draft($this->app, $this->owner());
    }

    /** The draft's site dir, opening the draft first. */
    private function draftDir(): string
    {
        $d = $this->draft();
        $d->open();
        return $d->siteDir();
    }

    /**
     * Run a ContentStore write against the user's draft.
     * $undo: [page id, lang, label] records the change for the editor's undo/redo.
     */
    private function inDraft(callable $fn, ?array $undo = null): void
    {
        $d = $this->draft();
        $d->open();
        $history = $undo ? new EditHistory($this->app, $d) : null;
        $before = $history?->snapshot((string) $undo[0]) ?? [];
        try {
            $fn(new ContentStore($d->app()));
            $d->touch();
            $history?->record((string) $undo[0], (string) $undo[1], (string) $undo[2], $before, $history->snapshot((string) $undo[0]));
        } finally {
            if (!$d->hasChanges()) {
                $d->discard();
            }
        }
    }

    // ---------------------------------------------------------------- media (SPEC 8, Media)

    /** Files larger than this are not sent through the admin (it reads them into memory): previews use the live file. */
    private const MEDIA_FILE_MAX = 32 * 1024 * 1024;

    /** The Media library of this person's draft (or of what they see, when they have no draft yet). */
    private function media(bool $write = false): MediaLibrary
    {
        $dir = $write ? $this->draftDir() : $this->draft()->app()->siteDir;
        return new MediaLibrary($dir, $this->app->siteDir);
    }

    /** Media: every uploaded file (and the theme's images), by type and folder, with how often each is used. */
    private function rGetMedia(): Response
    {
        $this->draft()->rebase();
        $lib = $this->media();
        $q = $this->req->query;
        $type = (string) ($q['type'] ?? '');
        $type = in_array($type, [...MediaLibrary::TYPES, ':unused'], true) ? $type : '';
        $folder = (string) ($q['folder'] ?? '');
        $folders = $lib->folders();
        if (!in_array($folder, ['', ':theme', ':none', ...$folders], true)) {
            $folder = '';
        }
        $sort = in_array($q['sort'] ?? '', ['new', 'old', 'name', 'size'], true) ? (string) $q['sort'] : 'new';
        $all = $lib->withUsage($lib->items());
        $inFolder = $lib->filter($all, '', $folder, '', $sort);
        $items = $lib->filter($inFolder, $type, $folder, (string) ($q['q'] ?? ''), $sort);
        return $this->page($this->tr('Media'), 'media', [
            'items'        => $items,
            'counts'       => MediaLibrary::counts($inFolder),
            'unused'       => count(array_filter($inFolder, fn ($i) => $i['uses'] === 0)),
            'unusedUploads' => count(array_filter($all, fn ($i) => $i['uses'] === 0 && !$i['theme'])),
            'total'        => count($inFolder),
            'folders'      => $folders,
            'folderCounts' => $lib->folderCounts($all),
            'uploadCount'  => count(array_filter($all, fn ($i) => !$i['theme'])),
            'looseCount'   => count(array_filter($all, fn ($i) => !$i['theme'] && $i['folder'] === '')),
            'themeCount'   => count(array_filter($all, fn ($i) => $i['theme'])),
            'type'         => $type,
            'folder'       => $folder,
            'sort'         => $sort,
            'q'            => (string) ($q['q'] ?? ''),
            'view'         => ($q['view'] ?? '') === 'list' ? 'list' : 'grid',
            'maxUpload'    => (string) ini_get('upload_max_filesize'),
            'accept'       => $this->mediaAccept(),
        ]);
    }

    /** One file: preview, address, size, where it is used, and replace, move or delete it. */
    private function rGetMediaItem(): Response
    {
        $this->draft()->rebase();
        $lib = $this->media();
        $item = $lib->item((string) ($this->req->query['src'] ?? ''));
        if ($item === null) {
            throw new LouException($this->tr('No such file'));
        }
        return $this->page($item['name'], 'media-item', [
            'item'    => $item,
            'uses'    => $this->mediaUses($lib->usage($item['src'])),
            'folders' => $lib->folders(),
            'live'    => is_file($this->app->siteDir . $item['src']),
            'liveUrl' => rtrim($this->app->siteUrl($this->req), '/') . $item['src'],
            'accept'  => $item['type'] === 'image' ? 'image/jpeg,image/png,image/webp,image/gif' : '.' . $item['ext'],
            'maxUpload' => (string) ini_get('upload_max_filesize'),
        ]);
    }

    /**
     * The file itself, from this person's draft (thumbnails and previews of files that aren't live yet).
     * Only files of the library, with a fixed type per extension, never sniffed; anything but images, video,
     * audio and PDFs is a download.
     */
    private function rGetMediaFile(): Response
    {
        $lib = $this->media();
        $item = $lib->item((string) ($this->req->query['src'] ?? ''));
        if ($item === null) {
            return Response::html(404, 'Not found');
        }
        if ($item['size'] > self::MEDIA_FILE_MAX) {
            return Response::html(413, 'Too large to show here');
        }
        $mime = MediaLibrary::mimeOf($item['src']);
        $inline = in_array($item['type'], ['image', 'video', 'audio', 'pdf'], true) && $item['ext'] !== 'svg';
        return new Response(200, (string) file_get_contents($lib->path($item['src'])), [
            'Content-Type'            => $item['ext'] === 'svg' ? 'application/octet-stream' : $mime,
            'Content-Disposition'     => ($inline ? 'inline' : 'attachment') . '; filename="' . $item['name'] . '"',
            'X-Content-Type-Options'  => 'nosniff',
            // Chrome's PDF viewer doesn't run in a sandbox; a PDF can't run the admin's scripts either way
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'" . ($item['type'] === 'pdf' ? '' : '; sandbox'),
            'Cache-Control'           => 'private, max-age=60',
        ]);
    }

    /**
     * For pickers (editor image dialog, field forms): the library's files of one kind as JSON.
     * type: image (also for galleries), video, file (anything but images), any.
     */
    private function rGetMediaList(): Response
    {
        $lib = $this->media();
        $kind = (string) ($this->req->query['type'] ?? 'any');
        $items = array_values(array_filter($lib->filter($lib->items(), '', ($this->req->query['folder'] ?? '') === ':theme' ? ':theme' : ''),
            fn (array $i): bool => match ($kind) {
                'image' => $i['type'] === 'image' && $i['ext'] !== 'svg',
                'video' => $i['type'] === 'video',
                'file'  => $i['type'] !== 'image',
                default => true,
            }));
        $self = $this->self();
        return Response::json(200, ['ok' => true, 'folders' => $lib->folders(), 'items' => array_map(fn (array $i): array => [
            'src' => $i['src'], 'name' => $i['name'], 'type' => $i['type'], 'ext' => $i['ext'], 'size' => $i['size'],
            'folder' => $i['folder'], 'width' => $i['width'], 'height' => $i['height'],
            'thumb' => $i['type'] === 'image' && $i['ext'] !== 'svg' ? $self . '?r=media-file&src=' . rawurlencode($i['src']) : null,
        ], $items)]);
    }

    /** Upload one or more files into the draft (images are resized and re-encoded, other files kept as they are). */
    private function rPostMediaUpload(): Response
    {
        $files = $this->uploadedFiles('files');
        if ($files === []) {
            throw new LouException($this->tr('Choose a file to upload'));
        }
        $folder = $this->req->input('folder');
        $dir = $this->draftDir();
        $lib = new MediaLibrary($dir, $this->app->siteDir);
        $added = [];
        $errors = [];
        foreach ($files as $f) {
            try {
                $added[] = $this->storeUpload($f['tmp_name'], $f['name'], $dir)['src'];
            } catch (LouException $e) {
                $errors[] = $f['name'] . ': ' . $this->trError($e);
            }
        }
        foreach ($added as $src) {
            $lib->added($src, $folder, gmdate('c', $this->time()));
        }
        $this->draft()->touch();
        if (!$this->draft()->hasChanges()) {
            $this->draft()->discard();
        }
        if ($added) {
            $this->db->audit('editor', 'media-upload', implode(', ', $added), $this->user());
        }
        if ($this->req->wantsJson()) {
            return Response::json($added ? 200 : 422, ['ok' => (bool) $added, 'added' => $added, 'errors' => $errors,
                'message' => $errors ? implode("\n", $errors) : $this->tr('Uploaded.')]);
        }
        $msg = $added ? $this->tr('Uploaded {n} file to your draft. Use it on a page, then submit it on the Review page.|Uploaded {n} files to your draft. Use them on a page, then submit them on the Review page.', ['n' => count($added)]) : '';
        if ($errors) {
            $msg = trim($msg . ' ' . $this->tr('Not uploaded:') . ' ' . implode('; ', $errors));
        }
        return $this->doneAt('r=media' . ($folder !== '' ? '&folder=' . rawurlencode($folder) : ''), $msg);
    }

    /** Replace a file with a new one at the same address, so every page that uses it shows the new one. */
    private function rPostMediaReplace(): Response
    {
        $files = $this->uploadedFiles('file');
        if ($files === []) {
            throw new LouException($this->tr('Choose a file to upload'));
        }
        $dir = $this->draftDir();
        $lib = new MediaLibrary($dir, $this->app->siteDir);
        $src = $lib->src($this->req->input('src'));
        $r = $this->storeUpload($files[0]['tmp_name'], $files[0]['name'], $dir, $src, $this->cropInput());
        $sized = isset($r['width'], $r['height']) ? $lib->updateDimensions($src, (int) $r['width'], (int) $r['height']) : [];
        $this->draft()->touch();
        $this->db->audit('editor', 'media-replace', $src, $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt('r=media-item&src=' . rawurlencode($src),
            $this->tr('Replaced in your draft. Its address stays the same, so every page that uses it shows the new file once it is published.')
            . ($sized ? ' ' . $this->tr('The image has a new size, so the pages that use it were updated too.') : ''));
    }

    /**
     * Crop an image of the library: as a new image next to it (the default, nothing else changes), or in place, so its
     * address stays the same and every page that shows it shows the cropped version.
     */
    private function rPostMediaCrop(): Response
    {
        $crop = $this->cropInput();
        if ($crop === null) {
            throw new LouException($this->tr('Draw the part of the picture to keep'));
        }
        $dir = $this->draftDir();
        $lib = new MediaLibrary($dir, $this->app->siteDir);
        $src = $lib->src($this->req->input('src'));
        if (MediaLibrary::typeOf($src) !== 'image' || str_ends_with(strtolower($src), '.svg')) {
            throw new LouException($this->tr('Choose an image from Media'));
        }
        if ($this->req->input('as') === 'replace') {
            $r = $this->images()->process($lib->path($src), basename($src), $dir, $src, $crop);
            $sized = $lib->updateDimensions($src, $r['width'], $r['height']);
            $msg = $this->tr('Cropped in your draft. Its address stays the same, so every page that uses it shows the cropped image once it is published.')
                . ($sized ? ' ' . $this->tr('The image has a new size, so the pages that use it were updated too.') : '');
        } else {
            $r = $this->images()->process($lib->path($src), $this->copyName($src), $dir, null, $crop);
            $item = $lib->item($src);
            $lib->added($r['src'], (string) ($item['folder'] ?? ''), gmdate('c', $this->time()));
            $msg = $this->tr('Saved the cropped part as a new image. The original is unchanged.');
            $src = $r['src'];
        }
        $this->draft()->touch();
        $this->db->audit('editor', 'media-crop', $src, $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt('r=media-item&src=' . rawurlencode($src), $msg);
    }

    /** Put files into a folder (folders only sort the Media page; addresses don't change). */
    private function rPostMediaMove(): Response
    {
        $srcs = $this->req->post['src'] ?? [];
        $srcs = array_values(array_filter(array_map('strval', is_array($srcs) ? $srcs : [$srcs])));
        if ($srcs === []) {
            throw new LouException($this->tr('Choose at least one file'));
        }
        $folder = $this->req->input('folder');
        $n = $this->media(true)->move($srcs, $folder);
        $this->draftDone();
        $msg = $folder === '' ? $this->tr('Took {n} file out of its folder.|Took {n} files out of their folders.', ['n' => $n])
            : $this->tr('Moved {n} file to {folder}.|Moved {n} files to {folder}.', ['n' => $n, 'folder' => $folder]);
        $back = $this->req->input('back');
        return $this->doneAt($back === 'item' ? 'r=media-item&src=' . rawurlencode($srcs[0]) : 'r=media' . ($folder !== '' ? '&folder=' . rawurlencode($folder) : ''), $msg);
    }

    /** Delete files from the draft. They stay on the live site until the change is published. */
    private function rPostMediaDelete(): Response
    {
        $srcs = $this->req->post['src'] ?? [];
        $srcs = array_values(array_filter(array_map('strval', is_array($srcs) ? $srcs : [$srcs])));
        if ($srcs === []) {
            throw new LouException($this->tr('Choose at least one file'));
        }
        $lib = $this->media(true);
        foreach ($srcs as $src) {
            $lib->delete($src);
        }
        $this->draftDone();
        $this->db->audit('editor', 'media-delete', implode(', ', $srcs), $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt('r=media', $this->tr('Deleted {n} file from your draft. It disappears from the site when your changes are published.|Deleted {n} files from your draft. They disappear from the site when your changes are published.', ['n' => count($srcs)]));
    }

    /** Add, rename or remove a (virtual) folder. */
    private function rPostMediaFolder(): Response
    {
        $lib = $this->media(true);
        $folder = $this->req->input('folder');
        switch ($this->req->input('action')) {
            case 'add':
                $path = $lib->addFolder($this->req->input('name'), $this->req->input('parent'));
                $msg = $this->tr('Folder {folder} added.', ['folder' => $path]);
                break;
            case 'rename':
                $path = $lib->renameFolder($folder, $this->req->input('name'));
                $msg = $this->tr('Folder renamed to {folder}.', ['folder' => $path]);
                break;
            case 'delete':
                $moved = $lib->deleteFolder($folder);
                $path = str_contains($folder, '/') ? substr($folder, 0, (int) strrpos($folder, '/')) : '';
                $msg = $this->tr('Folder {folder} removed. Its files were kept.', ['folder' => $folder]) . ($moved ? ' ' . $this->tr('{n} file moved up a level.|{n} files moved up a level.', ['n' => $moved]) : '');
                break;
            default:
                throw new LouException($this->tr('Unknown action'));
        }
        $this->draftDone();
        return $this->doneAt('r=media' . ($path !== '' ? '&folder=' . rawurlencode($path) : ''), $msg);
    }

    /** Clean up: the uploads nothing uses, ticked, to delete them in one go. */
    private function rGetMediaCleanup(): Response
    {
        $this->draft()->rebase();
        $lib = $this->media();
        $items = array_values(array_filter($lib->filter($lib->withUsage($lib->items()), ':unused', '', '', 'old'), fn ($i) => !$i['theme']));
        return $this->page($this->tr('Clean up unused files'), 'media-cleanup', [
            'items' => $items,
            'bytes' => array_sum(array_column($items, 'size')),
        ]);
    }

    /** Delete the ticked unused uploads. Each one is checked again, so a file that got used meanwhile is kept. */
    private function rPostMediaCleanup(): Response
    {
        $srcs = $this->req->post['src'] ?? [];
        $srcs = array_values(array_filter(array_map('strval', is_array($srcs) ? $srcs : [])));
        if ($srcs === []) {
            throw new LouException($this->tr('Choose at least one file'));
        }
        $lib = $this->media(true);
        $deleted = $kept = 0;
        foreach ($srcs as $src) {
            if (!MediaLibrary::isUpload($src) || $lib->item($src) === null || $lib->usage($src) !== []) {
                $kept++;
                continue;
            }
            $lib->delete($src);
            $deleted++;
        }
        $this->draftDone();
        if ($deleted) {
            $this->db->audit('editor', 'media-cleanup', "$deleted files", $this->user());
            (new Previews($this->app))->rebuild('draft:' . $this->owner());
        }
        return $this->doneAt('r=media', $this->tr('Deleted {n} unused file from your draft.|Deleted {n} unused files from your draft.', ['n' => $deleted])
            . ($kept ? ' ' . $this->tr('{n} file was kept, because it is in use now.|{n} files were kept, because they are in use now.', ['n' => $kept]) : '')
            . ' ' . $this->tr('Until you publish, you can bring them back on the Review page; after that, under History.'));
    }

    /**
     * For the field forms (EntryForm): a file picked from the Media library, checked against the field's kind.
     * @return \Closure(string, string): array
     */
    private function mediaPicker(): \Closure
    {
        return function (string $src, string $kind, ?array $crop = null): array {
            if ($kind === 'image') {
                return $this->mediaImage($src, $crop);
            }
            $item = $this->media()->item($src);
            if ($item === null || !MediaLibrary::isUpload($item['src']) || ($kind === 'video' ? $item['type'] !== 'video' : $item['type'] === 'image')) {
                throw new LouException($kind === 'video' ? $this->tr('Choose a video from Media') : $this->tr('Choose a file from Media'));
            }
            return ['src' => $item['src'], 'size' => $item['size'], 'type' => $item['ext']];
        };
    }

    /**
     * An image picked from the Media library, as an image field holds it. With a crop (ImageProcessor::crop()), the cut part
     * becomes a new upload, so other pages that show the original don't change.
     * @param array{0: float, 1: float, 2: float, 3: float}|null $crop
     * @return array{src: string, width: int, height: int}
     */
    private function mediaImage(string $src, ?array $crop = null): array
    {
        $item = $this->media()->item($src);
        if ($item === null || $item['type'] !== 'image' || $item['ext'] === 'svg' || $item['width'] === null) {
            throw new LouException($this->tr('Choose an image from Media'));
        }
        if ($crop !== null) {
            $dir = $this->draftDir();
            return $this->images()->process((new MediaLibrary($dir, $this->app->siteDir))->path($item['src']), $this->copyName($item['src']), $dir, null, $crop);
        }
        return ['src' => $item['src'], 'width' => (int) $item['width'], 'height' => (int) $item['height']];
    }

    /** The name a cropped copy is made from: the original's, without its random suffix (photo-1a2b3c4d.webp → photo.webp). */
    private function copyName(string $src): string
    {
        return preg_replace('/-[a-f0-9]{8}$/', '', pathinfo($src, PATHINFO_FILENAME)) . '.' . pathinfo($src, PATHINFO_EXTENSION);
    }

    private function images(): ImageProcessor
    {
        return new ImageProcessor((int) ($this->app->config['admin']['image_max_width'] ?? 1920));
    }

    /** The crop box's rectangle sent with an image form (the "crop" input), or null for the whole picture. */
    private function cropInput(): ?array
    {
        return ImageProcessor::crop($this->req->input('crop'));
    }

    /** Record a change made straight in the draft's files; drop the draft if nothing differs any more. */
    private function draftDone(): void
    {
        $d = $this->draft();
        $d->touch();
        if (!$d->hasChanges()) {
            $d->discard();
        }
    }

    /**
     * Store one uploaded file in $siteDir: images through ImageProcessor, everything else through FileUpload.
     * $replace: the address of a file to overwrite (same type).
     * @return array{src: string, width?: int, height?: int, size?: int}
     */
    private function storeUpload(string $tmp, string $name, string $siteDir, ?string $replace = null, ?array $crop = null): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $image = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
        if ($replace !== null) {
            $wasImage = MediaLibrary::typeOf($replace) === 'image';
            if ($wasImage !== $image || (!$image && strtolower(pathinfo($replace, PATHINFO_EXTENSION)) !== $ext)) {
                throw new LouException($this->tr('Replace it with a file of the same type, so its address stays the same'));
            }
            if (!$image && !MediaLibrary::isUpload($replace)) {
                throw new LouException($this->tr('Only uploaded files can be replaced'));
            }
        }
        if ($image) {
            return $this->images()->process($tmp, $name, $siteDir, $replace, $crop);
        }
        if (!isset(FileUpload::VIDEO[$ext]) && !isset(FileUpload::FILES[$ext])) {
            throw new LouException($this->tr('This type of file is not allowed'));
        }
        return (new FileUpload())->process($tmp, $name, $siteDir, isset(FileUpload::VIDEO[$ext]) ? 'video' : 'file', $replace);
    }

    /**
     * Uploaded files of a form field, as a list (one file or name[] with several).
     * @return list<array{tmp_name: string, name: string}>
     */
    private function uploadedFiles(string $field): array
    {
        $f = $this->req->files[$field] ?? null;
        if (!is_array($f)) {
            return [];
        }
        $list = [];
        if (is_array($f['name'] ?? null)) {
            foreach (array_keys($f['name']) as $k) {
                $list[] = ['name' => (string) $f['name'][$k], 'tmp_name' => (string) ($f['tmp_name'][$k] ?? ''), 'error' => (int) ($f['error'][$k] ?? UPLOAD_ERR_NO_FILE)];
            }
        } else {
            $list[] = ['name' => (string) ($f['name'] ?? ''), 'tmp_name' => (string) ($f['tmp_name'] ?? ''), 'error' => (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE)];
        }
        $out = [];
        foreach ($list as $one) {
            if ($one['error'] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($one['error'] !== UPLOAD_ERR_OK || !$this->isUploaded($one['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            $out[] = ['tmp_name' => $one['tmp_name'], 'name' => $one['name']];
        }
        return $out;
    }

    /** What the upload fields accept. */
    private function mediaAccept(): string
    {
        return implode(',', ['image/jpeg', 'image/png', 'image/webp', 'image/gif', ...array_map(fn ($e) => ".$e", array_keys(FileUpload::VIDEO + FileUpload::FILES))]);
    }

    /**
     * Where a file is used, for people: a name for each place and a link to change it when there is one.
     * @param list<string> $paths site files that mention it
     * @return list<array{label: string, href: ?string, kind: string}>
     */
    private function mediaUses(array $paths): array
    {
        $dir = $this->draft()->app()->siteDir;
        $tr = fn (string $s, array $v = []): string => $this->tr($s, $v);
        $out = [];
        foreach ($paths as $p) {
            $contents = is_file("$dir/$p") ? (string) file_get_contents("$dir/$p") : null;
            $href = null;
            if (preg_match('#^content/pages/([^/]+)/([a-z]{2})\.json$#', $p, $m)) {
                $href = '?r=edit&page=' . rawurlencode($m[1]) . '&lang=' . $m[2];
            } elseif (preg_match('#^content/entries/([^/]+)/([^/]+)/([a-z]{2})\.json$#', $p, $m)) {
                $href = '?r=entry&collection=' . rawurlencode($m[1]) . '&id=' . rawurlencode($m[2]) . '&lang=' . $m[3];
            } elseif (preg_match('#^content/entries/([^/]+)/([^/]+)/shared\.json$#', $p, $m)) {
                $href = '?r=entry&collection=' . rawurlencode($m[1]) . '&id=' . rawurlencode($m[2]);
            } elseif (preg_match('#^content/site/([a-z]{2})\.json$#', $p, $m)) {
                $href = '?r=site-details&lang=' . $m[1];
            } elseif ($p === CustomCss::FILE) {
                $href = '?r=custom-css';
            }
            $kind = match (true) {
                str_starts_with($p, 'templates/'), str_starts_with($p, 'assets/'), $p === CustomCss::FILE => 'theme',
                str_starts_with($p, 'content/')                                 => 'content',
                default                                                         => 'settings',
            };
            $out[] = ['label' => ChangeList::label($p, $contents, $tr), 'href' => $href, 'kind' => $kind, 'path' => $p];
        }
        return $out;
    }

    /** Draft → staging. */
    private function rPostSubmit(): Response
    {
        $d = $this->draft();
        $d->rebase();
        if (!$d->hasChanges()) {
            throw new LouException($this->tr('Your draft has no changes to submit.'));
        }
        $conflicts = $d->conflicts();
        if ($conflicts && $this->req->input('force') !== '1') {
            return $this->page($this->tr('Conflict'), 'conflict', ['conflicts' => $conflicts, 'summary' => $this->req->input('summary')], 409);
        }
        $files = $this->submitDraft($d, $this->req->input('summary'), $this->req->input('force') === '1', $ready);
        return $this->done('review', $this->tr('Submitted {n} change to staging.|Submitted {n} changes to staging.', ['n' => count($files)])
            . ($ready ? ' ' . $this->tr('The preview is ready.') : ''));
    }

    /**
     * Draft → staging, then build the staging preview straight away so the reviewer finds it ready, and refresh
     * the other previews (drafts show staging). $ready: whether the preview could be built.
     * @return list<string> the submitted files
     */
    private function submitDraft(Workspace $d, string $summary, bool $force, ?bool &$ready = null): array
    {
        $files = $d->apply($force);
        Workspace::staging($this->app)->addSubmission($this->owner(), $summary, $files);
        $previews = new Previews($this->app);
        $p = $previews->staging($this->app->siteUrl($this->req), $this->user());
        $previews->rebuild(null, $p ? [$p['token']] : []);
        $ready = $p !== null;
        $this->db->audit('editor', 'submit', implode(', ', $files), $this->user());
        return $files;
    }

    /** Throw away (some of) my draft: the given files, or all of it. */
    private function rPostRevert(): Response
    {
        $files = array_filter((array) ($this->req->post['files'] ?? []), 'is_string');
        $files ? $this->draft()->revert($files) : $this->draft()->discard();
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        $this->db->audit('editor', 'revert', $files ? implode(', ', $files) : 'all', $this->user());
        return $this->done('review', $files ? $this->tr('Undid {n} change in your draft.|Undid {n} changes in your draft.', ['n' => count($files)]) : $this->tr('Your draft was discarded.'));
    }

    private function rGetReview(): Response
    {
        $s = Workspace::staging($this->app);
        $mine = $this->draft();
        $mine->rebase();
        $drafts = [];
        foreach (Workspace::allDrafts($this->app) as $d) {
            if ($d->owner !== $this->owner() && $d->hasChanges()) {
                $drafts[] = ['owner' => $d->owner, 'files' => count($d->changedFiles()), 'updated' => $d->meta()['updated']];
            }
        }
        $vars = ['open' => $s->exists(), 'drafts' => $drafts, 'live' => is_file($this->app->varDir . '/live.json') ? Fs::readJson($this->app->varDir . '/live.json') : null,
            'mine' => $mine->hasChanges() ? ['items' => ChangeList::of($mine, $md = $mine->diffs(), $this->i18n()->plain(...)), 'diffs' => $md, 'conflicts' => $mine->conflicts()] : null];
        if ($s->exists()) {
            $diffs = $s->diffs();
            $vars += ['meta' => $s->meta(), 'diffs' => $diffs, 'items' => ChangeList::of($s, $diffs, $this->i18n()->plain(...)), 'problems' => $s->validate(),
                'conflicts' => $s->conflicts(), 'preview' => $s->lastPreview()];
            $vars['views'] = $this->previewLinks($s, $vars['items'], $vars['preview']);
        }
        return $this->page($this->tr('Review'), 'review', $vars);
    }

    /**
     * Each changed page's address inside the staging preview, so Review can open it directly.
     * Only while the preview is current (it shows exactly what is staged); deleted pages have none.
     * @return array<string, string> file path => preview URL of that page
     */
    private function previewLinks(Workspace $s, array $items, ?array $preview): array
    {
        if (!$preview || (int) $preview['rev'] !== (int) $s->meta()['rev']) {
            return [];
        }
        try {
            $site = Site::load($s->app());
        } catch (LouException) {
            return [];
        }
        $out = [];
        foreach ($items as $it) {
            if ($it['page'] && $it['kind'] !== 'deleted' && $site->page($it['page']['id'], $it['page']['lang'])) {
                $out[$it['path']] = rtrim((string) $preview['url'], '/') . $site->path($it['page']['id'], $it['page']['lang']);
            }
        }
        return $out;
    }

    private function rPostReviewPreview(): Response
    {
        $s = Workspace::staging($this->app);
        $problems = $s->validate();
        if ($problems) {
            throw new LouException($this->tr('Staging has problems:'), $problems);
        }
        $p = (new Previews($this->app))->stable('staging', 'staging', $this->user());
        $s->recordPreview($this->app->siteUrl($this->req) . Previews::urlPrefix($this->app, $p['token']) . '/', $p['result']);
        return $this->done('review', $this->tr('The preview is up to date.'));
    }

    /** Staging → site/ → live build. Without staging, just builds site/ (e.g. after redirect changes). */
    private function rPostPublish(): Response
    {
        $s = Workspace::staging($this->app);
        $applied = null;
        $safety = null;
        $meta = null;
        $entry = null;
        $history = new History($this->app);
        if ($s->exists()) {
            $meta = $s->meta();
            if ($this->req->input('rev') !== (string) $meta['rev']) {
                throw new LouException($this->tr('Staging changed while you were reviewing it. Review it again.'));
            }
            $safety = basename((new Backup($this->app))->create(null, null, 30));
            $entry = $history->record($s->changes(), $s->siteDir(), (string) $this->user(), $meta['submissions']);
            try {
                $applied = $s->apply($this->req->input('force') === '1');
                DesignImport::confirm($this->app);
            } catch (LouException $e) {
                if ($entry) {
                    Fs::removeDir($this->app->varDir . "/history/$entry");
                }
                throw $e;
            }
        }
        $result = (new Builder($this->app))->build();
        if ($entry !== null) {
            $history->annotate($entry, ['build' => $result['id']]);
        }
        $previews = new Previews($this->app);
        $previews->revokeSource('staging');
        $previews->rebuild();
        $this->db->audit('editor', 'publish', $result['id'] . ($applied ? ': ' . implode(', ', $applied) : ''), $this->user());

        $git = null;
        if ($applied && !empty($this->app->config['git']['commit']) && Git::available($this->app->root)) {
            $lines = array_map(fn ($sub) => '- ' . ($sub['summary'] !== '' ? $sub['summary'] : count($sub['files']) . ' files') . ' (' . preg_replace('/^(user|llm):/', '', $sub['by']) . ')', $meta['submissions']);
            $subject = count($meta['submissions']) === 1 && $meta['submissions'][0]['summary'] !== ''
                ? strtok($meta['submissions'][0]['summary'], "\n") : 'Publish ' . count($applied) . ' changed files';
            try {
                $hash = (new Git($this->app->root))->commit($subject . "\n\n" . implode("\n", $lines) . "\n\nPublished by {$this->user()} in Lou.", (string) $this->user());
                $git = $hash ? $this->tr('Committed to Git as {hash}.', ['hash' => $hash]) : null;
            } catch (LouException $e) {
                $result['warnings'][] = $this->tr('The Git commit failed: {error}', ['error' => $e->getMessage()]);
            }
        }
        return $this->page($this->tr('Published'), 'published', ['result' => $result, 'applied' => $applied, 'git' => $git, 'safety' => $safety]);
    }

    private function rPostShare(): Response
    {
        $live = $this->req->input('live') === '1';
        $days = $live ? 1 : max(1, min(30, (int) ($this->req->input('days') ?: 7)));
        $token = (new Previews($this->app))->create($live ? 'live' : 'share', 'draft:' . $this->owner(), $days * 86400, $this->user());
        $this->db->audit('editor', $live ? 'live-preview' : 'share-preview', $token, $this->user());
        $base = $this->app->siteUrl($this->req);
        $path = $this->req->input('path');
        $path = preg_match('#^/[a-z0-9/\-]*$#', $path) ? $path : '/';
        return Response::json(200, ['ok' => true, 'url' => $base . Previews::urlPrefix($this->app, $token) . $path, 'days' => $days, 'live' => $live]);
    }

    private function rPostRevoke(): Response
    {
        (new Previews($this->app))->revoke($this->req->input('token'));
        return $this->done('share-links', $this->tr('The preview link was revoked. It stops working right away.'));
    }

    // ---------------------------------------------------------------- submissions

    private function rGetSubmissions(): Response
    {
        $form = (string) ($this->req->query['form'] ?? '');
        $unread = ($this->req->query['unread'] ?? '') === '1';
        [$where, $params] = $this->submissionFilter($form, $unread);
        $rows = $this->db->run("SELECT id, form, lang, status, created_at, data, read_at FROM submissions $where ORDER BY id DESC LIMIT 200", $params)->fetchAll();
        $forms = $this->db->run('SELECT form, COUNT(*) AS n, SUM(read_at IS NULL) AS unread FROM submissions GROUP BY form ORDER BY form')->fetchAll();
        [$unreadWhere, $unreadParams] = $this->submissionFilter($form, true);
        return $this->page($this->tr('Forms'), 'submissions', [
            'rows' => $rows, 'forms' => $forms, 'form' => $form, 'unreadOnly' => $unread,
            // what "Mark all as read" would clear: the unread ones in the current form filter
            'unreadHere' => (int) $this->db->run("SELECT COUNT(*) FROM submissions $unreadWhere", $unreadParams)->fetchColumn(),
            'back' => $this->submissionsBack($form, $unread),
        ]);
    }

    /** @return array{string, list<string>} a WHERE clause (or '') and its values for the Submissions list filters */
    private function submissionFilter(string $form, bool $unread): array
    {
        $where = array_filter([$form !== '' ? 'form = ?' : '', $unread ? 'read_at IS NULL' : '']);
        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $form !== '' ? [$form] : []];
    }

    /** The Submissions list's query string with these filters, e.g. "submissions&form=contact&unread=1". */
    private function submissionsBack(string $form, bool $unread): string
    {
        return 'submissions' . ($form !== '' ? '&form=' . rawurlencode($form) : '') . ($unread ? '&unread=1' : '');
    }

    /** Unread submissions, for the badge on Submissions in the side menu. */
    private function unreadSubmissions(): int
    {
        return (int) $this->db->run('SELECT COUNT(*) FROM submissions WHERE read_at IS NULL')->fetchColumn();
    }

    /** Mark one submission read or unread. Read state is shared: whoever opens it first marks it read for everyone. */
    private function rPostSubmissionRead(): Response
    {
        $id = (int) $this->req->input('id');
        $read = $this->req->input('read') === '1';
        $read
            ? $this->db->run('UPDATE submissions SET read_at = ?, read_by = ? WHERE id = ? AND read_at IS NULL', [gmdate('c', $this->time()), $this->user(), $id])
            : $this->db->run('UPDATE submissions SET read_at = NULL, read_by = NULL WHERE id = ?', [$id]);
        $back = $this->safeSubmissionsBack();
        return $this->done($back, $read ? $this->tr('Marked as read.') : $this->tr('Marked as unread.'));
    }

    /** "Mark all as read": every unread submission, or only those of the form the list is filtered to. */
    private function rPostSubmissionsReadAll(): Response
    {
        $form = (string) $this->req->input('form');
        [$where, $params] = $this->submissionFilter($form, true);
        $n = $this->db->run("UPDATE submissions SET read_at = ?, read_by = ? $where", [gmdate('c', $this->time()), $this->user(), ...$params])->rowCount();
        $this->db->audit('admin', 'submissions-read-all', $form !== '' ? $form : null, $this->user());
        return $this->done($this->safeSubmissionsBack(), $this->tr('{n} submission marked as read.|{n} submissions marked as read.', ['n' => $n]));
    }

    /** Where to go back after marking: the list with the filters it had, never anywhere else. */
    private function safeSubmissionsBack(): string
    {
        $back = (string) $this->req->input('back');
        return preg_match('/^submissions(&form=[A-Za-z0-9_%.-]*)?(&unread=1)?$/', $back) ? $back : 'submissions';
    }

    private function rGetSubmission(): Response
    {
        $row = $this->db->run('SELECT * FROM submissions WHERE id = ?', [(int) ($this->req->query['id'] ?? 0)])->fetch()
            ?: throw new LouException($this->tr('Submission not found'));
        // opening it marks it read (once: the first reader is kept)
        if ($row['read_at'] === null) {
            $row['read_at'] = gmdate('c', $this->time());
            $row['read_by'] = $this->user();
            $this->db->run('UPDATE submissions SET read_at = ?, read_by = ? WHERE id = ? AND read_at IS NULL', [$row['read_at'], $row['read_by'], $row['id']]);
        }
        return $this->page($this->tr('Submission #{id}', ['id' => $row['id']]), 'submission', ['row' => $row]);
    }

    private function rGetExport(): Response
    {
        $form = (string) ($this->req->query['form'] ?? '');
        $rows = $this->db->run('SELECT id, form, lang, status, created_at, data FROM submissions' . ($form !== '' ? ' WHERE form = ?' : '') . ' ORDER BY id', $form !== '' ? [$form] : [])->fetchAll();
        $keys = [];
        foreach ($rows as $r) {
            $keys += array_flip(array_keys(json_decode($r['data'], true) ?: []));
        }
        $keys = array_keys($keys);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8
        fputcsv($fh, ['id', 'form', 'lang', 'status', 'created_at', ...$keys], ',', '"', '');
        foreach ($rows as $r) {
            $d = json_decode($r['data'], true) ?: [];
            $cells = array_map(fn ($k) => preg_match('/^[=+\-@\t\r]/', (string) ($d[$k] ?? '')) ? "'" . $d[$k] : (string) ($d[$k] ?? ''), $keys);
            fputcsv($fh, [$r['id'], $r['form'], $r['lang'], $r['status'], $r['created_at'], ...$cells], ',', '"', '');
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        $name = 'submissions' . ($form !== '' ? '-' . preg_replace('/[^a-z0-9-]/', '', $form) : '') . '-' . gmdate('Ymd') . '.csv';
        return new Response(200, $csv, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"$name\""]);
    }

    private function rPostDeleteSubmission(): Response
    {
        $id = (int) $this->req->input('id');
        $this->db->run('DELETE FROM submissions WHERE id = ?', [$id]);
        $this->db->audit('admin', 'delete-submission', (string) $id, $this->user());
        return $this->done('submissions', $this->tr('The submission was deleted.'));
    }

    private function rGetSubscribers(): Response
    {
        $rows = $this->db->run('SELECT * FROM subscribers ORDER BY id DESC LIMIT 500')->fetchAll();
        return $this->page($this->tr('Subscribers'), 'subscribers', ['rows' => $rows]);
    }

    // ---------------------------------------------------------------- builds, backups, redirects

    private function rGetSettings(): Response
    {
        return $this->page($this->tr('Settings'), 'settings', [
            'adminLanguage' => (string) ($this->app->config['admin_language'] ?? ''),
            'adminLanguageSaved' => isset($this->req->query['language-saved']),
            'endpointDir' => (string) $this->app->config['endpoint_dir'],
            'endpointSaved' => isset($this->req->query['endpoint-saved']),
            'neutralEndpointDir' => App::NEUTRAL_ENDPOINT_DIR,
            'current'    => (string) $this->app->config['base_url'],
            'configured' => $this->app->baseUrlConfigured(),
            'suggested'  => $this->access()->origin() === '' ? $this->req->origin() : '',   // on the admin's own address, the request's address is not the site's
            'saved'      => isset($this->req->query['saved']),
        ]);
    }

    /** Settings → Email: sender, SMTP server and the test email. */
    private function rGetEmail(array $extra = []): Response
    {
        $smtp = (array) Env::load($this->app)->get('smtp', []);
        $mail = (array) ($this->app->config['mail'] ?? []);
        return $this->page($this->tr('Email'), 'email', $extra + [
            'mailSaved'  => isset($this->req->query['mail-saved']),
            'mail'       => [
                'transport' => (string) ($mail['transport'] ?? 'smtp'),
                'from'      => (string) ($mail['from'] ?? ''),
                'from_name' => (string) ($mail['from_name'] ?? ''),
            ],
            // never the password itself: only whether one is stored
            'smtp'       => [
                'host'   => (string) ($smtp['host'] ?? ''),
                'port'   => (int) ($smtp['port'] ?? 587),
                'user'   => (string) ($smtp['user'] ?? ''),
                'secure' => (string) ($smtp['secure'] ?? 'tls'),
                'hasPass' => (string) ($smtp['pass'] ?? '') !== '',
            ],
            'smtpSource' => isset(Env::adminSecrets($this->app)['smtp']) ? 'admin' : (isset($smtp['host']) ? 'env' : null),
            'testResult' => null,
        ]);
    }

    /** Mail sender (var/settings.json) and SMTP server (var/secrets.json, 0600). An empty password keeps the stored one. */
    private function rPostMailSettings(): Response
    {
        $in = MailSettings::fromInput(fn (string $k): string => $this->req->input($k), (array) Env::load($this->app)->get('smtp', []));
        if ($in['smtp'] !== null) {
            Env::storeAdminSecret($this->app, 'smtp', $in['smtp']);
        }
        $transport = $in['mail']['transport'];
        $host = $in['smtp']['host'] ?? '';
        $settings = $this->app->settings();
        $settings['mail'] = $in['mail'];
        Fs::writeJson($this->app->varDir . '/settings.json', $settings);
        $this->db->audit('admin', 'settings', "mail $transport" . ($host !== '' ? " via $host" : ''), $this->user());
        return Response::redirect($this->self() . '?r=email&mail-saved=1');
    }

    /** Send a test email with the saved settings and show what happened. */
    private function rPostMailTest(): Response
    {
        $to = trim($this->req->input('to'));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new LouException($this->tr('Enter the address the test email should go to'));
        }
        $app = new App($this->app->root);
        $result = ['ok' => true, 'message' => $this->tr('Test email sent to {to}. Check the inbox (and the spam folder).', ['to' => $to])];
        try {
            $integrations = $this->integrations ?? new Integrations($app, Env::load($app));
            if (($app->config['mail']['transport'] ?? 'smtp') === 'log') {
                $result['message'] = $this->tr("Emails are set to 'write to a log file', so the test went to var/mail.log, not to {to}.", ['to' => $to]);
            }
            $integrations->mailer()->send(new Message([$to], '[' . $app->config['name'] . '] Lou test email',
                "This is a test email from the Lou admin of {$app->config['name']}.\n\nIf you can read this, form emails will arrive too.\n\nSent by {$this->user()} at " . gmdate('Y-m-d H:i') . " UTC."));
        } catch (LouException $e) {
            $result = ['ok' => false, 'message' => $this->trError($e)];
        }
        $this->db->audit('admin', 'mail-test', ($result['ok'] ? 'ok ' : 'failed ') . $to, $this->user());
        return $this->rGetEmail(['testResult' => $result, 'testTo' => $to]);
    }

    /** For tests: use these integrations (and their mailer) for the test email. */
    public function useIntegrations(Integrations $integrations): void
    {
        $this->integrations = $integrations;
    }

    /** The site-wide default admin language (users can still pick their own under Profile). */
    private function rPostAdminLanguage(): Response
    {
        $lang = $this->req->input('admin_language');
        if ($lang !== '' && !isset(I18n::LANGUAGES[$lang])) {
            throw new LouException($this->tr('Unknown language'));
        }
        $settings = $this->app->settings();
        if ($lang === '') {
            unset($settings['admin_language']);
        } else {
            $settings['admin_language'] = $lang;
        }
        Fs::writeJson($this->app->varDir . '/settings.json', $settings);
        $this->db->audit('admin', 'settings', 'admin_language ' . ($lang ?: 'auto'), $this->user());
        return Response::redirect($this->self() . '?r=settings&language-saved=1#admin-language');
    }

    /**
     * Moves the admin, form and assistant endpoints to another web folder (endpoint_dir in var/settings.json)
     * and rebuilds, so the old folder disappears. Preview links point into the old folder, so they are rebuilt.
     */
    private function rPostEndpointDir(): Response
    {
        $dir = strtolower(trim($this->req->input('endpoint_dir')));
        if (!App::validEndpointDir($dir)) {
            throw new LouException($this->tr('The folder name may use lowercase letters, digits, _ and -, 2 to 40 characters.'));
        }
        if ($dir === $this->app->config['endpoint_dir']) {
            return Response::redirect($this->self() . '?r=settings#endpoint-dir');
        }
        $file = $this->app->varDir . '/settings.json';
        $before = $this->app->settings();
        $settings = $before;
        $settings['endpoint_dir'] = $dir;
        Fs::writeJson($file, $settings);
        $app = new App($this->app->root);
        try {
            (new Builder($app))->build();
        } catch (\Throwable $e) {
            Fs::writeJson($file, $before);
            throw $e;
        }
        $this->db->audit('admin', 'settings', "endpoint_dir $dir", $this->user());
        (new Previews($app))->rebuild();
        return Response::redirect($app->adminPath() . '?r=settings&endpoint-saved=1#endpoint-dir');
    }

    /** Settings → Search engines: the sitemap address, webmaster tool links and IndexNow. */
    private function rGetSearchEngines(): Response
    {
        $indexNow = new IndexNow($this->app);
        return $this->page($this->tr('Search engines'), 'search-engines', [
            'indexNow'       => $indexNow,
            'indexNowStatus' => $indexNow->status(),
            'indexNowQueued' => count($indexNow->queued()),
            'current'        => (string) $this->app->config['base_url'],
            'configured'     => $this->app->baseUrlConfigured(),
        ]);
    }

    /**
     * Search engines (under Settings): turn IndexNow on or off (a key is made the first time), or send every page now.
     * Turning it on rebuilds the live site, so the key file is published before anything is sent.
     */
    private function rPostIndexnow(): Response
    {
        $indexNow = new IndexNow($this->app);
        if ($this->req->input('action') === 'send-all') {
            if (!$indexNow->enabled()) {
                throw new LouException($this->tr('Turn on IndexNow first.'));
            }
            $indexNow->queue(IndexNow::allPages(Site::load($this->app)));
            $r = $indexNow->send();
            $this->db->audit('admin', 'indexnow', 'send all: ' . ($r['ok'] ?? false ? 'ok' : 'failed'), $this->user());
            return $this->done('search-engines', $r !== null && $r['ok']
                ? $this->tr('Sent {n} addresses to IndexNow.', ['n' => $r['count']])
                : $this->tr('Nothing was sent: {reason}', ['reason' => $r['message'] ?? $this->tr('the site has no pages to send.')]));
        }
        $on = $this->req->input('enabled') === '1';
        $settings = $this->app->settings();
        $current = (array) ($settings['indexnow'] ?? []);
        $settings['indexnow'] = ['enabled' => $on, 'key' => (string) ($current['key'] ?? '') ?: IndexNow::newKey()];
        Fs::writeJson($this->app->varDir . '/settings.json', $settings);
        $this->db->audit('admin', 'settings', 'indexnow ' . ($on ? 'on' : 'off'), $this->user());
        (new Builder(new App($this->app->root)))->build();   // publishes or removes the key file
        return $this->done('search-engines', $on
            ? $this->tr('IndexNow is on. Changed pages are sent to the search engines each time you publish.')
            : $this->tr('IndexNow is off.'));
    }

    private function rPostSettings(): Response
    {
        $file = $this->app->varDir . '/settings.json';
        $settings = $this->app->settings();
        $settings['base_url'] = App::normalizeBaseUrl($this->req->input('base_url'));
        Fs::writeJson($file, $settings);
        $this->db->audit('admin', 'settings', 'base_url ' . $settings['base_url'], $this->user());
        // the sitemap, hreflang and canonical links are built from base_url
        (new Builder(new App($this->app->root)))->build();
        (new Previews($this->app))->rebuild();
        return Response::redirect($this->self() . '?r=settings&saved=1');
    }

    // ---------------------------------------------------------------- updates

    private function updater(): Updater
    {
        return $this->updater ?? new Updater($this->app);
    }

    /** For tests: use this updater (fake HTTP, test signing key). */
    public function useUpdater(Updater $updater): void
    {
        $this->updater = $updater;
    }

    private function rGetUpdates(array $extra = []): Response
    {
        $u = $this->updater();
        $updated = is_file($this->app->varDir . '/updated.json') ? Fs::readJson($this->app->varDir . '/updated.json') : null;
        return $this->page($this->tr('Updates'), 'updates', $extra + [
            'version'    => App::VERSION,
            'sameAs'     => $u->sameAsRelease(),
            'commit'     => $u->commit(),
            'blocked'    => $u->blocked(),
            'signed'     => $u->signaturesChecked(),
            'check'      => $u->lastCheck(),
            'updated'    => $updated,
            'needsBuild' => Updater::needsRebuild($this->app),
            'maxUpload'  => (string) ini_get('upload_max_filesize'),
            'unsignedAllowed' => $u->signaturesChecked() && $u->unsignedAllowed(),
            'channel'    => $u->channel(),
            'checkError' => null,
        ]);
    }

    private function rPostUpdateCheck(): Response
    {
        try {
            $this->updater()->check();
        } catch (LouException $e) {
            return $this->rGetUpdates(['checkError' => $this->trError($e)]);
        }
        return Response::redirect($this->self() . '?r=updates');
    }

    /** The background check admin.js asks for when the page says one is due (at most once a day). */
    private function rPostUpdateAuto(): Response
    {
        $this->updater()->autoCheck($this->time());
        return Response::json(200, ['ok' => true, 'available' => $this->updater()->available()]);
    }

    /** Download the release found by the last check and swap in its code. The rebuild runs on the next request. */
    private function rPostUpdate(): Response
    {
        $u = $this->updater();
        $zip = $u->download();
        try {
            $r = $u->apply($zip);
        } finally {
            @unlink($zip);
        }
        $this->db->audit('admin', 'update', "{$r['from']} → {$r['to']}" . ($r['signed'] ? '' : ' (unsigned)'), $this->user());
        return Response::redirect($this->self() . '?r=updates');
    }

    private function rPostUpdateUpload(): Response
    {
        $file = $this->req->files['release'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
            throw new LouException($this->tr('Upload a Lou release .zip (lou-<version>.zip)'));
        }
        $u = $this->updater();
        $info = $u->inspect((string) $file['tmp_name']);
        if (in_array($info['signature'], ['missing', 'invalid'], true)) {
            return $this->unsignedUpload($u, $file, $info);
        }
        $r = $u->apply((string) $file['tmp_name'], $this->req->input('allow_older') === '1');
        $this->db->audit('admin', 'update', "{$r['from']} → {$r['to']} (uploaded" . ($r['signed'] ? ')' : ', unsigned)'), $this->user());
        return Response::redirect($this->self() . '?r=updates');
    }

    /**
     * A release zip without a valid signature. Refused unless .env.php sets allow_unsigned_updates (FTP/SSH
     * access, so a stolen admin login alone can't install code). Otherwise it's parked for an hour and a
     * security warning asks the admin to type the version to confirm.
     */
    private function unsignedUpload(Updater $u, array $file, array $info): Response
    {
        $why = $info['signature'] === 'invalid'
            ? $this->tr('This zip’s signature does not match Lou’s release key (it may have been changed), so it was not installed.')
            : $this->tr('This zip is not signed with Lou’s release key, so it was not installed.');
        if (!$u->unsignedAllowed()) {
            throw new LouException($why . ' ' . $this->tr('If you trust it (for example a test build you made), someone with FTP or SSH access can add {setting} to .env.php. You will then be asked to confirm with a security warning.', ['setting' => "'allow_unsigned_updates' => true"]));
        }
        $dir = $this->app->varDir . '/updates';
        foreach (glob("$dir/unsigned-*.zip") ?: [] as $old) {
            if (filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
        $token = bin2hex(random_bytes(16));
        Fs::ensureDir($dir);
        if (!copy((string) $file['tmp_name'], "$dir/unsigned-$token.zip")) {
            throw new LouException($this->tr('Cannot store the uploaded zip'));
        }
        $this->session->set('unsignedUpload', $token);
        return $this->page($this->tr('Unsigned release'), 'update-unsigned', [
            'version'    => $info['version'],
            'signature'  => $info['signature'],
            'current'    => App::VERSION,
            'name'       => (string) ($file['name'] ?? 'release.zip'),
            'sha256'     => (string) hash_file('sha256', "$dir/unsigned-$token.zip"),
            'token'      => $token,
            'allowOlder' => $this->req->input('allow_older') === '1',
        ]);
    }

    private function rPostUpdateUnsigned(): Response
    {
        $token = $this->req->input('token');
        $zip = $this->app->varDir . "/updates/unsigned-$token.zip";
        if (!preg_match('/^[a-f0-9]{32}$/', $token) || !hash_equals((string) $this->session->get('unsignedUpload', ''), $token)
            || !is_file($zip) || filemtime($zip) < time() - 3600) {
            throw new LouException($this->tr('This upload has expired. Upload the zip again.'));
        }
        $u = $this->updater();
        $info = $u->inspect($zip);
        if (trim($this->req->input('confirm')) !== $info['version']) {
            throw new LouException($this->tr('To install it, type the version exactly: {version}', ['version' => $info['version']]));
        }
        try {
            $r = $u->apply($zip, $this->req->input('allow_older') === '1', true);
        } finally {
            @unlink($zip);
            $this->session->set('unsignedUpload', null);
        }
        $this->db->audit('admin', 'update', "{$r['from']} → {$r['to']} (uploaded, UNSIGNED {$info['signature']}, confirmed)", $this->user());
        return Response::redirect($this->self() . '?r=updates');
    }

    // ---------------------------------------------------------------- theme

    /**
     * The site's theme (templates, styles, scripts, design images): what was last uploaded, whether an upload
     * is still waiting for review, and the upload form. Updating Lou itself stays on the Updates page.
     */
    private function rGetTheme(array $extra = []): Response
    {
        $last = $this->db->run("SELECT at, actor, detail FROM audit_log WHERE action = 'design-upload' ORDER BY id DESC LIMIT 1")->fetch() ?: null;
        if ($last) {
            $last['name'] = preg_match('/^(.*): \d+ written,/s', (string) $last['detail'], $m) ? $m[1] : '';
        }
        $files = array_keys(Deployer::designHashes($this->app->siteDir));
        // theme files among changed files (staging, the admin's draft); editor photos are content, not theme
        $design = static fn (array $changed): int => count(array_filter($changed, static fn (string $p): bool =>
            (bool) preg_match('#^(templates|assets)/#', $p) && !str_starts_with($p, 'assets/uploads/')));
        $count = static fn (callable $f): int => count(array_filter($files, $f));
        $library = new ThemeLibrary($this->app);
        return $this->page($this->tr('Theme'), 'theme', $extra + [
            'themes'    => $library->all(),
            'activeId'  => $library->activeId(),
            'previewError' => null,
            'last'      => $last,
            'themeStaged'  => $design(Workspace::staging($this->app)->changedFiles()),
            'themeDrafted' => $design($this->draft()->changedFiles()),
            'baseline'  => is_file($this->app->varDir . '/deploy-design.json'),
            'templates' => $count(static fn (string $p): bool => str_starts_with($p, 'templates/')),
            'code'      => $count(static fn (string $p): bool => str_starts_with($p, 'assets/') && (bool) preg_match('/\.(css|js|mjs)$/i', $p)),
            'images'    => $count(static fn (string $p): bool => str_starts_with($p, 'assets/') && !preg_match('/\.(css|js|mjs)$/i', $p)),
            'maxUpload' => (string) ini_get('upload_max_filesize'),
        ]);
    }

    /**
     * A client site zip: its design is kept in the theme library, and its templates and assets go into the
     * uploader's draft (with the deploy rule: files changed on the server are kept), then through Review.
     */
    private function rPostDesignUpload(): Response
    {
        $file = $this->req->files['site'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
            throw new LouException($this->tr('Upload a site .zip'));
        }
        $name = mb_substr(basename(str_replace('\\', '/', (string) ($file['name'] ?? ''))), 0, 100) ?: 'a zip';
        $library = new ThemeLibrary($this->app);
        // the theme in use is kept too, so the library always has something to switch back to
        $library->keepActive($this->tr('Earlier theme (saved automatically)'), $this->user());
        $id = $library->addZip((string) $file['tmp_name'], $name, $this->user());
        return $this->importDesign($library->siteDir($id), $name, false, 'design-upload', $this->req->input('review') === '1');
    }

    /** Switch to a stored theme: the design becomes exactly the theme's, in the draft, then through Review. */
    private function rPostThemeActivate(): Response
    {
        $library = new ThemeLibrary($this->app);
        $theme = $library->get($this->req->input('id'));
        $library->keepActive($this->tr('Earlier theme (saved automatically)'), $this->user());
        return $this->importDesign($library->siteDir($theme['id']), (string) $theme['name'], true, 'theme-activate', true);
    }

    /**
     * Download a theme as a zip that Admin → Theme accepts back (ThemeLibrary::writeZip): a stored theme, or with
     * id "current" the design in use, including changes made on the server since the last upload.
     */
    private function rPostThemeDownload(): Response
    {
        $library = new ThemeLibrary($this->app);
        $id = $this->req->input('id');
        if ($id === 'current') {
            $theme = null;
            $name = 'theme-' . Str::slug((string) ($this->app->config['name'] ?? ''), 'site') . '-' . gmdate('Ymd') . '.zip';
        } else {
            $theme = $library->get($id);
            $name = 'theme-' . Str::slug((string) preg_replace('/\.zip$/i', '', (string) $theme['name']), 'theme') . '.zip';
        }
        $tmp = $this->app->varDir . '/.theme-zip-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $library->writeZip($theme['id'] ?? null, $tmp);
            $data = (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
        $this->db->audit('admin', 'theme-download', $theme === null ? 'current' : (string) $theme['name'], $this->user());
        return new Response(200, $data, [
            'Content-Type' => 'application/zip', 'Content-Disposition' => "attachment; filename=\"$name\"",
        ]);
    }

    /** Build (or rebuild) the preview of a stored theme on today's live content, then open it. */
    private function rPostThemePreview(): Response
    {
        $theme = (new ThemeLibrary($this->app))->get($this->req->input('id'));
        try {
            $p = (new Previews($this->app))->stable('theme', 'theme:' . $theme['id'], $this->user());
        } catch (LouException $e) {
            return $this->rGetTheme(['previewError' => ['id' => $theme['id'], 'message' => $this->tr('Site content is invalid:'), 'errors' => $e->errors ?: [$e->getMessage()]]]);
        }
        // the button opens a new tab: it lands on the fresh preview itself
        return Response::redirect(Previews::urlPrefix($this->app, $p['token']) . '/');
    }

    private function rPostThemeDelete(): Response
    {
        $library = new ThemeLibrary($this->app);
        $theme = $library->get($this->req->input('id'));
        if ($library->activeId() === $theme['id']) {
            throw new LouException($this->tr('The theme in use cannot be deleted.'));
        }
        (new Previews($this->app))->revokeSource('theme:' . $theme['id']);
        $library->delete($theme['id']);
        $this->db->audit('admin', 'theme-delete', (string) $theme['name'], $this->user());
        return $this->done('theme', $this->tr('Deleted the theme {name}.', ['name' => $theme['name']]));
    }

    /**
     * Put a design into the admin's draft and, when asked and the draft held nothing else, straight on to staging
     * so the reviewer gets a ready preview. Otherwise it waits in the draft, and the result page says why.
     */
    private function importDesign(string $from, string $name, bool $replace, string $action, bool $review): Response
    {
        $draft = $this->draft();
        $draft->rebase();
        $hadDraft = $draft->hasChanges();
        $r = (new DesignImport($this->app))->fromDir($from, $draft, $replace);
        $this->db->audit('admin', $action, "$name: " . count($r['written']) . ' written, ' . count($r['deleted']) . ' deleted, '
            . count($r['skipped']) . ' skipped, ' . count($r['rejected']) . ' rejected', $this->user());
        $r += ['name' => $name, 'submitted' => false, 'held' => null, 'ready' => false, 'switched' => $replace];
        if (!$r['written'] && !$r['deleted']) {
            return $this->page($this->tr('Theme'), 'design-import', $r);
        }
        $r['held'] = match (true) {
            !$review                   => null,
            $hadDraft                  => 'draft',
            (bool) $draft->conflicts() => 'conflicts',
            default                    => false,
        };
        if ($r['held'] === false) {
            try {
                $summary = $replace ? $this->tr('Switch to the theme {name}', ['name' => $name]) : $this->tr('Site design from {name}', ['name' => $name]);
                $this->submitDraft($draft, $summary, false, $ready);
                $r['submitted'] = true;
                $r['ready'] = (bool) $ready;
            } catch (LouException $e) {
                $r['held'] = 'problems';
                $r['problems'] = [$this->trError($e)];
            }
        }
        if (!$r['submitted']) {
            (new Previews($this->app))->rebuild('draft:' . $this->owner());
        } elseif (!$r['skipped'] && !$r['rejected'] && !$r['replaced']) {
            $vars = ['name' => $name, 'changes' => $this->tr('{n} change|{n} changes', ['n' => count($r['written']) + count($r['deleted'])])];
            return $this->done('review', ($replace ? $this->tr('The switch to the theme {name} is on staging ({changes}).', $vars)
                    : $this->tr('The new design from {name} is on staging ({changes}).', $vars))
                . ($r['ready'] ? ' ' . $this->tr('Check the preview, then publish.') : ''));
        }
        return $this->page($this->tr('Theme'), 'design-import', $r);
    }

    /** Maintenance mode lengths offered in the admin, in minutes (0 = until someone turns it off). */
    public const MAINTENANCE_LENGTHS = [0, 30, 60, 120, 240, 480, 1440];

    private function maintenance(): Maintenance
    {
        return new Maintenance($this->app, $this->now);
    }

    /** Maintenance mode: take the site down for visitors for a while (the top bar shows its state on every page). */
    private function rGetMaintenance(): Response
    {
        $m = $this->maintenance();
        $m->heal();
        $site = Site::load($this->app);
        $defaults = [];
        foreach ($site->languages() as $lang) {
            $defaults[$lang] = $m->defaults($site, $lang)['text'];
        }
        return $this->page($this->tr('Maintenance mode'), 'maintenance', [
            'state'    => $m->state(),
            'defaults' => $defaults,
            'lengths'  => self::MAINTENANCE_LENGTHS,
            'showUrl'  => $this->app->siteUrl($this->req) . $this->app->endpoint('m/' . $site->defaultLanguage() . '/'),
            'nginx'    => $m->nginx(),
            'server'   => self::serverWithoutHtaccess((string) ($_SERVER['SERVER_SOFTWARE'] ?? '')),
            'caddy'    => $m->caddy(),
        ]);
    }

    /** 'nginx' or 'Caddy' when the web server doesn't read .htaccess (from SERVER_SOFTWARE), else null. */
    public static function serverWithoutHtaccess(string $software): ?string
    {
        return match (true) {
            stripos($software, 'nginx') !== false || stripos($software, 'openresty') !== false => 'nginx',
            stripos($software, 'caddy') !== false => 'Caddy',
            default => null,
        };
    }

    private function rPostMaintenance(): Response
    {
        $m = $this->maintenance();
        if ($this->req->input('action') === 'off') {
            $m->turnOff();
            $this->db->audit('admin', 'maintenance', 'off', $this->user());
            return $this->done('maintenance', $this->tr('Maintenance mode is off. Visitors see the site again.'));
        }
        $was = $m->state();
        $for = $this->req->input('for');
        if ($for === 'keep' && $was['on']) {
            $until = $was['until'];
        } elseif (ctype_digit($for) && in_array((int) $for, self::MAINTENANCE_LENGTHS, true)) {
            $until = (int) $for === 0 ? null : $this->time() + (int) $for * 60;
        } else {
            throw new LouException($this->tr('Choose how long maintenance mode should last.'));
        }
        $site = Site::load($this->app);
        $posted = is_array($this->req->post['message'] ?? null) ? $this->req->post['message'] : [];
        $messages = [];
        foreach ($site->languages() as $lang) {
            $text = is_string($posted[$lang] ?? null) ? trim($posted[$lang]) : '';
            // the site's own text stays the site's: only a changed message is stored
            if ($text !== '' && $text !== $m->defaults($site, $lang)['text']) {
                $messages[$lang] = $text;
            }
        }
        $m->turnOn((string) $this->user(), $until, $messages);
        $this->db->audit('admin', 'maintenance', $was['on'] ? 'changed' : 'on' . ($until !== null ? ' until ' . gmdate('c', $until) : ''), $this->user());
        return $this->done('maintenance', $was['on'] ? $this->tr('Saved.') : $this->tr('Maintenance mode is on. Visitors now see the maintenance page.'));
    }

    /** Rebuild the live site and previews with the code on disk (after an update). */
    private function rPostRebuild(): Response
    {
        $r = (new Builder(new App($this->app->root)))->build();
        (new Previews($this->app))->rebuildAll();
        $this->db->audit('admin', 'rebuild', $r['id'], $this->user());
        return $this->page($this->tr('Rebuilt'), 'message', ['message' => $this->tr('The site was rebuilt with Lou {version} ({n} pages).', ['version' => App::VERSION, 'n' => $r['pages']])]);
    }

    private function rGetBuilds(): Response
    {
        $builds = array_reverse(array_map('basename', glob($this->app->varDir . '/builds/before-*', GLOB_ONLYDIR) ?: []));
        $live = is_file($this->app->varDir . '/live.json') ? Fs::readJson($this->app->varDir . '/live.json') : null;
        return $this->page($this->tr('Undo a publish'), 'builds', ['builds' => $builds, 'live' => $live]);
    }

    /** Pages → Shared links: the preview and live viewer links people made from the editor. */
    private function rGetShareLinks(): Response
    {
        $previews = array_filter((new Previews($this->app))->all(), fn ($p) => in_array($p['kind'], ['share', 'live'], true));
        return $this->page($this->tr('Shared preview links'), 'share-links', ['previews' => $previews]);
    }

    private function rPostRollback(): Response
    {
        $name = $this->req->input('build');
        if (!preg_match('/^before-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', $name) || !is_dir($this->app->varDir . "/builds/$name")) {
            throw new LouException($this->tr('Unknown build'));
        }
        $out = $this->app->outputDir();
        $output = new Output($this->app);
        $id = 'rollback-' . bin2hex(random_bytes(3));
        $tmp = $output->tempDir($out, $id, $output->mode());
        Fs::copyDir($this->app->varDir . "/builds/$name", $tmp);
        $previews = $this->app->endpoint('p');
        if (is_dir($out . $previews)) {
            Fs::ensureDir(dirname($tmp . $previews));
            rename($out . $previews, $tmp . $previews);
        }
        $old = $output->swap($tmp, $out, $id, $output->mode());
        if ($old !== null) {
            Fs::removeDir($old);
        }
        @unlink($this->app->varDir . '/live.json');
        $this->db->audit('admin', 'rollback', $name, $this->user());
        return $this->page($this->tr('Rolled back'), 'message', ['message' => $this->tr('The live site was restored to the build {build}. Your current content is unchanged; publishing again will build from it.', ['build' => $name])]);
    }

    private function rGetBackups(): Response
    {
        $files = array_reverse(array_map('basename', glob($this->app->varDir . '/backups/*.zip') ?: []));
        $sizes = $contains = [];
        foreach ($files as $f) {
            $path = $this->app->varDir . "/backups/$f";
            $sizes[$f] = filesize($path);
            $manifest = Backup::manifest($path);
            $contains[$f] = $manifest ? Backup::partsOf($manifest) : null;
        }
        return $this->page($this->tr('Backups'), 'backups', ['files' => $files, 'sizes' => $sizes, 'contains' => $contains, 'parts' => $this->backupParts()]);
    }

    private function rGetBackupNew(): Response
    {
        return $this->page($this->tr('Create backup'), 'backup-new', [
            'parts' => $this->backupParts(), 'partSizes' => (new Backup($this->app))->sizes(), 'defaults' => Backup::defaultParts(),
        ]);
    }

    private function rGetBackupRestore(): Response
    {
        return $this->page($this->tr('Restore a backup'), 'backup-restore', ['parts' => $this->backupParts()]);
    }

    /** @return array<string, array{0: string, 1: string}> part => [name, what it holds], in Backup::PARTS order */
    private function backupParts(): array
    {
        return [
            'content'  => [$this->tr('Pages and texts'), $this->tr('Every page in every language, the menu, redirects and site settings.')],
            'media'    => [$this->tr('Uploaded images'), $this->tr('Images and files added in the editor.')],
            'design'   => [$this->tr('Design'), $this->tr('Templates, styles, scripts and the design’s own images.')],
            'database' => [$this->tr('Form submissions and subscribers'), $this->tr('Also the activity log and connected assistants.')],
            'history'  => [$this->tr('Edit history'), $this->tr('Older versions of every published change. Only needed to undo old changes, and can be large.')],
            'themes'   => [$this->tr('Stored themes'), $this->tr('Earlier designs you can switch back to.')],
        ];
    }

    /** @return list<string>|null the parts ticked in the form, or null when the form had no part choice */
    private function chosenParts(): ?array
    {
        if ($this->req->input('parts_chosen') !== '1') {
            return null;
        }
        $parts = Backup::parts(array_values(array_intersect($this->req->inputs('parts'), Backup::PARTS)));
        if ($parts === []) {
            throw new LouException($this->tr('Choose at least one thing to include.'));
        }
        return $parts;
    }

    /** "Pages and texts, Design" */
    private function partNames(array $parts): string
    {
        $names = $this->backupParts();
        return implode(', ', array_map(static fn ($p) => $names[$p][0], $parts));
    }

    private function rPostBackup(): Response
    {
        $parts = $this->chosenParts();
        $file = (new Backup($this->app))->create(null, null, 30, $parts);
        $parts ??= Backup::defaultParts();
        $this->db->audit('admin', 'backup', basename($file) . ' (' . implode(', ', $parts) . ')', $this->user());
        return $this->done('backups', $this->tr('Backup created: {file}.', ['file' => basename($file)]));
    }

    private function rGetDownload(): Response
    {
        $name = basename((string) ($this->req->query['file'] ?? ''));
        $path = $this->app->varDir . "/backups/$name";
        if (!Backup::validName($name) || !is_file($path)) {
            throw new LouException($this->tr('Unknown backup'));
        }
        return new Response(200, (string) file_get_contents($path), [
            'Content-Type' => 'application/zip', 'Content-Disposition' => "attachment; filename=\"$name\"",
        ]);
    }

    private function rPostBackupDelete(): Response
    {
        $name = $this->req->input('file');
        if (!(new Backup($this->app))->delete($name)) {
            throw new LouException($this->tr('Unknown backup'));
        }
        $this->db->audit('admin', 'backup-delete', $name, $this->user());
        return $this->done('backups', $this->tr('Backup {file} deleted.', ['file' => $name]));
    }

    /**
     * Clean up: pick a rule (made before a date and time, or all but the newest N), see what it matches, untick
     * the ones to keep, then delete. The rule form is a GET, so nothing is deleted until the list is sent.
     */
    private function rGetBackupCleanup(): Response
    {
        $q = $this->req->query;
        $mode = in_array($q['mode'] ?? '', ['before', 'keep'], true) ? (string) $q['mode'] : '';
        $beforeInput = is_string($q['before'] ?? null) ? substr($q['before'], 0, 16) : '';
        $keepInput = is_string($q['keep'] ?? null) ? trim($q['keep']) : '';
        $backup = new Backup($this->app);
        $all = $backup->all();
        $items = null;
        $error = '';
        if ($mode === 'before') {
            $before = $this->localTime($beforeInput, is_string($q['before_utc'] ?? null) ? $q['before_utc'] : '');
            if ($before === null) {
                $error = $this->tr('Pick a date and time.');
            } else {
                $items = $backup->cleanupCandidates($before, null);
            }
        } elseif ($mode === 'keep') {
            if (!preg_match('/^\d{1,4}$/', $keepInput) || (int) $keepInput < 1) {
                $error = $this->tr('Enter how many backups to keep (1 or more).');
            } else {
                $items = $backup->cleanupCandidates(null, (int) $keepInput);
            }
        }
        return $this->page($this->tr('Clean up backups'), 'backup-cleanup', [
            'all' => $all, 'items' => $items, 'error' => $error, 'mode' => $mode ?: 'before',
            'beforeInput' => $beforeInput, 'keepInput' => $keepInput !== '' ? $keepInput : '10',
            'zone' => $this->prefs()->timezone,
            'bytes' => $items ? array_sum(array_column($items, 'size')) : 0,
        ]);
    }

    /** Delete the ticked backups. A name that is no longer there (deleted meanwhile) is skipped. */
    private function rPostBackupCleanup(): Response
    {
        $files = $this->req->post['file'] ?? [];
        $files = array_values(array_unique(array_filter(array_map('strval', is_array($files) ? $files : []))));
        if ($files === []) {
            throw new LouException($this->tr('Choose at least one backup'));
        }
        $backup = new Backup($this->app);
        $deleted = [];
        foreach ($files as $f) {
            if ($backup->delete($f)) {
                $deleted[] = $f;
            }
        }
        if ($deleted) {
            $this->db->audit('admin', 'backup-cleanup', count($deleted) . ' backups: ' . implode(', ', $deleted), $this->user());
        }
        return $this->done('backups', $this->tr('Deleted {n} backup.|Deleted {n} backups.', ['n' => count($deleted)]));
    }

    /**
     * A date and time typed into a datetime-local field, as Unix time. It is in the time zone picked under Profile;
     * without one, in the browser's (admin.js sends it along as UTC in $utc), else UTC.
     */
    private function localTime(string $local, string $utc): ?int
    {
        $zone = $this->prefs()->timezone;
        if ($zone === '' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?Z$/', $utc)) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', substr($utc, 0, 16), new \DateTimeZone('UTC'));
            return $d ? $d->getTimestamp() : null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/', $local)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat(strlen($local) === 10 ? '!Y-m-d' : '!Y-m-d\TH:i', $local, new \DateTimeZone($zone ?: 'UTC'));
        return $d ? $d->getTimestamp() : null;
    }

    private function rPostRestore(): Response
    {
        $file = $this->req->files['backup'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
            throw new LouException($this->tr('Upload a backup .zip'));
        }
        $password = $this->req->input('password') ?: null;
        $staging = Workspace::staging($this->app);
        $r = (new Backup($this->app))->restoreToStaging((string) $file['tmp_name'], $password, $this->chosenParts(), $staging);
        $this->db = new Database($this->app->databaseFile());
        $name = mb_substr(basename(str_replace('\\', '/', (string) ($file['name'] ?? ''))), 0, 100) ?: 'a backup';
        $this->db->audit('admin', 'restore', basename($r['safety']) . ' → staging: ' . count($r['files']) . ' files (' . implode(', ', $r['parts']) . ')', $this->user());
        $previews = new Previews($this->app);
        if (!array_intersect(['content', 'media', 'design'], $r['parts'])) {
            return $this->done('backups', $this->tr('Restored: {parts}. The site itself was not changed. The current state was saved as {file}.', ['parts' => $this->partNames($r['parts']), 'file' => basename($r['safety'])]));
        }
        if ($r['files'] === []) {
            return $this->done('backups', $this->tr('The backup’s content is the same as the live site, so nothing was put on Review. The current state was saved as {file}.', ['file' => basename($r['safety'])]));
        }
        $staging->addSubmission($this->owner(), "Restore from $name", $r['files']);
        $p = $previews->staging($this->app->siteUrl($this->req), $this->user());
        $previews->rebuild(null, $p ? [$p['token']] : []);
        return $this->done('review', $this->tr('The backup is on Review ({n} change). Check the preview, then publish. The current state was saved as {file}.|The backup is on Review ({n} changes). Check the preview, then publish. The current state was saved as {file}.', ['n' => count($r['files']), 'file' => basename($r['safety'])]));
    }

    private function rGetRedirects(): Response
    {
        $file = $this->app->siteDir . '/redirects.json';
        $site = Site::load($this->app);
        return $this->page($this->tr('Redirects'), 'redirects', ['entries' => is_file($file) ? Fs::readJson($file) : [], 'site' => $site,
            'undo' => $this->redirectUndo()]);
    }

    private function rPostRedirect(): Response
    {
        $file = $this->app->siteDir . '/redirects.json';
        $entries = is_file($file) ? Fs::readJson($file) : [];
        $from = $this->req->input('from');
        $action = $this->req->input('action');
        $entries = array_values(array_filter($entries, fn ($e) => $e['from'] !== $from));
        if ($action !== 'delete') {
            if (!preg_match('#^/[^\s"\\\\]*\z#', $from) || preg_match('#(^|/)\.\.?(/|$)#', $from)) {
                throw new LouException($this->tr("Redirect sources must start with '/' and contain no spaces, quotes or ./.. segments"));
            }
            $entry = ['from' => $from];
            if ($action === '410') {
                $entry['status'] = 410;
            } elseif (preg_match('#^https?://#', $this->req->input('url'))) {
                if (!\Lou\Build\Redirects::safeTarget($this->req->input('url'))) {
                    throw new LouException('The address may not contain spaces, quotes, backslashes or line breaks');
                }
                $entry['to'] = $this->req->input('url');
            } else {
                [$pid, $plang] = array_pad(explode('|', $this->req->input('target'), 2), 2, '');
                $entry['to'] = ['page' => $pid, 'lang' => $plang];
            }
            $entries[] = $entry;
        }
        usort($entries, fn ($a, $b) => strcmp($a['from'], $b['from']));
        Fs::writeJson($file, $entries);
        $this->db->audit('admin', 'redirect', "$action $from", $this->user());
        return $this->done('redirects', match ($action) {
            'delete' => $this->tr('Redirect from {from} deleted. It goes live with the next publish.', ['from' => $from]),
            '410'    => $this->tr('{from} now answers 410 Gone. It goes live with the next publish.', ['from' => $from]),
            default  => $this->tr('Redirect from {from} saved. It goes live with the next publish.', ['from' => $from]),
        });
    }

    /** The redirect list as a spreadsheet (CSV or .xlsx), in the same columns the import reads. */
    private function rGetRedirectsExport(): Response
    {
        $file = $this->app->siteDir . '/redirects.json';
        $rows = $this->redirectTable()->export(is_file($file) ? Fs::readJson($file) : []);
        $name = 'redirects-' . gmdate('Ymd');
        $this->db->audit('admin', 'redirects-export', (string) (count($rows) - 1), $this->user());
        if (($this->req->query['format'] ?? '') === 'xlsx') {
            return new Response(200, Xlsx::write($rows, 'Redirects'), [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"$name.xlsx\""]);
        }
        return new Response(200, Csv::write($rows), ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"$name.csv\""]);
    }

    /** Upload form, or (with id) the preview of an uploaded file: what would change, before anything does. */
    private function rGetRedirectsImport(): Response
    {
        $id = (string) ($this->req->query['id'] ?? '');
        if ($id === '') {
            return $this->page($this->tr('Import redirects'), 'redirects-import', ['import' => null,
                'maxUpload' => (string) ini_get('upload_max_filesize'), 'maxRows' => RedirectTable::MAX_ROWS]);
        }
        $import = $this->redirectImport($id);
        $replace = ($this->req->query['mode'] ?? $import['mode']) === 'replace';
        $keep = ($this->req->query['existing'] ?? '') === 'keep';
        $file = $this->app->siteDir . '/redirects.json';
        $raw = is_file($file) ? (string) file_get_contents($file) : '[]';
        $plan = $this->redirectTable()->plan($import['cells'], is_file($file) ? Fs::readJson($file) : [], $replace, $keep);
        return $this->page($this->tr('Import redirects'), 'redirects-import', ['import' => $import, 'id' => $id, 'plan' => $plan,
            'replace' => $replace, 'keep' => $keep, 'base' => hash('sha256', $raw)]);
    }

    private function rPostRedirectsImport(): Response
    {
        $file = $this->req->files['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
            throw new LouException($this->tr('Upload a .csv or .xlsx file (the file may be too large for the server)'));
        }
        $name = mb_substr(basename(str_replace('\\', '/', (string) ($file['name'] ?? ''))), 0, 100) ?: 'redirects';
        $tmp = (string) $file['tmp_name'];
        if (filesize($tmp) > 5 * 1024 * 1024) {
            throw new LouException($this->tr('The file is larger than 5 MB.'));
        }
        $head = (string) file_get_contents($tmp, false, null, 0, 4);
        try {
            $sheet = str_starts_with($head, "PK\x03\x04")
                ? Xlsx::read($tmp, RedirectTable::MAX_ROWS + 1)
                : (preg_match('/\.(xlsx|xls|ods|numbers)$/i', $name)
                    ? throw new LouException('This is not an Excel (.xlsx) file')
                    : Csv::read((string) file_get_contents($tmp), RedirectTable::MAX_ROWS + 1));
        } catch (LouException $e) {
            throw new LouException($this->trError($e));
        }
        $cells = RedirectTable::cells($sheet, $this->tr(...));
        if (!$cells) {
            throw new LouException($this->tr('The file has no redirects in it.'));
        }
        $dir = $this->app->varDir . '/imports';
        foreach (glob("$dir/redirects-*.json") ?: [] as $old) {
            if (filemtime($old) < $this->time() - 86400 || (Fs::readJson($old)['by'] ?? '') === $this->user()) {
                @unlink($old); // one pending import per person, none older than a day
            }
        }
        $id = bin2hex(random_bytes(12));
        Fs::writeJson("$dir/redirects-$id.json", ['by' => $this->user(), 'at' => gmdate('c', $this->time()), 'name' => $name,
            'mode' => $this->req->input('mode') === 'replace' ? 'replace' : 'merge', 'cells' => $cells]);
        return Response::redirect($this->self() . '?' . http_build_query(['r' => 'redirects-import', 'id' => $id], '', '&'));
    }

    private function rPostRedirectsImportApply(): Response
    {
        $id = $this->req->input('id');
        $import = $this->redirectImport($id);
        $replace = $this->req->input('mode') === 'replace';
        $keep = $this->req->input('existing') === 'keep';
        $file = $this->app->siteDir . '/redirects.json';
        $raw = is_file($file) ? (string) file_get_contents($file) : '[]';
        if (!hash_equals(hash('sha256', $raw), $this->req->input('base'))) {
            throw new LouException($this->tr('The redirects changed since you checked the file (for example, a publish added automatic ones). Check the preview again.'));
        }
        $before = is_file($file) ? Fs::readJson($file) : [];
        $plan = $this->redirectTable()->plan($import['cells'], $before, $replace, $keep);
        @unlink($this->app->varDir . "/imports/redirects-$id.json");
        if ($plan['changes'] === 0) {
            return $this->done('redirects', $this->tr('Nothing to change: the redirects already match {file}.', ['file' => $import['name']]));
        }
        $c = $plan['counts'];
        $summary = $this->tr('Redirects imported from {file}: {added} new, {changed} changed, {removed} removed', [
            'file' => $import['name'], 'added' => $c['add'], 'changed' => $c['change'], 'removed' => $c['remove']]);
        $this->saveRedirects($plan['entries'], $summary, is_file($file));
        Fs::writeJson($this->app->varDir . '/imports/redirects-undo.json', ['by' => $this->user(), 'at' => gmdate('c', $this->time()),
            'name' => $import['name'], 'before' => $before, 'after' => hash('sha256', (string) file_get_contents($file))]);
        $this->db->audit('admin', 'redirects-import', "{$import['name']} (" . ($replace ? 'replace' : 'merge') . "): +{$c['add']} ~{$c['change']} -{$c['remove']}", $this->user());
        return $this->done('redirects', $summary . '. ' . $this->tr('They go live with the next publish.'));
    }

    /** Put the redirects back as they were before the last import, if nothing changed them since. */
    private function rPostRedirectsImportUndo(): Response
    {
        $undo = $this->redirectUndo() ?? throw new LouException($this->tr('There is no import to undo: the redirects changed since.'));
        $file = $this->app->siteDir . '/redirects.json';
        $summary = $this->tr('Import of {file} undone', ['file' => $undo['name']]);
        $this->saveRedirects($undo['before'], $summary, is_file($file));
        @unlink($this->app->varDir . '/imports/redirects-undo.json');
        $this->db->audit('admin', 'redirects-import-undo', $undo['name'], $this->user());
        return $this->done('redirects', $summary . '. ' . $this->tr('It goes live with the next publish.'));
    }

    /** Write site/redirects.json and keep both versions in History, so the change can be looked at and undone there too. */
    private function saveRedirects(array $after, string $summary, bool $existed): void
    {
        $file = $this->app->siteDir . '/redirects.json';
        $scratch = $this->app->varDir . '/tmp/redirects-' . bin2hex(random_bytes(4));
        Fs::writeJson("$scratch/redirects.json", $after);
        try {
            (new History($this->app))->record(['added' => $existed ? [] : ['redirects.json'], 'modified' => $existed ? ['redirects.json'] : [], 'deleted' => []],
                $scratch, (string) $this->user(), [['by' => $this->owner(), 'summary' => $summary, 'at' => gmdate('c', $this->time()), 'files' => ['redirects.json']]]);
        } finally {
            Fs::removeDir($scratch);
        }
        Fs::writeJson($file, $after);
    }

    /** @return array{by: string, at: string, name: string, mode: string, cells: list<array>} */
    private function redirectImport(string $id): array
    {
        $path = $this->app->varDir . "/imports/redirects-$id.json";
        if (!preg_match('/^[a-f0-9]{24}$/', $id) || !is_file($path)) {
            throw new LouException($this->tr('This import has expired or was already applied. Upload the file again.'));
        }
        $import = Fs::readJson($path);
        if (($import['by'] ?? '') !== $this->user()) {
            throw new LouException($this->tr('This import has expired or was already applied. Upload the file again.'));
        }
        return $import;
    }

    /** The last import, while the redirects are still exactly what it made them. */
    private function redirectUndo(): ?array
    {
        $undo = $this->app->varDir . '/imports/redirects-undo.json';
        $file = $this->app->siteDir . '/redirects.json';
        if (!is_file($undo) || !is_file($file)) {
            return null;
        }
        $u = Fs::readJson($undo);
        return hash_equals((string) ($u['after'] ?? ''), hash('sha256', (string) file_get_contents($file))) ? $u : null;
    }

    private function redirectTable(): RedirectTable
    {
        return new RedirectTable(Site::load($this->app), $this->app->siteUrl($this->req), $this->app->endpoint(), $this->tr(...));
    }

    // ---------------------------------------------------------------- assistants

    private function rPostReject(): Response
    {
        $s = Workspace::staging($this->app);
        $files = $s->changedFiles();
        $s->discard();
        $previews = new Previews($this->app);
        $previews->revokeSource('staging');
        $previews->rebuild();
        $this->db->audit('editor', 'reject-staging', implode(', ', $files), $this->user());
        return $this->done('review', $this->tr('Everything on staging was discarded. The live site was not touched.'));
    }

    /** Take single changes back off staging (they return to the live version); the rest stays for review. */
    private function rPostStagingRevert(): Response
    {
        $s = Workspace::staging($this->app);
        $files = array_values(array_intersect(array_filter((array) ($this->req->post['files'] ?? []), 'is_string'), $s->changedFiles()));
        if (!$files) {
            throw new LouException($this->tr('That change is no longer on staging.'));
        }
        $s->revert($files);
        $previews = new Previews($this->app);
        if (!$s->hasChanges()) {
            $s->discard();
            $previews->revokeSource('staging');
            $previews->rebuild();
        } else {
            $p = $previews->staging($this->app->siteUrl($this->req), $this->user());
            $previews->rebuild(null, $p ? [$p['token']] : []);
        }
        $this->db->audit('editor', 'unstage', implode(', ', $files), $this->user());
        return $this->done('review', $this->tr('Took {n} change off staging. The live site was not touched.|Took {n} changes off staging. The live site was not touched.', ['n' => count($files)]));
    }

    // ---------------------------------------------------------------- history

    private function rGetHistory(): Response
    {
        $h = new History($this->app);
        $path = (string) ($this->req->query['file'] ?? '');
        return $this->page($this->tr('History'), 'history', ['entries' => $h->all($path !== '' ? $path : null), 'file' => $path, 'enabled' => $h->enabled()]);
    }

    private function rGetHistoryEntry(): Response
    {
        $h = new History($this->app);
        $id = (string) ($this->req->query['id'] ?? '');
        return $this->page($this->tr('History'), 'history-entry', ['entry' => $h->get($id), 'diffs' => $h->diffs($id)]);
    }

    /** Put old (or new) versions from a history entry into my draft; they go live through the usual submit + publish. */
    private function rPostHistoryRestore(): Response
    {
        $files = array_values(array_filter((array) ($this->req->post['files'] ?? []), 'is_string'));
        $side = $this->req->input('side') === 'after' ? 'after' : 'before';
        // custom code runs for every visitor, so only admins may bring an old version of it back
        $skip = Users::atLeast($this->role(), 'admin') ? [] : [CustomCode::FILE];
        $done = (new History($this->app))->restoreInto($this->draft(), $this->req->input('id'), $side, $files ?: null, $skip);
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        $this->db->audit('editor', 'history-restore', $this->req->input('id') . " $side: " . implode(', ', $done), $this->user());
        return $this->done('review', $this->tr('Put {n} file into your draft. Submit it to make it live.|Put {n} files into your draft. Submit it to make it live.', ['n' => count($done)]));
    }

    // ---------------------------------------------------------------- users (administrators)

    private function rGetUsers(): Response
    {
        return $this->page($this->tr('Users'), 'users', [
            'users'   => $this->users()->all(),
            'me'      => (string) $this->user(),
            'newLink' => $this->takeNewLink(),
            'roles'   => Users::ROLES,
            'now'     => $this->time(),
            'require2fa' => !empty($this->app->settings()['require_2fa']),
            'assistantCount' => count($this->tokens()->all()) + count($this->oauth()->grants()),
        ]);
    }

    /** Require two-step login for everyone (or not). Admins turn it on for themselves first, so they can't lock themselves out. */
    private function rPostSecurity2fa(): Response
    {
        $on = $this->req->input('require_2fa') === '1';
        if ($on && !$this->users()->hasTotp((string) $this->user())) {
            throw new LouException($this->tr('Turn on two-step login for yourself first, on your Profile page.'));
        }
        $settings = $this->app->settings();
        $settings['require_2fa'] = $on;
        Fs::writeJson($this->app->varDir . '/settings.json', $settings);
        $this->db->audit('admin', 'settings', 'require_2fa ' . ($on ? 'on' : 'off'), $this->user());
        return $this->done('security#two-step-policy', $on ? $this->tr('Two-step login is now required. People without it set it up the next time they open the admin.')
            : $this->tr('Two-step login is optional again.'));
    }

    /** For a lost phone: turn off someone's two-step login and sign them out. They set it up again after logging in. */
    private function rPostUser2faReset(): Response
    {
        $name = strtolower($this->req->input('name'));
        $this->users()->disableTotp($name);
        $this->users()->bumpSessions($name);
        if ($name === $this->user()) {
            $this->session->set('sv', $this->users()->sessionVersion($name));
        }
        $this->db->audit('admin', 'user-2fa-reset', $name, $this->user());
        return $this->done('user&name=' . rawurlencode($name), $this->tr('Two-step login was turned off for {name}. They can set it up again on their Profile page.', ['name' => $name]));
    }

    /** Invite someone: they get an email with a link to choose their own password. Nobody else ever knows it. */
    private function rPostUserInvite(): Response
    {
        $name = strtolower(trim($this->req->input('name')));
        $email = trim($this->req->input('email'));
        $role = $this->req->input('role');
        $token = $this->users()->invite($name, $email, $role, (string) $this->user(), $this->time());
        $sent = $this->sendLinkEmail($name, $email, 'invite', $token, Users::INVITE_TTL);
        $this->db->audit('admin', 'user-invite', "$name ($role)" . ($sent ? ', emailed' : ', email failed'), $this->user());
        $this->keepNewLink($name, $token, 'invite', $sent ? $email : null);
        return Response::redirect($this->self() . '?r=users');
    }

    private function rGetUser(): Response
    {
        $name = strtolower((string) ($this->req->query['name'] ?? ''));
        $record = $this->users()->get($name) ?? throw new LouException($this->tr('No such user.'));
        return $this->page($this->tr('Edit user: {name}', ['name' => $name]), 'user', [
            'name'     => $name,
            'record'   => $record,
            'me'       => (string) $this->user(),
            'roles'    => Users::ROLES,
            'lastAdmin' => $record['role'] === 'admin' && $this->users()->adminCount() <= 1,
            'recoveryLeft' => $this->users()->recoveryLeft($name),
            'newLink'  => $this->takeNewLink(),
            'activity' => $this->db->run("SELECT at, source, action, detail FROM audit_log WHERE actor = ? ORDER BY id DESC LIMIT 25", [$name])->fetchAll(),
            'now'      => $this->time(),
        ]);
    }

    /** Change a user's role and email address. Nobody changes their own role, so an admin can't lock themselves out. */
    private function rPostUserUpdate(): Response
    {
        $name = strtolower($this->req->input('name'));
        $users = $this->users();
        $record = $users->get($name) ?? throw new LouException($this->tr('No such user.'));
        $role = $this->req->input('role');
        $changes = [];
        if ($role !== '' && $role !== $record['role']) {
            if ($name === $this->user()) {
                throw new LouException($this->tr('You can’t change your own role. Ask another administrator.'));
            }
            $users->setRole($name, $role);
            $changes[] = "role {$record['role']} → $role";
        }
        $email = trim($this->req->input('email'));
        if ($email !== (string) ($record['email'] ?? '')) {
            $users->setEmail($name, $email);
            $changes[] = 'email ' . ($email !== '' ? 'changed' : 'removed');
        }
        if ($changes) {
            $this->db->audit('admin', 'user-update', "$name: " . implode(', ', $changes), $this->user());
        }
        return $this->done('user&name=' . rawurlencode($name), $changes ? $this->tr('The changes were saved. They apply right away, even if {name} is signed in.', ['name' => $name])
            : $this->tr('Nothing changed.'));
    }

    /** A new invite or password link for a user (emailed if they have an address, and shown once to the admin). */
    private function rPostUserLink(): Response
    {
        $name = strtolower($this->req->input('name'));
        $users = $this->users();
        $record = $users->get($name) ?? throw new LouException($this->tr('No such user.'));
        $purpose = $record['hash'] === '' ? 'invite' : 'reset';
        $token = $users->link($name, $purpose, (string) $this->user(), $this->time(), Users::INVITE_TTL);
        $email = (string) ($record['email'] ?? '');
        $sent = $email !== '' && $this->sendLinkEmail($name, $email, $purpose, $token, Users::INVITE_TTL);
        $this->db->audit('admin', "user-$purpose-link", $name . ($email === '' ? '' : ($sent ? ', emailed' : ', email failed')), $this->user());
        $this->keepNewLink($name, $token, $purpose, $sent ? $email : null);
        return Response::redirect($this->self() . '?r=user&name=' . rawurlencode($name));
    }

    /** End every session of a user (for yourself: every other one). */
    private function rPostUserSignout(): Response
    {
        $name = strtolower($this->req->input('name'));
        $me = (string) $this->user();
        $sv = $this->users()->bumpSessions($name);
        if ($name === $me) {
            $this->session->set('sv', $sv);
        }
        $this->db->audit('admin', 'user-signout', $name, $me);
        return $this->done('user&name=' . rawurlencode($name), $name === $me
            ? $this->tr('You were signed out everywhere else. This browser stays signed in.')
            : $this->tr('{name} was signed out everywhere.', ['name' => $name]));
    }

    private function rPostUserRemove(): Response
    {
        $name = strtolower($this->req->input('name'));
        if ($name === $this->user()) {
            throw new LouException($this->tr('You can’t remove yourself. Ask another administrator.'));
        }
        $this->users()->remove($name);
        $this->db->audit('admin', 'user-remove', $name, $this->user());
        return $this->done('users', $this->tr('{name} was removed and signed out.', ['name' => $name]));
    }

    /** Remember a fresh invite or reset link for the next page view only (like a new assistant token). */
    private function keepNewLink(string $name, string $token, string $purpose, ?string $emailedTo): void
    {
        $this->session->set('new_link', ['name' => $name, 'url' => (string) $this->linkUrl($token), 'purpose' => $purpose, 'emailed' => $emailedTo]);
    }

    /** @return array{name: string, url: string, purpose: string, emailed: ?string}|null */
    private function takeNewLink(): ?array
    {
        $link = $this->session->get('new_link');
        $this->session->set('new_link', null);
        return is_array($link) ? $link : null;
    }

    private function rGetAssistants(): Response
    {
        // shown once: taken out of the session on the first page view after creating it
        $new = $this->session->get('new_token');
        if ($new !== null) {
            $this->session->set('new_token', null);
        }
        $client = $this->session->get('new_client');
        $this->session->set('new_client', null);
        return $this->page($this->tr('Assistants'), 'assistants', [
            'tokens' => $this->tokens()->all(), 'newToken' => is_string($new) ? $new : null,
            'grants' => $this->oauth()->grants(), 'clients' => $this->oauth()->manualClients(),
            'newClient' => is_array($client) ? $client : null, 'oauthUrls' => OAuthServer::urls($this->app, $this->req),
            'mcpLocked' => $this->mcp()->lockedOff(),
        ]);
    }

    // ---------------------------------------------------------------- OAuth (assistants that sign in)

    private function oauth(): OAuth
    {
        return new OAuth($this->db, $this->users(), $this->now);
    }

    /** The consent screen an assistant sends the person to (oauth.php?authorize forwards here). */
    private function rGetAuthorize(): Response
    {
        return $this->consent(array_diff_key($this->req->query, ['r' => 1]));
    }

    private function rPostAuthorize(): Response
    {
        $fields = ['client_id', 'redirect_uri', 'state', 'response_type', 'code_challenge', 'code_challenge_method', 'resource'];
        $q = array_intersect_key($this->req->post, array_flip($fields));
        if ($off = $this->mcpOffForConsent()) {
            return $off;
        }
        $urls = OAuthServer::urls($this->app, $this->req);
        try {
            $request = $this->oauth()->checkRequest($q, $urls['mcp']);
        } catch (OAuthError $e) {
            return $this->consentError($e, $urls['issuer']);
        }
        $client = $request['client'];
        if ($this->req->input('decision') !== 'approve') {
            return $this->backToApp($client, OAuth::redirectUrl($request['redirect_uri'], ['error' => 'access_denied', 'state' => $request['state']], $urls['issuer']), false);
        }
        $code = $this->oauth()->approve($request, (string) $this->user());
        $this->db->audit('admin', 'oauth-approve', (string) $client['name'], $this->user());
        return $this->backToApp($client, OAuth::redirectUrl($request['redirect_uri'], ['code' => $code, 'state' => $request['state']], $urls['issuer']), true);
    }

    private function consent(array $q): Response
    {
        if ($off = $this->mcpOffForConsent()) {
            return $off;
        }
        $urls = OAuthServer::urls($this->app, $this->req);
        try {
            $request = $this->oauth()->checkRequest($q, $urls['mcp']);
        } catch (OAuthError $e) {
            return $this->consentError($e, $urls['issuer']);
        }
        if (!Users::atLeast($this->role(), OAuth::APPROVER_ROLE)) {
            return $this->page($this->tr('Connect an assistant'), 'message', ['message' => $this->tr('Only editors and administrators can connect an assistant. Ask an administrator to connect it for you.'), 'error' => true], 403);
        }
        return $this->page($this->tr('Connect an assistant'), 'authorize', ['request' => $request, 'query' => $q]);
    }

    /** Errors the app should hear about go back to it; the others (unknown app, foreign address) are shown here. */
    private function consentError(OAuthError $e, string $issuer): Response
    {
        if ($e->redirect !== null) {
            return Response::redirect(OAuth::redirectUrl($e->redirect, ['error' => $e->error, 'error_description' => $e->getMessage(), 'state' => $e->state], $issuer));
        }
        return $this->page($this->tr('Connect an assistant'), 'message', ['message' => $this->tr('The assistant could not be connected: {why}', ['why' => $e->getMessage()]), 'error' => true], 400);
    }

    /**
     * A page that sends the browser on to the app. Not a redirect: browsers apply the admin's form-action 'self'
     * policy to redirects that follow a form post, which would block the way back to the app's address.
     */
    private function backToApp(array $client, string $url, bool $approved): Response
    {
        $r = $this->page($this->tr('Connect an assistant'), 'authorize-done', ['client' => $client, 'url' => $url, 'approved' => $approved,
            'host' => (string) (parse_url($url, PHP_URL_HOST) ?: parse_url($url, PHP_URL_SCHEME))]);
        return new Response($r->status, $r->body, $r->headers + ['Refresh' => '0; url=' . $url]);
    }

    private function rPostOauthRevoke(): Response
    {
        $this->oauth()->revokeGrant($this->req->input('id'));
        $this->db->audit('admin', 'oauth-revoke', $this->req->input('id'), $this->user());
        return $this->done('assistants', $this->tr('The connection was ended. The assistant has lost access, and has to sign in again to come back.'));
    }

    private function rPostOauthClientAdd(): Response
    {
        $redirect = $this->checkedRedirect();
        if (OAuth::cleanName($this->req->input('name')) === '') {
            throw new LouException($this->tr('Give the app a name, e.g. Copilot Studio – website agent'));
        }
        ['client' => $c, 'secret' => $secret] = $this->oauth()->register(['client_name' => $this->req->input('name'),
            'redirect_uris' => $redirect === '' ? [] : [$redirect]], false, $this->user());
        $this->db->audit('admin', 'oauth-client-add', (string) $c['name'], $this->user());
        $this->enableMcpFromForm();
        $this->session->set('new_client', ['id' => $c['id'], 'secret' => $secret, 'name' => $c['name']]);
        return Response::redirect($this->self() . '?r=assistants#app-credentials');
    }

    private function rPostOauthClientRedirect(): Response
    {
        $this->oauth()->setRedirect($this->req->input('id'), $this->checkedRedirect());
        $this->db->audit('admin', 'oauth-client-redirect', $this->req->input('id'), $this->user());
        return $this->done('assistants', $this->tr('Saved the return address.'));
    }

    private function checkedRedirect(): string
    {
        $uri = trim($this->req->input('redirect_uri'));
        if ($uri !== '' && !OAuth::validRedirect($uri)) {
            throw new LouException($this->tr('That is not a usable return address. Paste the redirect URL the app shows (it starts with https://).'));
        }
        return $uri;
    }

    private function rPostOauthClientDelete(): Response
    {
        $this->oauth()->deleteClient($this->req->input('id'));
        $this->db->audit('admin', 'oauth-client-delete', $this->req->input('id'), $this->user());
        return $this->done('assistants', $this->tr('The app credentials were deleted. Assistants connected with them have lost access.'));
    }

    private function rPostTokenAdd(): Response
    {
        $token = $this->tokens()->create($this->req->input('name'), $this->user());
        $this->db->audit('admin', 'token-add', $this->req->input('name'), $this->user());
        $this->enableMcpFromForm();
        $this->session->set('new_token', $token);
        return Response::redirect($this->self() . '?r=assistants');
    }

    private function rPostTokenRevoke(): Response
    {
        $this->tokens()->revoke($this->req->input('id'));
        $this->db->audit('admin', 'token-revoke', $this->req->input('id'), $this->user());
        return $this->done('assistants', $this->tr('The token was revoked. The assistant using it has lost access.'));
    }

    private function tokens(): Tokens
    {
        return new Tokens($this->app->varDir . '/tokens.json');
    }

    // ---------------------------------------------------------------- MCP on/off (Settings → MCP)

    private function mcp(): McpSwitch
    {
        return new McpSwitch($this->app, $this->db, $this->now);
    }

    /** Settings → MCP: on or off (for how long), and what assistants may use. */
    private function rGetMcp(): Response
    {
        $mcp = $this->mcp();
        return $this->page($this->tr('MCP'), 'mcp', [
            'mcp'        => $mcp->state(),
            'mcpLocked'  => $mcp->lockedOff(),
            'assistants' => $mcp->hasAssistants(),
            'oauthUrls'  => OAuthServer::urls($this->app, $this->req),
        ]);
    }

    /** Turn on (for a while, or until turned off) or off. One click from the top bar, Settings → MCP or AI assistants. */
    private function rPostMcpSwitch(): Response
    {
        // back to the page the button was on (its query string; only admin pages that need a login)
        parse_str($this->req->input('back'), $q);
        $route = is_string($q['r'] ?? null) ? $q['r'] : '';
        $back = array_key_exists("GET $route", self::ROUTES) && self::ROUTES["GET $route"] !== null
            ? http_build_query(array_filter($q, 'is_string'), '', '&', PHP_QUERY_RFC3986) : 'r=mcp';
        if ($this->req->input('mcp') === 'off') {
            $this->mcp()->disable((string) $this->user());
            return $this->doneAt($back, $this->tr('MCP is off. Assistants can\'t reach the site until it is turned on again.'));
        }
        $seconds = $this->enableMcp();
        return $this->doneAt($back, $seconds > 0
            ? $this->tr('MCP is on for {duration}. It turns itself off after that.', ['duration' => $this->durationName($seconds)])
            : $this->tr('MCP is on until you turn it off.'));
    }

    /** Saves which connection methods and tool groups assistants may use. */
    private function rPostMcpSettings(): Response
    {
        $options = [];
        foreach (array_keys(McpSwitch::OPTIONS) as $k) {
            $options[$k] = $this->req->input($k) === '1';
        }
        if (!$options['oauth'] && !$options['tokens']) {
            throw new LouException($this->tr('Leave at least one way to connect on: signing in or tokens. To keep every assistant out, turn MCP off instead.'));
        }
        $changed = $this->mcp()->configure($options, (string) $this->user());
        return $this->done('mcp#options', $changed ? $this->tr('Saved.') : $this->tr('Nothing changed.'));
    }

    /** Turns MCP on for the duration chosen in the form. @return int seconds, 0 = until turned off */
    private function enableMcp(): int
    {
        $mcp = $this->mcp();
        if ($mcp->lockedOff()) {
            throw new LouException($this->tr('MCP is switched off in .env.php (\'mcp\' => false). Remove that line to turn it on here.'));
        }
        $duration = $this->req->input('duration');
        if (!array_key_exists($duration, McpSwitch::DURATIONS)) {
            throw new LouException($this->tr('Unknown setting'));
        }
        $seconds = McpSwitch::DURATIONS[$duration];
        $mcp->enable($seconds, (string) $this->user());
        return $seconds;
    }

    /** "Also turn on MCP" on the token and app credential forms. */
    private function enableMcpFromForm(): void
    {
        if ($this->req->input('mcp_on') === '1' && !$this->mcp()->on()) {
            $this->enableMcp();
        }
    }

    private function durationName(int $seconds): string
    {
        return match ($seconds) {
            3600 => $this->tr('1 hour'), 14400 => $this->tr('4 hours'), 86400 => $this->tr('1 day'), 604800 => $this->tr('7 days'),
            default => McpSwitch::durationLabel($seconds),
        };
    }

    /** The consent screen while MCP or signing in is off (oauth.php is a 404 then, so this is only reached by hand). */
    private function mcpOffForConsent(): ?Response
    {
        $state = $this->mcp()->state();
        if ($state['enabled'] && $state['oauth']) {
            return null;
        }
        $message = $this->role() === 'admin'
            ? $this->tr('Assistants can\'t connect right now: MCP or signing in is switched off. Turn it on under Settings → MCP, then connect the assistant again.')
            : $this->tr('Assistants can\'t connect right now: MCP or signing in is switched off. Ask an administrator to turn it on.');
        return $this->page($this->tr('Connect an assistant'), 'message', ['message' => $message, 'error' => true], 403);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{0: string, 1: string} */
    private function pageParams(): array
    {
        return [$this->req->input('page'), $this->req->input('lang')];
    }

    private function isUploaded(string $tmp): bool
    {
        return PHP_SAPI === 'cli' ? is_file($tmp) : is_uploaded_file($tmp);
    }

    public function unpublished(): bool
    {
        $live = $this->app->varDir . '/live.json';
        return !is_file($live) || (Fs::readJson($live)['site_hash'] ?? '') !== Builder::siteHash($this->app);
    }

    /** Redirect to a page after a POST, with a one-time notice shown at the top of it. */
    private function done(string $route, string $message): Response
    {
        $this->session->set('flash', $message);
        return Response::redirect($this->self() . '?r=' . $route);
    }

    /** Like done(), for a whole query string (r=edit&page=about). */
    private function doneAt(string $query, string $message): Response
    {
        $this->session->set('flash', $message);
        return Response::redirect($this->self() . '?' . $query);
    }

    /** A timestamp as <time> with the default preferences (UTC, admin.js localises it). See Prefs::stamp(). */
    public static function stamp(string|int|null $at, bool $dateOnly = false): string
    {
        return (new Prefs())->stamp($at, $dateOnly, 'en');
    }

    private function deny(): Response
    {
        return $this->page($this->tr('Not allowed'), 'message', ['message' => $this->tr('You are not allowed to do that.'), 'error' => true], 403);
    }

    private function time(): int
    {
        return $this->now ?? time();
    }

    private function takeFlash(): ?string
    {
        $flash = $this->session->get('flash');
        if ($flash !== null) {
            $this->session->set('flash', null);
        }
        return is_string($flash) ? $flash : null;
    }

    /**
     * For the top bar: null while the site is up, else when it comes back and a link that shows the live site to
     * the person signed in (it hands out a pass, see Maintenance::pass()). An expired end time is cleaned up here.
     * @return array{until: ?int, siteUrl: string}|null
     */
    private function maintenanceBar(): ?array
    {
        $m = $this->maintenance();
        $m->heal();
        $state = $m->state();
        if (!$state['on']) {
            return null;
        }
        return ['until' => $state['until'], 'siteUrl' => $this->app->siteUrl($this->req) . $this->app->endpoint('maintenance.php') . '?pass=' . $m->pass()];
    }

    private function page(string $title, string $view, array $vars, int $status = 200, string $layout = 'layout'): Response
    {
        $e = static fn (mixed $s): string => Html::escape((string) $s);
        $vars += [
            'title'       => $title,
            'user'        => $this->session->get('user'),
            'role'        => $this->role(),
            // contributors submit, editors and admins publish (and see personal data from forms)
            'canPublish'  => Users::atLeast($this->role(), 'editor'),
            'csrf'        => $this->csrf(),
            'self'        => $this->self(),
            // oauth.php's sign-in screens: no admin menu, no links into the admin
            'flow'        => $this->oauthFlow,
            'endpoint'    => $this->app->endpoint(),
            'route'       => (string) ($this->req->query['r'] ?? 'dashboard'),
            'requestQuery' => $this->req->query,
            'siteName'    => $this->app->config['name'],
            'baseUrl'     => $this->app->siteUrl($this->req),
            'baseUrlMissing' => !$this->app->baseUrlConfigured(),
            'unpublished' => $this->session->get('user') ? $this->unpublished() : false,
            'staged'      => $this->session->get('user') ? count(Workspace::staging($this->app)->changedFiles()) : 0,
            'drafted'     => $this->session->get('user') ? count($this->draft()->changedFiles()) : 0,
            'needsRebuild' => $this->session->get('user') ? Updater::needsRebuild($this->app) : false,
            'louVersion'  => App::VERSION,
            // the widest image an upload is kept at: the image hints in admin.js recommend sizes up to it
            'imageMax'    => (int) ($this->app->config['admin']['image_max_width'] ?? 1920),
            // admins: a badge on Updates, and admin.js asks for the daily background check when one is due
            'updateAvailable' => $this->role() === 'admin' && $this->updater()->available(),
            // editors and admins: a badge on Submissions with the unread count
            'unreadSubmissions' => $this->session->get('user') && Users::atLeast($this->role(), 'editor') ? $this->unreadSubmissions() : 0,
            'updateCheckDue'  => $this->role() === 'admin' && $this->updater()->autoCheckDue($this->time()),
            'flash'       => $this->takeFlash(),
            'maintenance' => $this->session->get('user') ? $this->maintenanceBar() : null,
            'customCode'  => $this->session->get('user') && in_array($view, ['edit', 'review'], true) && $this->customCodeInUse(),
            // the top bar's MCP status: admins always (they can switch it), editors while it is on (they approve connections)
            'mcpState'    => Users::atLeast($this->role(), 'editor') ? $this->mcp()->state() : null,
            // each collection gets its own section in the side menu (views/_menu.php)
            'collectionMenu' => $this->session->get('user') && empty($this->oauthFlow) ? $this->collectionMenu() : [],
        ];
        $t = $this->i18n();
        $prefs = $this->prefs();
        $vars += [
            't'           => $t,
            'uiLang'      => $t->lang,
            'datePatterns' => $prefs->patterns($t->lang),
            // light or dark, set on <html> so the page is drawn in it from the first paint; empty follows the device
            'theme'       => $prefs->theme,
            // colour theme (data-accent on <html>); empty is the default Blue
            'accent'      => $prefs->accent,
            'time'        => static fn (string|int|null $at, bool $dateOnly = false): string => $prefs->stamp($at, $dateOnly, $t->lang),
            'roleName'    => static fn (string $r): string => match ($r) {
                'admin' => $t->plain('Administrator'), 'editor' => $t->plain('Editor'), 'contributor' => $t->plain('Contributor'), default => $r,
            },
            // "user:bence" → "bence", "llm:Claude" → "Claude (assistant)"
            'who'         => static fn (string $owner): string => str_starts_with($owner, 'llm:')
                ? $t->plain('{name} (assistant)', ['name' => substr($owner, 4)]) : (string) preg_replace('/^user:/', '', $owner),
        ];
        $render = static function (string $__file, array $__vars) use ($e): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            require $__file;
            return (string) ob_get_clean();
        };
        $content = $render(__DIR__ . "/views/$view.php", $vars);
        $html = $render(__DIR__ . "/views/$layout.php", $vars + ['content' => $content]);
        return new Response($status, $html, [
            'Content-Type'            => 'text/html; charset=utf-8',
            'X-Frame-Options'         => 'SAMEORIGIN',
            'Referrer-Policy'         => 'same-origin',
            'Content-Security-Policy' => $this->externalCaptcha ? self::CSP_CAPTCHA : self::CSP,
        ]);
    }
}
