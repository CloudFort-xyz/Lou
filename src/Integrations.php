<?php

declare(strict_types=1);

namespace Lou;

use Lou\Captcha\Captcha;
use Lou\Captcha\ProofOfWork;
use Lou\Captcha\Protection;
use Lou\Captcha\RecaptchaCaptcha;
use Lou\Captcha\TurnstileCaptcha;
use Lou\Db\Database;
use Lou\Http\CurlHttpClient;
use Lou\Http\HttpClient;
use Lou\Http\Webhook;
use Lou\Mail\LogMailer;
use Lou\Mail\Mailer;
use Lou\Mail\PhpMailerMailer;
use Lou\Newsletter\MailchimpProvider;
use Lou\Newsletter\MailerLiteProvider;
use Lou\Newsletter\Provider;
use Lou\Newsletter\WebhookProvider;
use Lou\Support\Arr;

/**
 * Builds the configured mailer, newsletter providers, captchas and webhooks.
 * Non-secret settings come from site/config.php, secrets from .env.php.
 */
final class Integrations
{
    private ?Mailer $mailer = null;

    public function __construct(
        public readonly App $app,
        public readonly Env $env,
        public readonly HttpClient $http = new CurlHttpClient(),
    ) {
    }

    private function config(string $path, mixed $default = null): mixed
    {
        return Arr::get($this->app->config, $path, $default);
    }

    public function mailer(): Mailer
    {
        return $this->mailer ??= match ($this->config('mail.transport', 'smtp')) {
            'log'   => new LogMailer($this->app->varDir . '/mail.log', $this->logSender()),
            'smtp'  => new PhpMailerMailer(
                (array) $this->env->require('smtp'),
                (string) ($this->config('mail.from') ?? throw new LouException("Missing 'mail.from' in site/config.php")),
                (string) $this->config('mail.from_name', $this->app->config['name']),
            ),
            default => throw new LouException("Unknown mail.transport '{$this->config('mail.transport')}'"),
        };
    }

    /**
     * The sender written to var/mail.log. Logged emails are never delivered, so mail.from may be empty:
     * then a no-reply address on the site's host stands in (noreply@localhost without a site address).
     */
    private function logSender(): string
    {
        $from = trim((string) $this->config('mail.from', ''));
        if ($from !== '') {
            return $from;
        }
        $host = strtolower((string) parse_url((string) $this->config('base_url', ''), PHP_URL_HOST));
        return 'noreply@' . ($host !== '' ? preg_replace('/^www\./', '', $host) : 'localhost');
    }

    /** For tests and future transports (SES, SendGrid…). */
    public function useMailer(Mailer $mailer): void
    {
        $this->mailer = $mailer;
    }

    /** @param array<string, mixed> $opts the action's options, overriding config newsletter.<provider> */
    public function newsletter(string $provider, array $opts = []): Provider
    {
        $o = $opts + (array) $this->config("newsletter.$provider", []);
        return match ($provider) {
            'mailchimp'  => new MailchimpProvider(
                $this->http,
                (string) $this->env->require('mailchimp_key'),
                (string) ($o['list'] ?? throw new LouException('Mailchimp needs a list id')),
                (bool) ($o['double_opt_in'] ?? true),
                (array) ($o['tags'] ?? []),
            ),
            'mailerlite' => new MailerLiteProvider(
                $this->http,
                (string) $this->env->require('mailerlite_key'),
                isset($o['group']) ? (string) $o['group'] : null,
            ),
            'webhook'    => new WebhookProvider($this->webhook((string) ($o['webhook'] ?? throw new LouException("Newsletter webhook needs 'webhook' (a name in .env.php webhooks)")))),
            default      => throw new LouException("Unknown newsletter provider '$provider'"),
        };
    }

    /**
     * @param string $purpose what a built-in puzzle is for ('login', 'form:contact'): one made for something else fails
     * @param Database|null $db remembers solved built-in puzzles, so each works once
     */
    public function captcha(string $name, string $purpose = '', ?Database $db = null, ?int $now = null): Captcha
    {
        $protection = new Protection($this->app);
        return match ($name) {
            'builtin'   => new ProofOfWork($this->powKey(), $db, $protection->powMax(), $purpose, $now),
            'turnstile' => new TurnstileCaptcha($this->http, (string) $this->env->require('turnstile_secret')),
            'recaptcha' => new RecaptchaCaptcha($this->http, (string) $this->env->require('recaptcha_secret'), $protection->recaptchaMinScore()),
            default     => throw new LouException("Unknown captcha '$name'"),
        };
    }

    /** Key that signs built-in puzzles (derived from the app key, so it signs nothing else). */
    private function powKey(): string
    {
        return hash_hmac('sha256', 'captcha-pow', $this->env->appKey());
    }

    /** A webhook by name: the URL lives in .env.php under webhooks.<name>. */
    public function webhook(string $name): Webhook
    {
        $url = $this->env->get("webhooks.$name") ?? throw new LouException("Missing webhook URL 'webhooks.$name' in .env.php");
        return new Webhook($this->http, (string) $url, $this->env->get('webhook_secret'));
    }
}
