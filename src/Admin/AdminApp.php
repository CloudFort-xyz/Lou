<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\App;
use Lou\Env;
use Lou\Integrations;
use Lou\Mail\Message;
use Lou\Bridge\OAuth;
use Lou\Bridge\OAuthError;
use Lou\Bridge\McpSwitch;
use Lou\Bridge\OAuthServer;
use Lou\Bridge\Tokens;
use Lou\Build\Builder;
use Lou\Build\CustomCode;
use Lou\Build\ErrorPages;
use Lou\Build\Maintenance;
use Lou\Build\SiteIcon;
use Lou\Content\Collection;
use Lou\Content\Collections;
use Lou\Content\ContentStore;
use Lou\Content\Site;
use Lou\Content\Workspace;
use Lou\Db\Database;
use Lou\Http\Request;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Plugin\AdminContext;
use Lou\Plugin\Plugins;
use Lou\Setup\Updater;
use Lou\Problems\ProblemLog;
use Lou\Support\Fs;
use Lou\Support\Html;

/**
 * The admin at /<endpoint_dir>/<secret> (App::adminPath(); /<endpoint_dir>/admin.php on installs without a secret
 * address). Routes by ?r=…; GET renders pages, POST changes things (always with a CSRF token and a same-origin check).
 *
 * With a secret address, admin.php and every other address answer with the site's 404 page, so nobody can tell
 * an admin is there. Assistants still sign in: oauth.php runs the login and consent screens itself (the "OAuth
 * flow" mode below), only for a valid sign-in request, so the secret address never shows up for them.
 *
 * This file holds the route table, handle() (access, login, role, two-step and CSRF checks for every route) and
 * the helpers several areas share. The routes themselves live in one trait per area in Routes/ (AuthRoutes,
 * MediaRoutes, ReviewRoutes …), together with the helpers only that area uses. A route "POST media-crop" calls
 * rPostMediaCrop(), wherever it is defined.
 */
final class AdminApp
{
    use Routes\AuthRoutes;
    use Routes\ProfileRoutes;
    use Routes\PageRoutes;
    use Routes\PluginRoutes;
    use Routes\SiteDetailsRoutes;
    use Routes\CollectionRoutes;
    use Routes\ThemeRoutes;
    use Routes\SecurityRoutes;
    use Routes\MediaRoutes;
    use Routes\ReviewRoutes;
    use Routes\JobRoutes;
    use Routes\SettingsRoutes;
    use Routes\UpdateRoutes;
    use Routes\BackupRoutes;
    use Routes\RedirectRoutes;
    use Routes\UserRoutes;
    use Routes\AssistantRoutes;
    use Routes\ProblemRoutes;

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
        'GET link-pages'      => 'contributor',
        'POST save'           => 'contributor',
        'POST presence'       => 'contributor',
        'POST image'          => 'contributor',
        'POST meta'           => 'contributor',
        'POST item'           => 'contributor',
        'POST undo'           => 'contributor',
        'POST redo'           => 'contributor',
        'GET page-new'        => 'contributor',
        'POST page-new'       => 'contributor',
        'POST page-duplicate' => 'contributor',
        'GET page-delete'     => 'contributor',
        'POST page-delete'    => 'contributor',
        'POST visibility'     => 'contributor',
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
        'POST job-step'       => 'editor',
        'GET job'             => 'editor',
        'POST job-cancel'     => 'editor',
        'POST share'          => 'contributor',
        'GET plugins'         => 'admin',
        'POST plugin-enable'  => 'admin',
        'POST plugin-disable' => 'admin',
        'POST plugin-check'   => 'admin',
        'POST plugin-install' => 'admin',
        'POST plugin-upload'  => 'admin',
        'GET plugin-remove'   => 'admin',
        'POST plugin-remove'  => 'admin',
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
        'POST admin-bar'      => 'admin',
        'GET search-engines'  => 'admin',
        'POST indexnow'       => 'admin',
        'GET updates'         => 'admin',
        'POST update-check'   => 'admin',
        'POST update-auto'    => 'admin',
        'POST update'         => 'admin',
        'POST update-upload'  => 'admin',
        'POST update-unsigned' => 'admin',
        'GET site-health'     => 'admin',
        'POST health-seen'    => 'admin',
        'POST health-clear'   => 'admin',
        'POST health-delete'  => 'admin',
        'POST health-reporting' => 'admin',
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
        'POST security-permissions' => 'admin',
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
    /** This request doesn't count as activity for the idle timeout (an open editor's presence ping). */
    private bool $quiet = false;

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
        // an open editor's "I'm still here" ping isn't activity: it must not keep an idle session signed in
        $this->quiet = $key === 'POST presence';
        if (($hide = $this->hidden($req, $key)) !== null) {
            return $hide;
        }
        // plugins' pages come after Lou's own routes, which they can't replace (Registry::adminRoute())
        $pluginRoute = array_key_exists($key, self::ROUTES) ? null : $this->plugins()->registry()->route($key);
        if (!array_key_exists($key, self::ROUTES) && $pluginRoute === null) {
            return Response::html(404, 'Not found');
        }
        $need = $pluginRoute['role'] ?? self::ROUTES[$key];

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
            if ($pluginRoute !== null) {
                $response = $this->pluginRoute($pluginRoute, $key);
            } else {
                $method = 'r' . str_replace('-', '', ucwords(strtolower($req->method) . '-' . $route, '-'));
                $response = $this->$method();
            }
            return $need !== null && $req->method === 'GET' && !$this->oauthFlow ? $this->withAdminBar($response) : $response;
        } catch (LouException $e) {
            return $req->wantsJson()
                ? Response::json(422, ['ok' => false, 'message' => $this->trError($e)])
                : $this->page($this->tr('Error'), 'message', ['message' => $this->trError($e), 'error' => true]);
        }
    }

    // ---------------------------------------------------------------- auth

    private function integrations(): Integrations
    {
        if ($this->integrations === null) {
            $app = new App($this->app->root);
            $this->integrations = new Integrations($app, Env::load($app));
        }
        return $this->integrations;
    }

    /** True when the site requires two-step login and the signed-in user hasn't set it up yet. */
    private function mustSetUpTotp(): bool
    {
        $user = $this->session->get('user');
        return !empty($this->app->settings()['require_2fa']) && is_string($user) && !$this->users()->hasTotp($user);
    }

    // ---------------------------------------------------------------- forgotten passwords and invite links (no login)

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
            ProblemLog::for($this->app)->record('email-not-sent', 'admin', "The $purpose link was not emailed because the site address (base_url) is not set. Set it on Settings → General.");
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
        } catch (\Throwable $e) {
            ProblemLog::for($this->app)->record('email-not-sent', 'admin', "The $purpose email could not be sent: " . $e->getMessage());
            return false;
        }
    }

    // ---------------------------------------------------------------- profile (every user, their own)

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
    /** A draft owner in plain words: "user:bence" → "bence", "llm:Claude" → "Claude (assistant)". */
    private function who(string $owner): string
    {
        return str_starts_with($owner, 'llm:')
            ? $this->tr('{name} (assistant)', ['name' => substr($owner, 4)]) : (string) preg_replace('/^user:/', '', $owner);
    }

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
        if (!$this->quiet) {
            $this->session->set('seen', $t);
        }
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

    // ---------------------------------------------------------------- pages + editor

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

    /** Refusals that someone may need to fix (a Cloudflare Access mismatch) go to the problem log, at most once a minute. */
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
        ProblemLog::for($this->app)->record('access-refused', 'admin', "Refused: $why. To turn the check off, put 'cloudflare_access' => false in .env.php");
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

    /** The next undo/redo steps of a page, labelled in the admin language (labels: see inDraft() callers). */
    private function historyState(string $page): array
    {
        return array_map(fn (?string $l) => $l === null ? null : $this->tr($l), (new EditHistory($this->app, $this->draft()))->state($page));
    }

    // ---------------------------------------------------------------- collections (SPEC 4.1, 8)

    /** Collections and taxonomies as this person sees them (their draft). */
    private function collectionsInDraft(): Collections
    {
        $app = $this->draft()->app();
        return Collections::load($app->siteDir, $app->config['languages']);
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

    // ---------------------------------------------------------------- drafts, staging, publishing

    private function owner(): string
    {
        return 'user:' . $this->user();
    }

    /** After a change to this person's draft: rebuild the previews that show it (the editor's, their share links). */
    private function rebuildDraftPreviews(): void
    {
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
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

    /**
     * Draft → staging, then build the staging preview straight away so the reviewer finds it ready, and refresh
     * the other previews (drafts show staging). $ready: whether the preview could be built.
     * @return list<string> the submitted files
     */
    private function submitDraft(Workspace $d, string $summary, bool $force, ?bool &$ready = null): array
    {
        $files = $d->apply($force);
        $ready = (new Previews($this->app))->submitted($this->owner(), $summary, $files, $this->app->siteUrl($this->req), $this->user()) !== null;
        $this->db->audit('editor', 'submit', implode(', ', $files), $this->user());
        return $files;
    }

    // ---------------------------------------------------------------- plugins' admin pages

    /** The enabled plugins (Lou\Plugin\Plugins). */
    private function plugins(): Plugins
    {
        return Plugins::of($this->app);
    }

    /** What a plugin's admin code gets: the request, the user, translations and this admin's layout. */
    private function adminContext(string $plugin): AdminContext
    {
        $ctx = $this->plugins()->context($plugin) ?? throw new LouException('The plugin {id} is not enabled', [], ['id' => $plugin]);
        return new AdminContext($ctx, $this->req, $ctx->db($this->db), [
            'user'   => fn (): ?string => $this->user(),
            'role'   => fn (): string => $this->role(),
            'tr'     => fn (string $m, array $v = []): string => $this->tr($m, $v),
            'page'   => fn (string $title, string $file, array $vars, int $status): Response => $this->page($title, $file, $vars, $status),
            'done'   => fn (string $route, string $message): Response => $this->done($route, $message),
            'doneAt' => fn (string $query, string $message): Response => $this->doneAt($query, $message),
            'time'   => fn (): int => $this->time(),
            'render' => fn (string $file, array $vars): string => $this->renderView($file, $this->viewVars('', $file, $vars)),
        ]);
    }

    /** A plugin's route: "GET submissions" → (new AdminPages($ctx))->rGetSubmissions(). */
    private function pluginRoute(array $route, string $key): Response
    {
        [$method, $name] = explode(' ', $key, 2);
        $fn = 'r' . str_replace('-', '', ucwords(strtolower($method) . '-' . $name, '-'));
        $handler = new $route['class']($this->adminContext($route['plugin']));
        if (!method_exists($handler, $fn)) {
            return Response::html(404, 'Not found');
        }
        return $handler->$fn();
    }

    /** Installed official plugins with a newer version in the last fetched plugin list (no download here). */
    private function pluginUpdateCount(): int
    {
        try {
            return count((new \Lou\Plugin\Manager($this->app))->offers()['updates']);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** The side menu items of the enabled plugins, with their badge counts, for the signed-in user's role. @return list<array<string, mixed>> */
    private function pluginMenu(): array
    {
        $out = [];
        foreach ($this->plugins()->registry()->menu() as $item) {
            if (!Users::atLeast($this->role(), $item['role'])) {
                continue;
            }
            $count = 0;
            if ($item['count'] !== null) {
                try {
                    $count = (int) ($item['count'])($this->adminContext($item['plugin']));
                } catch (\Throwable) {
                }
            }
            $out[] = ['route' => $item['route'], 'label' => $this->tr($item['label']), 'icon' => $item['icon'], 'role' => $item['role'],
                'match' => $item['match'], 'count' => $count, 'title' => $item['countTitle'] !== '' ? $this->tr($item['countTitle'], ['n' => $count]) : ''];
        }
        return $out;
    }

    /** The Dashboard's lines and widgets from the enabled plugins. @return array{glance: list<string>, widgets: list<string>} */
    private function pluginDashboard(): array
    {
        $out = ['glance' => [], 'widgets' => []];
        foreach ($this->plugins()->registry()->dashboards() as $plugin => $fn) {
            try {
                $r = $fn($this->adminContext($plugin));
                array_push($out['glance'], ...array_map('strval', (array) ($r['glance'] ?? [])));
                array_push($out['widgets'], ...array_map('strval', (array) ($r['widgets'] ?? [])));
            } catch (\Throwable $e) {
                ProblemLog::for($this->app)->exception("plugin:$plugin", $e);
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- builds, backups, redirects

    /** For tests: use these integrations (and their mailer) for the test email. */
    public function useIntegrations(Integrations $integrations): void
    {
        $this->integrations = $integrations;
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

    // ---------------------------------------------------------------- theme

    /** Maintenance mode lengths offered in the admin, in minutes (0 = until someone turns it off). */
    public const MAINTENANCE_LENGTHS = [0, 30, 60, 120, 240, 480, 1440];

    private function maintenance(): Maintenance
    {
        return new Maintenance($this->app, $this->now);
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

    // ---------------------------------------------------------------- OAuth (assistants that sign in)

    private function oauth(): OAuth
    {
        return new OAuth($this->db, $this->users(), $this->now);
    }

    /** Errors the app should hear about go back to it; the others (unknown app, foreign address) are shown here. */
    private function consentError(OAuthError $e, string $issuer): Response
    {
        if ($e->redirect !== null) {
            return Response::redirect(OAuth::redirectUrl($e->redirect, ['error' => $e->error, 'error_description' => $e->getMessage(), 'state' => $e->state], $issuer));
        }
        return $this->page($this->tr('Connect an assistant'), 'message', ['message' => $this->tr('The assistant could not be connected: {why}', ['why' => $e->getMessage()]), 'error' => true], 400);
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

    // ---------------------------------------------------------------- admin bar on the live site (Settings → Admin bar)

    private function adminBar(): AdminBar
    {
        return new AdminBar($this->app, $this->now);
    }

    /**
     * A signed admin bar token for the signed-in user, valid as long as their session would be without more activity:
     * the idle limit from now (every admin page refreshes it), never after the session's absolute limit (AdminBar).
     */
    private function adminBarToken(): string
    {
        $exp = min((int) $this->session->get('started', $this->time()) + self::ABSOLUTE_TIMEOUT, $this->time() + self::IDLE_TIMEOUT);
        return $this->adminBar()->token((string) $this->session->get('user'), (int) $this->session->get('sv', 0), $exp);
    }

    /**
     * Every admin page sets (or refreshes) the admin bar cookie, so a tab of the live site shows the bar on its next
     * load; when the bar is off for the site or hidden on the Profile, a cookie this browser still has is removed.
     * With a separate admin address the site link hands the cookie over (siteLink()); here only a parent-domain cookie
     * left by Lou 0.9.0 is removed.
     */
    private function withAdminBar(Response $response): Response
    {
        $bar = $this->adminBar();
        $domain = $bar->cookieDomain();
        $response = $this->withoutLegacyBarCookie($response);
        if ($domain === null || !is_string($this->session->get('user'))) {
            return $response;
        }
        if ($bar->showsFor($this->prefs())) {
            $token = $this->adminBarToken();
            return $response->withCookie(AdminBar::cookie($token, (int) strtok($token, '.'), $this->req->https, $domain));
        }
        return AdminBar::fromRequest($this->req) !== '' ? $response->withCookie(AdminBar::clear($this->req->https, $domain)) : $response;
    }

    /** Removes a Lou 0.9.0 admin bar cookie ("ab", also the one for the site's parent domain, AdminBar::clearLegacy()). */
    private function withoutLegacyBarCookie(Response $response): Response
    {
        foreach ($this->adminBar()->clearLegacy($this->req, $this->req->https) as $cookie) {
            $response = $response->withCookie($cookie);
        }
        return $response;
    }

    /**
     * The top bar's link to the live site. In maintenance mode it hands out a pass (maintenanceBar()); with the admin
     * on its own address and the admin bar on, it first goes through bar.php, which sets the bar's cookie there.
     */
    private function siteLink(?array $maintenance): string
    {
        $site = rtrim($this->app->siteUrl($this->req), '/');
        $bar = $this->adminBar();
        if ($bar->cookieDomain() === null && $bar->showsFor($this->prefs())) {
            $pass = $maintenance !== null ? (string) preg_replace('/^.*\?pass=/', '', $maintenance['siteUrl']) : '';
            return $site . $this->app->endpoint('bar.php') . '?pass=' . rawurlencode($this->adminBarToken()) . ($pass !== '' ? '&m=' . rawurlencode($pass) : '');
        }
        return $maintenance !== null ? $maintenance['siteUrl'] : $site . '/';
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

    /** @param string $view a view in views/, or an absolute path (a plugin's view, see Lou\Plugin\AdminContext::page()) */
    private function page(string $title, string $view, array $vars, int $status = 200, string $layout = 'layout'): Response
    {
        $vars = $this->viewVars($title, $view, $vars);
        $content = $this->renderView($view, $vars);
        $html = $this->renderView($layout, $vars + ['content' => $content]);
        return new Response($status, $html, [
            'Content-Type'            => 'text/html; charset=utf-8',
            'X-Frame-Options'         => 'SAMEORIGIN',
            'Referrer-Policy'         => 'same-origin',
            'Content-Security-Policy' => $this->externalCaptcha ? self::CSP_CAPTCHA : self::CSP,
        ]);
    }

    /** A view (in views/, or an absolute path) rendered with $vars, which come from viewVars(). @param array<string, mixed> $vars */
    private function renderView(string $view, array $vars): string
    {
        $e = static fn (mixed $s): string => Html::escape((string) $s);
        $file = str_starts_with($view, '/') ? $view : __DIR__ . "/views/$view.php";
        $render = static function (string $__file, array $__vars) use ($e): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            require $__file;
            return (string) ob_get_clean();
        };
        return $render($file, $vars);
    }

    /** What every admin view gets ($t, $csrf, $self, $time …) on top of its own $vars. @return array<string, mixed> */
    private function viewVars(string $title, string $view, array $vars): array
    {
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
            // the browser tab shows the live site's icon (copied into the endpoint folder by live builds)
            'tabIcon'     => SiteIcon::forAdmin($this->app),
            'route'       => (string) ($this->req->query['r'] ?? 'dashboard'),
            'requestQuery' => $this->req->query,
            'siteName'    => $this->app->config['name'],
            'baseUrl'     => $this->app->siteUrl($this->req),
            'baseUrlMissing' => !$this->app->baseUrlConfigured(),
            'unpublished' => $this->session->get('user') ? $this->unpublished() : false,
            'staged'      => $this->session->get('user') ? count(Workspace::staging($this->app)->changedFiles()) : 0,
            'drafted'     => $this->session->get('user') ? count($this->draft()->changedFiles()) : 0,
            'needsRebuild' => $this->session->get('user') ? Updater::needsRebuild($this->app) : false,
            // an unfinished publish or rebuild (Lou\Build\Job): the notice to continue or cancel it, for those who publish
            'activeJob'   => $this->session->get('user') && Users::atLeast($this->role(), 'editor') ? \Lou\Build\Job::active($this->app) : null,
            'louVersion'  => App::VERSION,
            // the widest image an upload is kept at: the image hints in admin.js recommend sizes up to it
            'imageMax'    => (int) ($this->app->config['admin']['image_max_width'] ?? 1920),
            // admins: a badge on Updates, and admin.js asks for the daily background check when one is due
            'updateAvailable' => $this->role() === 'admin' && $this->updater()->available(),
            // admins: a badge on Settings → Plugins when the last plugin list has newer versions
            'pluginUpdateCount' => $this->role() === 'admin' && $this->session->get('user') ? $this->pluginUpdateCount() : 0,
            // what enabled plugins add to the side menu (with their badges, e.g. unread submissions)
            'pluginMenu'  => $this->session->get('user') && empty($this->oauthFlow) ? $this->pluginMenu() : [],
            // admins: a badge on Problems with the problems nobody has marked as seen
            'newProblems' => $this->session->get('user') && $this->role() === 'admin' ? $this->newProblems() : 0,
            'updateCheckDue'  => $this->role() === 'admin' && $this->updater()->autoCheckDue($this->time()),
            'flash'       => $this->takeFlash(),
            'maintenance' => $maintenance = ($this->session->get('user') ? $this->maintenanceBar() : null),
            'siteLink'    => $this->session->get('user') && !$this->oauthFlow ? $this->siteLink($maintenance) : null,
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
            'who'         => $this->who(...),
        ];
        return $vars;
    }
}
