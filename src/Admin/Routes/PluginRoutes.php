<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Backup\Backup;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Plugin\Manager;
use Lou\Plugin\Manifest;
use Lou\Plugin\Store;

/**
 * Settings → Plugins: install from Lou's plugin list or a zip, enable, disable, update and remove (Lou\Plugin\Manager).
 *
 * Part of AdminApp (`use`d there): routes and their helpers only. Routes are declared in AdminApp::ROUTES (admins only).
 */
trait PluginRoutes
{
    /** For tests: a Manager with a fake HTTP client, key or rebuild. */
    private ?Manager $pluginManager = null;

    public function usePluginManager(Manager $manager): void
    {
        $this->pluginManager = $manager;
    }

    private function pluginManager(): Manager
    {
        return $this->pluginManager ??= new Manager($this->app);
    }

    private function rGetPlugins(): Response
    {
        $plugins = $this->plugins();
        $manager = $this->pluginManager();
        $rows = [];
        foreach ($plugins->installed() as $id => $m) {
            $rows[$id] = [
                'm'          => $m,
                'enabled'    => $plugins->isEnabled($id),
                'problem'    => $plugins->problems()[$id] ?? null,
                'usage'      => $plugins->isEnabled($id) ? $manager->usage($id) : [],
                'data'       => Store::dataOf($m),
                // its side menu items, for "Adds to the admin"
                'menu'       => array_values(array_map(fn (array $i): string => $this->tr($i['label']), array_filter($plugins->registry()->menu(), fn (array $i): bool => $i['plugin'] === $id))),
            ];
        }
        $offers = $manager->offers();
        return $this->page($this->tr('Plugins'), 'plugins', [
            'rows'         => $rows,
            'available'    => $offers['available'],
            'updates'      => $offers['updates'],
            'checkedAt'    => $manager->index()->cached()['generated'] ?? null,
            'folderProblems' => array_diff_key($plugins->problems(), $rows),
            'localAllowed' => $plugins->localAllowed(),
            'hasTotp'      => $this->users()->hasTotp((string) $this->user()),
            'deprecated'   => \Lou\Plugin\Deprecations::find($this->app),
        ]);
    }

    private function pluginId(): string
    {
        $id = $this->req->input('id');
        if (!preg_match(Manifest::ID, $id)) {
            throw new LouException($this->tr('Unknown plugin'));
        }
        return $id;
    }

    private function rPostPluginEnable(): Response
    {
        $m = $this->pluginManager()->enable($this->pluginId());
        $this->db->audit('admin', 'plugin-enable', $m->id, $this->user());
        return $this->done('plugins', $this->tr('{name} is enabled. The live site was rebuilt.', ['name' => $m->name]));
    }

    private function rPostPluginDisable(): Response
    {
        $id = $this->pluginId();
        $used = $this->pluginManager()->usage($id);
        $name = $this->plugins()->get($id)?->name ?? $id;
        if ($used) {
            throw new LouException($this->tr('{name} can\'t be disabled yet: the site uses it in {files}. Remove it from there first, or ask your assistant to.', ['name' => $name, 'files' => implode(', ', $used)]));
        }
        $m = $this->pluginManager()->disable($id, $this->req->input('with_dependents') === '1');
        $this->db->audit('admin', 'plugin-disable', $m->id, $this->user());
        return $this->done('plugins', $this->tr('{name} is disabled. The live site was rebuilt.', ['name' => $m->name]));
    }

    /** Fetches Lou's plugin list again (the "Check for plugins" button). */
    private function rPostPluginCheck(): Response
    {
        $this->pluginManager()->index()->fetch();
        return $this->done('plugins', $this->tr('The list of plugins is up to date.'));
    }

    /** Installs or updates an official plugin from Lou's plugin list; "Install and enable" enables it too. */
    private function rPostPluginInstall(): Response
    {
        $id = $this->pluginId();
        $wasInstalled = $this->plugins()->get($id) !== null;
        $m = $this->pluginManager()->installFromIndex($id);
        $this->db->audit('admin', $wasInstalled ? 'plugin-update' : 'plugin-install', "$m->id $m->version", $this->user());
        if (!$wasInstalled && $this->req->input('enable') === '1') {
            $this->pluginManager()->enable($id);
            return $this->done('plugins', $this->tr('{name} {version} is installed and enabled.', ['name' => $m->name, 'version' => $m->version]));
        }
        return $this->done('plugins', $wasInstalled
            ? $this->tr('{name} is updated to {version}.', ['name' => $m->name, 'version' => $m->version])
            : $this->tr('{name} {version} is installed. Enable it when you want to use it.', ['name' => $m->name, 'version' => $m->version]));
    }

    /**
     * A plugin zip. Signed by Lou: an official plugin. Unsigned: only with local plugins allowed in .env.php, and only
     * after the admin types their password again (and their two-step code), because it runs code on the server.
     */
    private function rPostPluginUpload(): Response
    {
        $file = $this->req->files['plugin'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
            throw new LouException($this->tr('Choose a plugin zip to upload.'));
        }
        $confirmed = false;
        if ($this->plugins()->localAllowed() && $this->req->input('password') !== '') {
            $me = (string) $this->user();
            if ($this->users()->verify($me, $this->req->input('password')) === null
                || ($this->users()->hasTotp($me) && $this->users()->verifySecondFactor($me, $this->req->input('code'), $this->time()) === null)) {
                $this->db->audit('admin', 'plugin-upload-refused', 'wrong password or code', $me);
                throw new LouException($this->tr('The password or the two-step code is wrong.'));
            }
            $confirmed = true;
        }
        try {
            $m = $this->pluginManager()->installZip((string) $file['tmp_name'], !$confirmed);
        } catch (LouException $e) {
            if (!$confirmed && preg_match('/not signed|signature/', $e->getMessage())) {
                throw new LouException($this->plugins()->localAllowed()
                    ? $this->tr('This zip is not signed by Lou. To install a plugin not made by Lou, type your password with the upload.')
                    : $this->tr('This zip is not signed by Lou. Plugins not made by Lou can only be added when local plugins are allowed in .env.php.'));
            }
            throw $e;
        }
        $this->db->audit('admin', 'plugin-upload', "$m->id $m->version" . ($m->official ? '' : ' (local)'), $this->user());
        return $this->done('plugins', $this->tr('{name} {version} is installed. Enable it when you want to use it.', ['name' => $m->name, 'version' => $m->version]));
    }

    private function rGetPluginRemove(): Response
    {
        $id = (string) ($this->req->query['id'] ?? '');
        $m = $this->plugins()->get($id) ?? throw new LouException($this->tr('Unknown plugin'));
        if ($this->plugins()->isEnabled($id)) {
            throw new LouException($this->tr('Disable {name} before removing it.', ['name' => $m->name]));
        }
        return $this->page($this->tr('Remove {name}', ['name' => $m->name]), 'plugin-remove', ['m' => $m, 'data' => Store::dataOf($m)]);
    }

    private function rPostPluginRemove(): Response
    {
        $id = $this->pluginId();
        $m = $this->plugins()->get($id) ?? throw new LouException($this->tr('Unknown plugin'));
        $deleteData = $this->req->input('data') === 'delete';
        $backup = '';
        if ($this->req->input('backup') === '1') {
            $backup = basename((new Backup($this->app))->create(null, null, 30));
        }
        $this->pluginManager()->remove($id, $deleteData, $this->db);
        $this->db->audit('admin', 'plugin-remove', $id . ($deleteData ? ' (with its data)' : ''), $this->user());
        $message = $deleteData ? $this->tr('{name} and its data were removed.', ['name' => $m->name]) : $this->tr('{name} was removed. Its data was kept.', ['name' => $m->name]);
        return $this->done('plugins', $message . ($backup !== '' ? ' ' . $this->tr('Backup created: {file}.', ['file' => $backup]) : ''));
    }
}
