#!/usr/bin/env node
/**
 * Builds Concierge's icon files, banners and the icon case study from design/mark.mjs.
 *
 *   node design/build.mjs     (uses the dev dependency Playwright: npx playwright install chromium)
 *
 * Writes:
 * - assets/icon.svg (optical 64), assets/menu-icon.svg, assets/icon-256x256.png, assets/icon-128x128.png
 * - .github/assets/icon-512.png, banner-light.png, banner-dark.png (2560 × 640)
 * - design/svg/*.svg (each optical size and the menu glyph)
 * - docs/case-study/*.png (the boards docs/icon.md shows)
 */

import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { COLOUR as K, SIZES, MENU, mark, menu, parts, rr, dome, rays } from './mark.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const out = (rel) => {
	const path = join(ROOT, rel);
	mkdirSync(dirname(path), { recursive: true });
	return path;
};

/* ---------- colour maths, for the contrast figures the case study quotes ---------- */

function luminance(hex) {
	const [r, g, b] = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
		.map((c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}
export function contrast(a, b) {
	const [x, y] = [luminance(a), luminance(b)].sort((m, n) => n - m);
	return Math.round(((x + 0.05) / (y + 0.05)) * 10) / 10;
}

/* ---------- shared page frame ---------- */

const INK = '#1d1d1f';
const TEXT = '#4b5058';
const ACCENT = K.mid;
const LINE = '#8d1a4a';

const page = (w, h, body, bg = '#ffffff') => `<!doctype html><html><head><meta charset="utf-8"><style>
*{box-sizing:border-box;margin:0;padding:0}
body{width:${w}px;height:${h}px;background:${bg};font-family:"Helvetica Neue",Helvetica,Arial,sans-serif;color:${INK};-webkit-font-smoothing:antialiased;overflow:hidden}
h1{font-size:36px;font-weight:500;letter-spacing:-.2px}
p{font-size:24px;line-height:1.6;color:${TEXT}}
.k{font-size:20px;letter-spacing:.6px;color:${TEXT};text-transform:uppercase}
.accent{color:${ACCENT}}
svg{display:block}
</style></head><body>${body}</body></html>`;

/** The mark outlined on a pale tile, for the boards that measure it. */
function outline(size = 512) {
	const p = parts(size);
	const s = `fill="#fdf7fa" stroke="${LINE}" stroke-width="1.4"`;
	return `<path d="${p.tile}" fill="#f8e6ee"/>`
		+ p.rays.map((d) => `<path d="${d}" ${s}/>`).join('')
		+ (p.stem ? `<path d="${p.stem}" ${s}/>` : '')
		+ `<path d="${p.dome}" ${s}/><path d="${p.base}" ${s}/><path d="${p.button}" fill="#f3c6d8" stroke="${LINE}" stroke-width="1.4"/>`;
}

const t = (x, y, text, { size = 10, anchor = 'middle', fill = LINE, rotate = 0, weight = 400 } = {}) =>
	`<text x="${x}" y="${y}" font-size="${size}" font-weight="${weight}" text-anchor="${anchor}" fill="${fill}" font-family="Helvetica Neue, Helvetica, Arial, sans-serif"${rotate ? ` transform="rotate(${rotate} ${x} ${y})"` : ''}>${text}</text>`;

function dimH(x1, x2, y, label, above = true) {
	return `<path d="M${x1} ${y}H${x2}M${x1} ${y - 5}V${y + 5}M${x2} ${y - 5}V${y + 5}" stroke="${LINE}" stroke-width="1"/>`
		+ t((x1 + x2) / 2, above ? y - 6 : y + 14, label);
}
function dimV(y1, y2, x, label) {
	return `<path d="M${x} ${y1}V${y2}M${x - 5} ${y1}H${x + 5}M${x - 5} ${y2}H${x + 5}" stroke="${LINE}" stroke-width="1"/>`
		+ t(x - 6, (y1 + y2) / 2, label, { rotate: -90 });
}

const square = (inner, px = 1024) => `<svg width="${px}" height="${px}" viewBox="0 0 512 512" xmlns="http://www.w3.org/2000/svg">${inner}</svg>`;

/* ---------- the boards ---------- */

const boards = {};

boards['00-brief'] = [1024, 1024, `<div style="padding:96px">
<div class="k">Concierge · icon case study</div>
<h1 style="font-size:52px;font-weight:700;margin:34px 0 46px">A bell at the desk.</h1>
<p>Concierge lets Claude and ChatGPT work on a WordPress site: they sign in as a person, act within the rules the site sets, and every change is logged and can be undone.</p>
<p style="margin-top:32px">Metaphor — the service bell on a hotel desk. A guest rings; the concierge answers, knows the house rules, and writes it in the register. The rays are the ring: a request has just arrived.</p>
<p style="margin-top:32px">Not a calendar (Agenda), not a speech bubble (Voci), not an envelope (Postino), not a card with a question (Chiaro). No robot and no sparkle: the AI is the guest, not the subject. Must work at 256, 128, 64, as a 44 px mark in the dashboard header, and as a 20 px one-colour glyph.</p>
<p class="accent" style="margin-top:56px;font-size:22px">trusted · discreet · on call · accountable</p>
</div>`];

{
	const g = SIZES[512];
	const [bx1, by1, bx2, by2] = g.base;
	const [kx1, ky1, kx2, ky2] = g.button;
	const svg = outline()
		+ dimH(0, 512, 14, 'canvas 512')
		+ dimV(0, 64, 40, 'margin')
		+ dimH(64, 448, 44, 'live area 384 = 12 modules')
		+ `<rect x="64" y="64" width="384" height="384" fill="none" stroke="${LINE}" stroke-width=".8" stroke-dasharray="3 3"/>`
		+ t(334, 110, 'rays 16 wide,', { anchor: 'start' }) + t(334, 123, '52 → 84 from K, ±55°', { anchor: 'start' })
		+ t(kx1 - 10, ky1 + 16, `button ${kx2 - kx1} × ${ky2 - ky1}`, { anchor: 'end' })
		+ t(276, 204, 'stem 24', { anchor: 'start' })
		+ dimH(g.dome.cx - g.dome.r, g.dome.cx + g.dome.r, 300, `dome Ø${2 * g.dome.r} (r ${g.dome.r} = 5 modules)`)
		+ t(256, 379.5, `gap ${by1 - g.dome.line}`, { size: 9 })
		+ dimV(by1, by2, bx1 - 10, `${by2 - by1}`)
		+ dimH(bx1, bx2, 452, `base ${bx2 - bx1} = 11 modules`, false)
		+ t(64, 496, 'base corners 16 · button corners 12', { anchor: 'start' })
		+ t(448, 496, 'tile corners 112.6 (22 %), smoothing 60 %', { anchor: 'end' });
	boards['01-measures'] = [1024, 1024, square(svg)];
}

{
	let grid = '';
	for (let i = 16; i < 512; i += 16) {
		const major = i % 32 === 0;
		const o = major ? 0.5 : 0.22;
		grid += `<path d="M${i} 0V512M0 ${i}H512" stroke="${LINE}" stroke-width="${major ? 0.7 : 0.45}" opacity="${o}"/>`;
	}
	const svg = outline()
		+ `<path d="M0 0H512V512H0ZM64 64V448H448V64Z" fill="${LINE}" fill-opacity=".07" fill-rule="evenodd"/>`
		+ grid
		+ `<rect x="64" y="64" width="384" height="384" fill="none" stroke="${LINE}" stroke-width="1.2"/>`
		+ t(256, 496, '16 sub-grid · 32 module · 64 margin · 384 live area', { size: 11 });
	boards['02-grid'] = [1024, 1024, square(svg)];
}

{
	const k = `fill="none" stroke="${LINE}" stroke-width="1.1"`;
	const svg = outline()
		+ `<circle cx="256" cy="256" r="192" ${k}/>`
		+ `<rect x="88" y="88" width="336" height="336" ${k} stroke-dasharray="6 4"/>`
		+ `<rect x="120" y="64" width="272" height="384" ${k} stroke-dasharray="2 3"/>`
		+ `<rect x="64" y="120" width="384" height="272" ${k} stroke-dasharray="2 3"/>`
		+ `<rect x="80" y="80" width="352" height="352" fill="none" stroke="${K.lit}" stroke-width="1.6"/>`
		+ t(256, 58, 'circle Ø384 · square 336 · portrait 272 × 384 · landscape 384 × 272', { size: 10 })
		+ t(256, 474, 'the bell and its rays: a 352 square, 80–432 both ways, centred', { size: 11, fill: K.mid, weight: 500 });
	boards['03-keylines'] = [1024, 1024, square(svg)];
}

{
	const g = SIZES[512];
	const c = g.rays.c;
	const pt = (x, y, name, dx = 8, dy = -8, anchor = 'start') =>
		`<circle cx="${x}" cy="${y}" r="4" fill="${K.mid}"/>` + t(x + dx, y + dy, name, { anchor, size: 12, fill: K.mid, weight: 600 });
	const at = (deg, r) => [c[0] + Math.sin((deg * Math.PI) / 180) * r, c[1] - Math.cos((deg * Math.PI) / 180) * r];
	const guides = [-55, 0, 55].map((deg) => {
		const [x, y] = at(deg, 110);
		return `<path d="M${c[0]} ${c[1]}L${x.toFixed(2)} ${y.toFixed(2)}" stroke="${LINE}" stroke-width=".9" stroke-dasharray="4 3"/>`;
	}).join('');
	const d = `fill="none" stroke="${LINE}" stroke-width=".9" stroke-dasharray="4 3"`;
	const svg = outline()
		+ `<clipPath id="cc"><rect x="40" y="40" width="432" height="420"/></clipPath><circle cx="${g.dome.cx}" cy="${g.dome.line}" r="${g.dome.r}" ${d} clip-path="url(#cc)"/>`
		+ `<circle cx="${c[0]}" cy="${c[1]}" r="${g.rays.r1}" ${d}/><circle cx="${c[0]}" cy="${c[1]}" r="${g.rays.r2}" ${d}/>`
		+ guides
		+ `<path d="M40 ${g.dome.line}H472" stroke="${LINE}" stroke-width=".9" stroke-dasharray="4 3"/>`
		+ pt(g.base[0], g.base[1], 'A', -8, -8, 'end')
		+ pt(g.base[2], g.base[3], 'B', 8, 16)
		+ pt(g.dome.cx, g.dome.line, 'O', 8, -8)
		+ pt(g.dome.cx, g.dome.line - g.dome.r, 'T', -16, -2, 'end')
		+ pt(c[0], c[1], 'K', 12, 4)
		+ t(256, 490, 'A, B — the base · O — the dome’s centre, on its line · T — its top · K — the rays’ origin', { size: 10.5 });
	boards['04-construction'] = [1024, 1024, square(svg)];
}

{
	const sw = (hex, name, role, text = '#fff') => `<div style="display:flex;align-items:center;gap:22px;margin-bottom:20px">
<div style="width:92px;height:64px;border-radius:14px;background:${hex};box-shadow:inset 0 0 0 1px rgba(0,0,0,.06);display:flex;align-items:center;justify-content:center;color:${text};font-size:14px">Aa</div>
<div><div style="font-size:21px">${name} <span style="color:${TEXT};font-family:Menlo,monospace;font-size:17px">${hex}</span></div><div style="font-size:17px;color:${TEXT}">${role}</div></div></div>`;
	const body = `<div style="padding:84px 96px">
<h1>Colour — one hue, lit from the top left</h1>
<div style="display:flex;gap:70px;margin-top:52px">
<div>
${sw(K.lit, 'lit', 'the tile’s lit corner')}
${sw(K.mid, 'wine', 'the tile; the accent in the dashboard')}
${sw(K.deep, 'deep', 'the tile’s shaded corner')}
${sw(K.glow, 'glow', 'the light in the top-left corner', INK)}
${sw(K.markDeep, 'button', 'button and stem (from ' + K.markLit + ')')}
</div>
<div>
${sw(K.paper, 'paper', 'the dome’s lit side', INK)}
${sw(K.blush, 'blush', 'the dome’s middle', INK)}
${sw(K.shade, 'shade', 'the dome’s far side', INK)}
${sw(K.plate, 'plate', 'the base, a step darker than the dome', INK)}
<div style="margin-top:28px">${mark(512, { px: 168, id: 'col' })}</div>
</div></div>
<p style="margin-top:22px;font-size:21px">White on the tile (${K.mid}) is ${contrast('#ffffff', K.mid)} : 1, the rays on the lit corner (${K.lit}) ${contrast('#ffffff', K.lit)} : 1. The button on the dome is ${contrast(K.markDeep, K.paper)} : 1 (${contrast(K.markDeep, K.shade)} on its shade). Next to Agenda (green, amber), Chiaro (teal), Postino (indigo to violet) and Voci (coral) it is told apart by hue alone.</p>
</div>`;
	boards['05-colour'] = [1024, 1024, body];
}

const ROW = [[256, 136], [128, 128], [64, 64], [32, 32], [16, 16]];

function iconRow(optical, dark, idp) {
	const label = (s, px) => (s === 256 ? `256 (shown at ${px})` : `${s}`);
	return ROW.map(([s, px], i) => `<div style="display:flex;flex-direction:column;align-items:center;gap:18px;width:${i === 0 ? 260 : 180}px">
<div style="height:150px;display:flex;align-items:center">${mark(optical ? s : 512, { px, id: `${idp}${i}` })}</div>
<div style="font-size:18px;color:${dark ? '#a7aaad' : '#8a8f98'}">${label(s, px)}</div></div>`).join('');
}

boards['06-size-test'] = [2200, 1024, `<div style="padding:80px 88px">
<h1>Size test — the 512 drawing, only scaled</h1>
<div style="margin-top:50px;border:1px solid #e3e5e8;border-radius:28px;padding:26px 50px;display:flex;align-items:center">
${iconRow(false, false, 'sl')}
<p style="margin-left:60px;width:560px">At 64 the rays hold but the stem is a smudge; at 32 the rays are specks and the cut between dome and base blurs; at 16 the bell is a white lump.</p></div>
<div style="margin-top:30px;background:#1d2327;border-radius:28px;padding:26px 50px;display:flex;align-items:center">
${iconRow(false, true, 'sd')}
<p style="margin-left:60px;width:560px;color:#dcdcde">On the dark admin the tile holds its edge; the losses are the same as on white.</p></div>
<p style="margin-top:36px">Scaling alone keeps the geometry and loses the drawing: the shadow smears, the base merges into the dome, and the rays — the ring, the part that says a request has arrived — fade first. The next frame redraws each size.</p>
</div>`];

boards['07-optical-sizes'] = [1760, 1024, `<div style="padding:80px 96px">
<h1>Optical sizes — redrawn, not shrunk</h1>
<div style="display:flex;margin-top:56px">
<div>
<div style="display:flex;align-items:center"><div style="width:150px;font-size:24px;color:${TEXT}">scaled</div>${ROW.map(([s, px], i) => `<div style="width:${i === 0 ? 300 : 150}px;display:flex;justify-content:center">${mark(512, { px: i === 0 ? 256 : px, id: 'os' + i })}</div>`).join('')}</div>
<div style="display:flex;align-items:center;margin-top:60px"><div style="width:150px;font-size:24px" class="accent">optical</div>${ROW.map(([s, px], i) => `<div style="width:${i === 0 ? 300 : 150}px;display:flex;justify-content:center">${mark(s, { px: i === 0 ? 256 : px, id: 'oo' + i })}</div>`).join('')}</div>
</div>
<table style="margin-left:40px;border-collapse:collapse;font-size:21px;line-height:1.45">
${[
		['512 · 256', 'full drawing: glow, shadow, stem, three rays 16 wide'],
		['128', 'shadow at 70 %'],
		['64', 'shadow at 25 %; rays 20 wide'],
		['32', 'flat colours; no stem; a wider dome (r 176) and base (384); rays 32 wide; the gap a pixel'],
		['16', 'no rays, no stem: dome, a 1 px gap, a 3 px base and a 2 px button; tile corner 128'],
	].map(([a, b]) => `<tr><td style="padding:0 40px 18px 0;vertical-align:top;white-space:nowrap">${a}</td><td style="padding-bottom:18px;color:${TEXT};width:360px;vertical-align:top">${b}</td></tr>`).join('')}
</table></div>
<p style="margin-top:70px">Each size removes what it cannot render and enlarges what must stay: the bell, standing on its base.</p>
</div>`];

{
	let grid = '';
	for (let i = 0; i <= 20; i += 5) {
		grid += `<path d="M${i} 0V20M0 ${i}H20" stroke="#7fb3c9" stroke-width=".06"/>`;
	}
	const states = [['#a7aaad', 'default'], ['#72aee6', 'hover'], ['#ffffff', 'current']];
	const body = `<div style="padding:80px 96px">
<h1>Guidelines</h1>
<div style="display:flex;gap:64px;margin-top:50px;align-items:flex-start">
<div><div style="font-size:24px;margin-bottom:18px">Admin menu · 20 px, one colour</div>
<div style="background:#1d2327;border-radius:16px;width:480px;height:112px;display:flex;justify-content:space-around;align-items:center">
${states.map(([c], i) => `<div style="${i === 2 ? 'background:#2271b1;' : ''}border-radius:8px;padding:10px"><div style="width:20px;height:20px;transform:scale(1.6)">${menu(c)}</div></div>`).join('')}</div>
<div style="display:flex;justify-content:space-around;width:480px;margin-top:22px;font-size:20px;color:${TEXT}">${states.map(([, n]) => `<span>${n}</span>`).join('')}</div></div>
<svg width="240" height="240" viewBox="0 0 20 20" style="background:#f3f4f6;border:1px solid #c9d6de">${menu('#1d1d1f').replace(/^<svg[^>]*>|<\/svg>$/g, '')}${grid}</svg>
<p style="width:620px;font-size:22px">A filled bell on its base, three rays above. WordPress paints it one colour, so the parts are kept apart by cuts: a pixel between dome and base, more than a pixel between the rays and the button.</p>
</div>
<table style="margin-top:60px;border-collapse:collapse;font-size:23px">
${[
		['WordPress plugin icon', 'PNG 256 and 128 for the plugins screen; no text; reads on white and on the dark admin.'],
		['Admin menu', 'SVG, shapes only, fill-driven, so WordPress repaints it for each colour scheme and state.'],
		['Apple HIG (app icons)', 'one centred subject, lit from the top left, a soft shadow, no photo, no words.'],
		['Material keylines', 'the bell and its rays fill a centred 352 square; nothing passes the live area.'],
		['Do not', 'add a robot, a sparkle or letters; ring it with more than three rays; tilt it; recolour the rays.'],
	].map(([a, b]) => `<tr><td class="accent" style="padding:0 60px 30px 0;white-space:nowrap;vertical-align:top">${a}</td><td style="padding-bottom:30px;color:${TEXT}">${b}</td></tr>`).join('')}
</table></div>`;
	boards['08-guidelines'] = [1760, 1024, body];
}

/* ---------- banners ---------- */

/** One bell, no tile, for the banner's motif: placed by its base's top-left corner. */
function bell(x, y, scale, colour, rung) {
	const p = parts(512);
	const shapes = [p.stem, p.dome, p.base, p.button, ...(rung ? p.rays : [])].filter(Boolean);
	return `<g transform="translate(${x} ${y}) scale(${scale}) translate(-80 -80)">${shapes.map((d) => `<path d="${d}" fill="${colour}"/>`).join('')}</g>`;
}

/** The banner as one SVG (1280 × 320, exported @2x): the PNGs and the Sketch file share it. */
export function banner(dark) {
	const c = dark
		? { bg1: '#120c0f', bg2: '#171013', word: '#f4f1f2', tag: '#b9b1b5', feat: '#8f878b', bar: K.lit, ghost: '#2a1820', on: K.lit }
		: { bg1: '#f5f6f8', bg2: '#fafafb', word: '#141414', tag: '#4a4f57', feat: '#6b7076', bar: K.mid, ghost: '#f0dfe7', on: K.mid };
	const s = 0.27;
	const font = 'font-family="Helvetica Neue, Helvetica, Arial, sans-serif"';
	const icon = mark(512, { id: dark ? 'bd' : 'bl', fragment: true });
	return `<svg xmlns="http://www.w3.org/2000/svg" width="1280" height="320" viewBox="0 0 1280 320">
<defs><linearGradient id="bg${dark ? 'd' : 'l'}" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="${c.bg1}"/><stop offset="1" stop-color="${c.bg2}"/></linearGradient></defs>
<rect id="background" width="1280" height="320" fill="url(#bg${dark ? 'd' : 'l'})"/>
<g id="bells">${bell(884, 64, s, c.ghost, false)}${bell(988, 64, s, c.on, true)}${bell(1092, 64, s, c.ghost, false)}${bell(884, 176, s, c.ghost, false)}${bell(988, 176, s, c.ghost, false)}${bell(1092, 176, s, c.ghost, false)}</g>
<g id="icon" transform="translate(96 96) scale(.25)">${icon}</g>
<text x="266" y="150.7" ${font} font-size="74" font-weight="700" letter-spacing="-1.6" fill="${c.word}">concierge</text>
<rect x="268" y="168.8" width="56" height="5" rx="2.5" fill="${c.bar}"/>
<text x="266" y="213.7" ${font} font-size="22" fill="${c.tag}">The MCP server for WordPress, within your rules.</text>
<text x="266" y="249.7" ${font} font-size="15" fill="${c.feat}">Claude · ChatGPT · OAuth sign-in · permissions you set · every change undoable</text>
</svg>`;
}

/* ---------- render ---------- */

const browser = await chromium.launch();

async function shoot(html, w, h, path, { scale = 1, transparent = false } = {}) {
	const pg = await browser.newPage({ viewport: { width: w, height: h }, deviceScaleFactor: scale });
	await pg.setContent(html);
	await pg.screenshot({ path, omitBackground: transparent, clip: { x: 0, y: 0, width: w, height: h } });
	await pg.close();
}

const bare = (svg, px) => `<!doctype html><html><head><style>html,body{margin:0;background:transparent}</style></head><body>${svg.replace(/width="\d+" height="\d+"/, `width="${px}" height="${px}"`)}</body></html>`;

// Icon files.
writeFileSync(out('assets/icon.svg'), `<?xml version="1.0" encoding="UTF-8"?>\n${mark(64, { px: 64, id: 'cn' })}`);
writeFileSync(out('assets/menu-icon.svg'), menu());
for (const s of [512, 128, 64, 32, 16]) {
	writeFileSync(out(`design/svg/icon-${s}.svg`), mark(s, { px: s, id: `c${s}` }));
}
writeFileSync(out('design/svg/menu-icon.svg'), menu());
await shoot(bare(mark(256, { px: 256 }), 256), 256, 256, out('assets/icon-256x256.png'), { transparent: true });
await shoot(bare(mark(128, { px: 128 }), 128), 128, 128, out('assets/icon-128x128.png'), { transparent: true });
await shoot(bare(mark(512, { px: 512 }), 512), 512, 512, out('.github/assets/icon-512.png'), { transparent: true });

// Banners, @2x.
for (const [name, dark] of [['light', false], ['dark', true]]) {
	writeFileSync(out(`design/svg/banner-${name}.svg`), banner(dark));
	await shoot(page(1280, 320, banner(dark)), 1280, 320, out(`.github/assets/banner-${name}.png`), { scale: 2 });
}

// Case study.
for (const [name, [w, h, body]] of Object.entries(boards)) {
	await shoot(page(w, h, body), w, h, out(`docs/case-study/${name}.png`));
}

await browser.close();
console.log(`contrast: white/tile ${contrast('#ffffff', K.mid)}, white/lit ${contrast('#ffffff', K.lit)}, button/paper ${contrast(K.markDeep, K.paper)}, button/shade ${contrast(K.markDeep, K.shade)}`);
