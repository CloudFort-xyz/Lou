<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Http\Response;
use Lou\LouException;
use Lou\Problems\ProblemLog;
use Lou\Problems\Reporter;
use Lou\Settings;

/**
 * Dashboard → Site health: what went wrong on this install (Lou\Problems\ProblemLog) and opt-in reporting (Reporter).
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait ProblemRoutes
{
    /** The Problems page's filters: query value => the kinds it shows. */
    private const PROBLEM_FILTERS = ['' => null, 'errors' => ['error', 'warning'], 'assistants' => ['assistant']];

    private function problemLog(): ProblemLog
    {
        return new ProblemLog($this->app->root, $this->now);
    }

    private function rGetSiteHealth(): Response
    {
        $show = (string) ($this->req->query['show'] ?? '');
        $kinds = self::PROBLEM_FILTERS[$show] ?? null;
        $all = $this->problemLog()->groups();
        $groups = $kinds === null ? $all : array_values(array_filter($all, static fn (array $g): bool => in_array($g['kind'], $kinds, true)));
        $count = static fn (array $k): int => count(array_filter($all, static fn (array $g): bool => in_array($g['kind'], $k, true)));
        $reporting = Reporter::settings($this->app);
        return $this->page($this->tr('Site health'), 'site-health', [
            'groups'    => $groups,
            'show'      => isset(self::PROBLEM_FILTERS[$show]) ? $show : '',
            'counts'    => ['' => count($all), 'errors' => $count(['error', 'warning']), 'assistants' => $count(['assistant'])],
            'newCount'  => count(array_filter($all, static fn (array $g): bool => empty($g['seen']))),
            'reporting' => $reporting + ['reported_at' => $this->problemLog()->summary()['reported_at'], 'saved' => isset($this->req->query['saved'])],
            'repo'      => $this->updater()->repo(),
            'mailReady' => ($this->app->config['mail']['transport'] ?? 'smtp') === 'log' || trim((string) ($this->app->config['mail']['from'] ?? '')) !== '',
            'deprecated' => \Lou\Plugin\Deprecations::find($this->app),
        ]);
    }

    /** "Mark all as seen": the badge goes away until something new (or something seen before) happens. */
    private function rPostHealthSeen(): Response
    {
        $n = $this->problemLog()->markSeen();
        return $this->done($this->problemsBack(), $this->tr('{n} problem marked as seen.|{n} problems marked as seen.', ['n' => $n]));
    }

    /** Forget one problem (it shows up again as new if it happens again). */
    private function rPostHealthDelete(): Response
    {
        $ok = $this->problemLog()->delete($this->req->input('id'));
        return $this->done($this->problemsBack(), $ok ? $this->tr('Deleted.') : $this->tr('It was already gone.'));
    }

    /** Forget every problem (the list and var/logs/error.log). */
    private function rPostHealthClear(): Response
    {
        $n = $this->problemLog()->clear();
        $this->db->audit('admin', 'problems-clear', (string) $n, $this->user());
        return $this->done('site-health', $this->tr('The problem log is empty now.'));
    }

    /** Reporting: the address new problems are emailed to ('' = off) and whether assistant problems go with them. */
    private function rPostHealthReporting(): Response
    {
        $email = trim($this->req->input('email'));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new LouException($this->tr('Enter a valid email address, or leave it empty to send no emails.'));
        }
        $assistant = $this->req->input('assistant') === '1';
        Settings::put($this->app, 'problems', ['email' => $email, 'assistant' => $assistant]);
        $this->db->audit('admin', 'settings', 'problem reports ' . ($email !== '' ? 'on' : 'off'), $this->user());
        return Response::redirect($this->self() . '?r=site-health&saved=1#reporting');
    }

    /** Back to the list with the filter it had, never anywhere else. */
    private function problemsBack(): string
    {
        $show = $this->req->input('show');
        return 'site-health' . (isset(self::PROBLEM_FILTERS[$show]) && $show !== '' ? '&show=' . $show : '');
    }

    /** New problems for the badge on Dashboard → Site health (admins only). */
    private function newProblems(): int
    {
        return $this->problemLog()->newCount();
    }
}
