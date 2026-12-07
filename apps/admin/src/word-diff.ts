/**
 * A word-level diff for the change log (1.1.1): a find-and-replace shows the replaced words with a little
 * context, not the whole block markup. Tags and block comments count as one word each.
 */

export type Piece = { type: 'same' | 'del' | 'ins' | 'gap'; text: string };

/** Words, runs of spaces and whole tags/comments, so joining the tokens gives back the text. */
const tokens = ( s: string ): string[] => s.match( /<!--[\s\S]*?-->|<[^>]*>|\s+|[^\s<]+|</g ) ?? [];

/** Above this many cells (changed-middle tokens before × after), the middle shows as one del and one ins. */
const MAX_CELLS = 250_000;

/** Raw pieces: equal, deleted and inserted runs, in order. */
export function wordDiff( before: string, after: string ): Piece[] {
	const a = tokens( before );
	const b = tokens( after );
	let start = 0;
	while ( start < a.length && start < b.length && a[ start ] === b[ start ] ) start++;
	let endA = a.length;
	let endB = b.length;
	while ( endA > start && endB > start && a[ endA - 1 ] === b[ endB - 1 ] ) {
		endA--;
		endB--;
	}
	const out: Piece[] = [];
	const push = ( type: Piece[ 'type' ], text: string ) => {
		if ( ! text ) return;
		const last = out[ out.length - 1 ];
		if ( last && last.type === type ) last.text += text;
		else out.push( { type, text } );
	};
	push( 'same', a.slice( 0, start ).join( '' ) );
	const ma = a.slice( start, endA );
	const mb = b.slice( start, endB );
	if ( ma.length * mb.length > MAX_CELLS ) {
		push( 'del', ma.join( '' ) );
		push( 'ins', mb.join( '' ) );
	} else {
		// LCS table over the changed middle, then walk it front to back.
		const n = ma.length;
		const m = mb.length;
		const w = m + 1;
		const lcs = new Uint32Array( ( n + 1 ) * w );
		for ( let i = n - 1; i >= 0; i-- ) {
			for ( let j = m - 1; j >= 0; j-- ) {
				lcs[ i * w + j ] = ma[ i ] === mb[ j ] ? lcs[ ( i + 1 ) * w + j + 1 ] + 1 : Math.max( lcs[ ( i + 1 ) * w + j ], lcs[ i * w + j + 1 ] );
			}
		}
		let i = 0;
		let j = 0;
		while ( i < n && j < m ) {
			if ( ma[ i ] === mb[ j ] ) {
				push( 'same', ma[ i++ ] );
				j++;
			} else if ( lcs[ ( i + 1 ) * w + j ] >= lcs[ i * w + j + 1 ] ) push( 'del', ma[ i++ ] );
			else push( 'ins', mb[ j++ ] );
		}
		while ( i < n ) push( 'del', ma[ i++ ] );
		while ( j < m ) push( 'ins', mb[ j++ ] );
	}
	push( 'same', a.slice( endA ).join( '' ) );
	return absorbSpaces( out );
}

/**
 * Changes split only by spaces read better as one change: del "old words", ins "new text", not four
 * alternating pieces. The spaces go to both sides; a side that is only spaces is dropped.
 */
function absorbSpaces( pieces: Piece[] ): Piece[] {
	const out: Piece[] = [];
	for ( let k = 0; k < pieces.length; ) {
		if ( pieces[ k ].type === 'same' ) {
			out.push( { ...pieces[ k++ ] } );
			continue;
		}
		let del = '';
		let ins = '';
		while ( k < pieces.length ) {
			const p = pieces[ k ];
			if ( p.type === 'del' ) del += p.text;
			else if ( p.type === 'ins' ) ins += p.text;
			else if ( /^\s+$/.test( p.text ) && pieces[ k + 1 ] && pieces[ k + 1 ].type !== 'same' ) {
				del += p.text;
				ins += p.text;
			} else break;
			k++;
		}
		if ( del.trim() ) out.push( { type: 'del', text: del } );
		if ( ins.trim() ) out.push( { type: 'ins', text: ins } );
	}
	return out;
}

/**
 * Pieces to show: changes plus `context` characters on each side, with longer equal runs cut to a gap,
 * and at most `maxChanges` changed runs.
 */
export function diffForDisplay( before: string, after: string, context = 60, maxChanges = 20 ): Piece[] {
	const pieces = wordDiff( before, after );
	const out: Piece[] = [];
	let changes = 0;
	for ( let k = 0; k < pieces.length; k++ ) {
		const raw = pieces[ k ];
		// Context is for reading: block comments and tags go, spaces collapse. A changed tag still shows.
		const p = raw.type === 'same' ? { ...raw, text: raw.text.replace( /<!--[\s\S]*?-->|<[^>]*>/g, ' ' ).replace( /\s+/g, ' ' ) } : raw;
		if ( p.type !== 'same' ) {
			if ( changes >= maxChanges ) {
				out.push( { type: 'gap', text: '…' } );
				break;
			}
			changes++;
			out.push( p );
			continue;
		}
		const first = k === 0;
		const last = k === pieces.length - 1;
		const keepHead = first ? 0 : context;
		const keepTail = last ? 0 : context;
		if ( p.text.length <= keepHead + keepTail + 1 ) {
			out.push( p );
			continue;
		}
		if ( keepHead ) out.push( { type: 'same', text: cutEnd( p.text, keepHead ) } );
		out.push( { type: 'gap', text: '…' } );
		if ( keepTail ) out.push( { type: 'same', text: cutStart( p.text, keepTail ) } );
	}
	// A change-free value (should not happen) or a trailing gap alone: nothing to show.
	return out.some( ( p ) => p.type !== 'same' && p.type !== 'gap' ) ? out : [];
}

/** The first ~n characters, ending at a space when one is near. */
function cutEnd( s: string, n: number ): string {
	const cut = s.slice( 0, n );
	const sp = cut.lastIndexOf( ' ' );
	return sp > n / 2 ? cut.slice( 0, sp ) : cut;
}

/** The last ~n characters, starting at a space when one is near. */
function cutStart( s: string, n: number ): string {
	const cut = s.slice( -n );
	const sp = cut.indexOf( ' ' );
	return sp >= 0 && sp < n / 2 ? cut.slice( sp + 1 ) : cut;
}
