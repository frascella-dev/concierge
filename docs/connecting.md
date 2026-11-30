# Connecting an AI client

Concierge's address is shown in **Concierge → Connect** (and on your profile, under *AI
connections*). It looks like this:

```
https://example.com/wp-json/concierge/v1/mcp
```

The site must be reachable from the internet over **HTTPS** for Claude.ai and ChatGPT
(their servers make the calls). Claude Code, Cursor and VS Code run on your computer and can
reach a local site too.

## Claude (claude.ai, Claude Desktop, Claude mobile)

1. **Settings → Connectors → Add custom connector.**
2. Name it (e.g. your site's name) and paste the address.
3. **Connect**: a WordPress sign-in opens, then Concierge's consent screen. Choose what Claude
   may do and for how long, then **Allow**.

The connector then works in every Claude app on that account. Claude asks before running
tools that change things.

## ChatGPT

1. **Settings → Apps & Connectors → Advanced settings → Developer mode** (on).
2. **Create**: give it a name, paste the address as *MCP Server URL*, authentication **OAuth**.
3. Sign in to WordPress and approve on the consent screen.

Which ChatGPT plans can use tools that *write* depends on OpenAI; read-only use is more widely
available. ChatGPT asks for confirmation before write actions.

## Claude Code

```sh
claude mcp add --transport http wordpress https://example.com/wp-json/concierge/v1/mcp
```

Then run `/mcp` in Claude Code and choose **Authenticate**: your browser opens the same
sign-in and consent screen.

For a site on your own machine you can also skip HTTP and OAuth and talk to WP-CLI directly:

```sh
claude mcp add wordpress -- wp concierge serve --user=admin --path=/path/to/wordpress
```

## Cursor, VS Code and other MCP clients

Add the address as a remote (HTTP) MCP server; clients that support MCP authorization open
the sign-in by themselves. In `mcp.json`:

```json
{ "mcpServers": { "wordpress": { "url": "https://example.com/wp-json/concierge/v1/mcp" } } }
```

## Permissions

At sign-in you choose what the client may do. The presets:

| Preset | Permissions |
|---|---|
| Read only | `content:read` (and `woocommerce:read` with WooCommerce) |
| Writer | read and write content, upload media, moderate comments |
| Manager | Writer plus site settings, appearance and maintenance, the shop (without customer data) |
| Administrator | everything your account can do, except the developer tools |

Single permissions: `content:read`, `content:write`, `media:write`, `comments:moderate`,
`users:manage`, `site:manage`, `extensions:manage`, `woocommerce:read`, `woocommerce:write`,
`woocommerce:customers` (names, addresses, emails), `abilities:run` (other plugins'
abilities), `developer`. A client never gets more than your WordPress role allows, and the
site's rules (drafts only, protected content, enabled tools) apply on top.

## Clients without OAuth: personal tokens

On your profile, under **AI connections → New personal token**, pick a name, the permissions
and an expiry, and save. Copy the token (it is shown once) and configure the client to send:

```
Authorization: Bearer cnc_pat_…
```

Application Passwords (Basic authentication) also work; they carry your full role, with no
narrower permissions.

## Troubleshooting

- **"Unauthorized" although you signed in.** Some Apache/CGI setups drop the `Authorization`
  header. Add to `.htaccess`, above WordPress's rules:
  `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`
- **The client cannot discover how to sign in.** Concierge serves its discovery documents at
  `/.well-known/oauth-protected-resource/…` and `/.well-known/oauth-authorization-server`.
  If your host intercepts `/.well-known/`, clients still find them through the 401 response,
  which points to a copy under `/wp-json/`.
- **A security plugin or firewall blocks it.** The address is a REST API route: allow
  `/wp-json/concierge/v1/*`. Bot protection (Cloudflare and similar) must let Anthropic's and
  OpenAI's servers through. Anthropic calls from 160.79.104.0/21.
- **Caching.** Responses carry `Cache-Control: no-store`; page caches must not cache
  `/wp-json/concierge/`.
- **Paused.** An administrator can pause all AI access (kill switch); calls then say so.
