<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\Content\Collection;
use Lou\Content\Page;
use Lou\Content\Seo;
use Lou\Content\Site;
use Lou\Support\Fs;
use Lou\Support\Html;

/**
 * Atom feeds of collections that set "feed" (SPEC 4.1): <base page>/feed.xml per language, with the newest
 * entries (by the collection's date field, else in the collection's order). Written by live builds only, since
 * a feed needs absolute addresses (base_url). Hidden entries (noindex) are left out.
 */
final class Feeds
{
    public function __construct(private readonly Site $site)
    {
    }

    /** The address of a collection's feed in a language (/news/feed.xml), or null without a feed or base page. */
    public static function path(Site $site, Collection $col, string $lang): ?string
    {
        if ($col->feed === 0 || $col->base === null || $site->pageMeta($col->base, $lang) === null) {
            return null;
        }
        $base = $site->path($col->base, $lang);
        return str_ends_with($base, '/') ? $base . 'feed.xml' : null;
    }

    /** Every feed address the site has (/news/feed.xml, ...): a live build writes them all. @return list<string> */
    public static function paths(Site $site): array
    {
        $out = [];
        foreach ($site->collections()->collections() as $col) {
            foreach ($site->languages() as $lang) {
                if (($path = self::path($site, $col, $lang)) !== null) {
                    $out[] = $path;
                }
            }
        }
        return $out;
    }

    /** Collections whose feed a page links to in its <head>: the list page (its base) and the entries' pages. @return list<Collection> */
    public static function forPage(Site $site, Page $page): array
    {
        $out = [];
        foreach ($site->collections()->collections() as $col) {
            if ($col->feed === 0) {
                continue;
            }
            if (($page->kind === Page::KIND_PAGE && $page->id === $col->base)
                || ($page->kind === Page::KIND_ENTRY && str_starts_with($page->id, $col->id . '/'))) {
                $out[] = $col;
            }
        }
        return $out;
    }

    /**
     * @param array<string, array{hash: string, date: string}> $lastmod see LastMod ("id|lang" => date of the last change)
     * @return list<string> the addresses written
     */
    public function write(string $dir, string $baseUrl, array $lastmod): array
    {
        $written = [];
        foreach ($this->site->collections()->collections() as $col) {
            foreach ($this->site->languages() as $lang) {
                $path = self::path($this->site, $col, $lang);
                if ($path !== null) {
                    Fs::write($dir . $path, $this->feed($col, $lang, $baseUrl, $path, $lastmod));
                    $written[] = $path;
                }
            }
        }
        return $written;
    }

    /** @param array<string, array{hash: string, date: string}> $lastmod */
    public function feed(Collection $col, string $lang, string $baseUrl, string $path, array $lastmod): string
    {
        $seo = new Seo($this->site);
        $list = $this->site->page((string) $col->base, $lang);
        $dateField = $col->dateField();
        $items = [];
        foreach ($this->site->collections()->entries($col->id, $lang) as $e) {
            $page = $this->site->entryPage($e);
            if ($page === null || $seo->noindex($page)) {
                continue;
            }
            $published = $dateField !== null ? self::atomDate($page->fields[$dateField] ?? null) : null;
            $changed = isset($lastmod["{$page->id}|$lang"]) ? self::atomDate($lastmod["{$page->id}|$lang"]['date']) : null;
            $items[] = ['page' => $page, 'published' => $published, 'updated' => max((string) $changed, (string) $published) ?: null];
        }
        if ($dateField !== null) {
            usort($items, fn ($a, $b) => strcmp((string) $b['published'], (string) $a['published']));
        }
        $items = array_slice($items, 0, $col->feed);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $updated = max([...array_filter(array_column($items, 'updated')), '']) ?: $now;
        $listUrl = $baseUrl . $this->site->path((string) $col->base, $lang);
        $x = static fn (string $s): string => Html::escape($s);
        $site = $seo->siteName($lang);
        $title = $list !== null && $list->title !== '' && $list->title !== $site ? "{$list->title} | $site" : $site;
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<feed xmlns="http://www.w3.org/2005/Atom" xml:lang="' . $x($lang) . '">' . "\n"
            . '  <title>' . $x($title) . "</title>\n"
            . '  <id>' . $x($listUrl) . "</id>\n"
            . '  <link rel="alternate" type="text/html" href="' . $x($listUrl) . "\"/>\n"
            . '  <link rel="self" type="application/atom+xml" href="' . $x($baseUrl . $path) . "\"/>\n"
            . '  <updated>' . $updated . "</updated>\n"
            . '  <author><name>' . $x($site) . "</name></author>\n";
        foreach ($items as $it) {
            /** @var Page $p */
            $p = $it['page'];
            $url = $baseUrl . $this->site->path($p->id, $lang);
            $out .= "  <entry>\n"
                . '    <title>' . $x($seo->shareTitle($p)) . "</title>\n"
                . '    <id>' . $x($url) . "</id>\n"
                . '    <link rel="alternate" type="text/html" href="' . $x($url) . "\"/>\n"
                . ($it['published'] !== null ? '    <published>' . $it['published'] . "</published>\n" : '')
                . '    <updated>' . ($it['updated'] ?? $now) . "</updated>\n";
            $summary = self::summary($p);
            if ($summary !== '') {
                $out .= '    <summary>' . $x($summary) . "</summary>\n";
            }
            $out .= "  </entry>\n";
        }
        return $out . "</feed>\n";
    }

    /** The entry's description, else the start of its first text field (tags removed), up to 300 characters. */
    private static function summary(Page $page): string
    {
        $text = trim($page->description);
        if ($text === '') {
            foreach ($page->fields as $v) {
                if (is_string($v) && trim(Html::stripTags($v)) !== '' && !preg_match('/^\d{4}-\d\d-\d\d/', $v)) {
                    $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(Html::stripTags($v), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                    break;
                }
            }
        }
        return mb_strlen($text) > 300 ? rtrim(mb_substr($text, 0, 299)) . '…' : $text;
    }

    /** A date (YYYY-MM-DD) or date and time from a field as an Atom date (RFC 3339): in its own zone (Z or an offset) when it has one, else PHP's; null if it isn't one. */
    public static function atomDate(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^\d{4}-\d\d-\d\d(?:[T ]\d\d:\d\d(?::\d\d)?(?:Z|[+-]\d\d:\d\d)?)?$/', $v)) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($v))->format(DATE_ATOM);
        } catch (\Exception) {
            return null;
        }
    }
}
