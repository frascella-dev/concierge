# Concierge

**The MCP server for WordPress.** Connect Claude and ChatGPT to your site: they read and
write content as a WordPress user, within the rules you set, and every change is logged and
can be undone.

> Status: **0.1 — foundations**. The MCP endpoint, content tools, the audit log and undo work
> today with Application Passwords (Claude Code, Claude Desktop, Cursor, scripts). OAuth for
> Claude.ai and ChatGPT arrives in 0.2. See the [roadmap](#roadmap).

## What it does

- **One endpoint, every MCP client.** Streamable HTTP at `/wp-json/concierge/v1/mcp`,
  speaking MCP 2026-07-28 (stateless) and the earlier revisions (2025-11-25, 2025-06-18,
  2025-03-26, 2024-11-05) on the same URL. No sessions, so it runs on any host.
- **Abilities-first.** Every tool is a WordPress Ability (the core Abilities API, WordPress
  6.9+), with input and output schemas and read-only/destructive hints.
- **The AI is a WordPress user, never more.** It runs as the account that connected it, with
  that account's capabilities, narrowed by the connection's scopes and the site's policy.
- **Markdown in, Markdown out.** Content is written in Markdown and stored as real blocks;
  rich blocks (columns, covers, page builders) come back as block markup and survive the
  round trip untouched.
- **Everything is logged and reversible.** Each call lands in the audit log; each write keeps
  a before/after snapshot that `change_revert` (or one click) puts back.
- **Safe by default.** Protected pages, allowed post types, draft-only mode (AI edits to
  published content become proposals a person applies), bulk limits, rate limits, a kill switch.

## Requirements

WordPress 6.9 or later, PHP 8.1 or later.

## Install

Download `concierge-x.y.z.zip` from the [releases](https://github.com/frascella-dev/concierge/releases)
and upload it in **Plugins → Add New → Upload Plugin**. Updates then arrive like any other plugin's.

## Connect (0.1: Application Passwords)

1. In **Users → Profile → Application Passwords**, create one named after the client.
2. Add the server to your client with the endpoint URL and Basic authentication:

**Claude Code**

```sh
claude mcp add --transport http wordpress https://example.com/wp-json/concierge/v1/mcp \
  --header "Authorization: Basic $(printf 'user:xxxx xxxx xxxx xxxx xxxx xxxx' | base64)"
```

**Local development (STDIO through WP-CLI)**

```sh
claude mcp add wordpress -- wp concierge serve --user=admin --path=/path/to/wordpress
```

## Tools in 0.1

| Module | Tools |
|---|---|
| Site | `site_info`, `site_health`, `search`, `fetch`, `activity_list`, `change_revert` |
| Content | `content_list`, `content_get`, `content_create`, `content_update`, `content_delete`, `content_restore`, `content_duplicate`, `content_revisions`, `content_revision_restore`, `content_bulk`, `content_meta_get`, `content_meta_update` |

Resources (`concierge://site/overview`, `concierge://content/{id}`) and prompts (write a post,
SEO audit, translate, editorial calendar, accessibility review) are included.

## WP-CLI

```sh
wp concierge tools                       # the catalog
wp concierge call content_list --user=admin --input='{"per_page":5}'
wp concierge serve --user=admin          # MCP over STDIO
wp concierge pause | resume              # the kill switch
```

## Roadmap

- **0.2** OAuth 2.1 authorization server: paste the URL in Claude.ai or ChatGPT, sign in, approve.
- **0.3** Media, taxonomies, comments, users, menus and templates, settings, plugins and themes
  with safe activation, block-level editing, maintenance.
- **0.4** Governance: admin app, policies, activity with one-click undo, site brief.
- **0.5** WooCommerce, SEO (Yoast, Rank Math), Elementor, ACF, Polylang and WPML.
- **0.6** Developer tools (files, database, debug log, WP-CLI), off by default.
- **1.0** Hardening, documentation, translations.

## Development

```sh
composer install
bin/test              # PHPUnit inside the workspace's dev Docker
vendor/bin/phpcs      # WordPress security rules
vendor/bin/phpstan analyse
bin/build-zip.sh      # dist/concierge-<version>.zip
```

## License

GPL-2.0-or-later.
