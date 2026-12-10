<?php

declare(strict_types=1);

namespace Lou\Plugin\Newsletter;

use Lou\Integrations;
use Lou\LouException;
use Lou\Plugin\Forms\Action;
use Lou\Plugin\Forms\FormRun;
use Lou\Support\Arr;

/** The forms action ['subscribe', 'provider' => 'mailchimp'|'mailerlite'|'webhook', …]: adds the email to the list. */
final class Subscribe implements Action
{
    public function run(FormRun $run, array $action): void
    {
        $provider = (string) ($action['provider'] ?? throw new LouException("Subscribe action needs 'provider'"));
        $email = $run->data[(string) ($action['email_field'] ?? 'email')] ?? '';
        $fields = array_filter(['name' => $run->data['name'] ?? '', 'lang' => $run->lang]);
        $list = (string) ($action['list'] ?? $action['group'] ?? '');
        $now = gmdate('c', $run->time);
        $error = null;
        try {
            self::provider($run->integrations, $provider, $action)->subscribe($email, $fields);
            $status = 'synced';
        } catch (\Throwable $e) {
            $status = 'failed';
            $error = $e;
        }
        $run->db->run(
            'INSERT INTO subscribers (email, name, provider, list, status, error, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (email, provider, list) DO UPDATE SET status = excluded.status, error = excluded.error, updated_at = excluded.updated_at',
            [$email, $fields['name'] ?? null, $provider, $list, $status, $error ? mb_substr($error->getMessage(), 0, 500) : null, $now, $now],
        );
        if ($error !== null) {
            throw $error;
        }
    }

    /** @param array<int|string, mixed> $opts the action's options, overriding config newsletter.<provider> */
    public static function provider(Integrations $i, string $provider, array $opts = []): Provider
    {
        $o = $opts + (array) Arr::get($i->app->config, "newsletter.$provider", []);
        return match ($provider) {
            'mailchimp'  => new MailchimpProvider(
                $i->http,
                (string) $i->env->require('mailchimp_key'),
                (string) ($o['list'] ?? throw new LouException('Mailchimp needs a list id')),
                (bool) ($o['double_opt_in'] ?? true),
                (array) ($o['tags'] ?? []),
            ),
            'mailerlite' => new MailerLiteProvider(
                $i->http,
                (string) $i->env->require('mailerlite_key'),
                isset($o['group']) ? (string) $o['group'] : null,
            ),
            'webhook'    => new WebhookProvider($i->webhook((string) ($o['webhook'] ?? throw new LouException("Newsletter webhook needs 'webhook' (a name in .env.php webhooks)")))),
            default      => throw new LouException("Unknown newsletter provider '$provider'"),
        };
    }
}
