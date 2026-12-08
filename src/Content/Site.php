<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\App;
use Lou\LouException;
use Lou\Support\Fs;

/**
 * Loads and validates everything under site/content, and resolves page ids to URLs.
 */
final class Site
{
    private const ID_RE = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** @var array<string, array<string, Page>> pages[id][lang] */
    private array $pages = [];
    /** @var array<string, array<string, mixed>> */
    private array $globals = [];
    /** @var array<string, array<string, string>> */
    private array $strings = [];
    /** @var list<array<string, mixed>> */
    private array $menu = [];
    /** @var list<string> */
    private array $warnings = [];
    /** @var array<string, string> memoised urls, "id|lang" => url */
    private array $urls = [];
    /** @var array<string, array<string, Page>> the further pages of paged lists, paged["news~2"][lang] */
    private array $paged = [];
    private ?Collections $collections = null;
    /** @var array<string, list<Entry>> memoised list contents, "id|lang" => entries */
    private array $lists = [];
    private ?Embeds $embeds = null;
    /** Live builds leave hidden pages out of allPages() (set once loading and checks are done, which see every page). */
    private bool $live = false;
    /** @var array<string, array<string, string>> links from built pages to hidden ones, see noteLink() */
    private array $hiddenLinks = [];
    /** @var ?list<Page> allPages() once loading is done (pages never change after load()); every rendered page asks for it */
    private ?array $allPages = null;
    /** @var array<string, ?Page> memoised firstWithTemplate(), "template|lang" => page */
    private array $byTemplate = [];
    private bool $loaded = false;
    /**
     * What the page being rendered reads of other content, while a preview build records it (startReads()):
     * "page:<id>" (a page or entry page, fields included), "meta:<id>" (only its title, menu label, visibility and
     * the like), "collection:<id>|<lang>" (any entry of a collection in a language) and "all" (the page list). A later edit then
     * re-renders only the pages that read what it changed (Builder::partial()).
     * @var ?array<string, true>
     */
    private ?array $reads = null;
    /** @var array<string, list<string>> what each memoised list read, replayed on a memo hit */
    private array $listReads = [];

    /** The word in the address of a list's further pages (/news/page/2/), and their title, when strings lack pagination.*. */
    private const PAGING = [
        'en' => ['path' => 'page', 'title' => 'Page {n}'],
        'hu' => ['path' => 'oldal', 'title' => '{n}. oldal'],
        'de' => ['path' => 'seite', 'title' => 'Seite {n}'],
    ];

    /** @param string $urlPrefix prepended to every URL (preview builds served from a sub-path) */
    private function __construct(public readonly App $app, public readonly string $urlPrefix = '')
    {
    }

    /**
     * @param bool $live for the live build: hidden pages (Visibility) are then left out of allPages() and pagedPages(),
     *                   so they aren't rendered, listed or in the sitemap. Everything else (the admin, previews) sees them.
     */
    public static function load(App $app, string $urlPrefix = '', bool $live = false): self
    {
        $site = new self($app, rtrim($urlPrefix, '/'));
        $site->loadPages();
        $site->applyVisibility();
        $site->loadGlobals();
        $site->loadCollections();
        $site->validate();
        $site->live = $live;
        $site->loaded = true;
        return $site;
    }

    /** Whether this was loaded for the live build (hidden pages left out). */
    public function isLive(): bool
    {
        return $this->live;
    }

    // ---------------------------------------------------------------- accessors

    /** Embedded players (oembed fields): the build sets one that may fetch titles and thumbnails; otherwise only the cache is read. */
    public function embeds(): Embeds
    {
        return $this->embeds ??= new Embeds($this->app);
    }

    public function useEmbeds(Embeds $embeds): void
    {
        $this->embeds = $embeds;
    }

    /** @return list<string> */
    public function languages(): array
    {
        return $this->app->config['languages'];
    }

    public function defaultLanguage(): string
    {
        return $this->app->config['default_language'];
    }

    public function page(string $id, string $lang): ?Page
    {
        $this->noteRead("page:$id");
        return $this->pages[$id][$lang] ?? $this->paged[$id][$lang] ?? null;
    }

    /**
     * page() for callers that read only what isn't in its fields (title, menu label, description, parent,
     * visibility, SEO settings): menus, breadcrumbs, language links. Editing the page's fields then leaves the
     * pages that only show it in a menu alone (see startReads()).
     */
    public function pageMeta(string $id, string $lang): ?Page
    {
        $this->noteRead("meta:$id");
        return $this->pages[$id][$lang] ?? $this->paged[$id][$lang] ?? null;
    }

    /** Start recording what is read (one page's render in a preview build). */
    public function startReads(): void
    {
        $this->reads = [];
    }

    /** @return list<string> what was read since startReads(); stops recording */
    public function stopReads(): array
    {
        $keys = array_keys($this->reads ?? []);
        $this->reads = null;
        return $keys;
    }

    public function noteRead(string $key): void
    {
        if ($this->reads !== null) {
            $this->reads[$key] = true;
        }
    }

    /** Collections, taxonomies, terms and entries (SPEC 4.1). */
    public function collections(): Collections
    {
        if ($this->collections === null) {
            $this->collections = Collections::load($this->app->siteDir, $this->languages());
            $this->collections->onRead(fn (string $key) => $this->noteRead($key));
        }
        return $this->collections;
    }

    /**
     * The further pages of paged lists (page 2 and up of an archive or term page), in every language.
     * They are built and get redirects like other pages, but stay out of allPages(): not in the sitemap, search or menus.
     * @return list<Page>
     */
    public function pagedPages(): array
    {
        $this->noteRead('all');
        $out = [];
        foreach ($this->paged as $byLang) {
            foreach ($byLang as $p) {
                if (!($this->live && $p->isHidden())) {
                    $out[] = $p;
                }
            }
        }
        return $out;
    }

    /**
     * What a page lists: an archive page's "list" ({"collection": "news", "per_page": 10, "term": "topic:x", "sort": …,
     * "where": {…}}) or a term page's entries. Null for pages that list nothing.
     * @return array{collection: string, term: string, per_page: int, sort: string, where: array<string, mixed>}|null
     */
    public function listSpec(Page $page): ?array
    {
        if ($page->kind === Page::KIND_TERM) {
            [$tax, $term] = explode(':', $page->baseId(), 2);
            return ['collection' => '', 'term' => "$tax:$term", 'per_page' => $this->collections()->taxonomy($tax)->perPage, 'sort' => '', 'where' => []];
        }
        $l = $page->data['list'] ?? null;
        if (!is_array($l)) {
            return null;
        }
        return ['collection' => (string) ($l['collection'] ?? ''), 'term' => (string) ($l['term'] ?? ''),
            'per_page' => (int) ($l['per_page'] ?? 10), 'sort' => (string) ($l['sort'] ?? ''),
            'where' => is_array($l['where'] ?? null) ? $l['where'] : []];
    }

    /** Every entry a page lists (all its pages together), in order. @return list<Entry> */
    public function listed(Page $page): array
    {
        $key = $page->baseId() . '|' . $page->lang;
        if (isset($this->lists[$key])) {
            foreach ($this->listReads[$key] as $read) {
                $this->noteRead($read);
            }
            return $this->lists[$key];
        }
        $outer = $this->reads;
        $this->reads = [];
        $spec = $this->listSpec($page);
        $this->lists[$key] = $spec === null ? []
            : $this->collections()->query($spec['collection'], $page->lang, $spec['term'], $spec['where'], $spec['sort']);
        $this->listReads[$key] = array_keys($this->reads);
        $this->reads = $outer === null ? null : $outer + $this->reads;
        return $this->lists[$key];
    }

    /** How many pages a paged list has (1 when it lists nothing or everything fits). */
    public function pageCount(Page $page): int
    {
        $spec = $this->listSpec($page);
        if ($spec === null || $spec['per_page'] <= 0) {
            return 1;
        }
        return max(1, (int) ceil(count($this->listed($page)) / $spec['per_page']));
    }

    /** The page of an entry, or null when its collection has no base page. */
    public function entryPage(Entry $e): ?Page
    {
        $this->noteRead('meta:' . $e->key());
        return $this->pages[$e->key()][$e->lang] ?? null;
    }

    /** The archive page of a term, or null when the taxonomy has none (or the term has no entries in that language). */
    public function termPage(Term $t): ?Page
    {
        $this->noteRead('meta:' . $t->pageId());
        return $this->pages[$t->pageId()][$t->lang] ?? null;
    }

    /** The word in the address of a list's further pages and their title suffix: pagination.path / pagination.title. */
    public function pagingText(string $lang, string $key): string
    {
        return $this->string($lang, "pagination.$key") ?? (self::PAGING[$lang] ?? self::PAGING['en'])[$key];
    }

    /**
     * The folder (relative to site/) that holds a page's language files: content/pages/<id>, content/entries/<collection>/<id>
     * for an entry, content/terms/<taxonomy> for a term page (whose <lang>.json holds all of its terms).
     */
    public static function contentDir(string $id): string
    {
        $id = Page::stripPageNo($id);
        return match (true) {
            str_contains($id, '/') => "content/entries/$id",
            str_contains($id, ':') => 'content/terms/' . explode(':', $id, 2)[0],
            default                => "content/pages/$id",
        };
    }

    /** @return list<Page> every page in every language (for the live build: without hidden ones) */
    public function allPages(): array
    {
        $this->noteRead('all');
        return $this->listAll();
    }

    /** allPages() without noting the read (the search page lookup: which page has a template only changes with a full build). */
    private function listAll(): array
    {
        if ($this->allPages !== null) {
            return $this->allPages;
        }
        $out = [];
        foreach ($this->pages as $byLang) {
            foreach ($this->languages() as $lang) {
                if (isset($byLang[$lang]) && !($this->live && $byLang[$lang]->isHidden())) {
                    $out[] = $byLang[$lang];
                }
            }
        }
        if ($this->loaded) {
            $this->allPages = $out;
        }
        return $out;
    }

    /** The first page in $lang (allPages() order) that uses $template, e.g. the search results page. */
    public function firstWithTemplate(string $template, string $lang): ?Page
    {
        $key = "$template|$lang";
        if (!$this->loaded || !array_key_exists($key, $this->byTemplate)) {
            $found = null;
            foreach ($this->listAll() as $p) {
                if ($p->lang === $lang && $p->template === $template) {
                    $found = $p;
                    break;
                }
            }
            if (!$this->loaded) {
                return $found;
            }
            $this->byTemplate[$key] = $found;
        }
        return $this->byTemplate[$key];
    }

    /**
     * Pages that are hidden (Visibility::HIDDEN, their own or a parent's), with the further pages of hidden lists.
     * The live build doesn't render them; it sends their addresses to hiddenTarget() with a temporary redirect.
     * @return list<Page>
     */
    public function hiddenPages(): array
    {
        $this->noteRead('all');
        $out = [];
        foreach ([$this->pages, $this->paged] as $map) {
            foreach ($map as $byLang) {
                foreach ($this->languages() as $lang) {
                    if (isset($byLang[$lang]) && $byLang[$lang]->isHidden()) {
                        $out[] = $byLang[$lang];
                    }
                }
            }
        }
        return $out;
    }

    /** Where a hidden page's address sends visitors: the nearest parent (an entry's base page) that isn't hidden, else home. */
    public function hiddenTarget(Page $page): Page
    {
        $p = $page->pageNo > 1 ? $this->page($page->baseId(), $page->lang) : $page;
        for ($i = 0; $p !== null && $p->isHidden() && $i < 50; $i++) {
            $p = $p->parent !== null ? $this->page($p->parent, $page->lang) : null;
        }
        return $p !== null && !$p->isHidden() ? $p
            : ($this->page(Page::HOME, $page->lang) ?? $this->page(Page::HOME, $this->defaultLanguage()))
            ?? throw new LouException('No home page');
    }

    /** Remembers that a page links to a hidden one (Review lists them; the link works, it just redirects). */
    public function noteLink(Page $from, string $toId, string $lang): void
    {
        $to = $this->page($toId, $lang);
        if ($to !== null && $to->isHidden() && !$from->isHidden() && Page::stripPageNo($from->id) !== Page::stripPageNo($toId)) {
            $title = $this->page($from->baseId(), $from->lang)?->title ?? $from->title;
            $this->hiddenLinks[$from->baseId() . "|{$from->lang}|$toId"] = ['from' => $from->baseId(), 'from_lang' => $from->lang,
                'from_title' => $title, 'to' => $toId, 'to_title' => $to->title];
        }
    }

    /** @return list<array{from: string, from_lang: string, from_title: string, to: string, to_title: string}> links to hidden pages seen while rendering */
    public function hiddenLinks(): array
    {
        return array_values($this->hiddenLinks);
    }

    /** @return array<string, Page> the page in each language it exists in */
    public function translations(string $id): array
    {
        $this->noteRead("page:$id");
        return $this->pages[$id] ?? [];
    }

    public function globals(string $lang): array
    {
        return $this->globals[$lang] ?? [];
    }

    public function string(string $lang, string $key): ?string
    {
        return $this->strings[$lang][$key] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function menu(): array
    {
        return $this->menu;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** A problem found while the pages are rendered (e.g. a link in rich text to a page that doesn't exist). */
    public function warn(string $warning): void
    {
        if (!in_array($warning, $this->warnings, true)) {
            $this->warnings[] = $warning;
        }
    }

    // ---------------------------------------------------------------- urls

    public function languagePrefix(string $lang): string
    {
        $isDefault = $lang === $this->defaultLanguage();
        return ($isDefault && !$this->app->config['prefix_default']) ? '' : '/' . $lang;
    }

    /** URL of a page as linked from the built pages (includes the preview prefix, if any). */
    public function url(string $id, string $lang): string
    {
        return $this->urlPrefix . $this->path($id, $lang);
    }

    /** Root-relative path of a page on the live site, always ending in "/" (or "404.html" for not-found). */
    public function path(string $id, string $lang): string
    {
        $key = "$id|$lang";
        if (isset($this->urls[$key])) {
            return $this->urls[$key];
        }
        // an address depends only on slugs and parents, and changing those rebuilds every page: no noteRead()
        $page = $this->pages[$id][$lang] ?? $this->paged[$id][$lang]
            ?? throw new LouException("Link to unknown page '$id' in language '$lang'");

        if ($page->pageNo > 1) {
            $word = $this->pagingText($lang, 'path');
            if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $word)) {
                throw new LouException("The string pagination.path ('$word', $lang) must be lowercase ASCII letters, digits and dashes");
            }
            return $this->urls[$key] = $this->path($page->baseId(), $lang) . $word . '/' . $page->pageNo . '/';
        }
        if ($page->kind === Page::KIND_TERM) {
            $tax = $this->collections()->taxonomy(explode(':', $id, 2)[0]);
            return $this->urls[$key] = $this->path((string) $tax->base, $lang) . Collection::in($tax->path, $lang) . '/' . $page->slug . '/';
        }

        $prefix = $this->languagePrefix($lang);
        if ($id === Page::HOME) {
            return $this->urls[$key] = $prefix . '/';
        }
        if ($id === Page::NOT_FOUND) {
            return $this->urls[$key] = $prefix . '/404.html';
        }

        $slugs = [];
        $seen = [];
        for ($p = $page; $p !== null; $p = $p->parent ? $this->page($p->parent, $lang) : null) {
            if (isset($seen[$p->id])) {
                throw new LouException("Parent cycle at page '{$p->id}'");
            }
            $seen[$p->id] = true;
            if ($p->parent !== null && $this->page($p->parent, $lang) === null) {
                throw new LouException("Page '{$p->id}' ($lang) has parent '{$p->parent}', which doesn't exist in $lang");
            }
            array_unshift($slugs, $p->slug);
        }
        return $this->urls[$key] = $prefix . '/' . implode('/', $slugs) . '/';
    }

    // ---------------------------------------------------------------- loading

    private function loadPages(): void
    {
        $dir = $this->app->siteDir . '/content/pages';
        foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $pageDir) {
            $id = basename($pageDir);
            if (!preg_match(self::ID_RE, $id)) {
                throw new LouException("Invalid page id '$id' (use lowercase letters, digits and dashes)");
            }
            foreach ($this->languages() as $lang) {
                $file = "$pageDir/$lang.json";
                if (is_file($file)) {
                    $this->pages[$id][$lang] = $this->makePage($id, $lang, Fs::readJson($file), $file);
                }
            }
            $missing = array_diff($this->languages(), array_keys($this->pages[$id] ?? []));
            if ($missing && isset($this->pages[$id])) {
                $this->warnings[] = "Page '$id' has no translation for: " . implode(', ', $missing);
            }
        }
        if (!isset($this->pages[Page::HOME][$this->defaultLanguage()])) {
            throw new LouException("Missing home page: site/content/pages/home/{$this->defaultLanguage()}.json");
        }
    }

    private function makePage(string $id, string $lang, array $d, string $file): Page
    {
        $slug = (string) ($d['slug'] ?? $id);
        $special = in_array($id, [Page::HOME, Page::NOT_FOUND], true);
        if (!$special && !preg_match(self::ID_RE, $slug)) {
            throw new LouException("Invalid slug '$slug' in $file (lowercase ASCII letters, digits and dashes)");
        }
        if (isset($d['fields']) && !is_array($d['fields'])) {
            throw new LouException("'fields' must be an object in $file");
        }
        if (Visibility::of($d, $file) !== Visibility::LIVE && $special) {
            throw new LouException("$file: the " . ($id === Page::HOME ? 'home' : 'not-found') . ' page is always live (remove "visibility")');
        }
        $title = (string) ($d['title'] ?? $id);
        return new Page(
            id: $id,
            lang: $lang,
            slug: $slug,
            title: $title,
            menuLabel: (string) ($d['menu_label'] ?? $title),
            description: (string) ($d['description'] ?? ''),
            template: (string) ($d['template'] ?? 'page'),
            parent: isset($d['parent']) ? (string) $d['parent'] : null,
            fields: $d['fields'] ?? [],
            data: $d,
        );
    }

    /** Each ordinary page's effective visibility: its own, or the strictest one of its parents (in that language). */
    private function applyVisibility(): void
    {
        $memo = [];
        $of = function (string $id, string $lang, int $depth = 0) use (&$of, &$memo): string {
            $key = "$id|$lang";
            if (isset($memo[$key])) {
                return $memo[$key];
            }
            $p = $this->pages[$id][$lang] ?? null;
            if ($p === null) {
                return Visibility::LIVE; // a missing parent is reported by validate()
            }
            $own = Visibility::of($p->data);
            $up = $p->parent !== null && $depth < 50 ? $of($p->parent, $lang, $depth + 1) : Visibility::LIVE;
            return $memo[$key] = Visibility::stricter($own, $up);
        };
        foreach ($this->pages as $id => $byLang) {
            foreach ($byLang as $lang => $p) {
                $this->pages[$id][$lang] = $p->withVisibility($of((string) $id, (string) $lang));
            }
        }
    }

    /** Entry pages, term pages and the further pages of paged lists (SPEC 4.1). */
    private function loadCollections(): void
    {
        $c = $this->collections();
        // an entry follows its base page: hidden with it, unlisted with it
        $c->useVisibility(function (Entry $e) use ($c): string {
            $own = Visibility::of($e->data);
            $base = $c->collection($e->collection)?->base;
            $page = $base !== null ? ($this->pages[$base][$e->lang] ?? null) : null;
            return $page !== null ? Visibility::stricter($own, $page->visibility) : $own;
        });
        foreach ($c->collections() as $col) {
            if ($col->base === null) {
                continue;
            }
            foreach ($this->languages() as $lang) {
                foreach ($c->entries($col->id, $lang) as $e) {
                    $this->pages[$e->key()][$lang] = new Page($e->key(), $lang, $e->slug, $e->title,
                        (string) ($e->data['menu_label'] ?? $e->title), $e->description, $col->template, $col->base,
                        $e->fields, $e->data, Page::KIND_ENTRY, 1, $c->visibility($e));
                }
            }
        }
        foreach ($c->taxonomies() as $tax) {
            if (!$tax->archive) {
                continue;
            }
            $template = $tax->template ?? (is_file($this->app->siteDir . "/templates/term-{$tax->id}.php") ? "term-{$tax->id}" : 'term');
            foreach ($this->languages() as $lang) {
                foreach ($c->terms($tax->id, $lang) as $term) {
                    $entries = $c->withTerm($tax->id, $term->id, $lang);
                    if ($entries === []) {
                        continue; // no empty term pages
                    }
                    $this->pages[$term->pageId()][$lang] = new Page($term->pageId(), $lang, $term->slug, $term->name, $term->name,
                        $term->description, $template, $tax->base, $term->fields,
                        ['slug' => $term->slug, 'title' => $term->name, 'description' => $term->description,
                         'fields' => $term->fields, 'entries' => array_map(fn (Entry $e) => $e->key(), $entries)], Page::KIND_TERM,
                        1, $tax->base !== null ? ($this->pages[$tax->base][$lang] ?? null)?->visibility ?? Visibility::LIVE : Visibility::LIVE);
                }
            }
        }
        foreach ($this->allPages() as $page) {
            for ($n = 2, $count = $this->pageCount($page); $n <= $count; $n++) {
                $suffix = str_replace('{n}', (string) $n, $this->pagingText($page->lang, 'title'));
                $this->paged[$page->id . '~' . $n][$page->lang] = new Page($page->id . '~' . $n, $page->lang, $page->slug,
                    $page->title . ' – ' . $suffix, $page->menuLabel, $page->description, $page->template, $page->parent,
                    $page->fields, $page->data, $page->kind, $n, $page->visibility);
            }
        }
    }

    private function loadGlobals(): void
    {
        $c = $this->app->siteDir . '/content';
        foreach ($this->languages() as $lang) {
            $this->globals[$lang] = is_file("$c/site/$lang.json") ? Fs::readJson("$c/site/$lang.json") : [];
            $this->strings[$lang] = is_file("$c/strings/$lang.json") ? Fs::readJson("$c/strings/$lang.json") : [];
        }
        $menuFile = $this->app->siteDir . '/menu.json';
        $this->menu = is_file($menuFile) ? self::normaliseMenu(Fs::readJson($menuFile)) : [];
    }

    /** Accepts ["about", {"page": "services", "children": [...]}] */
    private static function normaliseMenu(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $item = is_string($item) ? ['page' => $item] : $item;
            $item['children'] = self::normaliseMenu($item['children'] ?? []);
            $out[] = $item;
        }
        return $out;
    }

    // ---------------------------------------------------------------- validation

    private function validate(): void
    {
        $errors = [];
        $seen = [];
        $check = $this->collections()->check(fn (string $id): bool => isset($this->pages[$id]) && !str_contains($id, '/') && !str_contains($id, ':'));
        array_push($errors, ...$check['problems']);
        array_push($this->warnings, ...$check['notes']);
        $pageExists = fn (string $kind, string $id): bool => $kind === 'page'
            ? isset($this->pages[$id]) && !str_contains($id, '/') && !str_contains($id, ':') : $this->collections()->entryExists($id);
        foreach ($this->allPages() as $page) {
            if ($page->kind === Page::KIND_PAGE && ($schema = $this->collections()->pageFields($page->template)) !== null) {
                $r = $schema->check($page->fields, "content/pages/{$page->id} ($page->lang)", $pageExists);
                array_push($errors, ...$r['problems']);
                array_push($this->warnings, ...$r['notes']);
            }
        }
        foreach (array_keys($this->collections()->allPageFields()) as $template) {
            if (!is_file($this->app->siteDir . "/templates/$template.php")) {
                $this->warnings[] = "fields/$template.json: there is no template templates/$template.php";
            }
        }
        foreach ($this->allPages() as $page) {
            if (($spec = $this->listSpec($page)) !== null && $page->kind === Page::KIND_PAGE) {
                if ($spec['collection'] !== '' && $this->collections()->collection($spec['collection']) === null) {
                    $errors[] = "Page '{$page->id}' ($page->lang) lists the collection '{$spec['collection']}', which doesn't exist";
                    continue;
                }
                if ($spec['per_page'] < 0 || $spec['per_page'] > 500) {
                    $errors[] = "Page '{$page->id}' ($page->lang): list.per_page must be from 0 (all on one page) to 500";
                }
            }
        }
        foreach ([...$this->allPages(), ...$this->pagedPages()] as $page) {
            try {
                $url = $this->path($page->id, $page->lang);
                if (isset($seen[$url])) {
                    $errors[] = "Duplicate URL $url: pages '{$seen[$url]}' and '{$page->id}'";
                }
                $seen[$url] = $page->id;
            } catch (LouException $e) {
                $errors[] = $e->getMessage();
            }
            $tpl = $this->app->siteDir . "/templates/{$page->template}.php";
            if (!preg_match('/^[a-z0-9_\-]+$/', $page->template) || !is_file($tpl)) {
                $errors[] = "Page '{$page->id}' ($page->lang) uses missing template '{$page->template}'";
            }
        }
        $walk = function (array $items) use (&$walk, &$errors): void {
            foreach ($items as $item) {
                if (!isset($this->pages[$item['page'] ?? ''])) {
                    $errors[] = "Menu links to unknown page '" . ($item['page'] ?? '?') . "'";
                }
                $walk($item['children']);
            }
        };
        $walk($this->menu);
        if ($errors) {
            throw new LouException('Site content is invalid:', $errors);
        }
    }
}
