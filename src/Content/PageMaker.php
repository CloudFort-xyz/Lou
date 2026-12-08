<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\App;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\Support\Html;
use Lou\Support\Str;

/**
 * Adds, copies and deletes ordinary pages (not entries) in a site folder, usually a person's draft, so the change goes
 * live through Review and publish like any edit.
 *
 * New pages and copies start hidden (Visibility::HIDDEN) in every language: they are built in previews but never on the
 * live site until someone chooses "Show on the site" and the change is published. A new page starts from a page type
 * (site/page-types/<type>.json: template, starter fields, default parent) or as a copy of any page.
 */
final class PageMaker
{
    private const ID_RE = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
    public const MAX_TITLE = 200;
    /** The type offered when a site has no page types of its own and has a templates/page.php. */
    public const BLANK = 'blank';

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Page types from site/page-types/<type>.json: {"label": "Job ad" or {"en": …, "hu": …}, "help"?: same,
     * "template": "job", "parent"?: "careers", "menu"?: false, "fields"?: {…} (the same starter fields in every language)
     * or "copy"?: "<page id>" (start with that page's content in each language)}.
     * A site without page types gets one "blank" type when it has templates/page.php.
     * @return array<string, array{label: string|array, help: string|array, template: string, parent: ?string, menu: bool, fields: array, copy: ?string}>
     */
    public function types(): array
    {
        $types = [];
        foreach (glob($this->app->siteDir . '/page-types/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            if (!preg_match(self::ID_RE, $id)) {
                continue;
            }
            $d = Fs::readJson($file);
            $template = (string) ($d['template'] ?? '');
            if (!preg_match(self::ID_RE, $template)) {
                throw new LouException("page-types/$id.json: \"template\" must name a template, e.g. \"page\"");
            }
            $types[$id] = [
                'label'    => is_array($d['label'] ?? null) || is_string($d['label'] ?? null) ? $d['label'] : $id,
                'help'     => is_array($d['help'] ?? null) || is_string($d['help'] ?? null) ? $d['help'] : '',
                'template' => $template,
                'parent'   => isset($d['parent']) && is_string($d['parent']) && $d['parent'] !== '' ? $d['parent'] : null,
                'menu'     => (bool) ($d['menu'] ?? false),
                'fields'   => is_array($d['fields'] ?? null) ? $d['fields'] : [],
                'copy'     => isset($d['copy']) && is_string($d['copy']) && $d['copy'] !== '' ? $d['copy'] : null,
            ];
        }
        if ($types === [] && is_file($this->app->siteDir . '/templates/page.php')) {
            $types[self::BLANK] = ['label' => 'Blank page', 'help' => 'A page with a heading and text, for you to fill in.',
                'template' => 'page', 'parent' => null, 'menu' => false, 'fields' => [], 'copy' => null];
        }
        ksort($types);
        return $types;
    }

    /**
     * Creates a page in every language, hidden, and returns its id.
     *
     * @param array<string, string> $titles language => title; the default language's is required, others default to it
     * @param ?string $type   a page type from types(), or null with $copy
     * @param ?string $copy   a page whose content (template, fields, list…) each language starts from
     * @param ?string $parent the page it sits under (null: the type's parent, or a copy's parent, or the top level);
     *                        '' forces the top level
     * @param array<string, string> $slugs language => address part; made from the title when left out
     * @param bool $menu also add it to the menu (under its parent when the parent is in the menu); a hidden page stays
     *                   out of the built menu until it is shown
     */
    public function create(array $titles, ?string $type = null, ?string $copy = null, ?string $parent = null,
        array $slugs = [], bool $menu = false, ?string $id = null): string
    {
        $langs = $this->app->config['languages'];
        $default = $this->app->config['default_language'];
        $titles = array_map(fn ($t) => trim((string) preg_replace('/\s+/u', ' ', Html::stripTags((string) $t))), $titles);
        if (($titles[$default] ?? '') === '') {
            throw new LouException('Give the page a title');
        }
        foreach ($titles as $t) {
            if (mb_strlen($t) > self::MAX_TITLE) {
                throw new LouException('title is too long (max ' . self::MAX_TITLE . ')');
            }
        }
        $site = Site::load($this->app);
        $spec = null;
        if ($copy === null) {
            $types = $this->types();
            if ($type === null || $type === '') {
                throw new LouException('Choose what kind of page to add');
            }
            $spec = $types[$type] ?? throw new LouException("Unknown page type '$type'");
            $copy = $spec['copy'];
            $menu = $menu || $spec['menu'];
        }
        if ($copy !== null) {
            $this->assertPage($site, $copy);
        }
        $parent ??= $spec['parent'] ?? ($copy !== null ? $site->page($copy, $default)?->parent : null);
        $parent = $parent === '' ? null : $parent;
        if ($parent !== null) {
            $this->assertPage($site, $parent);
            if ($parent === Page::NOT_FOUND) {
                throw new LouException('Pages can\'t sit under the not-found page');
            }
        }

        $id = $id !== null && $id !== '' ? $id : Str::slug($titles[$default], 'page');
        if (!preg_match(self::ID_RE, $id)) {
            throw new LouException('Page ids may contain lowercase letters, digits and dashes');
        }
        $id = $this->freeId($id);

        $files = [];
        foreach ($langs as $lang) {
            $title = ($titles[$lang] ?? '') !== '' ? $titles[$lang] : $titles[$default];
            $slug = trim((string) ($slugs[$lang] ?? ''));
            $slug = $slug !== '' ? $slug : Str::slug($title, $id);
            if (!preg_match(self::ID_RE, $slug)) {
                throw new LouException('Slugs may contain lowercase letters, digits and dashes');
            }
            $slug = $this->freeSlug($site, $slug, $parent, $lang);
            if ($copy !== null) {
                $data = Fs::readJson($this->app->siteDir . "/content/pages/$copy/$lang.json");
                unset($data['slug'], $data['title'], $data['menu_label'], $data['seo_title'], $data['description'],
                    $data['visibility'], $data['order'], $data['parent']);
            } else {
                $data = ['template' => $spec['template'], 'fields' => $spec['fields']];
            }
            $data = ['slug' => $slug, 'title' => $title] + ($parent !== null ? ['parent' => $parent] : []) + $data
                + ['visibility' => Visibility::HIDDEN];
            if (($data['fields'] ?? null) === []) {
                $data['fields'] = (object) [];
            }
            $files["content/pages/$id/$lang.json"] = $data;
        }
        $this->writeAndCheck($files);
        if ($menu) {
            try {
                $this->addToMenu($id, $parent);
            } catch (LouException $e) {
                Fs::removeDir($this->app->siteDir . "/content/pages/$id");
                throw $e;
            }
        }
        return $id;
    }

    /**
     * Copies a page in every language next to the original (same parent and template) as "<id>-N", with "-N" on the
     * slugs and " (N)" on the titles. The copy is hidden; child pages aren't copied.
     */
    public function duplicate(string $id): string
    {
        $site = Site::load($this->app);
        $this->assertPage($site, $id);
        if (in_array($id, [Page::HOME, Page::NOT_FOUND], true)) {
            throw new LouException('The home page and the not-found page can\'t be copied');
        }
        $base = preg_replace('/-\d+$/', '', $id) ?? $id;
        for ($n = 2; is_dir($this->app->siteDir . "/content/pages/$base-$n"); $n++) {
        }
        $new = "$base-$n";
        $files = [];
        foreach ($this->app->config['languages'] as $lang) {
            $data = Fs::readJson($this->app->siteDir . "/content/pages/$id/$lang.json");
            $slugBase = preg_replace('/-\d+$/', '', (string) ($data['slug'] ?? $base)) ?? $base;
            $data['slug'] = $this->freeSlug($site, "$slugBase-$n", isset($data['parent']) ? (string) $data['parent'] : null, $lang);
            $data['title'] = trim((string) ($data['title'] ?? '')) . " ($n)";
            if (isset($data['menu_label'])) {
                $data['menu_label'] = trim((string) $data['menu_label']) . " ($n)";
            }
            if (isset($data['order'])) {
                $data['order'] = (int) $data['order'] + 1;
            }
            unset($data['visibility']);
            $data['visibility'] = Visibility::HIDDEN;
            $files["content/pages/$new/$lang.json"] = $data;
        }
        $this->writeAndCheck($files);
        return $new;
    }

    /**
     * Why a page can't be deleted, or null. Home, not-found, pages with child pages, a collection's or taxonomy's
     * page, and pages a template or the site config names (e.g. a form's thank-you page) stay.
     */
    public function blocker(string $id): ?string
    {
        $site = Site::load($this->app);
        $this->assertPage($site, $id);
        if (in_array($id, [Page::HOME, Page::NOT_FOUND], true)) {
            return 'The home page and the not-found page can\'t be deleted.';
        }
        foreach ($site->allPages() as $p) {
            if ($p->parent === $id && $p->kind === Page::KIND_PAGE) {
                return 'It has pages under it. Delete or move those first.';
            }
        }
        $c = $site->collections();
        foreach ([...$c->collections(), ...$c->taxonomies()] as $col) {
            if ($col->base === $id) {
                return 'It lists a collection, so it can\'t be deleted here. You can hide it instead.';
            }
        }
        if ($this->namedInCode($id)) {
            return 'The site\'s design links to it directly, so a developer has to change that first. You can hide it instead.';
        }
        return null;
    }

    /**
     * Deletes a page in every language, takes it out of the menu and writes where its old addresses go:
     * $to is a page id, "gone" (410: tells visitors and search engines the page is gone for good), or '' for the page
     * above it (or home). Only addresses that were live get an entry in redirects.json.
     */
    public function delete(string $id, string $to = ''): void
    {
        if (($why = $this->blocker($id)) !== null) {
            throw new LouException($why);
        }
        $site = Site::load($this->app);
        $default = $this->app->config['default_language'];
        if ($to === '') {
            $to = $site->page($id, $default)?->parent ?? Page::HOME;
            $to = $site->page($to, $default)?->isHidden() ? $site->hiddenTarget($site->page($to, $default))->id : $to;
        } elseif ($to !== 'gone') {
            $this->assertPage($site, $to);
            if ($to === $id || $to === Page::NOT_FOUND) {
                throw new LouException('Choose another page to send visitors to');
            }
        }
        $redirectsFile = $this->app->siteDir . '/redirects.json';
        $redirects = is_file($redirectsFile) ? Fs::readJson($redirectsFile) : [];
        $byFrom = [];
        foreach ($redirects as $e) {
            $byFrom[(string) ($e['from'] ?? '')] = $e;
        }
        foreach ($this->app->config['languages'] as $lang) {
            if (!$this->wasLive($id, $lang)) {
                continue;
            }
            $from = $site->path($id, $lang);
            $byFrom[$from] = $to === 'gone' ? ['from' => $from, 'status' => 410, 'auto' => 'gone']
                : ['from' => $from, 'to' => ['page' => $to, 'lang' => $lang], 'auto' => 'gone'];
        }
        // redirects that sent visitors here now go where this page's own address goes
        foreach ($byFrom as $from => $e) {
            if (is_array($e['to'] ?? null) && ($e['to']['page'] ?? '') === $id) {
                $byFrom[$from] = $to === 'gone' ? ['from' => $from, 'status' => 410, 'auto' => 'gone']
                    : ['from' => $from, 'to' => ['page' => $to, 'lang' => $e['to']['lang']], 'auto' => 'gone'];
            }
        }
        ksort($byFrom);
        $menuFile = $this->app->siteDir . '/menu.json';
        $originals = [$redirectsFile => is_file($redirectsFile) ? (string) file_get_contents($redirectsFile) : null,
            $menuFile => is_file($menuFile) ? (string) file_get_contents($menuFile) : null];
        $dir = $this->app->siteDir . "/content/pages/$id";
        $backup = [];
        foreach (glob("$dir/*") ?: [] as $f) {
            $backup[$f] = (string) file_get_contents($f);
        }
        if ($byFrom !== [] || $originals[$redirectsFile] !== null) {
            Fs::writeJson($redirectsFile, array_values($byFrom));
        }
        if ($originals[$menuFile] !== null) {
            Fs::writeJson($menuFile, self::withoutPage(Fs::readJson($menuFile), $id));
        }
        Fs::removeDir($dir);
        try {
            Site::load($this->app);
        } catch (LouException $e) {
            foreach ($backup as $f => $content) {
                Fs::write($f, $content);
            }
            foreach ($originals as $f => $content) {
                $content === null ? @unlink($f) : Fs::write($f, $content);
            }
            throw $e;
        }
    }

    /**
     * Whether the page's address in $lang (or any language) has been on the live site: it is live now, or was before it
     * was hidden (var/lastmod.json keeps those, see LastMod). A page hidden since it was added never was.
     */
    public function wasLive(string $id, ?string $lang = null): bool
    {
        $file = $this->app->varDir . '/lastmod.json';
        $live = is_file($file) ? Fs::readJson($file) : [];
        foreach ($lang !== null ? [$lang] : $this->app->config['languages'] as $l) {
            if (isset($live["$id|$l"])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Pages whose texts link to this page with a page: link (they lose the link when it's deleted).
     * @return list<array{id: string, lang: string, title: string}>
     */
    public function linkedFrom(string $id): array
    {
        $out = [];
        $site = Site::load($this->app);
        foreach ($site->allPages() as $p) {
            if ($p->baseId() === $id || $p->pageNo > 1) {
                continue;
            }
            $json = json_encode($p->fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
            if (preg_match('/page:' . preg_quote($id, '/') . '(?:[#"\\\\])/', $json)) {
                $out[] = ['id' => $p->id, 'lang' => $p->lang, 'title' => $p->title];
            }
        }
        return $out;
    }

    /** Adds a page to menu.json: under its parent's menu item when the parent is in the menu, else at the end. */
    public function addToMenu(string $id, ?string $parent): void
    {
        $store = new ContentStore($this->app);
        $menu = $store->menu();
        $found = false;
        $walk = function (array $items) use (&$walk, $id, &$found): bool {
            foreach ($items as $item) {
                if ($item['page'] === $id || $walk($item['children'])) {
                    return true;
                }
            }
            return false;
        };
        if ($walk($menu)) {
            return; // already there
        }
        $add = function (array &$items) use (&$add, $id, $parent, &$found): void {
            foreach ($items as &$item) {
                if ($item['page'] === $parent) {
                    $item['children'][] = ['page' => $id, 'children' => [], 'extra' => []];
                    $found = true;
                    return;
                }
                $add($item['children']);
                if ($found) {
                    return;
                }
            }
        };
        if ($parent !== null) {
            $add($menu);
        }
        if (!$found) {
            $menu[] = ['page' => $id, 'children' => [], 'extra' => []];
        }
        $store->setMenu($menu);
    }

    /** Whether the page is in menu.json (at any level). */
    public function inMenu(string $id): bool
    {
        $file = $this->app->siteDir . '/menu.json';
        $found = false;
        $walk = function (array $items) use (&$walk, $id, &$found): void {
            foreach ($items as $item) {
                $page = is_string($item) ? $item : (string) ($item['page'] ?? '');
                $found = $found || $page === $id;
                if (is_array($item) && is_array($item['children'] ?? null)) {
                    $walk($item['children']);
                }
            }
        };
        $walk(is_file($file) ? Fs::readJson($file) : []);
        return $found;
    }

    /** Puts a page in the menu (see addToMenu()) or takes it out (its sub-items take its place). Returns whether it changed. */
    public function setInMenu(string $id, bool $in): bool
    {
        $site = Site::load($this->app);
        $this->assertPage($site, $id);
        if ($id === Page::NOT_FOUND) {
            throw new LouException('The not-found page can\'t be in the menu');
        }
        if ($this->inMenu($id) === $in) {
            return false;
        }
        if ($in) {
            $this->addToMenu($id, $site->page($id, $this->app->config['default_language'])?->parent);
        } else {
            $file = $this->app->siteDir . '/menu.json';
            Fs::writeJson($file, self::withoutPage(Fs::readJson($file), $id));
        }
        return true;
    }

    /** menu.json items without a page; its sub-items take its place. */
    public static function withoutPage(array $items, string $id): array
    {
        $out = [];
        foreach ($items as $item) {
            $page = is_string($item) ? $item : (string) ($item['page'] ?? '');
            $children = is_array($item) && is_array($item['children'] ?? null) ? self::withoutPage($item['children'], $id) : [];
            if ($page === $id) {
                array_push($out, ...$children);
                continue;
            }
            if (is_array($item)) {
                $item['children'] = $children;
                if ($children === []) {
                    unset($item['children']);
                }
                $item = count($item) === 1 && isset($item['page']) ? $item['page'] : $item;
            }
            $out[] = $item;
        }
        return $out;
    }

    private function assertPage(Site $site, string $id): void
    {
        if (!preg_match(self::ID_RE, $id) || $site->page($id, $this->app->config['default_language'])?->kind !== Page::KIND_PAGE) {
            throw new LouException("Page '$id' does not exist");
        }
    }

    private function freeId(string $id): string
    {
        $pages = $this->app->siteDir . '/content/pages';
        if (!is_dir("$pages/$id")) {
            return $id;
        }
        for ($n = 2; is_dir("$pages/$id-$n"); $n++) {
        }
        return "$id-$n";
    }

    /** $slug, or $slug-2, -3… when a page next to it (same parent, same language) already has it. */
    private function freeSlug(Site $site, string $slug, ?string $parent, string $lang): string
    {
        $taken = [];
        foreach ($site->allPages() as $p) {
            if ($p->lang === $lang && $p->parent === $parent && $p->kind === Page::KIND_PAGE) {
                $taken[$p->slug] = true;
            }
        }
        foreach ($site->hiddenPages() as $p) {
            if ($p->lang === $lang && $p->parent === $parent) {
                $taken[$p->slug] = true;
            }
        }
        if (!isset($taken[$slug])) {
            return $slug;
        }
        $base = preg_replace('/-\d+$/', '', $slug) ?? $slug;
        for ($n = 2; isset($taken["$base-$n"]); $n++) {
        }
        return "$base-$n";
    }

    /** Whether a template or config.php names the page id in quotes (e.g. $v->url('contact'), 'success' => ['page' => 'thank-you']). */
    private function namedInCode(string $id): bool
    {
        $re = '/([\'"])' . preg_quote($id, '/') . '\1/';
        $files = [$this->app->siteDir . '/config.php'];
        $dir = $this->app->siteDir . '/templates';
        if (is_dir($dir)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                    $files[] = $f->getPathname();
                }
            }
        }
        foreach ($files as $f) {
            if (is_file($f) && preg_match($re, (string) file_get_contents($f))) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, array> $files path under site/ => data; all are removed again when the site no longer loads */
    private function writeAndCheck(array $files): void
    {
        $dirs = [];
        foreach ($files as $path => $data) {
            Fs::writeJson($this->app->siteDir . '/' . $path, $data);
            $dirs[dirname($this->app->siteDir . '/' . $path)] = true;
        }
        try {
            Site::load($this->app);
        } catch (LouException $e) {
            foreach (array_keys($dirs) as $d) {
                Fs::removeDir($d);
            }
            throw $e;
        }
    }
}
