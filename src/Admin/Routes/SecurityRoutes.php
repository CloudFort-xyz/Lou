<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\AdminAccess;
use Lou\App;
use Lou\Build\Builder;
use Lou\Build\CustomCode;
use Lou\Build\PermissionsPolicy;
use Lou\Captcha\Protection;
use Lou\Captcha\RecaptchaCaptcha;
use Lou\Captcha\TurnstileCaptcha;
use Lou\Env;
use Lou\Http\CloudflareAccess;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Settings;

/**
 * Security and Spam protection: admin address, login protection, captcha keys, CSP, required two-step login.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait SecurityRoutes
{
    /** Security: the live site's Content-Security-Policy (strict, report-only or off). A server setting, so it rebuilds at once. */
    private function rGetSecurity(): Response
    {
        $access = $this->access();
        $base = $access->origin() ?: $this->app->siteUrl($this->req);   // the admin's own address (below), when it has one
        return $this->page($this->tr('Security'), 'security', [
            'cspMode'    => CustomCode::validMode($this->app->config['csp'] ?? null),
            'permissions' => PermissionsPolicy::fromSettings($this->app->settings()['permissions'] ?? null),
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
        $set = [];   // key => new value, null to remove it
        $log = [];

        if (!$access->fromEnv('admin_host')) {
            $host = trim($this->req->input('admin_host'));
            if ($host === '') {
                $set['admin_host'] = null;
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
                $set['admin_host'] = $host;
                $log[] = "admin_host $host";
            }
        }

        if (!$access->fromEnv('cloudflare_access')) {
            $team = trim($this->req->input('cf_team'));
            $aud = trim($this->req->input('cf_aud'));
            if ($team === '' && $aud === '') {
                $set['cloudflare_access'] = null;
                $log[] = 'cloudflare_access off';
            } else {
                $team = CloudflareAccess::normalizeTeam($team);
                $aud = CloudflareAccess::normalizeAud($aud);
                $verifier = new CloudflareAccess($team, $aud, $this->app->varDir . '/cloudflare-access.json', $access->http(), $this->time());
                if ($verifier->verify($this->req->header(CloudflareAccess::HEADER)) === null) {
                    throw new LouException($this->tr('This page was not opened through Cloudflare Access with that team and application, so the check would lock everyone out. Reason: {reason}', ['reason' => $verifier->failure()]));
                }
                $set['cloudflare_access'] = ['team' => $team, 'aud' => $aud];
                $log[] = "cloudflare_access $team";
            }
        }

        $changed = Settings::update($this->app, static function (array $s) use ($set): array {
            foreach ($set as $key => $value) {
                if ($value === null) {
                    unset($s[$key]);
                } else {
                    $s[$key] = $value;
                }
            }
            return $s;
        }, fn () => (new Builder(new App($this->app->root)))->build());   // the web root's .htaccess limits the admin address to the admin folder

        if (!$changed) {
            return $this->done('security#admin-host', $this->tr('Nothing changed.'));
        }
        $this->db->audit('admin', 'settings', implode(', ', $log), $this->user());
        return $this->done('security#admin-host', $this->tr('Saved. The live site was rebuilt.'));
    }

    private function originFor(string $host): string
    {
        return (parse_url((string) $this->app->config['base_url'], PHP_URL_SCHEME) === 'http' ? 'http' : 'https') . '://' . $host;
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
        Settings::update($this->app, static function (array $s) use ($in): array {
            $s['protection'] = ['login' => $in] + (array) ($s['protection'] ?? []);
            return $s;
        });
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
        $extra += ['formsOn' => $this->plugins()->isActive('forms')];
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
        $strength = isset(Protection::STRENGTHS[$strength]) ? $strength : 'normal';
        Settings::update($this->app, static function (array $s) use ($forms, $strength): array {
            $s['protection'] = ['forms' => $forms, 'strength' => $strength] + (array) ($s['protection'] ?? []);
            return $s;
        }, fn () => (new Builder(new App($this->app->root)))->build());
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
        if ($remove) {
            Env::storeAdminSecret($this->app, "{$type}_secret", null);
        } elseif ($secret !== '') {
            Env::storeAdminSecret($this->app, "{$type}_secret", $secret);
        }
        $minScore = max(0.1, min(0.9, round((float) $this->req->input('min_score'), 1)));
        // forms that use this service carry its site key in their HTML
        $rebuild = (bool) array_filter(array_keys((array) ($this->app->config['forms'] ?? [])), fn ($id): bool => $protection->formCaptcha((string) $id) === $type);
        Settings::update($this->app, static function (array $s) use ($type, $remove, $siteKey, $minScore): array {
            $keys = (array) ($s['protection']['keys'] ?? []);
            if ($remove) {
                unset($keys[$type]);
            } else {
                $keys[$type] = $siteKey;
                if ($type === 'recaptcha') {
                    $keys['recaptcha_min_score'] = $minScore;
                }
            }
            $s['protection'] = ['keys' => $keys] + (array) ($s['protection'] ?? []);
            return $s;
        }, $rebuild ? fn () => (new Builder(new App($this->app->root)))->build() : null);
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
        Settings::put($this->app, 'admin_slug', $slug);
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
        Settings::put($this->app, 'csp', $mode === CustomCode::CSP_STRICT ? null : $mode, fn () => (new Builder(new App($this->app->root)))->build());
        $this->db->audit('admin', 'settings', "csp $mode", $this->user());
        return $this->done('security', match ($mode) {
            CustomCode::CSP_STRICT => $this->tr('The strict security policy is on again. The live site was rebuilt.'),
            CustomCode::CSP_REPORT => $this->tr('The security policy now only reports problems in the browser console. The live site was rebuilt.'),
            default                => $this->tr('The security policy is off. The live site was rebuilt.'),
        });
    }

    /**
     * Browser features (camera, microphone, location): off, the site itself, or the site and some outside addresses
     * (a chat widget or a map in a frame). Admins only, a server setting, so assistants and site files can't open
     * the visitor's camera. Rebuilds the live site, whose .htaccess carries the Permissions-Policy header.
     */
    private function rPostSecurityPermissions(): Response
    {
        $modes = array_map('strval', array_filter((array) ($this->req->post['mode'] ?? []), 'is_string'));
        $origins = array_map('strval', array_filter((array) ($this->req->post['origins'] ?? []), 'is_string'));
        foreach (PermissionsPolicy::FEATURES as $f) {
            if (($modes[$f] ?? '') !== PermissionsPolicy::ORIGINS) {
                continue;
            }
            $lines = preg_split('/[\s,]+/', $origins[$f] ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($lines as $line) {
                if (PermissionsPolicy::origin($line) === null) {
                    throw new LouException($this->tr('“{address}” is not a full https:// address, such as https://chat.example.com.', ['address' => $line]));
                }
            }
            if (count(array_unique(array_map(PermissionsPolicy::origin(...), $lines))) > PermissionsPolicy::MAX_ORIGINS) {
                throw new LouException($this->tr('Add at most {n} addresses per feature.', ['n' => PermissionsPolicy::MAX_ORIGINS]));
            }
        }
        $policy = PermissionsPolicy::fromInput($modes, $origins);
        $changed = Settings::put($this->app, 'permissions', $policy->toSettings(), fn () => (new Builder(new App($this->app->root)))->build());
        if (!$changed) {
            return $this->done('security#permissions', $this->tr('Nothing changed.'));
        }
        $this->db->audit('admin', 'settings', 'permissions ' . implode(', ', array_map(static fn (string $f): string => "$f=" . $policy->allowlist($f), PermissionsPolicy::FEATURES)), $this->user());
        return $this->done('security#permissions', $this->tr('Browser features saved. The live site was rebuilt.'));
    }

    /** Require two-step login for everyone (or not). Admins turn it on for themselves first, so they can't lock themselves out. */
    private function rPostSecurity2fa(): Response
    {
        $on = $this->req->input('require_2fa') === '1';
        if ($on && !$this->users()->hasTotp((string) $this->user())) {
            throw new LouException($this->tr('Turn on two-step login for yourself first, on your Profile page.'));
        }
        Settings::put($this->app, 'require_2fa', $on);
        $this->db->audit('admin', 'settings', 'require_2fa ' . ($on ? 'on' : 'off'), $this->user());
        return $this->done('security#two-step-policy', $on ? $this->tr('Two-step login is now required. People without it set it up the next time they open the admin.')
            : $this->tr('Two-step login is optional again.'));
    }
}
