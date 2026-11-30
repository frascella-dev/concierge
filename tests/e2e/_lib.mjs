// Shared helpers for the HTTP end-to-end tests: they run against the workspace's dev
// WordPress (http://localhost:8090, admin/admin) with plain fetch, no browser.
import { createHash, randomBytes } from 'node:crypto';
import assert from 'node:assert/strict';

export const BASE = process.env.WP_BASE || 'http://localhost:8090';
export const MCP = `${BASE}/wp-json/concierge/v1/mcp`;
export const USER = process.env.WP_USER || 'admin';
export const PASS = process.env.WP_PASS || 'admin';

let passed = 0;
export async function test(name, fn) {
    try {
        await fn();
        passed++;
        console.log(`  ✓ ${name}`);
    } catch (e) {
        console.error(`  ✗ ${name}\n    ${e.stack || e}`);
        process.exitCode = 1;
    }
}
export function done(suite) {
    console.log(`${suite}: ${passed} passed${process.exitCode ? ', some FAILED' : ''}`);
}

export const b64url = (buf) => Buffer.from(buf).toString('base64url');
export function pkce() {
    const verifier = b64url(randomBytes(32));
    const challenge = b64url(createHash('sha256').update(verifier).digest());
    return { verifier, challenge };
}

/** A tiny cookie jar for one signed-in browser. */
export class Browser {
    constructor() { this.cookies = new Map(); }
    header() { return [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; '); }
    store(res) {
        for (const c of res.headers.getSetCookie?.() ?? []) {
            const [pair] = c.split(';');
            const i = pair.indexOf('=');
            const name = pair.slice(0, i).trim();
            const value = pair.slice(i + 1).trim();
            if (value === 'deleted' || /expires=Thu, 01 Jan 1970/i.test(c)) this.cookies.delete(name); else this.cookies.set(name, value);
        }
    }
    async fetch(url, opts = {}) {
        const res = await fetch(url, { ...opts, redirect: 'manual', headers: { ...(opts.headers || {}), Cookie: this.header() } });
        this.store(res);
        return res;
    }
    async login(user = USER, pass = PASS) {
        await this.fetch(`${BASE}/wp-login.php`);
        const res = await this.fetch(`${BASE}/wp-login.php`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ log: user, pwd: pass, rememberme: 'forever', 'wp-submit': 'Log In', testcookie: '1' }),
        });
        assert.equal(res.status, 302, 'login redirects');
        assert.ok([...this.cookies.keys()].some((k) => k.startsWith('wordpress_logged_in_')), 'logged-in cookie set');
    }
}

export async function mcp(body, { token, basic, headers = {} } = {}) {
    const h = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', ...headers };
    if (token) h.Authorization = `Bearer ${token}`;
    if (basic) h.Authorization = `Basic ${Buffer.from(basic).toString('base64')}`;
    const res = await fetch(MCP, { method: 'POST', headers: h, body: typeof body === 'string' ? body : JSON.stringify(body) });
    const text = await res.text();
    let json = null;
    try { json = text ? JSON.parse(text) : null; } catch { /* not JSON */ }
    return { status: res.status, headers: res.headers, json, text };
}

export async function form(url, params, headers = {}) {
    const res = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', ...headers }, body: new URLSearchParams(params) });
    return { status: res.status, json: await res.json().catch(() => null), headers: res.headers };
}
