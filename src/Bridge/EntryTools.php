<?php

declare(strict_types=1);

namespace Lou\Bridge;

use Lou\Content\Collection;
use Lou\Content\Collections;
use Lou\Content\Site;
use Lou\Content\Taxonomy;
use Lou\Content\Visibility;
use Lou\Content\Workspace;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\Support\Html;
use Lou\Support\Str;

/**
 * The MCP tools for collections, taxonomies and entries (SPEC 9): one call instead of reading and writing a file per
 * language, with the schema checked. Everything is written to the assistant's draft through Workspace::write, so the
 * same file rules apply as for write_site_file, and nothing goes live before a person publishes it.
 */
final class EntryTools
{
    private const MAX_LIST = 200;

    public function __construct(private readonly Workspace $s)
    {
    }

    private function collections(): Collections
    {
        $app = $this->s->app();
        return Collections::load($app->siteDir, $app->config['languages']);
    }

    /** @return list<string> */
    private function languages(): array
    {
        return $this->s->app()->config['languages'];
    }

    private function collection(string $id): Collection
    {
        return $this->collections()->collection($id)
            ?? throw new LouException("There is no collection '$id'. Known: " . (implode(', ', array_keys($this->collections()->collections())) ?: 'none yet (create one with save_schema)'));
    }

    // ---------------------------------------------------------------- reading

    /** @param array<string, mixed> $args collection, lang?, term?, search?, limit?, offset? */
    public function list(array $args): array
    {
        $col = $this->collection(self::str($args, 'collection'));
        $c = $this->collections();
        $langs = $this->languages();
        $lang = self::opt($args, 'lang') ?? $this->s->app()->config['default_language'];
        if (!in_array($lang, $langs, true)) {
            throw new LouException("Unknown language '$lang' (the site has " . implode(', ', $langs) . ')');
        }
        // every entry, in the collection's order of the chosen language, then those only in other languages
        $ids = [];
        foreach ([$lang, ...$langs] as $l) {
            foreach ($c->entries($col->id, $l) as $e) {
                $ids[$e->id] ??= true;
            }
        }
        $term = self::opt($args, 'term');
        $search = mb_strtolower((string) self::opt($args, 'search'));
        $site = $this->site();
        $rows = [];
        foreach (array_keys($ids) as $id) {
            $id = (string) $id; // PHP turns digit-only keys ("10") into ints
            $row = ['id' => $id, 'titles' => [], 'urls' => []];
            $terms = [];
            foreach ($langs as $l) {
                if (($e = $c->entry($col->id, $id, $l)) === null) {
                    continue;
                }
                $row['titles'][$l] = $e->title;
                $terms = $e->terms;
                $page = $site?->entryPage($e);
                $vis = $page?->visibility ?? $site?->collections()->visibility($e) ?? Visibility::of($e->data);
                if ($vis !== Visibility::LIVE) {
                    $row['visibility'][$l] = $vis;
                }
                if ($page !== null) {
                    $row['urls'][$l] = $site->path($page->id, $l);
                }
                $sortKey = ltrim($col->sort, '-');
                if (!in_array($sortKey, ['title', 'order'], true) && isset($e->fields[$sortKey]) && is_scalar($e->fields[$sortKey])) {
                    $row[$sortKey] = $e->fields[$sortKey];
                }
            }
            $row['terms'] = $terms;
            $row['missing_languages'] = array_values(array_diff($langs, array_keys($row['titles'])));
            if ($term !== null) {
                [$tax, $tid] = array_pad(explode(':', $term, 2), 2, '');
                if (!in_array($tid, $terms[$tax] ?? [], true)) {
                    continue;
                }
            }
            if ($search !== '' && !str_contains(mb_strtolower(implode(' ', $row['titles']) . ' ' . $id), $search)) {
                continue;
            }
            $rows[] = $row;
        }
        $limit = max(1, min(self::MAX_LIST, (int) (self::opt($args, 'limit') ?? 50)));
        $offset = max(0, (int) (self::opt($args, 'offset') ?? 0));
        return ['collection' => $col->id, 'total' => count($rows), 'offset' => $offset, 'entries' => array_slice($rows, $offset, $limit),
            'fields' => $col->fields->defs, 'taxonomies' => $col->taxonomies, 'sort' => $col->sort];
    }

    public function get(array $args): array
    {
        $col = $this->collection(self::str($args, 'collection'));
        $id = self::str($args, 'id');
        $dir = $this->dir($col->id, $id);
        if (!is_dir($this->s->app()->siteDir . "/$dir")) {
            throw new LouException("There is no entry '$id' in '{$col->id}' (list_entries shows the ids)");
        }
        $out = ['collection' => $col->id, 'id' => $id, 'languages' => [], 'shared' => null, 'urls' => []];
        foreach ($this->languages() as $l) {
            if (is_file($f = $this->s->app()->siteDir . "/$dir/$l.json")) {
                $out['languages'][$l] = Fs::readJson($f);
            }
        }
        if (is_file($f = $this->s->app()->siteDir . "/$dir/shared.json")) {
            $out['shared'] = Fs::readJson($f);
        }
        $site = $this->site();
        foreach ($this->languages() as $l) {
            if ($site?->page("{$col->id}/$id", $l) !== null) {
                $out['urls'][$l] = $site->path("{$col->id}/$id", $l);
            }
        }
        $out['files'] = array_map(fn ($f) => "$dir/$f", array_values(array_filter(
            array_map('basename', glob($this->s->app()->siteDir . "/$dir/*.json") ?: []))));
        return $out;
    }

    // ---------------------------------------------------------------- writing

    /**
     * Creates or updates an entry. languages: {"en": {"title": …, "slug"?: …, "description"?: …, "fields"?: {…}}, …};
     * shared: {"fields"?: {…}, "terms"?: {…}, "order"?: n, "visibility"?: …}; terms: {"topic": ["a"]} (a shortcut for
     * shared.terms); visibility: "live", "unlisted" or "hidden" in every language (a shortcut for shared.visibility).
     * Only what is sent changes: other fields and languages stay; a field set to null is removed. Fields marked
     * "translate": false go to shared.json even when sent inside a language. Rich text is sanitised.
     */
    public function save(array $args): array
    {
        $col = $this->collection(self::str($args, 'collection'));
        $languages = self::obj($args, 'languages');
        $sharedIn = self::obj($args, 'shared');
        if (isset($args['terms'])) {
            $sharedIn['terms'] = self::objValue($args['terms'], 'terms');
        }
        if (array_key_exists('visibility', $args)) {
            $sharedIn['visibility'] = $args['visibility'];
        }
        $langs = $this->languages();
        if ($unknown = array_diff(array_keys($languages), $langs)) {
            throw new LouException('Unknown language ' . implode(', ', $unknown) . ' (the site has ' . implode(', ', $langs) . ')');
        }
        if ($unknown = array_diff(array_keys($sharedIn), Collections::SHARED_KEYS)) {
            throw new LouException('shared holds ' . implode(', ', Collections::SHARED_KEYS) . '; unknown: ' . implode(', ', $unknown));
        }
        $id = self::opt($args, 'id');
        $root = $this->s->app()->siteDir;
        $new = $id === null || !is_dir("$root/" . $this->dir($col->id, $id));
        if ($id === null) {
            if ($languages === []) {
                throw new LouException('A new entry needs at least one language with a title, e.g. {"languages": {"en": {"title": "…"}}}');
            }
            $first = $languages[$this->s->app()->config['default_language']] ?? reset($languages);
            $base = Str::slug((string) (($first['slug'] ?? '') ?: ($first['title'] ?? '')), 'entry');
            for ($id = $base, $n = 2; is_dir("$root/" . $this->dir($col->id, $id)); $n++) {
                $id = "$base-$n";
            }
        } elseif (!preg_match(Collections::ID_RE, $id)) {
            throw new LouException("Invalid entry id '$id' (lowercase letters, digits and dashes)");
        }
        $dir = $this->dir($col->id, $id);

        $before = $this->problems();
        $files = [];
        $shared = is_file("$root/$dir/shared.json") ? Fs::readJson("$root/$dir/shared.json") : [];
        foreach ($languages as $lang => $data) {
            if (!is_array($data)) {
                throw new LouException("languages.$lang must be an object such as {\"title\": \"…\", \"fields\": {…}}");
            }
            $file = "$root/$dir/$lang.json";
            $current = is_file($file) ? Fs::readJson($file) : [];
            $fields = self::objValue($data['fields'] ?? [], "languages.$lang.fields");
            foreach ($fields as $name => $v) {
                if ($col->fields->shared((string) $name)) {
                    $sharedIn['fields'][$name] = $v; // the same in every language: kept once
                    unset($fields[$name]);
                }
            }
            if (isset($data['terms'])) {
                $sharedIn['terms'] = self::objValue($data['terms'], "languages.$lang.terms");
                unset($data['terms']);
            }
            unset($data['fields']);
            $merged = array_replace($current, $data);
            $merged['fields'] = self::mergeFields(is_array($current['fields'] ?? null) ? $current['fields'] : [], $col->fields->clean($fields));
            if ($merged['fields'] === []) {
                unset($merged['fields']);
            }
            if (!isset($merged['title']) || trim((string) $merged['title']) === '') {
                throw new LouException("languages.$lang needs a title");
            }
            if (!isset($merged['slug'])) {
                $merged['slug'] = Str::slug((string) $merged['title'], $id);
            }
            $merged = array_filter($merged, fn ($v) => $v !== null);
            // keep the usual key order: slug, title, description, then the rest
            $merged = array_replace(array_intersect_key(['slug' => 0, 'title' => 0, 'description' => 0], $merged), $merged);
            $files["$dir/$lang.json"] = $merged;
        }
        if ($sharedIn !== []) {
            if (isset($sharedIn['fields'])) {
                $shared['fields'] = self::mergeFields(is_array($shared['fields'] ?? null) ? $shared['fields'] : [],
                    $col->fields->clean(self::objValue($sharedIn['fields'], 'shared.fields')));
            }
            if (array_key_exists('terms', $sharedIn)) {
                $terms = array_filter(self::objValue($sharedIn['terms'] ?? [], 'terms'), fn ($v) => $v !== null && $v !== []);
                unset($shared['terms']);
                if ($terms !== []) {
                    $shared['terms'] = array_map(fn ($v) => array_values((array) $v), $terms);
                }
            }
            if (array_key_exists('visibility', $sharedIn)) {
                $v = $sharedIn['visibility'] === null ? Visibility::LIVE : Visibility::parse($sharedIn['visibility'])
                    ?? throw new LouException('visibility must be "live", "unlisted" or "hidden"');
                unset($shared['visibility']);
                if ($v !== Visibility::LIVE) {
                    $shared['visibility'] = $v;
                }
                foreach ($langs as $l) { // one setting for every language: the language files' own ones go
                    $f = "$root/$dir/$l.json";
                    if (isset($files["$dir/$l.json"]['visibility']) || (!isset($files["$dir/$l.json"]) && is_file($f) && isset(Fs::readJson($f)['visibility']))) {
                        $cur = $files["$dir/$l.json"] ?? Fs::readJson($f);
                        unset($cur['visibility']);
                        $files["$dir/$l.json"] = $cur;
                    }
                }
            }
            if (array_key_exists('order', $sharedIn)) {
                unset($shared['order']);
                if ($sharedIn['order'] !== null) {
                    $shared['order'] = $sharedIn['order'];
                }
            }
            $files["$dir/shared.json"] = array_filter($shared, fn ($v) => $v !== []);
        }
        if ($files === []) {
            throw new LouException('Nothing to save: send languages, shared or terms');
        }
        if ($new && !array_filter(array_keys($files), fn ($f) => !str_ends_with($f, '/shared.json'))) {
            throw new LouException('A new entry needs at least one language with a title');
        }
        $this->writeChecked($files, $before, $dir);
        $out = $this->get(['collection' => $col->id, 'id' => $id]);
        $notes = array_values(array_filter($this->site()?->warnings() ?? [], fn ($w) => str_contains($w, "$dir ")));
        return ['ok' => true, 'created' => $new, 'id' => $id, 'urls' => $out['urls'], 'files' => array_keys($files), 'notes' => $notes,
            'next' => 'Call build_preview to see it, then submit_for_review.'];
    }

    public function delete(array $args): string
    {
        $col = $this->collection(self::str($args, 'collection'));
        $id = self::str($args, 'id');
        $dir = $this->dir($col->id, $id);
        $files = glob($this->s->app()->siteDir . "/$dir/*.json") ?: [];
        if ($files === []) {
            throw new LouException("There is no entry '$id' in '{$col->id}'");
        }
        foreach ($files as $f) {
            $this->s->delete("$dir/" . basename($f));
        }
        $where = $col->base !== null ? ' Its addresses will redirect to the collection\'s page once published.' : '';
        return "Deleted the entry '$id' from your draft.$where Entries that link to it must be changed too (build_preview lists them).";
    }

    /**
     * Adds, renames, translates, nests or deletes terms of a taxonomy. terms: {"<id>": {"en": {"name": …, "slug"?: …,
     * "description"?: …}, "hu": {…}, "parent"?: "<id>", "fields"?: {…}}}; delete: ids, also taken off every entry.
     */
    public function saveTerms(array $args): array
    {
        $taxId = self::str($args, 'taxonomy');
        $tax = $this->collections()->taxonomy($taxId)
            ?? throw new LouException("There is no taxonomy '$taxId' (create it with save_schema)");
        $terms = self::obj($args, 'terms');
        $delete = $args['delete'] ?? [];
        $delete = is_string($delete) ? [$delete] : $delete;
        if (!is_array($delete) || ($terms === [] && $delete === [])) {
            throw new LouException('Send terms (an object of term id => names per language) and/or delete (a list of term ids)');
        }
        $root = $this->s->app()->siteDir;
        $langs = $this->languages();
        $before = $this->problems();
        $files = [];
        foreach ($langs as $l) {
            $path = "content/terms/{$tax->id}/$l.json";
            $data = is_file("$root/$path") ? Fs::readJson("$root/$path") : [];
            $changed = false;
            foreach ($terms as $id => $t) {
                $id = (string) $id;
                if (!preg_match(Collections::ID_RE, $id)) {
                    throw new LouException("Invalid term id '$id' (lowercase letters, digits and dashes)");
                }
                if (!is_array($t)) {
                    throw new LouException("terms.$id must be an object such as {\"en\": {\"name\": \"…\"}}");
                }
                if ($unknown = array_diff(array_keys($t), [...$langs, 'parent', 'fields'])) {
                    throw new LouException("terms.$id: unknown key " . implode(', ', $unknown) . ' (use language codes, parent and fields)');
                }
                $cur = is_array($data[$id] ?? null) ? $data[$id] : (is_string($data[$id] ?? null) ? ['name' => $data[$id]] : null);
                $mine = $t[$l] ?? null;
                if ($cur === null && $mine === null) {
                    continue; // not in this language
                }
                $cur ??= [];
                if (is_string($mine)) {
                    $mine = ['name' => $mine];
                }
                if (is_array($mine)) {
                    $cur = array_replace($cur, array_intersect_key($mine, array_flip(['name', 'slug', 'description'])));
                    if (isset($cur['name'])) {
                        $cur['name'] = trim(Html::stripTags((string) $cur['name']));
                    }
                }
                if (array_key_exists('parent', $t)) {
                    $cur['parent'] = $t['parent'];
                }
                if (isset($t['fields'])) {
                    $cur['fields'] = self::mergeFields(is_array($cur['fields'] ?? null) ? $cur['fields'] : [], $tax->fields->clean(self::objValue($t['fields'], "terms.$id.fields")));
                }
                if (!isset($cur['name']) || trim((string) $cur['name']) === '') {
                    throw new LouException("terms.$id needs a name in $l");
                }
                if (!isset($cur['slug']) && $id !== Str::slug((string) $cur['name'], $id)) {
                    $cur['slug'] = Str::slug((string) $cur['name'], $id);
                }
                $data[$id] = array_filter($cur, fn ($v) => $v !== null && $v !== []);
                $changed = true;
            }
            foreach ($delete as $id) {
                if (array_key_exists((string) $id, $data)) {
                    unset($data[(string) $id]);
                    $changed = true;
                }
            }
            if ($changed) {
                $files[$path] = $data === [] ? new \stdClass() : $data;
            }
        }
        // deleted terms come off every entry that has them
        if ($delete !== []) {
            foreach (glob("$root/content/entries/*/*/*.json") ?: [] as $f) {
                $d = Fs::readJson($f);
                $had = $d['terms'][$tax->id] ?? null;
                if (is_array($had) && array_intersect($had, $delete)) {
                    $d['terms'][$tax->id] = array_values(array_diff($had, $delete));
                    if ($d['terms'][$tax->id] === []) {
                        unset($d['terms'][$tax->id]);
                    }
                    if ($d['terms'] === []) {
                        unset($d['terms']);
                    }
                    $files[substr($f, strlen($root) + 1)] = $d;
                }
            }
        }
        $this->writeChecked($files, $before, "content/terms/{$tax->id}/");
        return ['ok' => true, 'files' => array_keys($files), 'terms' => array_map(fn ($l) => array_map(fn ($t) => $t->name, $this->collections()->terms($tax->id, $l)),
            array_combine($langs, $langs))];
    }

    /** Creates or changes a collection or taxonomy definition (kind: collection | taxonomy). */
    /**
     * Sets the manual order of a collection's entries: ids in the order they should be shown. Each gets "order"
     * 10, 20, 30… in its shared.json (so later entries can go in between); entries not named keep their number.
     */
    public function reorder(array $args): array
    {
        $col = $this->collections()->collection(self::str($args, 'collection'))
            ?? throw new LouException("There is no collection '" . self::str($args, 'collection') . "'");
        $ids = $args['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || !array_is_list($ids)) {
            throw new LouException('ids must be a list of entry ids, first to last');
        }
        $root = $this->s->app()->siteDir;
        $files = [];
        foreach (array_values(array_unique(array_map('strval', $ids))) as $i => $id) {
            $dir = "content/entries/{$col->id}/$id";
            if (!preg_match(Collections::ID_RE, $id) || !is_dir("$root/$dir")) {
                throw new LouException("There is no entry '$id' in '{$col->id}'");
            }
            $shared = is_file("$root/$dir/shared.json") ? Fs::readJson("$root/$dir/shared.json") : [];
            if (($shared['order'] ?? null) !== ($i + 1) * 10) {
                $files["$dir/shared.json"] = ['order' => ($i + 1) * 10] + $shared;
            }
        }
        if ($files !== []) {
            $this->writeChecked($files, $this->problems(), $col->id);
        }
        return ['ok' => true, 'changed' => count($files), 'next' => ltrim($col->sort, '-') === 'order' ? 'Run build_preview to see the new order.'
            : "Lists show this order where they sort by \"order\" (the collection sorts by \"{$col->sort}\"; a list page can set \"list\": {\"sort\": \"order\"})."];
    }

    public function saveSchema(array $args): array
    {
        $kind = self::str($args, 'kind');
        $id = self::str($args, 'id');
        $def = self::obj($args, 'definition');
        if (!preg_match($kind === 'page_fields' ? Collections::TEMPLATE_RE : Collections::ID_RE, $id)) {
            throw new LouException("Invalid id '$id' (lowercase letters, digits and dashes" . ($kind === 'page_fields' ? ', and _' : '') . ')');
        }
        $path = match ($kind) {
            'collection'  => "collections/$id.json",
            'taxonomy'    => "taxonomies/$id.json",
            'page_fields' => "fields/$id.json",
            default       => throw new LouException("kind is collection, taxonomy or page_fields, not '$kind'"),
        };
        match ($kind) {
            'collection'  => Collection::fromArray($id, $def, $path),
            'taxonomy'    => Taxonomy::fromArray($id, $def, $path),
            'page_fields' => Collections::pageSchema($def, $path),
        };
        $existed = is_file($this->s->app()->siteDir . "/$path");
        $this->s->write($path, self::json($def));
        $problems = $this->problems();
        return ['ok' => true, 'created' => !$existed, 'file' => $path, 'problems' => $problems,
            'next' => match (true) {
                $problems !== [] && $kind === 'page_fields'
                    => "The schema is saved in your draft, but the site does not build until these are fixed (fill in the pages with write_site_file, or change the schema).",
                $problems !== []
                    => 'The definition is saved in your draft, but the site does not build until these are fixed (update the entries with save_entry, or change the definition).',
                $kind === 'page_fields'
                    => "Pages with the template '$id' are now checked against these fields, and editors get a form for them. Run build_preview.",
                default
                    => 'Add a template if the collection has pages (templates/' . ($def['template'] ?? $id) . '.php), then entries with save_entry, then build_preview.',
            }];
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Writes the files, then checks that the site still loads. New problems that concern what was written undo
     * the write, so a bad call leaves the draft as it was.
     * @param array<string, array|\stdClass> $files path => data
     * @param list<string> $before problems before the write
     */
    private function writeChecked(array $files, array $before, string $concerns): void
    {
        $root = $this->s->app()->siteDir;
        $old = [];
        foreach ($files as $path => $data) {
            $old[$path] = is_file("$root/$path") ? (string) file_get_contents("$root/$path") : null;
            $this->s->write($path, self::json($data));
        }
        $new = array_values(array_diff($this->problems(), $before));
        if ($new !== []) {
            foreach ($old as $path => $contents) {
                $contents === null ? $this->s->delete($path) : $this->s->write($path, $contents);
            }
            throw new LouException('Not saved, because the site would not build:', $new);
        }
    }

    /** The site's problems as single lines (empty when it loads). @return list<string> */
    private function problems(): array
    {
        try {
            Site::load($this->s->app());
            return [];
        } catch (LouException $e) {
            return $e->errors !== [] ? $e->errors : [$e->getMessage()];
        }
    }

    private function site(): ?Site
    {
        try {
            return Site::load($this->s->app());
        } catch (LouException) {
            return null;
        }
    }

    private function dir(string $collection, string $id): string
    {
        if (!preg_match(Collections::ID_RE, $id)) {
            throw new LouException("Invalid entry id '$id'");
        }
        return "content/entries/$collection/$id";
    }

    /** Field values: null removes a field, other values replace it (lists and objects as a whole). */
    private static function mergeFields(array $current, array $new): array
    {
        foreach ($new as $k => $v) {
            if ($v === null) {
                unset($current[$k]);
            } else {
                $current[$k] = $v;
            }
        }
        return $current;
    }

    private static function json(array|\stdClass $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    private static function str(array $args, string $k): string
    {
        $v = $args[$k] ?? null;
        if (!is_string($v) || trim($v) === '') {
            throw new LouException("Missing argument '$k'");
        }
        return trim($v);
    }

    private static function opt(array $args, string $k): ?string
    {
        $v = $args[$k] ?? null;
        return is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;
    }

    private static function obj(array $args, string $k): array
    {
        return self::objValue($args[$k] ?? [], $k);
    }

    /** An object argument; a JSON string holding one is accepted too (some clients send that). */
    private static function objValue(mixed $v, string $what): array
    {
        if (is_string($v) && str_starts_with(ltrim($v), '{')) {
            $v = json_decode($v, true);
        }
        if (!is_array($v) || ($v !== [] && array_is_list($v))) {
            throw new LouException("$what must be an object");
        }
        return $v;
    }
}
