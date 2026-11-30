// The MCP endpoint over HTTP: methods, Origin, errors, Application Passwords.
import assert from 'node:assert/strict';
import { MCP, mcp, test, done } from './_lib.mjs';

const BASIC = process.env.WP_APP_PASSWORD; // "user:xxxx xxxx …"
console.log('MCP over HTTP');

await test('GET and DELETE are not allowed', async () => {
    for (const method of ['GET', 'DELETE']) {
        const res = await fetch(MCP, { method });
        assert.equal(res.status, 405);
    }
});

await test('a foreign browser Origin is refused', async () => {
    const res = await mcp({ jsonrpc: '2.0', id: 1, method: 'tools/list' }, { headers: { Origin: 'https://evil.example' } });
    assert.equal(res.status, 403);
});

await test('CORS preflight allows the MCP headers', async () => {
    const res = await fetch(MCP, { method: 'OPTIONS', headers: { Origin: 'http://localhost:6274', 'Access-Control-Request-Method': 'POST', 'Access-Control-Request-Headers': 'authorization, mcp-protocol-version' } });
    assert.ok(res.status < 300);
    assert.match(res.headers.get('access-control-allow-headers') ?? '', /MCP-Protocol-Version/i);
});

if (BASIC) {
    await test('Application Password: full session', async () => {
        const init = await mcp({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'e2e', version: '1' } } }, { basic: BASIC });
        assert.equal(init.status, 200);
        assert.equal(init.json.result.protocolVersion, '2025-06-18');
        const parse = await mcp('{nope', { basic: BASIC });
        assert.equal(parse.status, 400);
        assert.equal(parse.json.error.code, -32700);
        const modern = await mcp({ jsonrpc: '2.0', id: 2, method: 'tools/call', params: { name: 'site_info', arguments: { sections: ['site'] }, _meta: { 'io.modelcontextprotocol/protocolVersion': '2026-07-28', 'io.modelcontextprotocol/clientCapabilities': {} } } }, { basic: BASIC, headers: { 'MCP-Protocol-Version': '2026-07-28', 'Mcp-Method': 'tools/call', 'Mcp-Name': 'site_info' } });
        assert.equal(modern.status, 200);
        assert.equal(modern.json.result.resultType, 'complete');
        assert.ok(modern.json.result.structuredContent.site.name);
    });
    await test('a wrong Application Password is a 401', async () => {
        const res = await mcp({ jsonrpc: '2.0', id: 1, method: 'tools/list' }, { basic: BASIC.split(':')[0] + ':wrong' });
        assert.equal(res.status, 401);
    });
} else {
    console.log('  (set WP_APP_PASSWORD="user:password" to test Application Passwords)');
}

done('MCP over HTTP');
