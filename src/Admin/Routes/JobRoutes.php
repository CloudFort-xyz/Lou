<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\App;
use Lou\Build\Job;
use Lou\Content\Workspace;
use Lou\Http\Response;
use Lou\LouException;

/**
 * Publish and Rebuild now as jobs (Lou\Build\Job, SPEC 6): each request runs a few seconds of the build, the
 * progress page shows a bar, and a small site is done in the first request (the result page as before).
 *
 * Part of AdminApp (`use`d there): routes and their helpers only. Routes are declared in AdminApp::ROUTES.
 */
trait JobRoutes
{
    /** Staging → site/ → live build. Without staging, just builds site/ (e.g. after redirect changes). */
    private function rPostPublish(): Response
    {
        $s = Workspace::staging($this->app);
        if ($s->exists() && $this->req->input('rev') !== (string) $s->meta()['rev']) {
            throw new LouException($this->tr('Staging changed while you were reviewing it. Review it again.'));
        }
        $job = Job::start($this->app, Job::PUBLISH, (string) $this->user(), ['rev' => $this->req->input('rev'), 'force' => $this->req->input('force') === '1']);
        $job->run(Job::budget(), $this->db);
        return $this->jobPage($job);
    }

    /** Rebuild the live site and previews with the code on disk (after an update). */
    private function rPostRebuild(): Response
    {
        $job = Job::start(new App($this->app->root), Job::REBUILD, (string) $this->user());
        $job->run(Job::budget(), $this->db);
        return $this->jobPage($job);
    }

    /** admin.js on the progress page: run the next part and say where it got to. */
    private function rPostJobStep(): Response
    {
        $job = $this->job($this->req->input('job'));
        $job->run(Job::budget(), $this->db);
        $job = $this->job($job->id);
        return Response::json(200, ['ok' => true, 'finished' => !$job->unfinished(), 'percent' => $job->percent(),
            'label' => $this->jobLabel($job), 'url' => $this->self() . '?r=job&job=' . $job->id] + $job->pages());
    }

    /**
     * The progress page of a job, or its result once it is done. With the job's secret (the no-JavaScript reload
     * link) it first runs a part.
     */
    private function rGetJob(): Response
    {
        $job = $this->job((string) ($this->req->query['job'] ?? ''));
        if ($job->unfinished() && hash_equals($job->secret(), (string) ($this->req->query['step'] ?? ''))) {
            $job->run(Job::budget(), $this->db);
            $job = $this->job($job->id);
        }
        return $this->jobPage($job);
    }

    private function rPostJobCancel(): Response
    {
        $job = $this->job($this->req->input('job'));
        $applied = $job->applied();
        $job->cancel();
        return $this->done('review', $applied
            ? $this->tr('The build was cancelled and the live site was not changed. The published changes are saved and go live with the next publish (Rebuild the live site).')
            : $this->tr('The build was cancelled. Nothing was changed.'));
    }

    private function job(string $id): Job
    {
        $job = Job::load($this->app, $id) ?? throw new LouException($this->tr('That publish no longer exists.'));
        if ($job->kind() === Job::REBUILD && $this->role() !== 'admin') {
            throw new LouException('You are not allowed to do that.');
        }
        return $job;
    }

    private function jobPage(Job $job): Response
    {
        if ($job->step() === 'failed') {
            $error = $job->error();
            return $this->page($this->tr('Error'), 'message', ['message' => $error ? $this->trError($error) : '', 'error' => true]);
        }
        if ($job->step() === 'cancelled') {
            return $this->done('review', $this->tr('The build was cancelled. Nothing was changed.'));
        }
        if ($job->step() === 'done') {
            $r = $job->result() ?? throw new LouException($this->tr('That publish no longer exists.'));
            if ($job->kind() === Job::REBUILD) {
                return $this->page($this->tr('Rebuilt'), 'message', ['message' => $this->tr('The site was rebuilt with Lou {version} ({n} pages).', ['version' => App::VERSION, 'n' => $r['result']['pages']])]);
            }
            if (!empty($r['git_error'])) {
                $r['result']['warnings'][] = $this->tr('The Git commit failed: {error}', ['error' => $r['git_error']]);
            }
            return $this->page($this->tr('Published'), 'published', ['result' => $r['result'], 'applied' => $r['applied'],
                'git' => $r['git'] !== null ? $this->tr('Committed to Git as {hash}.', ['hash' => $r['git']]) : null, 'safety' => $r['safety']]);
        }
        $self = $this->self();
        return $this->page($job->kind() === Job::REBUILD ? $this->tr('Rebuilding the site') : $this->tr('Publishing your changes'), 'job', [
            'job' => $job, 'label' => $this->jobLabel($job), 'budget' => (int) Job::budget(), 'heading' => $job->kind() === Job::REBUILD ? $this->tr('Rebuilding the site') : $this->tr('Publishing your changes'),
            'resultUrl' => "$self?r=job&job={$job->id}",
            // without JavaScript, the page reloads itself and each load runs a part (the layout puts it in <noscript>)
            'refreshUrl' => "$self?r=job&job={$job->id}&step={$job->secret()}",
        ]);
    }

    private function jobLabel(Job $job): string
    {
        $pages = $job->pages();
        return match ($job->step()) {
            'prepare' => $job->kind() === Job::PUBLISH ? $this->tr('Saving a backup and your changes') : $this->tr('Getting ready'),
            'render'  => $this->tr('Building pages ({done} of {total})', ['done' => number_format($pages['done']), 'total' => number_format($pages['total'])]),
            'finish'  => $this->tr('Putting the new version live'),
            default   => $this->tr('Done'),
        };
    }
}
