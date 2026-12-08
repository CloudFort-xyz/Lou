<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\Menu;
use Lou\Admin\Previews;
use Lou\Content\ContentStore;
use Lou\Content\Page;
use Lou\Content\Site;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Support\Html;

/**
 * Site details: shared header, footer, contact details, shared images and the menu.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait SiteDetailsRoutes
{
    /** Site details: the shared texts every page uses (header, footer, contact details, labels), per language. */
    private function rGetSiteDetails(): Response
    {
        $this->draft()->rebase();
        $app = $this->draft()->app();
        $site = Site::load($app);
        $lang = (string) ($this->req->query['lang'] ?? $this->editLang($site));
        if (!in_array($lang, $site->languages(), true)) {
            $lang = $this->editLang($site);
        }
        $store = new ContentStore($app);
        return $this->page($this->tr('Site details'), 'site-details', [
            'languages' => $site->languages(),
            'lang'      => $lang,
            'details'   => $store->shared('site', $lang),
            'strings'   => $store->shared('strings', $lang),
            'images'    => $images = $store->sharedImages($lang),
            // thumbnails come from the person's editor preview, which also has images that are only in the draft
            'assets'    => $images ? Previews::urlPrefix($this->app, (new Previews($this->app))->editor($this->owner())) : '',
        ]);
    }

    private function rPostSiteDetails(): Response
    {
        $lang = $this->req->input('lang');
        $changed = [];
        $this->inDraft(function (ContentStore $c) use ($lang, &$changed): void {
            foreach (['site' => 'details', 'strings' => 'strings'] as $kind => $input) {
                $values = $this->req->post[$input] ?? [];
                if (is_array($values) && $values) {
                    $changed = array_merge($changed, $c->setShared($kind, $lang, array_map('strval', $values)));
                }
            }
        });
        $this->db->audit('editor', 'site-details', "$lang " . implode(',', $changed), $this->user());
        if ($changed) {
            $this->rebuildDraftPreviews();
        }
        $this->session->set('flash', $changed
            ? $this->tr('Saved {n} change to your draft. It shows on every page once it is published: submit it on the Review page.|Saved {n} changes to your draft. They show on every page once they are published: submit them on the Review page.', ['n' => count($changed)])
            : $this->tr('Nothing changed.'));
        return Response::redirect($this->self() . '?r=site-details&lang=' . rawurlencode($lang));
    }

    /** Site details: replace a shared image (logo…) and/or its description. A new file is used in every language. */
    private function rPostSiteImage(): Response
    {
        $lang = $this->req->input('lang');
        $key = $this->req->input('key');
        $image = $this->sharedImageInput();
        $this->inDraft(fn (ContentStore $c) => $c->setSharedImage($lang, $key, $image));
        $this->db->audit('editor', 'site-image', "$lang $key", $this->user());
        $this->rebuildDraftPreviews();
        $this->session->set('flash', isset($image['src'])
            ? $this->tr('Image replaced in your draft, in every language. It shows on every page once it is published.')
            : $this->tr('Saved to your draft. It shows on every page once it is published.'));
        return Response::redirect($this->self() . '?r=site-details&lang=' . rawurlencode($lang) . '#images');
    }

    /**
     * Menu editor (Pages → Menu): the order and nesting of menu.json, which pages are in it, and the menu labels
     * of one language. The structure is the same in every language; labels are each page's menu_label.
     */
    private function rGetSiteMenu(): Response
    {
        $this->draft()->rebase();
        $app = $this->draft()->app();
        $site = Site::load($app);
        $lang = (string) ($this->req->query['lang'] ?? $this->editLang($site));
        if (!in_array($lang, $site->languages(), true)) {
            $lang = $this->editLang($site);
        }
        $store = new ContentStore($app);
        $menu = $store->menu();
        $inMenu = [];
        $walk = function (array $items) use (&$walk, &$inMenu): void {
            foreach ($items as $i) {
                $inMenu[$i['page']] = true;
                $walk($i['children']);
            }
        };
        $walk($menu);
        $pages = [];
        foreach ($site->allPages() as $p) {
            if ($p->id === Page::NOT_FOUND || isset($pages[$p->id]) || $p->kind !== Page::KIND_PAGE) {
                continue;
            }
            $shown = $site->page($p->id, $lang);
            $pages[$p->id] = [
                'title'   => $shown?->title ?? $p->title,
                'label'   => $shown !== null ? (string) ($shown->data['menu_label'] ?? '') : '',
                'missing' => $shown === null,
                'visibility' => ($shown ?? $p)->visibility,
                'own'     => \Lou\Content\Visibility::of(($shown ?? $p)->data),
            ];
        }
        $tree = array_map('strval', array_keys(array_intersect_key($this->pageTree($site), $pages)));
        $depth = function (array $items) use (&$depth): int {
            $max = 0;
            foreach ($items as $i) {
                $max = max($max, 1 + $depth($i['children']));
            }
            return $max;
        };
        return $this->page($this->tr('Menu'), 'site-menu', [
            'languages' => $site->languages(),
            'lang'      => $lang,
            'menu'      => $menu,
            'pages'     => $pages,
            'outside'   => array_values(array_diff($tree, array_map('strval', array_keys($inMenu)))),
            'maxDepth'  => min(ContentStore::MENU_MAX_DEPTH, max(2, $depth($menu))),
        ]);
    }

    private function rPostSiteMenu(): Response
    {
        $lang = $this->req->input('lang');
        $menu = json_decode($this->req->input('menu'), true);
        if (!is_array($menu)) {
            throw new LouException($this->tr('The menu could not be read. Reload the page and try again.'));
        }
        $labels = $this->req->post['labels'] ?? [];
        $labels = is_array($labels) ? $labels : [];
        $changed = [];
        $this->inDraft(function (ContentStore $c) use ($menu, $labels, $lang, &$changed): void {
            $before = $c->menu();
            $c->setMenu($menu);
            if ($c->menu() !== $before) {
                $changed[] = 'menu';
            }
            foreach ($labels as $id => $label) {
                $id = (string) $id;
                $label = trim(preg_replace('/\s+/u', ' ', Html::stripTags((string) $label)) ?? '');
                $current = $c->read($id, $lang);
                if ($label !== (string) ($current['menu_label'] ?? '')) {
                    $c->setMeta($id, $lang, ['menu_label' => $label], false);
                    $changed[] = $id;
                }
            }
        });
        $this->db->audit('editor', 'site-menu', "$lang " . implode(',', $changed), $this->user());
        if ($changed) {
            $this->rebuildDraftPreviews();
        }
        $this->session->set('flash', $changed
            ? $this->tr('The menu is saved in your draft. It shows on every page once it is published: submit it on the Review page.')
            : $this->tr('Nothing changed.'));
        return Response::redirect($this->self() . '?r=site-menu&lang=' . rawurlencode($lang));
    }
}
