<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\Previews;
use Lou\Admin\Users;
use Lou\Backup\Backup;
use Lou\Build\BuildLock;
use Lou\Build\Builder;
use Lou\Build\CustomCode;
use Lou\Build\Output;
use Lou\Content\ChangeList;
use Lou\Content\History;
use Lou\Content\Site;
use Lou\Content\Workspace;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Setup\DesignImport;
use Lou\Support\Fs;
use Lou\Support\Git;
use Lou\Support\JsonMerge;

/**
 * Drafts, Review, publishing, share links, History and undoing a publish (SPEC 8.1).
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait ReviewRoutes
{
    /** Draft → staging. */
    private function rPostSubmit(): Response
    {
        $d = $this->draft();
        $d->rebase();
        if (!$d->hasChanges()) {
            throw new LouException($this->tr('Your draft has no changes to submit.'));
        }
        // the conflict screen's answers: one side for everything, or a side per value / file
        $all = $this->req->input('all');
        $choice = $this->req->post['choice'] ?? null;
        if (in_array($all, [JsonMerge::MINE, JsonMerge::THEIRS], true) || is_array($choice)) {
            $d->resolve(is_array($choice) ? $choice : $this->allChoices($d, $all));
            $this->rebuildDraftPreviews();
            if (!$d->exists()) {
                return $this->done('review', $this->tr('Nothing of yours was left to submit: their version is kept.'));
            }
        }
        $conflicts = $d->conflicts();
        if ($conflicts && $this->req->input('force') !== '1') {
            $details = $d->conflictDetails();
            foreach ($details as &$c) {
                $file = $d->siteDir() . '/' . $c['path'];
                $c['label'] = ChangeList::label($c['path'], is_file($file) ? (string) file_get_contents($file) : null, $this->i18n()->plain(...));
            }
            unset($c);
            return $this->page($this->tr('Conflict'), 'conflict', ['conflicts' => $details, 'summary' => $this->req->input('summary')], 409);
        }
        $files = $this->submitDraft($d, $this->req->input('summary'), $this->req->input('force') === '1', $ready);
        return $this->done('review', $this->tr('Submitted {n} change to staging.|Submitted {n} changes to staging.', ['n' => count($files)])
            . ($ready ? ' ' . $this->tr('The preview is ready.') : ''));
    }

    /** @return array<string, string|array<string, string>> every conflict of the draft settled with $side (JsonMerge::resolve() choices) */
    private function allChoices(Workspace $d, string $side): array
    {
        $out = [];
        foreach ($d->conflictDetails() as $c) {
            $out[$c['path']] = $c['fields'] === null ? $side : array_fill_keys(array_column($c['fields'], 'path'), $side);
        }
        return $out;
    }

    /** Throw away (some of) my draft: the given files, or all of it. */
    private function rPostRevert(): Response
    {
        $files = array_filter((array) ($this->req->post['files'] ?? []), 'is_string');
        $files ? $this->draft()->revert($files) : $this->draft()->discard();
        $this->rebuildDraftPreviews();
        $this->db->audit('editor', 'revert', $files ? implode(', ', $files) : 'all', $this->user());
        return $this->done('review', $files ? $this->tr('Undid {n} change in your draft.|Undid {n} changes in your draft.', ['n' => count($files)]) : $this->tr('Your draft was discarded.'));
    }

    private function rGetReview(): Response
    {
        $s = Workspace::staging($this->app);
        $mine = $this->draft();
        $mine->rebase();
        $drafts = [];
        foreach (Workspace::allDrafts($this->app) as $d) {
            if ($d->owner !== $this->owner() && $d->hasChanges()) {
                $drafts[] = ['owner' => $d->owner, 'files' => count($d->changedFiles()), 'updated' => $d->meta()['updated']];
            }
        }
        $vars = ['open' => $s->exists(), 'drafts' => $drafts, 'live' => is_file($this->app->varDir . '/live.json') ? Fs::readJson($this->app->varDir . '/live.json') : null,
            'mine' => $mine->hasChanges() ? ['items' => ChangeList::of($mine, $md = $mine->diffs(), $this->i18n()->plain(...)), 'diffs' => $md, 'conflicts' => $mine->conflicts()] : null];
        if ($s->exists()) {
            $diffs = $s->diffs();
            $vars += ['meta' => $s->meta(), 'diffs' => $diffs, 'items' => ChangeList::of($s, $diffs, $this->i18n()->plain(...)), 'problems' => $s->validate(),
                'conflicts' => $s->conflicts(), 'preview' => $s->lastPreview()];
            $vars['views'] = $this->previewLinks($s, $vars['items'], $vars['preview']);
        }
        return $this->page($this->tr('Review'), 'review', $vars);
    }

    /**
     * Each changed page's address inside the staging preview, so Review can open it directly.
     * Only while the preview is current (it shows exactly what is staged); deleted pages have none.
     * @return array<string, string> file path => preview URL of that page
     */
    private function previewLinks(Workspace $s, array $items, ?array $preview): array
    {
        if (!$preview || (int) $preview['rev'] !== (int) $s->meta()['rev']) {
            return [];
        }
        try {
            $site = Site::load($s->app());
        } catch (LouException) {
            return [];
        }
        $out = [];
        foreach ($items as $it) {
            if ($it['page'] && $it['kind'] !== 'deleted' && $site->page($it['page']['id'], $it['page']['lang'])) {
                $out[$it['path']] = rtrim((string) $preview['url'], '/') . $site->path($it['page']['id'], $it['page']['lang']);
            }
        }
        return $out;
    }

    private function rPostReviewPreview(): Response
    {
        $s = Workspace::staging($this->app);
        $problems = $s->validate();
        if ($problems) {
            throw new LouException($this->tr('Staging has problems:'), $problems);
        }
        $p = (new Previews($this->app))->stable('staging', 'staging', $this->user());
        $s->recordPreview($this->app->siteUrl($this->req) . Previews::urlPrefix($this->app, $p['token']) . '/', $p['result']);
        return $this->done('review', $this->tr('The preview is up to date.'));
    }

    /** Staging → site/ → live build. Without staging, just builds site/ (e.g. after redirect changes). */
    private function rPostPublish(): Response
    {
        // held from the staging check to the swap, so a second publish waits and then sees staging already applied
        return BuildLock::run($this->app, fn (): Response => $this->publish());
    }

    private function publish(): Response
    {
        $s = Workspace::staging($this->app);
        $applied = null;
        $safety = null;
        $meta = null;
        $entry = null;
        $history = new History($this->app);
        if ($s->exists()) {
            $meta = $s->meta();
            if ($this->req->input('rev') !== (string) $meta['rev']) {
                throw new LouException($this->tr('Staging changed while you were reviewing it. Review it again.'));
            }
            $safety = basename((new Backup($this->app))->create(null, null, 30));
            $entry = $history->record($s->changes(), $s->siteDir(), (string) $this->user(), $meta['submissions']);
            try {
                $applied = $s->apply($this->req->input('force') === '1');
                DesignImport::confirm($this->app);
            } catch (LouException $e) {
                if ($entry) {
                    Fs::removeDir($this->app->varDir . "/history/$entry");
                }
                throw $e;
            }
        }
        $result = (new Builder($this->app))->build();
        if ($entry !== null) {
            $history->annotate($entry, ['build' => $result['id']]);
        }
        $previews = new Previews($this->app);
        $previews->revokeSource('staging');
        $previews->rebuild();
        $this->db->audit('editor', 'publish', $result['id'] . ($applied ? ': ' . implode(', ', $applied) : ''), $this->user());

        $git = null;
        if ($applied && !empty($this->app->config['git']['commit']) && Git::available($this->app->root)) {
            $lines = array_map(fn ($sub) => '- ' . ($sub['summary'] !== '' ? $sub['summary'] : count($sub['files']) . ' files') . ' (' . preg_replace('/^(user|llm):/', '', $sub['by']) . ')', $meta['submissions']);
            $subject = count($meta['submissions']) === 1 && $meta['submissions'][0]['summary'] !== ''
                ? strtok($meta['submissions'][0]['summary'], "\n") : 'Publish ' . count($applied) . ' changed files';
            try {
                $hash = (new Git($this->app->root))->commit($subject . "\n\n" . implode("\n", $lines) . "\n\nPublished by {$this->user()} in Lou.", (string) $this->user());
                $git = $hash ? $this->tr('Committed to Git as {hash}.', ['hash' => $hash]) : null;
            } catch (LouException $e) {
                $result['warnings'][] = $this->tr('The Git commit failed: {error}', ['error' => $e->getMessage()]);
            }
        }
        return $this->page($this->tr('Published'), 'published', ['result' => $result, 'applied' => $applied, 'git' => $git, 'safety' => $safety]);
    }

    private function rPostShare(): Response
    {
        $live = $this->req->input('live') === '1';
        $days = $live ? 1 : max(1, min(30, (int) ($this->req->input('days') ?: 7)));
        $token = (new Previews($this->app))->create($live ? 'live' : 'share', 'draft:' . $this->owner(), $days * 86400, $this->user());
        $this->db->audit('editor', $live ? 'live-preview' : 'share-preview', $token, $this->user());
        $base = $this->app->siteUrl($this->req);
        $path = $this->req->input('path');
        $path = preg_match('#^/[a-z0-9/\-]*$#', $path) ? $path : '/';
        return Response::json(200, ['ok' => true, 'url' => $base . Previews::urlPrefix($this->app, $token) . $path, 'days' => $days, 'live' => $live]);
    }

    private function rPostRevoke(): Response
    {
        (new Previews($this->app))->revoke($this->req->input('token'));
        return $this->done('share-links', $this->tr('The preview link was revoked. It stops working right away.'));
    }

    private function rGetBuilds(): Response
    {
        $builds = array_reverse(array_map('basename', glob($this->app->varDir . '/builds/before-*', GLOB_ONLYDIR) ?: []));
        $live = is_file($this->app->varDir . '/live.json') ? Fs::readJson($this->app->varDir . '/live.json') : null;
        return $this->page($this->tr('Undo a publish'), 'builds', ['builds' => $builds, 'live' => $live]);
    }

    /** Pages → Shared links: the preview and live viewer links people made from the editor. */
    private function rGetShareLinks(): Response
    {
        $previews = array_filter((new Previews($this->app))->all(), fn ($p) => in_array($p['kind'], ['share', 'live'], true));
        return $this->page($this->tr('Shared preview links'), 'share-links', ['previews' => $previews]);
    }

    private function rPostRollback(): Response
    {
        $name = $this->req->input('build');
        if (!preg_match('/^before-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', $name) || !is_dir($this->app->varDir . "/builds/$name")) {
            throw new LouException($this->tr('Unknown build'));
        }
        BuildLock::run($this->app, fn () => $this->rollbackTo($name));   // not while a build moves the same folders
        @unlink($this->app->varDir . '/live.json');
        $this->db->audit('admin', 'rollback', $name, $this->user());
        return $this->page($this->tr('Rolled back'), 'message', ['message' => $this->tr('The live site was restored to the build {build}. Your current content is unchanged; publishing again will build from it.', ['build' => $name])]);
    }

    private function rollbackTo(string $name): void
    {
        $out = $this->app->outputDir();
        $output = new Output($this->app);
        $id = 'rollback-' . bin2hex(random_bytes(3));
        $tmp = $output->tempDir($out, $id, $output->mode());
        Fs::copyDir($this->app->varDir . "/builds/$name", $tmp, true);
        $previews = $this->app->endpoint('p');
        if (is_dir($out . $previews)) {
            Fs::ensureDir(dirname($tmp . $previews));
            rename($out . $previews, $tmp . $previews);
        }
        $old = $output->swap($tmp, $out, $id, $output->mode());
        if ($old !== null) {
            Fs::removeDir($old);
        }
    }

    private function rPostReject(): Response
    {
        $s = Workspace::staging($this->app);
        $files = $s->changedFiles();
        $s->discard();
        $previews = new Previews($this->app);
        $previews->revokeSource('staging');
        $previews->rebuild();
        $this->db->audit('editor', 'reject-staging', implode(', ', $files), $this->user());
        return $this->done('review', $this->tr('Everything on staging was discarded. The live site was not touched.'));
    }

    /** Take single changes back off staging (they return to the live version); the rest stays for review. */
    private function rPostStagingRevert(): Response
    {
        $s = Workspace::staging($this->app);
        $files = array_values(array_intersect(array_filter((array) ($this->req->post['files'] ?? []), 'is_string'), $s->changedFiles()));
        if (!$files) {
            throw new LouException($this->tr('That change is no longer on staging.'));
        }
        $s->revert($files);
        $previews = new Previews($this->app);
        if (!$s->hasChanges()) {
            $s->discard();
            $previews->revokeSource('staging');
            $previews->rebuild();
        } else {
            $p = $previews->staging($this->app->siteUrl($this->req), $this->user());
            $previews->rebuild(null, $p ? [$p['token']] : []);
        }
        $this->db->audit('editor', 'unstage', implode(', ', $files), $this->user());
        return $this->done('review', $this->tr('Took {n} change off staging. The live site was not touched.|Took {n} changes off staging. The live site was not touched.', ['n' => count($files)]));
    }

    private function rGetHistory(): Response
    {
        $h = new History($this->app);
        $path = (string) ($this->req->query['file'] ?? '');
        return $this->page($this->tr('History'), 'history', ['entries' => $h->all($path !== '' ? $path : null), 'file' => $path, 'enabled' => $h->enabled()]);
    }

    private function rGetHistoryEntry(): Response
    {
        $h = new History($this->app);
        $id = (string) ($this->req->query['id'] ?? '');
        return $this->page($this->tr('History'), 'history-entry', ['entry' => $h->get($id), 'diffs' => $h->diffs($id)]);
    }

    /** Put old (or new) versions from a history entry into my draft; they go live through the usual submit + publish. */
    private function rPostHistoryRestore(): Response
    {
        $files = array_values(array_filter((array) ($this->req->post['files'] ?? []), 'is_string'));
        $side = $this->req->input('side') === 'after' ? 'after' : 'before';
        // custom code runs for every visitor, so only admins may bring an old version of it back
        $skip = Users::atLeast($this->role(), 'admin') ? [] : [CustomCode::FILE];
        $done = (new History($this->app))->restoreInto($this->draft(), $this->req->input('id'), $side, $files ?: null, $skip);
        $this->rebuildDraftPreviews();
        $this->db->audit('editor', 'history-restore', $this->req->input('id') . " $side: " . implode(', ', $done), $this->user());
        return $this->done('review', $this->tr('Put {n} file into your draft. Submit it to make it live.|Put {n} files into your draft. Submit it to make it live.', ['n' => count($done)]));
    }
}
