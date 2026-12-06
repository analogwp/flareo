/**
 * 1.1 D16: the one Select for Flareo's admin (no native <select> left on our screens). It looks like our text inputs;
 * past 8 options (or when a typed value is allowed) a search field sits on top of the open list. It filters label
 * and id anywhere, ignoring case and accents, and highlights the match. Model lists group by vendor and show the id
 * and context. Windowed past 100 rows (OpenRouter lists hundreds). WAI-ARIA: the trigger is a button that opens a
 * listbox; the search field is a combobox over it (aria-activedescendant), with the result count in a live region.
 * ≤ 600 px the list is a bottom sheet (CSS). No dependency.
 */
import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';

export interface SelectOption {
	value: string;
	label: string;
	/** A model's id, shown muted under the label (and searched). */
	id?: string;
	/** Context size, price… shown at the right. */
	meta?: string;
	/** Vendor or other heading; options without one go under "Other" when any option has one. */
	group?: string;
	disabled?: boolean;
}

interface Props {
	id: string;
	value: string;
	options: SelectOption[];
	onChange: ( value: string ) => void;
	/** The field's name, for the search field ("Search {label}") and the list. A <label htmlFor={ id }> still labels the trigger. */
	label: string;
	/** When there is no visible <label htmlFor>. */
	ariaLabel?: string;
	describedBy?: string;
	invalid?: boolean;
	disabled?: boolean;
	placeholder?: string;
	/** "Search models…" for model lists. */
	searchPlaceholder?: string;
	/** OpenAI-compatible model ids: the last row offers the typed text. */
	allowCustom?: boolean;
	width?: 'wide' | 'narrow';
	className?: string;
}

const SEARCH_FROM = 8;
const WINDOW_FROM = 100;
const ROW = 36;
const ROW_TALL = 52;
const HEAD = 30;
const VIEW = 320;

/** Lowercased, accents off: "Café" → "cafe". */
const fold = ( s: string ) => s.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase();

/** The text with the first folded match of q marked. */
function mark( text: string, q: string ): ReactNode {
	if ( ! q ) return text;
	// Fold char by char so the match maps back to the original text (accents drop out, lengths stay per char).
	const map: number[] = [];
	let folded = '';
	for ( let i = 0; i < text.length; i++ ) {
		const f = fold( text[ i ] );
		for ( let k = 0; k < f.length; k++ ) map.push( i );
		folded += f;
	}
	const at = folded.indexOf( q );
	if ( at < 0 ) return text;
	const start = map[ at ];
	const end = ( map[ at + q.length - 1 ] ?? text.length - 1 ) + 1;
	return (
		<>
			{ text.slice( 0, start ) }
			<mark className="select__match">{ text.slice( start, end ) }</mark>
			{ text.slice( end ) }
		</>
	);
}

/** "128K context", "1M context". */
export function contextNote( tokens?: number ): string {
	if ( ! tokens ) return '';
	return tokens >= 1e6
		? /* translators: %s: millions of tokens. */ sprintf( __( '%sM context', 'flareo' ), String( Math.round( tokens / 1e5 ) / 10 ) )
		: /* translators: %s: thousands of tokens. */ sprintf( __( '%sK context', 'flareo' ), String( Math.round( tokens / 1e3 ) ) );
}

type Row = { kind: 'head'; label: string } | { kind: 'opt'; opt: SelectOption; i: number } | { kind: 'custom'; value: string };

export function Select( { id, value, options, onChange, label, ariaLabel, describedBy, invalid, disabled, placeholder, searchPlaceholder, allowCustom, width, className = '' }: Props ) {
	const uid = useId();
	const listId = `${ uid }-list`;
	const [ open, setOpen ] = useState( false );
	const [ query, setQuery ] = useState( '' );
	const [ active, setActive ] = useState( -1 );
	const [ up, setUp ] = useState( false );
	const [ top, setTop ] = useState( 0 );
	const trigger = useRef< HTMLButtonElement >( null );
	const box = useRef< HTMLDivElement >( null );
	const list = useRef< HTMLDivElement >( null );
	const search = useRef< HTMLInputElement >( null );
	const typed = useRef( { text: '', at: 0 } );
	const searchable = options.length > SEARCH_FROM || !! allowCustom;
	const tall = options.some( ( o ) => o.id || o.meta );

	const keys = useMemo( () => options.map( ( o ) => fold( `${ o.label } ${ o.id ?? '' } ${ o.value }` ) ), [ options ] );
	const q = fold( query.trim() );
	const custom = allowCustom && query.trim() && ! options.some( ( o ) => o.value === query.trim() ) ? query.trim() : '';
	// The rows: group heads (when any option has a group), the matching options, then the typed value.
	const rows = useMemo( () => {
		const hits = options.map( ( opt, i ) => ( { opt, i } ) ).filter( ( { i } ) => ! q || keys[ i ].includes( q ) );
		const out: Row[] = [];
		if ( options.some( ( o ) => o.group ) ) {
			const groups = new Map< string, typeof hits >();
			const other = __( 'Other', 'flareo' );
			for ( const h of hits ) {
				const g = h.opt.group || other;
				groups.set( g, [ ...( groups.get( g ) ?? [] ), h ] );
			}
			for ( const [ g, items ] of groups ) {
				out.push( { kind: 'head', label: g } );
				for ( const h of items ) out.push( { kind: 'opt', ...h } );
			}
		} else {
			for ( const h of hits ) out.push( { kind: 'opt', ...h } );
		}
		if ( custom ) out.push( { kind: 'custom', value: custom } );
		return out;
	}, [ options, keys, q, custom ] );
	const picks = useMemo( () => rows.map( ( r, k ) => ( r.kind === 'head' || ( r.kind === 'opt' && r.opt.disabled ) ? -1 : k ) ).filter( ( k ) => k >= 0 ), [ rows ] );
	const hitCount = rows.filter( ( r ) => r.kind === 'opt' ).length;

	// Row offsets, for windowing and scrolling the active row into view.
	const height = ( r: Row ) => ( r.kind === 'head' ? HEAD : tall && r.kind === 'opt' ? ROW_TALL : ROW );
	const offsets = useMemo( () => {
		const o = [ 0 ];
		for ( const r of rows ) o.push( o[ o.length - 1 ] + height( r ) );
		return o;
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ rows, tall ] );
	const total = offsets[ offsets.length - 1 ];
	const windowed = rows.length > WINDOW_FROM;
	let first = 0;
	let last = rows.length;
	if ( windowed ) {
		while ( first < rows.length && offsets[ first + 1 ] < top - VIEW ) first++;
		last = first;
		while ( last < rows.length && offsets[ last ] < top + VIEW * 2 ) last++;
	}

	const selectedRow = rows.findIndex( ( r ) => r.kind === 'opt' && r.opt.value === value );
	const show = ( k: number ) => {
		const el = list.current;
		if ( ! el || k < 0 ) return;
		if ( offsets[ k ] < el.scrollTop ) el.scrollTop = offsets[ k ] - ( k > 0 && rows[ k - 1 ].kind === 'head' ? HEAD : 0 );
		else if ( offsets[ k + 1 ] > el.scrollTop + el.clientHeight ) el.scrollTop = offsets[ k + 1 ] - el.clientHeight;
		setTop( el.scrollTop );
	};
	const openList = () => {
		if ( disabled ) return;
		const r = trigger.current?.getBoundingClientRect();
		setUp( !! r && window.innerHeight - r.bottom < VIEW + 60 && r.top > window.innerHeight - r.bottom );
		setQuery( '' );
		setOpen( true );
	};
	const close = ( focus = true ) => {
		setOpen( false );
		setQuery( '' );
		if ( focus ) trigger.current?.focus();
	};
	const choose = ( r: Row | undefined ) => {
		if ( ! r || r.kind === 'head' || ( r.kind === 'opt' && r.opt.disabled ) ) return;
		onChange( r.kind === 'custom' ? r.value : r.opt.value );
		close();
	};

	// On open: focus the search field (or the list) and show the chosen row.
	useLayoutEffect( () => {
		if ( ! open ) return;
		const k = selectedRow >= 0 ? selectedRow : picks[ 0 ] ?? -1;
		setActive( k );
		( searchable ? search.current : list.current )?.focus();
		show( k );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );
	// A new search starts at the first match.
	useEffect( () => {
		if ( ! open ) return;
		setActive( picks[ 0 ] ?? -1 );
		if ( list.current ) list.current.scrollTop = 0;
		setTop( 0 );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ q ] );
	// A click outside closes it, focus stays where the click went.
	useEffect( () => {
		if ( ! open ) return;
		const away = ( e: MouseEvent ) => ! box.current?.contains( e.target as Node ) && close( false );
		document.addEventListener( 'mousedown', away );
		return () => document.removeEventListener( 'mousedown', away );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const move = ( to: number ) => {
		if ( ! picks.length ) return;
		const k = picks[ Math.max( 0, Math.min( picks.length - 1, to ) ) ];
		setActive( k );
		show( k );
	};
	const onListKey = ( e: KeyboardEvent ) => {
		const at = picks.indexOf( active );
		const page = Math.max( 1, Math.floor( VIEW / ( tall ? ROW_TALL : ROW ) ) - 1 );
		const step: Record< string, () => void > = {
			ArrowDown: () => move( at + 1 ),
			ArrowUp: () => move( at - 1 ),
			PageDown: () => move( at + page ),
			PageUp: () => move( at - page ),
			Enter: () => choose( rows[ active ] ),
			Escape: () => close(),
			Tab: () => close( false ),
			// In the search field, Home/End move the caret.
			...( searchable ? {} : { Home: () => move( 0 ), End: () => move( picks.length - 1 ), ' ': () => choose( rows[ active ] ) } ),
		};
		const fn = step[ e.key ];
		if ( ! fn ) return;
		if ( e.key !== 'Tab' ) e.preventDefault();
		fn();
	};
	// Closed: arrows, Enter, Space open it; letters pick the next option starting with them, like a native select.
	const onTriggerKey = ( e: KeyboardEvent ) => {
		if ( [ 'ArrowDown', 'ArrowUp', 'Enter', ' ' ].includes( e.key ) ) {
			e.preventDefault();
			openList();
			return;
		}
		if ( e.key.length !== 1 || e.ctrlKey || e.metaKey || e.altKey ) return;
		const now = Date.now();
		typed.current = { text: ( now - typed.current.at < 600 ? typed.current.text : '' ) + fold( e.key ), at: now };
		const from = options.findIndex( ( o ) => o.value === value );
		const order = [ ...options.slice( from + 1 ), ...options.slice( 0, from + 1 ) ];
		const hit = order.find( ( o ) => ! o.disabled && fold( o.label ).startsWith( typed.current.text ) ) ?? options.find( ( o ) => ! o.disabled && fold( o.label ).startsWith( typed.current.text ) );
		if ( hit && hit.value !== value ) onChange( hit.value );
	};

	const current = options.find( ( o ) => o.value === value );
	const optId = ( k: number ) => `${ uid }-o${ k }`;
	const count = hitCount
		? /* translators: %s: number of results. */ sprintf( _n( '%s result', '%s results', hitCount, 'flareo' ), String( hitCount ) )
		: __( 'No matches', 'flareo' );

	return (
		<div ref={ box } className={ `select${ width ? ` select--${ width }` : '' }${ open ? ' is-open' : '' } ${ className }`.trim() }>
			<button
				ref={ trigger }
				id={ id }
				type="button"
				className="select__trigger"
				aria-haspopup="listbox"
				aria-expanded={ open }
				aria-controls={ open ? listId : undefined }
				aria-label={ ariaLabel }
				aria-describedby={ describedBy }
				aria-invalid={ invalid || undefined }
				disabled={ disabled }
				data-value={ value }
				onClick={ () => ( open ? close() : openList() ) }
				onKeyDown={ onTriggerKey }
			>
				<span className={ `select__value${ current || value ? '' : ' is-placeholder' }` }>{ current?.label ?? ( value || placeholder || '' ) }</span>
				<span className="select__chevron" aria-hidden="true" />
			</button>
			{ open && (
				<>
					<div className="select__scrim" aria-hidden="true" onMouseDown={ () => close() } />
					<div className={ `select__popover${ up ? ' select__popover--up' : '' }` }>
						{ searchable && (
							<div className="select__search-row">
								<input
									ref={ search }
									className="select__search"
									type="text"
									role="combobox"
									autoComplete="off"
									spellCheck={ false }
									aria-autocomplete="list"
									aria-expanded="true"
									aria-controls={ listId }
									aria-activedescendant={ active >= 0 ? optId( active ) : undefined }
									/* translators: %s: the field's name, e.g. "Model". */
									aria-label={ sprintf( __( 'Search %s', 'flareo' ), label ) }
									placeholder={ searchPlaceholder ?? __( 'Search…', 'flareo' ) }
									value={ query }
									onChange={ ( e ) => setQuery( e.target.value ) }
									onKeyDown={ onListKey }
								/>
								<span className="screen-reader-text" role="status" aria-live="polite">
									{ query ? count : '' }
								</span>
							</div>
						) }
						<div
							ref={ list }
							id={ listId }
							className="select__list"
							role="listbox"
							aria-label={ label }
							tabIndex={ searchable ? -1 : 0 }
							aria-activedescendant={ ! searchable && active >= 0 ? optId( active ) : undefined }
							onKeyDown={ searchable ? undefined : onListKey }
							onScroll={ ( e ) => windowed && setTop( ( e.target as HTMLDivElement ).scrollTop ) }
						>
							<div style={ windowed ? { height: total, position: 'relative' } : undefined }>
								{ windowed && <div style={ { height: offsets[ first ] } } aria-hidden="true" /> }
								{ rows.slice( first, last ).map( ( r, n ) => {
									const k = first + n;
									if ( r.kind === 'head' ) {
										return (
											<div key={ `h${ r.label }` } className="select__group" role="presentation">
												{ r.label }
											</div>
										);
									}
									const sel = r.kind === 'opt' && r.opt.value === value;
									return (
										<div
											key={ r.kind === 'opt' ? `o${ r.i }` : 'custom' }
											id={ optId( k ) }
											role="option"
											className={ `select__option${ r.kind === 'custom' ? ' select__custom' : '' }${ k === active ? ' is-active' : '' }${ tall ? ' select__option--tall' : '' }` }
											aria-selected={ sel }
											aria-disabled={ r.kind === 'opt' && r.opt.disabled ? true : undefined }
											/* translators: %s: a model id the user typed. */
											aria-label={ r.kind === 'custom' ? sprintf( __( 'Use model ID “%s”', 'flareo' ), r.value ) : undefined }
											onMouseDown={ ( e ) => e.preventDefault() }
											onMouseMove={ () => k !== active && picks.includes( k ) && setActive( k ) }
											onClick={ () => choose( r ) }
										>
											{ r.kind === 'custom' ? (
												<span className="select__label">{ /* translators: %s: a model id the user typed. */ sprintf( __( 'Use “%s”', 'flareo' ), r.value ) }</span>
											) : (
												<>
													<span className="select__text">
														<span className="select__label">{ mark( r.opt.label, q ) }</span>
														{ r.opt.id && r.opt.id !== r.opt.label && <span className="select__id">{ mark( r.opt.id, q ) }</span> }
													</span>
													{ r.opt.meta && <span className="select__meta">{ r.opt.meta }</span> }
												</>
											) }
										</div>
									);
								} ) }
							</div>
							{ ! hitCount && ! custom && (
								<div className="select__empty" role="presentation">
									{ __( 'No matches', 'flareo' ) }
								</div>
							) }
						</div>
					</div>
				</>
			) }
		</div>
	);
}

/** Model options: label, id, "128K context · $1/$4", grouped by vendor for "vendor/model" ids (OpenRouter). */
export function modelOptions( models: { id: string; label?: string; context?: number; note?: string }[] ): SelectOption[] {
	const grouped = models.filter( ( m ) => m.id.includes( '/' ) ).length > models.length / 2;
	return models.map( ( m ) => ( {
		value: m.id,
		label: m.label || m.id,
		id: m.id,
		meta: [ contextNote( m.context ), m.note ?? '' ].filter( Boolean ).join( ' · ' ),
		group: grouped && m.id.includes( '/' ) ? m.id.split( '/' )[ 0 ] : undefined,
	} ) );
}
