# Concierge

**The MCP server for WordPress.** Connect Claude and ChatGPT to your site: they read and
write content as a WordPress user, within the rules you set, and every change is logged and
can be undone.

> Status: **0.3**. OAuth sign-in for Claude and ChatGPT and about 80 tools over the whole site
> (content, blocks, media, menus, templates, settings, plugins and themes) work today, with the
> audit log and undo. See the [roadmap](#roadmap).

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

## Connect

Paste your site's MCP address in the client and sign in:

```
https://example.com/wp-json/concierge/v1/mcp
```

- **Claude** (claude.ai, Desktop, mobile): Settings → Connectors → Add custom connector.
- **ChatGPT**: Settings → Apps & Connectors → Advanced → Developer mode → Create.
- **Claude Code**: `claude mcp add --transport http wordpress <address>`, then `/mcp` → Authenticate.
- **Cursor, VS Code**: add it as a remote MCP server.

A WordPress sign-in and Concierge's consent screen follow: choose what the app may do and for
how long. Clients without OAuth use a personal token (your profile → AI connections) or an
Application Password. Details and troubleshooting: [docs/connecting.md](docs/connecting.md).

## Tools

| Module | What the AI can do |
|---|---|
| Site | overview (`site_info`), health, search and fetch, activity log, undo (`change_revert`) |
| Content | list, read (Markdown), create, update (patch, append), trash/restore, duplicate, revisions, bulk edits, custom fields |
| Blocks | outline with paths, edit single blocks, block types, patterns |
| Media | list, details and usage, upload from URL or base64, alt text, crop/resize/rotate, delete |
| Categories and tags | list taxonomies and terms, create, rename, delete |
| Comments | list (pending first), reply, moderate in bulk, delete |
| Users | list, details, create (invite, never a password), update, delete with reassignment |
| Appearance | menus, block navigation, templates, global styles, widgets, CSS, theme options |
| Settings | general, reading, discussion, media settings; permalinks |
| Plugins and themes | list, install, activate with health check and rollback, update, delete |
| Maintenance | caches, cron, rewrite rules, transients, maintenance page |

The full reference, with every argument, is in [docs/tools.md](docs/tools.md). Resources
(`concierge://site/overview`, `concierge://content/{id}`) and prompts (write a post, SEO audit,
translate, editorial calendar, accessibility review) are included.

## WP-CLI

```sh
wp concierge tools                       # the catalog
wp concierge call content_list --user=admin --input='{"per_page":5}'
wp concierge serve --user=admin          # MCP over STDIO
wp concierge pause | resume              # the kill switch
```

## Roadmap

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
