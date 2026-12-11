# MCP: connecting an AI assistant

Lou has a built-in MCP server (Model Context Protocol), called the bridge. Any MCP client can use it to read and change the site: Claude, ChatGPT, Microsoft Copilot (through Copilot Studio), GitHub Copilot in VS Code, Gemini CLI, or a script of your own. An assistant always works in its own draft. Nothing it does goes live until a person publishes it.

The bridge address is `https://example.com/_app/mcp.php`. `_app` is the endpoint folder: installs set up from a checkout use `_lou`, and **Settings → General → Admin folder** renames it. A separate admin address only moves the admin. `mcp.php` stays on the public site.

## Turning it on

The bridge is off on a new site. While it is off, `mcp.php` and the sign-in addresses aren't on the live site at all, so a request gets the site's own 404 page and the public site doesn't reveal that there is a bridge. An admin turns it on under **Admin → Settings → MCP** for 1 hour, 4 hours, 1 day, 7 days or until turned off, or with `php lou mcp on [--for=2h]`. The admin's top bar shows whether it is on, and turns it off in one click. When the time is up it switches itself off. No cron is needed. `'mcp' => false` in `.env.php` keeps it off for good.

The same page has these options, all on by default:

| Option | When off |
| --- | --- |
| Tools that change the draft | Assistants are read-only. The write tools are left out of `tools/list`, and calling one returns an error. |
| Publish history tools | `list_site_updates` and `get_site_update` are left out. |
| Signing in (OAuth) | Only tokens work. |
| Tokens | Only signing in works. At least one of signing in and tokens stays on. |
| Tokens in the address | `?key=` is ignored. |
| Plain HTTP endpoints | `?tool=` and `?openapi` (see [Clients without MCP](#clients-without-mcp)) answer 404. |

## Connecting

**Admin → Users → AI assistants** has step-by-step instructions and ready-to-paste snippets for each app, with the site's own address filled in.

### Signing in (most apps)

Most apps need only the bridge address. They open a sign-in page where an editor or admin logs in, with two-step login if it is on, and approves the app. That's OAuth 2.1 with PKCE. Lou is its own authorization server, so there is nothing else to set up.

- **claude.ai, Claude Desktop, ChatGPT and other chat apps:** add a custom connector with the bridge address. Leave the client ID and secret empty, because the app registers itself. ChatGPT needs developer mode for custom connectors.
- **Microsoft Copilot:** make an agent in Copilot Studio, then go to **Tools → Add a tool → New tool → Model Context Protocol**. Paste the bridge address as the server URL and choose **OAuth 2.0 → Dynamic discovery**. If it only offers **Manual**, create **app credentials** (client ID and secret) on the AI assistants page and paste those.
- **Claude Code:** run `claude mcp add --transport http lou https://example.com/_app/mcp.php`, then type `/mcp` and choose **Authenticate**.
- **GitHub Copilot in VS Code:** add `{"servers": {"lou": {"type": "http", "url": "https://example.com/_app/mcp.php"}}}` to `.vscode/mcp.json`.
- **Gemini CLI:** run `gemini mcp add --transport http lou https://example.com/_app/mcp.php`, then `/mcp auth lou`.

Each approval is a **grant** for one app and one person, named "App – person". That name is how the assistant shows up in drafts, Review and the audit log. A grant only works while its person is an editor or admin. It ends when they change their password or sign out everywhere. Connected apps are listed, and can be disconnected, on the AI assistants page.

Technically, an unauthenticated request gets `401` with `WWW-Authenticate: Bearer resource_metadata="…"` (RFC 9728). The metadata leads the client to `oauth.php` in the endpoint folder for dynamic registration (RFC 7591), authorization with PKCE, tokens and revocation (RFC 7009). The web root's `.htaccess` answers `/.well-known/oauth-authorization-server` and `/.well-known/oauth-protected-resource` from there. Access tokens (`louat_…`) last an hour. Refresh tokens last 90 days and rotate on every use.

### Tokens (apps that can't sign in)

Create a token per assistant on the AI assistants page, or with `php lou token add NAME`. Bridge tokens look like `lou_` followed by 48 hex characters. Lou stores only a SHA-256 hash in `var/tokens.json`, so a token is shown once. Revoke it on the same page.

Send it as a header:

```sh
claude mcp add --transport http lou https://example.com/_app/mcp.php --header "Authorization: Bearer lou_…"
```

Apps that take only a URL can use `https://example.com/_app/mcp.php?key=lou_…` with no authentication set. In Copilot Studio that's **API key**, type **Query**, parameter `key`. The address then holds the token, so keep it as secret as a password, and switch **Tokens in the address** off when nothing needs it.

## How an assistant works with the site

1. `describe_site` first. It explains how the site is built (content model, templates and their `$v` helpers, rules), and lists the languages, pages, templates and forms. It also shows the assistant's draft and what is waiting on staging.
2. It reads and changes files, entries, pages and the menu in **its own draft**, just like an admin user's draft.
3. `build_preview` builds the draft at a secret preview link and reports warnings and redirects.
4. `submit_for_review` moves the changes to staging with a summary for the reviewer. A person then publishes them under **Admin → Review**. There is no publish tool.

## Tools

| Group | Tools |
| --- | --- |
| Start | `describe_site` |
| Files | `list_site_files`, `read_site_file`, `write_site_file`, `delete_site_file`, `upload_site_image` (re-encoded to WebP and resized), `upload_site_file` (videos and downloads, kept as they are), `upload_site_font` (woff2, woff, ttf, otf) |
| Draft | `build_preview`, `get_changes` (diffs, problems, conflicts), `submit_for_review`, `discard_changes` |
| Collections | `list_entries`, `get_entry`, `save_entry`, `delete_entry`, `reorder_entries`, `save_terms`, `save_schema` |
| Pages and menu | `list_page_types`, `create_page`, `duplicate_page`, `delete_page`, `set_visibility`, `get_menu`, `save_menu` |
| History (read-only) | `list_site_updates`, `get_site_update` |
| Feedback | `report_problem`: tells the site owner what the assistant couldn't do. It shows under **Dashboard → Site health**. |

`tools/list` gives each tool's arguments as a JSON Schema. The old file tool names (`list_files`, `read_file`, `write_file`, `delete_file`, `upload_image`) still work but are no longer listed, because Copilot Studio routes `read_file` to its own file reader.

Clients disagree on how to send arguments, so Lou reads them leniently. It accepts a JSON string instead of an object, arguments wrapped one level deep (`{"body": {…}}`) or sent under `input`/`parameters`, other spellings of a name (`filePath`, `file_path`), and `{"value": "…"}` objects. Declared names always win and unknown keys are dropped.

## What an assistant can and can't do

- **Its own draft only.** It can't publish, roll back, restore or change settings.
- **Inside `site/` only.** It can write `templates/`, `content/`, `collections/`, `taxonomies/`, `assets/`, `config.php`, `menu.json`, `redirects.json` and `custom.css`. Paths must be ASCII, with no dotfiles and no `..`. Text files are limited to 512 KB of valid UTF-8. PHP is allowed only in `templates/` and `config.php`, and template PHP is checked against an allowlist, because it runs at build time. The custom head and body code (`code.json`) can be read but not changed.
- **No people data.** No tool reads form submissions, subscribers, users, tokens or server settings. The history tools show site files and names only.
- **Everything is recorded** under the token's or grant's name, in drafts, Review and the audit log.

## Protocol details

`mcp.php` implements MCP's Streamable HTTP transport: JSON-RPC 2.0 over `POST`, with plain JSON responses and no SSE stream. A `GET` gets `405`. The supported protocol versions are 2025-06-18, 2025-03-26 and 2024-11-05. The methods are `initialize`, `ping`, `tools/list` and `tools/call`. Batches and notifications are accepted.

```sh
curl -s https://example.com/_app/mcp.php -H 'Authorization: Bearer lou_…' -H 'Content-Type: application/json' \
  -d '{"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "read_site_file", "arguments": {"path": "menu.json"}}}'
```

A tool that refuses a call (a path outside `site/`, a missing argument, the rate limit) returns a normal result with `isError: true` and a plain-words reason, so the model can fix it and try again. A missing-argument error names the keys and types that arrived, never the values.

| Status | Meaning |
| --- | --- |
| 401 | No token, or the token is wrong, revoked, expired or switched off. |
| 403 | A browser `Origin` that isn't the site. Allow more origins with `bridge.allowed_origins` in `site/config.php`. Desktop and command-line clients send no Origin. |
| 404 | The bridge is off (the site's 404 page). |
| 405 | A `GET`. |
| 429 | Too many failed authentications from this IP address. |

Limits:

- 20 failed authentications per 15 minutes per IP address.
- 300 tool calls per 10 minutes per token or grant.
- 20 self-registrations per hour per IP address. Unused registrations are forgotten after 7 days.

Unknown tools, switched-off tools and refused calls are listed under **Dashboard → Site health**, so the site owner sees where assistants got stuck.

## Clients without MCP

For tools that can't speak MCP, such as an OpenAPI connector or a quick script, the bridge has a plain HTTP fallback on the same address. It uses the same tools, tokens and limits:

- `POST /_app/mcp.php?tool=<name>` with the arguments as a JSON object body returns `{"ok": true, "result": …}`. A refused call returns `422` with `{"ok": false, "error": "…"}`.
- `GET /_app/mcp.php?openapi` returns an OpenAPI 3.1 description generated from the tool list. This request needs no token.

Switch it off under **Settings → MCP → Plain HTTP endpoints** if nothing uses it.
