/**
 * Concierge's mark, drawn from one set of measures: a service bell that has just rung.
 *
 * Canvas 512 on a 16 sub-grid (32 module, 64 margin, 384 live area); the tile is the
 * family's: continuous corners at 22 % (112.64), smoothing 60 %. Every size is its own
 * drawing (see SIZES); `mark()` returns the SVG of one, `menu()` the admin-menu glyph.
 */

const f = (v) => +(+v).toFixed(3);
const rad = (deg) => (deg * Math.PI) / 180;

export const COLOUR = {
	lit: '#dc4b80',
	mid: '#a5164f',
	deep: '#4f0a2b',
	glow: '#ffb0cf',
	paper: '#ffffff',
	blush: '#fdf0f5',
	shade: '#f4d2e1',
	plate: '#f0c9da',
	markLit: '#b81f5f',
	markDeep: '#5f0a33',
	shadow: '#3a0620',
};

/** One corner of a continuous-corner rectangle (the figma-squircle construction). */
function corner(r, s) {
	const p = (1 + s) * r;
	const arc = 90 * (1 - s);
	const l = Math.sin(rad(arc / 2)) * r * Math.SQRT2;
	const alpha = (90 - arc) / 2;
	const p34 = r * Math.tan(rad(alpha / 2));
	const beta = 45 * s;
	const c = p34 * Math.cos(rad(beta));
	const d = c * Math.tan(rad(beta));
	const b = (p - l - c - d) / 3;
	return { a: 2 * b, b, c, d, p, l };
}

/** The tile: a continuous-corner square. */
export function tile(x, y, w, h, r = 112.64, s = 0.6) {
	const { a, b, c, d, p, l } = corner(r, s);
	const A = f(a), AB = f(a + b), ABC = f(a + b + c), BC = f(b + c), D = f(d), C = f(c), L = f(l), R = f(r);
	return `M${f(x + w - p)} ${y}c${A} 0 ${AB} 0 ${ABC} ${D}a${R} ${R} 0 0 1 ${L} ${L}c${D} ${C} ${D} ${BC} ${D} ${ABC}`
		+ `L${x + w} ${f(y + h - p)}c0 ${A} 0 ${AB} ${-D} ${ABC}a${R} ${R} 0 0 1 ${-L} ${L}c${-C} ${D} ${-BC} ${D} ${-ABC} ${D}`
		+ `L${f(x + p)} ${y + h}c${-A} 0 ${-AB} 0 ${-ABC} ${-D}a${R} ${R} 0 0 1 ${-L} ${-L}c${-D} ${-C} ${-D} ${-BC} ${-D} ${-ABC}`
		+ `L${x} ${f(y + p)}c0 ${-A} 0 ${-AB} ${D} ${-ABC}a${R} ${R} 0 0 1 ${L} ${-L}c${C} ${-D} ${BC} ${-D} ${ABC} ${-D}Z`;
}

/** A rounded rectangle from its corners. */
export function rr(x1, y1, x2, y2, r) {
	r = Math.min(r, (x2 - x1) / 2, (y2 - y1) / 2);
	return `M${f(x1 + r)} ${f(y1)}H${f(x2 - r)}A${f(r)} ${f(r)} 0 0 1 ${f(x2)} ${f(y1 + r)}V${f(y2 - r)}A${f(r)} ${f(r)} 0 0 1 ${f(x2 - r)} ${f(y2)}`
		+ `H${f(x1 + r)}A${f(r)} ${f(r)} 0 0 1 ${f(x1)} ${f(y2 - r)}V${f(y1 + r)}A${f(r)} ${f(r)} 0 0 1 ${f(x1 + r)} ${f(y1)}Z`;
}

/** A capsule between two points (a stroke drawn as a shape, so it can be repainted). */
export function capsule([x1, y1], [x2, y2], w) {
	const r = w / 2;
	const len = Math.hypot(x2 - x1, y2 - y1);
	const nx = (-(y2 - y1) / len) * r;
	const ny = ((x2 - x1) / len) * r;
	return `M${f(x1 + nx)} ${f(y1 + ny)}L${f(x2 + nx)} ${f(y2 + ny)}A${f(r)} ${f(r)} 0 0 0 ${f(x2 - nx)} ${f(y2 - ny)}`
		+ `L${f(x1 - nx)} ${f(y1 - ny)}A${f(r)} ${f(r)} 0 0 0 ${f(x1 + nx)} ${f(y1 + ny)}Z`;
}

/** The dome: a half circle standing on its line. */
export function dome(cx, line, r) {
	return `M${f(cx - r)} ${f(line)}A${f(r)} ${f(r)} 0 0 1 ${f(cx + r)} ${f(line)}Z`;
}

/** The three rays, from the button's centre: [inner radius, outer radius, angle of the side ones]. */
export function rays(c, r1, r2, angle, w, count = 3) {
	const at = (deg, r) => [c[0] + Math.sin(rad(deg)) * r, c[1] - Math.cos(rad(deg)) * r];
	const angles = count === 3 ? [-angle, 0, angle] : count === 1 ? [0] : [];
	return angles.map((deg) => capsule(at(deg, r1), at(deg, r2), w));
}

/**
 * The drawings, one per optical size. Coordinates are on the 512 canvas.
 * base and button are [x1, y1, x2, y2, corner]; stem is [x1, y1, x2, y2].
 */
export const SIZES = {
	512: {
		corner: 112.64,
		base: [80, 384, 432, 432, 16],
		dome: { cx: 256, line: 368, r: 160 },
		stem: [244, 176, 268, 216],
		button: [216, 160, 296, 184, 12],
		rays: { c: [256, 172], r1: 52, r2: 84, angle: 55, w: 16, count: 3 },
		shadow: 1,
		glow: true,
		flat: false,
	},
	32: {
		corner: 112.64,
		base: [64, 384, 448, 432, 16],
		dome: { cx: 256, line: 368, r: 176 },
		stem: null,
		button: [208, 160, 304, 192, 16],
		rays: { c: [256, 176], r1: 48, r2: 80, angle: 55, w: 32, count: 3 },
		shadow: 0,
		glow: false,
		flat: true,
	},
	16: {
		corner: 128,
		base: [64, 320, 448, 416, 32],
		dome: { cx: 256, line: 288, r: 160 },
		stem: null,
		button: [224, 96, 288, 128, 0],
		rays: null,
		shadow: 0,
		glow: false,
		flat: true,
	},
};
SIZES[256] = SIZES[512];
SIZES[128] = { ...SIZES[512], shadow: 0.7 };
SIZES[64] = { ...SIZES[512], shadow: 0.25, rays: { ...SIZES[512].rays, w: 20 } };

/** The parts of one drawing, as path data, for the measures and construction boards too. */
export function parts(size = 512) {
	const g = SIZES[size];
	return {
		tile: tile(0, 0, 512, 512, g.corner),
		rays: g.rays ? rays(g.rays.c, g.rays.r1, g.rays.r2, g.rays.angle, g.rays.w, g.rays.count) : [],
		stem: g.stem ? rr(...g.stem, 0) : null,
		dome: dome(g.dome.cx, g.dome.line, g.dome.r),
		base: rr(...g.base),
		button: rr(...g.button),
	};
}

/**
 * The mark as an SVG document (or fragment, for boards that draw several).
 * id keeps gradient ids unique when many marks share a page.
 */
export function mark(size = 512, { px = size, id = 'cn', fragment = false } = {}) {
	const g = SIZES[size];
	const p = parts(size);
	const k = COLOUR;
	const defs = [];
	let tileFill = k.mid, domeFill = k.paper, baseFill = k.plate, buttonFill = k.markDeep;
	if (!g.flat) {
		defs.push(`<linearGradient id="${id}t" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="${k.lit}"/><stop offset=".5" stop-color="${k.mid}"/><stop offset="1" stop-color="${k.deep}"/></linearGradient>`);
		defs.push(`<radialGradient id="${id}d" cx=".32" cy=".2" r=".95"><stop offset="0" stop-color="${k.paper}"/><stop offset=".55" stop-color="${k.blush}"/><stop offset="1" stop-color="${k.shade}"/></radialGradient>`);
		defs.push(`<linearGradient id="${id}b" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${k.blush}"/><stop offset="1" stop-color="${k.plate}"/></linearGradient>`);
		defs.push(`<linearGradient id="${id}m" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="${k.markLit}"/><stop offset="1" stop-color="${k.markDeep}"/></linearGradient>`);
		tileFill = `url(#${id}t)`;
		domeFill = `url(#${id}d)`;
		baseFill = `url(#${id}b)`;
		buttonFill = `url(#${id}m)`;
	}
	if (g.glow) {
		defs.push(`<radialGradient id="${id}g" cx=".22" cy=".16" r=".62"><stop offset="0" stop-color="${k.glow}" stop-opacity=".55"/><stop offset="1" stop-color="${k.glow}" stop-opacity="0"/></radialGradient>`);
	}
	const shadow = g.shadow > 0 ? ` filter="url(#${id}s)"` : '';
	if (g.shadow > 0) {
		defs.push(`<filter id="${id}s" x="-20%" y="-20%" width="140%" height="160%"><feDropShadow dx="0" dy="${f(10 * g.shadow + 2)}" stdDeviation="${f(10 * g.shadow + 2)}" flood-color="${k.shadow}" flood-opacity="${f(0.34 * g.shadow)}"/></filter>`);
	}
	const body = [
		`<path id="tile" d="${p.tile}" fill="${tileFill}"/>`,
		g.glow ? `<path id="glow" d="${p.tile}" fill="url(#${id}g)"/>` : '',
		...p.rays.map((d) => `<path id="ray" d="${d}" fill="#ffffff"/>`),
		p.stem ? `<path id="stem" d="${p.stem}" fill="${k.markDeep}"/>` : '',
		`<g id="bell"${shadow}><path id="dome" d="${p.dome}" fill="${domeFill}"/><path id="base" d="${p.base}" fill="${baseFill}"/></g>`,
		`<path id="button" d="${p.button}" fill="${buttonFill}"/>`,
	].join('');
	const inner = `<defs>${defs.join('')}</defs>${body}`;
	if (fragment) {
		return inner;
	}
	return `<svg xmlns="http://www.w3.org/2000/svg" width="${px}" height="${px}" viewBox="0 0 512 512">${inner}</svg>`;
}

/**
 * The admin-menu glyph: 20 × 20, one colour, shapes only, so WordPress repaints it for
 * each colour scheme and state. The dome is filled; the rays stay, two px apart from it.
 */
export const MENU = {
	base: [1.5, 15.5, 18.5, 18, 1.25],
	dome: { cx: 10, line: 14.5, r: 7 },
	button: [8.25, 5.6, 11.75, 7.9, 1.15],
	rays: { c: [10, 6.75], r1: 3.1, r2: 4.9, angle: 58, w: 1.4, count: 3 },
};

export function menu(fill = 'black') {
	const m = MENU;
	const shapes = [
		...rays(m.rays.c, m.rays.r1, m.rays.r2, m.rays.angle, m.rays.w, m.rays.count),
		rr(...m.button),
		dome(m.dome.cx, m.dome.line, m.dome.r),
		rr(...m.base),
	];
	return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">${shapes.map((d) => `<path fill="${fill}" d="${d}"/>`).join('')}</svg>`;
}
