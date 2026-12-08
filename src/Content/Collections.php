<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\LouException;
use Lou\Support\Fs;

/**
 * Collections, taxonomies, their terms and entries, as loaded from site/ (see SPEC 4.1).
 *
 *   site/collections/<collection>.json                     definitions (structure: assistants and developers)
 *   site/taxonomies/<taxonomy>.json
 *   site/content/entries/<collection>/<id>/<lang>.json     content (editors too)
 *   site/content/entries/<collection>/<id>/shared.json     fields marked "translate": false, terms, order
 *   site/content/terms/<taxonomy>/<lang>.json              {"<term id>": {"name": …, "slug": …, "parent": …}}
 *   site/fields/<template>.json                            optional field schema for pages with that template
 *
 * Everything is read once per build and queried from memory, so templates filter and sort without a database.
 */
final class Collections
{
    public const ID_RE = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
    /** Keys an entry's language file may have, besides fields (the same optional keys as pages). */
    public const ENTRY_KEYS = ['slug', 'title', 'description', 'fields', 'terms', 'order', 'seo_title', 'noindex', 'share_image',
        'search', 'sitemap', 'menu_label', 'visibility'];
    public const SHARED_KEYS = ['fields', 'terms', 'order', 'visibility'];
    public const TEMPLATE_RE = '/^[a-z0-9_\-]+$/';
    /** Keys of a page field schema file (site/fields/<template>.json). */
    public const PAGE_SCHEMA_KEYS = ['fields', 'description'];

    /** @var array<string, Collection> */
    private array $collections = [];
    /** @var array<string, Taxonomy> */
    private array $taxonomies = [];
    /** @var array<string, array<string, array<string, Term>>> terms[taxonomy][lang][id] */
    private array $terms = [];
    /** @var array<string, array<string, array<string, Entry>>> entries[collection][lang][id], sorted */
    private array $entries = [];
    /** @var array<string, Fields> field schemas of page templates, by template name */
    private array $pageFields = [];
    /** @var list<string> */
    private array $notes = [];
    /** @var (\Closure(Entry): string)|null an entry's effective visibility (Site adds its base page's); default: its own */
    private ?\Closure $visibilityOf = null;
    private ?\Closure $onRead = null;

    private function __construct(private readonly string $siteDir, private readonly array $languages)
    {
    }

    /** @param list<string> $languages */
    public static function load(string $siteDir, array $languages): self
    {
        $c = new self($siteDir, $languages);
        foreach (glob("$siteDir/taxonomies/*.json") ?: [] as $file) {
            $id = self::idOf($file, 'taxonomy');
            $c->taxonomies[$id] = Taxonomy::fromArray($id, Fs::readJson($file), "taxonomies/$id.json");
        }
        foreach (glob("$siteDir/collections/*.json") ?: [] as $file) {
            $id = self::idOf($file, 'collection');
            $col = Collection::fromArray($id, Fs::readJson($file), "collections/$id.json");
            foreach ($col->taxonomies as $t) {
                if (!isset($c->taxonomies[$t])) {
                    throw new LouException("collections/$id.json uses the taxonomy '$t', but taxonomies/$t.json doesn't exist");
                }
            }
            $c->collections[$id] = $col;
        }
        foreach (glob("$siteDir/fields/*.json") ?: [] as $file) {
            $template = basename($file, '.json');
            if (!preg_match(self::TEMPLATE_RE, $template)) {
                throw new LouException("fields/$template.json: invalid template name (lowercase letters, digits, - and _)");
            }
            $c->pageFields[$template] = self::pageSchema(Fs::readJson($file), "fields/$template.json");
        }
        foreach ($c->taxonomies as $tax) {
            $c->loadTerms($tax);
        }
        foreach ($c->collections as $col) {
            $c->loadEntries($col);
        }
        foreach (glob("$siteDir/content/entries/*", GLOB_ONLYDIR) ?: [] as $dir) {
            if (!isset($c->collections[basename($dir)])) {
                throw new LouException('content/entries/' . basename($dir) . '/ has no collection: add collections/' . basename($dir) . '.json');
            }
        }
        foreach (glob("$siteDir/content/terms/*", GLOB_ONLYDIR) ?: [] as $dir) {
            if (!isset($c->taxonomies[basename($dir)])) {
                throw new LouException('content/terms/' . basename($dir) . '/ has no taxonomy: add taxonomies/' . basename($dir) . '.json');
            }
        }
        return $c;
    }

    private static function idOf(string $file, string $what): string
    {
        $id = basename($file, '.json');
        if (!preg_match(self::ID_RE, $id)) {
            throw new LouException("Invalid $what id '$id' (use lowercase letters, digits and dashes)");
        }
        return $id;
    }

    // ---------------------------------------------------------------- definitions

    /** @return array<string, Collection> */
    public function collections(): array
    {
        return $this->collections;
    }

    public function collection(string $id): ?Collection
    {
        return $this->collections[$id] ?? null;
    }

    /** @return array<string, Taxonomy> */
    public function taxonomies(): array
    {
        return $this->taxonomies;
    }

    public function taxonomy(string $id): ?Taxonomy
    {
        return $this->taxonomies[$id] ?? null;
    }

    /**
     * A page template's field schema: {"fields": {…}, "description"?: "…"}. "translate" means nothing here
     * (every language file of a page holds all of its fields) and is ignored.
     */
    public static function pageSchema(array $d, string $file): Fields
    {
        if ($unknown = array_diff(array_keys($d), self::PAGE_SCHEMA_KEYS)) {
            throw new LouException("$file: unknown key " . implode(', ', $unknown) . ' (known: ' . implode(', ', self::PAGE_SCHEMA_KEYS) . ')');
        }
        if (!isset($d['fields'])) {
            throw new LouException("$file: needs \"fields\", e.g. {\"fields\": {\"hero_title\": \"text\"}}");
        }
        $fields = $d['fields'];
        if (is_array($fields)) {
            foreach ($fields as $k => $def) {
                if (is_array($def)) {
                    unset($fields[$k]['translate']);
                }
            }
        }
        return Fields::parse($fields, $file);
    }

    /** The field schema of a page template, or null when it has none (its fields are then free-form). */
    public function pageFields(string $template): ?Fields
    {
        return $this->pageFields[$template] ?? null;
    }

    /** @return array<string, Fields> template => schema */
    public function allPageFields(): array
    {
        return $this->pageFields;
    }

    /** @return list<string> unknown keys and the like: kept, reported as build warnings */
    public function notes(): array
    {
        return $this->notes;
    }

    // ---------------------------------------------------------------- entries and terms

    /** Site records which collections a page reads (Site::startReads()). */
    public function onRead(\Closure $fn): void
    {
        $this->onRead = $fn;
    }

    /** How lists tell an entry's effective visibility: Site passes one that also looks at the base page. */
    public function useVisibility(\Closure $fn): void
    {
        $this->visibilityOf = $fn;
    }

    /** The entry's effective visibility (Visibility::LIVE, UNLISTED or HIDDEN). */
    public function visibility(Entry $e): string
    {
        return $this->visibilityOf !== null ? ($this->visibilityOf)($e) : Visibility::of($e->data);
    }

    /** @param list<Entry> $list @return list<Entry> only the entries lists show (live; with $unlisted also unlisted ones) */
    private function listable(array $list, bool $unlisted = false): array
    {
        return array_values(array_filter($list, function (Entry $e) use ($unlisted): bool {
            $v = $this->visibility($e);
            return $v === Visibility::LIVE || ($unlisted && $v === Visibility::UNLISTED);
        }));
    }

    /** @return list<Entry> entries of a collection in a language, in the collection's order */
    public function entries(string $collection, string $lang): array
    {
        $this->onRead !== null && ($this->onRead)("collection:$collection|$lang");
        return array_values($this->entries[$collection][$lang] ?? []);
    }

    public function entry(string $collection, string $id, string $lang): ?Entry
    {
        $this->onRead !== null && ($this->onRead)("collection:$collection|$lang");
        return $this->entries[$collection][$lang][$id] ?? null;
    }

    /** Whether an entry exists in any language ("<collection>/<id>"). */
    public function entryExists(string $key): bool
    {
        [$c, $id] = array_pad(explode('/', $key, 2), 2, '');
        foreach ($this->entries[$c] ?? [] as $byId) {
            if (isset($byId[$id])) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, Term> id => term */
    public function terms(string $taxonomy, string $lang): array
    {
        return $this->terms[$taxonomy][$lang] ?? [];
    }

    public function term(string $taxonomy, string $id, string $lang): ?Term
    {
        return $this->terms[$taxonomy][$lang][$id] ?? null;
    }

    /**
     * Entries with a term (or, for nested taxonomies, one of its child terms), from every collection using the taxonomy.
     * Like query(), only listed entries, unless $all (the admin's counts).
     * @return list<Entry>
     */
    public function withTerm(string $taxonomy, string $termId, string $lang, bool $unlisted = false, bool $all = false): array
    {
        $ids = [$termId => true];
        if ($this->taxonomies[$taxonomy]->nested ?? false) {
            $terms = $this->terms($taxonomy, $lang);
            do {
                $before = count($ids);
                foreach ($terms as $t) {
                    if ($t->parent !== null && isset($ids[$t->parent])) {
                        $ids[$t->id] = true;
                    }
                }
            } while (count($ids) > $before);
        }
        $out = [];
        foreach ($this->collections as $col) {
            if (!in_array($taxonomy, $col->taxonomies, true)) {
                continue;
            }
            foreach ($all ? $this->entries($col->id, $lang) : $this->listable($this->entries($col->id, $lang), $unlisted) as $e) {
                if (array_intersect_key(array_flip($e->terms[$taxonomy] ?? []), $ids)) {
                    $out[] = $e;
                }
            }
        }
        return $out;
    }

    /**
     * Entries for a query: collection (or every collection when ''), term ("taxonomy:term"), where (field => value,
     * a list matches any of its values), sort ("-date"; '' keeps the collection's order). Only entries that are live
     * (with $unlisted also unlisted ones): hidden entries are never listed.
     * @param array<string, mixed> $where
     * @return list<Entry>
     */
    public function query(string $collection, string $lang, string $term = '', array $where = [], string $sort = '', bool $unlisted = false): array
    {
        if ($collection !== '' && !isset($this->collections[$collection])) {
            throw new LouException("Unknown collection '$collection'");
        }
        if ($term !== '') {
            [$tax, $tid] = array_pad(explode(':', $term, 2), 2, '');
            if (!isset($this->taxonomies[$tax])) {
                throw new LouException("Unknown taxonomy in '$term' (use \"taxonomy:term\")");
            }
            $list = array_values(array_filter($this->withTerm($tax, $tid, $lang, $unlisted), fn (Entry $e) => $collection === '' || $e->collection === $collection));
        } elseif ($collection === '') {
            $list = [];
            foreach ($this->collections as $c) {
                array_push($list, ...$this->listable($this->entries($c->id, $lang), $unlisted));
            }
        } else {
            $list = $this->listable($this->entries($collection, $lang), $unlisted);
        }
        foreach ($where as $field => $want) {
            $list = array_values(array_filter($list, function (Entry $e) use ($field, $want): bool {
                $have = $e->fields[$field] ?? null;
                $wants = is_array($want) ? $want : [$want];
                foreach (is_array($have) ? $have : [$have] as $h) {
                    if (in_array($h, $wants, true)) {
                        return true;
                    }
                }
                return false;
            }));
        }
        if ($sort !== '') {
            self::sort($list, $sort);
        } elseif ($collection === '' || $term !== '') {
            self::sort($list, '-date');
        }
        return $list;
    }

    /** @param list<Entry> $list */
    public static function sort(array &$list, string $spec): void
    {
        $desc = str_starts_with($spec, '-');
        $key = ltrim($spec, '-');
        $value = static fn (Entry $e): mixed => match ($key) {
            'title' => mb_strtolower($e->title),
            'order' => is_numeric($e->data['order'] ?? null) ? (float) $e->data['order'] : null, // new entries go last
            default => $e->fields[$key] ?? null,
        };
        usort($list, static function (Entry $a, Entry $b) use ($value, $desc): int {
            [$va, $vb] = [$value($a), $value($b)];
            if ($va === null xor $vb === null) {
                return $va === null ? 1 : -1; // entries without the value go last either way
            }
            $c = is_string($va) && is_string($vb) ? strcmp($va, $vb) : ($va <=> $vb);
            if ($desc) {
                $c = -$c;
            }
            return $c !== 0 ? $c : ([mb_strtolower($a->title), $a->id] <=> [mb_strtolower($b->title), $b->id]);
        });
    }

    // ---------------------------------------------------------------- loading

    private function loadTerms(Taxonomy $tax): void
    {
        foreach ($this->languages as $lang) {
            $rel = "content/terms/{$tax->id}/$lang.json";
            $file = "{$this->siteDir}/$rel";
            if (!is_file($file)) {
                continue;
            }
            $raw = Fs::readJson($file);
            if ($raw !== [] && array_is_list($raw)) {
                throw new LouException("$rel must be an object of term id => {\"name\": …}");
            }
            $slugs = [];
            foreach ($raw as $id => $t) {
                $id = (string) $id;
                if (!preg_match(self::ID_RE, $id)) {
                    throw new LouException("$rel: invalid term id '$id' (lowercase letters, digits and dashes)");
                }
                $t = is_string($t) ? ['name' => $t] : $t;
                if (!is_array($t)) {
                    throw new LouException("$rel: term '$id' must be a name or an object with \"name\"");
                }
                $slug = (string) ($t['slug'] ?? $id);
                if (!preg_match(self::ID_RE, $slug)) {
                    throw new LouException("$rel: term '$id' has an invalid slug '$slug'");
                }
                if (isset($slugs[$slug])) {
                    throw new LouException("$rel: terms '{$slugs[$slug]}' and '$id' have the same slug '$slug'");
                }
                $slugs[$slug] = $id;
                $parent = isset($t['parent']) && $t['parent'] !== '' ? (string) $t['parent'] : null;
                if ($parent !== null && !$tax->nested) {
                    throw new LouException("$rel: term '$id' has a parent, but the taxonomy isn't nested (set \"nested\": true in taxonomies/{$tax->id}.json)");
                }
                $fields = is_array($t['fields'] ?? null) ? $t['fields'] : [];
                $this->terms[$tax->id][$lang][$id] = new Term($tax->id, $id, $lang, $slug, (string) ($t['name'] ?? $id),
                    (string) ($t['description'] ?? ''), $parent, $fields);
            }
            foreach ($this->terms[$tax->id][$lang] ?? [] as $term) {
                if ($term->parent !== null && !isset($this->terms[$tax->id][$lang][$term->parent])) {
                    throw new LouException("$rel: term '{$term->id}' has the parent '{$term->parent}', which isn't a term");
                }
                for ($p = $term, $n = 0; $p->parent !== null; $p = $this->terms[$tax->id][$lang][$p->parent]) {
                    if (++$n > 20) {
                        throw new LouException("$rel: the parents of term '{$term->id}' go round in a circle");
                    }
                }
            }
        }
    }

    private function loadEntries(Collection $col): void
    {
        foreach (glob("{$this->siteDir}/content/entries/{$col->id}/*", GLOB_ONLYDIR) ?: [] as $dir) {
            $id = basename($dir);
            $rel = "content/entries/{$col->id}/$id";
            if (!preg_match(self::ID_RE, $id)) {
                throw new LouException("$rel: invalid entry id '$id' (lowercase letters, digits and dashes)");
            }
            $shared = is_file("$dir/shared.json") ? Fs::readJson("$dir/shared.json") : [];
            if ($unknown = array_diff(array_keys($shared), self::SHARED_KEYS)) {
                throw new LouException("$rel/shared.json: unknown key " . implode(', ', $unknown) . ' (it holds ' . implode(', ', self::SHARED_KEYS) . ')');
            }
            foreach ($this->languages as $lang) {
                $file = "$dir/$lang.json";
                if (!is_file($file)) {
                    continue;
                }
                $this->entries[$col->id][$lang][$id] = $this->makeEntry($col, $id, $lang, Fs::readJson($file), $shared, "$rel/$lang.json");
            }
        }
        foreach ($this->entries[$col->id] ?? [] as $lang => $byId) {
            $list = array_values($byId);
            self::sort($list, $col->sort);
            $this->entries[$col->id][$lang] = array_column(array_map(fn (Entry $e) => [$e->id, $e], $list), 1, 0);
        }
    }

    private function makeEntry(Collection $col, string $id, string $lang, array $d, array $shared, string $rel): Entry
    {
        if ($unknown = array_diff(array_keys($d), self::ENTRY_KEYS)) {
            $this->notes[] = "$rel: unknown key " . implode(', ', $unknown) . ' (fields go under "fields")';
        }
        $slug = (string) ($d['slug'] ?? $id);
        if (!preg_match(self::ID_RE, $slug)) {
            throw new LouException("Invalid slug '$slug' in $rel (lowercase ASCII letters, digits and dashes)");
        }
        foreach (['fields', 'terms'] as $k) {
            foreach ([$d[$k] ?? [], $shared[$k] ?? []] as $v) {
                if (!is_array($v) || ($v !== [] && array_is_list($v))) {
                    throw new LouException("$rel: \"$k\" must be an object");
                }
            }
        }
        $fields = array_replace($d['fields'] ?? [], $shared['fields'] ?? []);
        $terms = [];
        foreach (($d['terms'] ?? null) ?: ($shared['terms'] ?? []) as $tax => $ids) {
            $tax = (string) $tax;
            if (!in_array($tax, $col->taxonomies, true)) {
                throw new LouException("$rel: the collection '{$col->id}' doesn't use the taxonomy '$tax' (add it to \"taxonomies\" in collections/{$col->id}.json)");
            }
            $ids = is_string($ids) ? [$ids] : $ids;
            if (!is_array($ids) || !array_is_list($ids)) {
                throw new LouException("$rel: terms of '$tax' must be a list of term ids");
            }
            foreach ($ids as $tid) {
                if (!isset($this->terms[$tax][$lang][(string) $tid])) {
                    throw new LouException("$rel: '$tid' isn't a term of '$tax' in $lang (add it to content/terms/$tax/$lang.json)");
                }
            }
            $terms[$tax] = array_values(array_unique(array_map('strval', $ids)));
        }
        $data = array_replace($d, ['fields' => $fields, 'terms' => $terms]);
        if (isset($shared['order'])) {
            $data['order'] = $shared['order'];
        }
        if (isset($shared['visibility'])) {
            Visibility::of($shared, preg_replace('#/[^/]+$#', '/shared.json', $rel) ?? $rel);
            $data['visibility'] = $shared['visibility'];
        }
        Visibility::of($data, $rel);
        $title = (string) ($d['title'] ?? $id);
        return new Entry($col->id, $id, $lang, $slug, $title, (string) ($d['description'] ?? ''), $fields, $terms, $data);
    }

    /**
     * Checks every entry's and term's fields against the schemas once the pages are known (links to pages).
     * @param callable(string): bool $pageExists
     * @return array{problems: list<string>, notes: list<string>}
     */
    public function check(callable $pageExists): array
    {
        $exists = fn (string $kind, string $id): bool => $kind === 'page' ? $pageExists($id) : $this->entryExists($id);
        $problems = [];
        $notes = $this->notes;
        foreach ($this->entries as $c => $byLang) {
            foreach ($byLang as $lang => $byId) {
                foreach ($byId as $e) {
                    $r = $this->collections[$c]->fields->check($e->fields, "content/entries/$c/{$e->id} ($lang)", $exists);
                    array_push($problems, ...$r['problems']);
                    array_push($notes, ...$r['notes']);
                }
            }
        }
        foreach ($this->terms as $t => $byLang) {
            foreach ($byLang as $lang => $byId) {
                foreach ($byId as $term) {
                    $r = $this->taxonomies[$t]->fields->check($term->fields, "content/terms/$t/$lang.json, term '{$term->id}'", $exists);
                    array_push($problems, ...$r['problems']);
                    array_push($notes, ...$r['notes']);
                }
            }
        }
        foreach ($this->collections as $col) {
            if ($col->base !== null && !$pageExists($col->base)) {
                $problems[] = "collections/{$col->id}.json: the base page '{$col->base}' doesn't exist";
            }
        }
        foreach ($this->taxonomies as $tax) {
            if ($tax->base !== null && !$pageExists($tax->base)) {
                $problems[] = "taxonomies/{$tax->id}.json: the base page '{$tax->base}' doesn't exist";
            }
        }
        return ['problems' => $problems, 'notes' => array_values(array_unique($notes))];
    }
}
