<?php

declare(strict_types=1);

namespace Lou\Plugin\Forms;

use Lou\Plugin\AdminContext;
use Lou\Plugin\Context;
use Lou\Plugin\Registry;

/**
 * Forms: everything visitors send to the site. The public endpoint (<endpoint folder>/submit), the template helpers
 * ($v->forms->attrs/fields/captcha), forms.js, the Forms admin page and `php lou retry|submissions`. Other plugins add
 * actions and field types (extension points forms.action and forms.field), and parts of the submission page
 * (forms.submission-view, forms.submission-deleted).
 * Forms are defined under 'forms' in site/config.php; Lou keeps the mailer, the spam checks and the database.
 */
final class Plugin implements \Lou\Plugin\Plugin
{
    public function register(Registry $r): void
    {
        $r->endpoint('submit', SubmitEndpoint::class);
        // other plugins add actions (Newsletter: subscribe) and field types (Form uploads: file):
        // $r->extend('forms.action', ['name' => …, 'class' => <Action>]), $r->extend('forms.field', ['name' => …, 'class' => <FieldType>])
        $r->extensionPoint('forms.action');
        $r->extensionPoint('forms.field');
        // and to the submission page: fn(AdminContext, array $row): string HTML shown under the values (Form uploads: the files),
        // and fn(AdminContext, int $id) called after a submission was deleted (to delete what belongs to it)
        $r->extensionPoint('forms.submission-view');
        $r->extensionPoint('forms.submission-deleted');
        $r->asset('forms.js');
        $r->viewHelpers(FormHelpers::class);
        // Lou 0.10 and earlier had these on $v itself; they keep working until the deprecation period ends
        $r->deprecatedViewHelpers(['formAttrs' => 'attrs', 'formFields' => 'fields', 'captcha' => 'captcha']);
        // the submissions table came with Lou before Forms was a plugin, so Lou's schema keeps it
        $r->dataTables(['submissions']);

        foreach ([['GET', 'submissions'], ['GET', 'submission'], ['GET', 'export'], ['POST', 'submission-read'], ['POST', 'submissions-read-all']] as [$m, $route]) {
            $r->adminRoute($m, $route, AdminPages::class, 'editor');
        }
        $r->adminRoute('POST', 'delete-submission', AdminPages::class, 'admin');
        $r->menuItem('submissions', 'Forms', 'inbox', 'editor', ['submission'],
            static fn (AdminContext $a): int => (int) $a->db->run('SELECT COUNT(*) FROM submissions WHERE read_at IS NULL')->fetchColumn(), '{n} unread');
        $r->dashboard(static function (AdminContext $a): array {
            if (!\Lou\Admin\Users::atLeast($a->role(), 'editor')) {
                return [];
            }
            $since = gmdate('Y-m-d', $a->time() - 7 * 86400);
            $vars = [
                'submissions' => (int) $a->db->run('SELECT COUNT(*) FROM submissions')->fetchColumn(),
                'recentCount' => (int) $a->db->run('SELECT COUNT(*) FROM submissions WHERE created_at >= ?', [$since])->fetchColumn(),
                'latest'      => $a->db->run('SELECT id, form, lang, status, created_at, data, read_at FROM submissions ORDER BY id DESC LIMIT 5')->fetchAll(),
            ];
            return ['glance' => [$a->render('_glance-submissions', $vars)], 'widgets' => [$a->render('_latest', $vars)]];
        });

        $r->guide(__DIR__ . '/guide.md');
        $r->describe(static fn (Context $c): array => ['forms' => array_keys((array) ($c->app->config['forms'] ?? []))]);
        $r->usage(static fn (Context $c): array => Usage::templates($c->app->siteDir . '/templates'));

        $r->cli('retry', 'Re-run failed actions (email, newsletter, webhook) of stored submissions', static function (Context $c, array $args): int {
            $res = FormProcessor::forContext($c)->retry();
            echo "Retried {$res['retried']} partial submissions, {$res['fixed']} now complete\n";
            return 0;
        });
        $r->cli('submissions', 'submissions [--form=ID]  Export submissions as CSV to stdout', static function (Context $c, array $args): int {
            $form = null;
            foreach ($args as $a) {
                if (str_starts_with($a, '--form=')) {
                    $form = substr($a, 7);
                }
            }
            echo Csv::submissions($c->db(), $form);
            return 0;
        });
    }
}
