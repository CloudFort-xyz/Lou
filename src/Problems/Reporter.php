<?php

declare(strict_types=1);

namespace Lou\Problems;

use Lou\Admin\I18n;
use Lou\App;
use Lou\Env;
use Lou\Integrations;
use Lou\Mail\Message;

/**
 * Opt-in reporting of the problem log (SPEC 8.5). Off until an admin turns it on; nothing ever goes to Lou's authors
 * or any other server by itself.
 *
 *  - Email: new problems go to an address the admin chooses (the site's developer), through the site's own mailer,
 *    at most once an hour, several problems in one email. Settings: "problems" in var/settings.json,
 *    {"email": "dev@example.com", "assistant": true} (assistant: include what assistants could not do).
 *  - GitHub: the Site health page links each problem to a new issue on Lou's repository, filled in with issueText().
 *    The person reads it on GitHub and sends it there themselves, or not.
 *
 * Both hold only what the problem log holds, which is redacted (Redact), plus the Lou and PHP versions. The email
 * never holds the admin's address, because a secret admin address should stay out of mailboxes.
 */
final class Reporter
{
    /** At most one report email per this many seconds. */
    public const EVERY = 3600;

    private static bool $scheduled = false;
    private static bool $sending = false;

    /** The reporting settings: an email address ('' = off) and whether assistant problems are included. @return array{email: string, assistant: bool} */
    public static function settings(App $app): array
    {
        $s = (array) ($app->config['problems'] ?? []);
        $email = trim((string) ($s['email'] ?? ''));
        return ['email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '', 'assistant' => (bool) ($s['assistant'] ?? true)];
    }

    /** The kinds of problem a report email holds. @return list<string> */
    public static function kinds(array $settings): array
    {
        return $settings['assistant'] ? ['error', 'warning', 'assistant'] : ['error', 'warning'];
    }

    /**
     * After a problem is noted on the web: send a due report once the response is out (a shutdown function, so the
     * visitor or assistant never waits for the mail server). In the CLI the next admin page sends it.
     */
    public static function soon(string $root): void
    {
        if (self::$scheduled || self::$sending || PHP_SAPI === 'cli') {
            return;
        }
        self::$scheduled = true;
        register_shutdown_function(static function () use ($root): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            self::sendDue($root);
        });
    }

    /**
     * Send the report email if reporting is on, something is unreported and the last one is at least EVERY seconds old.
     * Never throws. @return int how many problems the email held (0 when none was sent)
     */
    public static function sendDue(string $root, ?Integrations $integrations = null, ?int $now = null): int
    {
        if (self::$sending) {
            return 0;
        }
        self::$sending = true;
        try {
            $log = new ProblemLog($root, $now);
            $summary = $log->summary();
            $now ??= time();
            if ($summary['unreported'] === 0 || $now - $summary['reported_at'] < self::EVERY) {
                return 0;
            }
            $app = new App($root);
            $settings = self::settings($app);
            if ($settings['email'] === '') {
                return 0;
            }
            $groups = $log->unreported(self::kinds($settings));
            if ($groups === []) {
                return 0;
            }
            $ids = array_map(static fn (array $g): string => (string) $g['id'], $groups);
            try {
                $integrations ??= new Integrations($app, Env::load($app));
                [$subject, $text] = self::email($app, $groups);
                $integrations->mailer()->send(new Message([$settings['email']], $subject, $text));
                $log->markReported($ids, $now);
                return count($groups);
            } catch (\Throwable $e) {
                $log->markReported([], $now);   // try again in an hour, not on every request
                $log->record('report-failed', 'reporting', $e->getMessage());
                return 0;
            }
        } catch (\Throwable) {
            return 0;
        } finally {
            self::$sending = false;
        }
    }

    /**
     * The report email, in the site's admin language.
     * @param list<array<string, mixed>> $groups
     * @return array{0: string, 1: string} subject and text
     */
    public static function email(App $app, array $groups): array
    {
        $lang = (string) ($app->config['admin_language'] ?? '');
        $t = I18n::load(isset(I18n::LANGUAGES[$lang]) ? $lang : 'en');
        $site = (string) $app->config['name'];
        $subject = '[' . $site . '] ' . $t->plain('{n} new problem on the site|{n} new problems on the site', ['n' => count($groups)]);
        $lines = [$t->plain('Lou noted these problems on {site} ({url}):', ['site' => $site, 'url' => $app->siteUrl()]), ''];
        foreach ($groups as $g) {
            $lines[] = '- ' . self::sentence($t, $g);
            $lines[] = '  ' . str_replace("\n", "\n  ", (string) $g['message']);
            if ((string) $g['where'] !== '') {
                $lines[] = '  ' . $g['where'];
            }
            $lines[] = '  ' . $t->plain('{n} time, last on {date} (UTC), Lou {version}|{n} times, last on {date} (UTC), Lou {version}',
                ['n' => (int) $g['count'], 'date' => gmdate('Y-m-d H:i', (int) $g['last']), 'version' => (string) $g['version']]);
            $lines[] = '';
        }
        $lines[] = $t->plain('The details are on the Site health page of the admin (Dashboard → Site health). Personal data, paths and keys were left out.');
        $lines[] = $t->plain('You get this email because an administrator entered your address under Dashboard → Site health → Reporting. At most one email is sent per hour.');
        return [$subject, implode("\n", $lines)];
    }

    /** A problem's plain sentence in the given language. */
    public static function sentence(I18n $t, array $g): string
    {
        $vars = (array) ($g['vars'] ?? []);
        return $t->plain(ProblemLog::SAY[$g['code']] ?? ProblemLog::SAY['php-error'], array_map('strval', $vars));
    }

    /** The text of a GitHub issue (or a message to a developer) about one problem: redacted, in English. */
    public static function issueText(array $g, int $detailLines = 40): string
    {
        $vars = (array) ($g['vars'] ?? []);
        $say = strtr(ProblemLog::SAY[$g['code']] ?? '', array_combine(array_map(static fn ($k) => '{' . $k . '}', array_keys($vars)), array_map('strval', $vars)) ?: []);
        $detail = implode("\n", array_slice(explode("\n", (string) $g['detail']), 0, $detailLines));
        $note = isset($vars['note']) ? "\nAssistant’s note: " . $vars['note'] . "\n" : '';
        return "**What happened:** $say\n"
            . "**Code:** `{$g['code']}` ({$g['kind']}, in {$g['source']})\n"
            . '**Lou:** ' . $g['version'] . ' · **PHP:** ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . "\n"
            . '**How often:** ' . (int) $g['count'] . ' time(s), from ' . gmdate('Y-m-d', (int) $g['first']) . ' to ' . gmdate('Y-m-d', (int) $g['last']) . "\n"
            . $note . "\n"
            . "```\n" . (str_starts_with($detail, (string) $g['message']) ? $detail   // an exception's trace starts with its message and place
                : $g['message'] . ((string) $g['where'] !== '' ? "\nat " . $g['where'] : '') . ($detail !== '' ? "\n\n" . $detail : '')) . "\n```\n\n"
            . "_From the Site health page of a Lou site. Personal data, paths and keys were left out, and the person sending it read it first._\n";
    }

    /** A link that opens a new, filled-in GitHub issue on $repo (owner/name). Nothing is sent until the person submits it there. */
    public static function issueUrl(array $g, string $repo): string
    {
        $title = '[' . $g['code'] . '] ' . Redact::line(ProblemLog::normalise((string) $g['message']), 120);
        foreach ([40, 15, 5, 0] as $lines) {
            $url = 'https://github.com/' . $repo . '/issues/new?' . http_build_query(['title' => $title, 'body' => self::issueText($g, $lines)], '', '&', PHP_QUERY_RFC3986);
            if (strlen($url) <= 7000) {
                return $url;
            }
        }
        return 'https://github.com/' . $repo . '/issues/new?' . http_build_query(['title' => $title], '', '&', PHP_QUERY_RFC3986);
    }
}
