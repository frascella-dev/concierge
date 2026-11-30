# The icon — case study

Source: [`design/concierge-icon.sketch`](../design/concierge-icon.sketch).
- Pages: *Icon* (one frame per optical size and the menu glyph), *Banner* (light and
  dark), *Case study*.
- The colours are swatches.
- The drawings are generated from one set of measures, like Agenda's, Chiaro's and
  Voci's, so every size and frame agrees with the others.
- The measures live in [`design/mark.mjs`](../design/mark.mjs);
  `node design/build.mjs` redraws every file below from them, and writes the SVG of each
  size to [`design/svg/`](../design/svg).
- The tile is the family's.

## Brief

Concierge lets Claude and ChatGPT work on a WordPress site:
- they sign in as a person;
- they act within the rules the site sets;
- every change is logged and can be undone.

The icon has to work at 256 px on the plugins screen, as a 44 px mark in the dashboard
header, and as a 20 px one-colour glyph in the admin menu. One idea, no letters, and nothing
a sibling already uses:
- not a calendar (Agenda);
- not a speech bubble (Voci);
- not an envelope (Postino);
- not a card with a question (Chiaro).

There is no robot and no sparkle either: the AI is the guest, not the subject.

The metaphor is **the service bell on a hotel desk**:
- a guest rings;
- the concierge answers, knows the house rules, and writes it in the register.

The three rays are the ring: a request has just arrived.

![Brief](case-study/00-brief.png)

## Measures and grid

The canvas is 512 on a 16 sub-grid, with a 32 module, a 64 margin and a 384 live area.
The tile has continuous (smooth) corners at 22 % of the side (112.6), smoothing 60 %:
the same tile as Agenda, Chiaro, Postino and Voci.

| Part | Measure |
|---|---|
| the base | 352 × 48 (11 × 1.5 modules), corners 16 |
| the dome | a half circle, r 160 (Ø 10 modules), standing 16 above the base |
| the button | 80 × 24, corners 12, on a stem 24 wide |
| the rays | 16 wide, from 52 to 84 off the button's centre, at 0° and ±55° |

Everything sits on the 16 grid except the two slanted rays.

![Measures](case-study/01-measures.png)
![Grid](case-study/02-grid.png)

## Keylines

The keylines are a circle Ø384, a square 336, a portrait 272×384 and a landscape
384×272.
- The bell and its rays fill a 352 square, 80–432 across and 80–432 top to bottom,
  centred on the canvas.
- The rays stay inside the portrait keyline.
- The base is the widest part, as on a real desk bell, and stays 16 inside the live area.

![Keylines](case-study/03-keylines.png)

## Construction

| Point | Where | Why |
|---|---|---|
| A 80,384 · B 432,432 | the base | 11 × 1.5 modules, the bottom of the 352 square |
| O 256,368 | the dome's centre | on the dome's line, a half module above the base |
| T 256,208 | the dome's top | O less the radius, 160 |
| K 256,172 | the button's centre | where the rays start from |

![Construction](case-study/04-construction.png)

## Colour

One hue, lit from the top left: a wine red, the colour of a hotel's livery.
- The tile runs from `#dc4b80` to `#4f0a2b` at 135°, through `#a5164f`, with a `#ffb0cf`
  glow in the lit corner.
- The dome is paper:
  - white on its lit side, through blush (`#fdf0f5`) to a shade (`#f4d2e1`);
  - the base is a step darker (`#f0c9da`), so the two read as two solids.
- The button and stem take the tile's deep end (`#b81f5f` → `#5f0a33`); the rays are white.

Contrast:
- White on the tile (`#a5164f`) is 7.4 : 1.
- The rays on the lit corner (`#dc4b80`) are 3.9 : 1, above the 3 : 1 that graphics need.
- The button on the dome is 13.3 : 1.

Next to Agenda (green, amber), Chiaro (teal), Postino (indigo to violet) and Voci (coral) it
is told apart by hue alone.

![Colour](case-study/05-colour.png)

## Sizes

Scaling a drawing keeps its geometry and loses its detail:
- the shadow smears;
- the stem becomes a smudge;
- at 32 the rays are specks and the cut between dome and base blurs;
- at 16 the bell is a white lump.

So each size is **redrawn**:

| Size | Changes |
|---|---|
| 512 · 256 | full drawing: glow, shadow, stem, three rays 16 wide |
| 128 | shadow at 70 % |
| 64 | shadow at 25 %; rays 20 wide |
| 32 | flat colours; no stem; a wider dome (r 176) and base (384); rays 32 wide; the gap one pixel |
| 16 | no rays, no stem: the dome, a 1 px gap, a 3 px base and a 2 px button; tile corner 128 |
| 20 (menu) | one colour: filled dome, base and button, three rays |

![Size test](case-study/06-size-test.png)
![Optical sizes](case-study/07-optical-sizes.png)

## Guidelines

The icon was checked against:
- WordPress's plugin-icon and admin-menu-icon conventions;
- Apple's Human Interface Guidelines for app icons;
- Material's product-icon keylines.

Do not:
- add a robot, a sparkle or letters;
- ring it with more than three rays;
- tilt it;
- recolour the rays.

![Guidelines](case-study/08-guidelines.png)

## Files

| File | From |
|---|---|
| `assets/icon-256x256.png`, `assets/icon-128x128.png` | optical sizes 256 and 128; also the icon on the Updates screen |
| `assets/icon.svg` | optical size 64; the dashboard header draws it at 44 px |
| `assets/menu-icon.svg` | the menu glyph: one colour, shapes only, repainted by WordPress |
| `.github/assets/icon-512.png` | the 512 drawing |
| `.github/assets/banner-*.png` | the banner, light and dark, @2x (2560 × 640): six desk bells, one ringing |
| `design/svg/*.svg` | each optical size, the menu glyph and the banners, for any editor |
