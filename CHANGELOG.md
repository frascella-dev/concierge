# Changelog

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
