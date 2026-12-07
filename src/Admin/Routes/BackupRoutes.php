<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\Previews;
use Lou\Backup\Backup;
use Lou\Content\Workspace;
use Lou\Db\Database;
use Lou\Http\Response;
use Lou\LouException;

/**
 * Backups: create, download, restore and clean up (SPEC 8.2).
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait BackupRoutes
{
    private function rGetBackups(): Response
    {
        $files = array_reverse(array_map('basename', glob($this->app->varDir . '/backups/*.zip') ?: []));
        $sizes = $contains = [];
        foreach ($files as $f) {
            $path = $this->app->varDir . "/backups/$f";
            $sizes[$f] = filesize($path);
            $manifest = Backup::manifest($path);
            $contains[$f] = $manifest ? Backup::partsOf($manifest) : null;
        }
        return $this->page($this->tr('Backups'), 'backups', ['files' => $files, 'sizes' => $sizes, 'contains' => $contains, 'parts' => $this->backupParts()]);
    }

    private function rGetBackupNew(): Response
    {
        return $this->page($this->tr('Create backup'), 'backup-new', [
            'parts' => $this->backupParts(), 'partSizes' => (new Backup($this->app))->sizes(), 'defaults' => Backup::defaultParts(),
        ]);
    }

    private function rGetBackupRestore(): Response
    {
        return $this->page($this->tr('Restore a backup'), 'backup-restore', ['parts' => $this->backupParts()]);
    }

    /** @return array<string, array{0: string, 1: string}> part => [name, what it holds], in Backup::PARTS order */
    private function backupParts(): array
    {
        return [
            'content'  => [$this->tr('Pages and texts'), $this->tr('Every page in every language, the menu, redirects and site settings.')],
            'media'    => [$this->tr('Uploaded images'), $this->tr('Images and files added in the editor.')],
            'design'   => [$this->tr('Design'), $this->tr('Templates, styles, scripts and the design’s own images.')],
            'database' => [$this->tr('Form submissions and subscribers'), $this->tr('Also the activity log and connected assistants.')],
            'history'  => [$this->tr('Edit history'), $this->tr('Older versions of every published change. Only needed to undo old changes, and can be large.')],
            'themes'   => [$this->tr('Stored themes'), $this->tr('Earlier designs you can switch back to.')],
        ];
    }

    /** @return list<string>|null the parts ticked in the form, or null when the form had no part choice */
    private function chosenParts(): ?array
    {
        if ($this->req->input('parts_chosen') !== '1') {
            return null;
        }
        $parts = Backup::parts(array_values(array_intersect($this->req->inputs('parts'), Backup::PARTS)));
        if ($parts === []) {
            throw new LouException($this->tr('Choose at least one thing to include.'));
        }
        return $parts;
    }

    /** "Pages and texts, Design" */
    private function partNames(array $parts): string
    {
        $names = $this->backupParts();
        return implode(', ', array_map(static fn ($p) => $names[$p][0], $parts));
    }

    private function rPostBackup(): Response
    {
        $parts = $this->chosenParts();
        $file = (new Backup($this->app))->create(null, null, 30, $parts);
        $parts ??= Backup::defaultParts();
        $this->db->audit('admin', 'backup', basename($file) . ' (' . implode(', ', $parts) . ')', $this->user());
        return $this->done('backups', $this->tr('Backup created: {file}.', ['file' => basename($file)]));
    }

    private function rGetDownload(): Response
    {
        $name = basename((string) ($this->req->query['file'] ?? ''));
        $path = $this->app->varDir . "/backups/$name";
        if (!Backup::validName($name) || !is_file($path)) {
            throw new LouException($this->tr('Unknown backup'));
        }
        return new Response(200, (string) file_get_contents($path), [
            'Content-Type' => 'application/zip', 'Content-Disposition' => "attachment; filename=\"$name\"",
        ]);
    }

    private function rPostBackupDelete(): Response
    {
        $name = $this->req->input('file');
        if (!(new Backup($this->app))->delete($name)) {
            throw new LouException($this->tr('Unknown backup'));
        }
        $this->db->audit('admin', 'backup-delete', $name, $this->user());
        return $this->done('backups', $this->tr('Backup {file} deleted.', ['file' => $name]));
    }

    /**
     * Clean up: pick a rule (made before a date and time, or all but the newest N), see what it matches, untick
     * the ones to keep, then delete. The rule form is a GET, so nothing is deleted until the list is sent.
     */
    private function rGetBackupCleanup(): Response
    {
        $q = $this->req->query;
        $mode = in_array($q['mode'] ?? '', ['before', 'keep'], true) ? (string) $q['mode'] : '';
        $beforeInput = is_string($q['before'] ?? null) ? substr($q['before'], 0, 16) : '';
        $keepInput = is_string($q['keep'] ?? null) ? trim($q['keep']) : '';
        $backup = new Backup($this->app);
        $all = $backup->all();
        $items = null;
        $error = '';
        if ($mode === 'before') {
            $before = $this->localTime($beforeInput, is_string($q['before_utc'] ?? null) ? $q['before_utc'] : '');
            if ($before === null) {
                $error = $this->tr('Pick a date and time.');
            } else {
                $items = $backup->cleanupCandidates($before, null);
            }
        } elseif ($mode === 'keep') {
            if (!preg_match('/^\d{1,4}$/', $keepInput) || (int) $keepInput < 1) {
                $error = $this->tr('Enter how many backups to keep (1 or more).');
            } else {
                $items = $backup->cleanupCandidates(null, (int) $keepInput);
            }
        }
        return $this->page($this->tr('Clean up backups'), 'backup-cleanup', [
            'all' => $all, 'items' => $items, 'error' => $error, 'mode' => $mode ?: 'before',
            'beforeInput' => $beforeInput, 'keepInput' => $keepInput !== '' ? $keepInput : '10',
            'zone' => $this->prefs()->timezone,
            'bytes' => $items ? array_sum(array_column($items, 'size')) : 0,
        ]);
    }

    /** Delete the ticked backups. A name that is no longer there (deleted meanwhile) is skipped. */
    private function rPostBackupCleanup(): Response
    {
        $files = $this->req->post['file'] ?? [];
        $files = array_values(array_unique(array_filter(array_map('strval', is_array($files) ? $files : []))));
        if ($files === []) {
            throw new LouException($this->tr('Choose at least one backup'));
        }
        $backup = new Backup($this->app);
        $deleted = [];
        foreach ($files as $f) {
            if ($backup->delete($f)) {
                $deleted[] = $f;
            }
        }
        if ($deleted) {
            $this->db->audit('admin', 'backup-cleanup', count($deleted) . ' backups: ' . implode(', ', $deleted), $this->user());
        }
        return $this->done('backups', $this->tr('Deleted {n} backup.|Deleted {n} backups.', ['n' => count($deleted)]));
    }

    /**
     * A date and time typed into a datetime-local field, as Unix time. It is in the time zone picked under Profile;
     * without one, in the browser's (admin.js sends it along as UTC in $utc), else UTC.
     */
    private function localTime(string $local, string $utc): ?int
    {
        $zone = $this->prefs()->timezone;
        if ($zone === '' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?Z$/', $utc)) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', substr($utc, 0, 16), new \DateTimeZone('UTC'));
            return $d ? $d->getTimestamp() : null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/', $local)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat(strlen($local) === 10 ? '!Y-m-d' : '!Y-m-d\TH:i', $local, new \DateTimeZone($zone ?: 'UTC'));
        return $d ? $d->getTimestamp() : null;
    }

    private function rPostRestore(): Response
    {
        $file = $this->req->files['backup'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
            throw new LouException($this->tr('Upload a backup .zip'));
        }
        $password = $this->req->input('password') ?: null;
        $staging = Workspace::staging($this->app);
        $r = (new Backup($this->app))->restoreToStaging((string) $file['tmp_name'], $password, $this->chosenParts(), $staging);
        $this->db = new Database($this->app->databaseFile());
        $name = mb_substr(basename(str_replace('\\', '/', (string) ($file['name'] ?? ''))), 0, 100) ?: 'a backup';
        $this->db->audit('admin', 'restore', basename($r['safety']) . ' → staging: ' . count($r['files']) . ' files (' . implode(', ', $r['parts']) . ')', $this->user());
        $previews = new Previews($this->app);
        if (!array_intersect(['content', 'media', 'design'], $r['parts'])) {
            return $this->done('backups', $this->tr('Restored: {parts}. The site itself was not changed. The current state was saved as {file}.', ['parts' => $this->partNames($r['parts']), 'file' => basename($r['safety'])]));
        }
        if ($r['files'] === []) {
            return $this->done('backups', $this->tr('The backup’s content is the same as the live site, so nothing was put on Review. The current state was saved as {file}.', ['file' => basename($r['safety'])]));
        }
        $staging->addSubmission($this->owner(), "Restore from $name", $r['files']);
        $p = $previews->staging($this->app->siteUrl($this->req), $this->user());
        $previews->rebuild(null, $p ? [$p['token']] : []);
        return $this->done('review', $this->tr('The backup is on Review ({n} change). Check the preview, then publish. The current state was saved as {file}.|The backup is on Review ({n} changes). Check the preview, then publish. The current state was saved as {file}.', ['n' => count($r['files']), 'file' => basename($r['safety'])]));
    }
}
