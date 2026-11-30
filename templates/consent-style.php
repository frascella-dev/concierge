<?php
/**
 * The consent pages' styles: inline, so the page needs nothing from elsewhere.
 * Light and dark follow the system.
 */
defined('ABSPATH') || exit;
?>
<style>
:root{--bg:#f4f4f2;--card:#fff;--ink:#1d1d1b;--muted:#5f5f5a;--line:#e2e2dd;--accent:#1f5f8b;--accent-ink:#fff;--ok:#1d7a46;--warn:#9a5b00;--warn-bg:#fff6e5;color-scheme:light dark}
@media (prefers-color-scheme:dark){:root{--bg:#141413;--card:#1e1e1c;--ink:#f0f0ec;--muted:#a9a9a2;--line:#33332f;--accent:#6fb1e0;--accent-ink:#0d1b26;--ok:#6fd39a;--warn:#f0b45a;--warn-bg:#2b2213}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px}
main{width:100%;max-width:460px}
.site{display:flex;align-items:center;gap:10px;justify-content:center;margin-bottom:18px;color:var(--muted);font-size:14px}
.site img{width:28px;height:28px;border-radius:6px}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:28px}
h1{font-size:20px;line-height:1.3;margin:0 0 6px}
p{margin:0 0 12px}
.muted{color:var(--muted);font-size:14px}
.client{display:flex;gap:12px;align-items:center;margin-bottom:16px}
.client img{width:44px;height:44px;border-radius:10px;border:1px solid var(--line);object-fit:cover}
.badge{display:inline-flex;align-items:center;gap:4px;font-size:12px;font-weight:600;padding:2px 8px;border-radius:999px;border:1px solid currentColor}
.badge.ok{color:var(--ok)}
.badge.warn{color:var(--warn)}
.notice{background:var(--warn-bg);color:var(--warn);border-radius:10px;padding:10px 12px;font-size:14px;margin:0 0 16px}
fieldset{border:0;padding:0;margin:18px 0}
legend{font-weight:600;margin-bottom:8px;padding:0}
.scope{display:flex;gap:10px;align-items:flex-start;padding:10px 0;border-top:1px solid var(--line)}
.scope:last-child{border-bottom:1px solid var(--line)}
.scope input{margin-top:4px;width:16px;height:16px;accent-color:var(--accent)}
.scope strong{display:block;font-weight:600}
.scope .sensitive{color:var(--warn);font-size:12px;font-weight:600;margin-left:6px}
.scope.disabled{opacity:.55}
select{font:inherit;color:inherit;background:var(--card);border:1px solid var(--line);border-radius:8px;padding:8px 10px;width:100%}
.actions{display:flex;gap:10px;margin-top:22px}
button{font:inherit;font-weight:600;border-radius:10px;padding:11px 16px;cursor:pointer;border:1px solid var(--line);background:transparent;color:var(--ink);flex:1}
button.primary{background:var(--accent);color:var(--accent-ink);border-color:var(--accent)}
button:focus-visible,a:focus-visible,select:focus-visible,input:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
a{color:var(--accent)}
footer{text-align:center;margin-top:16px;font-size:13px;color:var(--muted)}
</style>
