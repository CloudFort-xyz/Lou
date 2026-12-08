<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\EditHistory;
use Lou\Admin\Previews;
use Lou\Admin\Users;
use Lou\Content\Collection;
use Lou\Content\Collections;
use Lou\Content\ContentStore;
use Lou\Content\History;
use Lou\Content\Page;
use Lou\Content\Presence;
use Lou\Content\Seo;
use Lou\Content\Site;
use Lou\Content\Visibility;
use Lou\Content\Workspace;
use Lou\Env;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Support\Fs;

/**
 * Dashboard, Pages and the inline editor (saves, images, items, undo/redo, page settings).
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait PageRoutes
{
    private function rGetDashboard(): Response
    {
        (new Previews($this->app))->cleanup(); // also deletes expired share links when nobody is editing
        $site = Site::load($this->app);
        $ids = [];
        foreach ($site->allPages() as $p) {
            if ($p->kind === Page::KIND_PAGE) {
                $ids[$p->id] = true;
            }
        }
        $staging = Workspace::staging($this->app);
        $since = gmdate('Y-m-d', $this->time() - 7 * 86400);
        $live = is_file($this->app->varDir . '/live.json') ? Fs::readJson($this->app->varDir . '/live.json') : null;
        return $this->page($this->tr('Dashboard'), 'dashboard', [
            'site'        => $site,
            'pageCount'   => count($ids),
            'submissions' => (int) $this->db->run('SELECT COUNT(*) FROM submissions')->fetchColumn(),
            'recentCount' => (int) $this->db->run('SELECT COUNT(*) FROM submissions WHERE created_at >= ?', [$since])->fetchColumn(),
            'latest'      => Users::atLeast($this->role(), 'editor')
                ? $this->db->run('SELECT id, form, lang, status, created_at, data, read_at FROM submissions ORDER BY id DESC LIMIT 5')->fetchAll() : [],
            'subscribers' => (int) $this->db->run('SELECT COUNT(*) FROM subscribers')->fetchColumn(),
            'stagingOpen' => $staging->exists(),
            'stagingSubs' => $staging->exists() ? count($staging->meta()['submissions']) : 0,
            'history'     => array_slice((new History($this->app))->all(), 0, 5),
            'live'        => $live,
            // installs from before 0.4 keep the old admin address until an admin gives it a secret one
            'adminUrlHint' => $this->role() === 'admin' && $this->app->adminSlug() === null && !$this->app->adminSlugFromEnv(),
            'envProblem'   => $this->role() === 'admin' && Env::fileProblem($this->app) !== null,
        ]);
    }

    private function rGetPages(): Response
    {
        $this->draft()->rebase();
        $site = Site::load($this->draft()->app());
        $rows = [];
        $ids = [];
        foreach ($site->allPages() as $p) {
            if ($p->kind === Page::KIND_PAGE) {
                $ids[$p->id] = true;
            }
        }
        foreach (array_keys($ids) as $id) {
            $id = (string) $id; // PHP turns digit-only keys ("2025") into ints
            $t = $site->translations($id);
            $rows[] = ['id' => $id, 'translations' => $t, 'missing' => array_values(array_diff($site->languages(), array_keys($t)))];
        }
        $store = new ContentStore($this->draft()->app());
        foreach ($rows as &$row) {
            $row['repeatable'] = $store->isRepeatable($row['id']);
            $main = reset($row['translations']);
            $row['schema'] = $main !== false && $site->collections()->pageFields($main->template) !== null;
        }
        unset($row);
        // entries of collections with pages, grouped by collection (each opens in the editor like a page)
        $collections = [];
        foreach ($site->collections()->collections() as $col) {
            if ($col->base === null) {
                continue;
            }
            $entries = [];
            foreach ($site->allPages() as $p) {
                if ($p->kind === Page::KIND_ENTRY && str_starts_with($p->id, $col->id . '/')) {
                    $entries[$p->id] = $site->translations($p->id);
                }
            }
            $collections[] = ['label' => Collection::in($col->label, $this->i18n()->lang), 'id' => $col->id, 'entries' => $entries];
        }
        return $this->page($this->tr('Pages'), 'pages', ['rows' => $rows, 'site' => $site, 'warnings' => $site->warnings(), 'collections' => $collections,
            'presence' => $this->presenceMarkers()]);
    }

    private function rGetEdit(): Response
    {
        $this->draft()->rebase();
        $site = Site::load($this->draft()->app());
        $lang = (string) ($this->req->query['lang'] ?? $this->editLang($site));
        $id = (string) ($this->req->query['page'] ?? Page::HOME);
        $page = $site->page($id, $lang) ?? throw new LouException($this->tr("Page '{page}' does not exist in '{lang}'", ['page' => $id, 'lang' => $lang]));
        $token = (new Previews($this->app))->editor($this->owner(), true);
        // entries and pages with a field schema also have a form with every field (for fields not shown on the page)
        $base = Page::stripPageNo($page->id);
        $form = match (true) {
            $page->kind === Page::KIND_ENTRY => ['r' => 'entry', 'collection' => explode('/', $base, 2)[0], 'id' => explode('/', $base, 2)[1], 'lang' => $lang],
            $page->kind === Page::KIND_PAGE && $site->collections()->pageFields($page->template) !== null => ['r' => 'page-fields', 'page' => $base, 'lang' => $lang],
            default => null,
        };
        return $this->page($this->tr('Edit: {title}', ['title' => $page->title]), 'edit', [
            'site'    => $site,
            'page'    => $page,
            'formLink' => $form !== null ? $this->self() . '?' . http_build_query($form, '', '&', PHP_QUERY_RFC3986) : null,
            'listPanel' => $this->listPanel($site, $page),
            'preview' => Previews::urlPrefix($this->app, $token) . $site->path($id, $lang),
            'assets'  => Previews::urlPrefix($this->app, $token),
            'seo'     => $this->seoInfo($site, $page),
            'history' => $this->historyState($id),
            'presence' => $this->presence($page->id, $lang),
        ], 200, 'edit-layout');
    }

    /**
     * An open editor or entry form says "still here" every Presence::PING seconds (admin.js), or "left" when it closes.
     * Answers with who else is on the page now, so the notice stays current. See Lou\Content\Presence.
     */
    private function rPostPresence(): Response
    {
        $page = (string) $this->req->input('page');
        $lang = (string) $this->req->input('lang');
        $tab = (string) $this->req->input('tab');
        if (!preg_match('/^[a-f0-9]{16}$/', $tab)) {
            return Response::json(400, ['ok' => false, 'message' => $this->tr('Reload the page')]);
        }
        if ($this->req->input('leave') === '1') {
            (new Presence($this->app, $this->time()))->leave($this->owner(), $tab);
            return Response::json(200, ['ok' => true]);
        }
        if ($page === '' || !preg_match('/^[a-z0-9][a-z0-9\/~:-]*$/', $page) || !preg_match('/^[a-z]{2,3}(?:-[a-z0-9]+)?$/i', $lang)) {
            return Response::json(400, ['ok' => false, 'message' => $this->tr('Unknown page')]);
        }
        return Response::json(200, ['ok' => true] + $this->presence($page, $lang, $tab));
    }

    /**
     * Mark the signed-in person as on this page now, and say who else is on it or has unsubmitted changes there.
     * $tab: the open editor's id from an earlier answer; a new one when the page is opened.
     * @return array{page: string, lang: string, lines: list<string>, ping: int, tab: string}
     */
    private function presence(string $page, string $lang, ?string $tab = null): array
    {
        $tab ??= bin2hex(random_bytes(8));
        $presence = new Presence($this->app, $this->time());
        $presence->here($this->owner(), $page, $lang, $tab);
        return ['page' => Page::stripPageNo($page), 'lang' => $lang, 'lines' => $this->presenceLines($presence->onPage($page, $this->owner()), $lang),
            'ping' => Presence::PING, 'tab' => $tab];
    }

    /**
     * One plain sentence per person (Presence::others() for one page).
     * @return list<string>
     */
    private function presenceLines(array $people, string $lang): array
    {
        $lines = [];
        foreach ($people as $p) {
            $name = $this->who($p['owner']);
            $other = $p['lang'] !== null && $p['lang'] !== '' && $p['lang'] !== $lang ? strtoupper($p['lang']) : null;
            $lines[] = match (true) {
                $p['at'] !== null && $p['changes'] > 0 => $other !== null
                    ? $this->tr('{name} is editing the {lang} version of this page now, and has changes here that aren’t submitted yet.', ['name' => $name, 'lang' => $other])
                    : $this->tr('{name} is editing this page now, and has changes here that aren’t submitted yet.', ['name' => $name]),
                $p['at'] !== null => $other !== null
                    ? $this->tr('{name} is editing the {lang} version of this page now.', ['name' => $name, 'lang' => $other])
                    : $this->tr('{name} is editing this page now.', ['name' => $name]),
                default => $this->tr('{name} has changes on this page that aren’t submitted yet.', ['name' => $name]),
            };
        }
        return $lines;
    }

    /**
     * For the Pages and entry lists: who else works on which page, as a short label and one sentence per person.
     * @return array<string, array{names: string, lines: list<string>}> page id => marker
     */
    private function presenceMarkers(): array
    {
        $out = [];
        foreach ((new Presence($this->app, $this->time()))->others($this->owner()) as $page => $people) {
            $out[(string) $page] = [
                'names' => implode(', ', array_map(fn (array $p): string => $this->who($p['owner']), $people)),
                'lines' => $this->presenceLines($people, ''),
            ];
        }
        return $out;
    }

    /** JSON: page meta for the settings panel (when the editor navigates inside the preview). */
    private function rGetMeta(): Response
    {
        $site = Site::load($this->draft()->app());
        $page = $site->page((string) ($this->req->query['page'] ?? ''), (string) ($this->req->query['lang'] ?? ''))
            ?? throw new LouException($this->tr('Unknown page'));
        return Response::json(200, ['ok' => true, 'page' => $page->id, 'lang' => $page->lang, 'title' => $page->title,
            'description' => $page->description, 'menu_label' => $page->data['menu_label'] ?? '', 'slug' => $page->slug,
            'special' => in_array($page->id, [Page::HOME, Page::NOT_FOUND], true),
            'seo' => $this->seoInfo($site, $page),
            'history' => $this->historyState($page->id),
            'presence' => $this->presence($page->id, $page->lang, preg_match('/^[a-f0-9]{16}$/', (string) ($this->req->query['tab'] ?? '')) ? (string) $this->req->query['tab'] : null)]);
    }

    /**
     * The pages a link in rich text can point to (the link dialog of the text editors), from the user's draft: pages first,
     * then each collection's entries that have pages. A link saves the id ("page:contact"), so it follows slug changes.
     */
    private function rGetLinkPages(): Response
    {
        $lang = (string) ($this->req->query['lang'] ?? '');
        $site = Site::load($this->draft()->app());
        $lang = in_array($lang, $site->languages(), true) ? $lang : $site->defaultLanguage();
        $groups = ['' => []];
        foreach ($site->allPages() as $p) {
            if ($p->lang !== $lang || $p->isSpecial() || $p->pageNo > 1 || $p->kind === Page::KIND_TERM) {
                continue;
            }
            $group = '';
            if ($p->kind === Page::KIND_ENTRY) {
                $col = $site->collections()->collection(explode('/', $p->id, 2)[0]);
                if ($col === null || $col->base === null) {
                    continue;
                }
                $group = Collection::in($col->label, $this->i18n()->lang);
            }
            $groups[$group][] = ['id' => $p->id, 'title' => $p->title !== '' ? $p->title : $p->id, 'path' => $site->path($p->id, $lang)];
        }
        $out = [];
        foreach ($groups as $group => $pages) {
            foreach ($pages as $page) {
                $out[] = $page + ['group' => $group];
            }
        }
        return Response::json(200, ['ok' => true, 'lang' => $lang, 'pages' => $out]);
    }

    /**
     * What the page settings' "Search engines" box shows: the result and share card previews and the technical details.
     * @return array{title: string, seo_title: string, noindex: bool, nosearch: bool, site_search: bool, site_name: string,
     *               pattern: string, url: string, image: string, image_from: string, social: bool, structured: string}
     * site_search: the site's templates have a search box, so "Leave out of the site search" means something.
     */
    private function seoInfo(Site $site, Page $page): array
    {
        $seo = new Seo($site);
        $img = $seo->shareImage($page);
        $doc = $seo->enabled('structured_data') ? $seo->jsonLd($page) : null;
        $types = $doc === null ? [] : (isset($doc['@graph']) ? array_column($doc['@graph'], '@type') : [$doc['@type']]);
        return [
            'title'      => $seo->title($page),
            'seo_title'  => $seo->ownTitle($page),
            'noindex'    => !empty($page->data['noindex']),
            'nosearch'   => ($page->data['search'] ?? true) === false,
            'site_search' => self::siteHasSearch($site->app->siteDir),
            'site_name'  => $seo->siteName($page->lang),
            'pattern'    => (string) $seo->config()['title_pattern'],
            'url'        => rtrim((string) $site->app->config['base_url'], '/') . $site->path($page->id, $page->lang),
            'image'      => $img['src'] ?? '',
            'image_from' => $img['from'] ?? '',
            'social'     => $seo->enabled('social_tags'),
            'structured' => implode(', ', $types),
        ];
    }

    /** Whether any template calls $v->search() or $v->searchResults(). */
    private static function siteHasSearch(string $siteDir): bool
    {
        foreach (is_dir("$siteDir/templates") ? Fs::files("$siteDir/templates") : [] as $rel) {
            if (str_ends_with($rel, '.php') && preg_match('/->search(Results)?\s*\(/', (string) file_get_contents("$siteDir/templates/$rel"))) {
                return true;
            }
        }
        return false;
    }

    private function rPostSave(): Response
    {
        [$id, $lang] = $this->pageParams();
        $field = $this->req->input('field');
        if (str_starts_with($field, 'site:')) {
            // a Site details text marked with $v->editableGlobal(): shared by every page
            $key = substr($field, 5);
            $this->inDraft(fn (ContentStore $c) => $c->setShared('site', $lang, [$key => $this->req->input('value')]),
                [$id, $lang, 'Text on every page']);
            $this->db->audit('editor', 'site-details', "$lang $key", $this->user());
            return $this->afterChange(['field' => $field], $id);
        }
        $this->inDraft(fn (ContentStore $c) => $c->setField($id, $lang, $field, $this->req->input('type') ?: 'text', $this->req->input('value')),
            [$id, $lang, 'Text edit']);
        $this->db->audit('editor', 'save', "$id/$lang $field", $this->user());
        return $this->afterChange(['field' => $field], $id);
    }

    private function rPostImage(): Response
    {
        [$id, $lang] = $this->pageParams();
        $field = $this->req->input('field');
        if (str_starts_with($field, 'site:')) {
            // a Site details image ($v->globalImage()): the new file is used on every page, in every language
            $key = substr($field, 5);
            $image = $this->sharedImageInput();
            $this->inDraft(fn (ContentStore $c) => $c->setSharedImage($lang, $key, $image),
                [$id, $lang, isset($image['src']) ? 'Image on every page' : 'Image description']);
            $this->db->audit('editor', 'site-image', "$lang $key", $this->user());
            return $this->afterChange([], $id);
        }
        $image = ['alt' => $this->req->input('alt')];
        $file = $this->req->files['file'] ?? null;
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ($file['error'] !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            $image += $this->images()
                ->process((string) $file['tmp_name'], (string) $file['name'], $this->draftDir(), null, $this->cropInput());
        } elseif ($this->req->input('media') !== '') {
            $image += $this->mediaImage($this->req->input('media'), $this->cropInput());
        }
        $this->inDraft(function (ContentStore $c) use ($id, $lang, $field, $image): void {
            $current = $c->read($id, $lang);
            if (!isset($image['src']) && !is_array(\Lou\Support\Arr::get($current['fields'] ?? [], $field))) {
                throw new LouException($this->tr('Choose an image to upload'));
            }
            $c->setImage($id, $lang, $field, $image + (isset($image['src']) ? [] : ['src' => (string) \Lou\Support\Arr::get($current['fields'], "$field.src")]));
        }, [$id, $lang, isset($image['src']) ? 'Image change' : 'Image description']);
        $this->db->audit('editor', 'image', "$id/$lang $field", $this->user());
        return $this->afterChange([], $id);
    }

    private function rPostMeta(): Response
    {
        [$id, $lang] = $this->pageParams();
        $meta = [];
        foreach (['title', 'description', 'menu_label', 'seo_title', 'noindex', 'nosearch', 'slug'] as $k) {
            if (array_key_exists($k, $this->req->post)) {
                $meta[$k] = $this->req->input($k);
            }
        }
        $this->inDraft(fn (ContentStore $c) => $c->setMeta($id, $lang, $meta, $this->role() === 'admin'), [$id, $lang, 'Page settings']);
        $this->db->audit('editor', 'meta', "$id/$lang " . implode(',', array_keys($meta)), $this->user());
        $site = Site::load($this->draft()->app());
        return $this->afterChange(['path' => $site->path($id, $lang)], $id);
    }

    /** Duplicate, delete or move one item of a list field (data-lou-item in the editor preview). */
    private function rPostItem(): Response
    {
        [$id, $lang] = $this->pageParams();
        $item = $this->req->input('item');
        $action = $this->req->input('action');
        $labels = ['duplicate' => 'Duplicate', 'delete' => 'Delete', 'up' => 'Move', 'down' => 'Move'];
        $result = ['index' => 0, 'skipped' => []];
        $this->inDraft(function (ContentStore $c) use ($id, $lang, $item, $action, &$result): void {
            $result = $c->itemAction($id, $lang, $item, $action);
        }, [$id, $lang, $labels[$action] ?? 'Change']);
        $this->db->audit('editor', 'item-' . $action, "$id/$lang $item", $this->user());
        $list = substr($item, 0, (int) strrpos($item, '.'));
        return $this->afterChange(['item' => $list . '.' . $result['index'], 'action' => $action, 'skipped' => $result['skipped']], $id);
    }

    private function rPostUndo(): Response
    {
        return $this->undoRedo(true);
    }

    private function rPostRedo(): Response
    {
        return $this->undoRedo(false);
    }

    private function undoRedo(bool $undo): Response
    {
        [$id] = $this->pageParams();
        $h = new EditHistory($this->app, $this->draft());
        $this->draft()->rebase();
        $done = $undo ? $h->undo($id) : $h->redo($id);
        $this->db->audit('editor', $undo ? 'undo' : 'redo', "$id/{$done['lang']} {$done['label']}", $this->user());
        $done['label'] = $this->tr($done['label']);
        return $this->afterChange(['done' => $done], $id);
    }

    /** Copy a repeatable page (e.g. a job ad) in the draft and open the copy in the editor. */
    private function rPostPageDuplicate(): Response
    {
        $id = $this->req->input('page');
        $new = '';
        $this->inDraft(function (ContentStore $c) use ($id, &$new): void {
            $new = $c->duplicatePage($id);
        });
        $this->db->audit('editor', 'duplicate', "$id → $new", $this->user());
        $this->rebuildDraftPreviews();
        return Response::redirect($this->self() . '?r=edit&page=' . rawurlencode($new) . '&lang=' . rawurlencode($this->editLang(Site::load($this->draft()->app()))));
    }

    /** Delete a repeatable page in the draft; it goes live through review and publish like any edit. */
    private function rPostPageDelete(): Response
    {
        $id = $this->req->input('page');
        $this->inDraft(fn (ContentStore $c) => $c->deletePage($id));
        $this->db->audit('editor', 'delete', $id, $this->user());
        $this->rebuildDraftPreviews();
        return $this->done('pages', $this->tr('The page was deleted in your draft. It disappears from the site when your changes are published.'));
    }

    /**
     * Live, unlisted or hidden for one or more pages or entries (ids[] or id), in every language or only in "lang"
     * when lang_only is set. Written to the person's draft like any edit, so it goes live through Review and publish.
     * "back" says where to return: pages, entries (+ collection, tab), edit (+ page, lang) or entry (+ collection, id, lang).
     */
    private function rPostVisibility(): Response
    {
        $vis = Visibility::parse($this->req->input('visibility'));
        $ids = array_values(array_filter([...$this->req->inputs('ids'), $this->req->input('id')], fn ($i) => $i !== ''));
        $lang = $this->req->input('lang');
        $back = 'r=' . match ($this->req->input('back')) {
            'entries' => 'entries&collection=' . rawurlencode($this->req->input('collection'))
                . ($this->req->input('tab') !== '' ? '&tab=' . rawurlencode($this->req->input('tab')) : ''),
            'edit'    => 'edit&page=' . rawurlencode($this->req->input('page')) . '&lang=' . rawurlencode($lang),
            'entry'   => 'entry&collection=' . rawurlencode($this->req->input('collection')) . '&id=' . rawurlencode($this->req->input('page'))
                . '&lang=' . rawurlencode($lang),
            default   => 'pages',
        };
        if ($vis === null || $ids === []) {
            return $this->doneAt($back, $this->tr('Choose what to change first.'));
        }
        $langs = $this->req->input('lang_only') === '1' && $lang !== '' ? [$lang] : null;
        $changed = [];
        $this->inDraft(function (ContentStore $c) use ($ids, $vis, $langs, &$changed): void {
            $changed = $c->setVisibility($ids, $vis, $langs);
        });
        $this->db->audit('editor', 'visibility', $vis . ($langs ? " ({$langs[0]})" : '') . ': ' . implode(', ', $changed), $this->user());
        if ($changed === []) {
            return $this->doneAt($back, $this->tr('Nothing changed: it was already like that.'));
        }
        $this->rebuildDraftPreviews();
        $n = count($changed);
        $message = match ($vis) {
            Visibility::HIDDEN   => $this->tr('Hidden in your draft. It leaves the site when your changes are published.|{n} hidden in your draft. They leave the site when your changes are published.', ['n' => $n]),
            Visibility::UNLISTED => $this->tr('Set to “Only with the link” in your draft. It leaves the menu and lists when your changes are published.|{n} set to “Only with the link” in your draft. They leave the menu and lists when your changes are published.', ['n' => $n]),
            default              => $this->tr('Shown in your draft. It is back on the site when your changes are published.|{n} shown in your draft. They are back on the site when your changes are published.', ['n' => $n]),
        };
        return $this->doneAt($back, $message);
    }

    private function afterChange(array $extra = [], ?string $page = null): Response
    {
        $this->rebuildDraftPreviews();
        if ($page !== null) {
            $extra['history'] = $this->historyState($page);
        }
        return Response::json(200, ['ok' => true, 'draft' => $this->draft()->hasChanges()] + $extra);
    }

    /** What the editor's "Order of the list" panel needs for a page that lists a collection, or null. */
    private function listPanel(Site $site, Page $page): ?array
    {
        $spec = $page->kind === Page::KIND_PAGE ? $site->listSpec($page) : null;
        $col = $spec !== null && $spec['collection'] !== '' ? $site->collections()->collection($spec['collection']) : null;
        if ($col === null) {
            return null;
        }
        $sort = array_key_exists($spec['sort'], self::sortChoices($col)) ? $spec['sort'] : '';
        $manual = ($sort === '' ? $col->sort : $sort) === 'order';
        $entries = [];
        if ($manual) {
            $list = $site->collections()->entries($col->id, $page->lang); // hidden ones too, so their place is kept
            Collections::sort($list, 'order');
            foreach ($list as $e) {
                $entries[$e->id] = $e->title;
            }
        }
        return ['collection' => $col->id, 'label' => Collection::in($col->label, $this->i18n()->lang), 'sort' => $spec['sort'],
            'choices' => self::sortChoices($col), 'manual' => $manual, 'entries' => $entries];
    }
}
