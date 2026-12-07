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
 * (ink #1E1C18 or #FFFFFF, apps/widget color.ts). Under 4.5 the screen warns.
 */
export function onBrandContrast( brand: string ): number {
	if ( ! /^#[0-9a-fA-F]{6}$/.test( brand ) ) {
		return 21;
	}
	return Math.max( ratio( brand, EDGE ), ratio( brand, '#FFFFFF' ) );
}

/** The 1.5px edge the chat box draws around every brand fill, and its dark text: D33 Warm ink (apps/widget color.ts). */
export const EDGE = '#1E1C18';

/** What the chat box shows when an owner hasn't picked colours (D33 Warm ink, DSGN design/widget-warm §2; apps/widget
 *  panel/theme.ts and bubble-css.ts). Background is the cards' surface. */
export const COLOUR_DEFAULTS = {
	light: { bg: '#fbf9f6', text: '#1e1c18', brand: '#ffc531' },
	dark: { bg: '#1f1d1a', text: '#f4f1e8', brand: '#ffc531' },
} as const;

/** A brand fill stands out when the fill or its ink edge reaches 3:1 on the background (WCAG 1.4.11). */
export function brandStandContrast( brand: string, bg: string ): number {
	return Math.max( pairContrast( brand, bg ), pairContrast( EDGE, bg ) );
}

/** Contrast of two #rrggbb colours; 21 when either isn't a full hex value (no warning). */
export function pairContrast( a: string, b: string ): number {
	const ok = ( v: string ) => /^#[0-9a-fA-F]{6}$/.test( v );
	return ok( a ) && ok( b ) ? ratio( a, b ) : 21;
}
