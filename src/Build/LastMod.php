<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\Content\Site;

/**
 * When each page last changed, for <lastmod> in sitemap.xml.
 *
 * Live builds keep a fingerprint of every page's JSON in var/lastmod.json. A page whose fingerprint differs
 * from the last live build gets today's date; unchanged pages keep theirs. On the very first build the
 * file's modification date is used, so an existing site doesn't claim that everything changed today.
 */
final class LastMod
{
    /**
     * @param array<string, array{hash: string, date: string}> $prev state from the last live build
     * @return array<string, array{hash: string, date: string}> new state, keyed "id|lang"
     */
    public static function update(array $prev, Site $site, string $today): array
    {
        $first = $prev === [];
        $out = [];
        foreach ($site->allPages() as $page) {
            if ($page->isSpecial()) {
                continue;
            }
            $key = "{$page->id}|{$page->lang}";
            // a list page changes when what it lists changes, not only when its own file does
            $listed = array_map(fn ($e) => [$e->key(), $e->title], $site->listed($page));
            $hash = sha1((string) json_encode($listed === [] ? $page->data : [$page->data, $listed], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if (isset($prev[$key]['hash'], $prev[$key]['date']) && $prev[$key]['hash'] === $hash) {
                $out[$key] = ['hash' => $hash, 'date' => (string) $prev[$key]['date']];
                continue;
            }
            $date = $today;
            if ($first) {
                $mtime = @filemtime($site->app->siteDir . '/' . Site::contentDir($page->id) . "/{$page->lang}.json");
                if ($mtime !== false && gmdate('Y-m-d', $mtime) < $today) {
                    $date = gmdate('Y-m-d', $mtime);
                }
            }
            $out[$key] = ['hash' => $hash, 'date' => $date];
        }
        // a page hidden after it was live keeps its entry, marked hidden: "it was on the live site" (PageMaker::wasLive)
        foreach ($site->isLive() ? $site->hiddenPages() : [] as $page) {
            $key = "{$page->id}|{$page->lang}";
            if (isset($prev[$key]['hash'], $prev[$key]['date'])) {
                $out[$key] = ['hash' => (string) $prev[$key]['hash'], 'date' => (string) $prev[$key]['date'], 'hidden' => true];
            }
        }
        return $out;
    }
}
