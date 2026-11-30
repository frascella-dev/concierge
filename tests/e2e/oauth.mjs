// The OAuth flow as Claude.ai, ChatGPT and Claude Code run it: discovery from a 401,
// registration, sign-in and consent, PKCE code exchange, MCP calls with the token,
// refresh rotation (with reuse detection), revocation.
import assert from 'node:assert/strict';
import { BASE, MCP, Browser, mcp, pkce, form, test, done } from './_lib.mjs';

const CLIENTS = {
    'claude.ai': 'https://claude.ai/api/mcp/auth_callback',
    chatgpt: 'https://chatgpt.com/connector_platform_oauth_redirect',
    'claude-code': 'http://localhost:53682/callback',
};

let meta, server;
const browser = new Browser();

async function register(name, redirect) {
    const res = await fetch(server.registration_endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ client_name: name, redirect_uris: [redirect], grant_types: ['authorization_code', 'refresh_token'], token_endpoint_auth_method: 'none' }),
    });
    assert.equal(res.status, 201);
    return res.json();
}

/** Runs authorize → consent → allow, returning the redirect URL the client receives. */
async function authorize(clientId, redirect, { scopes, resource = MCP, challenge, state = 'st4te', decision = 'allow', redirectAs } = {}) {
    const url = new URL(server.authorization_endpoint);
    Object.entries({ response_type: 'code', client_id: clientId, redirect_uri: redirectAs ?? redirect, code_challenge: challenge, code_challenge_method: 'S256', state, scope: 'content:read content:write', resource }).forEach(([k, v]) => v !== undefined && url.searchParams.set(k, v));
    const page = await browser.fetch(url);
    if (page.status === 302) return new URL(page.headers.get('location'));
    const html = await page.text();
    if (page.status !== 200) return { status: page.status, html };
    const nonce = html.match(/name="_concierge_nonce" value="([^"]+)"/)?.[1];
    assert.ok(nonce, 'consent page has a nonce');
    const action = html.match(/<form class="card" method="post" action="([^"]+)"/)[1].replaceAll('&#038;', '&').replaceAll('&amp;', '&');
    const body = new URLSearchParams({ _concierge_nonce: nonce, decision, lifetime: '30d' });
    for (const s of scopes ?? ['content:read', 'content:write']) body.append('scopes[]', s);
    const res = await browser.fetch(action, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body });
    assert.equal(res.status, 302, 'consent redirects');
    return new URL(res.headers.get('location'));
}

async function exchange(clientId, code, verifier, redirect) {
    return form(server.token_endpoint, { grant_type: 'authorization_code', code, code_verifier: verifier, client_id: clientId, redirect_uri: redirect, resource: MCP });
}

console.log('OAuth');

await test('a 401 points to the protected resource metadata', async () => {
    const res = await mcp({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'e2e', version: '1' } } });
    assert.equal(res.status, 401);
    const challenge = res.headers.get('www-authenticate');
    const url = challenge.match(/resource_metadata="([^"]+)"/)[1];
    meta = await (await fetch(url)).json();
    assert.equal(meta.resource, MCP);
    assert.equal(meta.authorization_servers.length, 1);
});

await test('authorization server metadata at the well-known path', async () => {
    const issuer = meta.authorization_servers[0];
    const res = await fetch(`${issuer}/.well-known/oauth-authorization-server`);
    assert.equal(res.status, 200);
    server = await res.json();
    assert.equal(server.issuer, issuer);
    assert.deepEqual(server.code_challenge_methods_supported, ['S256']);
    assert.ok(server.token_endpoint_auth_methods_supported.includes('none'));
    assert.equal(server.client_id_metadata_document_supported, true);
    assert.equal(server.authorization_response_iss_parameter_supported, true);
    const prm = await fetch(`${BASE}/.well-known/oauth-protected-resource/wp-json/concierge/v1/mcp`);
    assert.equal(prm.status, 200);
    const oidc = await fetch(`${issuer}/.well-known/openid-configuration`);
    assert.equal(oidc.status, 200);
});

await browser.login();

for (const [name, redirect] of Object.entries(CLIENTS)) {
    await test(`${name}: register, consent, exchange, call, refresh`, async () => {
        const client = await register(`E2E ${name}`, redirect);
        const { verifier, challenge } = pkce();
        const back = await authorize(client.client_id, redirect, { challenge });
        assert.equal(`${back.origin}${back.pathname}`, redirect.replace(/:\d+\//, (m) => m), 'back to the registered address');
        assert.equal(back.searchParams.get('state'), 'st4te');
        assert.equal(back.searchParams.get('iss'), server.issuer);
        const code = back.searchParams.get('code');
        assert.ok(code?.startsWith('cnc_code_'));

        const tokens = await exchange(client.client_id, code, verifier, redirect);
        assert.equal(tokens.status, 200, JSON.stringify(tokens.json));
        assert.equal(tokens.json.token_type, 'Bearer');
        assert.equal(tokens.json.scope, 'content:read content:write');
        assert.equal(tokens.headers.get('cache-control'), 'no-store');

        const init = await mcp({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name, version: '1' } } }, { token: tokens.json.access_token });
        assert.equal(init.status, 200);
        const list = await mcp({ jsonrpc: '2.0', id: 2, method: 'tools/list' }, { token: tokens.json.access_token, headers: { 'MCP-Protocol-Version': '2025-11-25' } });
        const names = list.json.result.tools.map((t) => t.name);
        assert.ok(names.includes('content_create'));
        assert.ok(!names.includes('site_health'), 'scopes narrow the tools');

        const refreshed = await form(server.token_endpoint, { grant_type: 'refresh_token', refresh_token: tokens.json.refresh_token, client_id: client.client_id });
        assert.equal(refreshed.status, 200);
        assert.notEqual(refreshed.json.refresh_token, tokens.json.refresh_token);
        const again = await mcp({ jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'site_info', arguments: { sections: ['you'] } } }, { token: refreshed.json.access_token, headers: { 'MCP-Protocol-Version': '2025-11-25' } });
        assert.equal(again.json.result.isError, false);
        assert.equal(again.json.result.structuredContent.you.connection.client, `E2E ${name}`);
    });
}

await test('PKCE, code reuse and resource are enforced', async () => {
    const redirect = CLIENTS['claude.ai'];
    const client = await register('E2E strict', redirect);
    const { verifier, challenge } = pkce();
    const code = (await authorize(client.client_id, redirect, { challenge })).searchParams.get('code');
    const wrong = await exchange(client.client_id, code, pkce().verifier, redirect);
    assert.equal(wrong.json.error, 'invalid_grant');
    const ok = await exchange(client.client_id, code, verifier, redirect);
    assert.equal(ok.status, 200);
    const reuse = await exchange(client.client_id, code, verifier, redirect);
    assert.equal(reuse.json.error, 'invalid_grant');
    // The reused code ends the connection it produced.
    const call = await mcp({ jsonrpc: '2.0', id: 1, method: 'tools/list' }, { token: ok.json.access_token });
    assert.equal(call.status, 401);

    const back = await authorize(client.client_id, redirect, { challenge, resource: 'https://evil.example/mcp' });
    assert.equal(back.searchParams.get('error'), 'invalid_target');
});

await test('unknown redirect URIs are never followed', async () => {
    const client = await register('E2E redirect', CLIENTS['claude.ai']);
    const res = await authorize(client.client_id, CLIENTS['claude.ai'], { challenge: pkce().challenge, redirectAs: 'https://evil.example/callback' });
    assert.equal(res.status, 400);
    assert.match(res.html, /not one it registered/);
});

await test('declining sends access_denied back', async () => {
    const client = await register('E2E decline', CLIENTS.chatgpt);
    const back = await authorize(client.client_id, CLIENTS.chatgpt, { challenge: pkce().challenge, decision: 'deny' });
    assert.equal(back.searchParams.get('error'), 'access_denied');
    assert.equal(back.searchParams.get('iss'), server.issuer);
});

await test('refresh reuse: a quick retry is forgiven, a late one ends the connection', async () => {
    const redirect = CLIENTS['claude-code'];
    const client = await register('E2E rotation', redirect);
    const { verifier, challenge } = pkce();
    const code = (await authorize(client.client_id, redirect, { challenge })).searchParams.get('code');
    const first = (await exchange(client.client_id, code, verifier, redirect)).json;
    const second = (await form(server.token_endpoint, { grant_type: 'refresh_token', refresh_token: first.refresh_token, client_id: client.client_id })).json;
    // The response was "lost": the client retries with the same refresh token.
    const retry = await form(server.token_endpoint, { grant_type: 'refresh_token', refresh_token: first.refresh_token, client_id: client.client_id });
    assert.equal(retry.status, 200);
    // What the lost response held no longer works.
    const stale = await mcp({ jsonrpc: '2.0', id: 1, method: 'tools/list' }, { token: second.access_token });
    assert.equal(stale.status, 401);
    const fresh = await mcp({ jsonrpc: '2.0', id: 1, method: 'tools/list' }, { token: retry.json.access_token, headers: { 'MCP-Protocol-Version': '2025-11-25' } });
    assert.equal(fresh.status, 200);
});

await test('revoking the refresh token disconnects', async () => {
    const redirect = CLIENTS.chatgpt;
    const client = await register('E2E revoke', redirect);
    const { verifier, challenge } = pkce();
    const code = (await authorize(client.client_id, redirect, { challenge })).searchParams.get('code');
    const tokens = (await exchange(client.client_id, code, verifier, redirect)).json;
    const revoked = await form(server.revocation_endpoint, { token: tokens.refresh_token, client_id: client.client_id });
    assert.equal(revoked.status, 200);
    const call = await mcp({ jsonrpc: '2.0', id: 1, method: 'tools/list' }, { token: tokens.access_token });
    assert.equal(call.status, 401);
    assert.match(call.headers.get('www-authenticate'), /error="invalid_token"/);
});

await test('registration refuses dangerous redirect URIs', async () => {
    for (const bad of ['javascript:alert(1)', 'http://evil.example/cb', 'https://x.example/#frag']) {
        const res = await fetch(server.registration_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ client_name: 'bad', redirect_uris: [bad] }) });
        assert.equal(res.status, 400, bad);
    }
});

done('OAuth');
