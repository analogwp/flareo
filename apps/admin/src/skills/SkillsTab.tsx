/**
 * D36 (DSGN design/skills-rules §1; SMM 21 §1; WPD #129): Context → Skills. One card: search and Add skill, then the
 * skills by name in the D27 row pattern with a switch in front. A row opens its editor in place (one at a time; a
 * changed editor asks before it closes). Built-ins are read-only: Duplicate to edit makes a custom copy and turns the
 * built-in off. Every change saves per item; the switch has no toast, text saves say "Skill saved.".
 */
import { useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { del, get, post, put } from '../api';
import { Icon, LoadError, Notice, SkeletonRows, showToast } from '../ui';
import { actFailed, bytes, chars, code, Confirm, Discard, editFailed, fold, Md, Switch } from './common';

interface Skill {
	slug: string;
	name: string;
	when: string;
	enabled: boolean;
	source: 'builtin' | 'custom';
	chars: number;
	updated: string;
	body?: string;
}
interface Limits {
	name: number;
	when: number;
	body: number;
}
const NEW = '';
const kb = ( n: number ) => /* translators: %s: size in KB, e.g. 0.4. */ sprintf( __( '%s KB of 20 KB', 'flareo' ), ( n / 1024 ).toFixed( 1 ) );
/** Focus by id once the element is in the page (a render after an await can land a few frames later). */
const focus = ( id: string, tries = 10 ): void => {
	requestAnimationFrame( () => {
		const el = document.getElementById( id );
		if ( el ) el.focus();
		else if ( tries ) focus( id, tries - 1 );
	} );
};

export function SkillsTab() {
	const [ items, setItems ] = useState< Skill[] | null >( null );
	const [ max, setMax ] = useState( 100 );
	const [ limits, setLimits ] = useState< Limits >( { name: 80, when: 200, body: 20480 } );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ query, setQuery ] = useState( '' );
	const [ open, setOpen ] = useState< string | null >( null ); // a slug, or NEW
	const [ ask, setAsk ] = useState< { name: string; go: () => void } | null >( null );
	const [ gone, setGone ] = useState< Skill | null >( null );
	const [ busy, setBusy ] = useState< string[] >( [] );
	const dirty = useRef< string | null >( null ); // the changed editor's skill name
	const copied = useRef( '' );

	useEffect( () => {
		get< { items: Skill[]; max: number; limits: Limits } >( '/admin/skills' ).then(
			( r ) => {
				setItems( r.items );
				setMax( r.max );
				setLimits( r.limits );
			},
			( e ) => setError( e?.message || __( 'Something went wrong.', 'flareo' ) )
		);
	}, [ attempt ] );

	if ( error || ! items ) {
		return (
			<section className="card sr-card" aria-labelledby="flareo-tab-title">
				<div className="sr-tools">
					{ error ? (
						<LoadError
							message={ /* translators: %s: error message. */ sprintf( __( 'The skills did not load: %s', 'flareo' ), error ) }
							onRetry={ () => {
								setError( '' );
								setAttempt( ( n ) => n + 1 );
							} }
						/>
					) : (
						<SkeletonRows label={ __( 'Loading skills', 'flareo' ) } />
					) }
				</div>
			</section>
		);
	}

	const guard = ( go: () => void ) => ( dirty.current !== null ? setAsk( { name: dirty.current, go } ) : go() );
	const close = () => {
		dirty.current = null;
		copied.current = '';
		setOpen( null );
	};
	/** Puts a saved skill in the list (replacing `was`). */
	const keep = ( s: Skill, was = s.slug ) => setItems( ( l ) => [ ...( l ?? [] ).filter( ( x ) => x.slug !== was && x.slug !== s.slug ), s ] );
	const full = items.length >= max;
	const q = fold( query.trim() );
	const sorted = [ ...items ].sort( ( a, b ) => a.name.localeCompare( b.name ) );
	const shown = q ? sorted.filter( ( s ) => fold( `${ s.name } ${ s.when }` ).includes( q ) ) : sorted;

	const toggle = async ( s: Skill, on: boolean ) => {
		keep( { ...s, enabled: on } );
		setBusy( ( b ) => [ ...b, s.slug ] );
		try {
			keep( await put< Skill >( `/admin/skills/${ s.slug }`, { enabled: on } ) );
		} catch ( e ) {
			keep( s );
			actFailed( e );
		} finally {
			setBusy( ( b ) => b.filter( ( x ) => x !== s.slug ) );
		}
	};
	const add = () => {
		if ( full ) return focus( 'flareo-skills-limit' );
		guard( () => {
			close();
			setOpen( NEW );
			focus( 'flareo-skill-new' );
		} );
	};
	const remove = async ( s: Skill ) => {
		setGone( null );
		const next = shown[ shown.indexOf( s ) + 1 ];
		try {
			await del( `/admin/skills/${ s.slug }` );
			close();
			setItems( ( l ) => ( l ?? [] ).filter( ( x ) => x.slug !== s.slug ) );
			focus( next ? `flareo-skill-${ next.slug }` : 'flareo-skill-add' );
		} catch ( e ) {
			actFailed( e );
		}
	};
	const duplicate = async ( s: Skill ) => {
		try {
			const copy = await post< Skill & { turned_off?: string } >( `/admin/skills/${ s.slug }/duplicate` );
			setItems( ( l ) => [ ...( l ?? [] ).map( ( x ) => ( x.slug === s.slug ? { ...x, enabled: false } : x ) ), copy ] );
			copied.current = copy.slug; // its editor focuses Name once loaded
			setOpen( copy.slug );
			showToast( /* translators: %s: the copy's name. */ sprintf( __( 'Copied to “%s”. The built-in is turned off, so apps use your copy.', 'flareo' ), copy.name ) );
		} catch ( e ) {
			actFailed( e );
		}
	};

	const editor = ( s: Skill | null ) => (
		<Editor
			key={ s?.slug ?? NEW }
			skill={ s }
			focusName={ !! s && copied.current === s.slug }
			limits={ limits }
			onDirty={ ( d ) => ( dirty.current = d ) }
			onCancel={ () =>
				guard( () => {
					close();
					focus( s ? `flareo-skill-${ s.slug }` : 'flareo-skill-add' );
				} )
			}
			onSaved={ ( saved ) => {
				dirty.current = null;
				keep( saved, s?.slug );
				setOpen( saved.slug );
				if ( ! s ) focus( `flareo-skill-${ saved.slug }` );
			} }
			onDelete={ () => s && setGone( s ) }
			onDuplicate={ () => s && duplicate( s ) }
		/>
	);

	return (
		<section className="card sr-card" aria-labelledby="flareo-tab-title">
			{ items.length > 0 && (
				<div className="sr-tools">
					<input className="field__input field__input--search" type="search" placeholder={ __( 'Search skills…', 'flareo' ) } aria-label={ __( 'Search skills…', 'flareo' ) } value={ query } onChange={ ( e ) => setQuery( e.target.value ) } />
					{ open !== NEW && (
						<button type="button" id="flareo-skill-add" className="button" aria-disabled={ full || undefined } onClick={ add }>
							<Icon name="plus" />
							{ __( 'Add skill', 'flareo' ) }
						</button>
					) }
				</div>
			) }
			{ full && (
				<div className="sr-tools" id="flareo-skills-limit" tabIndex={ -1 }>
					<Notice kind="warning">{ __( 'You have 100 skills, the most a site can have. Delete one to add another.', 'flareo' ) }</Notice>
				</div>
			) }
			{ ! items.length && open !== NEW ? (
				<div className="empty-state">
					<span className="empty-state__icon" aria-hidden="true">
						<Icon name="book" size="md" />
					</span>
					<h3 className="empty-state__title">{ __( 'No skills yet', 'flareo' ) }</h3>
					<p className="empty-state__description">{ __( 'A skill is a short how-to guide, written in Markdown. Apps see its name and when to use it, and load the rest only when they need it.', 'flareo' ) }</p>
					<div className="empty-state__actions">
						<button type="button" id="flareo-skill-add" className="button button--primary" onClick={ add }>
							<Icon name="plus" />
							{ __( 'Add skill', 'flareo' ) }
						</button>
					</div>
				</div>
			) : (
				<ul className="sr-list">
					{ open === NEW && (
						<li className="srow srow--open">
							<div className="srow__region">
								<div className="provider__head">
									<h3 className="card__section-title" id="flareo-skill-new" tabIndex={ -1 }>
										{ __( 'New skill', 'flareo' ) }
									</h3>
									<span className="badge">{ __( 'Not saved yet', 'flareo' ) }</span>
								</div>
								{ editor( null ) }
							</div>
						</li>
					) }
					{ shown.map( ( s ) => {
						const id = `flareo-skill-${ s.slug }`;
						const isOpen = open === s.slug;
						return (
							<li key={ s.slug } className={ `srow${ isOpen ? ' srow--open' : '' }` } data-skill={ s.slug } aria-busy={ busy.includes( s.slug ) || undefined }>
								{ /* translators: %s: skill name. */ }
								<Switch label={ sprintf( __( 'Use “%s”', 'flareo' ), s.name ) } checked={ s.enabled } onChange={ ( on ) => toggle( s, on ) } />
								<button
									type="button"
									id={ id }
									className="prow__btn"
									aria-expanded={ isOpen }
									aria-controls={ isOpen ? `${ id }-region` : undefined }
									onClick={ () =>
										guard( () => {
											close();
											if ( ! isOpen ) setOpen( s.slug );
										} )
									}
								>
									<span className="prow__title">
										{ s.name }
										<span className={ s.source === 'custom' ? 'badge badge--accent' : 'badge' }>{ s.source === 'custom' ? __( 'Custom', 'flareo' ) : __( 'Built-in', 'flareo' ) }</span>
										{ ! s.enabled && <span className="srow__off">{ __( 'Off: apps don\'t see it', 'flareo' ) }</span> }
									</span>
									<span className="srow__when">{ s.when }</span>
									<span className="prow__chev">
										<Icon name="chevron-down" size="md" />
									</span>
								</button>
								{ isOpen && (
									<div className="srow__region" role="region" id={ `${ id }-region` } aria-labelledby={ id }>
										<h3 className="screen-reader-text">{ __( 'Edit skill', 'flareo' ) }</h3>
										{ editor( s ) }
									</div>
								) }
							</li>
						);
					} ) }
					{ q && ! shown.length && (
						<li className="empty-state" role="status">
							<p className="empty-state__description">{ /* translators: %s: search text. */ sprintf( __( 'No skills match “%s”.', 'flareo' ), query.trim() ) }</p>
							<button type="button" className="button button--link" onClick={ () => setQuery( '' ) }>
								{ __( 'Clear search', 'flareo' ) }
							</button>
						</li>
					) }
				</ul>
			) }
			{ ask && (
				<Discard
					name={ ask.name }
					onKeep={ () => setAsk( null ) }
					onDiscard={ () => {
						const go = ask.go;
						setAsk( null );
						dirty.current = null;
						go();
					} }
				/>
			) }
			{ gone && (
				/* translators: %s: skill name. */
				<Confirm title={ sprintf( __( 'Delete “%s”?', 'flareo' ), gone.name ) } action={ __( 'Delete skill', 'flareo' ) } onCancel={ () => setGone( null ) } onConfirm={ () => remove( gone ) }>
					{ __( 'Apps stop seeing it right away. This can\'t be undone.', 'flareo' ) }
				</Confirm>
			) }
		</section>
	);
}

/** One skill's editor (or a new one); a built-in shows read-only with Duplicate to edit. */
function Editor( { skill, focusName, limits, onDirty, onCancel, onSaved, onDelete, onDuplicate }: { skill: Skill | null; focusName?: boolean; limits: Limits; onDirty: ( name: string | null ) => void; onCancel: () => void; onSaved: ( s: Skill ) => void; onDelete: () => void; onDuplicate: () => void } ) {
	const [ loaded, setLoaded ] = useState< Skill | null >( skill ? null : { slug: '', name: '', when: '', body: '', enabled: true, source: 'custom', chars: 0, updated: '' } );
	const [ failed, setFailed ] = useState( '' );
	const [ v, setV ] = useState( { name: '', when: '', body: '' } );
	const [ tab, setTab ] = useState< 'write' | 'preview' >( 'write' );
	const [ errs, setErrs ] = useState< Partial< Record< 'name' | 'when' | 'body', string > > >( {} );
	const [ busy, setBusy ] = useState( false );
	const [ attempt, setAttempt ] = useState( 0 );
	const key = skill?.slug ?? 'new';

	useEffect( () => {
		if ( ! skill ) return;
		get< Skill >( `/admin/skills/${ skill.slug }` ).then(
			( s ) => {
				setLoaded( s );
				setV( { name: s.name, when: s.when, body: s.body ?? '' } );
			},
			( e ) => setFailed( e?.message || __( 'Something went wrong.', 'flareo' ) )
		);
	}, [ attempt ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// After Duplicate: Name takes focus once the copy's fields are in the page.
	useEffect( () => {
		if ( focusName && loaded ) document.getElementById( `flareo-skill-name-${ loaded.slug }` )?.focus();
	}, [ loaded ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const base = loaded ? { name: loaded.name, when: loaded.when, body: loaded.body ?? '' } : v;
	const changed = v.name !== base.name || v.when !== base.when || v.body !== base.body;
	useEffect( () => {
		onDirty( changed ? base.name || __( 'New skill', 'flareo' ) : null );
	} );

	if ( failed ) {
		return (
			<LoadError
				message={ /* translators: %s: error message. */ sprintf( __( 'The skill did not load: %s', 'flareo' ), failed ) }
				onRetry={ () => {
					setFailed( '' );
					setAttempt( ( n ) => n + 1 );
				} }
			/>
		);
	}
	if ( ! loaded ) return <SkeletonRows rows={ 3 } label={ __( 'Loading the skill', 'flareo' ) } />;

	const size = bytes( v.body );
	if ( loaded.source === 'builtin' ) {
		return (
			<>
				<Notice>{ __( 'This is a built-in skill. Plugin updates keep it current, so it can\'t be edited. Duplicate it to make your own version.', 'flareo' ) }</Notice>
				<div className="field">
					<span className="field__label">{ __( 'When to use', 'flareo' ) }</span>
					<p>{ loaded.when }</p>
				</div>
				<div className="field">
					<span className="field__label" id={ `flareo-skill-body-${ key }-label` }>
						{ __( 'Instructions', 'flareo' ) }
					</span>
					<div className="sr-preview" role="region" tabIndex={ 0 } aria-labelledby={ `flareo-skill-body-${ key }-label` }>
						<Md text={ v.body } />
					</div>
					<div className="sr-meta field__hint">
						<span>{ __( 'HTML shows as text here. Apps get the skill exactly as written.', 'flareo' ) }</span>
						<span className="sr-count">{ kb( size ) }</span>
					</div>
				</div>
				<div className="sr-actions">
					<button type="button" className="button button--primary" onClick={ onDuplicate }>
						{ __( 'Duplicate to edit', 'flareo' ) }
					</button>
				</div>
			</>
		);
	}

	const save = async () => {
		const e: typeof errs = {};
		if ( ! v.name.trim() ) e.name = __( 'Give this skill a name.', 'flareo' );
		if ( ! v.when.trim() ) e.when = __( 'Add a “When to use” line, so apps know when to load it.', 'flareo' );
		if ( size > limits.body ) e.body = __( 'This skill is over 20 KB. Shorten it or split it into two skills.', 'flareo' );
		setErrs( e );
		const first = ( [ 'name', 'when', 'body' ] as const ).find( ( k ) => e[ k ] );
		if ( first ) {
			if ( first === 'body' ) setTab( 'write' );
			return focus( `flareo-skill-${ first }-${ key }` );
		}
		setBusy( true );
		try {
			const out = skill
				? await put< Skill >( `/admin/skills/${ skill.slug }`, Object.fromEntries( ( [ 'name', 'when', 'body' ] as const ).filter( ( k ) => v[ k ] !== base[ k ] ).map( ( k ) => [ k, v[ k ] ] ) ) )
				: await post< Skill >( '/admin/skills', v );
			setLoaded( out );
			setV( { name: out.name, when: out.when, body: out.body ?? '' } );
			showToast( __( 'Skill saved.', 'flareo' ) );
			onSaved( out );
		} catch ( err ) {
			editFailed( err );
			if ( code( err ) === 'name_taken' ) focus( `flareo-skill-name-${ key }` );
		} finally {
			setBusy( false );
		}
	};
	const field = ( k: 'name' | 'when', label: string, hint: string, max: number ) => {
		const id = `flareo-skill-${ k }-${ key }`;
		const Tag = k === 'name' ? 'input' : 'textarea';
		return (
			<div className={ `field${ errs[ k ] ? ' field--error' : '' }` }>
				<label className="field__label" htmlFor={ id }>
					{ label }
				</label>
				<Tag
					id={ id }
					className={ k === 'name' ? 'field__input' : 'field__textarea sr-when' }
					rows={ k === 'when' ? 1 : undefined }
					maxLength={ max }
					placeholder={ k === 'when' ? __( 'e.g. When asked to write or publish a blog post.', 'flareo' ) : undefined }
					value={ v[ k ] }
					aria-invalid={ !! errs[ k ] || undefined }
					aria-describedby={ `${ id }-hint${ errs[ k ] ? ` ${ id }-err` : '' }` }
					onChange={ ( e: { target: { value: string } } ) => {
						setV( { ...v, [ k ]: e.target.value } );
						setErrs( { ...errs, [ k ]: '' } );
					} }
				/>
				{ errs[ k ] && (
					<p className="field__message" id={ `${ id }-err` }>
						{ errs[ k ] }
					</p>
				) }
				<div className="sr-meta field__hint">
					<span id={ `${ id }-hint` }>{ hint }</span>
					<span className="sr-count">{ `${ chars( v[ k ] ) } / ${ max }` }</span>
				</div>
			</div>
		);
	};
	const bodyId = `flareo-skill-body-${ key }`;
	return (
		<>
			{ field( 'name', __( 'Name', 'flareo' ), __( 'Short and clear, like “Write and publish a post”. Up to 80 characters.', 'flareo' ), limits.name ) }
			{ field( 'when', __( 'When to use', 'flareo' ), __( 'One sentence that tells an AI app when to load this skill. Up to 200 characters.', 'flareo' ), limits.when ) }
			<div className={ `field${ errs.body ? ' field--error' : '' }` }>
				<div className="sr-head">
					<label className="field__label" htmlFor={ bodyId } id={ `${ bodyId }-label` }>
						{ __( 'Instructions', 'flareo' ) }
					</label>
					<div className="segmented" role="radiogroup" aria-labelledby={ `${ bodyId }-label` }>
						{ ( [ [ 'write', __( 'Write', 'flareo' ) ], [ 'preview', __( 'Preview', 'flareo' ) ] ] as const ).map( ( [ t, label ] ) => (
							<label key={ t } className={ `segmented__option${ tab === t ? ' segmented__option--current' : '' }` }>
								<input className="segmented__input" type="radio" name={ `${ bodyId }-view` } checked={ tab === t } onChange={ () => setTab( t ) } />
								{ label }
							</label>
						) ) }
					</div>
				</div>
				{ tab === 'write' ? (
					<textarea
						id={ bodyId }
						className="field__textarea field__textarea--code sr-body"
						spellCheck={ false }
						value={ v.body }
						aria-invalid={ !! errs.body || undefined }
						aria-describedby={ `${ bodyId }-hint` }
						onChange={ ( e ) => {
							setV( { ...v, body: e.target.value } );
							setErrs( { ...errs, body: '' } );
						} }
					/>
				) : (
					<div className="sr-preview" role="region" tabIndex={ 0 } aria-labelledby={ `${ bodyId }-label` }>
						<Md text={ v.body } />
					</div>
				) }
				{ errs.body && <p className="field__message">{ errs.body }</p> }
				<div className="sr-meta field__hint">
					<span id={ `${ bodyId }-hint` }>{ tab === 'write' ? __( 'Markdown. Numbered steps work best. Name abilities exactly, like flareo/post-create. Up to 20 KB.', 'flareo' ) : __( 'HTML shows as text here. Apps get the skill exactly as written.', 'flareo' ) }</span>
					<span className="sr-count">{ kb( size ) }</span>
				</div>
			</div>
			<div className="sr-actions">
				<button type="button" className="button button--primary" aria-disabled={ ! changed || busy || undefined } aria-busy={ busy || undefined } onClick={ () => changed && ! busy && save() }>
					{ __( 'Save', 'flareo' ) }
				</button>
				<button type="button" className="button" onClick={ onCancel }>
					{ __( 'Cancel', 'flareo' ) }
				</button>
				{ skill && (
					<button type="button" className="button button--link" onClick={ onDelete }>
						{ __( 'Delete skill', 'flareo' ) }
					</button>
				) }
			</div>
		</>
	);
}
