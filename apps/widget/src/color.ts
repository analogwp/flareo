// Brand settings → host custom properties (SPEC §2): colours per scheme with a computed text colour,
// launcher side and offsets, font. Every value is validated; anything invalid is ignored.
import type { Brand } from './types';

const DARK_TEXT = '#1E1C18'; // D33 Warm ink (design/widget-warm)

function rgbOf(shadow: ShadowRoot, color: string): number[] | null {
	const probe = document.createElement('i');
	probe.style.color = color;
	shadow.appendChild(probe);
	const m = getComputedStyle(probe).color.match(/[\d.]+/g);
	probe.remove();
	return m ? m.slice(0, 3).map(Number) : null;
}

function luminance([r, g, b]: number[]): number {
	const f = (v: number) => {
		const c = v / 255;
		return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
	};
	return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
}

/** Ink #1E1C18 or #FFFFFF, whichever contrasts more with the brand colour (SPEC §2). */
export function onBrand(shadow: ShadowRoot, color: string): string | null {
	const rgb = rgbOf(shadow, color);
	if (!rgb) return null;
	const l = luminance(rgb);
	const dark = luminance([0x1e, 0x1c, 0x18]);
	return (l + 0.05) / (dark + 0.05) >= 1.05 / (l + 0.05) ? DARK_TEXT : '#FFFFFF';
}

// ----- Panel palette (#39 follow-up) -----
// Owners set Background and Text per scheme. Every other panel colour is generated here, so it adapts to
// any background: HSL lightness steps for the page tint (darker) and input fields (away from the text), a
// small share of the text for hovers (6%) and borders (14%), and text mixed toward the background for muted
// text and control borders, raised until it meets its contrast target (4.5:1 and 3:1). Status colours stay fixed; only their soft backgrounds follow.

type Rgb = number[];
const hex = (c: Rgb) => '#' + c.map((v) => Math.round(Math.min(255, Math.max(0, v))).toString(16).padStart(2, '0')).join('');
const mixRgb = (a: Rgb, b: Rgb, t: number): Rgb => a.map((v, i) => v * t + b[i] * (1 - t));
const ratio = (a: Rgb, b: Rgb) => {
	const [x, y] = [luminance(a), luminance(b)].sort((p, q) => q - p);
	return (x + 0.05) / (y + 0.05);
};

function toHsl([r, g, b]: Rgb): number[] {
	const [R, G, B] = [r / 255, g / 255, b / 255];
	const max = Math.max(R, G, B);
	const min = Math.min(R, G, B);
	const l = (max + min) / 2;
	if (max === min) return [0, 0, l * 100];
	const d = max - min;
	const s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
	const h = max === R ? (G - B) / d + (G < B ? 6 : 0) : max === G ? (B - R) / d + 2 : (R - G) / d + 4;
	return [h * 60, s * 100, l * 100];
}

function fromHsl([h, s, l]: number[]): Rgb {
	const S = s / 100;
	const L = l / 100;
	const k = (n: number) => (n + h / 30) % 12;
	const a = S * Math.min(L, 1 - L);
	const f = (n: number) => L - a * Math.max(-1, Math.min(k(n) - 3, Math.min(9 - k(n), 1)));
	return [f(0) * 255, f(8) * 255, f(4) * 255];
}

/** The background with its lightness moved by `dl` points (clamped to 0–100). */
const shift = (bg: Rgb, dl: number): Rgb => {
	const [h, s, l] = toHsl(bg);
	return fromHsl([h, s, Math.min(100, Math.max(0, l + dl))]);
};

/** Text mixed toward the first background, starting at `t` and raised until it reaches `min` contrast on every one.
 *  Each channel rounds toward the text, so the drawn colour never has less contrast than the one measured. */
function readable(text: Rgb, bgs: Rgb[], t: number, min: number): Rgb {
	let w = t;
	const at = (x: number) => mixRgb(text, bgs[0], x).map((v, i) => (text[i] < bgs[0][i] ? Math.floor(v) : Math.ceil(v)));
	let c = at(w);
	while (Math.min(...bgs.map((b) => ratio(c, b))) < min && w < 1) {
		w = Math.min(1, w + 0.05);
		c = at(w);
	}
	return c;
}

const STATUS = { light: { danger: [0xb4, 0x23, 0x18], warning: [0x7a, 0x52, 0x00] }, dark: { danger: [0xff, 0x8a, 0x7a], warning: [0xf2, 0xc2, 0x5b] } };
// D33 Warm ink (DSGN design/widget-warm, _src/derive.py): the default inks, and the deep fallbacks for when white
// doesn't reach 4.5:1 on an owner's deep. The defaults (panel/theme.ts, bubble-css.ts) = panelPalette(default Look).
const DEEP = { light: [0x1e, 0x1c, 0x18], dark: [0x30, 0x2d, 0x28] };
const INK = { light: [0x1e, 0x1c, 0x18], dark: [0xf4, 0xf1, 0xe8] };
const WHITE = [255, 255, 255];
/** The default Background (the cards), = contrast.ts COLOUR_DEFAULTS in the admin. */
const BG = { light: [0xfb, 0xf9, 0xf6], dark: [0x1f, 0x1d, 0x1a] };

/** Panel colours for one scheme from its Background (the cards) and Text, else the default ink that reads best on it.
 *  D33: the body and the sunken tiles are one step darker; muted text and control borders reach their targets on
 *  both card and body; deep (greeting header, avatar tile, number chips) follows the colours: the text in light, the
 *  background lifted in dark, or the Warm ink deep when white wouldn't read on it. */
export function panelPalette(bgRgb: Rgb, textRgb: Rgb | null, scheme: 'light' | 'dark'): Record<string, string> {
	const text = textRgb || (ratio(INK.light, bgRgb) >= ratio(INK.dark, bgRgb) ? INK.light : INK.dark);
	const body = shift(bgRgb, -4);
	let deep = scheme === 'light' ? text : shift(bgRgb, 6);
	if (ratio(WHITE, deep) < 4.5) deep = DEEP[scheme];
	return {
		surface: hex(bgRgb),
		'surface-body': hex(body),
		'surface-sunken': hex(body),
		'surface-hover': hex(mixRgb(text, bgRgb, 0.06)),
		border: hex(mixRgb(text, bgRgb, 0.14)),
		'border-control': hex(readable(text, [bgRgb, body], 0.45, 3)),
		ink: hex(text),
		'ink-muted': hex(readable(text, [bgRgb, body], 0.7, 4.5)),
		focus: hex(text),
		// Links take the owner's text colour (always readable on their background) and keep their underline.
		link: hex(text),
		'danger-bg': hex(mixRgb(STATUS[scheme].danger, bgRgb, 0.1)),
		'warning-bg': hex(mixRgb(STATUS[scheme].warning, bgRgb, 0.1)),
		// The visitor's message and the AI pill: a light tint of the text, like a hover.
		chip: hex(mixRgb(text, bgRgb, 0.1)),
		deep: hex(deep),
		'on-deep-muted': hex(readable(WHITE, [deep], 0.78, 4.5)),
	};
}

// J2 (JS audit): only #rrggbb, as the server stores; no var(), currentColor or color-mix() from a future source.
const okColor = (v: unknown): v is string => typeof v === 'string' && /^#[0-9a-f]{6}$/i.test(v) && CSS.supports('color', v);

const PALETTE_KEYS = ['surface', 'surface-body', 'surface-sunken', 'surface-hover', 'border', 'border-control', 'ink', 'ink-muted', 'focus', 'link', 'danger-bg', 'warning-bg', 'chip', 'deep', 'on-deep-muted'];

// 1.0 has one theme ("Soft", R3 decision 2): a stored or sent `theme` ("clean", "bold", "soft" or anything else) is
// ignored, so every site draws the same theme. The server keeps the stored value for a rollback.
export function applyBrand(host: HTMLElement, shadow: ShadowRoot, brand: Brand | null | undefined): void {
	if (!brand || typeof brand !== 'object') return;
	const set = (k: string, v: string) => host.style.setProperty(k, v);
	// `accent` is the plan's original single colour: treat it as the light-scheme colour.
	const light = okColor(brand.color_light) ? brand.color_light : okColor(brand.accent) ? brand.accent : null;
	const dark = okColor(brand.color_dark) ? brand.color_dark : null;
	for (const [scheme, c] of [['light', light], ['dark', dark]] as const) {
		const on = c ? onBrand(shadow, c) : null;
		if (!on) {
			for (const k of ['brand', 'on-brand', 'brand-hover']) host.style.removeProperty(`--flareo-${k}-${scheme}`);
			continue;
		}
		set(`--flareo-brand-${scheme}`, c!);
		set(`--flareo-on-brand-${scheme}`, on);
		// Hover moves away from the text colour, so the label's contrast only goes up.
		set(`--flareo-brand-hover-${scheme}`, `color-mix(in srgb,${c} 85%,${on === DARK_TEXT ? '#fff' : '#000'})`);
	}
	const off = (v: unknown) => (typeof v === 'number' && v >= 0 && v <= 200 ? Math.round(v) + 'px' : null);
	const x = off(brand.offset_x);
	const y = off(brand.offset_y);
	if (x) {
		set('--flareo-launcher-offset-x', x);
		// 0 docks the tab to the screen edge; more floats it as a full pill (widget-spec §1).
		host.toggleAttribute('data-float', x !== '0px');
	}
	if (y) set('--flareo-launcher-offset-y', y);
	if (brand.position === 'left' || brand.position === 'right') host.setAttribute('data-side', brand.position);
	// font: "inherit" uses the page's body font (already loaded, nothing downloaded); "system" the OS UI font.
	if (brand.font === 'system') set('--flareo-font', 'ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif');
	else if (brand.font === 'inherit') {
		const f = getComputedStyle(document.body).fontFamily;
		if (f && f.length < 300 && !/[;{}<>]/.test(f)) set('--flareo-font', f);
	}
}

/** Panel palette (#39 follow-up): only for a scheme the owner set, so sites without it keep the exact default
 *  values. Called by the panel chunk only (the launcher doesn't use these colours), to keep widget.js small. */
export function applyPalette(host: HTMLElement, shadow: ShadowRoot, brand: Brand | null | undefined): void {
	if (!brand || typeof brand !== 'object') return;
	const set = (k: string, v: string) => host.style.setProperty(k, v);
	for (const scheme of ['light', 'dark'] as const) {
		const bg = brand[`bg_${scheme}`];
		const tx = brand[`text_${scheme}`];
		// Only Text set: the default Background with it, as the Look table shows.
		const txRgb = okColor(tx) ? rgbOf(shadow, tx) : null;
		const bgRgb = okColor(bg) ? rgbOf(shadow, bg) : txRgb ? BG[scheme] : null;
		const pal = bgRgb ? panelPalette(bgRgb, txRgb, scheme) : null;
		for (const k of PALETTE_KEYS) {
			if (pal) set(`--flareo-${k}-${scheme}`, pal[k]);
			else host.style.removeProperty(`--flareo-${k}-${scheme}`);
		}
		// The bot's mark sits in the brand colour on the deep tile (avatar-themable.svg). An owner colour that doesn't
		// reach 3:1 on this scheme's deep (a dark brand) draws the mark in white instead.
		const c = scheme === 'light' ? (okColor(brand.color_light) ? brand.color_light : okColor(brand.accent) ? brand.accent : null) : okColor(brand.color_dark) ? brand.color_dark : null;
		const cRgb = c ? rgbOf(shadow, c) : null;
		const deep = pal ? rgbOf(shadow, pal.deep) : DEEP[scheme];
		if (cRgb && deep && ratio(cRgb, deep) < 3) set(`--flareo-mark-${scheme}`, '#FFFFFF');
		else host.style.removeProperty(`--flareo-mark-${scheme}`);
	}
}
