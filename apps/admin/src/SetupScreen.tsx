import { useState } from 'react';
import { errorText, post } from './api';
import type { Draft, SetFn } from './SettingsScreen';
import type { Settings, SettingsResponse } from './types';
import { Check, Icon, Notice, Toggle } from './ui';
import { Select } from './Select';
import { __, sprintf } from '@wordpress/i18n';

const STEPS = [ __( 'AI provider', 'flareo' ), __( 'Knowledge', 'flareo' ), __( 'Handoffs', 'flareo' ), __( 'Go live', 'flareo' ) ];

/**
 * First-run setup (Settings → #setup): the four things a new site needs, one per step.
 * Each Continue saves what the step changed; Skip setup goes back to the tabs.
 */
export function SetupScreen( { data, s, draft, set, save, busy, error }: { data: SettingsResponse; s: Settings; draft: Draft; set: SetFn; save: ( changes?: Draft ) => Promise< boolean >; busy: boolean; error: string } ) {
	const [ step, setStep ] = useState( 0 );
	const [ key, setKey ] = useState( '' );
	const [ keyError, setKeyError ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const last = step === STEPS.length - 1;

	const next = async () => {
		// 1.1 (D8): a key is saved to the provider store (AI API Provider), before the chatbot points at it.
		if ( step === 0 && key.trim() && provider !== 'mock' ) {
			setSaving( true );
			setKeyError( '' );
			try {
				await post( `/admin/providers/${ provider }`, { key: key.trim() } );
				setKey( '' );
			} catch ( e ) {
				setKeyError( errorText( e ) );
				return;
			} finally {
				setSaving( false );
			}
		}
		if ( Object.keys( draft ).length > 0 && ! ( await save() ) ) {
			return;
		}
		if ( last ) {
			window.location.hash = '#chat-box';
		} else {
			setStep( step + 1 );
		}
	};

	const provider = s.provider;
	const keyStatus = provider === 'openai' ? data.settings.openai_key : data.settings.anthropic_key;

	return (
		<div className="onboarding">
			<div className="onboarding__panel">
				<div className="stepper">
					{ STEPS.map( ( label, i ) => (
						<div key={ label } className={ `stepper__step${ i < step ? ' stepper__step--complete' : '' }${ i === step ? ' stepper__step--current' : '' }` } aria-current={ i === step ? 'step' : undefined }>
							<span className="stepper__marker">{ i < step ? <Icon name="check" /> : i + 1 }</span>
							{ label }
						</div>
					) ) }
				</div>
				<section className="card">
					{ step === 0 && (
						<>
							<div className="card__heading">
								<h3 className="card__title">{ __( 'Connect the AI', 'flareo' ) }</h3>
								<p className="card__description">{ __( 'The chatbot answers visitors with your AI provider. The key stays encrypted on this site.', 'flareo' ) }</p>
							</div>
							<div className="field">
								<label className="field__label" htmlFor="flareo-setup-provider">
									{ __( 'Provider', 'flareo' ) }
								</label>
								<Select
									id="flareo-setup-provider"
									label={ __( 'Provider', 'flareo' ) }
									value={ provider }
									onChange={ ( v ) => set( 'provider', v as Settings[ 'provider' ] ) }
									options={ [
										{ value: 'anthropic', label: __( 'Anthropic (Claude)', 'flareo' ) },
										{ value: 'openai', label: __( 'OpenAI', 'flareo' ) },
										...( data.settings.mock_allowed ? [ { value: 'mock', label: __( 'Test provider (no AI, local sites only)', 'flareo' ) } ] : [] ),
									] }
								/>
							</div>
							{ provider !== 'mock' &&
								( keyStatus.source === 'constant' ? (
									<Notice>{ /* translators: %s: the key's last 4 characters. */ sprintf( __( 'The key is set in wp-config.php (…%s).', 'flareo' ), keyStatus.last4 ) }</Notice>
								) : (
									<div className="field">
										<label className="field__label" htmlFor="flareo-setup-key">
											{ __( 'API key', 'flareo' ) }
										</label>
										<input id="flareo-setup-key" className="field__input field__input--wide" type="password" autoComplete="off" placeholder={ keyStatus.set ? /* translators: %s: the key's last 4 characters. */ sprintf( __( 'Saved (…%s). Type to replace.', 'flareo' ), keyStatus.last4 ) : __( 'Paste the key', 'flareo' ) } value={ key } onChange={ ( e ) => setKey( e.target.value ) } aria-invalid={ keyError ? true : undefined } />
										<p className="field__hint">{ __( 'Stored encrypted. It is never shown again or sent to the browser.', 'flareo' ) }</p>
										{ keyError && <Notice kind="danger">{ keyError }</Notice> }
									</div>
								) ) }
						</>
					) }
					{ step === 1 && (
						<>
							<div className="card__heading">
								<h3 className="card__title">{ __( 'What should the chatbot answer from?', 'flareo' ) }</h3>
								<p className="card__description">{ __( 'The chatbot answers from the content you pick here and your knowledge entries.', 'flareo' ) }</p>
							</div>
							<div className="field">
								<span className="field__label">{ __( 'Sources', 'flareo' ) }</span>
								<div className="stack stack--tight">
									{ data.post_types.map( ( t ) => (
										<Check key={ t.name } label={ t.label } hint={ /* translators: 1: post type name, 2: number of published posts. */ sprintf( __( '%1$s, %2$d published', 'flareo' ), t.name, t.published ) } checked={ s.sources.includes( t.name ) } onChange={ ( on ) => set( 'sources', on ? [ ...s.sources, t.name ] : s.sources.filter( ( x ) => x !== t.name ) ) } />
									) ) }
								</div>
								<p className="field__hint">{ __( 'Published, public posts of these types. Password-protected posts are left out.', 'flareo' ) }</p>
							</div>
						</>
					) }
					{ step === 2 && (
						<>
							<div className="card__heading">
								<h3 className="card__title">{ __( 'Where do handoffs go?', 'flareo' ) }</h3>
								<p className="card__description">{ __( 'When a visitor asks for a person, their message is emailed here. Replies go straight to the visitor.', 'flareo' ) }</p>
							</div>
							<div className="field">
								<label className="field__label" htmlFor="flareo-setup-email">
									{ __( 'Email', 'flareo' ) }
								</label>
								<input id="flareo-setup-email" className="field__input" type="email" placeholder={ data.settings.support_email_effective } value={ s.support_email } onChange={ ( e ) => set( 'support_email', e.target.value ) } />
								<p className="field__hint">{ __( 'Empty: the site admin email. Add your team and mail settings later in Human support.', 'flareo' ) }</p>
							</div>
						</>
					) }
					{ step === 3 && (
						<>
							<div className="card__heading">
								<h3 className="card__title">{ __( 'Go live', 'flareo' ) }</h3>
								<p className="card__description">{ __( 'Test the chat box on your site first. When it works, show it to every visitor.', 'flareo' ) }</p>
							</div>
							<div className="stack stack--tight">
								<Toggle label={ __( 'Show the chat box', 'flareo' ) } checked={ s.enabled } disabled={ data.settings.killed_by_constant } onChange={ ( v ) => set( 'enabled', v ) } />
								<Toggle label={ __( 'Show to admins only', 'flareo' ) } hint={ __( 'turn off to show it to everyone', 'flareo' ) } checked={ s.admins_only } onChange={ ( v ) => set( 'admins_only', v ) } />
							</div>
							<div>
								<a className="button" href={ window.FlareoAdmin.homeUrl } target="_blank" rel="noreferrer">
									{ __( 'Open the site', 'flareo' ) }
								</a>
							</div>
						</>
					) }
					{ error && <Notice kind="danger">{ error }</Notice> }
					<div className="card__footer">
						<button className="button" type="button" disabled={ step === 0 || busy } onClick={ () => setStep( step - 1 ) }>
							{ __( 'Back', 'flareo' ) }
						</button>
						<button className="button button--primary" type="button" disabled={ busy || saving } onClick={ () => void next() }>
							{ busy || saving ? __( 'Saving…', 'flareo' ) : last ? __( 'Finish', 'flareo' ) : __( 'Continue', 'flareo' ) }
						</button>
						<a className="button button--link" href="#chat-box">
							{ __( 'Skip setup', 'flareo' ) }
						</a>
					</div>
				</section>
			</div>
		</div>
	);
}
