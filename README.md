<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/banner-dark.png">
  <img alt="Concierge — the MCP server for WordPress" src=".github/assets/banner-light.png">
</picture>

<p align="center">
  <a href="https://github.com/frascella-dev/concierge/releases"><img alt="Release 1.2.1" src="https://img.shields.io/badge/release-1.2.1-a5164f"></a>
  <img alt="WordPress 6.9+" src="https://img.shields.io/badge/WordPress-6.9%2B-a5164f">
  <img alt="PHP 8.1+" src="https://img.shields.io/badge/PHP-8.1%2B-a5164f">
  <img alt="License GPL-2.0-or-later" src="https://img.shields.io/badge/license-GPL--2.0--or--later-a5164f">
</p>

# Concierge

**The MCP server for WordPress.** Connect Claude and ChatGPT to your site: they read and
write content as a WordPress user, within the rules you set, and every change is logged and
can be undone.

> Status: **1.0**, stable. Free, GPL, updates from GitHub Releases.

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

Integrations load only when their plugin is active:

| Integration | What the AI can do |
|---|---|
| WooCommerce | shop overview, products and variations (create, edit, generate), stock by id or SKU, orders and status, refunds, customers (with the `woocommerce:customers` permission only), coupons, sales reports |
| SEO (Yoast SEO, Rank Math) | titles, descriptions, keywords, canonical, robots and social fields for posts and terms; a built-in SEO audit; sitemaps; redirects (Rank Math or Redirection) |
| Elementor | the page as an element tree, edit/insert/move/duplicate/remove elements in one save, widget controls, templates, global colors and fonts |
| ACF | field groups with the expected value formats, values of posts, terms, users and options pages, validated writes |
| Languages (Polylang, WPML) | languages, translations of posts and terms, linked translations with translated categories, parent and image |

The full reference, with every argument, is in [docs/tools.md](docs/tools.md). Resources
(`concierge://site/overview`, `concierge://content/{id}`) and prompts (write a post, SEO audit,
translate, editorial calendar, accessibility review) are included.

### Developer tools

Off by default, for administrators only, and never given to a connection without the
`developer` permission:

- **Read** (once the module is on): list, read and search files of the install; the debug
  log; database tables and read-only queries (one SELECT/SHOW/DESCRIBE/EXPLAIN, on a separate
  connection in a read-only transaction, row and time limits, secrets masked); raw options.
  Secrets are never read: `wp-config.php`, `.env`, keys, dumps, backups, logs, `.git`.
- **Write** (also needs `define( 'CONCIERGE_DEVELOPER', true );` in `wp-config.php`): write
  and edit files of plugins, themes and mu-plugins — syntax-checked, health-checked with
  automatic rollback, undoable; change raw options (never site address, roles, active
  plugins or Concierge's own settings); run WP-CLI commands (no shell, no `eval`, `db`,
  `config`, credentials or Concierge).
- **Run PHP** (also needs `define( 'CONCIERGE_ALLOW_PHP_EVAL', true );`): for development
  copies only.

## Admin

**Concierge** in the WordPress menu, one page per section with the same header, cards and
tabs as the other frascella.dev plugins (Chiaro, Agenda, Postino):

- **Overview**: whether AI access is on, connections, the last seven days of calls and
  changes, the latest calls, the address to paste and whether the site is ready.
- **Connect**: the address to paste, step-by-step for each client, and checks that the site
  can be reached (HTTPS, `/.well-known`, the Authorization header, firewalls, caches).
- **Connections**: every client connected, by whom, with which permissions; disconnect one or all.
- **Tools**: switch modules and single tools on or off, choose how they are offered, try any tool.
- **Activity**: every call, its arguments and changes, with undo per change or per call, CSV
  export, and the proposals waiting for review (diff, apply, discard).
- **Rules**: the site brief (what clients are told, with a preview of what they receive),
  drafts only, protected content, allowed post types, roles, rate and bulk limits, IP
  allowlist, sign-in options, token lifetimes. One Save, like Settings.
- **Settings**: log retention, recorded arguments, abilities, data on uninstall, the
  `wp-config.php` switches.

**Pause AI access** on the Overview stops every call at once; while paused, every page says
so and offers to resume. Each person also finds their own connections, and personal tokens
for scripts, on their profile page.

## WP-CLI

```sh
wp concierge tools                       # the catalog
wp concierge call content_list --user=admin --input='{"per_page":5}'
wp concierge serve --user=admin          # MCP over STDIO
wp concierge pause | resume              # the kill switch
```

## Security

- **Sign-in** is OAuth 2.1 with PKCE (S256 only), exact redirect URIs, single-use codes, short
  access tokens, rotating refresh tokens (a reused one revokes the connection), tokens bound
  to this endpoint (RFC 8707) and stored only as keyed hashes. Login is WordPress's own (2FA
  and security plugins apply); the consent screen cannot be framed.
- **Permissions** are the intersection of the connection's scopes, the person's WordPress
  capabilities and the site's rules; per-object checks run on every call.
- **Data**: secrets (passwords, keys, tokens, salts, application passwords) are never
  returned or logged; visitor-written text (comments, form entries) is marked untrusted;
  customer data needs its own permission.
- **Network**: one outgoing call to a third party, GitHub, for updates (no site data sent).
  Client metadata documents and media URLs are fetched with WordPress's SSRF-safe HTTP API.
- **Developer tools** are off by default and their dangerous parts need constants in
  wp-config.php that no one can set from the admin.

Report vulnerabilities privately through
[GitHub security advisories](https://github.com/frascella-dev/concierge/security/advisories/new).

## Translations

Concierge's screens are in English and Italian. Tool names and descriptions stay in English:
they are read by the AI, not by people. `bin/make-i18n.sh` regenerates `languages/`.

## Roadmap

- MCP Apps: post previews, media grid and diff approval inside Claude and ChatGPT.
- Long-running tasks (MCP Tasks) for big bulk operations.
- Multisite network tools.
- More integrations: Gravity Forms, Contact Form 7, WPForms, The Events Calendar, LearnDash.

## Design

The icon and the banners come from [`design/concierge-icon.sketch`](design/concierge-icon.sketch),
drawn from the measures in [`design/mark.mjs`](design/mark.mjs) (`node design/build.mjs`
regenerates every file); the icon's case study is in [`docs/icon.md`](docs/icon.md).

<p align="center"><img alt="Icon construction" src="docs/case-study/04-construction.png" width="420"></p>

## Development

```sh
composer install
bin/test              # PHPUnit inside the workspace's dev Docker
bin/test-integrations # the integration tests, with WooCommerce, Elementor, SEO, ACF, Polylang
vendor/bin/phpcs      # WordPress security rules
vendor/bin/phpstan analyse
npm run test:e2e      # HTTP and OAuth flows against the dev site (WP_APP_PASSWORD=user:pass)
bin/docs              # regenerate docs/tools.md with every integration loaded
bin/make-i18n.sh      # regenerate the translation files
bin/build-zip.sh      # dist/concierge-<version>.zip
bin/release.sh        # checks, zip, tag, GitHub release
```

## License

GPL-2.0-or-later.
