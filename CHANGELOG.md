# Changelog

What changed in each Lou release. The release workflow publishes a version's section here as the
text of its GitHub release (`php lou release-notes --version=X`).

## 0.11.3

### Changed

- **More professional Hungarian in the admin.** About 160 Hungarian admin texts were reworded: the casual phrasing
  is gone, the admin addresses you the same way everywhere, Redo reads "Újra", and the same terms are used
  throughout. Nothing else changes.

## 0.11.2

### New

- **Rebuild the live site by hand.** Admins can rebuild the whole live site at any time, not only after a Lou
  update: Dashboard → At a glance and Updates → Rebuild the live site both have the button. It builds every page
  again from what is published (nothing new goes live) with the usual progress bar. Right after an update,
  Updates shows the "Rebuild now" prompt at the top. `php lou build` does the same from the command line.
- **Search box placeholder.** Set `search.placeholder` in `site/content/strings/<lang>.json` (for example
  "Search") and the site search box shows it while empty. There is none unless the site sets it.

### Changed

- **Simpler Dashboard.** The line under the widgets about the page editor and assistants is gone. Assistants are
  still set up under Users → AI assistants.
- **MCP in the top bar looks like Maintenance.** It shows the same small switch (green while assistants can
  connect) and reads "MCP access" in both states, instead of a dot with "MCP on" / "MCP off". Admins click it to open
  Settings → MCP; the "Turn off" link next to it is gone.
- **MCP guide.** `docs/mcp.md` explains the MCP bridge in full: turning it on, connecting each app (signing in or
  tokens), how an assistant works, every tool, what it can and can't do, protocol details, errors and limits.
- **The admin works better on phones.** Tables turn into stacked cards, Log out sits in the side menu, the top
  bar shows only the Lou icon plus Maintenance and MCP pills, and the page editor has a slim bar at the bottom.
- **Tidier admin pages.** Spacing, headings and buttons match across pages, file uploads use the same drop box
  as Media, and the assistants page is called "AI assistants".
- **Maintenance mode in the Settings menu**, so it can be turned on from a phone too.
- **Copy boxes for prompts and reports** (the old form helpers prompt, Site health problem reports) are full
  width and wrap, with the Copy button below.

### Fixed

- **No open_basedir warning in Site health.** On hosts with `open_basedir` set, turning on maintenance mode no
  longer logs "is_link(): open_basedir restriction in effect. File(/etc/localtime)…". Lou only looks at
  `/etc/localtime` for the server's time zone when PHP is allowed to, and otherwise uses PHP's own zone.
- **One Site health entry per rate-limited assistant.** When an assistant hit the MCP rate limit, Site health showed
  one identical-looking entry for every tool it happened to call while waiting. The limit counts all of an
  assistant's calls, so it is now one entry per assistant, and the technical details list the tools. Existing
  duplicates are folded into one.

## 0.11.1

### Fixed

- **Theme previews no longer fail with "layout.php not found".** When two preview rebuilds overlapped, one could
  delete the folder the other was putting together. Theme previews now wait for each other, like other builds.

## 0.11.0

### New

- **Plugins.** Features that not every site needs can now be plugins, and a disabled plugin adds nothing to the
  public site: no address, no page, no code that runs. Settings → Plugins installs official plugins from Lou's
  signed plugin list (or from a zip), enables, disables, updates and removes them. Disabling is refused while the
  live site still uses the plugin, and removing asks whether to keep its data, with a backup first.
  `php lou plugin list|install|enable|disable|remove` does the same from the command line. Plugins not made by
  Lou can be added only with `'local_plugins' => true` in `.env.php`, and uploading one asks for your password
  again. See "Plugins" in docs/SPEC.md (8.6).
- **Forms is the first plugin.** Contact forms, the Forms page and `php lou retry|submissions` now come with
  the Forms plugin. Updating changes nothing for a site that has forms: Lou turns the plugin on by itself, from
  the copy that comes with the release. Sites without forms no longer have a form endpoint at all.
- **Newsletter is a plugin too.** Newsletter sign-ups (the `subscribe` action for Mailchimp, MailerLite or a
  webhook) and the Subscribers page come with the Newsletter plugin, which needs Forms. A site with a subscribe
  action or stored subscribers gets it turned on by itself when it updates.
- **The admin bar is a plugin.** Settings → Admin bar still turns it on and off, now by enabling or disabling the
  Admin bar plugin. While it is off, the site has no `bar.php` or `bar.css` at all. Sites with the bar on keep it.
- **No assistant endpoints while MCP is off.** `mcp.php` and `oauth.php` are now removed from the live site while
  Settings → MCP is off (and `oauth.php` while signing in is off), instead of answering with the 404 page. Turning
  MCP on puts them back at once; when its time is up, they go on the next request.
- **Forms can be extended by plugins.** Plugins can add form actions and field types (`forms.action`,
  `forms.field`), which is how Newsletter adds `subscribe` and how file uploads will come.
- **Form uploads plugin.** Forms can take files: `'cv' => 'file|required|types:pdf,docx|max_kb:5000'`. Files
  are checked by content (not by name), images are re-encoded so location data and anything hidden in them is
  gone, PDFs with scripts, attachments or encryption and Office files with macros are refused, and everything
  is kept outside the website. Editors download files on the submission's page; emails only name them. Admins
  set the storage limit, a daily limit per visitor and how long files are kept (90 days by default) on the new
  Form uploads page. See "Form uploads" in docs/SPEC.md (8.6).
- **Plugin updates and the installer.** The daily update check also fetches Lou's plugin list: Dashboard →
  Updates lists newer plugin versions, and Settings → Plugins shows a badge. The web installer asks which plugins
  to turn on (a site that already uses one gets it either way).

### Changed

- **New form helpers: `$v->forms->attrs()`, `$v->forms->fields()` and `$v->forms->captcha()`.** The old
  `$v->formAttrs()`, `$v->formFields()` and `$v->captcha()` still work, but are deprecated and will be removed
  in a later version. The build warns about them, and Site health, Review and Settings → Plugins show where they
  are, with a prompt you can paste into your AI assistant to update the templates.

### Fixed

- **An unfinished publish no longer looks published.** If you leave the progress page, a publish pauses until
  someone presses Continue. History and the dashboard now mark it "Not live yet" until a build really puts it on
  the live site, and assistants see `status: "pending"` in `list_site_updates` plus an `unfinished_publish` note
  in `describe_site`, so they can tell you to press Continue.
- **No Lou update while a publish is waiting.** Updates shows "Finish the publish first" with a Continue link, and
  the update (also `php lou update`) waits until the publish is continued or cancelled.
- **The progress page asks before you leave it**, because leaving pauses the publish.
- **No error right after updating.** Updating could leave one request failing ("Trait … not found") while PHP's
  opcode cache still held old files. Lou now clears that cache as soon as new code is in place.
- **Entry form: the required `*` sits next to the field name.** With help text or a "the same in every
  language" note, the asterisk and the note had each dropped onto a row of their own.
- **Entry form uses wide screens.** The entry and page fields form is wider, and on wide screens short fields
  (one-line text, dates, numbers, choices) sit two to a row. Text boxes, images, lists and groups stay full width.

### Upgrading

- After updating, rebuild the site once (the admin offers "Rebuild now") so the form endpoint comes
  from the Forms plugin.
- Templates using `$v->formAttrs()`, `$v->formFields()` or `$v->captcha()` keep working but get a build
  warning; switch them to `$v->forms->attrs()`, `->fields()` and `->captcha()` when convenient.

## 0.10.1

### Changed

- **Site health: delete one problem.** Each problem on Dashboard → Site health has a Delete link, so one handled
  problem can go without clearing the whole log. It shows up again as new if it happens again.
- **Site health: missing-file reads are not problems.** An assistant reading a file that doesn't exist (often to
  check whether it is there) is no longer noted as a refused request.

## 0.10.0

### New

- **Publish and Rebuild with a progress bar.** Publishing and rebuilding now run a few seconds per request and
  show their progress, so big sites no longer hit PHP's time limit. A publish left unfinished pauses, and it
  has to be continued or cancelled before the next one starts.
- **`php lou jobs`** (`show`, `run`, `cancel`) shows, finishes or cancels a publish started in the admin.
- **Camera, microphone and location for widgets and maps.** Admin → Security → Browser features sets the live
  site's `Permissions-Policy` header. Each feature stays off by default, or can be allowed for the site itself, or
  for the site and some outside https addresses (a chat widget or map shown in a frame). Those addresses may also
  be framed under the strict CSP. Admins only; site files and assistants can't change it. The admin and previews
  keep everything off. The retired `interest-cohort` (FLoC) entry is gone from the header, so browsers no longer
  warn about it.
- **Assistants can upload fonts.** The new MCP tool `upload_site_font` puts a `.woff2`, `.woff`, `.ttf` or `.otf`
  file into the assistant's draft under `assets/` (for example `assets/fonts/inter-latin.woff2`), kept as it is
  and at the path it names, so a design change that brings new fonts goes through draft, preview and review like
  any other edit. Up to 2 MB per font, and the file must really be that font format.
- **Site health page.** Dashboard → Site health (admins) lists what went wrong on the site in plain words, with what to
  do about it and the technical details folded away: errors and PHP warnings or deprecations from the admin, forms,
  MCP and the CLI (fatal errors included), form steps and emails that failed, previews that could not be rebuilt, and
  what assistants tried and could not do (unknown or switched-off tools, refused calls, rate limits). The same problem
  is grouped and counted, a badge shows the new ones, and `php lou problems` shows them over SSH. Before anything is
  written, email and IP addresses, tokens, keys, passwords, query strings and server folders are taken out; form
  contents and tool arguments are never logged. Files are in `var/logs/` (`error.log` rotates at 1 MB, five kept),
  never in backups. The old `var/error.log` is no longer written; delete it when you like.
- **Assistants can say what they couldn't do.** The new MCP tool `report_problem` lets an assistant leave a note for
  the site owner when Lou has no way to do part of a task. It shows on the Site health page.
- **Opt-in problem reports.** Off by default, and nothing is sent anywhere by itself. Site health → Reporting can email
  new problems to an address you choose (for example the site's developer) through the site's own email settings, at
  most once an hour and never with the admin's address. Each problem also has "Report on GitHub", which opens a
  filled-in issue (problem, Lou and PHP versions, redacted details, nothing about the site) that you read and send
  yourself.

### Changed

- **Faster builds on big sites.** Rendering no longer slows down as a site grows: a 20,000-page test site
  builds in 28 seconds instead of 80.
- **Faster editor previews.** Saving in the editor, and opening it, updates the preview by re-rendering only
  the pages the edit touched (on a 5,000-page test site, 0.35 seconds per text edit instead of 12). Changes to
  templates, settings and new pages still rebuild the whole preview.
- **Publishing doesn't wait for previews.** A publish, a submit to Review or a Rebuild answers without first
  rebuilding every open preview; previews are rebuilt right after, or when they are opened in the editor.
- **Releases page linked from Updates.** Dashboard → Updates → Upload a release now links the GitHub releases
  page (of the configured update repository) where the zip is downloaded, opening in a new tab.

### Fixed

- **One build at a time.** Two publishes or rebuilds could run at once; builds now wait for each other
  (`var/build.lock`).

## 0.9.1

### Fixed

- **Admin bar cookie stays on the site address.** With the admin on its own subdomain (say admin.example.com),
  the admin bar's cookie was set for the whole domain, so every other subdomain received it, including ones run
  by someone else such as a shop or a landing page, and could use it to see the bar with the admin address and a
  user name. Every separate admin address now hands the cookie over through the site link, as an unrelated
  domain already did, and the old cookie is removed.
- **Admin bar cookie ends with the admin session.** It now expires 2 hours after the last admin page, as the
  session does without activity, instead of lasting up to 12 hours.
- **Admin bar cookie no longer clashes with other tools.** It is called `ebt` now (it was `ab`, a name A/B
  testing tools use too), and the web server sends a request to PHP only when the cookie has the exact shape of
  a bar token. A stray cookie never reaches PHP, and Lou never removes another tool's cookie.
- **Safer SVGs.** The SVG check for files assistants write now also catches a script tag with a namespace prefix
  (`<x:script>`), `javascript:` written with character references or spaces, and a DTD. The admin's tab icon is
  copied from the site only when the SVG passes the same check.

### Upgrading

- Signed-in people see the admin bar again after they next open the admin (the cookie was renamed).
- Behind Cloudflare or another page cache: change the cache-bypass rule from the `ab` cookie to `ebt`, for
  example `(http.cookie contains "ebt=")`.
- nginx and Caddy: replace the admin bar lines with the new ones from Settings → Admin bar → Technical details,
  and add the sandboxing header for `site-icon.*` described under "Tab icon" in docs/SPEC.md.

## 0.9.0

### New

- **Admin bar on the live site.** People signed in to the admin can see a bar at the top of the live pages,
  with links to the dashboard, Edit this page, Review (with the number of waiting changes) and their profile,
  plus whether maintenance mode or assistants (MCP) are on. Turn it on under Settings → Admin bar (it is off
  by default); each user can hide it under Profile. Visitors still get the same static pages with nothing
  added: only requests that carry the signed-in person's cookie get the bar, and those answers are never
  cached. Behind a CDN or full-page cache such as Cloudflare, add a rule that skips the cache for the `ab`
  cookie; Settings → Admin bar explains how.
- **One rich text editor everywhere.** The page editor and the entry and page field forms share the same
  editor: the same toolbar, shortcuts, undo, paste clean-up and link dialog. In the page editor, rich text
  opens in an Edit text box in the sidebar with a live preview.
- **Hide a page or entry, or share it only by link.** Pages and collection entries can be Live, Only with the
  link (left out of menus, lists, search, feeds and the sitemap, and not indexed) or Hidden. Hide and Show
  are one click in the admin and go through Review like any other change; a hidden address sends visitors
  to the page above it.
  Assistants can do the same (`set_visibility`, and `visibility` in `save_entry`).
- **Add, duplicate and delete pages.** Pages → Add a page starts a page from one of the design's page types
  (`site/page-types/`) or as a copy of another page, optionally with a menu item. Every page can be
  duplicated, and deleting one asks where its address should go: the page above, another page, or "gone"
  (410). New pages and copies start hidden, and a page's address can be changed until it has been live.
  Assistants can do the same (`list_page_types`, `create_page`, `duplicate_page`, `delete_page`).
- **Arrange the menu by drag and drop.** Site details → Menu can be reordered and nested by dragging, and
  marks hidden and link-only pages. The editor's Page settings has an "In the menu" box, and assistants can
  read and change the menu (`get_menu`, `save_menu`).
- **See who else is working on a page.** The editor, entry forms and page field forms say who else has the
  page open or has changes to it that aren't sent to Review yet, and Pages and the entry lists mark those
  pages. Assistants get the same heads-up (and `describe_site` lists `others_working_on`). Nothing is locked.
- **Changes by two people merge field by field.** When two people (or an assistant) send changes to the same
  page, only a value both of them changed counts as a conflict. The conflict screen asks about each such value
  (theirs or yours, or all of one side), and assistants can choose with `keep=mine|theirs` in
  `submit_for_review`.
- **Links to pages by id in rich text.** The link dialog can point at a page (`page:<id>`), which is resolved
  to the right address in each language; the build warns when the page is missing.

### Changed

- **Pasting from Google Docs or Word keeps the formatting that matters:** bold, italic, headings and lists.
- **Pages list in site order.** Pages are listed as a tree (home first, sub-pages under their parent), each
  with an "Add a subpage" action; entry lists switch between All, Live and Hidden. A page that can't be
  deleted offers to hide it instead.
- **Admin tabs show the site's own icon.** The browser tab of the admin uses the icon the live site links
  (`rel="icon"` on the home page), so several sites open side by side are easy to tell apart. Without one it
  stays Lou's icon, and the admin's top bar keeps the Lou logo.

### Fixed

- Pressing Enter in rich text no longer merges lines: each line becomes its own paragraph.
- Required rich text fields now say when they are empty, and the entry form's text boxes look like the
  other fields.
- Ctrl+U no longer underlines text.
- The admin side menu scrolls with the page, so its last items are always reachable in short windows, and
  its submenus no longer run off the bottom of the screen.

### Upgrading

- On Apache and LiteSpeed nothing is needed. On nginx or Caddy, turning on the admin bar shows a one-time
  snippet to add to the server config.

## 0.8.4

### Fixed

- **Plain text keeps a "<" that doesn't start a tag.** Typing something like "<1%" into a plain text field
  used to save an empty value, and Review then listed the change with no fields. Lou now removes only real
  HTML tags from plain text and keeps everything else, in the editor, page details, shared texts, image alt
  text, menu labels, term names, Review summaries and feeds. The text is still escaped on the page.

## 0.8.3

### Changed

- **Lou moves to its own GitHub organization: [Lou-CMS/Lou](https://github.com/Lou-CMS/Lou).** Updates now
  look for releases there, and until the move is done they still find them at the old address
  (`CloudFort-xyz/Lou`). Downloads from either address are accepted, so updates keep working before and after
  the move, and every zip is still checked against the release signature.

### Upgrading

- Update to 0.8.3 before the repository moves. Older versions can't install updates from the new address;
  if an install missed it, update it once with a zip (Admin → Updates → upload, or
  `php lou update --zip=lou-0.8.3.zip`), or set `'updates' => ['repo' => 'Lou-CMS/Lou']` in `site/config.php`.

## 0.8.2

Internal work, with no change in how Lou behaves.

### Changed

- **Lighter admin pages.** The admin's script is split into a small core file and three parts (fields,
  media and the editor) that load only on the pages that use them.
- **Tidier code underneath.** The admin's routes are grouped by area, and the admin, assistants (MCP) and
  backup restores now share one step for sending changes to Review.
- **Faster tests.** `php tests/run.php` runs one process per CPU core (76 s down to about 27 s on four cores).

## 0.8.1

### Changed

- **Sites with many uploads stay fast and small.** Drafts, staging, previews, live builds, archived builds
  and History now share unchanged files as hard links instead of copying them, falling back to copies where
  the server can't link. Before, every draft held two full copies of the site and every save or build copied
  all of `assets/` again. With 300 MB of uploads, opening a draft took 0.4 s and 575 MB of disk, a build 1.8 s,
  and every admin page spent up to 4 s reading every file. Now each takes a few milliseconds and uses no
  extra disk, and file hashes are remembered between requests (`var/cache/file-hashes.json`).

### Fixed

- **Files are written in one step.** Lou now writes every file to a temp file next to it and then swaps it
  in, so a request or build that reads a file at the same moment sees the old or the new version, never half
  of one, and a full disk leaves the old file as it was. Before, a half-written `var/settings.json` could be
  read as empty for one request (and the MCP switch could then save over the other settings). Existing
  files keep their permissions.
- **Saving settings at the same moment.** Every change to `var/settings.json` (admin, assistants' on/off
  switch, `php lou`) now goes through one locked step, so two people saving different settings at once can't
  undo each other's change. When a setting needs a rebuild and the rebuild fails, only that setting goes
  back. Keys that Lou doesn't know are kept, and a hand-edited file that isn't valid JSON is refused instead
  of overwritten.

## 0.8.0

### New

- **Clean up old backups.** Backups → Clean up backups lists the backups a rule matches (made before a
  date and time, or all but the newest N), each one ticked; untick the ones to keep, then confirm to
  delete. On the command line: `php lou backup cleanup --before=DATE` or `--keep=N`, which lists them and
  deletes only with `--yes`.

### New

- **Custom CSS.** Admin → Theme → Custom CSS is one box for site-wide styles. They are added to every
  page after the theme's own styles, also in previews and the editor, and stay when the theme changes.
  Saving goes through Review like any other change, and AI assistants can change it too (`custom.css`).
  The box warns about unclosed braces, comments and quotes, and about files from other sites that the
  security policy blocks.
- **Download themes.** Admin → Theme has a Download button for every stored theme and for the theme in
  use (as it is now, server edits included). The zip holds only the design and can be uploaded under
  Theme on this or another Lou site. The web installer explains that such a zip cannot start a new site.
- **Image hints and cropping.** When you replace an image, the dialog now says what shape the spot on the
  page shows (for example "wide, 16:9") and what size looks sharp. A picture with a different shape, or one
  that is too small, gets a plain warning and a **Crop to fit** button that opens a crop box locked to the
  right shape. The current picture can be cropped too, and Media has a **Crop** section for any image (as a
  new copy, or in place). Cropping happens on the server with GD, in the same step as the usual resize.
  Templates can name an image's shape with `$v->image('hero', ratio: '16:9')`, and image fields take
  `"ratio": "4:3"`.

### Changed

- The admin's Submissions section is now called **Forms** (Hungarian: Űrlapok). Its address stays the
  same, so bookmarks keep working.

### Fixed

- A collection's Atom feed reads `datetime` fields that end in `Z` or an offset (such as
  `2026-12-06T22:31:46Z`) as their publication time; before, it ignored them and used the build date.
- Entries, terms and pages whose id is only digits (such as `10`) no longer break the admin's entry list,
  terms page and Pages list, or the assistants' `list_entries` tool (they answered with a server error).
- The full-width buttons on the login screens (log in, two-step code, forgot password, choose a
  password) are a little taller and centre their text, instead of sitting left-aligned.
- Copy boxes and one-field forms look the same everywhere in the admin: the Copy (or Send) button sits
  right next to its field and is exactly as tall. Before, the button on AI assistants floated at the
  far edge of a wide box, and fields were a little shorter than buttons (Send a test email). Addresses,
  tokens and keys are now read-only fields that select themselves when clicked.

## 0.7.1

### Fixed

- An empty `.env.php`, or one with only a comment, no longer takes the admin down; the dashboard says it
  sets nothing, and `php lou check` warns about it.
- The editor's item toolbar, hints and restore box, and admin error messages from settings, backups and
  updates, are translated; form, error page and maintenance texts fall back to Hungarian and German.

## 0.7.0

### New

- **Video, file, embed and HTML fields.** Four new custom field types: `video` (a self-hosted mp4 or
  webm with a cover image, played by the browser's own player), `file` (a PDF, office file, CSV, zip or
  audio file to download; `accept` limits the types), `oembed` (a YouTube, Vimeo, Spotify or SoundCloud
  address) and `html` (markup with a wider allow-list than rich text). Templates get `$v->video()`,
  `$v->file()`, `$v->fileType()`, `$v->fileSize()`, `$v->embed()` and `$v->markup()`. Embeds load
  nothing from the provider until the visitor clicks: the page shows the title and a self-hosted
  thumbnail, both fetched at build time and cached, and the live CSP allows only the players the site
  uses. The entry and page field forms upload videos and files, and assistants get `upload_site_file`.
  Uploads are checked against an allow-list and by their content, so markup, SVG and scripts are never
  accepted. See SPEC 4.1 and 5.

- **Media library.** Admin → Media lists every uploaded file, like WordPress's Media: a grid or a list,
  filtered by type (images, videos, audio, PDFs, documents…), folder and name. Upload several files at
  once, replace a file at the same address (pages that use it show the new one, and image sizes in
  content follow), and sort files into folders that are virtual, so moving a file never breaks a link.
  Each file shows where it is used, an "Unused" filter finds the rest, and "Clean up unused files"
  deletes them in one go. Everything goes through the draft and Review, and History keeps deleted
  files. The theme's images are listed too and can be replaced. A "Choose from Media" button picks
  existing files in the page editor, Site details and the field forms. See SPEC 8.

### Changed

- **PHP 8.5 and 8.6 are supported.** Lou runs on PHP 8.3 to 8.6, and CI tests all four. The code no
  longer calls functions deprecated in PHP 8.5 (`imagedestroy()`, `curl_close()`, `fputcsv()` without
  an explicit escape character; submission CSV exports now use plain RFC 4180 quoting). The test suite
  fails on any PHP warning or deprecation. The installer and `php lou check` warn, without blocking,
  on a PHP version newer than the ones tested.
- Image uploads can replace an existing upload in place (same address, same format), as the media
  library does.

### Fixed

- The build's SEO check no longer says a link to a collection's feed (`/news/feed.xml`) doesn't exist.
  Feeds are written after the pages are checked, and only by live builds, so the check now knows every
  feed address up front, in previews too.

### Upgrading

- Rebuild once after updating, so the new click-to-load embed script (`embed.js`) is published.

## 0.6.0

### New

- **Collections, taxonomies and custom fields.** Lou's take on WordPress post types, categories and
  custom fields, made for assistants. A collection (`site/collections/news.json`) has typed fields (text,
  rich text, number, date, select, image, gallery, link, a link to another entry, repeatable rows, and
  more), fields that are the same in every language, and taxonomies (`site/taxonomies/topic.json`) with
  translated terms. Entries are JSON files like pages and are built as pages under the collection's page,
  so redirects, the sitemap, the search, Review and History work as usual. List pages and term pages are
  paged statically (`/news/page/2/`), and removed entries redirect to their list. Templates get
  `$v->entries()`, `$v->pagination()`, `$v->terms()`, `$v->term()`, `$v->entry()`, `$v->related()`,
  `$v->prev()`, `$v->next()` and `$v->date()`. Every entry is checked against its schema, whoever changes
  it. Assistants get `list_entries`, `get_entry`, `save_entry`, `delete_entry`, `save_terms` and
  `save_schema`. See SPEC 4.1.
- **Admin screens for collections.** Each collection gets its own section in the side menu: a list of
  its entries (filter by language, term or search; duplicate, delete, add a missing language), a form
  built from its fields (rich text toolbar, repeatable rows, image and gallery uploads, terms), and a
  page per taxonomy to add, rename, translate and delete terms. Everything goes to your draft, with the
  same checks as the assistant tools. See SPEC 8.
- **Field schemas for page templates.** `site/fields/<template>.json` describes the fields of the pages
  that use a template, with the same field types (plus the new `group` type for nested fields such as a
  hero). Those pages are checked like entries, assistants write the schema with
  `save_schema` (`kind: page_fields`), and editors get a form with every field of the page, also the ones
  with no visible spot on it. Optional; templates without a schema work as before.
- **Order of entry lists.** In the page editor, a page that lists a collection gets an "Order of the
  list" setting: newest first, oldest first, A to Z, Z to A or manual. New entries then take their
  place by themselves (in a manual order they go last). The manual order is rearranged by dragging
  or with ↑/↓, in the editor or on the entry list. Assistants use `reorder_entries`.
- **Atom feeds.** A collection with `"feed": true` gets `/<list page>/feed.xml` per language with its
  newest entries, linked from the list and entry pages.
- **Article structured data.** A collection with `"schema": "Article"` (or `NewsArticle`,
  `BlogPosting`) adds Article JSON-LD (headline, date, image, author, publisher) and `og:type` article
  to its entry pages.

### Changed

- **Strangers can no longer lock someone out of the admin.** Failed logins used to pause an account
  for an hour once it had 20 of them from anywhere, so anyone who knew a user name could keep its owner
  out. Now only the guessing address pauses. An account that is being guessed asks for the security
  check at every login instead (the built-in one even when the check is turned off), which slows bots
  down but lets people in. A browser that logged in before gets a signed cookie and skips both, until
  it gets the password wrong too often itself; a new password or "Sign out everywhere" voids those
  cookies. Wrong two-step codes still pause the account's code step, since only someone with the
  password can make them. The owner's email now says the account is being guessed, and the audit log
  says `login-guarded` instead of `login-paused`. See SPEC 8.
- **Releases tag themselves.** Merging a change of `App::VERSION` to main now publishes that version:
  the Release workflow tests, builds and signs the zip, creates the `vX.Y.Z` tag and the GitHub release.
  Pushing a tag by hand still works. See docs/install.md.
- **Main builds say which release they equal.** When the main build is made from a released commit, it
  counts from that release (`0.5.1-main.…`, not the version before) and Admin → Updates shows "same as
  release 0.5.0" next to its number. Release and main zips record their Git commit (`App::COMMIT`, in
  the signed `release.json`); the commit is under Technical details.

### Fixed

- **No needless update on the main channel.** An install that follows main is no longer offered a main
  build of the commit it already runs (for example right after switching from the release made from
  it). Main installs are still never offered a release, since main always has everything a release has.
- **More security hardening from the red-team review.**
  - An expired share link is now deleted on the next save, submit, publish or dashboard visit, not only when
    someone opens the editor.
  - A draft `config.php` can no longer set `output_dir`, `output_swap` or `keep_builds` (server settings).
  - Reading and changing `users.json` is locked, so two parallel logins can't both spend one recovery code or
    overwrite each other's change. A login puzzle is spent in one database transaction.
  - A login for an unknown name takes as long as one for a known name (fixed dummy hash).
  - "Forgot password?" no longer replaces an invite or reset link an administrator sent, or uses up its quota.
  - Old admin session files are cleaned up on hosts whose PHP never runs session cleanup (Debian, Ubuntu).
  - The session cookie is `Secure` also when TLS ends at a proxy and the site address is https://.
  - The main update channel refuses an older main build (a replayed, genuinely signed zip) unless forced.
- **Security hardening from a red-team review.**
  - The web root's `.htaccess` now blocks script extensions in any letter case (`shell.PHP`, `x.php.jpg`) and
    `.pht`. Restoring a backup refuses script files other than templates the same way.
  - A redirect can no longer shadow a live page by leaving off the trailing slash or using `//`, can't point
    into Lou's own folder, and its target can't start with `//`. A redirect status other than 301, 302, 307, 308
    or 410 is refused at build time instead of making Apache answer 500 for the whole site.
  - The session of a removed user no longer works for a new account with the same name, and a reset or invite
    link ends when the user changes their password.
  - Templates can't print `__FILE__`, `__DIR__` or `PHP_VERSION`-style constants (server paths and versions).
  - Restoring a backup's database removes the assistant sign-ins (OAuth) it carried; assistants connect again.

## 0.5.0

### New

- **Site search without server code.** `$v->search()` puts a search box in a theme; the build writes a
  search index per language, and the visitor's browser fetches it the first time the box is used and
  matches as they type, accents ignored (`arvizturo` finds `árvíztűrő`). Typical sites get one file of
  7 to 25 KB gzipped; above 300 KB (`search.shard_over_kb`) the index is split by the first two letters
  of each word and only the parts a query needs are fetched. Keyboard and screen reader friendly
  (combobox), works under the strict CSP. `$v->searchResults()` makes an optional results page, and the
  editor can leave a page out of the search. The starter site has both. See SPEC 6.4.
- **Lou has a logo.** An L in a rounded blue tile is the admin's browser-tab icon and sits in the top bar
  next to a "lou" wordmark, on the sign-in screens and in the installer too.
- **Code samples and tables in rich text.** Rich-text fields keep `<code>`, `<pre>`, `<hr>` and simple
  tables (`<table>`, `<thead>`, `<tbody>`, `<tr>`, `<th>`, `<td>`), so documentation and technical pages
  can show commands and option lists. Code samples can be syntax highlighted at build time: `<code>` and
  `<span>` keep classes named `language-…` and `hl-…`. Every other attribute is still stripped, apart from
  `scope` on `<th>`.

### Changed

- **Email and Custom code fold their sections too.** Email has a Sending card (badge: On or Not sending)
  and a Send a test email card. Custom code has cards for the head code, the end-of-page code (In use or
  Empty) and the security policy addresses (Strict, Report only or Off), with one Save button below.
- **The sender address can wait while emails only go to the log file.** In the installer and under
  Settings → Email it is required only with "Send with SMTP". Logged emails show a `From:` line, with
  `noreply@` and the site's domain standing in until an address is set.

### Security

- **The installer gives less away.** Anyone can open it before it has run, so it now names folders
  relative to Lou's parent folder (`lou/var/install-key.txt`, `public_html`) instead of by absolute path,
  shows PHP as major.minor without the binary's path, lists only what is missing or recommended, and keeps
  error details (paths, file names) in `var/error.log` instead of on the page.

### Upgrading

- Search is opt-in for existing sites: add `<?= $v->search() ?>` to a layout (and optionally a page that
  calls `$v->searchResults()`), then rebuild. Sites that don't use it get no index files.

## 0.4.0

### New

- **Maintenance mode.** A switch in the admin's top bar takes the site down for visitors for a while,
  until it is turned off or for a set time (it then comes back by itself, without cron on Apache and
  LiteSpeed). Visitors and search engines get a static page with status 503 and Retry-After, with a
  short, editable message in the site's design (`templates/maintenance.php`, texts `maintenance.title`
  and `maintenance.text`). No PHP runs for them. People signed in to the admin still see the live site
  through the site link in the top bar; previews, forms and the admin keep working. Apache and
  LiteSpeed need nothing extra; nginx and Caddy need a one-time snippet shown in the admin. Also
  `php lou maintenance on|off [--minutes=N]`.
- **Unread form submissions.** Submissions in the side menu shows how many are unread. Opening one marks
  it read, each can be marked read or unread from the list or its own page, and "Mark all as read"
  clears them (only the form the list is filtered to, when it is). The list can show unread only. Read
  state is shared by all editors and admins, like a team mailbox, and a submission shows who read it
  first. After updating, submissions already in the database count as read.
- **Dark mode for the admin.** The admin, editor sidebar, Review, login, installer and the assistant
  consent screen have a dark version. It follows the device's light or dark setting, and each user can
  pick Light or Dark instead under Profile → Appearance. The choice is applied by the server, so
  pages don't flash light first. The site preview in the editor keeps the site's own colours.
- **Colour themes for the admin.** Profile → Preferences has a colour theme: Blue (as before), Teal,
  Purple or Graphite. It changes buttons, links and the side menu, works with light and dark, and is
  only seen by that user. Every theme keeps text at WCAG AAA (7:1) in both light and dark.
- **Stronger contrast.** All admin text now meets WCAG AAA (at least 7:1) in both light and dark, so
  grey hints, links and status colours are a little darker in light mode. A test keeps it that way.
- **Error pages in the site's design.** Every live build writes 403, 404, 500 and 503 pages in each
  language, and `.htaccess` points `ErrorDocument` at them, so visitors no longer see the web server's
  bare "Forbidden" page. 404 stays the editable not-found page; the others use the site's
  `templates/error.php` (fields `status`, `title`, `text`, `home`) when it has one, otherwise a plain,
  neutral page. Wording comes from `error.*` strings, with English and Hungarian defaults. The PHP
  endpoints send the same pages when they fail.
- **Secret admin address.** The admin's login page moves to `/_app/<secret>`. New installs get a random
  one, shown on the installer's last page. Settings → Security → Admin address makes a new one, takes
  one you type, or turns it off; `'admin_slug'` in `.env.php` wins over it, and `php lou admin-url`
  prints or changes it. Every other address, `admin.php` included, shows the site's 404 page. AI
  assistants keep their MCP address and now sign in on `oauth.php`, which never shows the admin's
  address.
- **Admin address.** Settings → Security can give the admin an address of its own, such as
  `admin.example.com` (a cPanel subdomain or alias on the same web folder). The admin then answers
  only there and is a plain 404 on the site address. Optionally, every admin request must carry a valid
  Cloudflare Access token, checked against the team's public keys, so Access can't be bypassed by
  sending requests straight to the server. Forms, previews, share links and the assistants' connection
  stay on the site address. Both can only be saved from a request that already meets them, and
  `.env.php` (`admin_host`, `cloudflare_access`) turns them off at once after a lock-out.
- **Login protection** on Settings → Security. The failed-login limits (10 an hour per address, 20 per
  account) can be changed, the page shows failed logins of the last 24 hours and who is paused right
  now, with a button to lift the pauses. When an account reaches its limit its owner gets an email
  (can be turned off). The login and "forgot password" pages can ask for a security check: never,
  every time, or (the new default) only after 3 wrong attempts from an address or for an account.
- **Built-in spam check.** A proof-of-work puzzle the browser solves in a fraction of a second, with
  nothing to click and no outside service (`Captcha\ProofOfWork`, `captcha.js`). It works with the
  strict admin and site security policies. Cloudflare Turnstile and Google reCAPTCHA v3 can be used
  instead, on the login too.
- **Spam protection page** (Settings → Spam protection). Each form (contact, newsletter…) gets its own
  security check and per-visitor limit. **Every form uses the built-in check by default** (a form's
  `'captcha' => 'none'` in `site/config.php`, or the admin page, turns it off). Forms need JavaScript
  to be sent once a check is on, and the Turnstile and reCAPTCHA keys can be entered in the
  admin. A new secret key is checked with the service before it is saved, and secrets go to
  `var/secrets.json`.
- `php lou protection show|unblock|login-captcha off|after|always`, for when you are locked out.
- **Menu editor.** Pages → Menu lists the menu with buttons to move items up and down, put an item
  under the one above it (a submenu) or take it out again, and remove pages from the menu or add
  them back. The menu labels of one language can be edited on the same page. The menu is saved to
  `menu.json` in your draft and goes live through Review like any other change. Extra keys a
  template uses on menu items are kept.
- **Header and footer texts in the editor.** Templates can mark a Site details text with
  `$v->editableGlobal('footer')`. In the editor it gets a purple outline, and clicking it edits the
  shared text, which changes on every page. Undo works as for page edits.
- **Shared images.** An object with a `src` in `content/site/<lang>.json` (for example
  `"logo": {"src": "/assets/img/logo.png", "alt": "…"}`) is a shared image. Templates print it with
  `$v->globalImage('logo')`, and `$v->hasGlobal('logo')` checks whether it is set. It can be replaced
  on the Site details page or by clicking it in the editor. A new file is used in every language,
  and the description is per language.
- **Settings → MCP.** Turn the assistants' connection on for 1 hour, 4 hours, a day, a week or until
  turned off, and off again in one click, from the page or from the new MCP status in the admin's top
  bar. The page also switches the assistants' tools that change the draft (off = read-only) and the
  publish history, and which ways to connect are allowed: signing in, tokens, tokens in the address
  (`?key=`) and the plain HTTP fallback. Creating a token or app credentials while MCP is off offers to
  turn it on. `php lou mcp status|on [--for=2h]|off` does the same on the command line, and
  `'mcp' => false` in `.env.php` keeps it off for good.

### Changed

- **Folding settings sections.** Security, MCP, Spam protection and General settings show each section as a
  card with its title, a status badge (such as On, Optional, Strict or Easy to guess) and a one-line
  summary; a click opens it. "Expand all" opens every section, a #link opens its section, and each
  browser remembers which sections were left open. They are native `<details>`, so they work without
  JavaScript.
- **One Admin address section.** Security's "Secret login address" and "Admin address" are one section:
  the admin's current address with a copy button, the secret address, then (folded) an address of its
  own with Cloudflare Access. `.env.php` overrides and the lock-out checks work as before.
- **MCP is off by default.** On a new site, `mcp.php`, `oauth.php` and `/.well-known/oauth-*` answer
  with the site's own 404 page until an admin turns MCP on, so nobody can tell an assistant bridge is
  there. **Updated sites that already have assistants** (a token, a signed-in app or app credentials)
  keep MCP on, so nothing an assistant relies on stops working; Settings → MCP says so and suggests a
  time limit. Turning it off deletes nothing: tokens and sign-ins work again once it is back on.
- **Form addresses without `.php`.** Forms and newsletter sign-ups now post to `/<endpoint folder>/submit`,
  and the endpoint responses no longer send PHP's `X-Powered-By` header, so the public site doesn't show
  what it runs on. The endpoint folder's `.htaccess` rewrites the new address; the old `submit.php`
  address keeps working. On nginx, add the rewrite shown in `docs/SPEC.md` (section 7).
- Login and form protection settings are server settings (`protection` in `var/settings.json`):
  `site/config.php` can't set them, and a form's choice on the admin page wins over its `captcha` and
  `rate_limit` in `site/config.php`. Forms may now also set their own `rate_limit`.
- The admin folder's `.htaccess` policy now also allows the captcha services; `admin.php` keeps sending
  its strict policy on every page except a login or "forgot password" page that shows Turnstile or
  reCAPTCHA.
- **Editor sidebar.** Undo, Redo and Review sit in a bar at the top of the editor panel that stays in
  view while it scrolls, together with the draft status. Page settings start collapsed like the other
  panels, and "Show it to someone" is now "Share".
- **Custom code is read-only for assistants.** The bridge refuses to write or delete `site/code.json`
  (reading still works), and an older assistant draft that changes it is submitted without that change,
  so only admins can change code that runs on every live page.
- **License.** Lou is MIT licensed; `LICENSE` ships in release zips. The bundled PHPMailer stays
  LGPL-2.1.

### Fixed

- On Apache, `/.well-known/oauth-authorization-server` (and the other discovery addresses) answered 403,
  because the rule that hides dot files also matched `.well-known`. Dot files stay hidden.

### Upgrading

- Existing installs keep `/_app/admin.php` (or `/_lou/admin.php`) until an admin turns the secret
  address on under Settings → Security. The Dashboard suggests it. Rebuild once after updating so the
  error pages and the new `.htaccess` rules are written.
- MCP stays on after the update when the site already has assistants (see Changed). Check
  Settings → MCP and consider a time limit.
- Sites with their own design can add `templates/error.php` and the `error.*` strings for themed
  403, 500 and 503 pages; without them the plain pages are used.
- Forms now use the built-in spam check unless they say otherwise, and a form with a check needs
  JavaScript to be sent. To keep a form without any check, set `'captcha' => 'none'` for it in
  `site/config.php` or on Settings → Spam protection.
- Forms post to `/<endpoint folder>/submit` after the rebuild. Apache and LiteSpeed need nothing; on
  nginx add the rewrite from `docs/SPEC.md` (section 7). Maintenance mode on nginx or Caddy needs the
  snippet shown on its admin page.

## 0.3.0

### New

- **Theme page and theme library.** Uploading a design zip moves from Updates to its own Admin → Theme
  page. Every uploaded theme is kept in `var/themes/`, together with the design in use before each
  upload or switch. Any stored theme can be previewed on today's live content at a secret link, and
  "Use this theme" switches to it through Review like any other change.
- **Custom code.** Settings → Custom code takes HTML for just before `</head>` and just before
  `</body>` on every live page (analytics, tag managers, cookie banners, chat widgets). It is stored in
  `site/code.json` and goes through Review, History and backups. Previews, share links and the editor
  never get it.
- **Security page.** Settings → Security sets the live site's Content Security Policy: strict,
  report-only or off. Live builds widen the policy with exactly the sources listed on the Custom code
  page. The site-wide "Require two-step login for everyone" switch moves here from Users.
- **Search engines and sharing.** Layouts call `<?= $v->head() ?>` to print the title, meta
  description, canonical and hreflang links, robots rule, Open Graph and Twitter tags (on by default)
  and JSON-LD. There is a title pattern with per-page overrides, a share image fallback chain,
  `"noindex": true` per page, and build suggestions (title and description length, duplicates, alt
  text, broken internal links, large images) shown on Review. Layouts that still call
  `$v->seoLinks()` keep working.
- **IndexNow (opt-in).** Settings → Search engines can ping IndexNow with new, changed and removed
  addresses after each live build, and send the whole sitemap once for a launch. A failed ping never
  fails a build. The same page has the sitemap address and links to submit it by hand.
- **Choose what a backup includes.** Backups → Create backup has one checkbox per part: pages and texts,
  uploaded images, design, form submissions and subscribers, edit history (off by default) and stored
  themes. Restore lets you pick which parts to put back. The CLI takes `--parts` and `--exclude`.
- **Redirects import and export.** Settings → Redirects exports the list as Excel (.xlsx) or CSV and
  imports a file in the same shape, with a preview of every change before anything is saved.
- **Daily update check.** When an admin opens the admin and no check ran in the last 24 hours, Lou checks
  for a new version in the background. Dashboard and Updates show a badge when one is available. There
  is no cron, and nothing runs without a signed-in admin.

### Changed

- **Admin menu with sub-pages.** Sections open to list their sub-pages, and show them in a flyout on
  hover or keyboard focus (CSS only).
  - Dashboard: Home, Updates (Updates now only updates Lou itself)
  - Pages: All pages, Site details, Shared links
  - Users: All users, AI assistants
  - History: Changes, Undo a publish (the old Builds page, admins only)
  - Settings: General, Email, Search engines, Redirects, Custom code, Security
- Email settings (sender, SMTP, test email) move from General to Settings → Email.
- Shared preview links get their own page under Pages.
- Settings pages use the full width; forms and text keep a readable line length.

### Fixed

- Password reset and invite emails are built only from the saved site address, never from the
  request's Host header. Without a saved site address nothing is emailed, and the error log says so.

### Upgrading

- Layouts should switch from `$v->seoLinks()` and a hand-written `<title>` to `<?= $v->head() ?>`.
  Old layouts still build, and the build checks point out what to change.
- Update from Admin → Dashboard → Updates or with `php lou update`. Content, `var/` and `.env.php` are
  kept.

## 0.2.1

First release from the current repository, signed with a new release key. Installs from earlier zips
need the new `src/Setup/release-key.pub` before they accept updates.
