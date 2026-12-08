<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\I18n;
use Lou\Admin\Prefs;
use Lou\Admin\Totp;
use Lou\Content\Site;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Support\QrCode;

/**
 * Profile: every user's own settings, password and two-step login.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait ProfileRoutes
{
    private function rGetProfile(array $extra = []): Response
    {
        $site = Site::load($this->app);
        return $this->page($this->tr('Profile'), 'profile', [
            'prefs'         => $this->prefs(),
            'adminBarOn'    => $this->adminBar()->enabled(),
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
            'accent' => $in('accent'),
            // the checkbox is only there while the site has the admin bar on; otherwise the choice stays as it was
            'admin_bar' => $in('admin_bar_field') === '1' ? ($in('admin_bar') === '1' ? '' : 'off') : $this->prefs()->adminBar]);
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
}
