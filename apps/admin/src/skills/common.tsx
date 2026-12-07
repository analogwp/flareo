/** D36 chunk: pieces Skills and Rules share. Kept small: this chunk's budget is 8 KB gz. */
import { Fragment, type ReactNode } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Modal, showToast } from '../ui';
import type { ApiError } from '../api';

/** Characters as PHP's mb_strlen counts them (code points). */
export const chars = ( s: string ) => [ ...s ].length;
export const bytes = ( s: string ) => new TextEncoder().encode( s ).length;
export const fold = ( s: string ) => s.normalize( 'NFKD' ).replace( /[̀-ͯ]/g, '' ).toLowerCase();

/** A 4xx's message as plain text (the D34 detail line); '' for a network or server error. */
const why = ( e: unknown ) => {
	const err = e as ApiError;
	const st = err?.data?.status ?? 0;
	return st >= 400 && st < 500 ? new DOMParser().parseFromString( err.message ?? '', 'text/html' ).body.textContent?.trim() ?? '' : '';
};
/** D34: an editor's failed save (its text stays). */
export const editFailed = ( e: unknown ) => {
	const w = why( e );
	showToast( w ? { kind: 'danger', text: __( 'Couldn\'t save. Your changes are still here.', 'flareo' ), detail: w } : { kind: 'danger', text: __( 'Couldn\'t save. Your changes are still here, so try again.', 'flareo' ) } );
};
/** A switch, an order or a delete that didn't save (the screen has put it back). */
export const actFailed = ( e: unknown ) => {
	const w = why( e );
	showToast( { kind: 'danger', text: __( 'Couldn\'t save. Try again.', 'flareo' ), ...( w ? { detail: w } : {} ) } );
};
export const code = ( e: unknown ) => ( e as ApiError )?.code ?? '';

/** An on/off switch named by aria-label (the row's text is next to it). */
export function Switch( { label, checked, onChange }: { label: string; checked: boolean; onChange: ( v: boolean ) => void } ) {
	return (
		<label className="toggle">
			<input className="toggle__input" type="checkbox" aria-label={ label } checked={ checked } onChange={ ( e ) => onChange( e.target.checked ) } />
			<span className="toggle__track" aria-hidden="true" />
		</label>
	);
}

/** A confirm dialog: Cancel (focused) and a danger action. */
export function Confirm( { title, action, onCancel, onConfirm, children }: { title: string; action: string; onCancel: () => void; onConfirm: () => void; children: ReactNode } ) {
	return (
		<Modal
			title={ title }
			onClose={ onCancel }
			footer={
				<>
					<button type="button" className="button" data-autofocus onClick={ onCancel }>
						{ __( 'Cancel', 'flareo' ) }
					</button>
					<button type="button" className="button button--danger" onClick={ onConfirm }>
						{ action }
					</button>
				</>
			}
		>
			<p>{ children }</p>
		</Modal>
	);
}

/** D27's "Discard changes?" dialog. */
export function Discard( { name, onKeep, onDiscard }: { name: string; onKeep: () => void; onDiscard: () => void } ) {
	return (
		<Modal
			title={ __( 'Discard changes?', 'flareo' ) }
			onClose={ onKeep }
			footer={
				<>
					<button type="button" className="button" data-autofocus onClick={ onKeep }>
						{ __( 'Keep editing', 'flareo' ) }
					</button>
					<button type="button" className="button button--danger" onClick={ onDiscard }>
						{ __( 'Discard', 'flareo' ) }
					</button>
				</>
			}
		>
			{ /* translators: %s: provider name. */ }
			<p>{ sprintf( __( 'Your changes to %s aren\'t saved.', 'flareo' ), name ) }</p>
		</Modal>
	);
}

/** **bold** and `code` in a line; everything else is text (React escapes it, so HTML shows as text). */
const inline = ( t: string ) =>
	t.split( /(\*\*[^*]+\*\*|`[^`]+`)/ ).map( ( p, i ) =>
		/^\*\*.+\*\*$/.test( p ) ? <strong key={ i }>{ p.slice( 2, -2 ) }</strong> : /^`.+`$/.test( p ) ? <code key={ i }>{ p.slice( 1, -1 ) }</code> : <Fragment key={ i }>{ p }</Fragment>
	);

/**
 * D36 Preview: the Markdown subset skills use (headings, lists, paragraphs, bold, inline code). Never HTML: no
 * dangerouslySetInnerHTML, no links followed, no images fetched. # → h4 (the page has h2 and h3 above it).
 */
export function Md( { text }: { text: string } ) {
	const out: ReactNode[] = [];
	let para: string[] = [];
	let list: { ol: boolean; items: string[] } | null = null;
	const end = () => {
		if ( para.length ) out.push( <p key={ out.length }>{ inline( para.join( ' ' ) ) }</p> );
		para = [];
		if ( list ) {
			const L = list.ol ? 'ol' : 'ul';
			out.push( <L key={ out.length }>{ list.items.map( ( x, i ) => <li key={ i }>{ inline( x ) }</li> ) }</L> );
		}
		list = null;
	};
	for ( const line of text.split( '\n' ) ) {
		const h = line.match( /^(#{1,3})\s+(.*)$/ );
		const li = line.match( /^\s*(\d+[.)]|[-*+])\s+(.*)$/ );
		if ( h ) {
			end();
			const H = `h${ h[ 1 ].length + 3 }` as 'h4';
			out.push( <H key={ out.length }>{ inline( h[ 2 ] ) }</H> );
		} else if ( li ) {
			const ol = /\d/.test( li[ 1 ] );
			if ( para.length || ( list && list.ol !== ol ) ) end();
			list ??= { ol, items: [] };
			list.items.push( li[ 2 ] );
		} else if ( ! line.trim() ) end();
		else if ( list && /^\s/.test( line ) ) list.items[ list.items.length - 1 ] += ' ' + line.trim();
		else {
			if ( list ) end();
			para.push( line.trim() );
		}
	}
	end();
	return <>{ out }</>;
}
