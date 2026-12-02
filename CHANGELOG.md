# Changelog

What changed in each Lou release. The release workflow publishes a version's section here as the
text of its GitHub release (`php lou release-notes --version=X`).

## Unreleased

### New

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

### Fixed

- On Apache, `/.well-known/oauth-authorization-server` (and the other discovery addresses) answered 403,
  because the rule that hides dot files also matched `.well-known`. Dot files stay hidden.

### Upgrading

- Existing installs keep `/_app/admin.php` (or `/_lou/admin.php`) until an admin turns the secret
  address on under Settings → Security. The Dashboard suggests it. Rebuild once after updating so the
  error pages and the new `.htaccess` rules are written.
- Sites with their own design can add `templates/error.php` and the `error.*` strings for themed
  403, 500 and 503 pages; without them the plain pages are used.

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
