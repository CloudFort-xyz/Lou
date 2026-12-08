<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\EntryForm;
use Lou\Admin\FileUpload;
use Lou\Admin\MediaLibrary;
use Lou\Admin\Previews;
use Lou\Admin\Users;
use Lou\Bridge\EntryTools;
use Lou\Content\Collection;
use Lou\Content\Collections;
use Lou\Content\ContentStore;
use Lou\Content\Fields;
use Lou\Content\Page;
use Lou\Content\Site;
use Lou\Content\Taxonomy;
use Lou\Content\Visibility;
use Lou\Content\Workspace;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Support\Fs;

/**
 * Collections (SPEC 4.1, 8): entry lists, the entry form, list order, page fields and terms.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait CollectionRoutes
{
    /** Stores the video or download of a video / file field in the draft (EntryForm's $uploadFile). */
    private function fileUploader(): \Closure
    {
        return function (array $file, string $kind, ?array $accept): ?array {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                return null;
            }
            if ($file['error'] !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            return (new FileUpload())->process((string) $file['tmp_name'], (string) $file['name'], $this->draftDir(), $kind, null, $accept);
        };
    }

    private function collectionParam(Collections $c): Collection
    {
        $id = (string) ($this->req->query['collection'] ?? $this->req->post['collection'] ?? '');
        return $c->collection($id) ?? throw new LouException($this->tr('There is no collection “{name}”.', ['name' => $id]));
    }

    /** Where an entry stands: in my draft, waiting for review, or live (and whether it is new). */
    private function entryStates(): array
    {
        $d = $this->draft();
        $s = Workspace::staging($this->app);
        $dirs = static function (array $files): array {
            $out = [];
            foreach ($files as $f) {
                if (preg_match('#^content/entries/([^/]+/[^/]+)/#', $f, $m)) {
                    $out[$m[1]] = true;
                }
            }
            return $out;
        };
        return ['draft' => $d->exists() ? $dirs($d->changedFiles()) : [], 'staging' => $s->exists() ? $dirs($s->changedFiles()) : []];
    }

    private function rGetEntries(): Response
    {
        $this->draft()->rebase();
        $app = $this->draft()->app();
        $c = $this->collectionsInDraft();
        $col = $this->collectionParam($c);
        $langs = $app->config['languages'];
        $lang = $this->editLangFor($langs);
        $term = (string) ($this->req->query['term'] ?? '');
        $q = mb_strtolower(trim((string) ($this->req->query['q'] ?? '')));
        $ids = [];
        foreach ([$lang, ...$langs] as $l) {
            foreach ($c->entries($col->id, $l) as $e) {
                $ids[$e->id] ??= true;
            }
        }
        try {
            $site = Site::load($app);
        } catch (LouException $ex) {
            $site = null;
            $siteError = $this->trError($ex);
        }
        $states = $this->entryStates();
        $sortField = ltrim($col->sort, '-');
        $tab = (string) ($this->req->query['tab'] ?? '');
        $tab = in_array($tab, Visibility::ALL, true) ? $tab : '';
        $counts = array_fill_keys(Visibility::ALL, 0);
        $rows = [];
        foreach (array_keys($ids) as $id) {
            $id = (string) $id; // PHP turns digit-only keys ("10") into ints
            $tr = [];
            foreach ($langs as $l) {
                if (($e = $c->entry($col->id, $id, $l)) !== null) {
                    $tr[$l] = $e;
                }
            }
            $main = $tr[$lang] ?? reset($tr);
            if ($term !== '' && !in_array(explode(':', $term, 2)[1] ?? '', $main->terms[explode(':', $term, 2)[0]] ?? [], true)) {
                continue;
            }
            if ($q !== '' && !str_contains(mb_strtolower(implode(' ', array_map(fn ($e) => $e->title, $tr)) . ' ' . $id), $q)) {
                continue;
            }
            $key = "{$col->id}/$id";
            // its own setting (shared.json or the language file) and what applies (a hidden base page hides its entries)
            $own = Visibility::of($main->data);
            $vis = $site?->page($key, $main->lang)?->visibility ?? ($site !== null ? $site->collections()->visibility($main) : $own);
            $counts[$vis]++;
            if ($tab !== '' && $vis !== $tab) {
                continue;
            }
            $rows[] = ['id' => $id, 'main' => $main, 'translations' => $tr, 'visibility' => $vis, 'own' => $own,
                'sort' => in_array($sortField, ['title', 'order'], true) ? null : ($main->fields[$sortField] ?? null),
                'state' => isset($states['draft'][$key]) ? 'draft' : (isset($states['staging'][$key]) ? 'staging' : 'live'),
                'new' => !is_dir($this->app->siteDir . "/content/entries/$key"),
                'url' => $site?->entryPage($main) !== null ? $site->path($key, $main->lang) : null];
        }
        // the manual order, where something shows it: the collection sorts by order, or a list page does
        $manual = ltrim($col->sort, '-') === 'order';
        foreach ($site?->allPages() ?? [] as $p) {
            $spec = $p->kind === Page::KIND_PAGE ? $site->listSpec($p) : null;
            $manual = $manual || ($spec !== null && $spec['collection'] === $col->id && $spec['sort'] === 'order');
        }
        $reorder = null;
        if ($manual && $term === '' && $q === '') {
            $list = $c->entries($col->id, $lang);
            Collections::sort($list, 'order');
            $reorder = ['collection' => $col->id, 'entries' => array_column(array_map(fn ($e) => ['id' => $e->id, 'title' => $e->title], $list), 'title', 'id')];
        }
        $perPage = 50;
        $page = max(1, (int) ($this->req->query['p'] ?? 1));
        $terms = [];
        foreach ($col->taxonomies as $t) {
            $terms[$t] = ['label' => Collection::in($c->taxonomy($t)->label, $this->i18n()->lang), 'terms' => $c->terms($t, $lang)];
        }
        return $this->page(Collection::in($col->label, $this->i18n()->lang), 'entries', [
            'collection' => $col, 'label' => Collection::in($col->label, $this->i18n()->lang), 'singular' => Collection::in($col->singular, $this->i18n()->lang),
            'rows' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'total' => count($rows), 'pageNo' => $page, 'pages' => max(1, (int) ceil(count($rows) / $perPage)),
            'languages' => $langs, 'lang' => $lang, 'term' => $term, 'q' => (string) ($this->req->query['q'] ?? ''), 'terms' => $terms,
            'sortField' => in_array($sortField, ['title', 'order'], true) ? null : $sortField,
            'sortLabel' => isset($col->fields->defs[$sortField]) ? Fields::label($col->fields->defs[$sortField], $sortField, $this->i18n()->lang) : '',
            'siteError' => $siteError ?? null, 'uiLang' => $this->i18n()->lang, 'reorder' => $reorder,
            'tab' => $tab, 'counts' => $counts, 'presence' => $this->presenceMarkers(),
        ]);
    }

    /** The content language for a screen: ?lang=, else the person's editor language, else the default. */
    private function editLangFor(array $langs): string
    {
        $lang = (string) ($this->req->query['lang'] ?? '');
        if (in_array($lang, $langs, true)) {
            return $lang;
        }
        $pref = $this->prefs()->editLang;
        return in_array($pref, $langs, true) ? $pref : (string) $this->app->config['default_language'];
    }

    private function rGetEntry(): Response
    {
        $this->draft()->rebase();
        $app = $this->draft()->app();
        $c = $this->collectionsInDraft();
        $col = $this->collectionParam($c);
        $langs = $app->config['languages'];
        $lang = $this->editLangFor($langs);
        $id = (string) ($this->req->query['id'] ?? '');
        $data = null;
        $shared = [];
        if ($id !== '') {
            $dir = $app->siteDir . "/content/entries/{$col->id}/" . (preg_match(Collections::ID_RE, $id) ? $id : '-');
            if (!is_dir($dir)) {
                throw new LouException($this->tr('There is no entry “{id}” in this collection.', ['id' => $id]));
            }
            $data = is_file("$dir/$lang.json") ? Fs::readJson("$dir/$lang.json") : null;
            $shared = is_file("$dir/shared.json") ? Fs::readJson("$dir/shared.json") : [];
            $existing = array_values(array_filter($langs, fn ($l) => is_file("$dir/$l.json")));
            // a missing language starts as a copy of the default language (or the first there is), to translate
            if ($data === null && $existing !== []) {
                $from = in_array($app->config['default_language'], $existing, true) ? $app->config['default_language'] : $existing[0];
                $data = Fs::readJson("$dir/$from.json");
                unset($data['slug']);
                $copiedFrom = $from;
            }
        }
        $fields = $data['fields'] ?? [];
        try {
            $site = Site::load($app);
        } catch (LouException) {
            $site = null;
        }
        $pages = [];
        foreach ($site?->allPages() ?? [] as $p) {
            if ($p->kind === Page::KIND_PAGE && $p->lang === $lang && !$p->isSpecial()) {
                $pages[$p->id] = $p->title;
            }
        }
        $linked = [];
        foreach ($col->fields->defs as $def) {
            $this->linkedCollections($def, $c, $lang, $linked);
        }
        $terms = [];
        foreach ($col->taxonomies as $t) {
            $tax = $c->taxonomy($t);
            $terms[$t] = ['label' => Collection::in($tax->label, $this->i18n()->lang), 'terms' => $c->terms($t, $lang), 'nested' => $tax->nested];
        }
        $label = Collection::in($col->singular, $this->i18n()->lang);
        return $this->page($id === '' ? $this->tr('New: {type}', ['type' => $label]) : $this->tr('Edit: {title}', ['title' => (string) ($data['title'] ?? $id)]), 'entry', [
            'collection' => $col, 'collectionLabel' => Collection::in($col->label, $this->i18n()->lang), 'singular' => $label,
            'id' => $id, 'lang' => $lang, 'languages' => $langs, 'data' => $data ?? [], 'fields' => $fields, 'shared' => $shared,
            'copiedFrom' => $copiedFrom ?? null, 'existing' => $existing ?? [], 'pages' => $pages, 'linked' => $linked, 'terms' => $terms,
            'canSlug' => $this->canSlug($id === '' ? '' : "{$col->id}/$id"), 'uiLang' => $this->i18n()->lang,
            'url' => $id !== '' && $site?->page("{$col->id}/$id", $lang) !== null ? $site->path("{$col->id}/$id", $lang) : null,
            'assets' => Previews::urlPrefix($this->app, (new Previews($this->app))->editor($this->owner())),
            'history' => $id !== '' ? $this->historyState("{$col->id}/$id") : null,
            'ownVisibility' => (string) ($shared['visibility'] ?? ($data ?? [])['visibility'] ?? Visibility::LIVE),
            'visibility' => $id !== '' ? ($site?->page("{$col->id}/$id", $lang)?->visibility
                ?? (string) ($shared['visibility'] ?? ($data ?? [])['visibility'] ?? Visibility::LIVE)) : Visibility::LIVE,
            'presence' => $id !== '' ? $this->presence("{$col->id}/$id", $lang) : null,
        ]);
    }

    /** Saves the manual order of a collection's entries (the reorder list on the entry list and in the editor). */
    private function rPostEntryOrder(): Response
    {
        $col = $this->collectionParam($this->collectionsInDraft());
        $ids = is_array($this->req->post['ids'] ?? null) ? array_values(array_map('strval', $this->req->post['ids'])) : [];
        $page = $this->req->input('page');
        $this->inDraft(fn () => (new EntryTools($this->draft()))->reorder(['collection' => $col->id, 'ids' => $ids]),
            $page !== '' ? [$page, $this->req->input('lang') ?: (string) $this->app->config['default_language'], 'Order of the list'] : null);
        $this->db->audit('editor', 'entry-order', $col->id, $this->user());
        $this->rebuildDraftPreviews();
        $back = $page !== '' ? ['r' => 'edit', 'page' => $page, 'lang' => $this->req->input('lang')] : ['r' => 'entries', 'collection' => $col->id];
        return $this->doneAt(http_build_query($back, '', '&', PHP_QUERY_RFC3986), $this->tr('The new order is saved in your draft.'));
    }

    /** The order setting of a page that lists entries (page editor → List). */
    private function rPostListSort(): Response
    {
        [$id, $lang] = $this->pageParams();
        $site = Site::load($this->draft()->app());
        $page = $site->page($id, $lang);
        $spec = $page !== null ? $site->listSpec($page) : null;
        if ($page === null || $page->kind !== Page::KIND_PAGE || $spec === null || $spec['collection'] === '') {
            throw new LouException($this->tr('This page lists no entries'));
        }
        $sort = $this->req->input('sort');
        $col = $site->collections()->collection($spec['collection']);
        if ($col === null || !array_key_exists($sort, self::sortChoices($col))) {
            throw new LouException($this->tr('Invalid sort order'));
        }
        $this->inDraft(fn (ContentStore $c) => $c->setListSort($id, $sort), [$id, $lang, 'Order of the list']);
        $this->db->audit('editor', 'list-sort', "$id $sort", $this->user());
        return $this->doneAt(http_build_query(['r' => 'edit', 'page' => $id, 'lang' => $lang], '', '&', PHP_QUERY_RFC3986),
            $this->tr('Saved to your draft. It goes live once it is published on the Review page.'));
    }

    /** The page fields form: a form built from fields/<template>.json for a page with that template. */
    private function rGetPageFields(): Response
    {
        $this->draft()->rebase();
        [$site, $page, $schema] = $this->schemaPage((string) ($this->req->query['page'] ?? ''), (string) ($this->req->query['lang'] ?? ''));
        $c = $site->collections();
        $pages = [];
        foreach ($site->allPages() as $p) {
            if ($p->kind === Page::KIND_PAGE && $p->lang === $page->lang && !$p->isSpecial()) {
                $pages[$p->id] = $p->title;
            }
        }
        $linked = [];
        foreach ($schema->defs as $def) {
            $this->linkedCollections($def, $c, $page->lang, $linked);
        }
        $data = (new ContentStore($this->draft()->app()))->read($page->id, $page->lang);
        return $this->page($this->tr('Fields: {title}', ['title' => $page->title]), 'page-fields', [
            'pageId' => $page->id, 'pageTitle' => $page->title, 'lang' => $page->lang, 'languages' => array_keys($site->translations($page->id)),
            'schema' => $schema, 'fields' => is_array($data['fields'] ?? null) ? $data['fields'] : [], 'pages' => $pages, 'linked' => $linked,
            'uiLang' => $this->i18n()->lang, 'template' => $page->template, 'presence' => $this->presence($page->id, $page->lang),
            'assets' => Previews::urlPrefix($this->app, (new Previews($this->app))->editor($this->owner())),
        ]);
    }

    private function rPostPageFields(): Response
    {
        [, $page, $schema] = $this->schemaPage($this->req->input('page'), $this->req->input('lang'));
        $form = new EntryForm($this->req->files, function (array $file, ?array $crop = null): ?array {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                return null;
            }
            if ($file['error'] !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            return $this->images()
                ->process((string) $file['tmp_name'], (string) $file['name'], $this->draftDir(), null, $crop);
        }, $this->fileUploader(), $this->mediaPicker());
        $values = $form->values($schema->defs, is_array($this->req->post['f'] ?? null) ? $this->req->post['f'] : []);
        $this->inDraft(fn (ContentStore $cs) => $cs->setFields($page->id, $page->lang, $values, $schema), [$page->id, $page->lang, 'Page fields']);
        $this->db->audit('editor', 'page-fields', "{$page->id}/{$page->lang}", $this->user());
        $this->rebuildDraftPreviews();
        return $this->doneAt(http_build_query(['r' => 'page-fields', 'page' => $page->id, 'lang' => $page->lang], '', '&', PHP_QUERY_RFC3986),
            $this->tr('Saved to your draft. It goes live once it is published on the Review page.'));
    }

    /**
     * A page of the person's draft whose template has a field schema.
     * @return array{0: Site, 1: Page, 2: Fields}
     */
    private function schemaPage(string $id, string $lang): array
    {
        $site = Site::load($this->draft()->app());
        $page = $site->page($id, $lang);
        if ($page === null || $page->kind !== Page::KIND_PAGE) {
            throw new LouException($this->tr('Invalid page or language'));
        }
        $schema = $site->collections()->pageFields($page->template)
            ?? throw new LouException($this->tr('This page has no field list. Its fields are changed on the page itself.'));
        return [$site, $page, $schema];
    }

    /** Entries of the collections that entry fields link to (for their pickers), by collection id. */
    private function linkedCollections(array $def, Collections $c, string $lang, array &$out): void
    {
        if ($def['type'] === 'entry' && !isset($out[$def['collection']])) {
            $out[$def['collection']] = [];
            foreach ($c->entries($def['collection'], $lang) as $e) {
                $out[$def['collection']][$e->id] = $e->title;
            }
        }
        foreach ($def['fields'] ?? [] as $sub) {
            $this->linkedCollections($sub, $c, $lang, $out);
        }
    }

    private function rPostEntry(): Response
    {
        $c = $this->collectionsInDraft();
        $col = $this->collectionParam($c);
        $lang = $this->req->input('lang');
        if (!in_array($lang, $this->app->config['languages'], true)) {
            throw new LouException($this->tr('Invalid page or language'));
        }
        $id = $this->req->input('id');
        $form = new EntryForm($this->req->files, function (array $file, ?array $crop = null): ?array {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                return null;
            }
            if ($file['error'] !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            return $this->images()
                ->process((string) $file['tmp_name'], (string) $file['name'], $this->draftDir(), null, $crop);
        }, $this->fileUploader(), $this->mediaPicker());
        $posted = is_array($this->req->post['f'] ?? null) ? $this->req->post['f'] : [];
        $sharedNames = array_flip($col->fields->sharedNames());
        $own = $form->values(array_diff_key($col->fields->defs, $sharedNames), $posted);
        $sharedValues = $form->values(array_intersect_key($col->fields->defs, $sharedNames), $posted);
        $language = ['title' => $this->req->input('title'), 'fields' => $own];
        foreach (['description', 'seo_title'] as $k) {
            $language[$k] = trim($this->req->input($k)) === '' ? null : trim($this->req->input($k));
        }
        $language['noindex'] = $this->req->input('noindex') === '1' ? true : null;
        if ($this->canSlug($id === '' ? '' : "{$col->id}/$id") && trim($this->req->input('slug')) !== '') {
            $language['slug'] = trim($this->req->input('slug'));
        }
        $shared = ['fields' => $sharedValues];
        if ($col->taxonomies !== []) {
            $terms = [];
            foreach ($col->taxonomies as $t) {
                $picked = $this->req->post['terms'][$t] ?? [];
                $terms[$t] = is_array($picked) ? array_values(array_filter(array_map('strval', $picked))) : [];
            }
            $shared['terms'] = $terms;
        }
        if (array_key_exists('order', $this->req->post)) {
            $shared['order'] = trim($this->req->input('order')) === '' ? null : (int) $this->req->input('order');
        }
        $args = ['collection' => $col->id, 'languages' => [$lang => $language], 'shared' => $shared] + ($id !== '' ? ['id' => $id] : []);
        $result = null;
        $this->inDraft(function () use ($args, &$result): void {
            $result = (new EntryTools($this->draft()))->save($args);
        }, $id !== '' ? ["{$col->id}/$id", $lang, 'Entry form'] : null);
        $this->db->audit('editor', 'entry', "{$col->id}/{$result['id']}/$lang", $this->user());
        $this->rebuildDraftPreviews();
        return $this->doneAt(http_build_query(['r' => 'entry', 'collection' => $col->id, 'id' => $result['id'], 'lang' => $lang], '', '&', PHP_QUERY_RFC3986),
            $result['created'] ? $this->tr('Created in your draft. It goes live once it is published on the Review page.')
                : $this->tr('Saved to your draft. It goes live once it is published on the Review page.'));
    }

    private function rPostEntryDelete(): Response
    {
        $col = $this->collectionParam($this->collectionsInDraft());
        $id = $this->req->input('id');
        $this->inDraft(fn () => (new EntryTools($this->draft()))->delete(['collection' => $col->id, 'id' => $id]));
        $this->db->audit('editor', 'entry-delete', "{$col->id}/$id", $this->user());
        $this->rebuildDraftPreviews();
        return $this->doneAt('r=entries&collection=' . rawurlencode($col->id),
            $this->tr('Deleted in your draft. It disappears from the site when your changes are published.'));
    }

    /** Copies an entry in every language, with "(2)" added to the titles and "-2" to the slugs, and opens the copy. */
    private function rPostEntryDuplicate(): Response
    {
        $col = $this->collectionParam($this->collectionsInDraft());
        $id = $this->req->input('id');
        $new = null;
        $this->inDraft(function () use ($col, $id, &$new): void {
            $tools = new EntryTools($this->draft());
            $src = $tools->get(['collection' => $col->id, 'id' => $id]);
            $root = $this->draft()->app()->siteDir . "/content/entries/{$col->id}";
            $base = preg_replace('/-\d+$/', '', $id) ?? $id;
            for ($n = 2; is_dir("$root/$base-$n"); $n++) {
            }
            $languages = [];
            foreach ($src['languages'] as $l => $d) {
                $d['title'] = trim((string) ($d['title'] ?? '')) . " ($n)";
                $d['slug'] = (preg_replace('/-\d+$/', '', (string) ($d['slug'] ?? $base)) ?? $base) . "-$n";
                unset($d['visibility']);
                $languages[$l] = $d;
            }
            // a copy starts hidden, so it can't go live half-changed with someone else's publish
            $shared = ['visibility' => Visibility::HIDDEN] + (is_array($src['shared'] ?? null) ? $src['shared'] : []);
            $new = $tools->save(['collection' => $col->id, 'id' => "$base-$n", 'languages' => $languages, 'shared' => $shared])['id'];
        });
        $this->db->audit('editor', 'entry-duplicate', "{$col->id}/$id → $new", $this->user());
        $this->rebuildDraftPreviews();
        return $this->doneAt('r=entry&collection=' . rawurlencode($col->id) . '&id=' . rawurlencode((string) $new),
            $this->tr('Copied in your draft. The copy is hidden: change it, then choose “Show on the site” and publish it on the Review page.'));
    }

    private function taxonomyParam(Collections $c): Taxonomy
    {
        $id = (string) ($this->req->query['taxonomy'] ?? $this->req->post['taxonomy'] ?? '');
        return $c->taxonomy($id) ?? throw new LouException($this->tr('There is no taxonomy “{name}”.', ['name' => $id]));
    }

    /** Whether this person may add and rename terms (editors and admins; contributors when the taxonomy allows it). */
    private function canEditTerms(Taxonomy $tax): bool
    {
        return Users::atLeast($this->role(), 'editor') || $tax->editorsAddTerms;
    }

    private function rGetTerms(): Response
    {
        $this->draft()->rebase();
        $app = $this->draft()->app();
        $c = $this->collectionsInDraft();
        $tax = $this->taxonomyParam($c);
        $langs = $app->config['languages'];
        $ids = [];
        foreach ($langs as $l) {
            foreach ($c->terms($tax->id, $l) as $t) {
                $ids[$t->id] ??= true;
            }
        }
        $rows = [];
        foreach (array_keys($ids) as $id) {
            $id = (string) $id; // PHP turns digit-only keys ("10") into ints
            $row = ['id' => $id, 'names' => [], 'slugs' => [], 'parent' => null, 'count' => 0];
            foreach ($langs as $l) {
                if (($t = $c->term($tax->id, $id, $l)) !== null) {
                    $row['names'][$l] = $t->name;
                    $row['slugs'][$l] = $t->slug;
                    $row['parent'] ??= $t->parent;
                    $row['count'] = max($row['count'], count($c->withTerm($tax->id, $id, $l, all: true)));
                }
            }
            $rows[] = $row;
        }
        $used = [];
        foreach ($c->collections() as $col) {
            if (in_array($tax->id, $col->taxonomies, true)) {
                $used[$col->id] = Collection::in($col->label, $this->i18n()->lang);
            }
        }
        return $this->page(Collection::in($tax->label, $this->i18n()->lang), 'terms', [
            'taxonomy' => $tax, 'label' => Collection::in($tax->label, $this->i18n()->lang), 'rows' => $rows, 'languages' => $langs,
            'canEdit' => $this->canEditTerms($tax), 'canDelete' => Users::atLeast($this->role(), 'editor'), 'usedBy' => $used,
            'back' => (string) ($this->req->query['collection'] ?? array_key_first($used) ?? ''),
        ]);
    }

    private function rPostTerms(): Response
    {
        $c = $this->collectionsInDraft();
        $tax = $this->taxonomyParam($c);
        if (!$this->canEditTerms($tax)) {
            throw new LouException($this->tr('Only editors and administrators can change these terms.'));
        }
        $langs = $this->app->config['languages'];
        $terms = [];
        foreach (is_array($this->req->post['t'] ?? null) ? $this->req->post['t'] : [] as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $entry = [];
            foreach ($langs as $l) {
                $name = trim((string) ($row['name'][$l] ?? ''));
                $slug = trim((string) ($row['slug'][$l] ?? ''));
                if ($name !== '') {
                    $entry[$l] = ['name' => $name] + ($slug !== '' ? ['slug' => $slug] : []);
                }
            }
            if ($tax->nested && array_key_exists('parent', $row)) {
                $entry['parent'] = (string) $row['parent'] === '' ? null : (string) $row['parent'];
            }
            if (count(array_intersect_key($entry, array_flip($langs))) > 0) {
                $terms[(string) $id] = $entry;
            }
        }
        // the "add a term" row: its id comes from the first name given
        $add = is_array($this->req->post['add'] ?? null) ? $this->req->post['add'] : [];
        $first = '';
        $entry = [];
        foreach ($langs as $l) {
            $name = trim((string) ($add['name'][$l] ?? ''));
            if ($name !== '') {
                $entry[$l] = ['name' => $name];
                $first = $first !== '' ? $first : $name;
            }
        }
        if ($first !== '') {
            $newId = \Lou\Support\Str::slug($first, 'term');
            for ($base = $newId, $n = 2; isset($terms[$newId]) || $this->termExists($c, $tax, $newId); $n++) {
                $newId = "$base-$n";
            }
            if ($tax->nested && (string) ($add['parent'] ?? '') !== '') {
                $entry['parent'] = (string) $add['parent'];
            }
            $terms[$newId] = $entry;
        }
        $delete = [];
        if (Users::atLeast($this->role(), 'editor')) {
            $delete = array_values(array_map('strval', array_keys(array_filter(is_array($this->req->post['delete'] ?? null) ? $this->req->post['delete'] : []))));
            $terms = array_diff_key($terms, array_flip($delete));
        }
        if ($terms === [] && $delete === []) {
            return $this->doneAt('r=terms&taxonomy=' . rawurlencode($tax->id), $this->tr('Nothing changed.'));
        }
        $this->inDraft(fn () => (new EntryTools($this->draft()))->saveTerms(['taxonomy' => $tax->id, 'terms' => $terms, 'delete' => $delete]));
        $this->db->audit('editor', 'terms', $tax->id, $this->user());
        $this->rebuildDraftPreviews();
        return $this->doneAt('r=terms&taxonomy=' . rawurlencode($tax->id), $this->tr('Saved to your draft. It goes live once it is published on the Review page.'));
    }

    private function termExists(Collections $c, Taxonomy $tax, string $id): bool
    {
        foreach ($this->app->config['languages'] as $l) {
            if ($c->term($tax->id, $id, $l) !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * For the field forms (EntryForm): a file picked from the Media library, checked against the field's kind.
     * @return \Closure(string, string): array
     */
    private function mediaPicker(): \Closure
    {
        return function (string $src, string $kind, ?array $crop = null): array {
            if ($kind === 'image') {
                return $this->mediaImage($src, $crop);
            }
            $item = $this->media()->item($src);
            if ($item === null || !MediaLibrary::isUpload($item['src']) || ($kind === 'video' ? $item['type'] !== 'video' : $item['type'] === 'image')) {
                throw new LouException($kind === 'video' ? $this->tr('Choose a video from Media') : $this->tr('Choose a file from Media'));
            }
            return ['src' => $item['src'], 'size' => $item['size'], 'type' => $item['ext']];
        };
    }
}
