<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\App;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Setup\Updater;
use Lou\Support\Fs;

/**
 * Updates: checking for, downloading and applying Lou releases.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait UpdateRoutes
{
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
            'releases'   => $u->releasesPage(),
            'unsignedAllowed' => $u->signaturesChecked() && $u->unsignedAllowed(),
            'channel'    => $u->channel(),
            'checkError' => null,
            // an unfinished publish or rebuild: updating waits for it (Updater refuses), the page says why
            'jobWaiting' => \Lou\Build\Job::active($this->app),
            // official plugins with a newer version in the last fetched plugin list (Settings → Plugins updates them)
            'pluginUpdates' => $this->pluginUpdates(),
        ]);
    }

    private function rPostUpdateCheck(): Response
    {
        try {
            $this->updater()->check();
            $this->fetchPluginList();
        } catch (LouException $e) {
            return $this->rGetUpdates(['checkError' => $this->trError($e)]);
        }
        return Response::redirect($this->self() . '?r=updates');
    }

    /** The background check admin.js asks for when the page says one is due (at most once a day). */
    private function rPostUpdateAuto(): Response
    {
        if ($this->updater()->autoCheck($this->time()) !== null) {
            $this->fetchPluginList();   // the plugin list once a day too, for plugin updates
        }
        return Response::json(200, ['ok' => true, 'available' => $this->updater()->available()]);
    }

    /** Fetches Lou's plugin list when plugins are installed; a failure (offline, GitHub down) leaves the last one. */
    private function fetchPluginList(): void
    {
        if (!$this->plugins()->installed()) {
            return;
        }
        try {
            $this->pluginManager()->index()->fetch();
        } catch (\Throwable) {
        }
    }

    /** @return array<string, array{name: string, from: string, to: string}> plugin updates found by the last plugin list */
    private function pluginUpdates(): array
    {
        $out = [];
        try {
            foreach ($this->pluginManager()->offers()['updates'] as $id => $version) {
                $m = $this->plugins()->get((string) $id);
                if ($m !== null) {
                    $out[(string) $id] = ['name' => $m->name, 'from' => $m->version, 'to' => $version];
                }
            }
        } catch (\Throwable) {
        }
        return $out;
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
}
