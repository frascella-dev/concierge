# Changelog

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
