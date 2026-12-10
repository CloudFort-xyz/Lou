<?php

declare(strict_types=1);

namespace Lou\Plugin\Forms;

/**
 * An action other plugins add to forms (Registry::extend('forms.action', ['name' => 'subscribe', 'class' => …])), used in
 * site/config.php like Lou's own: 'actions' => [['store'], ['subscribe', 'provider' => 'mailchimp', …]].
 * It runs after the submission is stored; an exception marks it failed, and `php lou retry` runs it again.
 */
interface Action
{
    /** @param array<int|string, mixed> $action the action's entry from site/config.php */
    public function run(FormRun $run, array $action): void;
}
