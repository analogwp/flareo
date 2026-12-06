/** WCAG relative luminance of a #rrggbb colour. */
function luminance( hex: string ): number {
	const n = parseInt( hex.slice( 1 ), 16 );
	const c = [ ( n >> 16 ) & 255, ( n >> 8 ) & 255, n & 255 ].map( ( v ) => {
		const s = v / 255;
		return s <= 0.03928 ? s / 12.92 : Math.pow( ( s + 0.055 ) / 1.055, 2.4 );
	} );
	return 0.2126 * c[ 0 ] + 0.7152 * c[ 1 ] + 0.0722 * c[ 2 ];
}

export function ratio( a: string, b: string ): number {
	const [ l1, l2 ] = [ luminance( a ), luminance( b ) ].sort( ( x, y ) => y - x );
	return ( l1 + 0.05 ) / ( l2 + 0.05 );
}

/**
 * The best contrast text on a brand colour gets, with the widget's two text colours
 * (midnight #141B3C or #FFFFFF, apps/widget color.ts). Under 4.5 the screen warns.
 */
export function onBrandContrast( brand: string ): number {
	if ( ! /^#[0-9a-fA-F]{6}$/.test( brand ) ) {
		return 21;
	}
	return Math.max( ratio( brand, EDGE ), ratio( brand, '#FFFFFF' ) );
}

/** The 1.5px midnight edge the chat box draws around every brand fill (1.0 design), and its dark text. D29: these mirror
 *  apps/widget, which keeps its 1.0 colours in 1.1 (ARCH: changing them would alter existing sites), so they stay navy
 *  here too; tests/no-navy.spec.ts allows this file only. */
export const EDGE = '#141B3C';

/** What the chat box shows when an owner hasn't picked colours: the one 1.0 theme, "Soft" (DSGN21000x's tokens,
 *  apps/widget panel/theme.ts and bubble-css.ts). Background is the cards' surface. */
export const COLOUR_DEFAULTS = {
	light: { bg: '#ffffff', text: '#141b3c', brand: '#ffc531' },
	dark: { bg: '#182046', text: '#eef0fa', brand: '#ffc531' },
} as const;

/** A brand fill stands out when the fill or its midnight edge reaches 3:1 on the background (WCAG 1.4.11). */
export function brandStandContrast( brand: string, bg: string ): number {
	return Math.max( pairContrast( brand, bg ), pairContrast( EDGE, bg ) );
}

/** Contrast of two #rrggbb colours; 21 when either isn't a full hex value (no warning). */
export function pairContrast( a: string, b: string ): number {
	const ok = ( v: string ) => /^#[0-9a-fA-F]{6}$/.test( v );
	return ok( a ) && ok( b ) ? ratio( a, b ) : 21;
}
