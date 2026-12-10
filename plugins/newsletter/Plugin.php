<?php

declare(strict_types=1);

namespace Lou\Plugin\Newsletter;

use Lou\Plugin\AdminContext;
use Lou\Plugin\Context;
use Lou\Plugin\Registry;

/**
 * Newsletter: the 'subscribe' action for forms (Mailchimp, MailerLite or a webhook) and the Subscribers page.
 *
 *   'actions' => [['store'], ['subscribe', 'provider' => 'mailchimp', 'list' => 'abc123', 'double_opt_in' => true]]
 */
final class Plugin implements \Lou\Plugin\Plugin
{
    public function register(Registry $r): void
    {
        $r->extend('forms.action', ['name' => 'subscribe', 'class' => Subscribe::class]);
        // the subscribers table came with Lou before Newsletter was a plugin, so Lou's schema keeps it
        $r->dataTables(['subscribers']);
        $r->adminRoute('GET', 'subscribers', AdminPages::class, 'editor');
        $r->menuItem('subscribers', 'Subscribers', 'mail', 'editor');
        $r->dashboard(static function (AdminContext $a): array {
            if (!\Lou\Admin\Users::atLeast($a->role(), 'editor')) {
                return [];
            }
            return ['glance' => [$a->render('_glance-subscribers', ['subscribers' => (int) $a->db->run('SELECT COUNT(*) FROM subscribers')->fetchColumn()])]];
        });
        $r->guide(__DIR__ . '/guide.md');
        $r->usage(static fn (Context $c): array => self::usedBy((array) ($c->app->config['forms'] ?? [])));
    }

    /**
     * Forms in site/config.php with a subscribe action: Newsletter can't be disabled while there are any.
     * @param array<string, mixed> $forms
     * @return list<string>
     */
    public static function usedBy(array $forms): array
    {
        $out = [];
        foreach ($forms as $id => $def) {
            foreach ((array) ($def['actions'] ?? []) as $action) {
                if (is_array($action) && ($action[0] ?? $action['type'] ?? '') === 'subscribe') {
                    $out[] = "site/config.php (form $id)";
                    break;
                }
            }
        }
        return $out;
    }
}
