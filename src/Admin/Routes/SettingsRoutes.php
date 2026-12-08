<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\I18n;
use Lou\Admin\Previews;
use Lou\App;
use Lou\Build\Builder;
use Lou\Build\IndexNow;
use Lou\Build\Maintenance;
use Lou\Content\Site;
use Lou\Env;
use Lou\Http\Response;
use Lou\Integrations;
use Lou\LouException;
use Lou\Mail\MailSettings;
use Lou\Mail\Message;
use Lou\Settings;

/**
 * Settings: site address, email, admin language, endpoint folder, search engines and maintenance mode.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait SettingsRoutes
{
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
            'adminBar'   => [
                'on'     => $this->adminBar()->enabled(),
                'saved'  => isset($this->req->query['bar-saved']),
                'domain' => $this->adminBar()->cookieDomain(),
                'hidden' => $this->prefs()->adminBar === 'off',
                'nginx'  => $this->adminBar()->nginx(),
                'caddy'  => $this->adminBar()->caddy(),
            ],
        ]);
    }

    /** Settings → Admin bar: the bar on the live site for signed-in people, on or off for everyone (AdminBar). */
    private function rPostAdminBar(): Response
    {
        $on = $this->req->input('admin_bar') === 'on';
        $this->adminBar()->setEnabled($on);
        $this->db->audit('admin', 'settings', 'admin_bar ' . ($on ? 'on' : 'off'), $this->user());
        return Response::redirect($this->self() . '?r=settings&bar-saved=1#admin-bar');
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
        Settings::put($this->app, 'mail', $in['mail']);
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

    /** The site-wide default admin language (users can still pick their own under Profile). */
    private function rPostAdminLanguage(): Response
    {
        $lang = $this->req->input('admin_language');
        if ($lang !== '' && !isset(I18n::LANGUAGES[$lang])) {
            throw new LouException($this->tr('Unknown language'));
        }
        Settings::put($this->app, 'admin_language', $lang === '' ? null : $lang);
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
        $app = null;
        Settings::put($this->app, 'endpoint_dir', $dir, function () use (&$app): void {
            $app = new App($this->app->root);
            (new Builder($app))->build();
        });
        $app ??= new App($this->app->root);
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
        Settings::update($this->app, static function (array $s) use ($on): array {
            $s['indexnow'] = ['enabled' => $on, 'key' => (string) ($s['indexnow']['key'] ?? '') ?: IndexNow::newKey()];
            return $s;
        });
        $this->db->audit('admin', 'settings', 'indexnow ' . ($on ? 'on' : 'off'), $this->user());
        (new Builder(new App($this->app->root)))->build();   // publishes or removes the key file
        return $this->done('search-engines', $on
            ? $this->tr('IndexNow is on. Changed pages are sent to the search engines each time you publish.')
            : $this->tr('IndexNow is off.'));
    }

    private function rPostSettings(): Response
    {
        $baseUrl = App::normalizeBaseUrl($this->req->input('base_url'));
        Settings::put($this->app, 'base_url', $baseUrl);
        $this->db->audit('admin', 'settings', 'base_url ' . $baseUrl, $this->user());
        // the sitemap, hreflang and canonical links are built from base_url
        (new Builder(new App($this->app->root)))->build();
        (new Previews($this->app))->rebuild();
        return Response::redirect($this->self() . '?r=settings&saved=1');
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
}
