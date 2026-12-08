<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\Content\Page;
use Lou\Content\Seo;
use Lou\Content\Site;
use Lou\Support\Fs;

/**
 * The site search index, written at build time so search needs no server code (see SPEC 6.4).
 *
 * The builder hands every rendered page to add(); write() then saves one index per language under the endpoint
 * folder (search/). Small sites get one file with the pages' text, which search.js scans in memory. Above
 * shard_over_kb the index becomes an inverted index split by the first two letters of each word: the manifest holds
 * the page table, and search.js fetches a shard only when a query needs it. All file names carry a content hash, so
 * they can be cached for a year.
 */
final class SearchIndex
{
    /** Stands for a language's index address in rendered pages until the index exists (see fill()). */
    public const MARKER = '__LOU_SEARCH_INDEX_';
    public const DEFAULT_SHARD_OVER_KB = 300;
    /** A shard bigger than this (raw JSON) is split once more by the first three letters. */
    public const SPLIT_OVER_BYTES = 65536;
    /** Body text kept per page in a single index, so one huge page can't bloat it. */
    public const MAX_BODY = 20000;

    /** Field weights for the sharded scores (search.js uses the same ones). */
    private const W_TITLE = 10;
    private const W_HEADING = 4;
    private const W_DESC = 3;

    /** Elements whose text never goes in (forms, scripts, media). */
    private const SKIP = ['script', 'style', 'noscript', 'template', 'svg', 'canvas', 'iframe', 'object', 'video', 'audio',
        'select', 'textarea', 'button', 'input', 'form', 'dialog'];
    /** Elements that don't break a word: their text joins the neighbours'. Everything else adds a space. */
    private const INLINE = ['a', 'abbr', 'b', 'bdi', 'bdo', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'i', 'ins', 'kbd',
        'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var'];

    /** Letters NFD doesn't split into a base letter and marks (search.js has the same list; a test compares them). */
    public const SPECIAL = ['ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ø' => 'o', 'ł' => 'l', 'đ' => 'd', 'ð' => 'd', 'þ' => 'th', 'ı' => 'i'];
    /** Accented Latin letters, for hosts without the intl extension (same result as NFD + dropping the marks). */
    private const FOLD = [
        'àáâãäåāăąǎǟǡǻȁȃȧ' => 'a', 'çćĉċč' => 'c', 'ď' => 'd', 'èéêëēĕėęěȅȇȩ' => 'e', 'ĝğġģǧǵ' => 'g', 'ĥȟ' => 'h',
        'ìíîïĩīĭįǐȉȋ' => 'i', 'ĵǰ' => 'j', 'ķǩ' => 'k', 'ĺļľ' => 'l', 'ñńņňǹ' => 'n', 'òóôõöōŏőơǒǫǭȍȏȫȭȯȱ' => 'o',
        'ŕŗřȑȓ' => 'r', 'śŝşšș' => 's', 'ţťț' => 't', 'ùúûüũūŭůűųưǔǖǘǚǜȕȗ' => 'u', 'ŵ' => 'w', 'ýÿŷȳ' => 'y', 'źżž' => 'z',
    ];

    /** Texts of the search box and results, used when site/content/strings/<lang>.json lacks a search.* key. */
    public const STRINGS = [
        'en' => ['label' => 'Search', 'submit' => 'Search', 'count' => '{n} results', 'count_one' => '1 result',
            'none' => 'No results', 'min' => 'Type at least 2 letters', 'error' => 'Search is not available right now.',
            'nojs' => 'Search needs JavaScript. Please use the menu to find your way.'],
        'hu' => ['label' => 'Keresés', 'submit' => 'Keresés', 'count' => '{n} találat', 'count_one' => '1 találat',
            'none' => 'Nincs találat', 'min' => 'Írjon be legalább 2 betűt', 'error' => 'A keresés most nem érhető el.',
            'nojs' => 'A kereséshez JavaScript szükséges. Kérjük, használja a menüt.'],
        'de' => ['label' => 'Suche', 'submit' => 'Suchen', 'count' => '{n} Treffer', 'count_one' => '1 Treffer',
            'none' => 'Keine Treffer', 'min' => 'Bitte mindestens 2 Buchstaben eingeben', 'error' => 'Die Suche ist gerade nicht verfügbar.',
            'nojs' => 'Die Suche benötigt JavaScript. Bitte nutzen Sie das Menü.'],
    ];

    /**
     * The search texts for a language: search.<key> from the site's strings, else Lou's default.
     * @return array<string, string>
     */
    public static function strings(Site $site, string $lang): array
    {
        $out = [];
        foreach (self::STRINGS[$lang] ?? self::STRINGS['en'] as $key => $default) {
            $out[$key] = $site->string($lang, "search.$key") ?? $default;
        }
        return $out;
    }

    /** @var array<string, list<array{url: string, title: string, desc: string, headings: string, body: string}>> per language */
    private array $docs = [];
    private readonly Seo $seo;
    /** Whether a page has a search box or results; without one, write() writes nothing. */
    private bool $used = false;
    /** @var array<string, string>|null */
    private static ?array $foldMap = null;

    /** @param int $splitOverBytes tests pass a small one */
    public function __construct(
        private readonly Site $site,
        private readonly int $shardOverKb = self::DEFAULT_SHARD_OVER_KB,
        private readonly int $splitOverBytes = self::SPLIT_OVER_BYTES,
    )
    {
        $this->seo = new Seo($site);
    }

    /** The pages added so far, for a build in parts (Builder::export()). @return array<string, mixed> */
    public function exportState(): array
    {
        return ['docs' => $this->docs, 'used' => $this->used];
    }

    /** @param array<string, mixed> $state from exportState() */
    public function importState(array $state): void
    {
        $this->docs = $state['docs'] ?? [];
        $this->used = (bool) ($state['used'] ?? false);
    }

    public static function marker(string $lang): string
    {
        return self::MARKER . $lang . '__';
    }

    /**
     * Puts the index addresses into every built HTML file that has a search box or results (pages, error pages,
     * maintenance pages), once the index is written.
     * @param array<string, string> $manifests language → web path, from write()
     */
    public static function fill(string $dir, array $manifests): void
    {
        foreach (Fs::files($dir) as $rel) {
            if (!str_ends_with($rel, '.html')) {
                continue;
            }
            $html = (string) file_get_contents("$dir/$rel");
            if (str_contains($html, self::MARKER)) {
                Fs::write("$dir/$rel", self::fillHtml($html, $manifests));
            }
        }
    }

    /** fill() for one page's HTML (a preview's partial update re-renders single pages). @param array<string, string> $manifests */
    public static function fillHtml(string $html, array $manifests): string
    {
        if (!str_contains($html, self::MARKER)) {
            return $html;
        }
        $map = [];
        foreach ($manifests as $lang => $url) {
            $map[self::marker($lang)] = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        return strtr($html, $map);
    }

    /** Whether a page goes in: not a special page, not hidden from search engines, not "search": false, not the results page. */
    public function includes(Page $page): bool
    {
        return !$page->isSpecial() && !$this->seo->noindex($page) && ($page->data['search'] ?? true) !== false
            && $page->template !== 'search' && $page->kind !== Page::KIND_TERM
            && ($page->kind !== Page::KIND_ENTRY || $this->site->collections()->collection(explode('/', $page->id, 2)[0])?->search !== false);
    }

    public function add(Page $page, string $html, string $url): void
    {
        $this->used = $this->used || str_contains($html, self::MARKER);
        if (!$this->includes($page)) {
            return;
        }
        [$headings, $body] = self::extract($html);
        $this->docs[$page->lang][] = [
            'url' => $url, 'title' => $page->title, 'desc' => $page->description,
            'headings' => $headings, 'body' => mb_substr($body, 0, self::MAX_BODY),
        ];
    }

    /**
     * Writes the index files of every language, if any page has a search box.
     * @param string $dir    the folder in the build that holds the index (e.g. <tmp>/_lou/search)
     * @param string $webDir the same folder as a web path (e.g. /_lou/search)
     * @return array<string, string> language → web path of its manifest
     */
    public function write(string $dir, string $webDir): array
    {
        $out = [];
        if (!$this->used) {
            return $out;
        }
        Fs::ensureDir($dir);
        foreach ($this->site->languages() as $lang) {
            $docs = $this->docs[$lang] ?? [];
            $single = self::json(['v' => 1, 'mode' => 'single', 'pages' => array_map(
                fn (array $d) => [$d['url'], $d['title'], $d['desc'], $d['headings'], $d['body']], $docs)]);
            $manifest = strlen($single) > $this->shardOverKb * 1024 ? $this->writeShards($lang, $docs, $dir, $webDir) : $single;
            $name = $lang . '.' . substr(hash('sha256', $manifest), 0, 10) . '.json';
            Fs::write("$dir/$name", $manifest);
            $out[$lang] = "$webDir/$name";
        }
        // the endpoint folder says no-store; these names change with their content, so they can be kept for a year
        Fs::write("$dir/.htaccess", "<IfModule mod_headers.c>\n    Header always set Cache-Control \"public, max-age=31536000, immutable\"\n</IfModule>\n"
            . "<IfModule mod_deflate.c>\n    AddOutputFilterByType DEFLATE application/json\n</IfModule>\n");
        return $out;
    }

    /**
     * The sharded form: shards in <lang>-<hash>/<hex of the prefix>.json, each {"word": [[page, score], …]}. The manifest
     * lists the shards, the prefixes split by three letters, and the page table: [url, title, description or start of the text].
     * @param list<array{url: string, title: string, desc: string, headings: string, body: string}> $docs
     * @return string the manifest
     */
    private function writeShards(string $lang, array $docs, string $dir, string $webDir): string
    {
        $postings = self::postings($docs);
        $shards = [];
        foreach ($postings as $word => $list) {
            $shards[mb_substr((string) $word, 0, 2)][(string) $word] = $list;
        }
        $files = [];
        $split = [];
        foreach ($shards as $prefix => $words) {
            $json = self::json($words);
            if (strlen($json) <= $this->splitOverBytes) {
                $files[(string) $prefix] = $json;
                continue;
            }
            // too big: two-letter words stay in the prefix's own file, longer ones go by their first three letters
            $split[] = (string) $prefix;
            $sub = [];
            foreach ($words as $word => $list) {
                $sub[mb_strlen((string) $word) === 2 ? (string) $prefix : mb_substr((string) $word, 0, 3)][(string) $word] = $list;
            }
            foreach ($sub as $p => $w) {
                $files[(string) $p] = self::json($w);
            }
        }
        ksort($files, SORT_STRING);
        $hash = substr(hash('sha256', implode("\0", array_keys($files)) . "\0" . implode("\0", $files)), 0, 10);
        foreach ($files as $prefix => $json) {
            Fs::write("$dir/$lang-$hash/" . bin2hex((string) $prefix) . '.json', $json);
        }
        sort($split, SORT_STRING);
        // the list of shards saves search.js a request (and a 404) for prefixes no word has
        return self::json(['v' => 1, 'mode' => 'shards', 'base' => "$webDir/$lang-$hash/", 'split' => $split,
            'shards' => array_map('strval', array_keys($files)),
            'pages' => array_map(fn (array $d) => [$d['url'], $d['title'], $d['desc'] !== '' ? $d['desc'] : self::cut($d['body'], 160)], $docs)]);
    }

    /**
     * word → [[page number, score], …], best first. Score: field weights for the title, headings and description,
     * plus a BM25 share for the body (tf saturates, long pages are damped), times 10, rounded.
     * @param list<array{url: string, title: string, desc: string, headings: string, body: string}> $docs
     * @return array<string, list<array{0: int, 1: int}>>
     */
    public static function postings(array $docs): array
    {
        $bodies = [];
        foreach ($docs as $i => $d) {
            $bodies[$i] = array_count_values(self::words($d['body']));
        }
        $avg = max(1, array_sum(array_map('array_sum', $bodies)) / max(1, count($bodies)));
        $out = [];
        foreach ($docs as $i => $d) {
            $len = array_sum($bodies[$i]);
            $fields = [[self::W_TITLE, self::words($d['title'])], [self::W_HEADING, self::words($d['headings'])], [self::W_DESC, self::words($d['desc'])]];
            $scores = [];
            foreach ($bodies[$i] as $w => $tf) {
                $scores[$w] = $tf * 2.2 / ($tf + 1.2 * (0.25 + 0.75 * $len / $avg));
            }
            foreach ($fields as [$weight, $words]) {
                foreach (array_unique($words) as $w) {
                    $scores[$w] = ($scores[$w] ?? 0) + $weight;
                }
            }
            foreach ($scores as $w => $s) {
                $out[(string) $w][] = [$i, max(1, (int) round($s * 10))];
            }
        }
        foreach ($out as &$list) {
            usort($list, fn ($a, $b) => $b[1] <=> $a[1] ?: $a[0] <=> $b[0]);
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * Search form of a word: lowercase, without accents (árvíztűrő → arvizturo, Straße → strasse). search.js does
     * the same, character by character, so the two agree.
     */
    public static function normalize(string $s): string
    {
        $s = strtr(mb_strtolower($s, 'UTF-8'), self::SPECIAL);
        if (class_exists(\Normalizer::class)) {
            $d = \Normalizer::normalize($s, \Normalizer::FORM_D);
            return is_string($d) ? (string) preg_replace('/\p{M}+/u', '', $d) : $s;
        }
        return strtr((string) preg_replace('/\p{M}+/u', '', $s), self::foldMap());
    }

    /** @internal for tests: normalize() without intl */
    public static function normalizeWithoutIntl(string $s): string
    {
        return strtr((string) preg_replace('/\p{M}+/u', '', strtr(mb_strtolower($s, 'UTF-8'), self::SPECIAL)), self::foldMap());
    }

    /** @return array<string, string> */
    private static function foldMap(): array
    {
        if (self::$foldMap === null) {
            self::$foldMap = [];
            foreach (self::FOLD as $from => $to) {
                foreach (mb_str_split($from) as $ch) {
                    self::$foldMap[$ch] = $to;
                }
            }
        }
        return self::$foldMap;
    }

    /** @return list<string> normalised words of two or more letters or digits */
    public static function words(string $text): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', self::normalize($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            if (mb_strlen($w) > 1) {
                $out[] = $w;
            }
        }
        return $out;
    }

    /**
     * The searchable text of a rendered page: the headings (h1–h3) and the rest of <main>, or of <body> without its
     * header, nav and footer when there is no <main>. Leaves out scripts, forms, hidden elements and anything inside
     * data-search="off".
     * @return array{0: string, 1: string} headings, body
     */
    public static function extract(string $html): array
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementsByTagName('main')->item(0);
        $skip = self::SKIP;
        if ($root === null) {
            $root = $doc->getElementsByTagName('body')->item(0);
            $skip = [...$skip, 'header', 'nav', 'footer'];
        }
        if ($root === null) {
            return ['', ''];
        }
        $headings = [];
        $body = '';
        self::walk($root, $skip, $headings, $body);
        $clean = fn (string $s) => trim((string) preg_replace('/\s+/u', ' ', $s));
        return [$clean(implode(' · ', array_filter(array_map($clean, $headings)))), $clean($body)];
    }

    /** @param list<string> $skip @param list<string> $headings */
    private static function walk(\DOMNode $node, array $skip, array &$headings, string &$body): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $body .= $child->data;
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, $skip, true) || $child->hasAttribute('hidden') || $child->getAttribute('data-search') === 'off'
                || $child->getAttribute('aria-hidden') === 'true') {
                continue;
            }
            if (in_array($tag, ['h1', 'h2', 'h3'], true)) {
                $headings[] = $child->textContent;
                continue;
            }
            if ($tag === 'img') {
                continue;   // alt texts describe pictures; they read oddly as search snippets
            }
            $inline = in_array($tag, self::INLINE, true);
            if (!$inline) {
                $body .= ' ';
            }
            self::walk($child, $skip, $headings, $body);
            if (!$inline) {
                $body .= ' ';
            }
        }
    }

    private static function cut(string $s, int $max): string
    {
        if (mb_strlen($s) <= $max) {
            return $s;
        }
        $cut = mb_substr($s, 0, $max);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space !== false && $space > $max / 2 ? mb_substr($cut, 0, $space) : $cut, " ,.;:") . '…';
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
