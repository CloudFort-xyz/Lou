<?php

declare(strict_types=1);

namespace Lou\Plugin\FormUploads;

use Lou\Plugin\AdminContext;
use Lou\Plugin\Context;
use Lou\Plugin\Registry;

/**
 * Form uploads: the "file" field type for forms. Files are checked (Inspector), images re-encoded, everything kept in
 * var/plugins/form-uploads/ outside the web root, and only editors and admins download them, on the submission's page.
 *
 *   'fields' => ['cv' => 'file|required|types:pdf,docx|max_kb:5000', 'photos' => 'file|types:images|count:3']
 */
final class Plugin implements \Lou\Plugin\Plugin
{
    public function register(Registry $r): void
    {
        $r->extend('forms.field', ['name' => 'file', 'class' => FileField::class]);
        $r->extend('forms.submission-view', static fn (AdminContext $a, array $row): string => AdminPages::submissionFiles($a, $row));
        $r->extend('forms.submission-deleted', static function (AdminContext $a, int $id): void {
            (new Files($a->app(), $a->db))->deleteSubmission($id);
        });
        $r->migrations([1 => Files::SCHEMA]);
        $r->dataTables(['submission_files']);

        $r->adminRoute('GET', 'form-file', AdminPages::class, 'editor');
        $r->adminRoute('GET', 'form-uploads', AdminPages::class, 'admin');
        $r->adminRoute('POST', 'form-uploads', AdminPages::class, 'admin');
        $r->adminRoute('POST', 'form-uploads-cleanup', AdminPages::class, 'admin');
        $r->menuItem('form-uploads', 'Form uploads', 'archive', 'admin');
        // the daily clean up, without a cron job: the first admin page of the day runs it
        $r->dashboard(static function (AdminContext $a): array {
            (new Files($a->app(), $a->db))->cleanupIfDue($a->time());
            return [];
        });

        $r->guide(__DIR__ . '/guide.md');
        $r->usage(static fn (Context $c): array => self::usedBy((array) ($c->app->config['forms'] ?? [])));
        $r->cli('uploads', 'uploads cleanup  Delete form uploads past their keep time and files of deleted submissions', static function (Context $c, array $args): int {
            if (($args[0] ?? '') !== 'cleanup') {
                echo "Usage: php lou uploads cleanup\n";
                return 1;
            }
            $res = (new Files($c->app, $c->db()))->cleanup(time());
            echo "Deleted {$res['expired']} expired and {$res['orphans']} orphaned files (" . Names::size($res['bytes']) . " freed)\n";
            return 0;
        });
    }

    /**
     * Forms in site/config.php with a file field: Form uploads can't be disabled while there are any.
     * @param array<string, mixed> $forms
     * @return list<string>
     */
    public static function usedBy(array $forms): array
    {
        $out = [];
        foreach ($forms as $id => $def) {
            foreach ((array) ($def['fields'] ?? []) as $field => $rules) {
                if (explode('|', (string) $rules)[0] === 'file') {
                    $out[] = "site/config.php (form $id, field $field)";
                }
            }
        }
        return $out;
    }
}
