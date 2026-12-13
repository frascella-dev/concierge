# Changelog

## 1.2.3 — 2026-12-14

- **Every field drawn by Banco** (Banco 0.3.0): the selects in Rules, Settings and Tools open
  Banco's list, with the keys of a select; the limits have − and +.
- **Dialogs** are Banco's: their content looks as on the page.
- **Empty lists**: the button under «Nothing yet» has its space and sits centred.

## 1.2.2 — 2026-12-06

- **Checkboxes**: the tick sits in the middle of the box again, and the row checkboxes of the
  tables look like the others: 18px, in the plugin's colour when ticked (Banco 0.2.2).

## 1.2.1 — 2026-12-06

- **Phones**: the admin pages no longer get wider than the screen: tables scroll inside their
  card, and settings sections wrap instead of scrolling sideways (Banco 0.2.1).

## 1.2.0 — 2026-12-06

- **Banco**: the admin pages are drawn by Banco, the UI kit the frascella.dev plugins share
  (`@frascella-dev/banco-wp-ui-kit` 0.2.0), instead of a copy of it kept in the plugin. The same
  pages, with the kit's fixes: WordPress's menu stays in place on long pages, fields with a
  clearer border, the main button in Concierge's colour, help text aligned under switches.
- Nothing changes in the settings, the data or what visitors see.

## 1.1.0 — 2026-11-30

- **The dashboard looks like the other frascella.dev plugins** (Chiaro, Agenda, Postino): one
  WordPress menu item per section, the same header with the icon, the site and the tabs,
  rounded cards, big numbers, the same tables, filters, badges and fields, in the icon's wine red.
- **Overview**, a new first page: AI access on or paused, connections, calls and changes in the
  last seven days, the latest calls, the address to paste and whether the site is ready.
  **Pause AI access** sits there; while paused, every page says so and offers to resume.
- **Rules** and **Settings** have sections on the side and one Save button, and ask before you
  leave with unsaved changes. The site brief moved into Rules.
- Disconnecting and undoing over later changes ask in a dialog, not a browser prompt. Changes
  an AI proposed are counted next to **Activity** in the menu.
- Content tools no longer list navigation menu items and Elementor's floating buttons as
  content types (the menu tools edit menus).
- Post and media dates are always in the site's time zone with their offset: a draft's date
  had none, and its modified date was in UTC.
- The Italian translation covers the new screens; the `.po` header named its language again.

## 1.0.1 — 2026-11-30

- **The icon**: a service bell that has just rung, in a wine red, drawn like Agenda's, Chiaro's,
  Postino's and Voci's (the family's tile, a 512 grid, a drawing per size). It is the admin menu
  glyph, the 44 px mark in the dashboard header, and the icon on the Updates and Plugins screens
  (served by the site, not by GitHub). The case study is in `docs/icon.md`.
- **Banners** for the README, light and dark.

## 1.0.0 — 2026-11-30

The first stable release: everything from the 0.x series, reviewed for security, translated,
documented, and updating itself from GitHub.

- **Updates from GitHub Releases** through WordPress's own update screens (stable releases
  only, cached 12 hours, no site data sent), with the "View details" window.
- **Italian translation** of every screen (admin app, consent, profile, Site Health).
  `bin/make-i18n.sh` regenerates the files. Tool descriptions stay in English for the AI.
- **Documentation**: the tool reference (132 tools) is generated and checked by a test
  (`bin/docs`), a permissions section in docs/connecting.md, a checklist for testing with
  real Claude and ChatGPT accounts (docs/manual-testing.md), SECURITY.md.
- **CI** runs the end-to-end HTTP and OAuth tests against a real WordPress, and the
  integration tests against the real plugins.

Security review fixes:

- Redirect URIs are parsed strictly: forms that PHP and browsers read differently
  (backslashes, credentials, whitespace) are refused at registration, authorization and
  redirect, so a client cannot pose as Claude or ChatGPT. Only https addresses of known
  vendors are marked verified; custom schemes never are.
- WP-CLI runs only allowlisted commands (diagnostics, lists, housekeeping); global
  parameters and aliases before the command are refused.
- The kill switch now stops every MCP request except the handshake, and token issuance.
- Undo (`change_revert`) requires the permission for what it undoes, lets AI connections
  undo only their person's changes (administrators: anyone's), and respects protected
  content and drafts-only mode.
- Drafts-only and protected content apply to every tool that changes content: custom
  fields, revision restore, bulk actions, restore from trash, featured images, media,
  SEO fields, languages. Comment replies wait for approval in drafts-only mode.
- Database queries refuse credential columns, encoding functions and lookups of secret
  names, and mask secret values whatever the column is called; system schemas are refused
  even when quoted.
- New unknown clients (metadata fetch or registration) are limited per address and per day.
- A replaced refresh token coming back ends the connection; redirect_uri is required at the
  token endpoint when the client has several.
- Unexpected errors reach the client as a plain message (details in the activity log);
  CSV exports neutralise spreadsheet formulas; order search without the customers
  permission matches order numbers only; raw option locks are case-insensitive; more
  secret file names are hidden, and symlinks to them too.
- The consent screen leaves sensitive permissions unticked by default.

## 0.6.0 — 2026-11-30

Developer tools, as a separate module: off by default, administrators only, the `developer`
permission, and the most powerful parts behind switches in wp-config.php.

- **Files**: `fs_list`, `fs_read` (line ranges), `fs_search` (text or regex, like grep) over
  the install; secrets (wp-config.php, .env, keys, dumps, backups, logs, version control) are
  never listed or read, and symlinks cannot escape the install. With `CONCIERGE_DEVELOPER`:
  `fs_write` and `fs_edit` (exact find/replace, all or nothing) in plugins, themes and
  mu-plugins, never Concierge itself — PHP syntax checked before saving, the site checked
  after saving when the file is live, automatic rollback when it breaks, undo from the log.
- **Database**: `db_schema`, and `db_query` for one SELECT/SHOW/DESCRIBE/EXPLAIN/WITH…SELECT,
  without comments, on its own connection inside a READ ONLY transaction that is rolled back,
  with a time limit and at most 500 rows; password hashes, keys, tokens and secret options
  masked.
- **Debug log**: the last entries, grouped with their stack traces, filtered by level or
  text, secrets masked; whether logging is on.
- **Options**: `options_raw_get` (secrets masked); with `CONCIERGE_DEVELOPER`,
  `options_raw_update` (undoable; never site address, admin email, registration, default
  role, roles, active plugins and theme, or Concierge's settings).
- **WP-CLI**: `wpcli_run` with `CONCIERGE_DEVELOPER`, without a shell, as the connected user,
  60-second limit; commands that run code, reach the database directly, change wp-config,
  credentials or Concierge are refused.
- **PHP**: `php_eval` with `CONCIERGE_DEVELOPER` and `CONCIERGE_ALLOW_PHP_EVAL`, output,
  return value and errors captured.
- Every tool's input properties now declare a type (checked by a test).

## 0.5.0 — 2026-11-30

Integrations: tools for the plugins a site runs on, loaded only when they are active.

- **WooCommerce** (HPOS and posts storage): shop overview; products list, details, create,
  update (Markdown descriptions, categories and tags by name, images by URL, global or local
  attributes), trash; variations list and save in one call, with generate-all-combinations;
  stock updates by id or SKU, set or adjust; orders list and details, status changes and
  notes; refunds by amount or line items (gateway refund optional); customers; coupons;
  sales reports (gross/net, per day, best sellers, coupons, low and out of stock). Names,
  addresses and emails appear only with the `woocommerce:customers` permission. Product,
  variation, coupon and order-status changes can be undone.
- **SEO** with Yoast SEO or Rank Math behind one set of tools: `seo_get` and `seo_update`
  (title, description, keywords, canonical, noindex/nofollow, Open Graph and Twitter fields,
  cornerstone, primary category) for posts and terms, with the effective title search engines
  see and length warnings; `seo_audit`, built in, for one page or the recent ones (keyword
  placement, headings, alt text, links, duplicates, noindex); `sitemap_info`; redirects
  through Rank Math or the Redirection plugin. `content_get` takes `include: ["seo"]`.
- **Elementor**: `elementor_get` (the page as an element tree, or one element in full),
  `elementor_edit` (update, insert, remove, move, duplicate in one save, with layout rules
  checked; a plain page can be converted), `elementor_widget_schema`, templates list and
  apply, global colors and fonts. One `elementor_edit` replaces the separate insert/update/
  remove tools of the plan, so several changes are one revision. Elementor 4 atomic elements
  are supported. Undo restores the layout and its CSS; drafts-only proposals carry it.
- **ACF**: field groups with each field's expected value format, values of posts, terms,
  users and options pages, and writes validated as ACF validates its forms (nothing saved if
  one value fails). `content_get` takes `include: ["acf"]`. Undoable.
- **Languages** with Polylang or WPML: languages, translations of posts and terms, setting a
  language, creating a linked translation (terms swapped for their translations, parent and
  featured image matched, the AI's translated title and content), translating terms.
- Undo learned new kinds of objects (`Handlers::extend`), and a generic one for metadata.
- `bin/test-integrations` and a CI job run the integration tests against the real plugins.

## 0.4.0 — 2026-11-30

Rules, review and undo, from an admin screen.

- **Admin app** (Concierge in the menu): Connect, Connections, Tools, Rules, Activity, Site
  brief and Settings, built with WordPress components.
- **Connect** shows the endpoint, how to add it to Claude, ChatGPT, Claude Code and other
  clients, and checks the site the way a client would (HTTPS, discovery documents, REST
  API, Authorization header, the endpoint, caches). The same checks run in Site Health.
- **Tools**: modules and single tools on or off, exposure mode, and a runner that calls any
  tool as you, through the same rules and log.
- **Rules**: drafts only, ask before destructive actions, protected content picker, post
  types, roles, rate and bulk limits, IP allowlist with Anthropic's ranges one click away,
  extra origins, CIMD/DCR, well-known clients only, token lifetimes.
- **Activity**: filters, arguments and changes per call, undo per change or per call (with
  a warning when the object changed since), CSV export. Proposals made in drafts-only mode
  are listed with a diff and can be applied or discarded.
- **Site brief** with a preview of the instructions clients receive.
- Numeric settings are kept within sensible ranges (token lifetimes, limits, retention).

## 0.3.0 — 2026-11-30

The whole site, not just posts.

- **Blocks**: `blocks_get` reads a page as an outline with paths; `blocks_edit` inserts,
  replaces, removes, moves, re-attributes or find-and-replaces single blocks in one save
  (heading level, list type and alignment keep the HTML in step). Block types and patterns.
- **Media**: list (also images without alt text), details with where a file is used, upload
  from a URL (fetched safely, size-limited, type-checked) or base64, alt text and captions,
  image crop/resize/rotate/flip as a new copy or in place, delete.
- **Categories and tags**, **comments** (visitor text marked untrusted; reply, moderate in
  bulk), **users** (passwords never handled; roles limited to what the caller may give).
- **Appearance**: classic menus as trees, block navigation, templates and template parts,
  global styles, widgets, Additional CSS, theme options.
- **Settings** from an allowlist (site address, admin email, open registration and default
  role are never changed), permalinks.
- **Plugins and themes**: install from WordPress.org, activate with a health check and
  automatic rollback, deactivate, update with a health check, delete. Concierge never
  removes itself; sites that forbid file changes are respected.
- **Maintenance**: clear the object cache and the page caches of common caching plugins,
  cron list and run, rewrite flush, expired transients, a maintenance page (503 for
  visitors only).
- Undo extended to media details, menus, templates, global styles, CSS, theme options,
  settings, plugin activation and theme switches.
- `wp concierge docs` generates the tool reference (docs/tools.md).
- Fixed: change records stored text keys (option names, plugin files) as 0.
- A module that fails to load no longer takes the others down.
- Action Scheduler is no longer bundled.

## 0.2.0 — 2026-11-30

Connect with a URL and a click.

- OAuth 2.1 authorization server built in: authorization code with PKCE (S256), refresh
  tokens that rotate (a quick retry is forgiven, a late reuse ends the connection), token
  revocation (RFC 7009), resource-bound tokens (RFC 8707), `iss` in the response (RFC 9207).
- Clients register themselves with Client ID Metadata Documents (fetched safely: https,
  public hosts, no redirects, 10 KB, 5 s) or Dynamic Client Registration (RFC 7591);
  redirect URIs match exactly, loopback ones on any port.
- Consent screen: who connects (verified for Claude, ChatGPT and apps on this computer),
  where it sends you back, permissions narrowed to what your role can do, connection
  lifetime. Cannot be framed; light and dark.
- Connections reuse themselves when you reconnect; scopes live on the connection.
- "AI connections" on the profile: see, disconnect, create personal tokens (shown once).
- WP-CLI: `connections`, `revoke`, `token`.
- Tokens are stored as HMACs keyed with the site's salts.
- Option to accept verified clients only.

## 0.1.0 — 2026-11-30

Foundations.

- MCP server over Streamable HTTP at `/wp-json/concierge/v1/mcp`: 2026-07-28 (stateless,
  `server/discover`, per-request `_meta`, routing headers, `resultType`, cache hints, MRTR
  confirmation of destructive tools) and 2025-11-25, 2025-06-18, 2025-03-26 (with batches),
  2024-11-05 on the same endpoint. No sessions.
- MCP over STDIO: `wp concierge serve`.
- Tools as WordPress Abilities (`concierge/*`), with schemas and hints; direct, gateway and
  hybrid exposure.
- Site and content tools; Markdown ↔ blocks conversion that keeps rich blocks intact.
- Policy: roles allowed to connect, scopes, per-object capabilities, protected content,
  allowed post types, draft-only mode with proposals, bulk and rate limits, kill switch.
- Audit log of every call; change sets with revert.
- Authentication with Application Passwords. OAuth discovery documents (RFC 9728, RFC 8414).
- Resources and prompts.
