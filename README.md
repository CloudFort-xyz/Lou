<img src="stubs/_lou/icon.svg" width="64" height="64" alt="">

# Lou

A static-first CMS for simple websites, in plain PHP (8.3 to 8.6). There's no framework, no Composer dependencies and no Node.

- Every public page is pre-built static HTML.
- A few tiny PHP endpoints handle forms, the admin and the LLM bridge.
- Clients edit text and images. Layout and structure change through an LLM chat session, with a preview and an approval step before anything goes live.

See [docs/SPEC.md](docs/SPEC.md) for the full design.

![The admin dashboard](docs/screenshots/dashboard.png)

More screenshots are in [docs/screenshots](docs/screenshots): Review, redirects import, custom code, security and the mobile menu.

## What's in it

- **Static builder.** Pages in every configured language, pretty URLs, automatic 301 redirects when a page moves, `sitemap.xml`, error pages (403, 404, 500, 503) in the site's own design, and atomic swaps so visitors never see a half-built site.
- **Forms.** One submit endpoint for every form, SQLite storage, SMTP via bundled PHPMailer, Mailchimp/MailerLite/webhook newsletter sign-ups (the Forms and Newsletter plugins), layered spam protection with optional Turnstile or reCAPTCHA, and progressive-enhancement JS.
- **Admin and inline editor** (at a secret address in the endpoint folder): click-to-edit text, rich text and images in a live preview, undo/redo, repeatable items and pages, Site details for shared texts, drafts, Review, History with undo, shareable preview and live viewer links.
- **Users.** Admin, editor and contributor roles, email invites, password reset, optional or required two-step login (TOTP), per-user language and time zone.
- **LLM bridge.** An MCP server (`mcp.php`, plus a REST/OpenAPI fallback) that lets any assistant edit its own draft, build a private preview and submit it for review. Assistants sign in with OAuth or use a bridge token. Nothing goes live until a person publishes it.
- **Design.** Upload a site design as a zip on the Theme page, keep earlier themes in a library, preview them on live content and switch through Review.
- **Search engines.** `<?= $v->head() ?>` prints the title, description, canonical, hreflang, Open Graph and JSON-LD; builds suggest fixes; IndexNow is opt-in.
- **Custom code and security.** Analytics or chat widget code for `<head>` and `</body>`, with the Content Security Policy widened only as far as that code needs (strict, report-only or off).
- **Backups.** Single-file zip backups made of parts (content, images, design, database, history, themes), restored through Review.
- **Install and updates without Git.** Release zip, web installer, signed updates with a daily check.

## Install

Download `lou-<version>.zip` from the [releases](https://github.com/Lou-CMS/Lou/releases), upload the `lou/` folder next to your web root, point the domain at `lou/public` (or copy `install.php` into a fixed `public_html`) and open the site. The web installer checks the server, sets up the site, your admin account and email, and builds. The admin is then at a secret address the installer shows you, such as `/_app/k3jx9q2mzt7v4pw8ra1c` (bookmark it; `php lou admin-url` prints it again). (`_app` is the endpoint folder; installs set up from a checkout use `_lou`, and **Settings → General → Admin folder** renames it. The examples below use `_app`.) Updates come from **Admin → Dashboard → Updates** or `php lou update`, verified against the release signature. No Git, SSH or Composer is needed. See [docs/install.md](docs/install.md).

> **Web server: Apache or LiteSpeed works out of the box.** Lou's security headers, redirects, error pages,
> the admin address, the clean form address and maintenance mode all live in the `.htaccess` files every
> build writes. **nginx and Caddy don't read `.htaccess`**, so on those servers these features do nothing
> until you add the equivalent rules to the server's own configuration. Maintenance mode shows its
> nginx and Caddy lines (with a copy button) under **Maintenance mode → Technical details**; the others
> are described in [docs/SPEC.md](docs/SPEC.md). Without them, a site on nginx or Caddy still serves its
> pages, but stays up when maintenance mode is on.

Git-based deploys (`php lou deploy`, cPanel's `.cpanel.yml`) remain available: see [docs/deploy-cpanel.md](docs/deploy-cpanel.md).

## Quick start (from a checkout)

```sh
php lou build           # build site/ into public/ (atomic swap)
php lou user add NAME --role=admin   # create an admin user, then open /_lou/admin.php (in a checkout)
php lou serve           # build a preview and serve it on http://localhost:8000
php lou check           # check PHP version, extensions, folders and config
php lou update          # update Lou from the latest release (installs from a zip)
php lou user invite NAME --email=…   # create a user who chooses their own password from a link
php lou release         # build lou-<version>.zip into dist/
php lou deploy ~/lou    # copy the code from this checkout into an install and build (cPanel)
php lou backup          # single-file backup into var/backups/ (--parts=… / --exclude=… pick what goes in)
php lou backup cleanup --keep=10   # delete old backups (or --before=DATE; lists only until --yes)
php lou restore FILE    # restore a backup (the current state is backed up first)
php lou submissions     # export form submissions as CSV
php lou retry           # re-run failed email/newsletter/webhook actions
php lou token add NAME  # bridge token for an assistant (or create one under Admin → Users → AI assistants)
php lou version         # show the version
php tests/run.php       # run the tests (one process per CPU core; --jobs=1 for one)
```

On the server, point the domain's document root at `public/`. Nothing else in the repo should be web-accessible.

`php lou check` lists missing PHP pieces (version, extensions, writable folders, config). For cPanel with Git Version Control, `.cpanel.yml` runs `php lou deploy ~/lou`, which copies the code into the live install, seeds `site/` on the first deploy only, and builds. See [docs/deploy-cpanel.md](docs/deploy-cpanel.md).

Email (sender, SMTP server and password) is set by an admin under **Settings → Email**, which also sends a test email. The SMTP password is kept in `var/secrets.json` (outside the web root, mode 0600) and is never shown again. Turnstile and reCAPTCHA keys can be entered under **Settings → Spam protection** (secrets go to `var/secrets.json` too). Other secrets (API keys) go in `.env.php` next to `site/`. See `.env.example.php`. SMTP in `.env.php` still works, and the admin values take over once saved.

## Layout

```
lou            CLI
src/           Lou core (namespace Lou\)
stubs/         copied into every build (.htaccess, endpoint stubs into the endpoint folder: _app for web installs, else _lou)
site/          the site: config, menu, redirects, content/, templates/, assets/
var/           runtime data, gitignored (database, users, drafts, staging, history, builds, backups, themes)
public/        build output = web root, gitignored
```

## Content in two lines

- `site/content/pages/<page-id>/<lang>.json` is one file per page per language. The page id never changes, and the `slug` is per language.
- Templates are plain PHP using `$v`: `$v->text('hero.title')`, `$v->url('contact')`, `$v->t('form.send')`, `$v->editable('hero.title')`.
- Forms: define them under `forms` in `site/config.php`, then use `<form<?= $v->forms->attrs('contact') ?>><?= $v->forms->fields('contact') ?> … <?= $v->forms->captcha('contact') ?></form>` (forms come with the Forms plugin, Settings → Plugins).

## Drafts, staging and history

Everyone (each admin user and each assistant) edits their own **draft**. **Submit** moves a draft's changes to **staging**, and anyone who can edit can **publish** staging under **Review**. Two people changing the same file is flagged as a conflict. Every publish keeps the old and new version of each changed file, templates included, under **History → Changes**. From there you can undo a publish or a single file, which puts the old version into your draft. Admins can also put an earlier live build back at once under **History → Undo a publish**. Limit it with `'history' => ['keep' => 200, 'days' => 0]`, or turn it off with `'history' => false`.

To show a client your edits as you make them, use **Create a live viewer link** in the editor. The link reloads by itself whenever you save, using plain static polling with no extra server.

## Connecting an assistant

The bridge is off on a new site: until an admin turns it on under **Admin → Settings → MCP** (for an hour, a day… or until turned off), its address answers like a page that doesn't exist. The admin's top bar shows whether it is on, with a button to turn it off.

Most assistants (Claude, ChatGPT, Copilot Studio, VS Code, Gemini CLI) only need the bridge address, `https://example.com/_app/mcp.php`: they open a sign-in page where an editor or admin logs in and approves them (OAuth 2.1). Connected apps are listed, and can be disconnected, under **Admin → Users → AI assistants**.

For clients that can't sign in, create a token on the same page. It shows ready-to-paste snippets. For Claude Code:

```sh
claude mcp add --transport http lou https://example.com/_app/mcp.php --header "Authorization: Bearer lou_…"
```

Apps that take only a URL and can't sign in can use `https://example.com/_app/mcp.php?key=lou_…` with no authentication set. The assistant only ever writes to its own draft. Templates it writes are checked against an allowlist, because template PHP runs on the server at build time. Nothing goes live until someone publishes it.

Scripts and OpenAPI connectors that don't speak MCP can call the same tools over plain HTTP (`POST …/mcp.php?tool=<name>`, described at `…/mcp.php?openapi`): see [docs/api.md](docs/api.md).

Set `'git' => ['commit' => true]` in `site/config.php` to commit `site/` after each publish, if the install is a Git checkout. Lou never pushes.

## License

Lou is released under the [MIT License](LICENSE). Copyright (c) 2026 Bence Fodor.

It bundles one third-party library, [PHPMailer](https://github.com/PHPMailer/PHPMailer), unmodified in
`vendor-bundled/phpmailer/`. PHPMailer is licensed under the GNU Lesser General Public License 2.1;
its own license is in [vendor-bundled/phpmailer/LICENSE](vendor-bundled/phpmailer/LICENSE). Any changes
to PHPMailer's own files must stay under that license.

The Lou logo (the L icon in `stubs/_lou/icon.svg` and the "lou" wordmark in `src/Admin/Brand.php`) is drawn
from outlines of [Fraunces](https://github.com/undercasetype/Fraunces), licensed under the SIL Open Font
License 1.1. No font file is bundled.

Sites built with Lou (your content, templates, assets and the generated HTML) are yours, and Lou's
license doesn't apply to them.
