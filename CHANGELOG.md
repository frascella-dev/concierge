# Changelog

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
