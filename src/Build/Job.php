<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\Admin\Previews;
use Lou\App;
use Lou\Backup\Backup;
use Lou\Content\History;
use Lou\Content\Workspace;
use Lou\Db\Database;
use Lou\LouException;
use Lou\Setup\DesignImport;
use Lou\Support\Fs;
use Lou\Support\Git;

/**
 * A publish or a rebuild of the live site, run a part at a time so a big site never meets a request's time limit.
 *
 * The browser drives it: every request runs it for a few seconds (budget()) and saves where it got to in
 * var/jobs/<id>/, so nothing runs in the background and nothing needs a cron job or a worker. Small sites finish
 * in the first request. Steps:
 *
 * - prepare: (publish) check the staging revision, safety backup, history, apply staging to site/; then
 *   Builder::begin() plans the build in a temp folder
 * - render:  Builder::step() renders pages until the budget is used
 * - finish:  Builder::end() writes the rest and swaps the build in; (publish) previews, Git; then done
 *
 * The live site changes only in finish. Its history entry stays pending until then (History::settle(), called by
 * every live build), so history and the assistants never call an unfinished publish live. One job at a time (var/jobs/active.json); while it is unfinished, a
 * second publish and other live builds wait for it. A job nobody continues stays paused: the admin offers to
 * continue or cancel it, `php lou jobs run` finishes it, and after DROP_AFTER it is dropped.
 */
final class Job
{
    public const PUBLISH = 'publish';
    public const REBUILD = 'rebuild';

    /** A paused job is dropped after a week (its temp build deleted); old job folders go then too. */
    private const DROP_AFTER = 7 * 86400;
    /** No part for this long: the job counts as paused (nobody's browser is driving it). */
    public const PAUSED_AFTER = 30;

    /** @param array<string, mixed> $data job.json */
    private function __construct(private readonly App $app, public readonly string $id, private array $data)
    {
    }

    /** Seconds a request spends on a job: 10, or less when PHP's time limit is lower (half of it). */
    public static function budget(): float
    {
        $max = (int) ini_get('max_execution_time');
        return $max > 0 ? max(1.0, min(10.0, $max / 2)) : 10.0;
    }

    /**
     * Start a job. Refused while another one is unfinished.
     * @param array<string, mixed> $params publish: rev (the staging revision reviewed), force (overwrite conflicts)
     */
    public static function start(App $app, string $kind, string $by, array $params = []): self
    {
        if (!in_array($kind, [self::PUBLISH, self::REBUILD], true)) {
            throw new LouException("Unknown job '$kind'");
        }
        self::cleanup($app);
        $dir = self::dir($app);
        Fs::ensureDir($dir);
        $h = fopen("$dir/active.lock", 'c');
        if ($h === false || !flock($h, LOCK_EX)) {
            throw new LouException('Cannot start the job');
        }
        try {
            if (($running = self::active($app)) !== null) {
                throw self::busy($running);
            }
            $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
            $job = new self($app, $id, ['id' => $id, 'kind' => $kind, 'by' => $by, 'params' => $params, 'started' => time(),
                'heartbeat' => time(), 'step' => 'prepare', 'done' => 0, 'total' => 0, 'secret' => bin2hex(random_bytes(16))]);
            $job->save();
            Fs::writeJson("$dir/active.json", ['id' => $id]);
            return $job;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** The unfinished job, if there is one (one left alone longer than DROP_AFTER is dropped here). */
    public static function active(App $app): ?self
    {
        $file = self::dir($app) . '/active.json';
        if (!is_file($file)) {
            return null;
        }
        $job = self::load($app, (string) (Fs::readJson($file)['id'] ?? ''));
        if ($job === null || !$job->unfinished()) {
            @unlink($file);
            return null;
        }
        if (time() - (int) $job->data['heartbeat'] > self::DROP_AFTER) {
            $job->cancel();
            return null;
        }
        return $job;
    }

    public static function load(App $app, string $id): ?self
    {
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', $id) || !is_file(self::dir($app) . "/$id/job.json")) {
            return null;
        }
        return new self($app, $id, Fs::readJson(self::dir($app) . "/$id/job.json"));
    }

    /** What to tell someone who wants to publish or build while a job is unfinished. */
    public static function busy(self $job): LouException
    {
        return $job->paused()
            ? new LouException('A publish that isn\'t finished is waiting ({percent}%). Continue or cancel it first.', [], ['percent' => $job->percent()])
            : new LouException('A publish is running ({percent}%). Try again when it is done.', [], ['percent' => $job->percent()]);
    }

    // ---------------------------------------------------------------- state

    public function kind(): string
    {
        return (string) $this->data['kind'];
    }

    public function by(): string
    {
        return (string) $this->data['by'];
    }

    public function started(): int
    {
        return (int) $this->data['started'];
    }

    /** prepare, render, finish, done, failed or cancelled */
    public function step(): string
    {
        return (string) $this->data['step'];
    }

    public function unfinished(): bool
    {
        return in_array($this->step(), ['prepare', 'render', 'finish'], true);
    }

    /** Nobody has run a part for a while: nobody's browser is driving it now. */
    public function paused(): bool
    {
        return $this->unfinished() && time() - (int) $this->data['heartbeat'] > self::PAUSED_AFTER;
    }

    /** The secret in the no-JavaScript progress page's refresh link (so a link alone can't run someone's job). */
    public function secret(): string
    {
        return (string) $this->data['secret'];
    }

    /** @return array{done: int, total: int} pages rendered so far */
    public function pages(): array
    {
        return ['done' => (int) $this->data['done'], 'total' => (int) $this->data['total']];
    }

    /** 0–100: preparing is the first 5 %, rendering up to 90 %, the rest is writing and the swap. */
    public function percent(): int
    {
        return match ($this->step()) {
            'prepare' => 0,
            'render'  => 5 + (int) floor(85 * $this->data['done'] / max(1, (int) $this->data['total'])),
            'finish'  => 90,
            default   => 100,
        };
    }

    /** Why it failed, as a LouException (text, details, placeholders), or null. */
    public function error(): ?LouException
    {
        return isset($this->data['error']) ? new LouException((string) $this->data['error'], $this->data['error_details'] ?? [], $this->data['error_vars'] ?? []) : null;
    }

    /** Seconds spent running parts so far. */
    public function seconds(): float
    {
        return (float) ($this->data['seconds'] ?? 0);
    }

    /** Whether site/ already holds the published changes (a publish past its prepare step), for cancel's message. */
    public function applied(): bool
    {
        return !empty($this->data['applied_at']);
    }

    /**
     * What a finished job did: result (Builder's), applied (files), safety (backup), git (commit hash), git_error.
     * @return ?array<string, mixed>
     */
    public function result(): ?array
    {
        $file = $this->path('result.json');
        return is_file($file) ? Fs::readJson($file) : null;
    }

    // ---------------------------------------------------------------- running

    /**
     * Run parts until $seconds are used up or the job is done. Another request running it right now (a second
     * tab) is not an error: this one just reports where it is. A failure ends the job (failed, with the error).
     */
    public function run(float $seconds, ?Database $db = null): void
    {
        if (!$this->unfinished()) {
            return;
        }
        $h = fopen($this->path('run.lock'), 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            $h !== false && fclose($h);
            return;
        }
        $t0 = microtime(true);
        $until = $t0 + $seconds;
        try {
            $this->reload();
            while ($this->unfinished()) {
                $this->part($until, $db);
                $this->data['heartbeat'] = time();
                $this->data['seconds'] = round($this->seconds() + microtime(true) - $t0, 2);
                $t0 = microtime(true);
                $this->save();
                if (microtime(true) >= $until) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            $this->fail($e);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** Stop an unfinished job and delete its temp build. The live site stays as it was. */
    public function cancel(): void
    {
        $h = fopen($this->path('run.lock'), 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            $h !== false && fclose($h);
            throw new LouException('It is running a part right now. Try again in a moment.');
        }
        try {
            $this->reload();
            if (!$this->unfinished()) {
                return;
            }
            if (is_file($this->path('build.json'))) {
                (new Builder($this->app))->abandon(Fs::readJson($this->path('build.json')));
                @unlink($this->path('build.json'));
            }
            $this->data['step'] = 'cancelled';
            $this->save();
            $this->release();
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    private function part(float $until, ?Database $db): void
    {
        $builder = new Builder($this->app);
        switch ($this->step()) {
            case 'prepare':
                if ($this->kind() === self::PUBLISH && empty($this->data['applied_at'])) {
                    $this->applyStaging();
                }
                $state = BuildLock::run($this->app, fn () => $builder->begin());
                $this->data['total'] = (int) $state['total'];
                $this->data['step'] = 'render';
                $this->saveBuild($builder, $state);
                return;
            case 'render':
                $state = Fs::readJson($this->path('build.json'));
                $done = BuildLock::run($this->app, function () use ($builder, &$state, $until): bool {
                    return $builder->step($state, $until);
                });
                $this->data['done'] = (int) $state['next'];
                if ($done) {
                    $this->data['step'] = 'finish';
                }
                $this->saveBuild($builder, $state);
                return;
            case 'finish':
                $state = Fs::readJson($this->path('build.json'));
                $result = BuildLock::run($this->app, fn () => $builder->end($state));
                @unlink($this->path('build.json'));
                $this->finish($result, $db);
                return;
        }
    }

    /** The publish's first part, as Publish always did it: backup, history, staging into site/. */
    private function applyStaging(): void
    {
        $s = Workspace::staging($this->app);
        $p = $this->data['params'];
        if (!$s->exists()) {
            return;   // nothing waiting: a publish of site/ as it is (after redirect or settings changes)
        }
        $meta = $s->meta();
        if ((string) ($p['rev'] ?? '') !== (string) $meta['rev']) {
            throw new LouException('Staging changed while you were reviewing it. Review it again.');
        }
        $history = new History($this->app);
        $safety = basename((new Backup($this->app))->create(null, null, 30));
        // pending until a live build swaps in (Builder::end settles it), so history never calls an unfinished publish live
        $entry = $history->record($s->changes(), $s->siteDir(), $this->by(), $meta['submissions'], true);
        try {
            $applied = $s->apply(!empty($p['force']));
            DesignImport::confirm($this->app);
        } catch (LouException $e) {
            if ($entry) {
                Fs::removeDir($this->app->varDir . "/history/$entry");
            }
            throw $e;
        }
        $this->data += ['applied_at' => time(), 'applied' => $applied, 'safety' => $safety, 'history' => $entry, 'submissions' => $meta['submissions']];
        $this->save();
    }

    /** @param array<string, mixed> $result Builder::end()'s */
    private function finish(array $result, ?Database $db): void
    {
        $previews = new Previews($this->app);
        $applied = $this->data['applied'] ?? null;
        $git = null;
        if ($this->kind() === self::PUBLISH) {
            $previews->revokeSource('staging');
            $db?->audit('editor', 'publish', $result['id'] . ($applied ? ': ' . implode(', ', $applied) : ''), $this->by());
            if ($applied && !empty($this->app->config['git']['commit']) && Git::available($this->app->root)) {
                $git = $this->commit($applied);
                if (str_starts_with((string) $git, '!')) {
                    $gitError = substr((string) $git, 1);
                    $git = null;
                }
            }
        } else {
            $db?->audit('admin', 'rebuild', $result['id'], $this->by());
        }
        $previews->rebuild();   // marks them out of date; they are rebuilt after the response (Previews::afterResponse)
        Fs::writeJson($this->path('result.json'), ['result' => $result, 'applied' => $applied, 'safety' => $this->data['safety'] ?? null, 'git' => $git,
            'git_error' => $gitError ?? null]);
        $this->data['done'] = $this->data['total'];
        $this->data['step'] = 'done';
        $this->save();
        $this->release();
    }

    /** @param list<string> $applied @return ?string the commit hash, null for nothing to commit, "!<error>" when it failed */
    private function commit(array $applied): ?string
    {
        $subs = $this->data['submissions'] ?? [];
        $lines = array_map(fn ($sub) => '- ' . ($sub['summary'] !== '' ? $sub['summary'] : count($sub['files']) . ' files') . ' (' . preg_replace('/^(user|llm):/', '', $sub['by']) . ')', $subs);
        $subject = count($subs) === 1 && $subs[0]['summary'] !== '' ? strtok($subs[0]['summary'], "\n") : 'Publish ' . count($applied) . ' changed files';
        try {
            return (new Git($this->app->root))->commit($subject . "\n\n" . implode("\n", $lines) . "\n\nPublished by {$this->by()} in Lou.", $this->by());
        } catch (LouException $e) {
            return '!' . $e->getMessage();
        }
    }

    private function fail(\Throwable $e): void
    {
        if (is_file($this->path('build.json'))) {
            (new Builder($this->app))->abandon(Fs::readJson($this->path('build.json')));
            @unlink($this->path('build.json'));
        }
        $this->data['step'] = 'failed';
        // the message as LouException carries it, so the admin can show it in the person's language
        $this->data['error'] = $e instanceof LouException ? $e->text : $e->getMessage();
        $this->data['error_vars'] = $e instanceof LouException ? $e->vars : [];
        $this->data['error_details'] = $e instanceof LouException ? array_map('strval', $e->errors) : [];
        $this->save();
        $this->release();
    }

    /** @param array<string, mixed> $state */
    private function saveBuild(Builder $builder, array $state): void
    {
        Fs::writeJson($this->path('build.json'), $builder->export($state));
    }

    private function release(): void
    {
        $file = self::dir($this->app) . '/active.json';
        if (is_file($file) && (Fs::readJson($file)['id'] ?? '') === $this->id) {
            @unlink($file);
        }
    }

    private function reload(): void
    {
        $this->data = Fs::readJson($this->path('job.json'));
    }

    private function save(): void
    {
        Fs::writeJson($this->path('job.json'), $this->data);
    }

    private function path(string $name): string
    {
        Fs::ensureDir(self::dir($this->app) . "/{$this->id}");
        return self::dir($this->app) . "/{$this->id}/$name";
    }

    private static function dir(App $app): string
    {
        return $app->varDir . '/jobs';
    }

    /** Old finished, failed or cancelled jobs go after DROP_AFTER. */
    private static function cleanup(App $app): void
    {
        $active = is_file(self::dir($app) . '/active.json') ? (string) (Fs::readJson(self::dir($app) . '/active.json')['id'] ?? '') : '';
        foreach (glob(self::dir($app) . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (basename($d) !== $active && filemtime($d) < time() - self::DROP_AFTER) {
                Fs::removeDir($d);
            }
        }
    }
}
