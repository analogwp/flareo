/**
 * D36 (DSGN design/skills-rules §2; SMM 21 §2; WPD #129): Context → Rules. One card: the size meter (rules that are on,
 * ≤ 6,000 characters, drafts counted as you type), the rules in order (grip · switch · text · delete) and Add rule.
 * Everything saves per item. A change that would go over the total is refused under its own row, never page-wide.
 * Reorder: drag the grip, or Space/Enter on it, the arrow keys, then Enter (Esc puts it back); the order saves on drop.
 */
import { useEffect, useRef, useState, type KeyboardEvent, type PointerEvent } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { del, get, post, put } from '../api';
import { Icon, LoadError, Notice, SkeletonRows, showToast } from '../ui';
import { actFailed, chars, code, Confirm, editFailed, Switch } from './common';

interface Rule {
	id: number;
	text: string;
	enabled: boolean;
}
interface RulesState {
	items: Rule[];
	total: number;
	max_total: number;
	max_text: number;
}
const MAX_RULES = 200;
const NEW = 0;
/** SMM 21 §2: placeholders only, never saved. */
const examples = () => [
	__( 'Write in plain, friendly English. Short sentences, no jargon.', 'flareo' ),
	__( 'Never publish anything without asking me first. Save new content as a draft.', 'flareo' ),
	__( 'Use British spelling, and call our customers “members”, not “users”.', 'flareo' ),
];
/** Focus by id once the element is in the page (a render after an await can land a few frames later). */
const focus = ( id: string, tries = 10 ): void => {
	requestAnimationFrame( () => {
		const el = document.getElementById( id );
		if ( el ) el.focus();
		else if ( tries ) focus( id, tries - 1 );
	} );
};

export function RulesTab() {
	const [ st, setSt ] = useState< RulesState | null >( null );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ drafts, setDrafts ] = useState< Record< number, string > >( {} );
	const [ fresh, setFresh ] = useState< { text: string; enabled: boolean } | null >( null );
	const [ errs, setErrs ] = useState< Record< number, string > >( {} );
	const [ grab, setGrab ] = useState< { id: number; from: Rule[] } | null >( null );
	const [ said, setSaid ] = useState( '' );
	const [ gone, setGone ] = useState< Rule | null >( null );
	const [ adds, setAdds ] = useState( 0 );
	const list = useRef< HTMLOListElement >( null );

	useEffect( () => {
		get< RulesState >( '/admin/rules' ).then( setSt, ( e ) => setError( e?.message || __( 'Something went wrong.', 'flareo' ) ) );
	}, [ attempt ] );

	if ( error || ! st ) {
		return (
			<section className="card sr-card" aria-labelledby="flareo-tab-title">
				<div className="rules__meter">
					{ error ? (
						<LoadError
							message={ /* translators: %s: error message. */ sprintf( __( 'The rules did not load: %s', 'flareo' ), error ) }
							onRetry={ () => {
								setError( '' );
								setAttempt( ( n ) => n + 1 );
							} }
						/>
					) : (
						<SkeletonRows label={ __( 'Loading rules', 'flareo' ) } />
					) }
				</div>
			</section>
		);
	}

	const max = st.max_total;
	const items = st.items;
	const textOf = ( r: Rule ) => drafts[ r.id ] ?? r.text;
	/** The enabled total with these changes (drafts count, as the owner types). */
	const used = ( list2: Rule[] = items, extra = fresh?.enabled ? chars( fresh.text ) : 0 ) => list2.filter( ( r ) => r.enabled ).reduce( ( n, r ) => n + chars( textOf( r ) ), extra );
	const now = used();
	const near = now >= max * 0.9;
	const overText = __( 'Rules that are on can\'t be longer than 6,000 characters in total. Shorten a rule or turn one off.', 'flareo' );
	const tooLong = __( 'A rule can be up to 1,000 characters.', 'flareo' );
	const setErr = ( id: number, m: string ) => setErrs( ( e ) => ( { ...e, [ id ]: m } ) );
	const swap = ( r: Rule ) => setSt( ( s ) => s && { ...s, items: s.items.map( ( x ) => ( x.id === r.id ? r : x ) ) } );
	const full = items.length >= MAX_RULES;

	const toggle = async ( r: Rule, on: boolean ) => {
		setErr( r.id, '' );
		if ( on && used( items.map( ( x ) => ( x.id === r.id ? { ...x, enabled: true } : x ) ) ) > max ) return setErr( r.id, overText );
		swap( { ...r, enabled: on } );
		try {
			const out = await put< Rule & { total: number } >( `/admin/rules/${ r.id }`, { enabled: on } );
			swap( { id: out.id, text: out.text, enabled: out.enabled } );
		} catch ( e ) {
			swap( r );
			if ( code( e ) === 'rules_total' ) setErr( r.id, overText );
			else actFailed( e );
		}
	};
	const saveText = async ( r: Rule ) => {
		try {
			const out = await put< Rule >( `/admin/rules/${ r.id }`, { text: textOf( r ) } );
			swap( { id: out.id, text: out.text, enabled: out.enabled } );
			setDrafts( ( d ) => {
				const { [ r.id ]: _, ...rest } = d;
				return rest;
			} );
			showToast( __( 'Rule saved.', 'flareo' ) );
		} catch ( e ) {
			if ( code( e ) === 'rules_total' ) setErr( r.id, overText );
			else editFailed( e );
		}
	};
	const saveNew = async () => {
		if ( ! fresh?.text.trim() ) return;
		try {
			const out = await post< Rule >( '/admin/rules', fresh );
			setSt( ( s ) => s && { ...s, items: [ ...s.items, { id: out.id, text: out.text, enabled: out.enabled } ] } );
			setFresh( null );
			showToast( __( 'Rule saved.', 'flareo' ) );
			focus( `flareo-rule-text-${ out.id }` );
		} catch ( e ) {
			if ( code( e ) === 'rules_total' ) setErr( NEW, overText );
			else editFailed( e );
		}
	};
	const add = () => {
		if ( full ) return focus( 'flareo-rules-limit' );
		setAdds( ( n ) => n + 1 );
		setFresh( { text: '', enabled: true } );
		focus( 'flareo-rule-text-0' );
	};
	const remove = async ( r: Rule ) => {
		setGone( null );
		const next = items[ items.indexOf( r ) + 1 ];
		try {
			await del( `/admin/rules/${ r.id }` );
			setSt( ( s ) => s && { ...s, items: s.items.filter( ( x ) => x.id !== r.id ) } );
			focus( next ? `flareo-rule-grip-${ next.id }` : 'flareo-rule-add' );
		} catch ( e ) {
			actFailed( e );
		}
	};
	const saveOrder = async ( next: Rule[], before: Rule[] ) => {
		if ( next.map( ( r ) => r.id ).join() === before.map( ( r ) => r.id ).join() ) return;
		try {
			await put( '/admin/rules/order', { ids: next.map( ( r ) => r.id ) } );
		} catch ( e ) {
			setSt( ( s ) => s && { ...s, items: before } );
			actFailed( e );
		}
	};
	const move = ( id: number, to: number ) => {
		const from = items.findIndex( ( r ) => r.id === id );
		if ( to < 0 || to >= items.length || to === from ) return items;
		const next = [ ...items ];
		next.splice( to, 0, ...next.splice( from, 1 ) );
		setSt( { ...st, items: next } );
		/* translators: 1: new position, 2: number of rules. */
		setSaid( sprintf( __( 'Rule moved to position %1$s of %2$s.', 'flareo' ), String( to + 1 ), String( next.length ) ) );
		focus( `flareo-rule-grip-${ id }` );
		return next;
	};
	const onKey = ( e: KeyboardEvent, r: Rule, i: number ) => {
		if ( ! grab ) {
			if ( e.key === ' ' || e.key === 'Enter' ) {
				e.preventDefault();
				setGrab( { id: r.id, from: items } );
			}
			return;
		}
		if ( e.key === 'ArrowUp' || e.key === 'ArrowDown' ) {
			e.preventDefault();
			move( r.id, i + ( e.key === 'ArrowUp' ? -1 : 1 ) );
		} else if ( e.key === 'Enter' || e.key === ' ' ) {
			e.preventDefault();
			setGrab( null );
			saveOrder( items, grab.from );
		} else if ( e.key === 'Escape' ) {
			e.preventDefault();
			setSt( { ...st, items: grab.from } );
			setGrab( null );
			focus( `flareo-rule-grip-${ r.id }` );
		}
	};
	/** Mouse and touch: the row follows the pointer over the other rows' middles; the order saves on release. */
	const onDown = ( e: PointerEvent< HTMLButtonElement >, r: Rule ) => {
		if ( e.button !== 0 ) return;
		e.preventDefault();
		const before = items;
		let order = items;
		setGrab( { id: r.id, from: before } );
		// On the window, not captured by the grip: React moves the row in the DOM as it follows, which drops a capture.
		const onMove = ( ev: globalThis.PointerEvent ) => {
			const rows = [ ...( list.current?.children ?? [] ) ] as HTMLElement[];
			const to = rows.filter( ( row ) => row.getBoundingClientRect().top + row.offsetHeight / 2 < ev.clientY ).length;
			const from = order.findIndex( ( x ) => x.id === r.id );
			const target = Math.min( to > from ? to - 1 : to, order.length - 1 );
			if ( target !== from ) {
				order = [ ...order ];
				order.splice( target, 0, ...order.splice( from, 1 ) );
				setSt( ( s ) => s && { ...s, items: order } );
			}
		};
		const onUp = () => {
			removeEventListener( 'pointermove', onMove );
			removeEventListener( 'pointerup', onUp );
			removeEventListener( 'pointercancel', onUp );
			setGrab( null );
			saveOrder( order, before );
		};
		addEventListener( 'pointermove', onMove );
		addEventListener( 'pointerup', onUp );
		addEventListener( 'pointercancel', onUp );
	};

	const row = ( r: Rule | null, i: number ) => {
		const id = r ? r.id : NEW;
		const n = i + 1;
		const text = r ? textOf( r ) : fresh!.text;
		const on = r ? r.enabled : fresh!.enabled;
		const edited = ! r || text !== r.text;
		const over = on && edited && now > max;
		const held = grab?.id === id;
		const err = errs[ id ] || ( over ? overText : '' );
		return (
			<li key={ id } className={ `rrow${ on ? '' : ' rrow--off' }${ held ? ' rrow--grabbed' : '' }` } data-rule={ id }>
				{ r ? (
					<button
						type="button"
						id={ `flareo-rule-grip-${ id }` }
						className="rrow__grip"
						/* translators: %s: rule number. */
						aria-label={ sprintf( __( 'Move rule %s', 'flareo' ), String( n ) ) }
						aria-describedby="flareo-rule-move-hint"
						aria-pressed={ held }
						onKeyDown={ ( e ) => onKey( e, r, i ) }
						onPointerDown={ ( e ) => onDown( e, r ) }
					>
						<Icon name="grip-vertical" />
					</button>
				) : (
					<span />
				) }
				{ /* translators: %s: rule number. */ }
				<Switch label={ sprintf( __( 'Use rule %s', 'flareo' ), String( n ) ) } checked={ on } onChange={ ( v ) => ( r ? toggle( r, v ) : ( setFresh( { ...fresh!, enabled: v } ), setErr( NEW, '' ) ) ) } />
				<textarea
					id={ `flareo-rule-text-${ id }` }
					className="field__textarea rrow__text"
					/* translators: %s: rule number. */
					aria-label={ sprintf( __( 'Rule %s', 'flareo' ), String( n ) ) }
					maxLength={ st.max_text }
					rows={ Math.max( 1, text.split( '\n' ).length ) }
					placeholder={ r ? undefined : examples()[ adds % 3 ] }
					value={ text }
					aria-invalid={ !! err || undefined }
					aria-describedby={ err ? `flareo-rule-err-${ id }` : undefined }
					onPaste={ ( e ) => {
						const t = e.currentTarget;
						if ( chars( t.value ) - ( t.selectionEnd - t.selectionStart ) + chars( e.clipboardData.getData( 'text' ) ) > st.max_text ) setErr( id, tooLong );
					} }
					onChange={ ( e ) => {
						setErr( id, '' );
						if ( r ) setDrafts( ( d ) => ( { ...d, [ r.id ]: e.target.value } ) );
						else setFresh( { ...fresh!, text: e.target.value } );
					} }
				/>
				<button
					type="button"
					className="app-notice__dismiss"
					/* translators: %s: rule number. */
					aria-label={ sprintf( __( 'Delete rule %s', 'flareo' ), String( n ) ) }
					onClick={ () => ( r ? setGone( r ) : ( setFresh( null ), setErr( NEW, '' ), focus( 'flareo-rule-add' ) ) ) }
				>
					<Icon name="x" />
				</button>
				{ held && <p className="rrow__edit field__hint">{ __( 'Use the arrow keys to move it, then Enter.', 'flareo' ) }</p> }
				{ edited && (
					<div className="rrow__edit">
						<button type="button" className="button button--primary button--small" aria-disabled={ over || ! text.trim() || undefined } onClick={ () => ! over && text.trim() && ( r ? saveText( r ) : saveNew() ) }>
							{ __( 'Save', 'flareo' ) }
						</button>
						<button
							type="button"
							className="button button--small"
							onClick={ () => {
								setErr( id, '' );
								if ( r ) {
									setDrafts( ( { [ r.id ]: _, ...rest } ) => rest );
								} else {
									setFresh( null );
									focus( 'flareo-rule-add' );
								}
							} }
						>
							{ __( 'Cancel', 'flareo' ) }
						</button>
						<span className="sr-count field__hint" style={ { marginInlineStart: 'auto' } }>{ `${ chars( text ).toLocaleString() } / ${ st.max_text.toLocaleString() }` }</span>
					</div>
				) }
				{ err && (
					<p className="rrow__edit field__message field__message--error" id={ `flareo-rule-err-${ id }` } role="alert">
						{ err }
					</p>
				) }
			</li>
		);
	};

	const empty = ! items.length && ! fresh;
	return (
		<section className="card sr-card" aria-labelledby="flareo-tab-title">
			<div className="rules__meter">
				<div className={ `progress${ near ? ' progress--warning' : '' }` }>
					<div className="progress__head">
						<span className="progress__label" id="flareo-rules-meter">
							{ /* translators: 1: characters used, 2: the limit (6,000). */ sprintf( __( '%1$s of %2$s characters used by rules that are on', 'flareo' ), now.toLocaleString(), max.toLocaleString() ) }
						</span>
					</div>
					<div className="progress__track" role="meter" aria-labelledby="flareo-rules-meter" aria-valuemin={ 0 } aria-valuemax={ max } aria-valuenow={ Math.min( now, max ) }>
						<div className="progress__bar" style={ { [ '--fill' as string ]: `${ Math.min( 100, ( now / max ) * 100 ) }%` } } />
					</div>
					{ near && <p className="field__message field__message--warning">{ __( 'Almost full. Shorten a rule or turn one off.', 'flareo' ) }</p> }
				</div>
			</div>
			{ empty ? (
				<>
					<div className="empty-state">
						<span className="empty-state__icon" aria-hidden="true">
							<Icon name="circle-check" size="md" />
						</span>
						<h3 className="empty-state__title">{ __( 'No rules yet', 'flareo' ) }</h3>
						<p className="empty-state__description">{ __( 'Rules are sent to every connected AI app, every time. Use them for things that always apply, like your tone or words to avoid.', 'flareo' ) }</p>
					</div>
					<FirstRule placeholder={ examples()[ adds % 3 ] } max={ st.max_text } onAdd={ async ( text ) => {
						try {
							const out = await post< Rule >( '/admin/rules', { text, enabled: true } );
							setSt( { ...st, items: [ { id: out.id, text: out.text, enabled: out.enabled } ] } );
							setAdds( ( n ) => n + 1 );
							showToast( __( 'Rule saved.', 'flareo' ) );
							focus( `flareo-rule-text-${ out.id }` );
							return true;
						} catch ( e ) {
							editFailed( e );
							return false;
						}
					} } />
				</>
			) : (
				<>
					<ol className="sr-list" ref={ list }>
						{ items.map( ( r, i ) => row( r, i ) ) }
						{ fresh && row( null, items.length ) }
					</ol>
					<div className="sr-foot">
						{ ! fresh && (
							<button type="button" id="flareo-rule-add" className="button" aria-disabled={ full || undefined } onClick={ add }>
								<Icon name="plus" />
								{ __( 'Add rule', 'flareo' ) }
							</button>
						) }
						<span>{ __( 'Apps read rules from top to bottom.', 'flareo' ) }</span>
						{ full && (
							<div id="flareo-rules-limit" tabIndex={ -1 }>
								<Notice kind="warning">{ __( 'You have 200 rules, the most a site can have. Delete one to add another.', 'flareo' ) }</Notice>
							</div>
						) }
					</div>
				</>
			) }
			<span id="flareo-rule-move-hint" className="screen-reader-text">
				{ __( 'Use the arrow keys to move it, then Enter.', 'flareo' ) }
			</span>
			<p className="screen-reader-text" aria-live="polite">
				{ said }
			</p>
			{ gone && (
				<Confirm title={ __( 'Delete this rule?', 'flareo' ) } action={ __( 'Delete', 'flareo' ) } onCancel={ () => setGone( null ) } onConfirm={ () => remove( gone ) }>
					{ __( 'Apps stop following it right away.', 'flareo' ) }
				</Confirm>
			) }
		</section>
	);
}

/** The empty list's own Add rule field (DSGN §2 Add rule, empty). */
function FirstRule( { placeholder, max, onAdd }: { placeholder: string; max: number; onAdd: ( text: string ) => Promise< boolean > } ) {
	const [ text, setText ] = useState( '' );
	const ok = text.trim() !== '';
	return (
		<div className="sr-foot">
			<div className="field" style={ { flex: '1 1 100%' } }>
				<label className="field__label" htmlFor="flareo-rule-first">
					{ __( 'Add rule', 'flareo' ) }
				</label>
				<textarea id="flareo-rule-first" className="field__textarea" rows={ 2 } maxLength={ max } placeholder={ placeholder } value={ text } aria-describedby="flareo-rule-first-hint" onChange={ ( e ) => setText( e.target.value ) } />
				<div className="sr-meta field__hint">
					<span id="flareo-rule-first-hint">{ __( 'Write one rule. Keep it short and specific.', 'flareo' ) }</span>
					<span className="sr-count">{ `${ chars( text ).toLocaleString() } / ${ max.toLocaleString() }` }</span>
				</div>
			</div>
			<button type="button" id="flareo-rule-add" className="button button--primary" aria-disabled={ ! ok || undefined } onClick={ async () => ok && ( await onAdd( text.trim() ) ) && setText( '' ) }>
				<Icon name="plus" />
				{ __( 'Add rule', 'flareo' ) }
			</button>
		</div>
	);
}
