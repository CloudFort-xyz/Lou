<?php

declare(strict_types=1);

namespace Lou\Plugin\FormUploads;

use Lou\Http\Response;
use Lou\Plugin\AdminContext;

/** Form uploads in the admin: the files on a submission's page, their download, and the Form uploads page (admins). */
final class AdminPages
{
    public function __construct(private readonly AdminContext $a)
    {
    }

    /** The files part of a submission's page (Forms' forms.submission-view). @param array<string, mixed> $row */
    public static function submissionFiles(AdminContext $a, array $row): string
    {
        $a = $a->asPlugin('form-uploads') ?? $a;   // the callback runs on Forms' page; the view is ours
        $files = new Files($a->app(), $a->db);
        $rows = $files->ofSubmission((int) $row['id']);
        if (!$rows) {
            return '';
        }
        $items = array_map(static fn (array $f): array => $f + ['present' => $files->path($f) !== null], $rows);
        return $a->render('_submission-files', ['files' => $items, 'keepDays' => $files->keepDays((string) $row['form'])]);
    }

    /**
     * One file, always as a download, with Lou's own Content-Type and headers that stop a browser from running
     * anything in it. Images (re-encoded by Lou) may also be shown inline, for the thumbnails. Each download is audited.
     */
    public function rGetFormFile(): Response
    {
        $files = new Files($this->a->app(), $this->a->db);
        $row = $files->find((int) ($this->a->req->query['id'] ?? 0));
        $path = $row !== null ? $files->path($row) : null;
        if ($row === null || $path === null || !isset(Inspector::CONTENT_TYPE[$row['ext']])) {
            return Response::html(404, $this->a->tr('This file is no longer kept.'));
        }
        $inline = ($this->a->req->query['inline'] ?? '') === '1' && Rules::TYPES[$row['ext']] === 'image';
        if (!$inline) {
            $this->a->db->audit('admin', 'form-file-download', '#' . $row['submission_id'] . ' ' . $row['name'], $this->a->user());
        }
        return new Response(200, (string) file_get_contents($path), [
            'Content-Type'                 => Inspector::CONTENT_TYPE[$row['ext']],
            'Content-Disposition'          => Names::disposition((string) $row['name'], $inline),
            'X-Content-Type-Options'       => 'nosniff',
            'Content-Security-Policy'      => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Cache-Control'                => 'private, no-store',
        ]);
    }

    public function rGetFormUploads(): Response
    {
        $files = new Files($this->a->app(), $this->a->db);
        $forms = [];
        foreach ((array) ($this->a->app()->config['forms'] ?? []) as $id => $def) {
            foreach ((array) ($def['fields'] ?? []) as $field => $rules) {
                $list = array_values(array_filter(explode('|', (string) $rules)));
                if (($list[0] ?? '') === 'file') {
                    $forms[] = ['form' => (string) $id, 'field' => (string) $field, 'rules' => Rules::parse(array_slice($list, 1)), 'keep' => $files->keepDays((string) $id)];
                }
            }
        }
        return $this->a->page($this->a->tr('Form uploads'), 'form-uploads', [
            'settings' => $files->settings(),
            'used'     => $files->used(),
            'count'    => (int) $this->a->db->run('SELECT COUNT(*) FROM submission_files WHERE deleted_at IS NULL')->fetchColumn(),
            'forms'    => $forms,
            'last'     => $files->lastCleanup(),
            'php'      => ['upload_max_filesize' => (string) ini_get('upload_max_filesize'), 'post_max_size' => (string) ini_get('post_max_size'),
                'max_file_uploads' => (string) ini_get('max_file_uploads')],
            'phpMb'    => FileField::phpLimitMb(),
        ]);
    }

    public function rPostFormUploads(): Response
    {
        $in = fn (string $k, int $min, int $max): int => max($min, min($max, (int) $this->a->req->input($k)));
        $values = [
            'quota_mb'   => $in('quota_mb', 1, 1_000_000),
            'visitor_mb' => $in('visitor_mb', 1, 100_000),
            'keep_days'  => $this->a->req->input('keep') === 'forever' ? 0 : $in('keep_days', 1, 36500),
        ];
        $this->a->plugin->saveSettings($values);
        $this->a->db->audit('admin', 'form-uploads-settings', (string) json_encode($values), $this->a->user());
        return $this->a->done('form-uploads', $this->a->tr('Saved.'));
    }

    public function rPostFormUploadsCleanup(): Response
    {
        $res = (new Files($this->a->app(), $this->a->db))->cleanup($this->a->time());
        return $this->a->done('form-uploads', $this->a->tr('{n} file deleted.|{n} files deleted.', ['n' => $res['expired'] + $res['orphans']]));
    }
}
