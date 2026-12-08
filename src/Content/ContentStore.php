<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\App;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\Support\Html;

/**
 * The only way the admin editor writes content. It can change values inside a page's `fields`
 * and its title/description/menu label (plus the slug for admins), and the existing texts of the shared
 * site content and strings (Site details), and whether pages and entries are live, unlisted or hidden. Never templates
 * or structure, except duplicating or deleting pages whose template the site lists in admin.repeatable (e.g. job ads).
 */
final class ContentStore
{
    private const SEGMENT = '/^[A-Za-z0-9_]+$/';
    /** A page id, or a collection entry's "<collection>/<id>". */
    public const PAGE_ID_RE = '#^[a-z0-9]+(?:-[a-z0-9]+)*(/[a-z0-9]+(?:-[a-z0-9]+)*)?$#';
    private const MAX_DEPTH = 5;

    public function __construct(private readonly App $app)
    {
    }

    public function file(string $id, string $lang): string
    {
        $id = Page::stripPageNo($id); // page 2 of a list is edited as the list's page
        if (str_contains($id, ':')) {
            throw new LouException('Term pages show the name and description of the term. Change those under the taxonomy\'s terms, or ask your assistant.');
        }
        if (!preg_match(self::PAGE_ID_RE, $id) || !in_array($lang, $this->app->config['languages'], true)) {
            throw new LouException('Invalid page or language');
        }
        $file = $this->app->siteDir . '/' . Site::contentDir($id) . "/$lang.json";
        if (!is_file($file)) {
            throw new LouException("Page '$id' does not exist in '$lang'");
        }
        return $file;
    }

    /** A page's language file; for an entry, with the fields of its shared.json merged in (as templates see them). */
    public function read(string $id, string $lang): array
    {
        $data = Fs::readJson($file = $this->file($id, $lang));
        $shared = dirname($file) . '/shared.json';
        if (str_contains($id, '/') && is_file($shared) && is_array($f = Fs::readJson($shared)['fields'] ?? null)) {
            $data['fields'] = array_replace(is_array($data['fields'] ?? null) ? $data['fields'] : [], $f);
        }
        return $data;
    }

    /**
     * Set a field. $type: text (plain, tags stripped), html (sanitised rich text).
     * The path must point into an existing structure; an existing array (e.g. an image) can't be overwritten with text.
     */
    public function setField(string $id, string $lang, string $path, string $type, string $value): void
    {
        $value = match ($type) {
            'text'  => trim(preg_replace('/\s+/u', ' ', Html::stripTags($value)) ?? ''),
            'html'  => Html::sanitise($value),
            default => throw new LouException("Unknown field type '$type'"),
        };
        if (mb_strlen($value) > 50000) {
            throw new LouException('Value too long');
        }
        $this->update($id, $lang, function (array $data) use ($path, $value): array {
            $data['fields'] = self::put($data['fields'] ?? [], $path, $value, false);
            return $data;
        }, $path);
    }

    /**
     * Sets several top-level fields of a page from the page fields form (fields/<template>.json): values are cleaned
     * by the schema, null removes a field, fields not sent stay. The site must still load (the schema is checked).
     * @param array<string, mixed> $values
     */
    public function setFields(string $id, string $lang, array $values, Fields $schema): void
    {
        $values = $schema->clean($values);
        $this->update($id, $lang, function (array $data) use ($values): array {
            $fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];
            foreach ($values as $k => $v) {
                if ($v === null) {
                    unset($fields[$k]);
                } else {
                    $fields[$k] = $v;
                }
            }
            $data['fields'] = $fields;
            return $data;
        });
    }

    /**
     * The order of a list page's entries ("list": {"sort": …}) in every language of the page: '' (the collection's
     * own order), "order" (manual), or a field / title with - for descending ("-date" = newest first).
     */
    public function setListSort(string $id, string $sort): void
    {
        if ($sort !== '' && !preg_match('/^-?[a-z][a-z0-9_]*$/', $sort)) {
            throw new LouException('Invalid sort order');
        }
        foreach ($this->app->config['languages'] as $lang) {
            if (!is_file($this->app->siteDir . '/' . Site::contentDir($id) . "/$lang.json")) {
                continue;
            }
            $this->update($id, $lang, function (array $data) use ($sort): array {
                if (!is_array($data['list'] ?? null)) {
                    throw new LouException('This page lists no entries');
                }
                if ($sort === '') {
                    unset($data['list']['sort']);
                } else {
                    $data['list']['sort'] = $sort;
                }
                return $data;
            });
        }
    }

    /** @param array{src: string, alt?: string, width?: int, height?: int} $image */
    public function setImage(string $id, string $lang, string $path, array $image): void
    {
        if (!str_starts_with($image['src'], '/assets/')) {
            throw new LouException('Images must live under /assets/');
        }
        $this->update($id, $lang, function (array $data) use ($path, $image): array {
            $current = self::get($data['fields'] ?? [], $path);
            $merged = (is_array($current) ? $current : []) + [];
            foreach (['src', 'alt', 'width', 'height'] as $k) {
                if (array_key_exists($k, $image)) {
                    $merged[$k] = $k === 'width' || $k === 'height' ? (int) $image[$k] : trim(Html::stripTags((string) $image[$k]));
                }
            }
            $data['fields'] = self::put($data['fields'] ?? [], $path, $merged, true);
            return $data;
        }, $path);
    }

    /**
     * @param array<string, string> $meta title, description, menu_label, seo_title, noindex ('1' or '0'),
     *                                    nosearch ('1' leaves the page out of the site search: "search": false), slug.
     *                                    An empty description, menu label or search engine title removes it.
     */
    public function setMeta(string $id, string $lang, array $meta, bool $allowSlug): void
    {
        $this->update($id, $lang, function (array $data) use ($meta, $allowSlug, $id): array {
            if (array_key_exists('noindex', $meta)) {
                if (in_array((string) $meta['noindex'], ['1', 'true', 'on'], true)) {
                    $data['noindex'] = true;
                } else {
                    unset($data['noindex']);
                }
            }
            if (array_key_exists('nosearch', $meta)) {
                if (in_array((string) $meta['nosearch'], ['1', 'true', 'on'], true)) {
                    $data['search'] = false;
                } else {
                    unset($data['search']);
                }
            }
            foreach (['title' => 200, 'description' => 500, 'menu_label' => 80, 'seo_title' => 200] as $k => $max) {
                if (array_key_exists($k, $meta)) {
                    $v = trim(preg_replace('/\s+/u', ' ', Html::stripTags((string) $meta[$k])) ?? '');
                    if (mb_strlen($v) > $max) {
                        throw new LouException("$k is too long (max $max)");
                    }
                    if ($v === '' && $k !== 'title') {
                        unset($data[$k]);
                    } else {
                        $data[$k] = $v;
                    }
                }
            }
            if ($allowSlug && isset($meta['slug']) && !in_array($id, [Page::HOME, Page::NOT_FOUND], true)) {
                $slug = (string) $meta['slug'];
                if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
                    throw new LouException('Slugs may contain lowercase letters, digits and dashes');
                }
                $data['slug'] = $slug;
            }
            return $data;
        });
    }

    public const ITEM_ACTIONS = ['duplicate', 'delete', 'up', 'down'];
    public const MAX_ITEMS = 100;

    /**
     * Duplicate, delete or move one item of a list field (e.g. "features.2" in "features": [...]).
     * Only lists that already exist in the content can change, so the template decides what repeats.
     *
     * The same change is made in every language whose list has the same length, so item N stays the
     * same item in every language. Each language duplicates its own text. Languages whose list differs
     * are left alone and returned, so the editor can say so.
     *
     * @return array{index: int, skipped: list<string>} index: where the item is now (the copy, for duplicate)
     */
    public function itemAction(string $id, string $lang, string $path, string $action): array
    {
        if (!in_array($action, self::ITEM_ACTIONS, true)) {
            throw new LouException("Unknown item action '$action'");
        }
        $parts = self::segments($path);
        $index = array_pop($parts);
        if ($parts === [] || !ctype_digit($index)) {
            throw new LouException("'$path' is not a list item");
        }
        $listPath = implode('.', $parts);
        $i = (int) $index;
        $sharedFile = $this->sharedFieldFile($id, $listPath);
        $list = self::get(($sharedFile !== null ? Fs::readJson($sharedFile) : $this->read($id, $lang))['fields'] ?? [], $listPath);
        if (!is_array($list) || !array_is_list($list) || !array_key_exists($i, $list)) {
            throw new LouException("'$path' is not a list item");
        }
        $count = count($list);
        $to = match ($action) {
            'duplicate' => $count >= self::MAX_ITEMS ? throw new LouException('This list is full ({n} items)', vars: ['n' => self::MAX_ITEMS]) : $i + 1,
            'delete'    => $count <= 1 ? throw new LouException('The last item of a list can\'t be deleted. Ask your assistant to remove the whole section.') : min($i, $count - 2),
            'up'        => $i === 0 ? throw new LouException('This is already the first item') : $i - 1,
            'down'      => $i === $count - 1 ? throw new LouException('This is already the last item') : $i + 1,
        };

        $originals = [];
        $skipped = [];
        $dir = $this->app->siteDir . '/' . Site::contentDir(Page::stripPageNo($id));
        // a list that is the same in every language (an entry's shared field) lives once, in shared.json
        $files = $sharedFile !== null ? [$sharedFile] : array_map(fn ($l) => "$dir/$l.json", $this->app->config['languages']);
        foreach ($files as $file) {
            $l = basename($file, '.json');
            if (!is_file($file)) {
                continue;
            }
            $data = Fs::readJson($file);
            $items = self::get($data['fields'] ?? [], $listPath);
            if (!is_array($items) || !array_is_list($items) || count($items) !== $count) {
                $skipped[] = $l;
                continue;
            }
            switch ($action) {
                case 'duplicate':
                    array_splice($items, $i + 1, 0, [$items[$i]]);
                    break;
                case 'delete':
                    array_splice($items, $i, 1);
                    break;
                default:
                    [$items[$i], $items[$to]] = [$items[$to], $items[$i]];
            }
            $data['fields'] = self::put($data['fields'] ?? [], $listPath, $items, true);
            $originals[$file] = (string) file_get_contents($file);
            $this->replace($file, self::encode($data));
        }
        try {
            Site::load($this->app);
        } catch (LouException $e) {
            foreach ($originals as $file => $contents) {
                $this->replace($file, $contents);
            }
            throw $e;
        }
        return ['index' => $to, 'skipped' => $skipped];
    }

    /**
     * Make pages or entries live, unlisted or hidden (Visibility), in every language or only in $langs.
     * A page keeps it in each language file. An entry keeps it in shared.json when it applies to every language,
     * else in its language files. Live removes the key. All in one go: if the site no longer loads, nothing changes.
     * @param list<string> $ids page ids and entry ids ("<collection>/<id>")
     * @param list<string>|null $langs null = every language
     * @return list<string> the ids that changed
     */
    public function setVisibility(array $ids, string $visibility, ?array $langs = null): array
    {
        if (!in_array($visibility, Visibility::ALL, true)) {
            throw new LouException('Visibility must be live, unlisted or hidden');
        }
        $all = $this->app->config['languages'];
        if ($langs !== null && ($langs === [] || array_diff($langs, $all))) {
            throw new LouException('Unknown language');
        }
        $originals = [];
        $changed = [];
        $put = function (string $file, ?string $v) use (&$originals): bool {
            $data = is_file($file) ? Fs::readJson($file) : [];
            if (($data['visibility'] ?? null) === $v) {
                return false;
            }
            if ($v === null) {
                unset($data['visibility']);
            } else {
                $data['visibility'] = $v;
            }
            $originals[$file] ??= is_file($file) ? (string) file_get_contents($file) : null;
            $this->replace($file, self::encode($data));
            return true;
        };
        $value = $visibility === Visibility::LIVE ? null : $visibility;
        try {
            foreach (array_values(array_unique($ids)) as $id) {
                $id = Page::stripPageNo((string) $id);
                if (in_array($id, [Page::HOME, Page::NOT_FOUND], true)) {
                    throw new LouException($id === Page::HOME ? 'The home page is always live' : 'The not-found page is always live');
                }
                $files = [];
                foreach ($all as $l) {
                    try {
                        $files[$l] = $this->file($id, $l);
                    } catch (LouException $e) {
                        if (str_contains($id, ':') || !preg_match(self::PAGE_ID_RE, $id)) {
                            throw $e;
                        }
                    }
                }
                if ($files === []) {
                    throw new LouException("'$id' does not exist");
                }
                $did = false;
                if (!str_contains($id, '/')) {
                    foreach ($files as $l => $file) {
                        if ($langs === null || in_array($l, $langs, true)) {
                            $did = $put($file, $value) || $did;
                        }
                    }
                } else {
                    $sharedFile = dirname(reset($files)) . '/shared.json';
                    $shared = is_file($sharedFile) ? Fs::readJson($sharedFile) : [];
                    if ($langs === null) {
                        foreach ($files as $file) {
                            $did = $put($file, null) || $did;
                        }
                        if ($value !== null || isset($shared['visibility'])) {
                            $did = $put($sharedFile, $value) || $did;
                        }
                    } else {
                        // per language: what shared.json said moves into the language files first
                        if (isset($shared['visibility'])) {
                            foreach ($files as $file) {
                                $put($file, (string) $shared['visibility']);
                            }
                            $did = $put($sharedFile, null) || $did;
                        }
                        foreach ($files as $l => $file) {
                            if (in_array($l, $langs, true)) {
                                $did = $put($file, $value) || $did;
                            }
                        }
                    }
                    if (is_file($sharedFile) && Fs::readJson($sharedFile) === [] && array_key_exists($sharedFile, $originals) && $originals[$sharedFile] === null) {
                        @unlink($sharedFile); // made just now and empty again
                    }
                }
                if ($did) {
                    $changed[] = $id;
                }
            }
            Site::load($this->app);
        } catch (\Throwable $e) {
            foreach ($originals as $file => $contents) {
                $contents === null ? @unlink($file) : $this->replace($file, $contents);
            }
            throw $e;
        }
        return $changed;
    }

    /** Templates whose pages editors may duplicate and delete (site config admin.repeatable). */
    public function isRepeatable(string $id): bool
    {
        $templates = (array) ($this->app->config['admin']['repeatable'] ?? []);
        if (in_array($id, [Page::HOME, Page::NOT_FOUND], true) || $templates === [] || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $id)) {
            return false;
        }
        foreach ($this->app->config['languages'] as $lang) {
            $file = $this->app->siteDir . "/content/pages/$id/$lang.json";
            if (is_file($file)) {
                return in_array((string) (Fs::readJson($file)['template'] ?? 'page'), $templates, true);
            }
        }
        return false;
    }

    /**
     * Copies a repeatable page (every language) to a new id with "-2", "-3"… appended to id, slugs and labels.
     * The copy sits next to the original (same parent and template) and is edited like any page.
     */
    public function duplicatePage(string $id): string
    {
        $this->file($id, $this->app->config['default_language']);
        if (!$this->isRepeatable($id)) {
            throw new LouException("Page '$id' can't be duplicated in the editor");
        }
        $pages = $this->app->siteDir . '/content/pages';
        $base = preg_replace('/-\d+$/', '', $id) ?? $id;
        for ($n = 2; is_dir("$pages/$base-$n"); $n++) {
        }
        $new = "$base-$n";
        foreach ($this->app->config['languages'] as $lang) {
            $data = $this->read($id, $lang);
            $data['slug'] = (preg_replace('/-\d+$/', '', (string) ($data['slug'] ?? $base)) ?? $base) . "-$n";
            $data['title'] = trim((string) ($data['title'] ?? '')) . " ($n)";
            if (isset($data['menu_label'])) {
                $data['menu_label'] = trim((string) $data['menu_label']) . " ($n)";
            }
            $data['order'] = (int) ($data['order'] ?? 0) + 1;
            Fs::writeJson("$pages/$new/$lang.json", $data);
        }
        try {
            Site::load($this->app);
        } catch (LouException $e) {
            Fs::removeDir("$pages/$new");
            throw $e;
        }
        return $new;
    }

    /** Deletes a repeatable page in every language. Pages in the menu or with child pages can't be deleted here. */
    public function deletePage(string $id): void
    {
        $this->file($id, $this->app->config['default_language']);
        if (!$this->isRepeatable($id)) {
            throw new LouException("Page '$id' can't be deleted in the editor");
        }
        $site = Site::load($this->app);
        foreach ($site->allPages() as $p) {
            if ($p->parent === $id) {
                throw new LouException("Page '$id' has child pages, delete those first");
            }
        }
        $inMenu = false;
        $menu = $site->menu();
        array_walk_recursive($menu, function ($v, $k) use ($id, &$inMenu): void {
            $inMenu = $inMenu || ($k === 'page' && $v === $id);
        });
        if ($inMenu) {
            throw new LouException("Page '$id' is in the menu, so it can't be deleted here");
        }
        Fs::removeDir($this->app->siteDir . "/content/pages/$id");
    }

    /**
     * Shared texts as path => value: 'site' is content/site/<lang>.json (company, address, footer…),
     * 'strings' is content/strings/<lang>.json (labels and buttons). Only text values, nested one level at most
     * (e.g. social.facebook); lists and deeper structures are left to assistants.
     * @return array<string, string>
     */
    public function shared(string $kind, string $lang): array
    {
        $data = Fs::readJson($this->sharedFile($kind, $lang));
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($v)) {
                $out[(string) $k] = $v;
            } elseif (is_array($v) && !array_is_list($v) && !self::isImage($v)) {
                foreach ($v as $k2 => $v2) {
                    if (is_string($v2)) {
                        $out["$k.$k2"] = $v2;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Change shared texts (see shared()). Only values that already exist can change, and they stay plain text.
     * @param array<string, string> $values path => new value
     * @return list<string> the paths that changed
     */
    public function setShared(string $kind, string $lang, array $values): array
    {
        $file = $this->sharedFile($kind, $lang);
        $original = (string) file_get_contents($file);
        $data = Fs::readJson($file);
        $current = $this->shared($kind, $lang);
        $changed = [];
        foreach ($values as $path => $value) {
            $path = (string) $path;
            if (!array_key_exists($path, $current)) {
                throw new LouException("Unknown text '$path'");
            }
            $value = trim(preg_replace('/\s+/u', ' ', Html::stripTags((string) $value)) ?? '');
            if (mb_strlen($value) > 5000) {
                throw new LouException('Value too long');
            }
            if ($value === $current[$path]) {
                continue;
            }
            if (array_key_exists($path, $data)) {
                $data[$path] = $value; // top-level key, which may itself contain dots (strings like form.send)
            } else {
                [$a, $b] = explode('.', $path, 2);
                $data[$a][$b] = $value;
            }
            $changed[] = $path;
        }
        if ($changed) {
            $this->replace($file, self::encode($data));
            try {
                Site::load($this->app);
            } catch (LouException $e) {
                $this->replace($file, $original);
                throw $e;
            }
        }
        return $changed;
    }

    /**
     * Shared images (logo, footer logos…) in content/site/<lang>.json as path => {src, alt, width?, height?}:
     * objects with a "src", at the top level or nested one level (e.g. "logo", "footer.badge").
     * Templates show them with $v->globalImage('logo'). Only images that already exist can change.
     * @return array<string, array<string, mixed>>
     */
    public function sharedImages(string $lang): array
    {
        $out = [];
        foreach (Fs::readJson($this->sharedFile('site', $lang)) as $k => $v) {
            if (!is_array($v) || array_is_list($v)) {
                continue;
            }
            if (self::isImage($v)) {
                $out[(string) $k] = $v;
                continue;
            }
            foreach ($v as $k2 => $v2) {
                if (is_array($v2) && self::isImage($v2)) {
                    $out["$k.$k2"] = $v2;
                }
            }
        }
        return $out;
    }

    /**
     * Replace a shared image and/or its description. A new file (src, width, height) is used in every language
     * that has this image, so the logo stays the same everywhere; the description (alt) is per language.
     * @param array{src?: string, alt?: string, width?: int, height?: int} $image
     * @return list<string> the languages whose file changed
     */
    public function setSharedImage(string $lang, string $path, array $image): array
    {
        if (!array_key_exists($path, $this->sharedImages($lang))) {
            throw new LouException("Unknown image '$path'");
        }
        if (isset($image['src']) && !str_starts_with((string) $image['src'], '/assets/')) {
            throw new LouException('Images must live under /assets/');
        }
        $originals = [];
        $changed = [];
        try {
            foreach ($this->app->config['languages'] as $l) {
                $file = $this->app->siteDir . "/content/site/$l.json";
                if (!is_file($file) || !array_key_exists($path, $this->sharedImages($l))) {
                    continue;
                }
                $data = Fs::readJson($file);
                $parts = explode('.', $path, 2);
                $img = count($parts) === 1 ? $data[$parts[0]] : $data[$parts[0]][$parts[1]];
                foreach (['src', 'width', 'height'] as $k) {
                    if (array_key_exists($k, $image)) {
                        $img[$k] = $k === 'src' ? (string) $image[$k] : (int) $image[$k];
                    }
                }
                if ($l === $lang && array_key_exists('alt', $image)) {
                    $img['alt'] = trim(preg_replace('/\s+/u', ' ', Html::stripTags((string) $image['alt'])) ?? '');
                }
                if (count($parts) === 1) {
                    $data[$parts[0]] = $img;
                } else {
                    $data[$parts[0]][$parts[1]] = $img;
                }
                $before = (string) file_get_contents($file);
                $after = self::encode($data);
                if ($before !== $after) {
                    $originals[$file] = $before;
                    $this->replace($file, $after);
                    $changed[] = $l;
                }
            }
            if ($changed) {
                Site::load($this->app);
            }
        } catch (LouException $e) {
            foreach ($originals as $file => $contents) {
                $this->replace($file, $contents);
            }
            throw $e;
        }
        return $changed;
    }

    /**
     * The menu as the admin's menu editor shows it: [{page, children, extra}], where extra keeps any other keys
     * an item had in menu.json (a template may use them), so saving from the editor never drops them.
     * @return list<array{page: string, children: list<array>, extra: array<string, mixed>}>
     */
    public function menu(): array
    {
        $file = $this->app->siteDir . '/menu.json';
        $walk = function (array $items) use (&$walk): array {
            $out = [];
            foreach ($items as $item) {
                $item = is_string($item) ? ['page' => $item] : (array) $item;
                $children = is_array($item['children'] ?? null) ? $item['children'] : [];
                $page = (string) ($item['page'] ?? '');
                unset($item['page'], $item['children']);
                $out[] = ['page' => $page, 'children' => $walk($children), 'extra' => $item];
            }
            return $out;
        };
        return $walk(is_file($file) ? Fs::readJson($file) : []);
    }

    public const MENU_MAX_DEPTH = 3;
    public const MENU_MAX_ITEMS = 200;

    /**
     * Replace the menu structure (menu.json) from the menu editor. Items are page ids, as
     * [{page, children?, extra?}]; every page must exist and may appear only once. Items without children or extra
     * keys are written as plain ids, like a hand-written menu.json.
     */
    public function setMenu(array $items): void
    {
        $seen = [];
        $count = 0;
        $walk = function (array $items, int $depth) use (&$walk, &$seen, &$count): array {
            if ($depth > self::MENU_MAX_DEPTH) {
                throw new LouException('The menu can be nested {n} levels deep at most', vars: ['n' => self::MENU_MAX_DEPTH - 1]);
            }
            $out = [];
            foreach ($items as $item) {
                if (!is_array($item) || !is_string($item['page'] ?? null)) {
                    throw new LouException('Invalid menu item');
                }
                $id = $item['page'];
                if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $id) || !is_dir($this->app->siteDir . "/content/pages/$id")) {
                    throw new LouException("Unknown page '$id'");
                }
                if (isset($seen[$id])) {
                    throw new LouException("Page '$id' is in the menu twice");
                }
                $seen[$id] = true;
                if (++$count > self::MENU_MAX_ITEMS) {
                    throw new LouException('Too many menu items');
                }
                $children = $walk(is_array($item['children'] ?? null) ? $item['children'] : [], $depth + 1);
                $extra = is_array($item['extra'] ?? null) ? $item['extra'] : [];
                unset($extra['page'], $extra['children']);
                $out[] = ($children || $extra) ? ['page' => $id] + $extra + ($children ? ['children' => $children] : []) : $id;
            }
            return $out;
        };
        $menu = $walk(array_values($items), 1);
        $file = $this->app->siteDir . '/menu.json';
        $original = is_file($file) ? (string) file_get_contents($file) : null;
        $this->replace($file, self::encode($menu));
        try {
            Site::load($this->app);
        } catch (LouException $e) {
            $original === null ? unlink($file) : $this->replace($file, $original);
            throw $e;
        }
    }

    /** An image value in content JSON: an object with a "src". */
    private static function isImage(array $v): bool
    {
        return isset($v['src']) && is_string($v['src']);
    }

    private function sharedFile(string $kind, string $lang): string
    {
        if (!in_array($kind, ['site', 'strings'], true) || !in_array($lang, $this->app->config['languages'], true)) {
            throw new LouException('Invalid language');
        }
        $file = $this->app->siteDir . "/content/$kind/$lang.json";
        if (!is_file($file)) {
            throw new LouException("content/$kind/$lang.json does not exist");
        }
        return $file;
    }

    /**
     * The shared.json of an entry when the field at $path is one of its collection's "translate": false fields
     * (the same in every language), else null. The file is created when it doesn't exist yet.
     */
    private function sharedFieldFile(string $id, string $path): ?string
    {
        $id = Page::stripPageNo($id);
        if (!str_contains($id, '/')) {
            return null;
        }
        $col = Collections::load($this->app->siteDir, $this->app->config['languages'])->collection(explode('/', $id, 2)[0]);
        if ($col === null || !$col->fields->shared(explode('.', $path)[0])) {
            return null;
        }
        $file = $this->app->siteDir . '/' . Site::contentDir($id) . '/shared.json';
        if (!is_file($file)) {
            Fs::write($file, "{}\n");
        }
        return $file;
    }

    private function update(string $id, string $lang, callable $fn, ?string $path = null): void
    {
        $file = $this->file($id, $lang);
        $shared = $path !== null ? $this->sharedFieldFile($id, $path) : null;
        if ($shared !== null && filesize($shared) <= 3) {
            // a shared.json created just now: removed again if the change fails
            $created = $shared;
        }
        $file = $shared ?? $file;
        $original = (string) file_get_contents($file);
        $data = $fn(Fs::readJson($file));
        $this->replace($file, self::encode($data));
        // the whole site must still load with the change (e.g. no duplicate slugs); otherwise undo it
        try {
            Site::load($this->app);
        } catch (LouException $e) {
            isset($created) ? @unlink($created) : $this->replace($file, $original);
            throw $e;
        }
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    private function replace(string $file, string $contents): void
    {
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(3));
        Fs::write($tmp, $contents);
        if (!rename($tmp, $file)) {
            @unlink($tmp);
            throw new LouException("Cannot write $file");
        }
    }

    private static function segments(string $path): array
    {
        $parts = explode('.', $path);
        if (count($parts) > self::MAX_DEPTH) {
            throw new LouException('Field path too deep');
        }
        foreach ($parts as $p) {
            if (!preg_match(self::SEGMENT, $p)) {
                throw new LouException("Invalid field path '$path'");
            }
        }
        return $parts;
    }

    private static function get(array $fields, string $path): mixed
    {
        $cur = $fields;
        foreach (self::segments($path) as $p) {
            if (!is_array($cur) || !array_key_exists($p, $cur)) {
                return null;
            }
            $cur = $cur[$p];
        }
        return $cur;
    }

    private static function put(array $fields, string $path, mixed $value, bool $allowArray): array
    {
        $parts = self::segments($path);
        $ref = &$fields;
        foreach ($parts as $i => $p) {
            $last = $i === count($parts) - 1;
            if ($last) {
                if (isset($ref[$p]) && is_array($ref[$p]) && !$allowArray) {
                    throw new LouException("Field '$path' is not a text field");
                }
                $ref[$p] = $value;
            } else {
                if (isset($ref[$p]) && !is_array($ref[$p])) {
                    throw new LouException("Field '$path' does not match the content structure");
                }
                $ref[$p] ??= [];
                $ref = &$ref[$p];
            }
        }
        return $fields;
    }
}
