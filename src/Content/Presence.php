<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\App;
use Lou\Support\Fs;

/**
 * Who else is working on a page: a heads-up for the editor, the Pages and entry lists and assistants. It never blocks
 * anything, because everyone edits in their own draft (Workspace) and clashes are settled when they submit.
 *
 * Two sources:
 * - "editing now": an open editor (or entry form) says so every PING seconds (POST presence). Each owner has one
 *   small file, var/presence/<hash>.json = {owner, page, lang, at}; it counts for TTL seconds, so a closed tab or a
 *   sleeping laptop drops off by itself. Old files are deleted when the list is read.
 * - "has changes here they haven't submitted": the files other drafts changed, mapped to their pages. No heartbeat.
 */
final class Presence
{
    /** Seconds between pings from an open editor. */
    public const PING = 60;
    /** Seconds a ping counts for (two missed pings and a bit). */
    public const TTL = 150;

    public function __construct(
        private readonly App $app,
        private readonly int $now,
    ) {
    }

    /**
     * $owner is on $page now ("user:anna", "llm:Claude"). One page per owner: the newest ping wins.
     * $tab names the open editor, so a late "left" from a closed tab doesn't remove a newer one (a reload).
     */
    public function here(string $owner, string $page, string $lang, string $tab = ''): void
    {
        Fs::writeJson($this->file($owner), ['owner' => $owner, 'page' => Page::stripPageNo($page), 'lang' => $lang, 'tab' => $tab, 'at' => $this->now]);
    }

    /** $owner closed the editor $tab (only if that tab sent the last ping). */
    public function leave(string $owner, string $tab): void
    {
        $f = $this->file($owner);
        $raw = @file_get_contents($f);
        $p = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($p) && (string) ($p['tab'] ?? '') === $tab) {
            @unlink($f);
        }
    }

    /**
     * Everyone but $except on a page right now.
     * @return array<string, list<array{owner: string, lang: string, at: int}>> page id => people, newest first
     */
    public function editing(string $except): array
    {
        $out = [];
        foreach (glob($this->app->varDir . '/presence/*.json') ?: [] as $f) {
            $raw = @file_get_contents($f); // may be gone already: another request cleaned up
            $p = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($p)) {
                continue;
            }
            $at = (int) ($p['at'] ?? 0);
            if ($this->now - $at > self::TTL) {
                @unlink($f);
                continue;
            }
            $owner = (string) ($p['owner'] ?? '');
            $page = (string) ($p['page'] ?? '');
            if ($owner === '' || $page === '' || $owner === $except) {
                continue;
            }
            $out[$page][] = ['owner' => $owner, 'lang' => (string) ($p['lang'] ?? ''), 'at' => $at];
        }
        foreach ($out as &$people) {
            usort($people, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
        }
        return $out;
    }

    /**
     * Changes other drafts hold and haven't submitted, by page.
     * @return array<string, array<string, int>> page id => owner => changed files of that page
     */
    public function drafted(string $except): array
    {
        $out = [];
        foreach (Workspace::allDrafts($this->app) as $d) {
            if ($d->owner === $except) {
                continue;
            }
            foreach ($d->changedFiles() as $path) {
                $page = self::pageOf($path);
                if ($page !== null) {
                    $out[$page][$d->owner] = ($out[$page][$d->owner] ?? 0) + 1;
                }
            }
        }
        return $out;
    }

    /**
     * Both, per page and person: who is on it now (and in which language) and how many of its files they changed.
     * @return array<string, list<array{owner: string, lang: ?string, at: ?int, changes: int}>> page id => people
     */
    public function others(string $except): array
    {
        $out = [];
        foreach ($this->editing($except) as $page => $people) {
            foreach ($people as $p) {
                $out[$page][$p['owner']] = ['owner' => $p['owner'], 'lang' => $p['lang'], 'at' => $p['at'], 'changes' => 0];
            }
        }
        foreach ($this->drafted($except) as $page => $owners) {
            foreach ($owners as $owner => $n) {
                $out[$page][$owner] ??= ['owner' => $owner, 'lang' => null, 'at' => null, 'changes' => 0];
                $out[$page][$owner]['changes'] = $n;
            }
        }
        return array_map('array_values', $out);
    }

    /** The others on one page (see others()). */
    public function onPage(string $page, string $except): array
    {
        return $this->others($except)[Page::stripPageNo($page)] ?? [];
    }

    /**
     * The page a site file belongs to: content/pages/<id>/… → <id>, content/entries/<collection>/<id>/… → <collection>/<id>.
     * Other files (templates, strings, site details, the menu) belong to no single page: null.
     */
    public static function pageOf(string $path): ?string
    {
        if (preg_match('#^content/pages/([a-z0-9][a-z0-9-]*)/[^/]+$#', $path, $m)) {
            return $m[1];
        }
        if (preg_match('#^content/entries/([a-z0-9][a-z0-9-]*)/([a-z0-9][a-z0-9-]*)/[^/]+$#', $path, $m)) {
            return "$m[1]/$m[2]";
        }
        return null;
    }

    private function file(string $owner): string
    {
        return $this->app->varDir . '/presence/' . substr(hash('sha256', $owner), 0, 24) . '.json';
    }
}
