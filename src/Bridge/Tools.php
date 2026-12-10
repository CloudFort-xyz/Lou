<?php

declare(strict_types=1);

namespace Lou\Bridge;

use Lou\Admin\FileUpload;
use Lou\Admin\ImageProcessor;
use Lou\Admin\Previews;
use Lou\App;
use Lou\Build\CustomCss;
use Lou\Content\ContentStore;
use Lou\Content\Fields;
use Lou\Content\Presence;
use Lou\Content\Page;
use Lou\Content\PageMaker;
use Lou\Content\Site;
use Lou\Content\Visibility;
use Lou\Content\Workspace;
use Lou\Db\Database;
use Lou\LouException;
use Lou\Plugin\Plugins;
use Lou\Problems\ProblemLog;
use Lou\Support\Fs;
use Lou\Support\JsonMerge;

/**
 * The operations an assistant can perform, shared by the MCP endpoint and the REST fallback.
 * Every write goes to staging; nothing reaches the live site until a human approves it in the admin.
 */
final class Tools
{
    public function __construct(
        private readonly App $app,
        private readonly Database $db,
        private readonly string $caller,
        private readonly string $siteUrl = '',
    ) {
    }

    /** @return list<array{name: string, description: string, inputSchema: array}> */
    public static function definitions(): array
    {
        $path = ['type' => 'string', 'description' => 'Path relative to site/, e.g. templates/page.php or content/pages/about/en.json'];
        return [
            self::def('describe_site', 'Start here. Explains how this site is built (content model, templates, helpers, rules), lists languages, pages, templates and forms, and shows your draft and what is on staging.', []),
            self::def('list_site_files', 'List files of the site as you see it (your draft, which includes everything on staging).', ['prefix' => ['type' => 'string', 'description' => 'Optional folder, e.g. templates or content/pages/about']]),
            self::def('read_site_file', 'Read a text file of the site as you see it (your draft).', ['path' => $path], ['path']),
            self::def('write_site_file', 'Create or replace a text file in your draft. PHP is checked against the template rules; JSON must be valid. code.json (custom code) is read-only. custom.css is the site-wide CSS added after the theme\'s stylesheets.', ['path' => $path, 'content' => ['type' => 'string', 'description' => 'Full new file content (UTF-8)']], ['path', 'content']),
            self::def('delete_site_file', 'Delete a file from your draft (e.g. a page language file or an unused template).', ['path' => $path], ['path']),
            self::def('upload_site_file', 'Add a video or a download (PDF, office file, CSV, zip, audio) to your draft, as it is (not converted). Returns the src to use in a video or file field. Use upload_site_image for images.', ['filename' => ['type' => 'string', 'description' => 'Its name with the extension, e.g. price-list.pdf or intro.mp4'], 'data_base64' => ['type' => 'string', 'description' => 'The file, base64-encoded']], ['filename', 'data_base64']),
            self::def('upload_site_font', 'Add or replace a font file (woff2, woff, ttf or otf, max 2 MB) in your draft under assets/, as it is and at the path you choose, '
                . 'e.g. assets/fonts/inter-latin.woff2. Reference it from the CSS with @font-face (from assets/css/site.css: url("../fonts/inter-latin.woff2")). Remove old fonts with delete_site_file.',
                ['path' => ['type' => 'string', 'description' => 'Path relative to site/, under assets/, e.g. assets/fonts/inter-latin.woff2'], 'data_base64' => ['type' => 'string', 'description' => 'The font file, base64-encoded']], ['path', 'data_base64']),
            self::def('upload_site_image', 'Add an image to your draft (it is re-encoded to WebP and resized). Returns the src to use in content JSON.', ['filename' => ['type' => 'string'], 'data_base64' => ['type' => 'string', 'description' => 'JPEG, PNG, GIF or WebP, base64-encoded']], ['filename', 'data_base64']),
            self::def('build_preview', 'Build your draft into a private preview. Returns the preview URL, build warnings, search engine suggestions (seo), and the URLs that will redirect once published. Fix any errors it reports.', []),
            self::def('get_changes', 'Show the changes in your draft: changed files with diffs, validation problems and conflicts with staging.', []),
            self::def('submit_for_review', 'Move the changes in your draft to staging, where a person reviews and publishes them. Include a short summary for the reviewer. '
                . 'If someone else changed the same values meanwhile, it lists them (theirs and yours) and submits nothing: ask the user which to keep, then call it again with keep.', [
                'summary' => ['type' => 'string'],
                'keep'    => ['type' => 'string', 'enum' => ['mine', 'theirs'], 'description' => 'Only after a conflict, as the user decided: keep your version or theirs of every value you both changed. Everything else of both sides is kept.'],
            ], ['summary']),
            self::def('discard_changes', 'Throw away your whole draft.', []),
            self::def('list_site_updates', 'Read-only. The site\'s publish history, newest first: when each update went live, who submitted it (person or assistant) with their summary, who published it, and which files changed. Also lists other live-site events (rollbacks, rebuilds, Lou updates) and what is waiting for review.', [
                'limit' => ['type' => 'integer', 'description' => 'How many updates to return (1-' . SiteUpdates::MAX_LIMIT . ', default 20)'],
                'since' => ['type' => 'string', 'description' => 'Only updates published at or after this time, e.g. 2026-11-20, 2026-11-20T08:00:00Z or "7 days ago"'],
                'path'  => ['type' => 'string', 'description' => 'Only updates that changed this file (relative to site/), e.g. content/pages/about/en.json'],
            ]),
            self::def('list_entries', 'Read-only. Entries of a collection (posts, jobs, products…): id, title and URL per language, terms, the sort field, missing languages. Also returns the collection\'s field schema.', [
                'collection' => ['type' => 'string', 'description' => 'Collection id, e.g. news (describe_site lists them)'],
                'lang'       => ['type' => 'string', 'description' => 'Language whose order is used (default: the default language)'],
                'term'       => ['type' => 'string', 'description' => 'Only entries with this term, as "taxonomy:term", e.g. topic:company'],
                'search'     => ['type' => 'string', 'description' => 'Only entries whose title or id contains this'],
                'limit'      => ['type' => 'integer', 'description' => 'At most this many (default 50, max 200)'],
                'offset'     => ['type' => 'integer', 'description' => 'Skip this many (for paging)'],
            ], ['collection']),
            self::def('get_entry', 'Read-only. One entry in every language (the language files as stored), its shared.json (fields that are the same in every language, terms, order) and its URLs.', [
                'collection' => ['type' => 'string'],
                'id'         => ['type' => 'string', 'description' => 'Entry id from list_entries'],
            ], ['collection', 'id']),
            self::def('save_entry', 'Create or update an entry in your draft. Only what you send changes (a field set to null is removed). Fields marked "translate": false go to shared.json even when sent inside a language. Checked against the collection\'s schema; a call that would break the site is not saved and lists the problems. Without an id a new entry is created (id and slugs from the title).', [
                'collection' => ['type' => 'string'],
                'id'         => ['type' => 'string', 'description' => 'Existing entry id, or a new id; leave out to create one from the title'],
                'languages'  => ['type' => 'object', 'description' => 'Language code => {"title": "…", "slug"?: "…", "description"?: "…", "fields"?: {…}, "seo_title"?, "noindex"?}, e.g. {"en": {"title": "Our new office", "fields": {"lead": "…"}}}'],
                'shared'     => ['type' => 'object', 'description' => 'Optional {"fields": {…}, "terms": {…}, "order": 1}: kept once for every language'],
                'terms'      => ['type' => 'object', 'description' => 'Optional taxonomy => list of term ids, e.g. {"topic": ["company"]} (same as shared.terms)'],
                'visibility' => ['type' => 'string', 'enum' => ['live', 'unlisted', 'hidden'], 'description' => 'Optional, for every language: live, unlisted (only with the link) or hidden (off the live site, kept to show again). Same as set_visibility.'],
            ], ['collection']),
            self::def('delete_entry', 'Delete an entry (every language) from your draft. Once published, its addresses redirect to the collection\'s page.', [
                'collection' => ['type' => 'string'],
                'id'         => ['type' => 'string'],
            ], ['collection', 'id']),
            self::def('set_visibility', 'Show, hide or unlist pages and collection entries in your draft. hidden takes them off the live site but keeps them (their address redirects to the parent page until shown again), unlisted keeps them reachable by address but out of the menu, lists, search and sitemap, live shows them normally. Child pages follow their parent; entries follow their collection\'s page. Use it instead of deleting things that may come back, such as a filled job position.', [
                'ids'        => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Page ids and entry ids as "<collection>/<id>", e.g. ["summer-offer", "jobs/sales-manager"]'],
                'visibility' => ['type' => 'string', 'enum' => ['live', 'unlisted', 'hidden']],
                'languages'  => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional: only these languages (default: every language)'],
            ], ['ids', 'visibility']),
            self::def('list_page_types', 'Read-only. The kinds of page create_page can start from (site/page-types/<type>.json: label, template, default parent), and every page id with its title, parent and visibility.', []),
            self::def('create_page', 'Add a page (every language) to your draft. It starts hidden, so fill in its fields (write_site_file on content/pages/<id>/<lang>.json), then set_visibility live and submit_for_review. Start from a page type (list_page_types) or a copy of a page. Returns the new id and its files.', [
                'titles' => ['type' => 'object', 'description' => 'Language => title, e.g. {"en": "Summer offer", "hu": "Nyári ajánlat"}. The default language is required; the others start with its title.'],
                'type'   => ['type' => 'string', 'description' => 'A page type from list_page_types'],
                'copy'   => ['type' => 'string', 'description' => 'Or: the id of a page whose content each language starts from'],
                'parent' => ['type' => 'string', 'description' => 'Optional: the page it sits under ("" for the top level). Default: the type\'s parent, or the copied page\'s parent'],
                'slugs'  => ['type' => 'object', 'description' => 'Optional language => slug (made from the title when left out)'],
                'menu'   => ['type' => 'boolean', 'description' => 'Also add it to the menu (under its parent when the parent is in the menu). It shows there once it is live.'],
                'id'     => ['type' => 'string', 'description' => 'Optional page id (made from the default language\'s title)'],
            ], ['titles']),
            self::def('duplicate_page', 'Copy a page (every language, not its child pages) in your draft as "<id>-N", hidden. Returns the copy\'s id.', [
                'id' => ['type' => 'string'],
            ], ['id']),
            self::def('delete_page', 'Delete a page (every language) from your draft and take it out of the menu. Its live addresses redirect to the page above it, to another page (redirect_to) or answer 410 Gone (redirect_to "gone"). Pages with child pages, a collection\'s page and pages the templates link to can\'t be deleted. To take a page off the site for now, use set_visibility hidden instead.', [
                'id'          => ['type' => 'string'],
                'redirect_to' => ['type' => 'string', 'description' => 'Optional: a page id, or "gone" for 410. Default: the page above it (or home)'],
            ], ['id']),
            self::def('get_menu', 'Read-only. The menu of your draft as a tree: each item\'s page id, title, menu label per language and visibility (hidden and unlisted pages keep their place but don\'t show), plus the pages that are not in the menu.', []),
            self::def('save_menu', 'Replace the menu (the same order and nesting in every language) in your draft, and optionally set menu labels. Items are page ids; an item can have children (up to ' . (ContentStore::MENU_MAX_DEPTH - 1) . ' levels below the top). Pages left out are not deleted.', [
                'menu'   => ['type' => 'array', 'description' => 'Items first to last, each a page id or {"page": "<id>", "children": [...]}, e.g. ["home", {"page": "services", "children": ["consulting"]}, "contact"]. Keep the "extra" of items from get_menu if they have one.'],
                'labels' => ['type' => 'object', 'description' => 'Optional {"<lang>": {"<page id>": "Menu label"}}; an empty label uses the page title'],
            ], ['menu']),
            self::def('reorder_entries', 'Set the manual order of a collection\'s entries in your draft: give every entry id, first to last. Lists sorted by "order" show them that way.', [
                'collection' => ['type' => 'string'],
                'ids'        => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Entry ids in the order to show them, e.g. ["packer", "machine-operator"]'],
            ], ['collection', 'ids']),
            self::def('save_terms', 'Add, rename, translate, nest or delete terms of a taxonomy (categories, tags) in your draft. Deleted terms are taken off every entry.', [
                'taxonomy' => ['type' => 'string'],
                'terms'    => ['type' => 'object', 'description' => 'Term id => {"<lang>": {"name": "…", "slug"?: "…", "description"?: "…"}, "parent"?: "<term id>", "fields"?: {…}}, e.g. {"company": {"en": {"name": "Company"}, "hu": {"name": "Cég"}}}'],
                'delete'   => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Term ids to delete'],
            ], ['taxonomy']),
            self::def('save_schema', 'Create or change a collection (like a WordPress post type, with its custom fields), a taxonomy (categories, tags) or the field schema of a page template (page_fields) in your draft. The guide in describe_site explains the format. Returns the problems existing entries or pages would have with the new definition.', [
                'kind'       => ['type' => 'string', 'enum' => ['collection', 'taxonomy', 'page_fields']],
                'id'         => ['type' => 'string', 'description' => 'Lowercase id, e.g. news, jobs, topic; for page_fields the template name, e.g. home or service'],
                'definition' => ['type' => 'object', 'description' => 'The whole definition, e.g. {"label": {"en": "News"}, "base": "news", "template": "news-item", "sort": "-date", "taxonomies": ["topic"], "fields": {"date": {"type": "date", "required": true, "translate": false}, "lead": "textarea", "body": "rich"}}'],
            ], ['kind', 'id', 'definition']),
            self::def('get_site_update', 'Read-only. Details of one published update from list_site_updates: who submitted and published it, and each changed file in plain words (page title and language, the fields that changed, old → new). Set diff to true for line diffs.', [
                'id'   => ['type' => 'string', 'description' => 'Update id from list_site_updates, e.g. 20261126-101500-123456, or "latest"'],
                'path' => ['type' => 'string', 'description' => 'Optional: only this file of the update'],
                'diff' => ['type' => 'boolean', 'description' => 'Include unified line diffs (old → new). Default false.'],
            ], ['id']),
            self::def('report_problem', 'Tell the site owner about something you could not do: no tool for it, a file type or path Lou refuses, or an error you could not get past. '
                . 'It shows up on the Site health page of the admin (and may be emailed to the site\'s developer). Use it when you give up on part of a task or have to work around Lou, '
                . 'not for mistakes you can fix yourself. Never put personal data, passwords or keys in it.', [
                'what'    => ['type' => 'string', 'description' => 'What you were trying to do, in a sentence or two, e.g. "Add the Inter font files the new design needs"'],
                'blocker' => ['type' => 'string', 'description' => 'What stopped you: the missing tool or feature, or the error message, e.g. "write_site_file only takes text, and no tool uploads .woff2 files"'],
                'tool'    => ['type' => 'string', 'description' => 'Optional: the tool you tried, e.g. write_site_file'],
            ], ['what', 'blocker']),
        ];
    }

    /** An assistant's note about something it could not do, for the Site health page (Lou\Problems\ProblemLog). */
    private function reportProblem(string $what, string $blocker, ?string $tool): string
    {
        if (trim($what) === '' || trim($blocker) === '') {
            throw new LouException('Say what you were trying to do (what) and what stopped you (blocker).');
        }
        ProblemLog::for($this->app)->record('assistant-report', 'mcp', \Lou\Problems\Redact::line($blocker, 1000), array_filter([
            'note' => \Lou\Problems\Redact::line($what, 1000),
            'tool' => $tool !== null ? (string) preg_replace('/[^A-Za-z0-9_.:-]/', '', substr($tool, 0, 80)) : '',
            'who'  => substr($this->caller, 4),
        ]));
        return 'Thanks. The site owner will see this on the Site health page of the admin. Tell the user what you could not do, too.';
    }

    private static function def(string $name, string $desc, array $props, array $required = []): array
    {
        return ['name' => $name, 'description' => $desc, 'inputSchema' => ['type' => 'object', 'properties' => (object) $props, 'required' => $required, 'additionalProperties' => false]]
            + (in_array($name, self::READ_ONLY, true) ? ['annotations' => ['readOnlyHint' => true]] : []);
    }

    /**
     * Earlier tool names, still accepted but not listed. The file tools were renamed because Copilot Studio
     * routes a tool called read_file to its own built-in file reader ("Error: No file path provided").
     */
    public const OLD_NAMES = [
        'list_files' => 'list_site_files', 'read_file' => 'read_site_file', 'write_file' => 'write_site_file',
        'delete_file' => 'delete_site_file', 'upload_image' => 'upload_site_image',
    ];

    /** The current name of a tool, or null if there is no such tool. */
    public static function resolve(mixed $name): ?string
    {
        if (!is_string($name)) {
            return null;
        }
        $name = self::OLD_NAMES[$name] ?? $name;
        return in_array($name, array_column(self::definitions(), 'name'), true) ? $name : null;
    }

    /** Other names clients use for our parameters (lower-case, without _ or -). */
    private const ALIASES = [
        'path' => ['filepath', 'file', 'filename', 'pathname', 'relativepath', 'name'],
        'content' => ['contents', 'text', 'body', 'data', 'filecontent', 'newcontent'],
        'data_base64' => ['base64', 'database64', 'image', 'imagebase64', 'data', 'content'],
        'filename' => ['name', 'file', 'path'],
        'prefix' => ['folder', 'dir', 'directory', 'path'],
        'summary' => ['message', 'description', 'note'],
        'id' => ['updateid', 'entryid', 'historyid', 'publishid', 'update', 'entry', 'version'],
        'limit' => ['count', 'max', 'maxresults', 'top', 'n', 'number'],
        'since' => ['from', 'after', 'start', 'startdate', 'fromdate', 'date'],
        'diff' => ['diffs', 'includediff', 'includediffs', 'withdiff', 'showdiff', 'details'],
        'collection' => ['collectionid', 'type', 'posttype', 'contenttype'],
        'languages' => ['translations', 'langs'],
        'taxonomy' => ['taxonomyid', 'tax'],
        'definition' => ['schema', 'def', 'config'],
        'offset' => ['skip', 'start'],
    ];

    /**
     * Map what a client sent onto the tool's declared parameters. Clients differ: Copilot Studio and some
     * OpenAPI connectors wrap arguments ({"body": {...}}), send them as a JSON string, or rename them
     * (filePath, file_path, Path). Declared names always win; unknown keys are dropped.
     *
     * @return array<string, mixed>
     */
    public static function normaliseArguments(string $tool, mixed $args): array
    {
        $tool = self::resolve($tool) ?? $tool;
        if (is_string($args)) {
            $args = trim($args) === '' ? [] : json_decode($args, true);
        }
        if (!is_array($args) || ($args !== [] && array_is_list($args))) {
            throw new LouException('The arguments must be a JSON object, e.g. {"path": "content/pages/about/en.json"}. Received: ' . self::shape($args));
        }
        $declared = [];
        foreach (self::definitions() as $d) {
            if ($d['name'] === $tool) {
                $declared = array_keys((array) $d['inputSchema']['properties']);
            }
        }
        if ($declared === []) {
            return [];
        }
        // one wrapper level, e.g. {"arguments": {...}}, {"input": "{...}"}, {"body": {...}}
        if (count($args) === 1 && !array_intersect(array_keys($args), $declared)) {
            $inner = reset($args);
            if (is_string($inner) && str_starts_with(ltrim($inner), '{')) {
                $inner = json_decode($inner, true);
            }
            if (is_array($inner) && $inner !== [] && !array_is_list($inner)) {
                $args = $inner;
            }
        }
        $flat = static fn (string $k): string => strtolower(str_replace(['_', '-', ' '], '', $k));
        $byFlat = [];
        foreach ($args as $k => $v) {
            $byFlat[$flat((string) $k)] ??= $v;
        }
        $out = [];
        foreach ($declared as $p) {
            if (array_key_exists($p, $args)) {
                $out[$p] = $args[$p];
                continue;
            }
            foreach ([$flat($p), ...(self::ALIASES[$p] ?? [])] as $alt) {
                // an alias may not steal a value that belongs to another declared parameter
                if (array_key_exists($alt, $byFlat) && ($alt === $flat($p) || !in_array($alt, array_map($flat, $declared), true))) {
                    $out[$p] = $byFlat[$alt];
                    break;
                }
            }
        }
        foreach ($out as $p => $v) {
            if (is_int($v) || is_float($v)) {
                $out[$p] = (string) $v;
            } elseif (is_array($v) && array_keys($v) === ['value'] && is_string($v['value'])) {
                $out[$p] = $v['value']; // {"value": "..."}
            } elseif (is_array($v) && $p === 'content') {
                // a JSON file sent as an object instead of a string
                $out[$p] = json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
        }
        return $out;
    }

    /** Key names and value types of what a client sent, for error messages (never the values). */
    public static function shape(mixed $args): string
    {
        if (!is_array($args)) {
            return get_debug_type($args);
        }
        if ($args === []) {
            return '{} (no arguments)';
        }
        $parts = [];
        foreach (array_slice($args, 0, 12, true) as $k => $v) {
            $parts[] = json_encode((string) $k, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ': '
                . (is_array($v) ? (array_is_list($v) ? 'array' : 'object {' . implode(', ', array_slice(array_map('strval', array_keys($v)), 0, 8)) . '}') : get_debug_type($v));
        }
        return '{' . implode(', ', $parts) . (count($args) > 12 ? ', …' : '') . '}';
    }

    /** @return string|array result for the assistant */
    public function call(string $name, mixed $rawArgs): string|array
    {
        $name = self::resolve($name) ?? throw new LouException("Unknown tool '$name'");
        $args = self::normaliseArguments($name, $rawArgs);
        $staging = Workspace::draft($this->app, $this->caller);
        $staging->rebase(); // see what others submitted or published meanwhile
        $str = static fn (string $k): string => is_string($args[$k] ?? null) ? $args[$k]
            : throw new LouException("Missing argument '$k' for $name. Send it as {\"$k\": \"...\"} in the tool arguments. Received: " . self::shape($rawArgs));

        $result = match ($name) {
            'describe_site'     => $this->describe($staging),
            'list_site_files'        => $staging->listFiles(is_string($args['prefix'] ?? null) ? $args['prefix'] : ''),
            'read_site_file'         => $staging->read($str('path')),
            'write_site_file'        => $this->write($staging, $str('path'), $str('content')),
            'delete_site_file'       => $this->delete($staging, $str('path')),
            'upload_site_image'      => $this->upload($staging, $str('filename'), $str('data_base64')),
            'upload_site_file'       => $this->uploadFile($staging, $str('filename'), $str('data_base64')),
            'upload_site_font'       => $this->uploadFont($staging, $str('path'), $str('data_base64')),
            'build_preview'     => $this->preview($staging),
            'get_changes'       => $this->changes($staging),
            'submit_for_review' => $this->submit($staging, $str('summary'), self::optional($args, 'keep')),
            'discard_changes'   => $this->discard($staging),
            'list_site_updates' => (new SiteUpdates($this->app, $this->db))->list(SiteUpdates::limit($args['limit'] ?? null),
                SiteUpdates::since(is_string($args['since'] ?? null) ? $args['since'] : null), self::optional($args, 'path')),
            'get_site_update'   => (new SiteUpdates($this->app, $this->db))->get($str('id'), self::optional($args, 'path'), self::flag($args['diff'] ?? false)),
            'list_entries'      => (new EntryTools($staging))->list($args),
            'get_entry'         => (new EntryTools($staging))->get($args),
            'save_entry'        => (new EntryTools($staging))->save($args),
            'delete_entry'      => (new EntryTools($staging))->delete($args),
            'reorder_entries'   => (new EntryTools($staging))->reorder($args),
            'save_terms'        => (new EntryTools($staging))->saveTerms($args),
            'save_schema'       => (new EntryTools($staging))->saveSchema($args),
            'set_visibility'    => $this->setVisibility($staging, $args),
            'list_page_types'   => $this->pageTypes($staging),
            'get_menu'          => $this->getMenu($staging),
            'save_menu'         => $this->saveMenu($staging, $args),
            'create_page'       => $this->pageChange($staging, function (PageMaker $m) use ($args): array {
                $titles = is_array($args['titles'] ?? null) ? array_map('strval', $args['titles'])
                    : throw new LouException('titles must be an object of language => title, e.g. {"titles": {"en": "Summer offer"}, "type": "blank"}');
                $id = $m->create($titles, self::optional($args, 'type'), self::optional($args, 'copy'),
                    is_string($args['parent'] ?? null) ? $args['parent'] : null,
                    is_array($args['slugs'] ?? null) ? array_map('strval', $args['slugs']) : [], self::flag($args['menu'] ?? false), self::optional($args, 'id'));
                return ['id' => $id, 'visibility' => 'hidden', 'files' => array_map(fn ($l) => "content/pages/$id/$l.json", $this->app->config['languages'])];
            }),
            'duplicate_page'    => $this->pageChange($staging, function (PageMaker $m) use ($str): array {
                $id = $m->duplicate($str('id'));
                return ['id' => $id, 'visibility' => 'hidden', 'files' => array_map(fn ($l) => "content/pages/$id/$l.json", $this->app->config['languages'])];
            }),
            'report_problem'    => $this->reportProblem($str('what'), $str('blocker'), self::optional($args, 'tool')),
            'delete_page'       => $this->pageChange($staging, function (PageMaker $m) use ($str, $args): array {
                $m->delete($str('id'), self::optional($args, 'redirect_to') ?? '');
                return ['deleted' => $args['id']];
            }),
            default             => throw new LouException("Unknown tool '$name'"),
        };
        // a heads-up when a person or another assistant works on the same page (never a block: see Content\Presence)
        $page = match ($name) {
            'write_site_file', 'delete_site_file' => Presence::pageOf(PathPolicy::normalise((string) ($args['path'] ?? ''))),
            'get_entry', 'save_entry' => is_string($args['collection'] ?? null) && is_string($args['id'] ?? null) ? $args['collection'] . '/' . $args['id'] : null,
            default => null,
        };
        if ($page !== null && ($others = $this->othersOn($page)) !== []) {
            $note = 'Heads-up: ' . implode(' ', $others) . ' Nothing is locked and you can go on: changes to different values are combined. '
                . 'If you both change the same value, whoever submits second has to choose which to keep, so tell the user.';
            $result = is_array($result) ? $result + ['others_working_here' => $note] : $result . "\n" . $note;
        }
        if (!in_array($name, self::READ_ONLY, true)) {
            $this->db->audit('llm', $name, isset($args['path']) ? (string) $args['path']
                : (isset($args['collection']) ? $args['collection'] . (isset($args['id']) ? '/' . $args['id'] : '') : ($args['taxonomy'] ?? $args['id'] ?? null)), $this->caller);
        }
        return $result;
    }

    /** @return list<string> one sentence per person or assistant (not this one) working on $page */
    private function othersOn(string $page): array
    {
        $out = [];
        foreach ((new Presence($this->app, time()))->onPage($page, $this->caller) as $p) {
            $who = str_starts_with($p['owner'], 'llm:') ? substr($p['owner'], 4) . ' (an assistant)' : (string) preg_replace('/^user:/', '', $p['owner']);
            $out[] = match (true) {
                $p['at'] !== null && $p['changes'] > 0 => "$who has this page open in the editor and has changes to it that aren't submitted yet.",
                $p['at'] !== null => "$who has this page open in the editor.",
                default => "$who has changes to this page in their draft that aren't submitted yet.",
            };
        }
        return $out;
    }

    /** @return array<string, list<array{who: string, editing_now: bool, unsubmitted_files: int}>> page id => others working on it */
    private function othersByPage(): array
    {
        $out = [];
        foreach ((new Presence($this->app, time()))->others($this->caller) as $page => $people) {
            foreach ($people as $p) {
                $out[(string) $page][] = ['who' => str_starts_with($p['owner'], 'llm:') ? substr($p['owner'], 4) . ' (assistant)' : (string) preg_replace('/^user:/', '', $p['owner']),
                    'editing_now' => $p['at'] !== null, 'unsubmitted_files' => $p['changes']];
            }
        }
        return $out;
    }

    private const READ_ONLY = ['describe_site', 'list_site_files', 'read_site_file', 'get_changes', 'list_site_updates', 'get_site_update',
        'list_entries', 'get_entry', 'list_page_types', 'get_menu'];

    /** A value for a conflict message: JSON, cut to 200 characters. */
    private static function short(mixed $v): string
    {
        $s = $v === null ? '(removed)' : (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return mb_strlen($s) > 200 ? mb_substr($s, 0, 199) . '…' : $s;
    }

    private static function optional(array $args, string $key): ?string
    {
        return is_string($args[$key] ?? null) && trim($args[$key]) !== '' ? $args[$key] : null;
    }

    /** true, "true", "yes", "1", 1 → true; anything else → false */
    private static function flag(mixed $v): bool
    {
        return $v === true || (is_string($v) && in_array(strtolower(trim($v)), ['true', 'yes', '1', 'on', 'y'], true));
    }

    private function write(Workspace $s, string $path, string $content): string
    {
        PathPolicy::checkAssistantWrite(PathPolicy::normalise($path));
        $s->write($path, $content);
        $notes = PathPolicy::normalise($path) === CustomCss::FILE ? CustomCss::warnings($content) : [];
        return "Saved $path to your draft. Call build_preview to check the result."
            . ($notes !== [] ? "\nCheck the CSS: " . implode(' ', $notes) : '');
    }

    private function delete(Workspace $s, string $path): string
    {
        PathPolicy::checkAssistantWrite(PathPolicy::normalise($path));
        $s->delete($path);
        return "Deleted $path from your draft.";
    }

    private function upload(Workspace $s, string $filename, string $b64): array
    {
        $bytes = base64_decode($b64, true);
        if ($bytes === false) {
            throw new LouException('data_base64 is not valid base64');
        }
        $s->open();
        $tmp = $this->app->varDir . '/.upload-' . bin2hex(random_bytes(4));
        Fs::write($tmp, $bytes);
        try {
            $img = (new ImageProcessor((int) ($this->app->config['admin']['image_max_width'] ?? 1920)))->process($tmp, $filename, $s->siteDir());
            $s->touch();
        } finally {
            @unlink($tmp);
        }
        return $img + ['note' => 'Use {"src": "' . $img['src'] . '", "alt": "…", "width": ' . $img['width'] . ', "height": ' . $img['height'] . '} in an image field.'];
    }

    private function uploadFile(Workspace $s, string $filename, string $b64): array
    {
        $bytes = base64_decode($b64, true);
        if ($bytes === false) {
            throw new LouException('data_base64 is not valid base64');
        }
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $kind = in_array($ext, Fields::VIDEO_TYPES, true) ? 'video' : 'file';
        $s->open();
        $tmp = $this->app->varDir . '/.upload-' . bin2hex(random_bytes(4));
        Fs::write($tmp, $bytes);
        try {
            $file = (new FileUpload())->process($tmp, $filename, $s->siteDir(), $kind);
            $s->touch();
        } finally {
            @unlink($tmp);
        }
        return $file + ['note' => $kind === 'video'
            ? 'Use {"src": "' . $file['src'] . '"} in a video field (add "poster": {"src": …} with an image from upload_site_image).'
            : 'Use {"src": "' . $file['src'] . '", "label": "…", "size": ' . $file['size'] . '} in a file field.'];
    }

    private function uploadFont(Workspace $s, string $path, string $b64): array
    {
        $bytes = base64_decode($b64, true);
        if ($bytes === false) {
            throw new LouException('data_base64 is not valid base64');
        }
        $s->writeFont($path, $bytes);
        $path = PathPolicy::normalise($path);
        return ['path' => $path, 'size' => strlen($bytes), 'note' => "Saved $path to your draft. Point an @font-face src at it, then call build_preview to check the result."];
    }

    private function preview(Workspace $s): array
    {
        $problems = $s->validate();
        if ($problems) {
            return ['ok' => false, 'problems' => $problems];
        }
        $p = (new Previews($this->app))->stable('draft', 'draft:' . $this->caller, $this->caller);
        $url = ($this->siteUrl ?: $this->app->siteUrl()) . Previews::urlPrefix($this->app, $p['token']) . '/';
        if ($s->exists()) {
            $s->recordPreview($url, $p['result']);
        }
        return [
            'ok'        => true,
            'url'       => $url,
            'pages'     => $p['result']['pages'],
            'warnings'  => $p['result']['warnings'],
            'redirects' => $p['result']['redirects'],
            'seo'       => $p['result']['seo'] ?? [],
            'note'      => 'Share this link with the user. Nothing is live until your draft is submitted to staging and published.',
        ];
    }

    private function changes(Workspace $s): array
    {
        if (!$s->hasChanges()) {
            return ['changes' => false, 'note' => 'Your draft has no changes. write_site_file starts one.'];
        }
        return ['changes' => true, 'files' => $s->changes(), 'diffs' => $s->diffs(),
            'problems' => $s->validate(), 'conflicts' => $s->conflicts()];
    }

    private function submit(Workspace $s, string $summary, ?string $keep = null): array
    {
        if (!$s->hasChanges()) {
            throw new LouException('There are no changes to submit');
        }
        if (trim($summary) === '') {
            throw new LouException('Write a short summary for the reviewer');
        }
        // a draft started before custom code became read-only for assistants may still change it: never submit that
        $blocked = array_values(array_intersect($s->changedFiles(), PathPolicy::ASSISTANT_READ_ONLY));
        if ($blocked) {
            $s->revert($blocked);
            if (!$s->hasChanges()) {
                throw new LouException('Your draft only changed files assistants may not change (' . implode(', ', $blocked) . '). Those changes were undone; there is nothing to submit.');
            }
        }
        if (in_array($keep, [JsonMerge::MINE, JsonMerge::THEIRS], true)) {
            $choices = [];
            foreach ($s->conflictDetails() as $c) {
                $choices[$c['path']] = $c['fields'] === null ? $keep : array_fill_keys(array_column($c['fields'], 'path'), $keep);
            }
            $s->resolve($choices);
            if (!$s->exists()) {
                return ['ok' => true, 'submitted' => [], 'note' => 'Nothing of yours was left after keeping their version, so nothing was submitted.'];
            }
        }
        $conflicts = $s->conflictDetails();
        if ($conflicts) {
            $lines = [];
            foreach ($conflicts as $c) {
                if ($c['fields'] === null) {
                    $lines[] = $c['path'] . ' (the whole file)';
                    continue;
                }
                foreach ($c['fields'] as $f) {
                    $lines[] = $c['path'] . ' ' . $f['path'] . ': theirs ' . self::short($f['theirs']) . ', yours ' . self::short($f['mine']);
                }
            }
            throw new LouException('Someone else submitted a different version of the same values since you started (their other changes '
                . 'are already combined with yours). Nothing was submitted. Show these to the user, ask which to keep, then call '
                . 'submit_for_review again with keep "mine" or "theirs":', $lines);
        }
        $files = $s->apply();
        $previews = new Previews($this->app);
        $previews->revokeSource('draft:' . $this->caller);
        $base = $this->siteUrl ?: $this->app->siteUrl();
        $p = $previews->submitted($this->caller, $summary, $files, $base, $this->caller);   // the reviewer finds the preview ready
        return ['ok' => true, 'submitted' => $files, 'review_url' => ((new \Lou\Admin\AdminAccess($this->app))->origin() ?: $base) . $this->app->adminPath() . '?r=review',
            'preview_url' => $p ? rtrim($base, '/') . Previews::urlPrefix($this->app, $p['token']) . '/' : null,
            'note' => 'Your changes are on staging. Ask the user to open the review page, check the preview and publish.'
                . ($blocked ? ' Your changes to ' . implode(', ', $blocked) . ' were left out: assistants may not change custom code.' : '')];
    }

    /** set_visibility: ContentStore::setVisibility() in the assistant's draft. */
    private function setVisibility(Workspace $s, array $args): array
    {
        $ids = is_string($args['ids'] ?? null) ? [$args['ids']] : $args['ids'] ?? $args['id'] ?? null;
        $ids = is_string($ids) ? [$ids] : $ids;
        if (!is_array($ids) || $ids === [] || array_filter($ids, fn ($i) => !is_string($i)) !== []) {
            throw new LouException('ids must be a list of page ids and entry ids ("<collection>/<id>"), e.g. {"ids": ["jobs/sales-manager"], "visibility": "hidden"}');
        }
        $vis = Visibility::parse($args['visibility'] ?? null) ?? throw new LouException('visibility must be "live", "unlisted" or "hidden"');
        $langs = isset($args['languages']) ? array_values(array_map('strval', (array) $args['languages'])) : null;
        $s->open();
        try {
            $changed = (new ContentStore($s->app()))->setVisibility(array_values($ids), $vis, $langs);
            if ($changed !== []) {
                $s->touch();
            }
        } finally {
            if (!$s->hasChanges()) {
                $s->discard();
            }
        }
        return ['ok' => true, 'changed' => $changed, 'visibility' => $vis,
            'next' => $changed === [] ? 'Nothing changed: they were already like that.' : 'Call build_preview to check it, then submit_for_review. It changes on the live site once a person publishes it.'];
    }

    /** list_page_types: PageMaker::types() and the pages of the assistant's draft. */
    private function pageTypes(Workspace $s): array
    {
        $app = $s->app();
        $site = Site::load($app);
        $lang = $app->config['default_language'];
        $pages = [];
        foreach ($site->allPages() as $p) {
            if ($p->lang === $lang && $p->kind === Page::KIND_PAGE) {
                $pages[] = ['id' => $p->id, 'title' => $p->title, 'parent' => $p->parent, 'template' => $p->template]
                    + ($p->visibility !== Visibility::LIVE ? ['visibility' => $p->visibility] : []);
            }
        }
        return ['types' => (new PageMaker($app))->types(), 'pages' => $pages];
    }

    /** get_menu: ContentStore::menu() with titles, labels and visibility. */
    private function getMenu(Workspace $s): array
    {
        $app = $s->app();
        $site = Site::load($app);
        $default = $app->config['default_language'];
        $seen = [];
        $walk = function (array $items) use (&$walk, $site, $default, &$seen): array {
            $out = [];
            foreach ($items as $i) {
                $seen[$i['page']] = true;
                $page = $site->page($i['page'], $default);
                $labels = [];
                foreach ($site->translations($i['page']) as $lang => $p) {
                    $labels[$lang] = $p->menuLabel;
                }
                $out[] = ['page' => $i['page'], 'title' => $page?->title ?? $i['page'], 'labels' => $labels]
                    + ($page !== null && $page->visibility !== Visibility::LIVE ? ['visibility' => $page->visibility] : [])
                    + ($i['extra'] !== [] ? ['extra' => $i['extra']] : [])
                    + ($i['children'] !== [] ? ['children' => $walk($i['children'])] : []);
            }
            return $out;
        };
        $menu = $walk((new ContentStore($app))->menu());
        $outside = [];
        foreach ($site->allPages() as $p) {
            if ($p->kind === Page::KIND_PAGE && $p->lang === $default && $p->id !== Page::NOT_FOUND && !isset($seen[$p->id])) {
                $outside[] = ['page' => $p->id, 'title' => $p->title] + ($p->visibility !== Visibility::LIVE ? ['visibility' => $p->visibility] : []);
            }
        }
        return ['menu' => $menu, 'not_in_menu' => $outside];
    }

    /** save_menu: ContentStore::setMenu() and menu labels in the assistant's draft. */
    private function saveMenu(Workspace $s, array $args): array
    {
        $norm = function (mixed $items) use (&$norm): array {
            if (!is_array($items)) {
                throw new LouException('menu must be a list of page ids or {"page": "<id>", "children": [...]}, e.g. {"menu": ["home", {"page": "services", "children": ["consulting"]}]}');
            }
            return array_map(fn ($i) => is_string($i) ? ['page' => $i, 'children' => [], 'extra' => []]
                : ['page' => (string) ($i['page'] ?? ''), 'children' => $norm($i['children'] ?? []), 'extra' => is_array($i['extra'] ?? null) ? $i['extra'] : []],
                array_values($items));
        };
        $menu = $norm($args['menu'] ?? null);
        $labels = is_array($args['labels'] ?? null) ? $args['labels'] : [];
        $s->open();
        try {
            $c = new ContentStore($s->app());
            $c->setMenu($menu);
            foreach ($labels as $lang => $byPage) {
                foreach (is_array($byPage) ? $byPage : [] as $id => $label) {
                    $c->setMeta((string) $id, (string) $lang, ['menu_label' => (string) $label], false);
                }
            }
            $s->touch();
        } finally {
            if (!$s->hasChanges()) {
                $s->discard();
            }
        }
        return ['ok' => true, 'next' => 'Call build_preview to check it, then submit_for_review. It changes on the live site once a person publishes it.'];
    }

    /** create_page, duplicate_page, delete_page: a PageMaker change in the assistant's draft. */
    private function pageChange(Workspace $s, \Closure $fn): array
    {
        $s->open();
        try {
            $result = $fn(new PageMaker($s->app()));
            $s->touch();
        } finally {
            if (!$s->hasChanges()) {
                $s->discard();
            }
        }
        return ['ok' => true] + $result + ['next' => 'Call build_preview to check it, then submit_for_review. It changes on the live site once a person publishes it.'];
    }

    private function discard(Workspace $s): string
    {
        $s->discard();
        (new Previews($this->app))->revokeSource('draft:' . $this->caller);
        return 'Your draft was discarded.';
    }

    private function describe(Workspace $s): array
    {
        $app = $s->app();
        try {
            $site = Site::load($app);
            $pages = [];
            foreach ($site->allPages() as $p) {
                if ($p->kind === \Lou\Content\Page::KIND_PAGE) {
                    $pages[] = ['id' => $p->id, 'lang' => $p->lang, 'url' => $site->path($p->id, $p->lang), 'template' => $p->template, 'title' => $p->title]
                        + (isset($p->data['list']) ? ['list' => $p->data['list']] : [])
                        + ($p->visibility !== Visibility::LIVE ? ['visibility' => $p->visibility] : []);
                }
            }
            $c = $site->collections();
            foreach ($c->collections() as $col) {
                $collections[$col->id] = ['label' => $col->label, 'base' => $col->base, 'template' => $col->base !== null ? $col->template : null,
                    'sort' => $col->sort, 'taxonomies' => $col->taxonomies, 'fields' => $col->fields->defs]
                    + ($col->feed > 0 ? ['feed' => $col->feed] : []) + ($col->schema !== null ? ['schema' => $col->schema] : []) + [
                    'entries' => array_map(fn ($l) => count($c->entries($col->id, $l)), array_combine($site->languages(), $site->languages()))];
            }
            foreach ($c->taxonomies() as $tax) {
                $taxonomies[$tax->id] = ['label' => $tax->label, 'base' => $tax->base, 'archive' => $tax->archive, 'nested' => $tax->nested,
                    'terms' => array_map(fn ($l) => array_map(fn ($t) => $t->name, $c->terms($tax->id, $l)), array_combine($site->languages(), $site->languages()))];
            }
            $pageFields = array_map(fn ($f) => $f->defs, $c->allPageFields());
            $siteError = null;
        } catch (LouException $e) {
            $pages = [];
            $siteError = $e->getMessage();
        }
        $templates = array_map(fn ($f) => substr($f, 10), array_values(array_filter($s->listFiles('templates'), fn ($f) => str_ends_with($f, '.php'))));
        return [
            'site'          => $app->config['name'],
            'languages'     => $app->config['languages'],
            'default_language' => $app->config['default_language'],
            'pages'         => $pages,
            'collections'   => $collections ?? [],
            'taxonomies'    => $taxonomies ?? [],
            'page_fields'   => $pageFields ?? [],
            'templates'     => $templates,
            // what the enabled plugins add (Forms: the forms and their fields), and their part of the guide
            ...$this->pluginDescription($app),
            'site_error'    => $siteError,
            'draft'         => $s->hasChanges() ? ['files' => $s->changes(), 'conflicts' => $s->conflicts()] : null,
            'staging'       => Workspace::staging($this->app)->exists() ? Workspace::staging($this->app)->meta()['submissions'] : null,
            // a publish someone started and left unfinished: the live site waits for a person to press Continue
            'unfinished_publish' => SiteUpdates::unfinished($this->app),
            // people and other assistants on a page now or with unsubmitted changes to it: work elsewhere first if you can
            'others_working_on' => (object) $this->othersByPage(),
            'guide'         => self::GUIDE . $this->pluginGuides(),
        ];
    }

    /** describe_site keys from the enabled plugins: enabled_plugins, and Forms' forms. @return array<string, mixed> */
    private function pluginDescription(App $app): array
    {
        $plugins = Plugins::of($this->app);
        $out = ['enabled_plugins' => array_keys($plugins->active())];
        if ($plugins->isActive('forms')) {
            $out['forms'] = array_map(fn ($f) => array_keys((array) ($f['fields'] ?? [])), (array) ($app->config['forms'] ?? []));
        }
        foreach ($plugins->registry()->describers() as $id => $fn) {
            if ($id === 'forms') {
                continue;   // its forms are above, with their fields (from the draft's config)
            }
            try {
                $ctx = $plugins->context($id);
                $out += $ctx !== null ? (array) $fn($ctx) : [];
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    /** The enabled plugins' parts of the guide (Registry::guide()). */
    private function pluginGuides(): string
    {
        $out = '';
        foreach (Plugins::of($this->app)->registry()->guides() as $id => $file) {
            if (is_file($file)) {
                $out .= "\n\n## Plugin: $id\n" . trim((string) file_get_contents($file)) . "\n";
            }
        }
        return $out;
    }

    private const GUIDE = <<<'MD'
        # How this Lou site works

        Everything you change goes to your own draft (a private copy of the site). Others' drafts are separate.
        others_working_on (describe_site) lists pages that people or other assistants have open or have unsubmitted changes to.
        Nothing is locked, but tell the user before changing those pages: if you both change the same value, whoever submits second has to choose which to keep.
        Workflow: describe_site → read_site_file → write_site_file (repeat) → build_preview (fix problems) → share the preview URL
        with the user → submit_for_review with a short summary. That puts your changes on staging, where a person
        reviews everything and publishes it. Nothing goes live before that.

        To see what changed on the site before (when, what, who submitted and who published it): list_site_updates,
        then get_site_update with an id (diff: true for line diffs). Both are read-only.
        If describe_site shows unfinished_publish, someone started a publish in the admin and left before it finished:
        the live site has not changed yet. Tell the user to press Continue on the notice in the admin; don't submit again.

        ## Files (paths relative to site/)
        - content/pages/<page-id>/<lang>.json : one file per page and language. Keys: slug, title, menu_label, description,
          template, parent (page id, optional), fields (object: the editable content), and optionally seo_title (the whole
          <title>, otherwise config seo.title_pattern applies), noindex (true hides the page from search engines and the
          sitemap), search (false leaves it out of the site search), share_image (/assets/ path of the social share image, otherwise the first image field is used).
          The page id (folder name) is stable; slugs are per language. "home" is the root, "not-found" the 404 page.
          Every page should exist in every language. visibility: "unlisted" (reachable by its address, but not in the menu,
          lists, search or sitemap) or "hidden" (not on the live site; its address redirects to the parent until it is shown
          again). Change it with set_visibility rather than by hand; child pages follow their parent.
          Add pages with create_page (from a page type or a copy; they start hidden), copy one with duplicate_page and
          remove one with delete_page (it writes the redirects); they also fix the menu and redirects for you.
        - page-types/<type>.json : what people can start a new page from in the admin and create_page: {"label": "Job ad"
          or {"en": …, "hu": …}, "help"?: …, "template": "job", "parent"?: "careers", "menu"?: false, "fields"?: {…starter
          fields} or "copy"?: "<page id>"}. Without page types a site offers a blank page (template "page").
        - collections/<id>.json, taxonomies/<id>.json, content/entries/…, content/terms/… : collections (posts, jobs, products, team…),
          taxonomies (categories, tags) and custom fields. See "Collections" below; use the entry tools rather than writing these by hand.
        - content/site/<lang>.json   : global content (company name, address, footer…). Plain text values, nested one level
                                       at most, show on the admin's Site details page. An object with "src" (e.g.
                                       "logo": {"src": "/assets/img/logo.png", "alt": "…", "width": 200, "height": 60}) is a
                                       shared image that editors can replace there.
        - content/strings/<lang>.json: UI strings used by templates ($v->t('key')) and forms
        - menu.json                  : menu structure as page ids, e.g. ["home", {"page": "services", "children": ["consulting"]}].
                                       Read and change it with get_menu and save_menu (they also set menu labels).
                                       Editors can also change it on the admin's Menu page (order, submenus, which pages are in it).
        - templates/*.php, templates/partials/*.php : plain PHP templates
        - assets/                    : css, js, images, fonts (referenced via $v->asset('css/site.css')). Upload fonts with upload_site_font.
        - config.php                 : site settings and form definitions (no secrets)
        - redirects.json             : managed automatically when slugs change; add manual entries if needed
        - code.json                  : admin code for the live site, {"head": html, "body": html, "csp": {"connect-src": ["https://…"]}};
                                       head/body go before </head> and </body> (analytics, tag managers). Read-only for you:
                                       only an administrator can change it, in the admin under Settings → Custom code.
        - custom.css                 : site-wide CSS (Admin → Theme → Custom CSS), linked on every page after the theme's own
                                       stylesheets, also in previews. Not part of the theme: theme switches keep it. Good for
                                       small design tweaks; plain CSS only, no HTML tags. Files from other sites are blocked by
                                       the CSP, so use /assets/ addresses. Bigger or theme-wide changes belong in assets/.

        ## Collections, taxonomies and custom fields
        A collection is a list of entries of one kind (news, jobs, products, team members), like a WordPress post type. Its
        definition, collections/<id>.json (write it with save_schema), holds:
          label / singular (text or {"en": …, "hu": …}), base (page id: entries are built at /<base page URL>/<entry slug>/ with
          the "template"; leave base out for entries that are only listed, e.g. testimonials), sort ("-date", "title", "order"
          or a field, - = descending), taxonomies (ids), search (false keeps entries out of the site search), feed (true or a
          number: an Atom feed of the newest entries at /<base page URL>/feed.xml, linked from the list and entry pages), schema
          ("Article", "NewsArticle" or "BlogPosting": Article structured data on entry pages, dated by the sort field or the first
          date field; an entry field "author" linking to another collection names the author), and
          fields: name => {"type", "label"?, "help"?, "required"?, "translate"?, …}. Types: text, textarea, rich, number (min, max,
          step), date (2026-12-31), datetime, boolean, select ("options": ["a", "b"] or {"a": {"en": "A"}}, "multiple"), image
          ({src, alt}; "ratio": "16:9" = the shape the design shows it at, so editors are offered a crop to it), gallery, link ({page} or {href} + label), url, email, entry ("collection": id, "multiple"), list ("fields"
          for its rows, "min", "max"), group (one object with its own "fields", e.g. hero: {title, image}), video ({src: an mp4/webm/ogv/mov
          under /assets/, poster?: {src}}), file ({src: a pdf, office file, csv, zip or audio file under /assets/, label?}; "accept":
          ["pdf"] limits the types), oembed ({url: a YouTube, Vimeo, Spotify or SoundCloud address, title?}, or just the address;
          "providers": ["youtube", "vimeo"] limits them), html (markup with a wider allow-list than rich: div, section, figure, tables,
          picture, video, class/id/aria-*/data-*; scripts, styles, iframes, forms and event handlers are removed). "translate": false = the same in every language (date, price, photo): kept once in shared.json.
          A string is a shortcut: "body": "rich".
        Entries: content/entries/<collection>/<id>/<lang>.json ({slug, title, description, fields, seo_title?, noindex?}) and
        shared.json ({fields, terms, order, visibility?}). Use list_entries, get_entry, save_entry (merges what you send), delete_entry and
        reorder_entries (manual order: all ids first to last; entries without an order go last). To take an entry off the site
        for now (a filled job position, a sold-out product), hide it with set_visibility instead of deleting it: lists, feeds
        and the search leave it out, and showing it again brings it back as it was. $v->entries() never returns hidden
        entries, and unlisted ones only with unlisted: true.
        The base page lists them: give it "list": {"collection": "news", "per_page": 10, "sort"?: "-date" | "title" | "order"}
        (editors can change the sort in the page editor) and its template uses $v->entries() and
        $v->pagination(); pages 2+ are built at /<base>/page/2/ (word from the string pagination.path).
        Taxonomies, taxonomies/<id>.json: label, base (page id) + path (text or per language): each term with entries gets a
        page at /<base>/<path>/<term slug>/ rendered with templates/term-<id>.php or term.php ($v->term(), $v->entries());
        archive: false skips those pages; nested: true allows parent terms; per_page; fields for terms. Terms per language in
        content/terms/<id>/<lang>.json, written with save_terms; entries name them by id in terms: {"topic": ["company"]}.
        Page fields: fields/<template>.json ({"fields": {…}}, written with save_schema kind page_fields) gives the pages that use
        that template the same kind of field schema. Their fields are checked like entries (missing required fields and wrong
        types stop the build; fields not in the schema are kept and reported), and editors get a form for them. Optional.
        Check templates with build_preview: a missing template or a schema problem is reported there.

        ## Template helper $v (output is escaped unless noted)
        $v->layout('layout'), $v->content(), $v->partial('name', [vars])
        $v->text('hero.title'), $v->html('body') (sanitised rich text), $v->field('features', []) (raw value for loops), $v->has('x')
        $v->image('hero.image', class: 'x', lazy: true, ratio: '16:9' = the shape the design shows it at, so editors get a crop to it), $v->video('clip'), $v->file('price_list', text: 'Download') with $v->fileType()
        and $v->fileSize() ("PDF", "1.4 MB"), $v->embed('trailer') (click-to-load player: nothing loads from the provider until
        clicked; style .embed, .embed-link, .embed-play, .embed-frame), $v->markup('snippet') (an html field), $v->editable('path', 'text'|'html') (marks inline-editable elements)
        $v->url('page-id'), $v->asset('path'), $v->t('key', ['name' => 'value']), $v->global('company')
        $v->editableGlobal('footer') (marks the element that shows a site text, so editors can click it), $v->globalImage('logo', class: 'x')
        (<img> of a shared image, editable in the editor), $v->hasGlobal('logo'). Mark header and footer texts and images this way.
        $v->menu() (items: label, url, active, children), $v->children() (child pages: id, title, url, description, raw fields; sorted by "order"), $v->alternates() (language switcher), $v->scripts()
        $v->head() (in the layout's <head>: <title>, meta description, canonical, hreflang, robots, Open Graph, JSON-LD)
        $v->search() (site search box, e.g. in the header; static index, no server code), $v->searchResults() (all results, in a
        page whose "template" is "search"). Texts: search.* strings. data-search="off" on an element keeps its text out of the index.
        Collections: $v->entries('news', limit: 3, term: 'topic:company', sort: '-date', where: ['featured' => true]) (anywhere;
        without arguments on a list or term page: the entries of the current page), each {id, collection, title, url, description,
        fields (raw), terms: {topic: [{id, name, url}]}}; $v->pagination() ({current, total, prev, next, pages: [{n, url, current}]});
        $v->terms('topic') (the entry's terms; true as 2nd argument: all terms with count), $v->term() (on a term page),
        $v->entry('author') / $v->related('authors') (linked entries), $v->prev(), $v->next(), $v->date('date', 'long'|'short'|'iso').
        In an entry's template the usual $v->text('lead'), $v->html('body'), $v->editable('lead') work on its fields.
        $v->lang(), $v->title() (page title, e.g. for an <h1>), $v->metaTitle(), $v->description(), $v->e($string)
        Plugins (enabled_plugins in describe_site) add their own helpers as $v-><plugin>->…: see their parts of this guide below.

        ## Rules
        - Templates may only use $v, plain variables, loops/conditions and simple string/array functions. No I/O, no superglobals,
          no include/eval/new/static calls. write_site_file rejects anything else.
        - Mark every client-editable text with $v->editable(...) so clients can change it in the admin themselves.
        - Link pages with $v->url('page-id'), never hard-coded paths; inside rich text and html fields write
          <a href="page:contact"> (each language gets that page's address when the page is built). Put user-facing text in
          content or strings files, in every language.
        - Rich text: wrap text in <p>, use <h2>/<h3>, <ul>/<ol>, <b>/<i> and links. Editors get headings and lists only when
          $v->editable('body', 'html') is on an element that can hold paragraphs (a <div>, not a <p> or a heading).
        - Keep pages fast and accessible: semantic HTML, alt texts, no external scripts or fonts unless asked.
        - Search engines: one <h1> per page, a description of 50-160 characters, titles under about 60 characters.
          build_preview lists what to improve under "seo".
        - If you can't do part of what you were asked because Lou has no way to do it (no tool, a refused file type or path),
          say so to the user and call report_problem, so the site owner sees it. Don't work around it in ways that break the rules.
        MD;
}
