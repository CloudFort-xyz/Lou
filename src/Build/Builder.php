<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\Admin\AdminAccess;
use Lou\Admin\AdminBar;
use Lou\Bridge\McpSwitch;
use Lou\App;
use Lou\Content\Embeds;
use Lou\Content\History;
use Lou\Content\Page;
use Lou\Content\Seo;
use Lou\Content\Site;
use Lou\Http\CurlHttpClient;
use Lou\Http\HttpClient;
use Lou\LouException;
use Lou\Plugin\Plugins;
use Lou\Plugin\Stub;
use Lou\Support\FileHashes;
use Lou\Support\Fs;
use Lou\Support\Html;
use Lou\View;

/**
 * Renders the whole site to static files and swaps the result in atomically.
 */
final class Builder
{
    /** @var ?array<string, mixed> the objects of the build part in progress (see ctx()) */
    private ?array $ctx = null;

    /** @param HttpClient|null $http for the IndexNow ping (tests pass a fake) */
    public function __construct(private readonly App $app, private readonly ?HttpClient $http = null)
    {
    }

    /**
     * @param string      $mode   View::MODE_LIVE writes redirects + manifest and keeps build history;
     *                            View::MODE_PREVIEW only renders (with editor markers).
     * @param string|null $outDir    defaults to the configured output dir
     * @param string      $urlPrefix preview builds served from a sub-path (e.g. /_app/p/<token>)
     * @param string      $inject    HTML inserted before </body> in every page (preview only, e.g. the editor script);
     *                               {page} and {lang} are replaced with the page id and language
     * @return array{id: string, output: string, pages: int, warnings: list<string>, redirects: array, seo: list<string>, hidden_links: list<array>}
     *         seo: search engine suggestions (SeoAudit), kept apart from the warnings
     *         indexnow: the IndexNow result when changed addresses were sent (live builds with IndexNow on), else null
     *         hidden_links: pages whose templates link to a hidden page (Site::hiddenLinks(); Review lists them)
     */
    public function build(string $mode = View::MODE_LIVE, ?string $outDir = null, string $urlPrefix = '', string $inject = ''): array
    {
        // an unfinished publish (Job) goes first: its build would swap in over this one, or this over its plan
        if ($mode === View::MODE_LIVE && $outDir === null && ($job = Job::active($this->app)) !== null) {
            throw Job::busy($job);
        }
        // one build at a time (BuildLock): previews live inside the output folder that a live build swaps
        return BuildLock::run($this->app, fn (): array => $this->run($mode, $outDir, $urlPrefix, $inject));
    }

    /** @return array{id: string, output: string, pages: int, warnings: list<string>, redirects: array, seo: list<string>, hidden_links: list<array>} */
    private function run(string $mode, ?string $outDir, string $urlPrefix, string $inject): array
    {
        $state = $this->begin($mode, $outDir, $urlPrefix, $inject);
        $this->step($state, INF);
        return $this->end($state);
    }

    /**
     * A build in parts (Lou\Build\Job runs one part per request, so a big site never meets a request time limit):
     * begin() checks the content and plans the addresses, step() renders pages into the temp folder until a time,
     * end() writes everything else and swaps the build in. Between parts the build is the array these return and
     * take (export() makes it ready to save as JSON); the live site is untouched until end(). build() runs all three
     * at once. The caller holds the BuildLock around each part.
     * @return array<string, mixed>
     */
    public function begin(string $mode = View::MODE_LIVE, ?string $outDir = null, string $urlPrefix = '', string $inject = ''): array
    {
        $live = $mode === View::MODE_LIVE;
        if ($live && ($urlPrefix !== '' || $inject !== '')) {
            throw new LouException('URL prefixes and injected HTML are for preview builds only');
        }
        $out = rtrim($outDir ?? $this->app->outputDir(), '/');
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $state = ['id' => $id, 'mode' => $mode, 'live' => $live, 'out' => $out, 'urlPrefix' => $urlPrefix, 'inject' => $inject];
        $this->ctx = null;
        $site = Site::load($this->app, $urlPrefix, $live);
        $warnings = $site->warnings();

        // 1. URL manifest + redirects (validated before anything is written)
        $manifest = [];
        foreach ([...$site->allPages(), ...$site->pagedPages()] as $page) {
            if (!$page->isSpecial()) {
                $manifest["{$page->id}|{$page->lang}"] = $site->path($page->id, $page->lang);
            }
        }
        // hidden pages keep their address in the manifest, so it isn't "gone" (no permanent redirect is written) and a
        // rename while hidden still gets its 301; the live build sends the address to the parent with a 302 instead
        $hidden = [];
        if ($live) {
            foreach ($site->hiddenPages() as $page) {
                $hidden["{$page->id}|{$page->lang}"] = $manifest["{$page->id}|{$page->lang}"] = $site->path($page->id, $page->lang);
            }
        }
        $endpointPrefix = $this->app->endpoint() . '/';
        foreach ($manifest as $key => $path) {
            if (str_starts_with($path, $endpointPrefix) || $path === $this->app->endpoint()) {
                throw new LouException("Page $key would be served at $path, inside the endpoint folder " . $this->app->endpoint()
                    . '/. Change its slug or the endpoint_dir setting.');
            }
        }
        if ($live) {
            array_push($warnings, ...self::legacyFormNames($this->app->siteDir));
            // $v->formFields() and friends moved to $v->forms->… (Forms plugin): they still work, for now
            if (($deprecated = \Lou\Plugin\Deprecations::warning(\Lou\Plugin\Deprecations::find($this->app))) !== null) {
                $warnings[] = $deprecated;
            }
        }
        $redirectsFile = $this->app->siteDir . '/redirects.json';
        $entries = is_file($redirectsFile) ? Fs::readJson($redirectsFile) : [];
        $manifestFile = $this->app->varDir . '/manifest.json';
        $prev = is_file($manifestFile) ? Fs::readJson($manifestFile) : [];
        [$entries, $report] = Redirects::update($prev, $manifest, $entries, $site->defaultLanguage(), self::fallback($site));
        $rules = Redirects::resolve($site, $entries, $manifest);
        foreach ($live ? $site->hiddenPages() : [] as $page) {
            $to = $site->hiddenTarget($page);
            $rules[] = ['from' => $site->path($page->id, $page->lang), 'status' => 302, 'to' => $site->path($to->id, $to->lang)];
        }
        foreach ($report['gone'] as $g) {
            if (($g['to'] ?? Page::HOME) !== Page::HOME) {
                continue; // a removed entry or list page goes to its collection's or list's page: expected, no warning
            }
            $warnings[] = "Removed page '{$g['page']}' ({$g['lang']}): {$g['from']} now redirects to the home page. "
                . 'Change the target or set status 410 in site/redirects.json.';
        }

        // 2. render into a temp dir next to the output (same filesystem → atomic rename),
        //    or in var/ when the output is a document root Lou can't rename (see Output)
        $swap = $outDir === null ? (new Output($this->app))->mode() : Output::RENAME;
        Fs::ensureDir(dirname($out));
        $tmp = (new Output($this->app))->tempDir($out, $id, $swap);
        Fs::ensureDir($tmp);
        $lastmodFile = $this->app->varDir . '/lastmod.json';
        $prevLastmod = $live && is_file($lastmodFile) ? Fs::readJson($lastmodFile) : [];
        $state += [
            'swap' => $swap, 'tmp' => $tmp, 'warnings' => $warnings, 'manifest' => $manifest, 'hidden' => $hidden,
            'entries' => $entries, 'report' => $report, 'rules' => $rules,
            // feeds are written after the pages (and only by live builds), but links to them are fine in previews too
            'auditPaths' => [...array_values($manifest), ...array_column(array_filter($rules, fn ($r) => $r['to'] !== null), 'from'), ...Feeds::paths($site)],
            'prevLastmod' => $prevLastmod, 'lastmod' => $live ? LastMod::update($prevLastmod, $site, gmdate('Y-m-d')) : [],
            'total' => count($site->allPages()) + count($site->pagedPages()), 'next' => 0, 'homeHtml' => null, 'deps' => [], 'hiddenLinks' => [],
        ];
        $this->ctx($state, $site);
        return $state;
    }

    /**
     * Render pages into the temp folder until $until (a microtime; at least one page) or the last one.
     * @param array<string, mixed> $state from begin()
     * @return bool whether every page is rendered
     */
    public function step(array &$state, float $until): bool
    {
        try {
            $c = $this->ctx($state);
            $site = $c['site'];
            $pages = [...$site->allPages(), ...$site->pagedPages()];
            if (count($pages) !== $state['total']) {
                throw new LouException('The site changed while it was being built. Start again.');
            }
            $live = $state['live'];
            $warnings = $state['warnings'];
            for ($i = $state['next']; $i < $state['total']; $i++) {
                if ($i > $state['next'] && microtime(true) >= $until) {
                    break;
                }
                $page = $pages[$i];
                $live || $site->startReads();
                $html = (new View($site, $page, $state['mode']))->render();
                if (!$live) {
                    // previews: what each page read, so an edit re-renders only what it touches (partial())
                    $state['deps'][self::key($page)] = $site->stopReads();
                }
                if ($page->pageNo === 1) {
                    $c['audit']->page($page, $html);
                    $c['search']->add($page, $html, $site->url($page->id, $page->lang));
                }
                $html = $c['code']->inject($html, $warnings);
                if ($page->id === Page::HOME && $page->pageNo === 1 && $page->lang === $site->defaultLanguage()) {
                    $state['homeHtml'] = $html;   // its icon links give the admin's tab icon (SiteIcon)
                }
                $this->writePage($site, $page, $state['tmp'], self::injected($html, $state['inject'], $page));
            }
            $state['next'] = $i;
            // and what rendering found (array_unique in end() drops the repeats)
            $state['warnings'] = [...$warnings, ...$site->warnings()];
            foreach ($site->hiddenLinks() as $link) {
                $state['hiddenLinks'][md5(serialize($link))] = $link;
            }
            return $state['next'] >= $state['total'];
        } catch (\Throwable $e) {
            $this->abandon($state);
            throw $e;
        }
    }

    /**
     * Everything after the pages, the swap and the bookkeeping. Returns what build() returns.
     * @param array<string, mixed> $state from begin(), every page rendered
     * @return array{id: string, output: string, pages: int, warnings: list<string>, redirects: array, seo: list<string>, hidden_links: list<array>}
     */
    public function end(array $state): array
    {
        if ($state['next'] < $state['total']) {
            throw new LouException('Not every page is built yet');
        }
        $c = $this->ctx($state);
        $site = $c['site'];
        $embeds = $c['embeds'];
        $live = $state['live'];
        $tmp = $state['tmp'];
        $out = $state['out'];
        $id = $state['id'];
        $rules = $state['rules'];
        $lastmod = $state['lastmod'];
        $warnings = $state['warnings'];
        $indexNow = new IndexNow($this->app, $this->http);
        try {
            if (is_dir($this->app->siteDir . '/assets')) {
                Fs::copyDir($this->app->siteDir . '/assets', $tmp . '/assets', true);   // hard links where possible
            }
            CustomCss::write($this->app->siteDir, $tmp);
            foreach (CustomCss::warnings(CustomCss::read($this->app->siteDir)) as $note) {
                $warnings[] = "Custom CSS: $note";
            }
            $embeds->writeThumbs($tmp);
            array_push($warnings, ...$embeds->warnings());
            if ($live) {
                // stubs/.htaccess goes to the web root, stubs/_lou/ to the endpoint folder (setting endpoint_dir)
                $endpoints = $tmp . $this->app->endpoint();
                Fs::write($tmp . '/.htaccess', str_replace(['# LOU:ADMIN_HOST', '# LOU:MAINTENANCE', '# LOU:ADMIN_BAR', '__ENDPOINT_DIR__'],
                    [$this->adminHostRule(), (new Maintenance($this->app))->region(), (new AdminBar($this->app))->region(), (string) $this->app->config['endpoint_dir']],
                    (string) file_get_contents($this->app->stubsDir . '/.htaccess')));
                Fs::copyDir($this->app->stubsDir . '/_lou', $endpoints);
                SiteIcon::write($this->app, (string) ($state['homeHtml'] ?? ''), $tmp);   // the site's own icon for the admin's tabs
                // assistants' endpoints only while Settings → MCP lets them in (McpSwitch writes and deletes them when it changes)
                $mcpStubs = (new McpSwitch($this->app))->stubs();
                foreach (['mcp', 'oauth'] as $name) {
                    if (!in_array($name, $mcpStubs, true)) {
                        @unlink("$endpoints/$name.php");
                    }
                }
                foreach (glob($endpoints . '/*.php') ?: [] as $stub) {
                    // endpoint stubs require Lou core from outside the web root
                    Fs::write($stub, str_replace('__LOU_ROOT__', var_export($this->app->root, true), (string) file_get_contents($stub)));
                }
                $this->pluginFiles($endpoints);
                (new ErrorPages($site))->write($tmp, ErrorPages::css($this->app));
                $maintenance = new Maintenance($this->app);
                $maintenance->heal();
                if ($maintenance->isOn()) {
                    $maintenance->writePages($site, $tmp);   // the maintenance page follows the published design
                }
                $this->writeHtaccess($tmp, $site, $rules, $out, $c['code'], $warnings, $embeds->origins());
                foreach ($rules as $r) {
                    $target = $tmp . rtrim($r['from'], '/') . '/index.html';
                    if ($r['to'] !== null && !str_ends_with($r['from'], '.html') && !is_file($target)) {
                        Fs::write($target, Redirects::fallbackHtml($r['to']));
                    }
                }
                $this->writeSitemap($tmp, $site, $warnings, $lastmod);
                if (($baseUrl = rtrim((string) $this->app->config['base_url'], '/')) !== '') {
                    (new Feeds($site))->write($tmp, $baseUrl, $lastmod);
                }
                if ($indexNow->enabled()) {
                    Fs::write($tmp . '/' . $indexNow->keyFileName(), $indexNow->settings()['key']);
                }
            } else {
                // previews: pages + assets only, never indexed, never executable
                Fs::write($tmp . '/robots.txt', "User-agent: *\nDisallow: /\n");
                Fs::write($tmp . '/.htaccess', "<IfModule mod_headers.c>\n    Header always set X-Robots-Tag \"noindex, nofollow\"\n    Header always set Cache-Control \"no-store\"\n</IfModule>\n<FilesMatch \"\\.(php|phtml|phar)$\">\n    Require all denied\n</FilesMatch>\n");
            }
            // the search index (the endpoint folder's search/, also inside previews), then its address in the pages
            $searchDir = $this->app->endpoint('search');
            $manifests = $c['search']->write($tmp . $searchDir, $state['urlPrefix'] . $searchDir);
            SearchIndex::fill($tmp, $manifests);
        } catch (\Throwable $e) {
            $this->abandon($state);
            throw $e;
        }

        // 3. atomic swap (live previews under /<endpoint_dir>/p/ survive a publish)
        $previews = $this->app->endpoint('p');
        if ($live && is_dir($out . $previews)) {
            Fs::ensureDir(dirname($tmp . $previews));
            rename($out . $previews, $tmp . $previews);
        }
        $old = (new Output($this->app))->swap($tmp, $out, $id, $state['swap'], $warnings);
        $this->ctx = null;

        // 4. bookkeeping
        if ($live) {
            Fs::writeJson($this->app->siteDir . '/redirects.json', $state['entries']);
            Fs::writeJson($this->app->varDir . '/manifest.json', $state['manifest']);
            Fs::writeJson($this->app->varDir . '/lastmod.json', $lastmod);
            Fs::writeJson($this->app->varDir . '/live.json', ['build' => $id, 'site_hash' => self::siteHash($this->app), 'lou' => \Lou\App::VERSION, 'at' => gmdate('c')]);
            if ($out === rtrim($this->app->outputDir(), '/')) {
                // publishes recorded but not live yet (a paused or cancelled Job) are live now: site/ holds their changes
                (new History($this->app))->settle($id);
            }
            if ($old !== null) {
                $this->archive($old, $id);
            }
            if ($indexNow->enabled()) {
                // a page hidden since the last build: its address once, so search engines notice it redirects now
                $base = rtrim((string) $this->app->config['base_url'], '/');
                $prevLastmod = $state['prevLastmod'];
                $newlyHidden = array_map(fn (string $path) => $base . $path, array_values(array_intersect_key($state['hidden'], array_filter($prevLastmod, fn ($e) => empty($e['hidden'])))));
                $indexNow->queue([...IndexNow::changes($site, $prevLastmod, $lastmod, $state['report']), ...$newlyHidden]);
                $pinged = $indexNow->send();
            }
        } elseif ($old !== null) {
            Fs::removeDir($old);
        }

        return ['id' => $id, 'output' => $out, 'pages' => $state['total'], 'warnings' => array_values(array_unique($warnings)), 'redirects' => $state['report'],
            'seo' => $c['audit']->finish(), 'indexnow' => $pinged ?? null, 'hidden_links' => array_values($state['hiddenLinks'])]
            + ($live ? [] : ['deps' => $state['deps'], 'hashes' => self::hashes($site), 'search' => $manifests]);
    }

    /** Throw away an unfinished build's temp folder (a failed part, a cancelled job). The live site was never touched. */
    public function abandon(array $state): void
    {
        $this->ctx = null;
        if (isset($state['tmp']) && is_string($state['tmp']) && str_contains(basename($state['tmp']), '.lou-tmp-')) {
            Fs::removeDir($state['tmp']);
        }
    }

    /**
     * The build as JSON-ready data, with what the search index, the search engine checks and the embeds gathered
     * so far, so another request can carry on (a Job saves it between parts).
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public function export(array $state): array
    {
        $c = $this->ctx($state);
        return ['embedsState' => $c['embeds']->exportState(), 'auditState' => $c['audit']->exportState(), 'searchState' => $c['search']->exportState()] + $state;
    }

    /**
     * The objects a build part works with: kept between parts in the same request, made again (from what export()
     * saved) in the next one.
     * @param array<string, mixed> $state
     * @return array{site: Site, embeds: Embeds, code: CustomCode, audit: SeoAudit, search: SearchIndex}
     */
    private function ctx(array $state, ?Site $site = null): array
    {
        if ($this->ctx !== null && $this->ctx['id'] === $state['id']) {
            return $this->ctx;
        }
        $site ??= Site::load($this->app, $state['urlPrefix'], $state['live']);
        $embeds = new Embeds($this->app, $this->http ?? new CurlHttpClient(8));
        $embeds->importState($state['embedsState'] ?? []);
        $site->useEmbeds($embeds);
        $audit = new SeoAudit($site, $state['auditPaths'], $state['urlPrefix']);
        $audit->importState($state['auditState'] ?? []);
        $search = new SearchIndex($site, self::shardOverKb($this->app));
        $search->importState($state['searchState'] ?? []);
        return $this->ctx = ['id' => $state['id'], 'site' => $site, 'embeds' => $embeds, 'audit' => $audit, 'search' => $search,
            // admin code (analytics and the like) is for the live site only: previews run inside the admin's folder
            'code' => $state['live'] ? CustomCode::load($this->app->siteDir) : new CustomCode()];
    }

    /**
     * Re-render only what an edit touched, into an existing preview build (no temp folder, no swap: previews are
     * private and each file is written atomically). $state is what the last build of $outDir returned or what this
     * returned last time (deps, hashes, search); $changed the page ids whose content files changed (entries as
     * "<collection>/<id>") => the languages of those files ("*" for an entry's shared.json), $assets the files under
     * assets/ that changed or went away.
     *
     * Returns null when the edit needs a full build: a page was added or removed, or a changed page's address,
     * template, parent, kind, visibility or list changed. Pages re-rendered: the changed ones, and every page whose
     * last render read them (Site::startReads()). The preview's search index is not updated until its next full build.
     *
     * @param array{deps: array<string, list<string>>, hashes: array<string, array{0: string, 1: string, 2: string}>, search?: array<string, string>} $state
     * @param array<string, list<string>> $changed
     * @param list<string> $assets
     * @return ?array{id: string, pages: int, rendered: list<string>, warnings: list<string>, deps: array, hashes: array}
     */
    public function partial(string $mode, string $outDir, string $urlPrefix, string $inject, array $state, array $changed, array $assets): ?array
    {
        if ($mode === View::MODE_LIVE) {
            throw new LouException('Partial builds are for previews only');
        }
        return BuildLock::run($this->app, function () use ($mode, $outDir, $urlPrefix, $inject, $state, $changed, $assets): ?array {
            $out = rtrim($outDir, '/');
            if (!is_dir($out)) {
                return null;
            }
            $site = Site::load($this->app, $urlPrefix, false);
            $embeds = new Embeds($this->app, $this->http ?? new CurlHttpClient(8));
            $site->useEmbeds($embeds);
            $hashes = self::hashes($site);
            if (array_keys($hashes) != array_keys($state['hashes'] ?? []) || array_keys($state['deps'] ?? []) != array_keys($hashes)) {
                return null;   // pages came or went
            }
            $touched = [];   // reads that now give something else
            $redo = [];      // pages whose own content changed
            foreach ($hashes as $key => [$structure, $meta, $fields]) {
                $pageId = explode('|', $key, 2)[0];
                if (!isset($changed[Page::stripPageNo($pageId)])) {
                    continue;
                }
                [$oldStructure, $oldMeta, $oldFields] = $state['hashes'][$key];
                if ($structure !== $oldStructure) {
                    return null;
                }
                if ($meta !== $oldMeta) {
                    $touched["meta:$pageId"] = $touched["page:$pageId"] = true;
                    $touched['all'] = true;   // children() and other page lists show titles and descriptions
                }
                if ($fields !== $oldFields) {
                    $touched["page:$pageId"] = true;
                }
                if ($meta !== $oldMeta || $fields !== $oldFields) {
                    $redo[$key] = true;
                }
            }
            foreach ($changed as $pageId => $langs) {
                if (str_contains((string) $pageId, '/')) {
                    // an entry (with or without a page of its own): its collection's lists in those languages show it
                    foreach (in_array('*', $langs, true) ? $site->languages() : $langs as $lang) {
                        $touched['collection:' . explode('/', (string) $pageId, 2)[0] . "|$lang"] = true;
                    }
                }
            }
            $deps = $state['deps'];
            $rendered = [];
            foreach ([...$site->allPages(), ...$site->pagedPages()] as $page) {
                $key = self::key($page);
                if (!isset($redo[$key]) && !array_intersect_key($touched, array_flip($deps[$key]))) {
                    continue;
                }
                $site->startReads();
                $html = (new View($site, $page, $mode))->render();
                $deps[$key] = $site->stopReads();
                $html = SearchIndex::fillHtml($html, $state['search'] ?? []);
                $this->writePage($site, $page, $out, self::injected($html, $inject, $page));
                $rendered[] = $key;
            }
            foreach ($assets as $rel) {
                $from = $this->app->siteDir . '/' . $rel;
                is_file($from) ? Fs::copyFile($from, "$out/$rel", true) : @unlink("$out/$rel");
            }
            $embeds->writeThumbs($out);
            return ['id' => gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)), 'pages' => count($rendered), 'rendered' => $rendered,
                'warnings' => array_values(array_unique([...$site->warnings(), ...$embeds->warnings()])), 'deps' => $deps, 'hashes' => $hashes,
                'search' => $state['search'] ?? []];
        });
    }

    /** "<page id>|<lang>", the key of a rendered page in deps and hashes. */
    private static function key(Page $page): string
    {
        return $page->id . '|' . $page->lang;
    }

    /**
     * Per rendered page: [what decides its address and template (a change needs a full build), what other pages
     * show of it (title, menu label, description, settings), its fields].
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    private static function hashes(Site $site): array
    {
        $out = [];
        foreach ([...$site->allPages(), ...$site->pagedPages()] as $p) {
            $data = $p->data;
            unset($data['fields']);
            $out[self::key($p)] = [
                md5(serialize([$p->slug, $p->template, $p->parent, $p->kind, $p->visibility, $p->pageNo, $data['list'] ?? null, $data['slug'] ?? null])),
                md5(serialize([$p->title, $p->menuLabel, $p->description, $data])),
                md5(serialize($p->fields)),
            ];
        }
        return $out;
    }

    private static function injected(string $html, string $inject, Page $page): string
    {
        if ($inject === '') {
            return $html;
        }
        $snippet = strtr($inject, ['{page}' => Html::escape($page->id), '{lang}' => Html::escape($page->lang)]);
        return str_contains($html, '</body>') ? str_replace('</body>', $snippet . "\n</body>", $html) : $html . $snippet;
    }

    private function writePage(Site $site, Page $page, string $dir, string $html): void
    {
        $url = $site->path($page->id, $page->lang);
        Fs::write(str_ends_with($url, '.html') ? $dir . $url : $dir . $url . 'index.html', $html);
    }

    /**
     * Where the old address of a removed page goes instead of the home page: a list's dropped page 3 to its page 1,
     * a removed entry to its collection's page, a term page without entries any more to its taxonomy's page.
     * @return \Closure(string, string): ?string
     */
    public static function fallback(Site $site): \Closure
    {
        $c = $site->collections();
        return static function (string $id, string $lang) use ($c): ?string {
            if (Page::stripPageNo($id) !== $id) {
                return Page::stripPageNo($id);
            }
            if (str_contains($id, '/')) {
                return $c->collection(explode('/', $id, 2)[0])?->base;
            }
            if (str_contains($id, ':')) {
                return $c->taxonomy(explode(':', $id, 2)[0])?->base;
            }
            return null;
        };
    }

    /**
     * The enabled plugins' part of the endpoint folder: a stub per endpoint, their assets, and a rewrite line each in the
     * folder's .htaccess so <name> answers without .php. Disabled plugins get nothing here, so their addresses are 404s.
     */
    private function pluginFiles(string $endpoints): void
    {
        $plugins = Plugins::of($this->app);
        $registry = $plugins->registry();
        $rewrites = [];
        foreach ($registry->endpoints() as $name => $e) {
            if (is_file("$endpoints/$name.php")) {
                throw new LouException("Plugin {$e['plugin']}'s endpoint '$name' would replace one of Lou's own files");
            }
            Fs::write("$endpoints/$name.php", Stub::source($this->app->root, $e['plugin'], $name));
            $rewrites[] = "    RewriteRule ^$name\$ $name.php [L,QSA]";
        }
        foreach ($registry->assets() as $file => $a) {
            $src = $plugins->get($a['plugin'])?->dir . "/public/$file";
            if (!is_file($src)) {
                throw new LouException("Plugin {$a['plugin']} has no public/$file");
            }
            if (is_file("$endpoints/$file")) {
                throw new LouException("Plugin {$a['plugin']}'s file $file would replace one of Lou's own files");
            }
            Fs::copyFile($src, "$endpoints/$file");
        }
        $htaccess = "$endpoints/.htaccess";
        if (is_file($htaccess)) {
            Fs::write($htaccess, str_replace('    # LOU:PLUGIN_ENDPOINTS', implode("\n", $rewrites), (string) file_get_contents($htaccess)));
        }
    }

    /**
     * Form hooks were renamed so the public site doesn't name Lou: data-lou-status → data-status,
     * .lou-error → .form-error, .lou-status--ok/--error → .form-status--ok/--error, and the honeypot (.lou-hp)
     * is hidden with the hidden attribute. Warns about templates and stylesheets still using the old names.
     * @return list<string>
     */
    public static function legacyFormNames(string $siteDir): array
    {
        $found = [];
        foreach (['templates', 'assets'] as $sub) {
            foreach (is_dir("$siteDir/$sub") ? Fs::files("$siteDir/$sub") : [] as $rel) {
                if (preg_match('/\.(php|css|js|html)$/', $rel)
                    && preg_match('/data-lou-(status|error)|\.lou-(hp|error|status)/', (string) file_get_contents("$siteDir/$sub/$rel"))) {
                    $found[] = "$sub/$rel";
                }
            }
        }
        return $found === [] ? [] : ['Old Lou form names in ' . implode(', ', $found) . ': use data-status instead of data-lou-status, '
            . '.form-error, .form-status--ok and .form-status--error instead of .lou-error and .lou-status--…, and drop the .lou-hp rule.'];
    }

    /** Above this size (KB of raw JSON) a language's search index is split into shards: config search.shard_over_kb. */
    public static function shardOverKb(App $app): int
    {
        $v = $app->config['search']['shard_over_kb'] ?? SearchIndex::DEFAULT_SHARD_OVER_KB;
        return is_int($v) && $v >= 0 ? $v : SearchIndex::DEFAULT_SHARD_OVER_KB;
    }

    public static function siteHash(App $app): string
    {
        // the admin asks on every page (the "not published" note), so file hashes are remembered between requests
        $hashes = new FileHashes($app->varDir . '/cache/file-hashes.json');
        $h = hash_init('sha256');
        foreach (Fs::files($app->siteDir) as $rel) {
            if ($rel === 'redirects.json') {
                continue; // rewritten by the build itself
            }
            hash_update($h, $rel . "\0" . $hashes->hash($app->siteDir . '/' . $rel) . "\0");
        }
        $hashes->save();
        return hash_final($h);
    }

    /**
     * With its own admin address (Admin → Security), that address serves only the endpoint folder, so search engines
     * never find a copy of the site there. /.well-known/ stays open for the host's certificate checks (AutoSSL).
     * Refusing the admin on the site address is done by admin.php itself, not here: .env.php can then turn the
     * setting off without a rebuild.
     */
    private function adminHostRule(): string
    {
        $host = (new AdminAccess($this->app))->host();
        if ($host === '') {
            return '# (the admin answers on the site address; Admin → Security can give it its own)';
        }
        $re = preg_quote($host, '/') . (str_contains($host, ':') ? '' : '(:\d+)?');
        $dir = preg_quote((string) $this->app->config['endpoint_dir'], '/');
        return "# The admin's own address (Admin → Security) serves only the admin folder\n"
            . "    RewriteCond %{HTTP_HOST} ^$re\$ [NC]\n"
            . "    RewriteCond %{ENV:REDIRECT_STATUS} ^\$\n"
            . "    RewriteRule !^($dir/|\\.well-known/) - [R=404,L]";
    }

    /** @param list<string> $frames player origins of embeds on the site (frame-src) */
    private function writeHtaccess(string $dir, Site $site, array $rules, string $out, CustomCode $code, array &$warnings, array $frames = []): void
    {
        $file = $dir . '/.htaccess';
        $base = is_file($file) ? (string) file_get_contents($file) : '';
        // Admin → Security → Browser features: the Permissions-Policy header, and its outside addresses may be framed
        $permissions = PermissionsPolicy::fromSettings($this->app->config['permissions'] ?? null);
        $base = $permissions->apply($base);
        $frames = array_values(array_unique([...$frames, ...$permissions->frameOrigins()]));
        if ($frames !== []) {
            $base = CustomCode::extendCsp($base, ['frame-src' => $frames]);
        }
        if (!$code->isEmpty()) {
            $extended = CustomCode::extendCsp($base, $code->sources());
            if ($extended === $base && $code->sources() !== []) {
                $warnings[] = 'No Content-Security-Policy header found in stubs/.htaccess, so nothing was added for the custom code';
            }
            $base = $extended;
            if (CustomCode::validMode($this->app->config['csp'] ?? null) === CustomCode::CSP_STRICT) {
                foreach ($code->blocked() as $note) {
                    $warnings[] = "Custom code: $note";
                }
            }
        }
        $base = CustomCode::cspMode($base, CustomCode::validMode($this->app->config['csp'] ?? null));
        $block = "# Generated by Lou: do not edit, change site/redirects.json instead\n"
            . (Redirects::htaccess($rules) ?: '# (no redirects)');
        $base = str_contains($base, '# LOU:REDIRECTS') ? str_replace('# LOU:REDIRECTS', $block, $base) : $base . "\n" . $block . "\n";
        // error pages (ErrorPages): the web root shows the default language's
        $errors = "# Generated by Lou: error pages of the default language\n" . ErrorPages::htaccess($site->languagePrefix($site->defaultLanguage()));
        $base = str_contains($base, '# LOU:ERROR-PAGES') ? str_replace("# LOU:ERROR-PAGES\n", $errors, $base) : $errors . $base;
        // keep blocks the hosting panel wrote into the live .htaccess (cPanel's PHP version handler and the like)
        $kept = is_file("$out/.htaccess") ? self::panelBlocks((string) file_get_contents("$out/.htaccess")) : '';
        Fs::write($file, $kept !== '' ? $kept . "\n" . $base : $base);

        // each prefixed language folder shows its own error pages
        foreach ($site->languages() as $lang) {
            $prefix = $site->languagePrefix($lang);
            if ($prefix !== '') {
                Fs::write("$dir$prefix/.htaccess", ErrorPages::htaccess($prefix));
            }
        }
    }

    /**
     * "# BEGIN name … # END name" blocks that hosting panels (cPanel MultiPHP, LiteSpeed cache, …) put into the
     * document root's .htaccess. They are carried over to every build, so a rebuild never drops the PHP version.
     */
    public static function panelBlocks(string $htaccess): string
    {
        preg_match_all('/^# BEGIN (.+)$.*?^# END \1[ \t]*$/ms', $htaccess, $m);
        return implode("\n", array_map('trim', $m[0]));
    }

    /** @param array<string, array{hash: string, date: string}> $lastmod see LastMod */
    private function writeSitemap(string $dir, Site $site, array &$warnings, array $lastmod): void
    {
        $seo = new Seo($site);
        $base = rtrim((string) $this->app->config['base_url'], '/');
        $robots = "User-agent: *\nAllow: /\n";
        if ($base !== '' && !$this->app->baseUrlConfigured()) {
            $warnings[] = "base_url is still the example ($base): set the real https:// address in site/config.php, the sitemap and hreflang links point there";
        }
        if ($base === '') {
            $warnings[] = 'base_url is not set in site/config.php: sitemap.xml and hreflang links were skipped';
            Fs::write($dir . '/robots.txt', $robots);
            return;
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
        foreach ($site->allPages() as $page) {
            if (!$seo->inSitemap($page)) {
                continue;
            }
            $xml .= "  <url>\n    <loc>" . Html::escape($base . $site->path($page->id, $page->lang)) . "</loc>\n";
            if (isset($lastmod["{$page->id}|{$page->lang}"])) {
                $xml .= '    <lastmod>' . $lastmod["{$page->id}|{$page->lang}"]['date'] . "</lastmod>\n";
            }
            $translations = array_filter($site->translations($page->id), fn (Page $t) => $seo->inSitemap($t));
            if (count($translations) > 1) {
                foreach ($translations as $lang => $t) {
                    $xml .= '    <xhtml:link rel="alternate" hreflang="' . $lang . '" href="'
                        . Html::escape($base . $site->path($t->id, $lang)) . "\"/>\n";
                }
            }
            $xml .= "  </url>\n";
        }
        $xml .= "</urlset>\n";
        Fs::write($dir . '/sitemap.xml', $xml);
        Fs::write($dir . '/robots.txt', $robots . "Sitemap: $base/sitemap.xml\n");
    }

    /** Keep the previous live build for rollback, pruning to keep_builds. */
    private function archive(string $old, string $id): void
    {
        $builds = $this->app->varDir . '/builds';
        Fs::ensureDir($builds);
        if (!@rename($old, "$builds/before-$id")) {
            Fs::copyDir($old, "$builds/before-$id", true);
            Fs::removeDir($old);
        }
        $all = glob($builds . '/*', GLOB_ONLYDIR) ?: [];
        sort($all);
        $keep = max(1, (int) $this->app->config['keep_builds']);
        foreach (array_slice($all, 0, max(0, count($all) - $keep)) as $dir) {
            Fs::removeDir($dir);
        }
    }
}
