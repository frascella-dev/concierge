# Manual testing with real clients

The automated suites cover the protocol, OAuth (emulating claude.ai's and ChatGPT's exact
flows), every tool and the integrations. What they cannot do is sign in to your Claude and
ChatGPT accounts. This checklist is for that, before announcing a release.

## Setup

1. A site on HTTPS that the internet can reach: a staging site, or the dev Docker through a
   tunnel: `cloudflared tunnel --url http://localhost:8090` (then set the site's URL to the
   tunnel's for the session: `wp option update home …` and `siteurl`, and back afterwards).
2. Concierge active, **Concierge → Connect**: every check green (HTTPS, discovery documents,
   REST API, Authorization header, endpoint).
3. Copy the endpoint: `https://<site>/wp-json/concierge/v1/mcp`.

## Claude (claude.ai, Desktop, mobile)

- [ ] Settings → Connectors → Add custom connector → paste the endpoint → Connect.
- [ ] WordPress login appears (with 2FA if the site has it), then the consent screen with
      "Claude" marked verified and claude.ai as the return address.
- [ ] Choose **Writer**, 30 days → Allow. Claude shows the connector as connected, with tools.
- [ ] "What can you do on my site?" → Claude calls `site_info` and answers.
- [ ] "Write a draft post about … with a list and a quote" → a draft appears in WordPress,
      real blocks (open it in the editor: no Classic block).
- [ ] "Change the second paragraph of that post" → `blocks_edit`, only that block changed.
- [ ] Ask for something outside the Writer preset (e.g. "install a plugin") → refused with
      a clear message about permissions.
- [ ] **Activity**: the calls are listed with Claude as the client; **Undo** on the edit
      restores the paragraph.
- [ ] Turn on **Rules → Drafts only**, ask Claude to edit a published page → a proposal
      appears under **Activity**, with a diff; **Apply** updates the page.
- [ ] Pause AI access (top-right switch) → Claude's next call is refused; resume → works.
- [ ] **Connections** → Disconnect → Claude must reconnect (new consent).
- [ ] A slash command from the prompts (e.g. `/seo-audit`) shows up in Claude.

## ChatGPT

- [ ] Settings → Apps & Connectors → Advanced → Developer mode on → Create: endpoint as MCP
      Server URL, authentication OAuth.
- [ ] Login and consent show "ChatGPT", verified, chatgpt.com as return address.
- [ ] In a chat with the connector: "List my last 5 posts" (`content_list`), "Search my
      site for …" (`search`/`fetch`), "Create a draft …".
- [ ] ChatGPT asks to confirm the write action (its own confirmation, since the tool is not
      read-only).
- [ ] Deep research / company knowledge (if your plan has it) can use `search` and `fetch`.

## Claude Code

- [ ] `claude mcp add --transport http wordpress https://<site>/wp-json/concierge/v1/mcp`,
      then `/mcp` → Authenticate → browser consent shows "Claude Code" (local) → back in the
      terminal, connected.
- [ ] Or with an Application Password: `--header "Authorization: Basic <base64 user:pass>"`.

## Integrations (on a site that has them)

- [ ] WooCommerce: "Which products are low on stock?", "Set the price of X to 19.90", "Mark
      order #123 completed" (WooCommerce sends its email), with **Shop customers** permission
      off: no names or emails in the answers.
- [ ] Yoast SEO or Rank Math: "Audit the SEO of the home page", "Write a meta description
      for …" → visible in the plugin's box in the editor.
- [ ] Elementor: "Change the heading of the hero section on …" → the Elementor editor shows
      the change; Undo restores it.
- [ ] ACF: "Fill the custom fields of …" → values shown in the edit screen.
- [ ] Polylang/WPML: "Translate … into Italian" → linked translation, in the right language,
      categories translated.

## Developer module (on a development copy only)

- [ ] Module off by default; turn it on in **Tools**; connection needs the Developer
      permission at consent.
- [ ] `fs_read wp-config.php` is refused; `db_query` with an UPDATE is refused.
- [ ] Without `CONCIERGE_DEVELOPER`, writing a file is refused with the wp-config line to add.
- [ ] With it: an edit that breaks the theme's functions.php is rolled back automatically.

## Updates

- [ ] On a site with an older Concierge, **Dashboard → Updates** offers the latest GitHub
      release; updating keeps settings and connections.
