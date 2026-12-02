<?php

declare(strict_types=1);

namespace Lou\Captcha;

use Lou\App;
use Lou\LouException;
use Lou\Support\Arr;

/**
 * Login and spam protection settings, as the admin set them (protection in var/settings.json, Admin → Security and
 * Settings → Spam protection), falling back to site/config.php for forms and captcha site keys.
 *
 * The admin's choices are server settings: site files (and so an assistant's draft) can't weaken them.
 *
 *   'protection' => [
 *     'login' => ['captcha' => 'after', 'provider' => 'builtin', 'after' => 3, 'ip_limit' => 10, 'account_limit' => 20, 'notify' => true],
 *     'forms' => ['contact' => ['captcha' => 'builtin', 'max' => 5, 'window' => 600]],
 *     'keys'  => ['turnstile' => '<site key>', 'recaptcha' => '<site key>', 'recaptcha_min_score' => 0.5],
 *     'strength' => 'normal',
 *   ]
 */
final class Protection
{
    /** Spam checks a form or the login can use. 'builtin' is ProofOfWork. */
    public const CAPTCHAS = ['builtin', 'turnstile', 'recaptcha'];
    /** The ones that need keys from an outside service. */
    public const EXTERNAL = ['turnstile', 'recaptcha'];
    /** When the login asks for the check: never, after a few failed attempts, or every time. */
    public const LOGIN_MODES = ['off', 'after', 'always'];
    /** Built-in check: the largest number a browser may have to try (on average it tries half). */
    public const STRENGTHS = ['light' => 20000, 'normal' => 100000, 'strong' => 500000];

    public const LOGIN_DEFAULTS = ['captcha' => 'after', 'provider' => 'builtin', 'after' => 3, 'ip_limit' => 10, 'account_limit' => 20, 'notify' => true];
    public const FORM_DEFAULTS = ['max' => 5, 'window' => 600];

    public function __construct(private readonly App $app)
    {
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return (array) ($this->app->config['protection'] ?? []);
    }

    /**
     * Login protection with defaults filled in and values kept in range.
     * @return array{captcha: string, provider: string, after: int, ip_limit: int, account_limit: int, notify: bool}
     */
    public function login(): array
    {
        return self::normaliseLogin((array) ($this->settings()['login'] ?? []));
    }

    /** @return array{captcha: string, provider: string, after: int, ip_limit: int, account_limit: int, notify: bool} */
    public static function normaliseLogin(array $in): array
    {
        $l = $in + self::LOGIN_DEFAULTS;
        return [
            'captcha'       => in_array($l['captcha'], self::LOGIN_MODES, true) ? $l['captcha'] : self::LOGIN_DEFAULTS['captcha'],
            'provider'      => in_array($l['provider'], self::CAPTCHAS, true) ? $l['provider'] : 'builtin',
            'after'         => max(1, min(50, (int) $l['after'])),
            'ip_limit'      => max(3, min(1000, (int) $l['ip_limit'])),
            'account_limit' => max(3, min(1000, (int) $l['account_limit'])),
            'notify'        => (bool) $l['notify'],
        ];
    }

    /** Spam check of forms that don't choose one. */
    public const FORM_DEFAULT_CAPTCHA = 'builtin';

    /**
     * The spam check a form uses: the admin's choice if there is one, else 'captcha' in site/config.php, else the
     * built-in check. 'none' (or false) turns it off. Null: none.
     */
    public function formCaptcha(string $formId): ?string
    {
        $admin = $this->settings()['forms'][$formId]['captcha'] ?? null;
        $type = is_string($admin) ? $admin : ($this->app->config['forms'][$formId]['captcha'] ?? self::FORM_DEFAULT_CAPTCHA);
        return is_string($type) && $type !== '' && $type !== 'none' ? $type : null;
    }

    /** True when the admin chose the form's spam check (so site/config.php no longer decides). */
    public function formCaptchaFromAdmin(string $formId): bool
    {
        return is_string($this->settings()['forms'][$formId]['captcha'] ?? null);
    }

    /**
     * Submissions allowed per visitor and form: the admin's numbers, else the form's or the site's 'rate_limit' in config.
     * @return array{max: int, window: int}
     */
    public function formRateLimit(string $formId): array
    {
        $cfg = (array) ($this->app->config['forms'][$formId]['rate_limit'] ?? $this->app->config['rate_limit'] ?? []);
        $l = (array) ($this->settings()['forms'][$formId] ?? []) + $cfg + self::FORM_DEFAULTS;
        return ['max' => max(1, (int) $l['max']), 'window' => max(60, (int) $l['window'])];
    }

    /** Public site key of an outside captcha: the admin's, else captcha.<type>.site_key in site/config.php. */
    public function siteKey(string $type): string
    {
        $admin = $this->settings()['keys'][$type] ?? null;
        return is_string($admin) && $admin !== '' ? $admin : (string) Arr::get($this->app->config, "captcha.$type.site_key", '');
    }

    public function recaptchaMinScore(): float
    {
        $s = $this->settings()['keys']['recaptcha_min_score'] ?? Arr::get($this->app->config, 'captcha.recaptcha.min_score', 0.5);
        return max(0.0, min(1.0, (float) $s));
    }

    public function strength(): string
    {
        $s = $this->settings()['strength'] ?? 'normal';
        return isset(self::STRENGTHS[$s]) ? $s : 'normal';
    }

    /** Largest number the built-in check may use. */
    public function powMax(): int
    {
        return self::STRENGTHS[$this->strength()];
    }

    /** @throws LouException for anything but a known spam check (or null / 'none') */
    public static function validCaptcha(?string $type): ?string
    {
        if ($type === null || $type === '' || $type === 'none') {
            return null;
        }
        if (!in_array($type, self::CAPTCHAS, true)) {
            throw new LouException("Unknown captcha '$type'");
        }
        return $type;
    }
}
