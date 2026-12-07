<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Content\History;
use Lou\Content\RedirectTable;
use Lou\Content\Site;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Support\Csv;
use Lou\Support\Fs;
use Lou\Support\Xlsx;

/**
 * Redirects (under Settings), with CSV/Excel import and export.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait RedirectRoutes
{
    private function rGetRedirects(): Response
    {
        $file = $this->app->siteDir . '/redirects.json';
        $site = Site::load($this->app);
        return $this->page($this->tr('Redirects'), 'redirects', ['entries' => is_file($file) ? Fs::readJson($file) : [], 'site' => $site,
            'undo' => $this->redirectUndo()]);
    }

    private function rPostRedirect(): Response
    {
        $file = $this->app->siteDir . '/redirects.json';
        $entries = is_file($file) ? Fs::readJson($file) : [];
        $from = $this->req->input('from');
        $action = $this->req->input('action');
        $entries = array_values(array_filter($entries, fn ($e) => $e['from'] !== $from));
        if ($action !== 'delete') {
            if (!preg_match('#^/[^\s"\\\\]*\z#', $from) || preg_match('#(^|/)\.\.?(/|$)#', $from)) {
                throw new LouException($this->tr("Redirect sources must start with '/' and contain no spaces, quotes or ./.. segments"));
            }
            $entry = ['from' => $from];
            if ($action === '410') {
                $entry['status'] = 410;
            } elseif (preg_match('#^https?://#', $this->req->input('url'))) {
                if (!\Lou\Build\Redirects::safeTarget($this->req->input('url'))) {
                    throw new LouException('The address may not contain spaces, quotes, backslashes or line breaks');
                }
                $entry['to'] = $this->req->input('url');
            } else {
                [$pid, $plang] = array_pad(explode('|', $this->req->input('target'), 2), 2, '');
                $entry['to'] = ['page' => $pid, 'lang' => $plang];
            }
            $entries[] = $entry;
        }
        usort($entries, fn ($a, $b) => strcmp($a['from'], $b['from']));
        Fs::writeJson($file, $entries);
        $this->db->audit('admin', 'redirect', "$action $from", $this->user());
        return $this->done('redirects', match ($action) {
            'delete' => $this->tr('Redirect from {from} deleted. It goes live with the next publish.', ['from' => $from]),
            '410'    => $this->tr('{from} now answers 410 Gone. It goes live with the next publish.', ['from' => $from]),
            default  => $this->tr('Redirect from {from} saved. It goes live with the next publish.', ['from' => $from]),
        });
    }

    /** The redirect list as a spreadsheet (CSV or .xlsx), in the same columns the import reads. */
    private function rGetRedirectsExport(): Response
    {
        $file = $this->app->siteDir . '/redirects.json';
        $rows = $this->redirectTable()->export(is_file($file) ? Fs::readJson($file) : []);
        $name = 'redirects-' . gmdate('Ymd');
        $this->db->audit('admin', 'redirects-export', (string) (count($rows) - 1), $this->user());
        if (($this->req->query['format'] ?? '') === 'xlsx') {
            return new Response(200, Xlsx::write($rows, 'Redirects'), [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"$name.xlsx\""]);
        }
        return new Response(200, Csv::write($rows), ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"$name.csv\""]);
    }

    /** Upload form, or (with id) the preview of an uploaded file: what would change, before anything does. */
    private function rGetRedirectsImport(): Response
    {
        $id = (string) ($this->req->query['id'] ?? '');
        if ($id === '') {
            return $this->page($this->tr('Import redirects'), 'redirects-import', ['import' => null,
                'maxUpload' => (string) ini_get('upload_max_filesize'), 'maxRows' => RedirectTable::MAX_ROWS]);
        }
        $import = $this->redirectImport($id);
        $replace = ($this->req->query['mode'] ?? $import['mode']) === 'replace';
        $keep = ($this->req->query['existing'] ?? '') === 'keep';
        $file = $this->app->siteDir . '/redirects.json';
        $raw = is_file($file) ? (string) file_get_contents($file) : '[]';
        $plan = $this->redirectTable()->plan($import['cells'], is_file($file) ? Fs::readJson($file) : [], $replace, $keep);
        return $this->page($this->tr('Import redirects'), 'redirects-import', ['import' => $import, 'id' => $id, 'plan' => $plan,
            'replace' => $replace, 'keep' => $keep, 'base' => hash('sha256', $raw)]);
    }

    private function rPostRedirectsImport(): Response
    {
        $file = $this->req->files['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
            throw new LouException($this->tr('Upload a .csv or .xlsx file (the file may be too large for the server)'));
        }
        $name = mb_substr(basename(str_replace('\\', '/', (string) ($file['name'] ?? ''))), 0, 100) ?: 'redirects';
        $tmp = (string) $file['tmp_name'];
        if (filesize($tmp) > 5 * 1024 * 1024) {
            throw new LouException($this->tr('The file is larger than 5 MB.'));
        }
        $head = (string) file_get_contents($tmp, false, null, 0, 4);
        try {
            $sheet = str_starts_with($head, "PK\x03\x04")
                ? Xlsx::read($tmp, RedirectTable::MAX_ROWS + 1)
                : (preg_match('/\.(xlsx|xls|ods|numbers)$/i', $name)
                    ? throw new LouException('This is not an Excel (.xlsx) file')
                    : Csv::read((string) file_get_contents($tmp), RedirectTable::MAX_ROWS + 1));
        } catch (LouException $e) {
            throw new LouException($this->trError($e));
        }
        $cells = RedirectTable::cells($sheet, $this->tr(...));
        if (!$cells) {
            throw new LouException($this->tr('The file has no redirects in it.'));
        }
        $dir = $this->app->varDir . '/imports';
        foreach (glob("$dir/redirects-*.json") ?: [] as $old) {
            if (filemtime($old) < $this->time() - 86400 || (Fs::readJson($old)['by'] ?? '') === $this->user()) {
                @unlink($old); // one pending import per person, none older than a day
            }
        }
        $id = bin2hex(random_bytes(12));
        Fs::writeJson("$dir/redirects-$id.json", ['by' => $this->user(), 'at' => gmdate('c', $this->time()), 'name' => $name,
            'mode' => $this->req->input('mode') === 'replace' ? 'replace' : 'merge', 'cells' => $cells]);
        return Response::redirect($this->self() . '?' . http_build_query(['r' => 'redirects-import', 'id' => $id], '', '&'));
    }

    private function rPostRedirectsImportApply(): Response
    {
        $id = $this->req->input('id');
        $import = $this->redirectImport($id);
        $replace = $this->req->input('mode') === 'replace';
        $keep = $this->req->input('existing') === 'keep';
        $file = $this->app->siteDir . '/redirects.json';
        $raw = is_file($file) ? (string) file_get_contents($file) : '[]';
        if (!hash_equals(hash('sha256', $raw), $this->req->input('base'))) {
            throw new LouException($this->tr('The redirects changed since you checked the file (for example, a publish added automatic ones). Check the preview again.'));
        }
        $before = is_file($file) ? Fs::readJson($file) : [];
        $plan = $this->redirectTable()->plan($import['cells'], $before, $replace, $keep);
        @unlink($this->app->varDir . "/imports/redirects-$id.json");
        if ($plan['changes'] === 0) {
            return $this->done('redirects', $this->tr('Nothing to change: the redirects already match {file}.', ['file' => $import['name']]));
        }
        $c = $plan['counts'];
        $summary = $this->tr('Redirects imported from {file}: {added} new, {changed} changed, {removed} removed', [
            'file' => $import['name'], 'added' => $c['add'], 'changed' => $c['change'], 'removed' => $c['remove']]);
        $this->saveRedirects($plan['entries'], $summary, is_file($file));
        Fs::writeJson($this->app->varDir . '/imports/redirects-undo.json', ['by' => $this->user(), 'at' => gmdate('c', $this->time()),
            'name' => $import['name'], 'before' => $before, 'after' => hash('sha256', (string) file_get_contents($file))]);
        $this->db->audit('admin', 'redirects-import', "{$import['name']} (" . ($replace ? 'replace' : 'merge') . "): +{$c['add']} ~{$c['change']} -{$c['remove']}", $this->user());
        return $this->done('redirects', $summary . '. ' . $this->tr('They go live with the next publish.'));
    }

    /** Put the redirects back as they were before the last import, if nothing changed them since. */
    private function rPostRedirectsImportUndo(): Response
    {
        $undo = $this->redirectUndo() ?? throw new LouException($this->tr('There is no import to undo: the redirects changed since.'));
        $file = $this->app->siteDir . '/redirects.json';
        $summary = $this->tr('Import of {file} undone', ['file' => $undo['name']]);
        $this->saveRedirects($undo['before'], $summary, is_file($file));
        @unlink($this->app->varDir . '/imports/redirects-undo.json');
        $this->db->audit('admin', 'redirects-import-undo', $undo['name'], $this->user());
        return $this->done('redirects', $summary . '. ' . $this->tr('It goes live with the next publish.'));
    }

    /** Write site/redirects.json and keep both versions in History, so the change can be looked at and undone there too. */
    private function saveRedirects(array $after, string $summary, bool $existed): void
    {
        $file = $this->app->siteDir . '/redirects.json';
        $scratch = $this->app->varDir . '/tmp/redirects-' . bin2hex(random_bytes(4));
        Fs::writeJson("$scratch/redirects.json", $after);
        try {
            (new History($this->app))->record(['added' => $existed ? [] : ['redirects.json'], 'modified' => $existed ? ['redirects.json'] : [], 'deleted' => []],
                $scratch, (string) $this->user(), [['by' => $this->owner(), 'summary' => $summary, 'at' => gmdate('c', $this->time()), 'files' => ['redirects.json']]]);
        } finally {
            Fs::removeDir($scratch);
        }
        Fs::writeJson($file, $after);
    }

    /** @return array{by: string, at: string, name: string, mode: string, cells: list<array>} */
    private function redirectImport(string $id): array
    {
        $path = $this->app->varDir . "/imports/redirects-$id.json";
        if (!preg_match('/^[a-f0-9]{24}$/', $id) || !is_file($path)) {
            throw new LouException($this->tr('This import has expired or was already applied. Upload the file again.'));
        }
        $import = Fs::readJson($path);
        if (($import['by'] ?? '') !== $this->user()) {
            throw new LouException($this->tr('This import has expired or was already applied. Upload the file again.'));
        }
        return $import;
    }

    /** The last import, while the redirects are still exactly what it made them. */
    private function redirectUndo(): ?array
    {
        $undo = $this->app->varDir . '/imports/redirects-undo.json';
        $file = $this->app->siteDir . '/redirects.json';
        if (!is_file($undo) || !is_file($file)) {
            return null;
        }
        $u = Fs::readJson($undo);
        return hash_equals((string) ($u['after'] ?? ''), hash('sha256', (string) file_get_contents($file))) ? $u : null;
    }

    private function redirectTable(): RedirectTable
    {
        return new RedirectTable(Site::load($this->app), $this->app->siteUrl($this->req), $this->app->endpoint(), $this->tr(...));
    }
}
