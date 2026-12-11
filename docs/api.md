# HTTP API

Lou's assistant bridge speaks two protocols on one address, `/<endpoint folder>/mcp.php`:

- **MCP** (Model Context Protocol, JSON-RPC 2.0 over POST) for AI assistants. This is the main way in: see [Connecting an assistant](../README.md#connecting-an-assistant).
- **A plain HTTP API** for scripts, OpenAPI connectors and anything else that doesn't speak MCP. It runs the same tools, with the same sign-in, permissions and limits. This page describes it.

The examples use `https://example.com/_app/mcp.php`. `_app` is the endpoint folder: installs set up from a checkout use `_lou`, and **Settings → General → Admin folder** renames it. A separate admin address only moves the admin; `mcp.php` stays on the public site.

## Turning it on

The bridge is off on a new site. While it is off, every request to `mcp.php` gets the site's own 404 page, so the public site doesn't reveal that there is a bridge at all. An admin turns it on under **Admin → Settings → MCP** for 1 hour, 4 hours, 1 day, 7 days or until turned off, or with `php lou mcp on [--for=2h]`. `'mcp' => false` in `.env.php` keeps it off for good.

The same page has these options (all on by default):

| Option | When off |
| --- | --- |
| Plain HTTP endpoints | `?tool=` and `?openapi` answer `404 {"ok": false, "error": "…"}`. MCP keeps working. |
| Tools that change the draft | Assistants are read-only. The write tools are left out of the OpenAPI document and answer 403. |
| Publish history tools | `list_site_updates` and `get_site_update` are left out and answer 403. |
| Signing in (OAuth) | `louat_` access tokens are refused. |
| Tokens | `lou_` bridge tokens are refused. At least one of signing in and tokens stays on. |
| Tokens in the address | `?key=` is ignored. |

## Authentication

Every request except `GET ?openapi` needs a token, normally as a header:

```
Authorization: Bearer lou_…
```

Two kinds of token work:

- **Bridge tokens** (`lou_` + 48 hex characters). Create one under **Admin → Users → AI assistants** or with `php lou token add NAME`. Lou keeps only a SHA-256 hash in `var/tokens.json`, so the token is shown once. Revoke it on the same page.
- **OAuth access tokens** (`louat_…`) from signing in (OAuth 2.1 with PKCE; Lou is its own authorization server, see the [specification](SPEC.md)). They last an hour and are renewed with the refresh token. This suits apps that sign in, such as OpenAPI connectors in Copilot Studio.

Clients that can only take a URL can send a bridge token as `?key=lou_…`. Addresses end up in server logs and browser histories, so prefer the header, and turn the option off when nothing needs it.

A request without a token, or with a bad one, gets `401` with a `WWW-Authenticate: Bearer` header. While signing in is on, that header carries `resource_metadata="…"`, the address where OAuth clients find out how to sign in (RFC 9728).

## Calling a tool

```
POST /_app/mcp.php?tool=<tool name>
Content-Type: application/json

{ …the tool's arguments… }
```

The body is a JSON object with the tool's arguments. An empty body means no arguments. A successful call answers:

```json
{"ok": true, "result": …}
```

`result` is whatever the tool returns: an object, a list or a text.

```sh
# what the site is made of: content model, pages, templates, rules (start here)
curl -s -X POST 'https://example.com/_app/mcp.php?tool=describe_site' \
  -H 'Authorization: Bearer lou_…'

# read a file
curl -s -X POST 'https://example.com/_app/mcp.php?tool=read_site_file' \
  -H 'Authorization: Bearer lou_…' -H 'Content-Type: application/json' \
  -d '{"path": "content/pages/home/en.json"}'

# change a file in your draft (content replaces the whole file), build a preview,
# then hand it to a person for review
curl -s -X POST 'https://example.com/_app/mcp.php?tool=write_site_file' \
  -H 'Authorization: Bearer lou_…' -H 'Content-Type: application/json' \
  -d '{"path": "custom.css", "content": "h1 { letter-spacing: -0.01em; }\n"}'
curl -s -X POST 'https://example.com/_app/mcp.php?tool=build_preview' -H 'Authorization: Bearer lou_…'
curl -s -X POST 'https://example.com/_app/mcp.php?tool=submit_for_review' \
  -H 'Authorization: Bearer lou_…' -H 'Content-Type: application/json' \
  -d '{"summary": "New welcome title"}'
```

Arguments are read leniently, because API connectors disagree on how to send them: a JSON string instead of an object, the object wrapped one level deep (`{"body": {…}}`), other spellings of a name (`filePath`, `file_path`), `{"value": "…"}` objects and JSON file content sent as an object all work. Declared names always win and unknown keys are dropped.

## Describing the API

```
GET /_app/mcp.php?openapi
```

returns an OpenAPI 3.1 document with one `POST ?tool=<name>` operation per tool, generated from the same definitions as MCP's `tools/list`. Tools switched off on the site are left out. Import it into an OpenAPI connector (Copilot Studio, a GPT action, Postman) and set bearer authentication. This request needs no token, so while the bridge is on, anyone can read the site's name and tool list (never content or secrets).

## Tools

The tools are the same as MCP's. Each tool's arguments are in the OpenAPI document.

| Group | Tools |
| --- | --- |
| Start | `describe_site` |
| Files | `list_site_files`, `read_site_file`, `write_site_file`, `delete_site_file`, `upload_site_image` (re-encoded to WebP), `upload_site_file` (videos and downloads), `upload_site_font` |
| Draft | `build_preview`, `get_changes`, `submit_for_review`, `discard_changes` |
| Collections | `list_entries`, `get_entry`, `save_entry`, `delete_entry`, `reorder_entries`, `save_terms`, `save_schema` |
| Pages and menu | `list_page_types`, `create_page`, `duplicate_page`, `delete_page`, `set_visibility`, `get_menu`, `save_menu` |
| History (read-only) | `list_site_updates`, `get_site_update` |
| Feedback | `report_problem` (tells the site owner what the caller couldn't do; shown under Dashboard → Site health) |

The old file tool names (`list_files`, `read_file`, `write_file`, `delete_file`, `upload_image`) are still accepted.

## What a caller can do

- **Its own draft only.** Every token and every signed-in app works in its own draft, like an admin user. Nothing a caller does is live: `submit_for_review` moves the changes to staging, and a person publishes them under **Admin → Review**. There is no publish tool.
- **Inside `site/` only.** Writes are limited to `templates/`, `content/`, `collections/`, `taxonomies/`, `assets/`, `config.php`, `menu.json`, `redirects.json` and `custom.css`. Text files up to 512 KB of valid UTF-8, PHP only in `templates/` and `config.php`, and template PHP is checked against an allowlist because it runs at build time. The custom head and body code (`code.json`) can be read but not changed.
- **No people data.** No tool reads form submissions, subscribers, users, tokens or server settings.
- **Signed-in apps** act for the person who approved them, who must be an editor or admin. The grant stops working while that person is removed or below editor, and ends when they change their password or sign out everywhere.

Every change is recorded under the token's or app's name in drafts, Review and the audit log.

## Errors and limits

| Status | Meaning |
| --- | --- |
| 200 | `{"ok": true, "result": …}` |
| 401 | No token, or the token is wrong, revoked, expired or switched off. |
| 403 | A browser `Origin` that isn't the site (`base_url` or `bridge.allowed_origins` in `site/config.php`), or a tool switched off on the site. |
| 404 | Unknown tool, the plain HTTP endpoints are switched off, or (as the site's 404 page) the whole bridge is off. |
| 405 | Anything but `POST` (and `GET ?openapi`). |
| 422 | The tool refused the call. `error` says why in plain words, for example a path outside `site/`, a missing argument (naming the keys and types that arrived) or the call rate limit. |
| 429 | Too many failed sign-ins from this IP address. |

Errors other than the site's 404 page and 405 are JSON with an `error` text; tool errors (403, 404, 422) also carry `"ok": false`.

- 20 failed authentications per 15 minutes per IP address, then 429.
- 300 tool calls per 10 minutes per token or app, then 422 with a "Rate limit reached" error.
- Unknown tools, switched-off tools and refused calls are listed under **Dashboard → Site health**, so the site owner sees what didn't work.
