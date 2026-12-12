# Lou: specification

Status: describes Lou 0.11 (2026-12-10). The code is public on GitHub at
[Lou-CMS/Lou](https://github.com/Lou-CMS/Lou).

## 1. What Lou is

Lou is a static-first CMS for small corporate websites. It is built for
sites that are mostly content and have very little interaction.

- Every public page is **pre-built static HTML**. A page view runs no PHP and
  touches no database.
- A **handful of small PHP endpoints** cover the interactive bits: contact
  forms, newsletter sign-up, and (behind auth) the admin and the LLM bridge.
- **Clients edit content** (text, images) in a light inline editor.
- **Structure and design** (layout, templates, menus, styles) change through
  an **LLM chat session** of the client's choice. Every change lands in a
  staging copy with a preview link and goes live only after a human approves
  it.
- It runs on **plain shared PHP hosting** (PHP 8.3–8.6, FTP/SSH). There's no Node,
  no build server, no framework, and no database server.

### Non-goals

- Running a generic application platform, a shop, user accounts for site
  visitors, or comments.
- Competing with WordPress's plugin ecosystem. Extensions are code, and an
  LLM writes most of them.
- Running per-request templating in production.

## 2. Principles

1. **Static by default.** Anything that can be computed at build time is.
2. **Small attack surface.** The web root holds static files and a few
   single-purpose endpoint files. Core code, content, config and data live
   outside the web root.
3. **No framework, no required dependencies.** It uses plain PHP (8.3–8.6) with a
   PSR-4 autoloader. Composer is optional and only for dev tooling.
4. **Files are the source of truth.** Content and templates are plain files
   that diff well, so Git is a natural (but optional) history layer.
5. **Humans approve, LLMs propose.** No LLM change reaches the live site
   without an explicit approval.

## 3. Layout on disk

```
lou/                      ← repository / install root (NOT web-accessible)
├── lou                   ← CLI: php lou build | serve | …
├── src/                  ← Lou core (namespace Lou\)
├── vendor-bundled/       ← bundled single libraries (PHPMailer), no Composer needed
├── plugins/              ← installed official plugins, e.g. plugins/forms (see 8.6); in the repository
│                           their source, in release zips copies under starters/plugins/
├── stubs/                ← files copied verbatim into every build
│   ├── .htaccess         ← security headers, caching, PHP lockdown (+ generated redirects)
│   └── _lou/             ← the endpoint folder (see 7): admin.php, mcp.php, oauth.php, error.css,
│                           the admin's and editor's CSS/JS, its own .htaccess, and enabled plugins'
│                           stubs and files (Forms: submit.php, forms.js; see 8.6)
├── site/                 ← THE SITE (what clients and LLMs change)
│   ├── config.php        ← site settings, languages, forms (no secrets)
│   ├── menu.json         ← menu structure (page ids only)
│   ├── redirects.json    ← old URL → page id / URL, maintained automatically
│   ├── code.json         ← admin code for <head> / before </body> (analytics), optional
│   ├── custom.css        ← site-wide CSS after the theme's (Theme → Custom CSS), optional
│   ├── content/
│   │   ├── site/<lang>.json      ← global content per language: company info, footer
│   │   ├── strings/<lang>.json   ← UI strings ("Read more", form labels, errors)
│   │   └── pages/<page-id>/<lang>.json   ← one folder per page, one file per language
│   ├── page-types/       ← what new pages can start from (label, template, starter fields), optional
│   ├── templates/        ← plain PHP templates + partials
│   └── assets/           ← css, js, images, fonts
├── var/                  ← runtime data (gitignored)
│   ├── lou.sqlite        ← submissions, subscribers, rate limits, audit log, OAuth clients/grants
│   ├── settings.json     ← server settings an assistant can't change: site address, endpoint_dir,
│   │                       admin_slug, csp, require_2fa, indexnow, admin language
│   ├── secrets.json      ← SMTP settings saved in the admin (0600)
│   ├── users.json        ← admin users: password hashes, roles, 2FA, preferences (0600)
│   ├── tokens.json       ← bridge token hashes
│   ├── drafts/<owner>/   ← each person's and assistant's draft of site/
│   ├── staging/          ← the shared next version of site/, waiting for review
│   ├── history/<id>/     ← before/after copies of every file each publish changed
│   ├── undo/             ← the editor's undo/redo steps
│   ├── themes/<id>/      ← stored themes (theme library)
│   ├── builds/           ← build history + URL manifests, for rollback and redirects
│   └── backups/          ← single-file backups (scheduled + manual)
├── .env.php              ← secrets: API keys, captcha secrets, webhook URLs, update switches, admin_slug (gitignored)
└── public/               ← BUILD OUTPUT = web root (gitignored)
```

On KeyHelp (or any panel) the domain's document root points at `lou/public`.
If a host can't change the document root, Lou sits in a sibling directory
and builds into `public_html` (`output_dir` set to it, `'output_swap' =>
'contents'`): instead of renaming the whole folder, each build swaps in only
the top-level entries Lou wrote last time (listed in `var/output.json`), so
the host's own files stay. Foreign files a build must replace are moved to
`var/replaced/<build>/`. Hosting-panel blocks (`# BEGIN … # END …`) in the
document root's `.htaccess` are carried over to every build.

## 4. Content model

### Pages and stable ids

Each page is a **folder** named after its **stable page id**, with one JSON
file per language:

```
site/content/pages/about/en.json
site/content/pages/about/hu.json
```

```json
{
  "slug": "about-us",
  "title": "About us",
  "menu_label": "About",
  "description": "Meta description for search engines",
  "template": "page",
  "fields": {
    "hero": { "title": "…", "text": "…", "image": { "src": "/assets/img/x.webp", "alt": "…" } },
    "body": "<p>Rich text, sanitised HTML</p>"
  }
}
```

- The **page id** (folder name) never changes and never appears in URLs.
  The **slug** is per language and can change freely. That's what makes
  renaming and redirects safe (see 6.1).
- Optional search engine keys: `seo_title` (the whole `<title>`), `noindex`
  (`true` hides the page from search engines and the sitemap) and
  `share_image` (an `/assets/` path). See 6.2. `"search": false` leaves
  the page out of the site search (6.4).
- `"visibility"`: `"unlisted"` or `"hidden"` (missing = live), see
  *Visibility* below.
- `home` is a reserved id that builds to the language root.
- Nested pages: `"parent": "services"` in the JSON. The URL becomes
  `/services-slug/child-slug/`, built from each language's slugs.
- **`fields` is the client-editable surface.** The inline editor can only
  change values inside `fields` (plus `title`, `menu_label`,
  `description`, `seo_title` and `noindex`). It never touches templates, `template`, `slug` or
  structure, apart from duplicating, moving and deleting items of lists that
  already exist in `fields` (see 8).
- Field types are inferred from the template: plain text, rich text (a small
  allow-list of tags), image (`src` + `alt`) and link (`page` id or `href`,
  plus `label`).
- If a page lacks a language file, it isn't built in that language. The
  build lists it as a warning, and the language switcher hides it.

### Adding, copying and deleting pages

People add pages in the admin (Pages → **Add a page**) and assistants with
`create_page`; both go through `Lou\Content\PageMaker`, in the person's
draft, so a new page goes live through Review and publish like any edit.

- **New pages and copies start hidden** in every language
  (`"visibility": "hidden"`), so a half-finished page can't go live with
  someone else's publish. "Show on the site" (see *Visibility*) puts it out.
- A new page starts from a **page type** or as a **copy of any page** (its
  template, fields and other keys in each language; not its title, slug,
  menu label, description, search engine title, order or parent). Page
  types live in `site/page-types/<type>.json`:

  ```json
  {
    "label": { "en": "Job ad", "hu": "Álláshirdetés" },
    "help": { "en": "A position with a description and how to apply." },
    "template": "job",
    "parent": "careers",
    "menu": false,
    "fields": { "hero": { "title": "New position" } }
  }
  ```

  `fields` are the starter fields of every language; `"copy": "<page id>"`
  starts from that page's content instead. A site without page types
  offers one **Blank page** (template `page`) when it has
  `templates/page.php`.
- The form asks for a title per language (the others start with the default
  language's), where it goes (the type's parent, the copied page's parent,
  the top level or any page) and whether to **add it to the menu** (under
  its parent's menu item when the parent is in the menu, else at the end;
  a hidden page stays out of the built menu). The id and slugs are made from
  the titles (`-2`, `-3`… when taken); slugs can be set in a fold.
- **Duplicate** (any page but home and not-found) copies every language
  next to the original as `<id>-N`, slug `<slug>-N`, title "… (N)", hidden.
  Child pages aren't copied.
- **Slugs can be changed by anyone until the page has been live**
  (`PageMaker::wasLive()`: the page is in `var/lastmod.json`, which keeps
  pages hidden after they were live, marked `"hidden": true`). After that
  only admins change slugs, because the old address needs a redirect. The
  same holds for entries.
- **Delete** (editors and admins; contributors only pages of
  `config['admin']['repeatable']` templates, e.g. job ads) opens a page that
  asks where visitors of its addresses go: the page above it (default), any
  other page, or "gone" (410). For each language that was live it writes an
  entry in `site/redirects.json` (`"auto": "gone"`), retargets redirects that
  pointed at the page, and takes the page out of `menu.json` (its sub-items
  take its place). It lists pages whose rich text links to it (those links
  are left out once it's gone). Home, not-found, pages with pages under them,
  a collection's or taxonomy's page and pages that a template or
  `config.php` names in quotes (`$v->url('contact')`, a form's thank-you
  page) can't be deleted here; the page offers Hide instead.

### Visibility

Every page and collection entry is **live** (no key), **unlisted** or
**hidden** (`Lou\Content\Visibility`). It is meant for things that come and
go, such as a filled job position or a seasonal offer: hiding keeps the page,
its text, slug and terms, and showing it again brings it back as it was.

| | Live | Unlisted | Hidden |
| --- | --- | --- | --- |
| Live build | built | built | not built |
| Its address | works | works | 302 to the nearest parent that isn't hidden (entries: the base page; else home) |
| `$v->menu()`, `$v->children()`, `$v->entries()`, prev/next, term pages, paged lists | listed | left out | left out |
| Sitemap, hreflang, structured data, site search, feeds, IndexNow | yes | no, and `noindex` | no (IndexNow gets the old address once) |
| Previews, share links, the editor | built | built | built, like unlisted |

- **Children follow their parent.** A page's effective visibility is the
  strictest of its own and its parents' (per language); entries follow their
  collection's base page, term pages their taxonomy's base page.
  `Page::$visibility` holds the effective value; `Site::load($app, live: true)`
  (live builds) leaves hidden pages out of `allPages()`.
- **The menu keeps its place.** A hidden or unlisted page stays in `menu.json`
  and is skipped when the menu is printed.
- **No permanent redirects.** Hidden pages stay in the URL manifest, so they
  are never "gone" (6.1); their `302` lines are made by each live build and
  never stored in `redirects.json`, so showing the page needs no clean-up. A
  slug renamed while hidden still gets its 301.
- **Links.** `$v->url()` of a hidden page still returns its address (which
  redirects). The build result lists such links (`hidden_links`) and Review
  shows them as a notice, not a warning. `$v->related()` and `$v->entry()`
  skip hidden entries; `$v->entries(…, unlisted: true)` adds unlisted ones.
- **Where it is stored.** Pages: in each language file. Entries: in
  `shared.json` for every language, or in a language file for one language.
  The home and not-found pages are always live; any other value than
  `live`, `unlisted` or `hidden` is a build error.
- The older `noindex` stays a separate setting: it only keeps a page from
  search engines (6.2) and leaves it in the menu and lists.

### Languages

```php
// site/config.php
'languages'        => ['hu', 'en'],
'default_language' => 'hu',
'prefix_default'   => false,   // hu at /, en at /en/
```

- URLs: `/rolunk/` (hu, default, no prefix) and `/en/about-us/` (en).
- Every page gets `<html lang>`, `hreflang` alternates (including
  `x-default`), and `sitemap.xml` lists the alternates.
- The language switcher links to the **same page** in the other language,
  not to the home page.
- No server-side language detection or redirect on `/`. It's static, and
  better for SEO and caching. An optional small JS hint ("This page is
  available in English") can be added later.

### Global content, menu and strings

- `site/content/site/<lang>.json`: company name, address, footer text,
  social links, and shared images such as the logo (an object with a `src`,
  like page image fields). Templates print texts with `$v->global('footer')`,
  mark them for the editor with `$v->editableGlobal('footer')`, and print
  images with `$v->globalImage('logo')`.
- `site/menu.json`: the **structure** only, as a list of page ids (nested
  for dropdowns). Labels come from each page's `menu_label` per language,
  so translating never touches the structure, and an LLM restructuring the
  menu never touches the translations. Editors change the structure on the
  admin's Menu page; assistants edit the file.
- `site/content/strings/<lang>.json`: UI strings used by templates and
  forms (`$v->t('form.send')`).

### Why JSON and not Markdown

These are corporate pages made of structured sections (hero, features,
CTA), not long-form articles. JSON fields map 1:1 to editable regions, are
trivial for an LLM to edit safely, and need no parser. Blogs, news and
other lists use collections (4.1), whose long text is the same sanitised
rich text as pages, so no Markdown parser is needed.

### 4.1 Collections, taxonomies and custom fields

Lou's versions of WordPress post types, taxonomies and custom fields, made
for assistants: an assistant defines a collection and its fields once, then
creates entries through tools that check them against that schema; editors
change entries in a form built from the schema (8) or in the page editor.
Everything is JSON under `site/`, read once per build, so there is no
database and nothing runs per request.

```
site/collections/<collection>.json                  definition: labels, base page, template, sort, taxonomies, fields
site/taxonomies/<taxonomy>.json                     definition: labels, base page, path, nested, per_page, fields
site/content/entries/<collection>/<id>/<lang>.json  an entry in one language
site/content/entries/<collection>/<id>/shared.json  fields that are the same in every language, terms, order
site/content/terms/<taxonomy>/<lang>.json           every term of a taxonomy in one language
site/fields/<template>.json                         optional field schema for the pages that use a template
```

**Collection** (`collections/news.json`):

```json
{
  "label": { "en": "News", "hu": "Hírek" }, "singular": { "en": "News item", "hu": "Hír" },
  "base": "news", "template": "news-item", "sort": "-date", "taxonomies": ["topic"],
  "fields": {
    "date":   { "type": "date", "required": true, "translate": false },
    "lead":   { "type": "textarea", "max": 300, "label": { "en": "Lead", "hu": "Bevezető" } },
    "body":   "rich",
    "author": { "type": "entry", "collection": "people" },
    "facts":  { "type": "list", "fields": { "label": "text", "value": "text" } }
  }
}
```

- `base` is a page id. Each entry is built as a page under that page's URL
  in every language it exists in (`/en/news/<slug>/`, `/hirek/<slug>/`)
  with the collection's `template` (default: the collection id). Without a
  `base`, entries have no pages and are only listed by templates (team
  members, testimonials, logos).
- `sort`: `title` (default), `order`, `date` or any field; `-` in front sorts
  newest or highest first. Entries without the value go last, so a new
  entry without an `order` ends up at the end of a manual order.
  `order` (the manual order, in `shared.json`) is set by rearranging the
  entries in the admin (8) or with `reorder_entries` (9): they are numbered
  10, 20, 30…
- `search: false` keeps the entries out of the site search (6.4).
- `feed: true` (or a number from 1 to 100; true = 20) builds an Atom feed
  per language at `<base page URL>feed.xml` (`/en/news/feed.xml`) in live
  builds: the newest entries by the collection's date field (else in its
  order), each with title, address, `published` (the date field),
  `updated` (the later of that and the entry's lastmod) and a summary (the
  description, else the start of its first text field). Hidden (`noindex`)
  entries are left out. The list page and the entry pages link it with
  `<link rel="alternate" type="application/atom+xml">` in `$v->head()`.
  Needs `base` and `base_url`.
- `schema: "Article"` (or `NewsArticle`, `BlogPosting`) adds Article
  structured data to every entry page, next to the breadcrumbs (6.2):
  headline, description, address, language, `datePublished` (the sort field
  when it is a date, else the first date or datetime field), image (the
  share image), author (the entry an `author` entry field links to, as a
  Person; else the organisation) and publisher. Those pages get
  `og:type` `article`. Needs `base`.
- **Field types:** `text`, `textarea`, `rich` (the pages' rich text
  allow-list), `number` (`min`, `max`, `step`), `date` (`2026-12-31`),
  `datetime`, `boolean`, `select` (`options`: a list, or value → label per
  language; `multiple`), `image` (`{src, alt}` under `/assets/`; `ratio`
  such as `"16:9"` is the shape the design shows it at, and the entry form
  then offers a crop to that shape, see 8), `gallery`,
  `link` (`{page}` or `{href}`, plus `label`), `url`, `email`, `entry`
  (`collection`, `multiple`), `list` (rows with their own `fields`, `min`,
  `max`), `group` (one object with its own `fields`, such as a hero with
  a title and an image), `video` (`{src, poster?}`: an mp4, webm, ogv or mov
  under `/assets/`, used as uploaded; `poster` is an image), `file`
  (`{src, label?, size?}`: a download under `/assets/`, one of pdf, doc(x),
  xls(x), ppt(x), odt, ods, odp, rtf, txt, csv, zip, mp3, m4a, ogg, wav,
  epub; `accept` limits the types), `oembed` (`{url, title?}`, or the
  address alone: a YouTube, Vimeo, Spotify or SoundCloud address; `providers`
  limits them; see 5) and `html` (markup with a wider allow-list than
  `rich`: layout elements, tables, figures, pictures, video and audio, with
  `class`, `id`, `aria-*` and `data-*`; scripts, styles, frames, forms,
  event handlers, style attributes and `javascript:`/`data:` URLs are
  removed when saved and again when printed); lists and groups nest two levels at most. Every
  field can have `label`, `help`
  (text or per language), `required` and `translate: false`. A string is a
  shortcut for the type (`"body": "rich"`).

**Entry** (`content/entries/news/new-office/en.json`): `slug`, `title`,
`description`, `fields`, and the optional page keys (`seo_title`,
`noindex`, `share_image`, `search`, `visibility`). `shared.json` holds `fields` marked
`translate: false`, `terms` (`{"topic": ["company"]}`), `order` and `visibility`, once for
every language; its values win over a language file's. The entry id (folder
name) is stable and never in a URL. An entry may exist in fewer languages
than the site (no warning); an entry whose base page lacks that language is
an error.

**Taxonomy** (`taxonomies/topic.json`): `label`, `singular`, `base` (page
id), `path` (`"topic"` or per language), `nested` (terms may have a
`parent`), `archive` (default true with a base), `template` (default
`term-<id>` if it exists, else `term`), `per_page` (default 10, 0 = all on
one page), `fields` (custom fields for terms) and `editors_add_terms`.
Terms (`content/terms/topic/en.json`) are `{"<id>": {"name", "slug"?,
"description"?, "parent"?, "fields"?}}`; ids are stable, names and slugs
translate (slug defaults to the id).

**Page fields** (`fields/home.json`, optional): `{"fields": {…},
"description"?}` gives every page whose `template` is `home` the same kind
of schema. Those pages' fields are checked like entries (problems stop the
build; fields not in the schema are kept and listed as warnings), and
editors get a form with every field (8), useful for fields with no visible
spot on the page. `translate` is ignored, since each language file of a
page holds all of its fields. Templates without a schema work as before.
A schema for a template that doesn't exist is a warning.

**Pages Lou makes from them:**

- *Entry pages*, page id `<collection>/<id>`, kind `entry`, child pages of
  the base page (breadcrumbs, redirects and the editor work as for pages).
- *Term pages*, page id `<taxonomy>:<term>`, kind `term`, at
  `/<base URL>/<path>/<term slug>/`, only for terms with entries in that
  language. They list the entries of every collection that uses the
  taxonomy (of a parent term: its children's too), newest first.
- *Paged lists:* a page with `"list": {"collection": "news", "per_page": 10,
  "term"?: "topic:company", "sort"?: "-date", "where"?: {"featured": true}}`
  (and every term page) is built once per page of entries: page 1 at its own
  URL, page N at `<URL>/page/N/` (the word is the string `pagination.path`,
  built in for en/hu/de: page, oldal, seite; the title gets
  `pagination.title`, "Page {n}"). Page ids `<id>~N`. They are in the URL
  manifest but not in the sitemap, the search or the SEO checks, and each is
  its own canonical.
- Entries and term pages are in the sitemap, the search (term pages are
  not) and IndexNow like pages; a list page's lastmod changes when what it
  lists changes. A removed entry's addresses redirect to its base page, a
  term page without entries to its taxonomy's base page, a dropped page N
  to page 1, all without a build warning. An address that another page id
  serves now (a page turned into an entry at the same URL) needs no
  redirect.
- `children()` lists ordinary pages only, and only live ones (Visibility, 4).

**Checks.** `Site::load` checks every definition (unknown keys and types are
errors), every entry and term against its schema (`Content\Fields`:
required, types, lengths, select options, links to pages and entries that
exist, list rows) and every reference (taxonomies, terms, base pages,
listed collections). Problems stop previews and Review with the file and
field named; fields not in the schema are kept and listed as build warnings.
The same checks therefore apply to assistants, the editor, FTP edits and
backups.

## 5. Templates

Templates are plain PHP files that receive a `View` helper as `$v`.

```php
<?php $v->layout('layout') ?>
<section class="hero">
  <h1 <?= $v->editable('hero.title') ?>><?= $v->text('hero.title') ?></h1>
  <?= $v->image('hero.image', class: 'hero__img') ?>
  <a href="<?= $v->url('contact') ?>"><?= $v->t('cta.contact') ?></a>
</section>
```

- Output is **escaped by default**. `text()` escapes, `html()` outputs
  sanitised rich text, and `raw()` exists but is flagged in review.
- **Links use page ids, never paths:** `$v->url('contact')` resolves to the
  current language's URL for that page. Renaming a slug therefore never
  breaks internal links, and the build fails loudly on a link to a page id
  that doesn't exist.
- **Rich text links to pages by id too:** `href="page:contact"` (optionally
  `page:contact#map`) in a rich text or HTML field becomes that page's URL
  in the page's own language when `html()`/`markup()` print it, so it
  follows slug changes. A link to a page that doesn't exist in that language
  loses its address and becomes a build warning (not an error, since an
  editor may have deleted the page). In the editor the link carries
  `data-lou-page`, so saving the text keeps the id. `raw()` doesn't resolve
  them.
- `editable()` prints nothing in production builds. In edit and preview
  builds it adds `data-lou-field="hero.title"` so the inline editor knows
  what to edit. **Production HTML contains no CMS markers.**
- `$v->image('hero.image', ratio: '16:9')` tells the editor the shape the
  design shows the picture at, so the image dialog offers a crop to it (8).
  Without it the editor measures the picture on the page. A malformed ratio
  fails the build; production HTML gets nothing from it.
- **Repeating items** come from JSON lists (`"features": [ {...}, {...} ]`).
  Mark each rendered item with `$v->item("features.$i")` so the editor can
  duplicate, move and delete it:

  ```php
  <?php foreach ($v->field('features', []) as $i => $f): ?>
    <article class="feature"<?= $v->item("features.$i") ?>>
      <h2<?= $v->editable("features.$i.title") ?>><?= $v->text("features.$i.title") ?></h2>
    </article>
  <?php endforeach ?>
  ```

  Like `editable()`, it prints nothing in production builds. The template
  decides *what* repeats; editors only decide *how many* and in which order.
  Adding a new kind of section stays an LLM/developer change.
- **Collections** (4.1): `$v->entries('news', limit: 3, term: 'topic:x',
  sort: '-date', where: [...])` lists entries anywhere; without arguments on
  a list or term page it gives the entries of the current page, and
  `$v->pagination()` gives `{current, total, prev, next, pages}`. Each entry
  is `{id, collection, title, url, description, fields, terms}` (title, url,
  description and term names escaped; fields raw). `$v->terms('topic')` (the
  entry's terms; `true` as second argument: every term with its count),
  `$v->term()` (on a term page), `$v->entry('author')` and
  `$v->related('authors')` (linked entries), `$v->prev()` / `$v->next()` and
  `$v->date('date', 'long'|'short'|'iso')` (month names and formats for
  en/hu/de built in, overridable with the strings `date.long`, `date.short`,
  `date.months`; no intl needed). In an entry's template the usual field
  helpers work on its fields. Lists only hold live entries;
  `unlisted: true` adds unlisted ones, hidden ones never come (4).
- **Media and embed fields:** `$v->video('intro', class: 'x')` prints the
  browser's own `<video controls preload="metadata">` with the poster and a
  link to the file as fallback. `$v->file('price_list', text: 'Download')`
  prints a link to the file (text: the argument, the field's `label`, or
  the file name); `$v->fileType()` and `$v->fileSize()` give "PDF" and
  "1.4 MB" (decimal comma in languages that use one). `$v->markup('snippet')`
  prints an `html` field. `$v->embed('trailer')` prints a click-to-load
  player: a `<figure class="embed embed-youtube">` with a link to the
  video, its thumbnail and title (`.embed-link`, `.embed-play`). Nothing is
  loaded from the provider until the visitor clicks; then `embed.js`
  (added by `$v->scripts()` only on pages with an embed) swaps in the
  player (`iframe.embed-frame`, with `width`/`height` attributes; size it
  in CSS, e.g. `width: 100%; height: auto; aspect-ratio: 16 / 9`). Without
  JavaScript the link opens the provider's page. YouTube plays from
  youtube-nocookie.com and Vimeo with `dnt=1`. The title and thumbnail
  come from the provider's oEmbed endpoint at build time, cached in
  `var/cache/embeds/` (a failed lookup is a build warning and is retried
  after a day; the link then shows the provider's name); thumbnails are
  re-encoded like uploads and only downloaded from the provider's own image
  hosts, then written to the build's `assets/embeds/`. Live builds add the
  players' origins to `frame-src` in the CSP, only for providers the site
  uses. Previews are served under the live site's policy, so in a preview
  a player opens once the live site uses that provider; until then its
  link still leads to the provider.
- Templates run **only at build time**, never per request.

## 6. Build and deploy

`php lou build` (and the admin's "Publish" button, which calls the same code):

1. Loads config, menu, global content and all pages, then validates them
   (missing templates, unknown page ids in links or the menu, duplicate
   slugs).
2. Renders every page in every language to `<path>/index.html` (pretty
   URLs, no rewrites needed).
3. Copies `site/assets/`, then `stubs/` (`.htaccess`, `_lou/*.php`).
4. Generates the redirect rules (6.1), `sitemap.xml` (with hreflang
   alternates and `lastmod`), `robots.txt` and the error pages per
   language (6.3), and runs the search engine checks (6.2).
5. Writes a **URL manifest** (`page id + language → URL`) into
   `var/builds/<id>/manifest.json`.
6. Writes everything into a fresh temp directory next to the output, then
   **swaps it in atomically** (rename). This prevents half-deployed states.
   The previous build is kept in `var/builds/` for one-click rollback.

**One build at a time** (`Build\BuildLock`): every live and preview build,
a whole publish (staging check to swap) and an undo hold an `flock()` on
`var/build.lock`, because previews live inside the output folder that a live
build swaps. The lock is re-entrant within one process and goes away with it,
so a crash never leaves it behind. A web request waits up to 20 seconds for it,
then says another publish or rebuild is running; the CLI waits up to 10 minutes.

**Publish and Rebuild now run in slices** (`Build\Job`, `Admin\Routes\JobRoutes`),
so a big site never hits PHP's time limit. A build is `Builder::begin()`
(manifest, redirects, temp folder), `step($state, $until)` (renders pages
until the time is up, at least one) and `end()` (assets, search index, swap);
`build()` is the three in one go. Between requests the state is saved with
`export()` into `var/jobs/<id>/build.json`. A job's steps are prepare (a
publish's backup, history and staging → `site/`, then `begin`), render and
finish (`end`, Git, audit, previews marked out of date). Each request runs
parts for `Job::budget()` seconds: 10, or half of `max_execution_time` if
that is lower. A small site is done in the first request and shows the same
result page as before.
- The progress page (`?r=job&job=<id>`) shows a bar. admin.js posts to
  `job-step` again and again (each runs the next slice and returns percent
  and a label); on network errors it waits 2, 4, 8, then 10 seconds and
  retries. Without JavaScript, the page reloads itself through a
  `<noscript>` meta refresh whose address carries the job's secret, and
  each load runs a slice. Opening the page without the secret runs nothing.
- One job at a time (`var/jobs/active.json`). While one is unfinished, a
  new publish, Rebuild now, an undo and a live `php lou build` are refused.
  A job nobody has driven for 30 seconds (the tab was closed) is **paused**:
  every admin page shows it with Continue and Cancel, and it blocks new
  publishes until one of them is chosen (decided 2026-12-08). A job left
  alone for 7 days is cancelled.
- Cancel deletes the temp build; the live site stays as it was. A publish
  cancelled after its prepare step has already put the changes into
  `site/`, so they go live with the next publish or rebuild (the message
  says so). A failure ends the job with its error, shown in the admin.
- While the progress page runs a job, leaving it asks first (`beforeunload`),
  because the work pauses when nobody drives it.
- A publish's history entry is recorded in prepare with `pending: true`.
  Every live build that swaps into the output folder calls
  `History::settle()`, which marks pending entries live (adds `build` and
  `live_at`). So History, the dashboard and the MCP `list_site_updates`
  (`status: pending|live`) never call an unfinished publish live, and a
  cancelled publish turns live with the next build, just as its changes do.
  `describe_site` and `list_site_updates` also report `unfinished_publish`
  (running or paused, with a note telling the assistant to ask for Continue).
- Lou updates (Updates page, `php lou update`) are refused while a job is
  unfinished, and the Updates page says so with a Continue link: the update's
  rebuild could not run past it anyway.
- `php lou jobs` shows the unfinished job, `php lou jobs run` finishes it
  without a time limit, `php lou jobs cancel` cancels it.
- Settings that rebuild the site still build in one request (they are
  small changes); they are refused while a job is unfinished.

Image processing (resizing and WebP via GD) happens at upload time in the
admin, not at build time, so builds stay fast.

Deploy options:
- **Release zip + web installer (primary, no Git).** `lou-<version>.zip`
  (built by `php lou release`, published by the Release workflow for every
  `v*` tag) holds the code, starter sites and `public/install.php`, never
  `site/`, `var/` or `.env.php`. The installer checks requirements, asks for
  a setup key from `var/install-key.txt` (proof of file access), seeds
  `site/` from a starter or an uploaded zip (Lou backup, or any zip with a
  site folder such as a GitHub download of a client repo), saves the site
  address, output location and email, builds, and creates the first admin
  last; it is locked once a user exists. Updates (Admin → Updates, `php lou
  update`) download or accept a release zip, verify every file against
  `release.json` and its Ed25519 signature (public key in
  `src/Setup/release-key.pub`), swap in the code with the Deployer, and ask
  for one rebuild (`var/live.json` records the Lou version of each build).
  Admins can also rebuild the live site by hand at any time (Dashboard →
  At a glance, or Updates → Rebuild the live site; CLI `php lou build`): a
  Rebuild job from what is published, staging not included.
  Unsigned or wrongly signed uploads are refused unless `.env.php` sets
  `'allow_unsigned_updates' => true` (FTP/SSH only, so a stolen admin login
  can't), and even then only after a security warning and typing the
  version. Tags with a suffix (`v0.2.0-rc.1`) publish signed GitHub
  pre-releases that "Check for updates" ignores, and the Release workflow's
  manual run builds a signed test zip from any branch as an artifact.
  `'update_channel' => 'main'` in `.env.php` makes an install follow the
  rolling `latest-main` pre-release instead, which the Main build workflow
  rebuilds and signs on every push to main (versions
  `<next>-main.<UTC time>`, newest build wins; never a release, and never a
  build of the commit already installed). Zips record their commit
  (`App::COMMIT`); a main build of a released commit records that release
  (`App::SAME_AS_RELEASE`), shown as "same as release X.Y.Z". See `docs/install.md`.
- **Client site design from a zip (fallback, no Git).** Admin → Theme
  takes a zip of a client repository (Admin → Updates only updates Lou
  itself). The Theme page also shows the last upload (from the audit log)
  and whether theme files (`templates/`, `assets/` minus `assets/uploads/`)
  are waiting on staging or in the admin's draft. Its templates and assets are planned
  with the same rule as `deploy --site` (`Deployer::planDesign`), checked
  like assistants' templates, and written into the uploader's draft, so they
  go live through Review. With "Send it to Review right away" (the default)
  and nothing else in the draft, the import is submitted to staging at once
  with the summary "Site design from <zip>" and its preview is built; with
  other edits in the draft, a conflict or a validation problem it waits in
  the draft and the result page says why. On the first import (no
  `var/deploy-design.json`) files that exist only on the server are kept,
  never deleted. `var/deploy-design.pending.json` holds what the
  import wrote until a publish makes it live (`DesignImport::confirm`).
- **Theme library.** Every uploaded zip's design (templates/ and assets/
  minus `assets/uploads/`) is kept in `var/themes/<id>/` with a
  `theme.json` (`Setup\ThemeLibrary`); the same design is never stored
  twice, and the design in use is kept before each upload or switch, so
  there is always something to switch back to. The theme in use stays in
  `site/templates` and `site/assets`. **Preview** builds the live content
  with a stored theme at a secret link (Previews kind `theme`, source
  `theme:<id>`, rebuilt with the other previews after a publish); a theme
  missing a template the content uses fails with the list of pages.
  **Use this theme** puts the design into the admin's draft as an exact
  replacement (`DesignImport::fromDir(..., replace: true)`: files the theme
  lacks are deleted, files changed on the server since the last deploy are
  replaced and listed) and submits it to Review with the summary "Switch to
  the theme <name>". Stored themes are a backup part of their own
  (`themes`, see 8.2). **Download** (admins, POST with the CSRF token,
  `theme-download`) gives any stored theme, or with id `current` the design
  in use including server edits, as a zip the upload accepts back here or
  on another Lou site (`ThemeLibrary::writeZip`): `site/templates/` and
  `site/assets/` minus `assets/uploads/`, plus a placeholder
  `site/config.php` (`return [];`) and an empty `site/content/` so
  `SiteArchive` finds the site folder. No pages, menu, settings, database or
  secrets. The web installer refuses such a zip (no files under `content/`)
  and says to upload it in Admin → Theme instead.
- **Git (optional):** the server's Git clone is kept separate from the live
  install. `php lou deploy DIR` copies the code (`src/`, `stubs/`,
  `vendor-bundled/`, `lou`) into the install, seeds `site/` only when the
  install has none, and builds. `site/`, `var/` and `.env.php` are never
  overwritten, because the server's `site/` is the truth. cPanel runs it from
  `.cpanel.yml` (see `docs/deploy-cpanel.md`). KeyHelp can do the same from a
  deploy hook. A client site kept in its own repository (Lou as a submodule)
  deploys with `--site=DIR` to seed from its own `site/`; in that mode every
  deploy also updates `site/templates/` and `site/assets/` from the repository,
  except files changed on the server since the last deploy (skipped with a
  warning, never overwritten) and `assets/uploads/`. Content stays the server's. `--pull` then pulls
  the client repository and its pinned Lou commit.
- `php lou check` reports missing PHP pieces (version, extensions, writable
  folders) and config warnings.

### 6.1 Renames and redirects

Redirects are derived automatically, so it doesn't matter whether a change
came from the editor, an LLM or a hand edit over FTP.

- Every build compares the new URL manifest with the previous live one.
- **Moved:** a page id and language whose URL changed (slug renamed, or the
  page moved under a new parent). Lou adds `old URL → page id` to
  `site/redirects.json` automatically. Because the target is a page id, a
  later rename just updates the target, so there are never redirect chains.
- **Gone:** a URL whose page id was deleted. The build (and the LLM approval
  screen) lists it and asks for a redirect target or **410 Gone**. Until
  someone answers, it defaults to a 301 to the language's home page.
- Manual entries (`/old-campaign/ → contact`, or to an external URL) can be
  added in the admin or by an LLM.
- **Import and export** (Settings → Redirects): the list downloads as `.xlsx`
  or CSV (From, To, Status, Note) and a file in the same shape can be
  uploaded. Nothing is saved until the person has seen a preview: new,
  changed (with "use the file's target" or "keep the current one"),
  unchanged, duplicates, removed (in **replace** mode; the default
  **merge** keeps everything not in the file) and rows that can't be
  imported (live page addresses, the endpoint folder, query strings, loops,
  unknown statuses, the same address twice with different targets). A To
  that is the address of a page is stored as its page id. Status: 301
  (default), 302, 307, 308 or 410. Applying writes `site/redirects.json`,
  records a History entry and offers "Undo the import" while nothing else
  changed the file. `.xlsx` is read and written with ZipArchive and DOM
  (`Lou\Support\Xlsx`), not a spreadsheet library.
- **Output:** `RewriteRule`/`Redirect 301` lines generated into
  `public/.htaccess`, with a documented nginx `map` snippet as an
  alternative. For hosts without either, the old path also gets a tiny
  static HTML file with `<meta http-equiv="refresh">` and a canonical link.
- Redirect loops and redirects that shadow a live URL are build errors, and so
  are sources or targets with whitespace, quotes, backslashes or control
  characters (they would break out of the `.htaccess` line) and sources with
  `.`/`..` segments (the fallback page must stay inside the build).

### 6.2 Search engines and sharing

Everything here happens at build time. Nothing runs per request, and no
outside service is called.

- **Head tags.** `<?= $v->head() ?>` in the layout prints the `<title>`, the
  meta description, the canonical link, hreflang alternates, the robots rule,
  Open Graph/Twitter card tags and JSON-LD. `$v->seoLinks()` prints the same
  without title and description, so older layouts keep working.
  `$v->metaTitle()` is the title on its own. `$v->title()` stays the plain
  page title, for headings.
- **Title.** `seo.title_pattern` (default `{page} | {site}`). `{site}` is
  `site_name` or `company` from Site details, else `name` in the config. A
  page title that already contains the site name is used as it is, and a
  page's `seo_title` replaces the whole title.
- **Social tags** (`seo.social_tags`, on by default): `og:type`, `og:site_name`,
  `og:title` (`seo_title` or the title, without the site name),
  `og:description`, `og:url`, `og:image` (+ size and alt) and `twitter:card`.
  The share image is the page's `share_image`, else its first JPEG/PNG/WebP/GIF
  image field, else `seo.share_image`. SVG is skipped, because social networks
  don't show it.
- **Pages kept from search engines** (`"noindex": true`, and every unlisted
  or hidden page, see Visibility in 4): `<meta name="robots"
  content="noindex">`, left out of the sitemap, of hreflang sets and of
  structured data. The older `"sitemap": false` still only drops a page from
  the sitemap.
- **Structured data** (`seo.structured_data`, on by default), as a
  `<script type="application/ld+json">` data block. Browsers don't run data
  blocks, so the CSP's `script-src` doesn't apply, and `<`, `>` and `&` are
  escaped so content can't close the tag. Home pages get `Organization`
  (name, URL, `seo.logo`, email, phone and address from Site details,
  `seo.same_as` https profiles) and `WebSite`. Other pages get a
  `BreadcrumbList` (home → parents → page). Entry pages of a collection
  with `schema` also get `Article`, `NewsArticle` or `BlogPosting` (4.1).
  Other type-specific data such as FAQs is left to templates for now.
- **lastmod.** Live builds keep a fingerprint of each page's JSON in
  `var/lastmod.json`. A changed page gets the build date and an unchanged one
  keeps its date. On the first build the file date is used.
- **Checks.** Every build (live and preview) checks the rendered pages:
  title present and its own part under about 60 characters, description
  50–160 characters, duplicate titles and descriptions per language, exactly
  one `<h1>`, alt text on image fields and an `alt` on every `<img>`,
  internal links that lead to a page, redirect, asset or endpoint, image
  files over 400 KB, a missing or unusable share image, and a layout whose
  `<title>` skips the pattern. They are suggestions, not warnings: they never
  block a build or a publish. The CLI prints them as `seo:` lines,
  `build_preview` returns them as `seo`, and Review lists them under "Search
  engine suggestions".
- **Admin.** The editor's "Search engines" box shows a search result preview
  and a share card that update as you type, the optional search engine
  title, and "Hide this page from search engines". The canonical address,
  robots rule, share image source and structured data types sit under
  "Technical details".
- **Settings** live in `site/config.php` under `seo` (`title_pattern`,
  `social_tags`, `structured_data`, `share_image`, `logo`, `same_as`). They
  are site content, so they go through drafts and review like any other
  change.
- **IndexNow** (opt-in, Settings → Search engines; an install setting in
  `var/settings.json`, `"indexnow": {"enabled": true, "key": "<32 hex>"}`).
  Turning it on makes a key and rebuilds, so `/<key>.txt` is live first.
  After each live build Lou queues the addresses of pages whose content
  fingerprint changed (new or edited, hidden pages left out) plus old
  addresses that now redirect or are gone, and sends them in one POST to
  `https://api.indexnow.org/indexnow`, which shares them with Bing, Yandex
  and the other participants. The first build after an upgrade sends
  nothing, because there is nothing to compare with. A failed send keeps the
  queue (`var/indexnow-queue.json`) for the next build and never fails the
  build; the last result is in `var/indexnow.json` and on the Settings page.
  "Send all pages now" sends the whole sitemap once. Nothing is sent while
  the site address is unset or still the example. The same section links to
  Google Search Console (Google doesn't take part in IndexNow), Bing
  Webmaster Tools and Yandex Webmaster, with the sitemap address to copy.
- **Later:** robots.txt additions and verification codes; `llms.txt`; an
  MCP report tool for the checks.

### 6.3 Error pages

Every live build writes the pages visitors see when something goes wrong,
in every language: `403.html`, `404.html`, `500.html` and `503.html` (in
the language's folder, e.g. `/en/500.html`).

- **404** is the site's own `not-found` page, so editors change its text
  like any other page.
- **403, 500 and 503** use `templates/error.php` when the site has one,
  inside the site's layout, so they look like the rest of the site. The
  template gets the fields `status`, `title`, `text` and `home` (the text
  of a link to the home page). They are built, never listed in the
  sitemap, and carry `noindex`.
- Without that template (or without a `not-found` page) Lou writes a
  plain, neutral page styled by `error.css` in the endpoint folder (light
  and dark). It names neither Lou nor the web server.
- Wording: `error.403.title`, `error.403.text` (and the same for 404, 500,
  503) and `error.home` in `site/content/strings/<lang>.json`; Lou's own
  English, Hungarian and German text when the site doesn't have them.
- The web root's `.htaccess` points `ErrorDocument` 403, 404, 410, 500 and
  503 at the default language's pages, and each prefixed language folder
  gets its own `.htaccess` pointing at its own. The PHP endpoints send the
  same built pages when they fail (500) or hide the admin (404), so the
  web server's bare default pages never show.

### 6.4 Site search

Search runs in the visitor's browser from an index the build writes, so it
needs no server code, no outside service and no change to the CSP. A theme
opts in with one helper; pages without it load nothing extra.

- **Templates.** `$v->search()` prints a search form (`role="search"`)
  with a combobox input, a results list and a live region, and makes
  `$v->scripts()` add `search.js` from the endpoint folder. Use it in the
  header partial. `$v->searchResults()` lists every result for `?q=`, in a
  page whose `template` is `search` (the starter site has one at
  `/kereses/` and `/en/search/`, with `noindex`). When such a page exists,
  the form's `action` points there and Enter opens it; without one, Enter
  opens the highlighted or first result. Lou ships no CSS for it: the
  theme styles `.search`, `.search__input`, `.search__list` (options are
  `a[role=option]`, `aria-selected="true"` when highlighted),
  `.search__title`, `.search__snippet`, `.search__status` (shows "No
  results" and the like; screen readers hear the result count),
  `.search-results` and `mark`.
- **Texts.** `search.label`, `search.submit`, `search.count` (`{n}`),
  `search.count_one`, `search.none`, `search.min`, `search.error` and
  `search.nojs` in `site/content/strings/<lang>.json`; Lou's own English,
  Hungarian and German text when the site lacks one. `search.placeholder`
  puts a placeholder in the box; there is none unless the site sets it.
- **What goes in.** The text of each live page's `<main>` (or of `<body>`
  without `header`, `nav` and `footer`), split into the title, the
  headings (`h1` to `h3`), the description and the body. Left out:
  special pages (404, error and maintenance pages), pages with `noindex`
  or `"search": false` (the editor's "Leave this page out of the site
  search", shown when a template has a search box), the results page,
  scripts, forms, hidden elements and anything inside an element with
  `data-search="off"`. A page's body is capped at 20,000 characters.
- **Files.** `/<endpoint_dir>/search/<lang>.<hash>.json` per language;
  the builder writes its address into the pages (`data-search`) after
  rendering them, so a publish never serves an old index. The folder's own
  `.htaccess` lets browsers keep the files for a year (the names change
  with the content) and compresses them. Previews get their own index
  under their secret address.
- **Two forms, chosen by size.** Up to `search.shard_over_kb` (default
  300) KB of JSON per language, the file holds every page's
  `[url, title, description, headings, body]` and `search.js` matches in
  memory. A typical 15-page site is 7 to 25 KB gzipped per language.
  Above that, the file holds the page table and the list of shards, and
  the words go into an inverted index split by their first two letters
  (`<lang>-<hash>/<hex of the prefix>.json`, each
  `{"word": [[page, score], …]}`), so a query fetches only the shards its
  words start with. A shard over 64 KB is split once more by three
  letters; its two-letter words stay in the two-letter file, so a
  two-letter query on such a prefix finds only whole words (and shows
  nothing until the next letter when there are none). `0` always shards.
- **Loading.** Nothing until the box gets focus (or a tap): then the
  manifest, and in the sharded form each shard once, when a word needs it.
  Results update 80 ms after typing stops.
- **Matching.** Lowercase and without accents on both sides (Unicode NFD,
  marks dropped, plus `ß` → `ss`, `æ` → `ae`, `œ` → `oe`, `ø` → `o`,
  `ł` → `l`, `đ`/`ð` → `d`, `þ` → `th`, `ı` → `i`; PHP uses a table
  for accented Latin letters when `intl` is missing). Words are runs of
  letters and digits, two or more long. No stemming: every query word
  must match the start of a word on the page (`csomag` finds
  `csomagolás`), and the small form also matches inside words from three
  letters on (`pack` in `Verpackung`).
- **Ranking.** Per word and page: title 10, headings 4, description 3,
  plus a BM25 share for the body (repeats saturate, long pages are
  damped). A whole word counts fully, a prefix 0.6 and a match inside a
  word 0.25; a page's score is the sum over the query words; ties go to
  the shorter title. The box shows the best 8, the results page all.
- **Accessibility.** WAI-ARIA combobox with a listbox: Up and Down move
  through the results with `aria-activedescendant` while the focus stays
  in the box, Enter opens one, Escape closes the list (and clears the box
  on a second press). A polite live region announces the count, "Type at
  least 2 letters" and failures. Results are real links with the query
  words in `<mark>`, built with `textContent`, never `innerHTML`.

## 7. Runtime endpoint for the site (`/_lou/submit`)

Forms come with the **Forms plugin** (section 8.6): while it is disabled the
endpoint folder has no `submit` stub and templates can't use `$v->forms`.

**The endpoint folder.** `_lou/` in this document stands for the endpoint
folder, set by `endpoint_dir` in `var/settings.json` (a server setting only;
`site/config.php` can't change it). The web installer gives new installs the
neutral `_app`; installs without the setting keep `_lou`. Settings → General
→ Admin folder moves it (rebuild, new preview links, redirect to the new admin).
Pages may not live inside it. The public site doesn't name Lou: no generator
tag, no `data-lou-*` or `lou-*` names in built pages or `forms.js`, neutral
session cookie (`__Host-sid`) and bearer realm. Form hooks are `data-form`,
`data-recaptcha`, `data-status` (an element for the result message, added by
`forms.js` when the template has none), `.form-error`, `.form-status--ok` and
`.form-status--error`; the honeypot uses the `hidden` attribute, so it needs
no CSS. A build warns about templates or stylesheets still using the old
`data-lou-status` / `.lou-*` names. What still gives Lou away: the admin
login page itself (hidden behind its secret address, below), the bridge's
tool names (`?openapi` is public), and the `lou_` prefix of bridge tokens
(secret anyway). The folder itself answers with the site's 404 page, not
the server's "Forbidden".

**The admin's secret address.** The admin's login page is at
`/_lou/<secret>`, e.g. `/_app/k3jx9q2mzt7v4pw8ra1c`. The web installer makes
a random one (20 characters of a–z and 0–9); installs from before 0.4 keep
`/_lou/admin.php` until an admin turns it on (the Dashboard suggests it).
The endpoint folder's `.htaccess` rewrites any name of the right shape
(12–64 lowercase letters, digits, `_` or `-`) to `admin.php`, which checks
on every request that the browser asked for the right one; anything else,
`admin.php` itself included, gets the site's 404 page. So changing it needs
no rebuild, and it needs `mod_rewrite` (Apache, LiteSpeed). It is stored as
`admin_slug` in `var/settings.json` (**Settings → Security → Admin
address**: a new random one, one typed by the admin, or off) and can be set
in `.env.php`, which wins: `'admin_slug' => 'your-secret'`, or `false` for
the old address. A lost address: `php lou admin-url` prints it, `--new`,
`--set=NAME` and `--off` change it, or look in `var/settings.json` over
FTP. Invites, password links, the bridge's `review_url` and the CLI's
invite links use it. The MCP endpoint and OAuth keep their addresses:
assistants log in on `oauth.php?r=…` (9), which never shows the admin's
address.

All visitor-facing interaction goes through **one endpoint**,
`/_lou/submit`. The address has no `.php`: the endpoint folder's
`.htaccess` rewrites it to `submit.php` (internally, so a POST stays a
POST), and `submit.php` itself keeps answering for pages or templates
that still name it. On nginx, add the equivalent
`location = /_lou/submit { rewrite ^ /_lou/submit.php last; }`. Responses
don't carry PHP's `X-Powered-By` header either: every stub removes it, and
the web root's `.htaccess` unsets it as well. The admin (`/_lou/admin.php`), the LLM bridge
(`/_lou/mcp.php`) and its sign-in server (`/_lou/oauth.php`) stay separate,
because they have different auth and very different risk profiles.
Previews are static files under `/_lou/p/`, so they need no endpoint.

Why one endpoint for the site:
- There's one place to harden: CSRF and origin checks, rate limiting,
  honeypot, captcha, size limits and logging are written once and apply to
  everything.
- A newsletter sign-up is really just a small form with a different action.
- There's less surface area, and a new form type is configuration, not a
  new PHP file.

Each stub is three lines that `require` Lou core from outside the web
root, so a misconfigured server can never leak core source.

### Forms = definitions + actions

Every form (contact, newsletter, a quote request…) is defined in
`site/config.php`. The HTML posts `form=<id>`, and the endpoint looks the
definition up. Unknown ids are rejected.

```php
'forms' => [
  'contact' => [
    'fields'  => ['name' => 'required|max:100', 'email' => 'required|email',
                  'message' => 'required|max:5000', 'consent' => 'accepted'],
    'captcha' => 'turnstile',            // or 'recaptcha', 'none'; left out: 'builtin' (Settings → Spam protection wins)
    'actions' => [
      ['store'],                         // always first: saved even if email fails
      ['email', 'to' => ['info@example.com'], 'subject' => '[{site}] New message: {name}'],
      ['webhook', 'webhook' => 'zapier_contact'],   // URL under webhooks in .env.php
    ],
    'success' => ['page' => 'thank-you'],   // page id: redirect target without JS
  ],
  'newsletter' => [
    'fields'  => ['email' => 'required|email', 'consent' => 'accepted'],
    'captcha' => 'none',                // no extra check
    'actions' => [['store'], ['subscribe', 'provider' => 'mailerlite', 'group' => '…']],
  ],
],
```

- **Actions** run in order: `store` (SQLite), `email` (Mailer),
  `webhook` (generic JSON POST), and actions other plugins add: `subscribe`
  comes with the Newsletter plugin (Mailchimp, MailerLite or a webhook). If an
  action after `store` fails, the submission is kept and marked for retry,
  and the admin shows the failure.
- **Routing:** an `email` action can pick its recipients from a field, e.g.
  a topic dropdown: `'to_by' => ['field' => 'topic', 'map' => ['job' =>
  'hr@example.com']]`. Values not in the map fall back to `to`. Validate the
  field with `in:…` so only known values are accepted.
- **Spam protection** applies to every form: a honeypot field (bots get a
  fake success), a minimum fill time, a per-visitor plus per-form rate limit
  (SQLite, IPs stored only as keyed hashes), an `Origin`/`Referer` check,
  and an **optional security check** per form, verified server-side: the
  built-in proof-of-work check, Cloudflare Turnstile or Google reCAPTCHA v3.
- **Settings → Spam protection** (admins) sets each form's check and its
  per-visitor limit, and takes the Turnstile/reCAPTCHA keys. These are server
  settings (`protection` in `var/settings.json`); once a form is saved there,
  its `captcha` and `rate_limit` in `site/config.php` no longer count, so an
  assistant's draft can't turn spam protection off. Without an admin choice the
  form's `captcha` (left out or null: the built-in check, the default for
  every form; `'none'` turns it off), its own `rate_limit` or the site-wide
  `rate_limit` apply.
  Site keys are settings, secrets go to `var/secrets.json` (`turnstile_secret`,
  `recaptcha_secret`; `.env.php` still works). A new secret is checked with the
  service (a made-up answer fails with `invalid-input-secret` only when the
  secret is wrong) before it is saved. Saving rebuilds the live site.
- **The built-in check** (`Captcha\ProofOfWork`) needs no outside service and
  no CSP change. The server sends `{algorithm: SHA-256, challenge, maxnumber,
  salt, signature}`: `challenge = sha256(salt . n)` for a random `n ≤
  maxnumber`, signed with an HMAC of a key derived from the app key. The salt
  holds `expires` (30 minutes) and `for` (`login`, `forgot`, `form:<id>`), so
  neither can be changed. `captcha.js` tries numbers from 0 with WebCrypto and
  sends back base64 JSON with `number` in the `pow` field; each solved puzzle
  works once (its signature is kept in `rate_limits`). The format is ALTCHA's
  original SHA-256 one. Strength (largest `n`): light 20 000, normal 100 000,
  strong 500 000 (Spam protection page). Forms get the puzzle with their
  timestamp token and solve it while the visitor types; `$v->forms->fields()` adds
  the hidden field and `scripts()` loads `captcha.js` before `forms.js`. It
  stops scripts that don't run JavaScript and makes each post cost CPU time;
  it doesn't stop a real browser driven by a spammer, which is what Turnstile
  is for.
- **Minimum fill time:** `forms.js` fetches a signed timestamp token
  (`GET /_lou/submit?token=<form>`) when the visitor first touches the
  form. Submissions that arrive too fast, or with a forged or foreign token,
  get a fake success. Visitors without JS send no token and are still
  accepted, unless the form sets `'require_token' => true`.
- Forms work **without JavaScript** (plain POST, then a redirect to the
  success page in the visitor's language). With JS they submit via `fetch`,
  get JSON back, and show inline messages. Error texts come from
  `strings/<lang>.json` (`form.success`, `form.error`, `form.error.required`,
  …, `form.back`); keys the site lacks fall back to Lou's own English,
  Hungarian and German text.
- A static page can't carry a per-visitor CSRF token, so the protection is
  the origin check, the signed timestamp and SameSite behaviour. This is
  enough for anonymous submissions with no session.

### Pluggable integrations

Three small interfaces, each with a config-selected implementation:

- `Mailer`: `PhpMailerMailer` (v0.1, SMTP via a **bundled PHPMailer**, no
  Composer needed). Later: `SesMailer`, `SendGridMailer`, and others.
- `NewsletterProvider`: `MailchimpProvider`, `MailerLiteProvider`,
  `WebhookProvider` (generic JSON POST for Integrately, IFTTT, Zapier, Make).
- `Captcha`: `ProofOfWork` (built in), `TurnstileCaptcha`, `RecaptchaCaptcha`;
  `Captcha\Protection` resolves which one a form or the login uses.

All other HTTP calls use PHP's built-in curl. There's no SDK.

### Storage

There's one SQLite file in `var/` (PDO, WAL mode). Tables: `submissions`
(form id, language, data, action results, read/unread), `subscribers` (a local copy plus
provider sync status), `rate_limits`, `audit_log` (who changed what, from
editor, LLM or CLI), `changesets` (LLM proposals) and `previews` (tokens,
expiry).

Everything else is plain files. `Fs::write` writes each one to a temp file
next to it and renames it into place, so a reader sees the old or the new
file, never half of one, and an existing file keeps its permissions.
`var/settings.json` is only changed through `Lou\Settings::update()` (or
`put()`), which holds a lock (`var/settings.json.lock`) while it reads,
changes and writes it; when the rebuild that follows a change fails, only the
keys that change touched are put back.

## 8. Admin and inline editor

- At the admin's secret address (7; `/_lou/admin.php` without one): log
  in with a user name and password. Users are
  stored as password hashes in `var/users.json` (0600) and managed on the
  **Users** page (admins) or with `php lou user list|add|invite|signout|remove`.
  Roles, each including the one before: **contributor** (edit content in
  their own draft, submit it, history; can't publish, reject or take changes
  off staging, and can't see form submissions or subscribers, which hold
  personal data), **editor** (also publishes and sees submissions) and
  **admin** (also users, assistants/tokens, settings, updates, redirects,
  builds/rollback, backups, deleting submissions). Assistant tokens are not
  users: they work in their own draft like a contributor and never publish;
  each token records which admin created it.
- **Admin menu.** A side menu whose sections open to list their sub-pages,
  and show them in a flyout on hover or keyboard focus (CSS only). The menu
  is one list in `src/Admin/views/_menu.php`; items carry the lowest role
  that sees them.
  - Dashboard: Home, Updates (admins; Lou itself, see 6)
  - Pages: All pages (with links to each collection's entry list), Menu,
    Site details, Shared links
  - One section per collection (4.1), named after it: All entries, Add new,
    and one item per taxonomy it uses (the terms page)
  - Media (every uploaded file, see "Media" below)
  - Review (with the number of staged changes)
  - History: Changes, Undo a publish
  - Forms (the form submissions inbox, route `submissions`; Forms plugin), Subscribers (Newsletter plugin)
  - Users: All users, AI assistants
  - Theme: Themes (design zip upload and the theme library, see 6), Custom CSS
  - Backups: All backups, Create backup, Restore a backup
  - Settings: General (site address, admin language, admin folder), Email,
    Search engines (6.2), Redirects (6.1), Custom code, Security
  - Profile
- **Media** (`?r=media`, contributors and up), like WordPress's Media
  library. It lists the files in `site/assets/uploads/` of the person's draft
  as a grid of thumbnails or a list, filtered by type (images, videos, audio,
  PDFs, documents, archives, other), by folder and by name, sorted by date,
  name or size. The theme's images (the rest of `site/assets/`) are shown
  under "Theme images": they can be replaced, but not moved or deleted. They
  still belong to the design, so a replaced one shows in Review as a design
  change and the next design upload or theme switch may bring the theme's
  version back (the UI says so).
  - *Uploads*: several files at once (or dropped on the box). Images go
    through `ImageProcessor` (resized, re-encoded to WebP). Other files go
    through `FileUpload`: an allow-list of extensions (video: mp4, webm, ogv,
    mov up to 200 MB; pdf, office and OpenDocument files, rtf, txt, csv, zip,
    mp3, m4a, ogg, wav, epub up to 50 MB) whose sniffed MIME type must fit the
    extension, stored as they are. SVG, HTML, scripts and PHP are refused.
  - *Folders are virtual.* They only sort the Media page and are kept in
    `site/media.json` (`folders`, and per file its `folder` and upload
    date), three levels deep at most. Moving a file, or renaming or removing
    a folder, never changes a file's address, so nothing that links to it
    breaks and no redirects are needed. Removing a folder moves its files up
    a level.
  - *Where a file is used.* Every file shows how many site files mention its
    address: content and collection JSON, `config.php`, `menu.json`,
    `code.json`, templates, and styles and scripts under `assets/` (for theme
    images also the path below `assets/`, as `$v->asset()` names it). A
    file's page lists them, with links to the page, entry or Site details
    that uses it, and an "Unused" filter shows the files nothing uses.
  - *Replace* uploads a new file to the same address (images are re-encoded
    to the old file's format; other files must have the same extension).
    When an image's size changes, the `width`/`height` of every `{src,
    width, height}` in content that points to it is updated too. The live
    site's `?v=` hash on image addresses changes with the file, so browsers
    fetch the new one.
  - *Crop* (`?r=media-crop`, images other than SVG): the crop box picks the
    part to keep, saved as a new image next to the original (same folder) or
    in place (`as=replace`, the address stays and sizes in content follow,
    as for Replace).
  - *Delete* and *Clean up unused files* (`?r=media-cleanup`: every unused
    upload, ticked; each one is checked again before it is deleted) work on
    the draft like any change: Review can bring files back before publishing,
    and History keeps a copy of every deleted file after it.
  - *Picker.* `?r=media-list&type=image|video|file|any` lists the library as
    JSON. A button with `data-media-pick="<type>"` and
    `data-media-target="<input id>"` (optional `data-media-preview`,
    `data-media-label`) opens it in a dialog and puts the chosen address into
    that input. The editor's image dialog and Site details use it: a posted
    `media` address sets the image (with its width and height) instead of an
    upload. So do the image, gallery, video and file inputs of the entry and
    page field forms (`f[<field>][media]`, `f[<field>][_media]` for a
    gallery), checked against the field's kind and `accept`.
  - *Image hints and cropping.* Every image input (the editor's image
    dialog, Site details, entry and page field forms, Replace on the Media
    page) is a `data-image-slot` box. admin.js names the shape the picture is
    shown at in plain words ("This spot shows pictures in a wide shape
    (16:9)") and a size that looks sharp, then checks a chosen file or Media
    pick in the browser before it is uploaded: a different shape or a picture
    smaller than the spot gets a warning and a "Crop to fit" button. The
    shape comes from, in order: the template (`$v->image('hero', ratio:
    '16:9')`, `$v->globalImage(…, ratio: …)`, `$v->editable($path, 'image',
    '16:9')`) or the image field's `ratio`; what the editor measures on the
    page (the `<img>`'s box, `object-fit`, natural size; with the default
    `fill` and the box in the picture's own shape, the current picture's
    shape, since the picture sets it); the current picture's width and
    height. The crop box (pointer and keyboard, no canvas, no library) is
    locked to that shape, with Free and common shapes to choose from. Only
    the rectangle is posted, as `crop=x,y,w,h` fractions of the picture after
    EXIF rotation (`ImageProcessor::crop()` checks it); GD cuts it before the
    usual resize, so the picture is encoded once. Cropping a Media pick, or
    the current picture (the box then sends its address as `media`), makes a
    new upload, so other pages that show the original don't change. The
    admin CSP allows `blob:` images so a chosen file can be shown before it
    is uploaded.
  - Thumbnails and previews come from `?r=media-file&src=…`, which serves
    only library files of the draft, typed by extension (never sniffed),
    sandboxed, and anything but images, video, audio and PDFs as a download;
    files over 32 MB are not sent through PHP.
  - `media.json` and uploads are in the `media` backup part (8.2); in Review
    they show under "Images and files", and uploads are never diffed as text.
- **Collection screens (4.1).** All of them are open to contributors and write
  to the person's draft through the same code as the MCP entry tools, so the
  schema checks are the same.
  - *Entry list* (`?r=entries&collection=<id>`): the entries in the
    collection's own order, filtered by language, term or a search; each row
    shows the sort value, terms, which languages exist (a missing one links
    to the form to add it) and whether the entry is live, in the draft or
    waiting for review. Rows can be edited, opened in the page editor (for
    entries with pages), duplicated (in every language, "(2)" and "-2" added
    to titles and slugs) or deleted. A fold lists the collection's fields.
  - *Entry form* (`?r=entry&collection=<id>&id=<id>&lang=<lang>`): built
    from the schema, one input per field type (rich text gets a small
    toolbar, lists get add/move/remove rows, images and galleries upload like
    the editor's images). Fields that are the same in every language are
    marked; they and the terms go to `shared.json`. A missing language opens
    as a copy of the default language to translate. Web address and search
    engine settings and the list position sit in folds; only admins change
    slugs. An emptied field is removed from the file.
  - *Order:* a page that lists a collection gets an "Order of the list"
    panel in the editor: newest or oldest first (the collection's date
    field), A to Z, Z to A, manual, or the collection's default. It sets
    `list.sort` in every language of the page, so entries added later take
    their place by themselves. With manual order the panel and the entry
    list ("Change the order", shown when the collection or a list page sorts
    by `order`) have a list to drag, or move with ↑/↓, saved in one go.
  - *Page fields* (`?r=page-fields&page=<id>&lang=<lang>`): the same form
    for a page whose template has a field schema (4.1), linked from the
    Pages list ("Fields") and the editor ("All fields in a form", which
    also opens an entry's form). It saves into the page's language file in
    the draft, with undo like the editor.
  - *Terms* (`?r=terms&taxonomy=<id>`): one row per term with its name in
    every language, the slug per language in a fold, the parent for nested
    taxonomies and the number of entries. Contributors may add and rename
    terms unless the taxonomy sets `editors_add_terms: false`; only editors
    and admins delete them (which also takes them off every entry).
- **Updates.** Admins check for and install Lou updates under Dashboard →
  Updates (see 6). When an admin opens the admin and no check ran in the
  last 24 hours, `admin.js` asks for one in the background
  (`var/update-check.json`), so no page waits for GitHub and there is no
  cron; a new version shows as a badge on Dashboard and Updates.
- **Email** (Settings → Email, admins): sender, "write to a log file" or
  SMTP, and a test email. The SMTP password goes into `var/secrets.json`
  and is never shown again. SMTP settings in `.env.php` still work until
  the admin values are saved.
- **Users page.** A list (name, email, role, last login, invited) and an
  invite form; each user has an edit page (role, email, send a new invite or
  a password reset link, sign out everywhere, remove, and their recent audit
  log entries behind an accordion). Best practices built in:
  - *Invites, not admin-set passwords:* inviting creates the user with no
    password and emails a one-time link (48 h) where they choose one and are
    signed in. If email isn't set up the admin gets the link, shown once, to
    pass on. Admin password resets work the same way. Links carry a random
    256-bit token; only its SHA-256 is stored, one link per user.
  - *Forgot password* on the login page: by user name or email, a one-hour
    link, the same answer whether or not the account exists, at most 5
    requests per IP and 3 emails per account an hour.
  - *Passwords:* `password_hash` (rehashed at login when PHP's default
    changes), at least 10 characters, no composition rules or expiry (NIST
    SP 800-63B), but common passwords, single repeated characters and the user
    name plus a few characters are refused (`PasswordPolicy`).
  - *Changes apply at once:* the role is read from `users.json` on every
    request. Each user has a session version (`sv`); a password change, a
    reset link being used or "Sign out everywhere" bumps it, and every session
    started before ends on its next request (the current one carries on after
    your own password change). Removed users are signed out the same way.
  - *Last-admin protection:* the last administrator can't be demoted or
    removed; nobody removes themselves or changes their own role.
  - *Rate limits:* failed logins are counted per IP, per account (any IP)
    and per known browser over the last hour; never a permanent lock. Only an
    IP is paused (10 failures by default, for every account), so strangers'
    guesses can't keep the real user out. An account that reaches its limit
    (20 by default) asks for the security check at every login instead, the
    built-in one even when the check is off. Wrong two-step codes for an
    account (only possible with its password) pause that account's code step at
    the account limit. Both limits are set on the Security page (Login
    protection), which also shows failed logins of the last 24 hours, paused
    IPs and accounts asking for the check, with a button to lift them all
    (`php lou protection unblock`). When an account reaches its limit, its
    owner is emailed once (can be turned off) and the audit log gets
    `login-guarded`.
  - *Known browsers:* a successful login sets an HttpOnly, SameSite=Lax cookie
    (`__Host-kb` over HTTPS, `kb` otherwise) for 180 days: user, random device
    id and expiry, HMAC-signed with a key derived from the app key and bound
    to the user's session version, so a new password or "Sign out everywhere"
    voids it (`KnownBrowser`). A request with a valid cookie for the account
    being logged in to skips the IP pause and the security check (unless it is
    set to every time) until that browser has itself made as many failures as
    the IP limit this hour. The password is still needed.
  - *Login security check:* never, every time, or (default) after 3 failures
    from the IP or for the account this hour. Built-in check (default),
    Turnstile or reCAPTCHA. When it is due and not passed, the password isn't
    checked and the attempt counts against the IP only (and the known browser,
    if any). "Forgot password" asks for it when the login page would.
    Turnstile/reCAPTCHA can only be chosen once their keys are in; if the
    secret goes missing later, the check is skipped (and logged) rather than
    locking everyone out. `php lou protection login-captcha off` switches it
    off from the server. The admin folder's `.htaccess` sends a policy that
    allows the two services (`AdminApp::CSP_CAPTCHA`); `admin.php` sends its
    strict `AdminApp::CSP` on every page except a login or forgot page that
    shows them, and browsers enforce both headers.
  - Every user change, login, invite and reset is in the audit log.
  - *Two-step login (TOTP, RFC 6238)*, optional per user on the Profile page:
    a QR code (drawn as SVG by `Support\QrCode`, no library) or the key to
    type, confirmed with a first code; then 10 recovery codes shown once
    (SHA-256 stored, each works once). Login asks for the code after the
    password (a 5-minute pending step, not a session); codes work once, one
    30 s step of drift, wrong codes count towards the login limits. A reset
    link doesn't skip the code. Turning it off or renewing recovery codes needs
    the password. Admins can **require it for everyone** on the Security page
    (`require_2fa` in `var/settings.json`, never from `site/config.php`, so an
    assistant's draft can't turn it off; they must have it on themselves
    first): people without it can only set it up. Admins reset it for a lost
    phone (also `php lou user 2fa-reset NAME`), which signs the user out.
- **AI assistants** are a sub-page of Users (Users → AI assistants): bridge
  tokens with ready-to-paste connection snippets, signed-in apps (OAuth
  grants, see 9) and app credentials.
- Sessions are hardened: their own save path in
  `var/sessions`, strict mode, a `__Host-` cookie with Secure, HttpOnly and
  SameSite=Lax (Strict would sign people out when they open an admin link
  from another site), a 2 h idle and 12 h absolute timeout, CSRF tokens on every
  POST, a same-origin check, and login rate limiting.
- **Admin address (optional, Settings → Security).** `admin_host` makes the
  admin answer only on its own address, such as `admin.example.com`: a cPanel
  subdomain or alias whose document root is the site's own web folder (not a
  separate one: the editing preview must be same-origin with the admin,
  because the editor talks to it with postMessage). On any other address
  `admin.php` is the same plain 404 as an unknown page, never a redirect, so
  the site doesn't say where its admin is. The web root's `.htaccess` makes
  the admin address serve only the endpoint folder and `/.well-known/`
  (AutoSSL), so it never shows a copy of the site. The public pages, forms,
  share and live links and the assistants' connection (`mcp.php`,
  `oauth.php`) stay on the site address; `oauth.php?authorize` sends the
  approving person to the consent screen on the admin address, and emailed
  invite and reset links use it too. The session cookie is host-only
  (`__Host-`), so the public site never receives it, and scripts on the live
  site (custom code, third-party tags) are cross-origin to the admin.
- **Cloudflare Access (optional).** A Host header is written by the client,
  so the address alone only hides the admin. With `cloudflare_access`
  (team domain + application AUD tag) every admin request must carry a
  valid `Cf-Access-Jwt-Assertion` token: RS256 signature against the team's
  public keys (cached in `var/cloudflare-access.json`, fetched again after
  6 h or for an unknown key id, at most every 5 minutes, cached keys used
  when Cloudflare can't be reached), issuer, audience and expiry. Refused
  requests get the 404, and Access failures are noted on Dashboard →
  Site health (at most once a minute, section 8.5). Verified requests take the visitor's IP from
  `CF-Connecting-IP` for the login limits; without a verified token that
  header is ignored.
- Both settings can only be saved from a request that already meets them
  (the admin open on the new address, with a valid token for the typed team
  and AUD), so the Security page can't lock anyone out. Both live in
  `var/settings.json`; the same keys in `.env.php` win, which is the way back
  in: `'admin_host' => ''` or `'cloudflare_access' => false` take effect at
  once, without a rebuild.
- **Previews are static builds at secret URLs** (`/_lou/p/<128-bit token>/`)
  inside the web root, so they need no PHP to view and work on any host.
  They're never indexed, survive publishing, and expire. The admin's editing
  preview has the editor script injected. Shareable preview links are clean
  copies for the client.
- **Inline editing:** the admin loads the editing preview (with
  `data-lou-field` markers) in an iframe. Clicking a marked element edits
  it: plain text is edited in place (contenteditable, Enter or a click
  outside saves, Esc cancels), rich text (`editable(..., 'html')`) opens in
  the sidebar's **Edit text** box, and images open an upload/replace
  dialog. Saving writes the JSON field into the person's **draft** (see
  8.1) and rebuilds their preview.
- **Rich text editor** (`rich.js`, `window.LouRich`): one editor for the
  page editor's sidebar and the entry and page fields forms, so both have
  the same buttons, shortcuts and behaviour. Buttons: Bold, Italic, Link,
  H2, H3 (clicking again turns the heading back into a paragraph), bulleted
  and numbered list, Clear formatting (bold, italic and links of the
  selection, or of the paragraph the cursor is in); they show whether the
  cursor's text has that format. Shortcuts: Ctrl/⌘+B, I, K (link), Z
  (undo), Shift+Z or Y (redo); Ctrl+U does nothing (no underline: it reads
  as a link). Undo and redo are the editor's own steps (each button, paste
  and link, and typing a pause at a time), the same in every browser.
  Spots that can't hold paragraphs (the marked element is a `<p>`, a
  heading, `<span>`, `<a>`, a table cell, …) get only Bold, Italic, Link
  and Clear, and Enter makes a line break there; other spots (a `<div>`,
  `<section>`…) and the forms get everything, Enter starts a new paragraph
  and Shift+Enter a line break. An empty box starts with a paragraph, and a
  line typed straight into the box becomes one before Enter, so browsers
  never make `<div>` lines. **Paste** keeps only what the toolbar makes:
  paragraphs, bold, italic, links and (where allowed) H2/H3 headings and
  lists; bold and italic set with styles (Google Docs, Word) become
  `<b>`/`<i>`, other headings become H2/H3, images, tables, classes and
  styles go. Plain text pastes with blank lines as paragraphs. Pasted HTML
  is put in by the editor itself, not `execCommand('insertHTML')` (Chrome
  turns it into style attributes, which the CSP blocks). The **link
  dialog** offers "Page on this site" (the draft's pages and the entries of
  collections that have pages, from `?r=link-pages`) or a web address:
  `www.…` gets `https://`, an email address `mailto:`, and an address that
  wouldn't survive sanitising (`contact/`) is refused with a message
  instead of disappearing on save. A page link is saved as
  `href="page:<id>"`. In the page editor the box shows each change on the
  page as it is typed; Done, Ctrl+Enter or a click outside saves, Esc or
  Cancel puts the text back, and the sidebar is wider while the box is
  open. A required rich text field in a form says so itself (the hidden
  textarea can't show the browser's message).
- **Rich text on the server** (`Html::sanitise()`): besides the allow-list,
  a `<div>` holding only inline content becomes a `<p>` (a line typed in a
  browser) instead of being unwrapped into the previous line; when the text
  has any block (paragraph, list, heading…), loose text between blocks
  becomes a paragraph; empty formatting (`<b></b>`), empty paragraphs and
  bare `<span>`s go. Text without blocks stays inline, so a field the
  template prints inside its own `<p>` keeps working.
- **Site details** (editors): a form for the shared texts every page uses,
  per language: `content/site/<lang>.json` (company, address, contact
  details, footer) and, behind an accordion, `content/strings/<lang>.json`
  (labels and buttons). The page says plainly that these texts appear on
  every page. Only existing text values change (nested one level at most,
  e.g. `social.facebook`), as plain text, into the person's draft; Review and
  publish work as for page edits, and a publish rebuilds every page. Shared
  images (objects with a `src`) get an upload and a description field: a new
  file replaces the image in every language, the description is per language.
  Texts marked with `$v->editableGlobal()` and images printed with
  `$v->globalImage()` can also be clicked in the editor (purple outline, with a
  note that the change shows on every page); those edits have undo like page
  edits.
- **Menu** (editors, Pages → Menu): the menu as a list with buttons to move an
  item up or down, put it under the item above (a submenu, at most two levels
  unless `menu.json` already nests deeper, three at most), take it out of a
  submenu, remove it from the menu or add a page back. The same page edits
  the `menu_label` of each page for one language. Saving writes `menu.json`
  into the person's draft (pages must exist and appear once; extra keys on
  items are kept) and goes through Review. Items can also be dragged by
  their handle (top of a row: before it, bottom: after it, middle: into its
  submenu; onto "Not in the menu": out). Pages that aren't live carry their
  Hidden / Only with the link badge and keep their place. "Not in the menu"
  lists pages in tree order. Page settings in the editor have an **In the
  menu** box (`in_menu`, with `in_menu_sent`): ticking it adds the page at
  the end of the menu or under its parent's item, unticking takes it out
  (its sub-items take its place), in every language.
- **Custom code** (admins only): HTML that live builds put just before
  `</head>` and just before `</body>` on every page, for analytics, tag
  managers, cookie banners and chat widgets. Stored in `site/code.json`
  (`{"head": "…", "body": "…", "csp": {"connect-src": ["https://…"]}}`), so
  it goes through draft, Review, publish and History like any other change;
  the save is CSRF-checked and audit-logged. Editors and contributors can't
  open the page or bring an old version back from History. Previews, share
  links and the editor never get the code: they are served from the admin's
  own folder (same origin as the admin, with its own strict CSP), where
  third-party scripts must not run. The live CSP is extended at build time
  with exactly what the code needs: a `sha256` hash per inline `<script>` /
  `<style>` (never `'unsafe-inline'`), the origins of `<script src>`,
  `<iframe src>`, `<img src>` and stylesheet links, plus the extra sources the
  admin lists per directive (`script-src`, `connect-src`, `img-src`,
  `frame-src`, `style-src`, `font-src`) behind a "Technical details"
  accordion. Sources end up in `.htaccess`, so only hosts, origins, a few
  schemes (`https:`, `data:`, `blob:`, `wss:`), hashes and the keywords
  `'unsafe-inline'`, `'unsafe-eval'` and `'wasm-unsafe-eval'` are accepted, on
  save, in the bridge and again in the build. The page warns about what the
  CSP blocks whatever is allowed (inline event handlers, `style=`
  attributes, `javascript:` links). `code.json` is read-only for assistants:
  the bridge lets them read it but refuses `write_site_file` and
  `delete_site_file` on it, and `submit_for_review` leaves out any change to
  it, because editors can connect assistants and publish their work.
  Previews leave the code out, and the editor, Review and the Custom code
  page say so whenever there is custom code.
- **Custom CSS** (Theme → Custom CSS, `?r=custom-css`, admins only in the
  admin): one code box for site-wide CSS, stored in `site/custom.css`. It is
  not part of the theme, so uploading or switching a theme leaves it alone.
  Every rendered page (live, previews, share links, the editor, themed error
  and maintenance pages) links it right before `</head>`, after the theme's
  stylesheets, as `<link rel="stylesheet" href="/custom.css?v=<hash>">`
  (with the preview's URL prefix); builds copy the file to `/custom.css`.
  A real file keeps it cached and allowed by the strict CSP (`style-src
  'self'`), unlike a `<style>` block in custom code. Saving goes into the
  person's draft, then Review, publish and History (label "Custom CSS (every
  page)", line diff); an empty box removes the file. `CustomCss::check()`
  refuses HTML/PHP tags (`<style>`, `<script>`, `<?`, `<!--`…), invalid
  UTF-8 and more than 256 KB. `CustomCss::warnings()` reports unbalanced
  braces, unclosed comments and strings (with line numbers) and files loaded
  from other sites (`@import`, `url()`), which the CSP blocks; they don't
  stop a save and also appear as build warnings. The box indents with Tab /
  Shift+Tab (Esc, then Tab leaves it). Unlike `code.json`, assistants may
  write and delete `custom.css` (`write_site_file` adds the warnings to its
  answer): a stylesheet runs no code, and design is their job. It counts as
  design in backups, is scanned for Media usage, and "Download the current
  theme" adds it to the zip (an upload ignores it).
- **Long settings pages** (Security, MCP, Spam protection, General, Email, Custom code) fold each section into a card
  (`Lou\Admin\FoldCard`: native `<details>` with title, status badge and a one-line summary; admin.js
  opens the one a #link names and remembers open cards per page in `localStorage`).
- **Security** (admins only): the live site's CSP mode, a server setting
  (`csp` in `var/settings.json`, never from `site/config.php`): `strict`
  (default, the header from `stubs/.htaccess` plus what the custom code
  needs), `report-only` (sent as `Content-Security-Policy-Report-Only`, so
  browsers log what would be blocked) or `off` (no CSP header; the other
  security headers stay). Saving rebuilds the live site and is audit-logged.
  The admin folder and previews always keep their own strict policy. The same page
  holds the "require two-step login for everyone" switch (moved from Users,
  which now shows its state and links here), and Login protection (limits,
  the login security check and the owner email, see Users above; `protection`
  in `var/settings.json`, which `site/config.php` can't set).
  **Browser features** sets the live `Permissions-Policy` header for camera,
  microphone and geolocation (`Lou\Build\PermissionsPolicy`): each is off
  (default, `camera=()`), "this site only" (`camera=(self)`) or "this site and
  these addresses" (`camera=(self "https://chat.example.com")`, https origins
  only, at most 10, full addresses cut down to their origin). Those origins
  are also added to the CSP's `frame-src`, because they only matter as
  frames (which also need an `allow="camera"` attribute). Other features keep
  the browser's defaults. A server setting (`permissions` in
  `var/settings.json`, never from `site/config.php`, never over MCP); saving
  rebuilds the live site and is audit-logged. The admin folder's `.htaccess`
  keeps all three off for the admin, previews and share links.
- **Repeating items:** elements marked with `$v->item()` show a small
  toolbar on hover or focus: Duplicate, move (↑↓ or ←→, picked from the
  layout), and Delete (with an inline "Delete this?" step, no browser
  dialog). The server only changes an existing list in `fields`; the last
  item can't be deleted, and a list holds at most 100 items. The change is
  made in **every language whose list has the same length**, so item N is the
  same item everywhere; each language copies its own text. Languages whose
  list differs are left alone and named in the editor's status line. A
  duplicated image is replaced by clicking the copy (the normal image dialog).
- **Paragraphs inside rich-text fields** (`editable(..., 'html')`) get the
  same toolbar per top-level block (paragraph, list, heading): duplicate,
  move up/down, delete (not the last one). This is done in the browser on
  the field's HTML and saved like a text edit (sanitised on the server, one
  undo step). It is hidden while a text is open in the sidebar.
- **Undo/redo** in the editor (buttons, Ctrl+Z, Ctrl+Shift+Z/Ctrl+Y), per
  person and per page, kept on the server in `var/undo/` (last 50 steps), so
  it survives reloads. Every editor change records the page's content files
  before and after. Undo only applies while those files still match what the
  change produced; if something else changed them since (a publish, an
  assistant, another tab), the step is dropped with a message instead of
  overwriting newer work. A new edit clears that page's redo steps. This is
  separate from History (8.1), which records publishes.
- **Local backup of typing:** while a field is being edited, `editor.js`
  keeps its text in `localStorage` (`lou:unsaved:<page>:<lang>:<field>`)
  until the save succeeds. If the tab closes, crashes or the save fails, the
  next load of that page asks: "Restore my text" or "Keep the saved version"
  (and warns when the saved version changed meanwhile). Restoring goes
  through the normal save, so the server still sanitises it.
- **Visibility (4).** Pages and entries can be hidden, shown again or made
  "Only with the link" by anyone who can edit (contributors too). It goes to
  the person's draft like any edit and goes live through Review and publish;
  there is no shortcut past Review. The Pages list and the entry list have a
  one-click **Hide** / **Show on the site** per row and a badge for pages
  that aren't live ("Hidden", "Hidden with its parent", "Only with the link");
  the entry list adds All / Live / Only with the link / Hidden tabs and Hide or
  Show for the ticked entries; the entry form has the same switch at the top;
  the editor has an "On the site" panel (open while the page isn't live) with
  the three choices and, in a fold, "Change only the {lang} version". Route
  `POST ?r=visibility` (`id` or `ids[]`, `visibility`, `lang_only` + `lang`,
  `back`). Review describes the change as "On the site: Live → Hidden".
  Duplicating an entry makes a hidden copy, so a half-changed copy can't go
  live with someone else's publish.
- **Adding, copying and deleting pages** (see 4, *Adding, copying and
  deleting pages*): **Add a page** on the Pages list (`GET/POST ?r=page-new`:
  `title[<lang>]`, `from` = a page type or `copy:` with `copy`, `parent`
  (`-` = top level), `menu`, `slug[<lang>]`), **Duplicate** on every page
  but home and not-found (`POST ?r=page-duplicate`), and **Delete**
  (`GET ?r=page-delete&page=…` asks where visitors go, `POST` with `to` =
  `parent`, `page` + `to_page`, or `gone`). Templates listed in
  `config['admin']['repeatable']` (e.g. `['job']`) let contributors delete
  those pages too. All of it happens in the person's draft.
- **Profile and admin languages.** Every user has a Profile page (the user
  name in the top bar) with their own preferences, stored with the user in
  `var/users.json` under `prefs`: admin language (English or Hungarian),
  time zone (the browser's, or a fixed IANA zone), date and time format,
  the content language the editor opens in, the page shown after login, the
  appearance (the device's light or dark setting, or always Light or Dark),
  a colour theme (Blue, Teal, Purple or Graphite), and a password change. Dark mode is a second palette of the CSS custom
  properties in `admin.css`: it applies under `prefers-color-scheme: dark`
  unless `<html data-theme="light">`, and always under `data-theme="dark"`.
  The server writes `data-theme` and a matching `<meta name="color-scheme">`
  for a user's explicit choice, so the page is drawn in it from the first
  paint without a script. Login, installer and other signed-out pages follow
  the device. The editor's site preview keeps the site's own colours. Both
  palettes keep every text colour at WCAG AAA (7:1) against the backgrounds
  it is used on; a test checks the pairs. A colour theme other than
  Blue is written as `<html data-accent="teal">` and overrides only the accent
  family (links, buttons, focus, hover rows) and the side menu and top bar,
  with one block for light and the same dark block twice, like the base
  palette. Every theme is tested at 7:1 in light and dark; Profile previews a
  theme as soon as it is picked (admin.js) and keeps it on save. The admin's language is the user's choice, else
  `admin_language` (Settings, or `site/config.php`), else the browser's
  `Accept-Language`, else English; the login page uses the last three.
  Every admin text, including the inline editor's hints and item toolbar
  inside the preview (`editor.js` reads the admin page's `data-i18n`) and
  the error messages of settings, backups and updates (`LouException` text
  with `{name}` values, translated by the admin), has a Hungarian
  translation; `tests/cases/i18n.php` fails on a missing one and on English
  left in the admin's scripts or `editor.js` outside `t('…')`.
- **Tab icon.** Admin tabs (sign-in, admin pages, the editor) show the
  live site's own icon, so they are easy to tell apart from other sites'
  admins; the top bar keeps Lou's logo. Live builds read the icon links of
  the home page in the default language (`<link rel="icon">`, SVG first,
  then `apple-touch-icon`; from templates or custom head code) and copy the
  file into the endpoint folder as `site-icon.<ext>` (`Lou\Build\SiteIcon`),
  which the admin links. That works on a separate admin address (it serves
  only the endpoint folder) and within the admin's `img-src 'self'`. Only a
  file in the build counts: no other site, no `data:`, svg/png/ico/gif/webp/
  jpg, at most 1 MB. An SVG is copied only when it holds nothing that could
  run (`Html::svgIsSafe()`, the same check assistants' SVGs get: no script
  or foreignObject element with or without a namespace prefix, no event
  handlers, no `javascript:` even when written with character references,
  no DTD). The endpoint `.htaccess` also sends the copy with a sandboxing
  CSP, so an SVG opened directly runs nothing on the admin's address. On
  nginx or Caddy, add the same header for `site-icon.*` in the endpoint
  folder (`add_header Content-Security-Policy "default-src 'none';
  style-src 'unsafe-inline'; sandbox" always;`). Without a usable icon the admin shows Lou's `icon.svg`.
- **Admin scripts.** Plain files in the endpoint folder, no build step.
  `admin.js` (confirmations, busy buttons, copy buttons, local times,
  folding sections, the mobile menu, the menu editor) loads on every admin
  page and shares `window.LouAdmin` (`t`, `csrf`, `self`, …). The rest load
  only on pages whose HTML has the elements they wire up
  (`Lou\Admin\Scripts`): `rich.js` (the rich text editor, also in the
  editing preview), `admin-fields.js` (entry form rich text, repeating
  rows, manual order), `admin-media.js` (the Media page, the picker, image
  hints and cropping) and `admin-editor.js` (the page editor's sidebar,
  after `admin-media.js`).
  Translations are plain PHP arrays in `src/Admin/lang/<code>.php`, keyed by
  the English text (`$t('Log out')`), so English needs no file and a missing
  translation falls back to English; a test checks that every text has a
  translation with the same placeholders and tags. Times are rendered as
  `<time>`: in the chosen zone on the server, or in UTC for `admin.js` to
  show in the browser's zone. These are admin-only: the public site's
  languages and strings are unaffected.

### 8.1 Drafts, staging, publishing and history

```
your draft ──submit──▶ staging (shared) ──publish──▶ site/ ──build──▶ public/
```

- **Drafts.** Every admin user and every assistant token has its own draft
  in `var/drafts/<owner>/`: a copy of what they see (staging if open,
  otherwise `site/`) plus a `base` snapshot. Edits only touch the draft, so
  nobody sees anyone else's unsubmitted work. Untouched files follow
  upstream automatically (rebase), so a draft always shows the latest
  staged and published state plus the person's own changes. A draft with no
  changes left is deleted.
- **Hard links, not copies.** Drafts, staging, previews, live builds,
  archived builds and History link the files they share
  (`Fs::copyFile(…, link: true)`), falling back to a copy where the file
  system can't (another disk, `link()` disabled). So a site with large
  uploads costs disk space and copying time once, not once per draft or
  preview, and comparing a draft with its base skips linked files without
  reading them. This is only safe because Lou never writes into an existing
  file in place: `Fs::write()`, `Fs::copyFile()`, uploads and image
  processing all write a temp file and rename it over the old name, so the
  other links keep the old contents. New code must do the same. The
  "not published yet" check hashes `site/` with a cache of file hashes
  (`var/cache/file-hashes.json`, keyed by inode, size and modification time).
- **Submit** copies only the files the draft changed into staging
  (`var/staging/`, opened from `site/` on first use) and records who
  submitted what, with an optional summary.
- **Merging field by field** (`Support\JsonMerge`, decided 2026-12-08). When a draft rebases and a
  JSON file changed both in the draft and upstream, the two are merged key by key against the base:
  objects per key, lists of the same length on all three sides per item, anything else (a list that
  grew or was reordered, a changed type) as a whole. If nothing clashes, the draft takes the merge and
  its base takes upstream's version, so two people changing different texts of one page, or of one
  strings file, never see a conflict. Only a value both changed differently is a **conflict**; other
  files (templates, CSS, images, a file added or deleted on one side) conflict as a whole. The conflict
  screen lists each value with "Theirs" and "Yours" (plain text, labelled like Review), one choice per
  value, plus "Keep all of theirs" and "Use all of mine"; either way the rest of both sides' changes
  stays (`Workspace::resolve()`). The old "overwrite" (`force`) now also only replaces the values that
  clash. Assistants get the clashing values (theirs and yours) in the `submit_for_review` error and
  call it again with `keep: "mine"|"theirs"` after asking the user. Staging against live (a restore
  meanwhile) still compares whole files.
- **Who else is on a page** (`Content\Presence`, decided 2026-12-08): a heads-up, never a lock, because
  drafts already keep people apart and clashes are settled at submit. The editor, the entry form and the
  page fields form show "Anna is editing this page now" and "Anna has changes on this page that aren't
  submitted yet"; Pages and the entry lists mark such pages ("Also on it: Anna"). "Editing now" comes
  from the open screen: it pings `POST presence` every 60 s while the tab is visible (one file per owner
  in `var/presence/`, counted for 150 s, so a closed tab or a sleeping laptop drops off by itself), says
  "left" with a beacon when it closes (only the tab that pinged last counts, so a reload isn't undone),
  and a ping doesn't count as activity for the idle sign-out. "Unsubmitted changes" are the files other
  drafts changed under the page's folder; shared files (strings, site details, menu, templates) belong to
  no single page. Assistants are shown by name ("Claude (assistant)"); they get the same heads-up in
  `write_site_file`, `delete_site_file`, `get_entry` and `save_entry` results, and `describe_site` lists
  `others_working_on`. File reads stay exactly the file.
- **Staging** is the shared, reviewable next version of the site, with a
  stable preview link, diffs, the submitters' summaries, validation
  problems and the redirect report. Every submit (person or assistant)
  builds the staging preview straight away. **Anyone who can edit can
  publish or reject it** (decided 2026-11-25). Reject discards staging;
  drafts stay. Single changes can be taken off staging again ("Undo",
  `staging-revert`): the file returns to the live version.
- **The Review screen** is written for clients first (2026-11-25): a
  draft → staging → live strip, then each change in plain words
  (`Content\ChangeList`: "About us (English)", "Stylesheet: site.css"),
  grouped (pages, site-wide text, menu and settings, design, images). JSON
  content shows the fields that changed, short values as old → new and long
  texts as a word diff with a few words of context; templates and styles
  show added/removed line counts. Each change has **Edit** (pages: opens
  the editor, the edit lands in the draft on top of staging) and **Undo**.
  File paths, build warnings and line diffs sit under "Technical details".
- **Publish** checks the staging revision (no blind publishing of
  something that changed during review), validates, takes a safety backup,
  records history, copies the changed files into `site/`, builds live,
  and optionally commits `site/` to Git (`'git' => ['commit' => true]`; run
  without a shell, never pushes). Files changed in `site/` since staging
  opened (a restore, a rollback edit) are conflicts that need "overwrite".
  `redirects.json` is always merged by `from`, because live builds add
  automatic redirects.
- **Previews after a publish.** A publish, a submit, Rebuild now and the
  settings that rebuild the site only mark the other previews out of date
  (`stale` in `var/previews.json`, `Previews::markStale`), because each is a
  full build and together they made a publish on a big site several times
  slower than the live build. They are rebuilt after the response is sent
  (`Previews::afterResponse`, from admin.php and mcp.php: with
  `fastcgi_finish_request()` or `litespeed_finish_request()` the person
  doesn't wait; without either, each later request rebuilds one), and the
  editor rebuilds its own preview first when it is opened out of date.
  Until then a preview link shows its last build.
- **Saving updates only what the edit touched** (`Previews::refresh`,
  `Builder::partial`). Saving in the editor or a form, and opening the
  editor after a rebase, bring that person's previews up to date straight
  away, but without a full build when they don't need one. A preview build
  records what each page read of other content (`Site::startReads`):
  `page:<id>` (a page, fields included), `meta:<id>` (title, menu label,
  visibility and the like, as menus, breadcrumbs and language links read
  them through `Site::pageMeta`), `collection:<id>|<lang>` (any entry of a
  collection) and `all` (the page list, e.g. `children()`). That, a hash of
  each page's address/template, display data and fields, and the size,
  time and inode of every source file are kept in
  `var/preview-state/<token>.json`. The next refresh compares the files:
  when only page or entry content (`content/pages/`, `content/entries/`)
  and assets changed, it re-renders the changed pages and every page that
  read them, and links the changed assets; anything else (templates,
  settings, menu, shared texts, definitions, a new or deleted page, a
  changed slug, template, parent or visibility, a Lou update) builds the
  preview whole. On a 5,000-page test site an edited text re-renders 1 page
  in 0.35 s instead of a 12 s build; a title shown in the menu still
  re-renders every page. The preview's search index waits for its next full
  build. Theme previews are always built whole.
- **History** (like WordPress revisions, but for every file, templates
  included): each publish stores the old and new version of every file it
  changed in `var/history/<id>/{before,after}/` with who submitted which
  files (and their summaries), who published it, and the live build it
  produced. The History page lists publishes, per-file history and
  diffs. "Undo this publish", "Undo just this file" and "Restore this
  version" put those versions into the person's draft, so they go live
  through the normal submit and publish. Configurable:
  `'history' => ['keep' => 200, 'days' => 0]` (last N publishes / max age,
  0 = no limit), or `'history' => false`.
- **Live viewer links** show the client changes as the editor makes them.
  They work like shareable previews of the editor's draft, valid for a day,
  but every rebuild also writes a static `version.json` next to the
  preview. `viewer.js` fetches it every 2.5 s while the tab is visible and
  reloads at the same scroll position when it changes. No PHP, websockets
  or extra service. Collaborative editing may come later.
- The editor has a language switcher. Edits apply to the language being
  viewed, and a "missing translations" list shows pages without a file for
  some language.
- Renaming a page (changing its slug) is allowed for admins, and the redirect is
  created automatically (6.1).
- Image upload checks the MIME type, re-encodes through GD (which strips
  EXIF and payloads), and generates responsive sizes and WebP.
- **Undo a publish** (History → Undo a publish, admins only, the old Builds
  page): every live build is kept in `var/builds/`, and rolling back swaps an
  earlier build in at once. Content isn't changed, so the next publish builds
  from it again. To bring old content back, use History → Changes instead.
- **Shared links** (Pages → Shared links, admins only): every shareable
  preview and live viewer link that hasn't expired, who made it, and Revoke.
- **Forms and subscribers** (editors and admins): the stored form
  entries with the result of each action, CSV export, and deleting (admins).
  Failed actions are re-run by `php lou retry` (cron). Forms has an
  unread badge in the side menu. Opening a submission marks it read; each one
  can be marked read or unread, and "Mark all as read" clears the list (or
  the form it is filtered to). Read state is shared by everyone who can see
  submissions, like a team mailbox, and the first reader is shown. Databases
  from before this start with every existing submission read.

### 8.2 Backups

There's a **single-file backup and restore** of everything that makes up the site.

- **Create:** `php lou backup` or Backups → Create backup in the admin
  produces one `lou-backup-<site>-<date>.zip` containing:
  - `site/` (content in all languages, templates, assets and uploaded
    images, menu, redirects, config)
  - `lou.sqlite`: a consistent snapshot taken with `VACUUM INTO`, so it's
    safe while the site is live (submissions, subscribers, audit log)
  - `manifest.json`: Lou version, date, file list with SHA-256 checksums,
    languages
- **What goes in:** a backup is made of parts, and the admin (Backups →
  Create backup: a checklist with each part's current size, then "Start
  backup now") or
  `php lou backup --parts=… / --exclude=…` picks them:
  - `content`: pages, site texts, menu, redirects, `config.php`
  - `media`: editor uploads (`site/assets/uploads/`)
  - `design`: `templates/` and the rest of `assets/`
  - `database`: the SQLite snapshot
  - `history`: the edit history (`var/history/`), **left out by default**
    because it only matters for undoing old changes and can grow large
  - `themes`: stored themes (`var/themes/`), when there are any

  The manifest lists the parts a backup holds (`history` and `themes` only
  when there were some, so restoring elsewhere never wipes them). Backups
  from before parts existed count as content, media, design and (when it was
  there) the database. The Backups list shows "Everything" or "Partial" plus
  what's in it. Safety backups before a publish or restore always hold the
  default parts, plus whatever the restore replaces.
- **Encoding:** file names are stored as UTF-8 with the zip UTF-8 flag set
  (PHP's `ZipArchive`/libzip does this automatically, verified with
  Hungarian accented names). File contents are binary-safe. Uploaded files
  also get ASCII-normalised names (`árvíztűrő.jpg` → `arvizturo.jpg`),
  so third-party unzip tools never matter.
- **Secrets** (`.env.php`) are **excluded by default**. They can be
  included only with a password, in which case the zip is AES-256 encrypted
  via `ZipArchive`.
- **Restore:** an upload in the admin, or `php lou restore <file>`. Lou
  validates the manifest and checksums and **automatically backs up the
  current state first**. The admin restores into **staging** (refused while
  something else is on staging), so you get a preview link and a redirect
  report before anything goes live, and publishing it works like any other
  change. Because a backup is a zip anyone could have made, its templates and
  `config.php` get the same `TemplateGuard` checks as an assistant's, and
  dotfiles or PHP outside `templates/` and `config.php` are refused.
  **Partial restores:** only the parts the backup holds *and* that are ticked
  (Backups → Restore a backup, or `--parts=… / --exclude=…` on the CLI) are
  replaced; every other part stays as it is (missing parts of `site/` are
  taken from the live site before it goes to staging). Edit history and
  stored themes from a backup get the same checks (no dotfiles, PHP passes
  `TemplateGuard`). The database, edit history and stored themes are
  restored right away; when only those are restored, nothing goes to Review.
  The installer only seeds a site from a backup that holds both content and
  design. The CLI restore needs shell access and replaces `site/` directly.
- **Scheduled:** an optional cron (`php lou backup --keep=14`, add e.g.
  `--exclude=media` for a lighter nightly) keeps the
  last N backups in `var/backups/` (outside the web root). Backups are also
  downloadable from the admin.
- **Clean up:** Backups → Clean up backups deletes old backups by a rule:
  made before a date and time (in the time zone picked under Profile, else
  the browser's), or all but the newest N. It lists what the rule matches,
  every row ticked; untick any to keep, then "Delete ticked backups" (with a
  confirm). Nothing is deleted until that list is sent. Every `.zip` in
  `var/backups/` counts, safety backups before a restore included; the time
  comes from the file name's `-YYYYMMDD-HHMMSS` (UTC), else the file date.
  `php lou backup cleanup --before=DATE --keep=N` does the same and only lists
  what would go until `--yes` is added; with both options a backup goes only
  when it matches both. The cron's `--keep` (and the 30 kept after a publish)
  only prunes `lou-backup-*` files.
- Builds (`public/`) are not backed up, because they're always regenerated
  from the backup.

### 8.3 Maintenance mode

Admins can take the site down for visitors for a while (the switch in the
top bar opens Admin → Maintenance mode; `php lou maintenance on|off` on the
command line). Options: how long (until turned off, or 30 minutes to a day;
with a time set it ends by itself) and a message per language. State lives
in `var/maintenance.json`, a server setting that site files and assistants
can't change (`Build\Maintenance`). Everything visitors get is static: no
PHP runs for them.

- **The page.** While it is on, the live site (and every live build) holds
  `<endpoint>/m/<lang>/index.html`, rendered from `templates/maintenance.php`,
  else `templates/error.php`, else a plain page, with an `.htaccess` there
  that answers 503 with that page as ErrorDocument and `Retry-After` (the
  end time as an HTTP date, or 3600 seconds), and drops the endpoint folder's
  `X-Robots-Tag: noindex`. Search engines keep the pages and come back.
- **Apache and LiteSpeed.** Every live build writes a marked region into the
  web root's `.htaccess` (`# LOU:MAINTENANCE` in `stubs/.htaccess`). Turning
  it on or off rewrites only that region of the live file (atomically, no
  build; a site built before the region existed is rebuilt once). While on,
  every request outside the endpoint folder, `assets/` and `.well-known/` is
  rewritten to `<endpoint>/m/<lang>/` by language prefix, unless the
  `pass` cookie holds the random key of this maintenance period (new each
  time it is turned on) or, with an end time, `%{TIME}` (the server's local
  time, taken from the system zone) has passed it. So it ends without cron.
- **nginx and Caddy** don't read `.htaccess`. The admin's Technical details
  show a one-time snippet (`Maintenance::nginx()`, `::caddy()`) that only
  checks whether `<endpoint>/m/on` exists and whether `<endpoint>/m/pass-<cookie>`
  does, so switching needs no reload. They ignore the end time: the admin,
  the next publish or `php lou maintenance` (cron) turns it off afterwards.
- **Signed-in people** see the live site: while it is on, the admin's site
  link goes to `maintenance.php?pass=…`, a signed, 12-hour link (HMAC with
  the app key) that sets the `pass` cookie (HttpOnly, host-only, no
  `__Host-` prefix because nginx can't name it) and goes home. That stub is
  the only PHP involved, and only admins open it. Previews, forms and the
  admin are in the endpoint folder and are not affected.
- **Tidying up.** Once the end time has passed, the next admin page, CLI
  call or build turns maintenance mode off for good (`heal()`).

### 8.4 Admin bar on the live site

An optional bar at the top of the live site for people signed in to the
admin, with links to the dashboard, **Edit this page** (the editor on the
page and language being viewed), **Review** (with the number of staged and
drafted changes) and the profile, plus the maintenance and MCP states.
Off by default: **Settings → Admin bar** turns it on for the site, and each
user can hide it under **Profile** (`prefs.admin_bar = "off"`). The switch is
the official plugin `admin-bar` (8.6; Settings → Plugins does the same): it
owns the public files `<endpoint>/bar.php` (a plugin stub) and `bar.css`
(`plugins/admin-bar/public/`), so with the bar off neither exists. The
Settings switch installs the copy that came with Lou if needed, and writes or
removes both files and the `.htaccess` region at once, without a build. The
logic stays in core, because admin pages and logout set and clear the cookie:
`Admin\AdminBar`, `Admin\BarEndpoint`, `views/site-bar.php`. Sites that had the
old `admin_bar` setting on get the plugin enabled once on update
(`Plugin\Bootstrap`). No script: the menu is a `<details>`.

- **Visitors get nothing.** Live pages stay the same static files, with no
  script, no link to the admin and nothing that names Lou. While the bar is
  on, every live build (and the switch itself, without a build) writes a
  marked region into the web root's `.htaccess` (`# LOU:ADMIN_BAR` in
  `stubs/.htaccess`, after maintenance mode). It sends GET/HEAD requests for
  existing `.html` files and folders with an `index.html`, outside the
  endpoint folder and `assets/`, to `<endpoint>/bar.php` only when they carry
  the `ebt` cookie with a value of the token's exact shape
  (`AdminBar::TOKEN_RE`). Everyone else, including a visitor with a stray
  cookie of another tool, is served the file by the web server.
- **bar.php** checks the cookie, reads the same static file (only real pages
  inside the web root: no dot segments, dot files or the endpoint folder),
  adds `bar.css` to `<head>` and the bar after `<body>`, and answers with
  `Cache-Control: private, no-store` and `Vary: Cookie`, so no CDN keeps it.
  An invalid cookie gets the plain page, and the cookie is removed. The page
  id comes from `var/manifest.json`.
- **The cookie** (`ebt`, a name other tools are unlikely to use) holds
  `<expiry>.<issued>.<user>.<HMAC>`, signed with the app key over the
  user's session version. HttpOnly, SameSite=Lax, Secure on https. It
  expires when the admin session would without more activity: 2 hours after
  the admin page that set it (each one refreshes it), never after the
  session's 12 hours.
  It shows the bar and nothing else: every link still needs the admin login.
  Logging out removes it and makes every token issued before it worthless
  (`bo` in `users.json`); "sign out everywhere" and password changes end it
  through the session version.
- **Where it is set.** Only ever on the site address itself, never for a
  whole domain: a cookie for example.com would reach every other subdomain
  too (a shop or a landing page run by someone else), and with it the bar's
  admin address and user name. With the admin on the site address, every
  signed-in admin GET sets or refreshes it, so a site tab shows the bar on
  its next load. With a separate admin address (`admin_host`), a subdomain or
  an unrelated domain, the admin's site link goes through
  `bar.php?pass=<token>` once, which sets it on the site address (and goes
  on to `maintenance.php?pass=…` while the site is down for maintenance).
  Lou 0.9.0 named it `ab` and set it for the parent domain with a subdomain
  admin; such a cookie is removed wherever the admin or bar.php sees one
  that holds a token (`AdminBar::clearLegacy()`), and an `ab` cookie of
  another tool is left alone.
- **nginx and Caddy** don't read `.htaccess`: Settings → Admin bar shows a
  one-time snippet (`AdminBar::nginx()`, `::caddy()`). bar.php checks the
  switch itself, so turning it off needs no reload.
- **Behind a CDN or full-page cache** (Cloudflare "Cache Everything",
  Varnish, an nginx or LiteSpeed page cache): pages with the bar can't leak
  to visitors as long as the cache respects the origin's `Cache-Control`,
  because bar.php always sends `private, no-store`. Two settings break
  that. A cache told to ignore the origin's headers (in Cloudflare, an Edge
  TTL of "Ignore cache-control header and use this TTL") could store a page
  with the bar and serve it to everyone. And a cached page never reaches the
  web server, so signed-in people get the cached copy without the bar. The
  fix for both is one rule: **bypass the cache when the request has the
  `ebt` cookie.** In Cloudflare that is a Cache Rule with the expression
  `(http.cookie contains "ebt=")` and the action "Bypass cache", placed after
  the rule that caches everything (later Cache Rules win). Other caches have
  the same kind of setting (for example a `req.http.Cookie ~ "(^|;\s*)ebt="`
  pass in Varnish, `proxy_cache_bypass $cookie_ebt;` and
  `proxy_no_cache $cookie_ebt;` in nginx). Don't make the cache vary on all
  cookies instead: Cloudflare ignores `Vary: Cookie` for pages.

### 8.5 Site health: error log and reporting

What went wrong on an install is noted in one place, so the admin sees it
without SSH (`Lou\Problems\ProblemLog`, **Dashboard → Site health**, admins
only, with a badge for problems nobody has marked as seen).

- **What is noted.** In every endpoint (admin, forms, MCP, OAuth, admin bar,
  maintenance pass) and the CLI: uncaught exceptions (each endpoint's last
  catch), fatal errors such as running out of memory (a shutdown function)
  and PHP warnings, notices and deprecations that aren't silenced with `@`
  (`Lou\Problems\ErrorHandler`; on the web they are logged, never printed).
  Also failures Lou already catches: a form message that could not be saved
  or a form step (email, newsletter, webhook) that failed, invite and reset
  emails that could not be sent, previews that could not be rebuilt,
  Cloudflare Access refusals and a login captcha that can't be checked. And
  what assistants tried and could not do: unknown tools, switched-off tools,
  rate limits, arguments Lou could not read, any other refused tool call,
  and notes they leave with `report_problem` (section 9). A `read_site_file`
  of a file that doesn't exist is not noted: assistants check that way
  whether a file is there.
- **Grouped.** Each problem has a code (`ProblemLog::CODES`), a kind (error,
  warning or assistant) and a plain sentence plus a hint of what to do
  (`ProblemLog::SAY`, `::HINT`, translated). The same code, place, message
  (without numbers and quoted values), file:line and, for assistants, the
  tool make one group with a count, first and last time, the Lou version,
  the tools it was noted for and the latest message and technical details.
  A rate limit counts every call of one assistant, so it is grouped by
  assistant instead of by tool (older per-tool rate-limit groups are folded
  into it when the log is read). The page shows the sentence, the hint and how often,
  with the details (code, where, stack trace) and a ready report folded
  away. Filters: all, errors and warnings, assistants. "Mark all as seen"
  clears the badge until a new problem (or a seen one) happens again;
  "Delete" on a problem forgets that one (it comes back as new if it happens
  again), and "Clear the log" deletes everything. `php lou problems [show|seen|clear]` does the
  same over SSH.
- **Files.** `var/logs/problems.json` (groups, at most 300; ones not seen
  for 90 days are dropped), `var/logs/summary.json` (counts for the badge, so
  no admin page reads the groups) and `var/logs/error.log` (one plain line
  per problem; at 1 MB it moves to `error.log.1`, five files are kept).
  Writes hold `var/logs/problems.lock`. The same problem is written once per
  PHP process, and logging never throws. `var/logs/` is never backed up.
- **Redaction** (`Lou\Problems\Redact`), before anything is written:
  install paths become relative and other absolute paths lose their
  folders; email and IP addresses, `lou_…` tokens, Bearer tokens,
  `password=`/`key:`-style values, long hex strings, long mixed-case keys
  and the query strings of URLs are replaced. Stack traces hold files, lines
  and function names, never argument values. Form contents and tool
  arguments are never logged (unreadable arguments only as names and types,
  `Tools::shape()`).
- **Reporting is opt-in and goes nowhere by itself** (`Lou\Problems\Reporter`).
  - Email: an admin enters an address under Site health → Reporting
    (`problems` in `var/settings.json`: `{"email": "…", "assistant": true}`;
    `assistant` includes assistant problems). New problems, and seen ones
    that came back, are emailed through the site's own mailer, several in
    one email, at most once an hour: after a problem is noted on the web
    (in a shutdown function, after the response) and after admin and MCP
    requests (`Admin\Endpoint::after`). A failed send is noted as
    `report-failed` and tried again an hour later. The email holds the
    site's name and address, the sentences, messages, places and counts, in
    the site's admin language, and never the admin's address.
  - GitHub: each problem has "Report on GitHub", a link that opens a new
    issue on the update repository (`Updater::repo()`, `Lou-CMS/Lou` by
    default) filled in with `Reporter::issueText()`: the sentence, code,
    kind, place, Lou and PHP (major.minor) versions, count and dates, and
    the redacted message and trace. Nothing about the site. The person reads
    it on GitHub and sends it, or not. The same text has a Copy button, for
    sending it to whoever looks after the site.

### 8.6 Plugins

Features that not every site needs, and that add attack surface, are
**plugins**. A disabled plugin adds nothing: no address on the public site, no
admin page, no command, no code that runs. Official plugins: **Forms**
(section 7: the submit endpoint, `$v->forms->…`, `forms.js`, the Forms page,
`php lou retry|submissions`), **Newsletter** (needs Forms: the `subscribe`
action and the Subscribers page) and **Admin bar** (8.4: `bar.php` and
`bar.css`). Lou itself keeps the mailer, the spam checks
(`captcha.js`, proof of work, rate limits) and the database tables.

**Forms extension points.** Other plugins extend Forms with
`$r->extend('forms.action', ['name' => …, 'class' => …])` (a
`Lou\Plugin\Forms\Action`: runs after the submission is stored, gets a
`FormRun` with its id, form, language and data; a failure marks it for
`php lou retry`) and `$r->extend('forms.field', …)` (a `FieldType`: a field
whose rules start with its name, e.g. `'cv' => 'file|types:pdf'`, is checked
by `validate()` before anything is stored, may raise the request size limit
with `maxBytes()`, and `store()` keeps it once the submission has its id; its
return value is what the submission stores).
Field types and actions are constructed with the `App`. Two more points
reach the submission page: `forms.submission-view` (callables
`fn(AdminContext, array $row): string`, HTML shown under the values) and
`forms.submission-deleted` (`fn(AdminContext, int $id)`, after a submission
is deleted). A callback that renders its own views first switches with
`$a->asPlugin('<its id>')`. A post larger than the form allows (or than PHP's
`post_max_size`, which drops the whole post) gets a 413 with
`form.error.too_large`.

```
plugins/<id>/            official plugins (signed by Lou), installed from Settings → Plugins
local-plugins/<id>/      plugins not made by Lou; only read with 'local_plugins' => true in .env.php
  plugin.json            id, name, version, lou (e.g. ">=0.11 <1.0"), requires, summary,
                         exposes {public_endpoints, stores_visitor_data, outside_services}, data {tables, var}
  Plugin.php             <namespace>\Plugin implements Lou\Plugin\Plugin: register(Registry $r)
  src/                   <namespace>\X → src/X.php (Lou\Plugin\<Id>\ official, LouLocal\<Id>\ local)
  public/                files the build copies into the endpoint folder (Registry::asset())
  views/  lang/  tests/  admin views; tests are left out of zips
var/settings.json        "plugins": {"forms": {"enabled": true, "settings": {…}}}
```

**What a plugin can add** is a fixed list (`Lou\Plugin\Registry`): public
endpoints (`<endpoint folder>/<name>`, a stub written by live builds that
checks `var/settings.json` before loading any plugin code, so a stub left
behind answers 404 once the plugin is off), assets, a template helper object
(`$v-><id>`), deprecated aliases for old `$v` methods, database migrations
(`plugin_schema` table), admin routes (after Lou's own, which they can't
replace; login, role and CSRF are checked first) with side menu items and
badges, dashboard lines, a part of the assistants' guide and `describe_site`
keys, CLI commands, a usage check, and extension points for other plugins.
Plugin code gets a `Context` (the install, its own settings, the database,
mailer and outside services) or an `AdminContext`, never the admin or the
builder.

**Enabling and disabling** (admins only; Settings → Plugins or
`php lou plugin enable|disable <id>`) save the setting and rebuild the live
site; a failed rebuild puts the setting back. Disabling is refused while the
live site uses the plugin (Forms: templates calling its helpers), with the
files named. Removing needs the plugin disabled first and asks whether to keep
its data (settings, rows of its tables) or delete it, with a backup first by
default. A local plugin can only empty tables named after it.

**Delivery.** Each plugin has its own version. The Plugins workflow builds
`lou-plugin-<id>-<version>.zip` for every version not published yet, signed
with Lou's release key, into the rolling `plugins` GitHub release, together
with `plugins.json` and its signature. The admin downloads that list (it must
be signed, and a list older than one already seen is refused), offers
installs and updates (the daily update check fetches it too: Updates lists
plugin updates, Settings → Plugins shows a badge), and checks each zip's
checksum and signature. The web installer asks which plugins to turn on. A zip can
also be uploaded: signed by Lou it is an official plugin; unsigned it is
accepted only with local plugins switched on in `.env.php`, after the admin
types their password (and two-step code) again, and Settings → Plugins then
warns that local plugins are allowed.

**Updates of Lou.** Release zips carry a copy of each official plugin in
`starters/plugins/`. The first time Lou looks at its plugins (no `plugins` key
in `var/settings.json`) it turns on what the site already uses (Forms: forms
in `site/config.php` or stored submissions; Newsletter: a `subscribe` action or
stored subscribers; Admin bar: the old `admin_bar` setting on), installing it from that copy, so updating changes nothing
for a site. Each feature that becomes a plugin is looked at once
(`plugins_seen` in `var/settings.json`). Later updates and deploys
replace installed official plugins with a newer copy that came with Lou, never
an older one.

**Deprecations.** `$v->formAttrs()`, `$v->formFields()` and `$v->captcha()`
still work and call `$v->forms->attrs()`, `->fields()` and `->captcha()`.
Live builds warn about them, and Site health, Review and Settings → Plugins
list where they are, with a prompt to paste into an assistant. They will be
removed in a later version.

**Form uploads** (official plugin `form-uploads`, needs Forms) adds the
`file` field type: `'cv' => 'file|required|types:pdf,docx|max_kb:5000'`,
`'photos' => 'file|types:images|count:3'`. `types:` takes jpg, png, webp, gif,
pdf, docx, xlsx, pptx, odt, ods, odp, txt or the groups `images`, `documents`,
`text` (default: images and PDF); SVG, HTML, scripts, archives, doc/xls/ppt,
RTF and macro-enabled formats are never accepted. Ceilings in code: 20 MB a
file (`max_kb`), 10 files a field (`count`). `$v->forms->attrs()` adds
`enctype="multipart/form-data"` to a form with a file field.

- **Checks, before anything is stored** (after Forms' spam checks): the form
  must have a security check and the signed timestamp token (so JavaScript is
  needed); count and size; the storage quota and the visitor's daily bytes
  (keyed by the hashed IP the submission keeps); then per file the extension,
  the format's signature and finfo must agree (`Inspector`). Images: at most 40
  megapixels by the header, then re-encoded by GD (`ImageProcessor`, max 2560
  px wide), so EXIF/GPS and hidden payloads are gone. PDF: `%PDF-`/`%%EOF`,
  refused when it names `/JavaScript`, `/JS`, `/Launch`, `/EmbeddedFile(s)`,
  `/RichMedia`, `/XFA`, `/ImportData` or `/Encrypt`, also behind `#xx` name
  escapes and inside Flate streams (up to 20 MB inflated). Office (OOXML,
  ODF): read with `ZipArchive` without unpacking, at most 2 000 entries and
  100 MB unpacked, no `..` names, the format's main part present, no
  `vbaProject.bin`, `macroEnabled` types, `.bin` OLE parts, ActiveX or ODF
  `Basic/`/`Scripts/`. txt: UTF-8 without NUL. A refusal names the field and
  the reason (`form.error.file_type`, `file_size`, `file_count`,
  `file_unsafe`, `file_failed`, `uploads_paused`).
- **Storage:** `var/plugins/form-uploads/<submission id>/<32 hex>` (no
  extension, 0600, a deny-all `.htaccess`), table `submission_files` (name
  cleaned of paths, control and bidi characters; type; bytes; SHA-256; image
  size). The submission stores "name (size)" for the field, which is what
  emails and webhooks get: files are never attached or sent anywhere.
- **Admin:** the submission page lists the files (thumbnails for images) with
  Download (editors and admins; never through MCP). Downloads carry Lou's own
  Content-Type, `attachment`, `nosniff`, `CSP: sandbox`,
  `Cross-Origin-Resource-Policy: same-origin`, `no-store`, and are written to
  the audit log. Deleting a submission deletes its files. **Form uploads**
  (admins) shows storage use, the forms that take files, PHP's effective
  limits, and the settings `plugins.form-uploads.settings`: `quota_mb` (500),
  `visitor_mb` a day (30), `keep_days` (90; 0 keeps files until the submission
  is deleted; a form's `keep_files_days` wins).
- **Clean up** (no cron): the first Dashboard of the day, now and then on a
  submit, the Clean up button and `php lou uploads cleanup` delete files past
  their keep time (the row stays, marked), files of deleted submissions,
  folders nothing knows and temp files older than an hour. A file the host's
  malware scanner removed shows as missing.

## 9. LLM bridge

Goal: **any** assistant can restructure the site, and nothing goes live
without approval.

### Flow

1. The assistant connects to the site's bridge endpoint (`/_lou/mcp.php`).
2. It reads the site: pages, templates, menu, styles.
3. It proposes changes. These are written to **its own draft** (a copy of
   `site/`, see 8.1), never to `site/` directly.
4. Lou builds staging into a **preview** at a secret, expiring URL
   (`/_lou/p/<random token>/`, a static build, see section 8). The link is **shareable**,
   so the client can see it without logging in. It expires after 7 days by
   default and can be revoked from the admin.
5. It submits the draft to **staging**. A human reviews the diff, the
   preview and the **redirect report** (see 6.1) in the admin, then clicks
   **Publish**.
6. Publish copies the staged files into `site/`, keeps history, logs the
   change, optionally commits to Git, and builds live. **Reject** discards
   staging.

### On and off (Settings → MCP)

- **Off by default.** While it is off, `mcp.php` and `oauth.php` are not in
  the endpoint folder at all (`oauth.php` also not while signing in is off):
  live builds leave them out, and turning it on or off, or changing that
  option, writes or deletes them at once, without a build
  (`McpSwitch::stubs()`). When the time limit runs out, the first request that
  reads the switch (an admin page, or a request to a stub still there)
  deletes them. Until then, and before the switch was first read on an
  install, a stub answers every request (also the `/.well-known/oauth-*`
  addresses) with the live site's own `404.html`, like an address that
  doesn't exist, so the public site doesn't reveal that it has an assistant
  bridge. Nothing else is deleted: tokens, grants and app credentials work
  again once it is back on.
- An admin turns it on for 1 hour, 4 hours, 1 day, 7 days or until turned
  off (Settings → MCP, the AI assistants page, or "turn on MCP" next to
  Create token / Create app credentials), and off in one click from the
  top bar, which shows the status to admins (and to editors while it is
  on). The time limit is checked on every request (`Lou\Bridge\McpSwitch`),
  so no cron is needed. Every change is audit-logged.
- Options, applied while it is on: tools that change the draft (off makes
  assistants read-only: `write_site_file`, `delete_site_file`,
  `upload_site_image`, `upload_site_file`, `upload_site_font`, `build_preview`, `submit_for_review`,
  `discard_changes`), the publish history tools, signing in (OAuth),
  tokens, tokens in the address (`?key=`) and the REST fallback. At least
  one of signing in and tokens stays on. Switched-off tools are left out of
  `tools/list` and the OpenAPI document, and calling one returns an error
  result.
- Stored as `mcp` in `var/settings.json` (a server setting; `site/config.php`
  can't set it). `'mcp' => false` in `.env.php` keeps it off for good.
  CLI: `php lou mcp status|on [--for=2h]|off`.
- **Updates.** Installs from before this setting have no `mcp` entry. The
  first time it is read it is written once: on (with `kept_on`, explained
  on the page) when the site already has a bridge token, a grant or app
  credentials, so an update never cuts off an assistant in use; off
  otherwise.

### Protocols

- **MCP (primary).** `public/_lou/mcp.php` implements the Model Context
  Protocol's Streamable HTTP transport: JSON-RPC 2.0 over POST, with plain
  JSON responses and no SSE stream (GET answers 405). Supported protocol
  versions: 2025-06-18, 2025-03-26 and 2024-11-05. Methods: `initialize`,
  `ping`, `tools/list`, `tools/call`. Batches and notifications are accepted.
- **Tools:** `describe_site` (start here: content model, `$v` helpers,
  rules, pages, templates, forms, changeset state), `list_site_files`,
  `read_site_file`, `write_site_file`, `delete_site_file`, `upload_site_image` (re-encoded to
  WebP into the draft), `upload_site_file` (videos and downloads, generated
  names under `assets/uploads/`), `upload_site_font` (a woff2/woff/ttf/otf
  font kept as it is at the path the assistant names under `assets/`, so a
  stylesheet's `@font-face` can point at it), `build_preview` (returns the preview URL, warnings and
  the redirect report), `get_changes` (diffs, problems, conflicts),
  `submit_for_review` (with a summary for the reviewer), `discard_changes`,
  `report_problem` (always there: the assistant tells the site owner what it
  could not do, for Dashboard → Site health, section 8.5). Unknown tools,
  switched-off tools and refused calls are noted there too.
  Read-only history (marked `readOnlyHint`, not audit-logged):
  `list_site_updates` (publishes newest first with who submitted them,
  person or assistant, their summaries and files, who published them, when,
  and the live build id; filters `limit`, `since` (a date, date-time or
  "7 days ago") and `path`; plus other live-site events from the audit log
  (rollback, rebuild, Lou update, restore, rejected staging) and what is
  waiting for review) and `get_site_update` (`id` or `"latest"`: each
  changed file in plain words via `ChangeList`, field old → new; `diff: true`
  adds unified diffs, cut at 20 KB per file; optional `path`). They only show
  site files and actor names, never tokens, secrets or form submissions.
  Collections (4.1): `list_entries` and `get_entry` (read-only),
  `save_entry` (creates or merges an entry in every language it is sent:
  fields not sent stay, `null` removes one, `translate: false` fields go to
  `shared.json` wherever they are sent, rich text is sanitised, a new id and
  slugs come from the title; a call that would add a problem to the site is
  undone and returns the problems), `delete_entry`, `save_terms` (add,
  rename, translate, nest, delete; deleted terms come off entries) and
  `reorder_entries` (all entry ids first to last; sets the manual order),
  `set_visibility` (`ids`: page ids and `<collection>/<id>`, `visibility`:
  live, unlisted or hidden, optional `languages`; `save_entry` also takes
  `visibility`; `describe_site` and `list_entries` show it),
  `get_menu` (read-only: the menu tree with titles, menu labels per
  language, visibility and extra keys, plus the pages not in it) and
  `save_menu` (`menu`: page ids or `{page, children, extra}`, optional
  `labels`: `{lang: {page: label}}`; same checks as the menu editor),
  `list_page_types` (read-only: page types and every page with its parent
  and visibility), `create_page` (`titles`, `type` or `copy`, optional
  `parent`, `slugs`, `menu`, `id`; hidden), `duplicate_page` (`id`; hidden
  copy) and `delete_page` (`id`, optional `redirect_to`: a page id or
  `gone`; same rules as the admin),
  `save_schema` (a collection or taxonomy definition, or a page template's
  field schema with `kind: page_fields`, checked; problems of existing
  entries or pages are returned, the draft keeps it).
  Tool failures are returned as results with `isError: true` so the model can
  fix them. The file tools were called `list_files`, `read_file`, `write_file`,
  `delete_file` and `upload_image` until Copilot Studio turned out to route
  `read_file` to its own built-in file reader; the old names are still
  accepted but no longer listed.
- **Lenient arguments.** Clients disagree on how they send tool arguments
  (Copilot Studio and OpenAPI connectors especially), so `tools/call` and the
  REST fallback accept them as a JSON string, wrapped one level deep
  (`{"body": {…}}`), under `params.input`/`params.parameters` or next to
  `name`, with other spellings of a parameter (`filePath`, `file_path`,
  `Path`, a few aliases), `{"value": "…"}` objects, and JSON file content sent
  as an object. Declared names always win and unknown keys are dropped. A
  missing argument error names the keys and types that arrived (never the
  values), and the same goes to Dashboard → Site health (section 8.5).
- **Auth, way 1: signing in (OAuth 2.1).** Lou is its own authorization
  server (`Lou\Bridge\OAuth`, `oauth.php` in the endpoint folder), following
  the MCP authorization spec, so Claude, ChatGPT, Copilot Studio, VS Code and
  Gemini CLI connect with just the bridge URL:
  - A 401 from `mcp.php` carries `WWW-Authenticate: Bearer resource_metadata="…/oauth.php?well-known=oauth-protected-resource"`
    (RFC 9728). The issuer is the site address; its RFC 8414 metadata is at
    `oauth.php?well-known=oauth-authorization-server`, and the web root's
    `.htaccess` rewrites `/.well-known/oauth-authorization-server`,
    `/.well-known/oauth-protected-resource` and `/.well-known/openid-configuration`
    there (so the host's own `.well-known` folder is never touched).
  - Clients register themselves (RFC 7591, `oauth.php?register`, 20 per hour
    per IP, unused ones forgotten after 7 days), or an admin creates **app
    credentials** (client id + secret) for apps that ask for them, such as
    Copilot Studio's Manual mode. Redirect URIs: https, http only on loopback
    (any port, RFC 8252), or an app scheme; matched exactly. App credentials
    made without a redirect URL learn it from the first approved sign-in.
  - Authorization code + PKCE (S256). PKCE is required for public clients and
    optional for clients that authenticate with their secret (Copilot Studio's
    Manual mode sends none). `oauth.php?authorize` forwards to the consent
    screen at `oauth.php?r=authorize`: the admin's own login, two-step login
    and consent screens, served by `oauth.php` so the admin's secret address
    stays secret. Only those screens exist there, the login form only after a
    valid sign-in request, with no password reset link and no admin menu; it
    returns to the consent screen after login. Only **editors and admins**
    can approve, since they can publish what an assistant submits anyway. The
    consent screen names the app (marked as self-registered) and the host the
    browser goes back to. Unknown clients and unregistered redirect URIs get
    an error page, never a redirect. After approval the browser is sent on
    with a `Refresh` page, not a 303, because browsers apply the admin's
    `form-action 'self'` to redirects after a form post.
  - One **grant** per app and person, named "App – user": the assistant's
    name in drafts, Review and the audit log. Access tokens (`louat_`) last an
    hour, refresh tokens (`lourt_`) 90 days and rotate on every use; a rotated
    refresh token sent again after 60 s ends the grant. A grant stops working
    while its person is removed or below editor, and ends when they change
    their password or sign out everywhere. Grants are listed and disconnected
    under Users → AI assistants; RFC 7009 revocation at `oauth.php?revoke`.
    Clients, codes, grants and tokens are in SQLite (migration 2); secrets,
    codes and tokens only as SHA-256 hashes.
- **Auth, way 2: bridge tokens** for clients that can't sign in:
  per-assistant bearer tokens (`lou_` + 192 random bits), created
  under Admin → Users → AI assistants or with `php lou token add NAME`, stored as
  SHA-256 hashes in `var/tokens.json`, revocable. `?key=` is accepted for
  clients that can only take a URL.
- Browser `Origin` headers must match `base_url` (or
  `bridge.allowed_origins`); `oauth.php` answers CORS from any origin since it
  uses no cookies. Failed auth (20 per 15 min per IP), failed token requests
  (30 per 15 min per IP) and calls (300 per 10 min per assistant) are
  rate-limited.
- **REST fallback.** `POST /_lou/mcp.php?tool=<name>` with a JSON object body
  returns `{"ok": true, "result": …}`. `GET /_lou/mcp.php?openapi` describes
  it (OpenAPI 3.1, generated from the same tool definitions). The user guide to
  the bridge is [mcp.md](mcp.md).

### Drafts for assistants

- Each token or signed-in assistant works in its own draft, exactly like an admin user (8.1).
  `build_preview` builds that draft at a stable secret link,
  `submit_for_review` moves its changes to staging with a summary, and
  `discard_changes` deletes the draft. Publishing happens in the admin.

### Guardrails

- The bridge can only write inside `site/`: `templates/`, `content/`, `collections/`, `taxonomies/`,
  `assets/`, `config.php`, `menu.json`, `redirects.json`, `custom.css`. Paths must be
  ASCII, with no dotfiles and no `..`. PHP is only allowed in `templates/`
  and `config.php`. Text files only (php, json, css, js, svg, txt, md,
  html), images via `upload_site_image`. Max 512 KB per file, valid UTF-8.
  Fonts via `upload_site_font`: `.woff2`, `.woff`, `.ttf` or `.otf` under
  `assets/` (not `assets/uploads/`), max 2 MB, and the bytes must start with
  that format's signature (`wOF2`, `wOFF`, `OTTO`, TrueType), so nothing else
  can be stored under a font name (`PathPolicy::checkFont()`).
  `code.json` (custom code) can be read but never written or deleted.
- **Template PHP is checked against an allowlist** (tokenizer based, not a
  deny-list), because it runs at build time on the server. Allowed: `$v->…`
  calls, plain variables, loops and conditions, and a list of pure string,
  array, math and date functions. Rejected: any other function, `new`,
  static calls, include/require, eval, backticks, superglobals, closures,
  variable variables and functions, calls whose callee is a value (`'f'()`,
  `('f')()`, `$a[0]()`, `$v->field('f')()`), first-class callables `f(...)`,
  dynamic member names, method calls on anything but `$v`. Parse errors are
  reported.
- JSON must parse. SVG must not contain scripts, event handlers,
  `javascript:`, `foreignObject` or entities. `config.php` must return an
  array, and the whole staged site must load (`Site::load`) before a preview
  or approval.
- Every write is audit-logged (`source = 'llm'`, actor = token name).

## 10. Security model (summary)

- The public surface is static files plus `_lou/*.php`. `.htaccess` denies
  execution of any other PHP under the web root.
- `.htaccess` sets a strict CSP, HSTS, `X-Content-Type-Options`,
  `Referrer-Policy` and `Permissions-Policy`, and gives assets long cache
  lifetimes with hashed file names.
- The live CSP can be strict (default), report-only or off (Settings →
  Security); custom code widens it only by the hashes and sources it needs.
  Embed fields add only their players' origins to `frame-src` (5).
- `Permissions-Policy` turns camera, microphone and geolocation off; an admin
  can allow each for the site itself or for listed https origins (Settings →
  Security → Browser features).
  The admin folder and previews always keep their own strict policy.
- Secrets live outside the web root: `.env.php`, plus `var/secrets.json` (0600) for the SMTP settings saved in the admin. Passwords are never echoed back.
- The admin's login page has a secret address (7); every other address in
  the endpoint folder shows the site's 404 page.
- Admin logins: hashed passwords, rate limits, invites instead of
  admin-set passwords, optional or required two-step login (8). Assistants
  sign in with OAuth 2.1 + PKCE or use revocable bridge tokens (9), and
  never publish.
- Updates are verified against `release.json` and its Ed25519 signature
  before any file is replaced (6).
- Settings that would weaken security (`csp`, `require_2fa`, `endpoint_dir`, `admin_slug`,
  `admin_host`, `cloudflare_access`, `mcp`, `admin_bar`, unsigned updates, the update channel) live in `var/settings.json` or
  `.env.php`, never in `site/`, so an assistant's draft can't change them.
- The assistant bridge is off until an admin turns it on (9), optionally
  for a limited time, and answers like a missing page while off.
- Every write path (editor, bridge, forms) is authenticated or
  rate-limited, validated and logged.
- Preview tokens are 128-bit random, expire, can be revoked, and are sent
  with `X-Robots-Tag: noindex`.
- The admin can be limited to its own address, behind Cloudflare Access
  with a verified token (8).
- The optional admin bar (8.4) adds nothing to the pages visitors get: only
  requests with its signed, HttpOnly cookie reach `bar.php`, and those
  answers are never cached.

## 11. Requirements

- PHP 8.3, 8.4, 8.5 or 8.6 (CI tests all four; newer versions should work and the installer warns) with `pdo_sqlite`, `gd` (with WebP), `curl`, `mbstring`, `zip`,
  `dom` and `openssl`. Recommended: `sodium` (checks the signature of
  updates; in PHP by default), `intl` and `exif`. `php lou check` and the
  web installer list what's missing.
- Apache with `.htaccess` (or the equivalent nginx rules, documented).
- Write access to `var/` and to the parent of `public/`, for the atomic swap.

## 12. Status and roadmap

Built (0.8):

- The static builder, `$v` templates, languages, automatic redirects
  (with CSV/Excel import and export), the CLI and CI.
- Forms: one submit endpoint, SQLite, SMTP via PHPMailer, Mailchimp,
  MailerLite and webhook newsletter sign-ups, spam protection and captcha.
- Admin: inline editor with undo/redo, drafts, staging, Review, History with
  undo, rollback, Site details, repeatable pages, users with roles, invites
  and two-step login, profiles and admin languages (English, Hungarian).
- LLM bridge: MCP and REST, OAuth 2.1 sign-in and bridge tokens, history
  tools, the template allowlist.
- Theme page and theme library, custom head/body code, the Security page
  (CSP), search engine tags and checks, IndexNow, backups made of parts.
- Install and updates without Git: release zip, web installer, signed
  updates with a daily check, and an opt-in `main` update channel.
- Login brute-force protection, a built-in proof-of-work spam check, error
  pages in the site's design, a secret admin address (and optionally an
  address of its own behind Cloudflare Access), maintenance mode, MCP off by
  default, menu/header/footer editing, unread submissions, admin dark mode
  and colour themes.
- Static site search (build-time index, no server code), code samples and
  tables in rich text, and the Lou logo.
- Collections, taxonomies and custom fields (4.1): entry and term pages,
  static paged lists, schema checks, MCP entry tools, and admin screens
  (entry lists, a form built from the schema, terms); field schemas for
  page templates, Atom feeds and Article structured data.
- Video, file, oEmbed and HTML fields, with uploads for videos and
  downloads (admin and MCP `upload_site_file`).
- Visibility for pages and entries (live, unlisted, hidden) with one-click
  Hide / Show in the admin and `set_visibility` for assistants.
- Adding pages (page types or a copy), duplicating and deleting them with
  redirects, in the admin and over MCP; dragging in the menu editor, "In
  the menu" in page settings, and `get_menu` / `save_menu`.

Planned or under consideration:

- Scheduled entries (`publish_at`, built when due on an admin visit or by
  an optional cron line).
- More mail transports (Amazon SES, SendGrid).
- Collaborative editing.
- Search engine extras (6.2, "Later").
- Publishing the static build to static hosts (GitHub Pages, GitLab Pages
  and similar).

## 13. Open questions

- Translation workflow: should the admin show the languages side by side?
  Could an assistant draft missing translations into staging?
- Git commit identity and push target for installs that commit `site/` on
  publish.
