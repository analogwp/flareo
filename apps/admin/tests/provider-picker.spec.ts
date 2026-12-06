// 1.1 (D8, PR 3): AI Chatbot → Chatbot → Connection is a ProviderPicker. It lists only the providers set up in AI API
// Provider (plus the local test provider), then the provider's models. It never renders a key field. With none set up:
// an empty state linking to AI API Provider and Setup. A chosen provider that lost its key stays, marked, with a warning.
import { expect, test, type Page } from '@playwright/test';
import { choose, valuesOf } from './helpers/select';

const open = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=settings${ query }#agent` );
	await expect( p.locator( '.card__section-title', { hasText: 'Connection' } ) ).toBeVisible();
};
const options = ( p: Page ) => valuesOf( p.locator( '#flareo-provider' ) );
const lastSave = async ( p: Page ) => ( await p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] ) ).filter( ( c ) => c.method === 'POST' && c.path.endsWith( '/admin/settings' ) ).pop()?.data;

test( 'lists only providers that are set up, plus the local test provider; no key field anywhere @mobile', async ( { page } ) => {
	await open( page, '&keys=anthropic' );
	expect( await options( page ) ).toEqual( [ 'anthropic', 'mock' ] );
	await expect( page.locator( '.plugin__body input[type="password"]' ) ).toHaveCount( 0 );
	await expect( page.getByRole( 'link', { name: 'Add or change providers and keys in Connections → API Providers →' } ) ).toHaveAttribute( 'href', /admin\.php\?page=flareo&tab=providers$/ );
	// D16: a model row is the label, its id, and the price at the right.
	await page.locator( '#flareo-model' ).click();
	const first = page.locator( '[role="listbox"] [role="option"]' ).first();
	await expect( first.locator( '.select__label' ) ).toHaveText( 'Claude Haiku 5.5' );
	await expect( first.locator( '.select__id' ) ).toHaveText( 'claude-haiku-5-5' );
	await expect( first.locator( '.select__meta' ) ).toContainText( '$1 / $5' );
} );

test( 'picking a model saves only the chatbot\'s choice, never a key', async ( { page } ) => {
	await open( page, '&keys=anthropic' );
	await choose( page.locator( '#flareo-model' ), 'claude-sonnet-5-5' );
	const save = page.getByRole( 'button', { name: 'Save changes' } );
	await save.scrollIntoViewIfNeeded();
	await save.click();
	await expect.poll( () => lastSave( page ) ).toEqual( { anthropic_model: 'claude-sonnet-5-5' } );
} );

test( 'with no provider set up: the empty state links to AI API Provider and Setup @mobile', async ( { page } ) => {
	await open( page, '&provider=none&mock=0' );
	const empty = page.locator( '[data-empty="providers"]' );
	await expect( empty ).toContainText( 'No AI provider is set up yet.' );
	await expect( empty.getByRole( 'link', { name: 'Add a provider →' } ) ).toHaveAttribute( 'href', /page=flareo&tab=providers&add=1$/ ); // D27: opens Add provider
	await expect( empty.getByRole( 'link', { name: 'Run setup' } ) ).toHaveAttribute( 'href', /page=flareo-setup$/ );
	await expect( page.locator( '#flareo-provider' ) ).toHaveCount( 0 );
	await expect( page.locator( '#flareo-model' ) ).toHaveCount( 0 );
} );

test( 'no provider chosen yet: "Choose a provider" and no model row', async ( { page } ) => {
	await open( page, '&provider=none' );
	await expect( page.locator( '#flareo-provider' ) ).toHaveAttribute( 'data-value', '' );
	await expect( page.locator( '#flareo-provider .select__value' ) ).toHaveText( 'Choose a provider' ); // SMM: no ellipsis
	expect( await options( page ) ).toEqual( [ 'mock' ] );
	await expect( page.locator( '#flareo-model' ) ).toHaveCount( 0 );
} );

test( 'a chosen provider without a key stays listed as "not set up", with a warning', async ( { page } ) => {
	await open( page, '&provider=openai' );
	await expect( page.locator( '#flareo-provider .select__value' ) ).toHaveText( 'OpenAI (not set up)' );
	await expect( page.locator( '.notice', { hasText: 'OpenAI has no key any more' } ) ).toHaveClass( /notice--warning/ );
} );

// D30: every set-up provider is listed by name (a Custom entry by the owner's name); a service's model saves as
// provider_models[id], never the connection.
test( 'D30: services and Custom entries are listed by name; the model is typed or picked; only provider_models is saved', async ( { page } ) => {
	await open( page, '&keys=compat-saved' );
	expect( await options( page ) ).toEqual( [ 'custom-1', 'mock' ] );
	await expect( page.locator( '#flareo-provider .select__value' ) ).toHaveText( 'Company server' );
	const model = page.locator( '#flareo-service-model' );
	await expect( model ).toHaveAttribute( 'data-value', 'mistral-small-latest' );
	await choose( model, 'mistral-large-latest' );
	const save = page.getByRole( 'button', { name: 'Save changes' } );
	await save.scrollIntoViewIfNeeded();
	await save.click();
	await expect.poll( async () => ( await lastSave( page ) )?.provider_models ).toEqual( { 'custom-1': 'mistral-large-latest' } );
	const sent = await lastSave( page );
	expect( sent ).not.toHaveProperty( 'compatible' ); // read-only legacy (D30)
	await expect( page.locator( '#flareo-base-url-custom-1' ) ).toHaveCount( 0 ); // the connection is on API Providers
} );

test( 'D30: a 1.0.1 site with OpenRouter, after the migration: the chatbot keeps OpenRouter and its model', async ( { page } ) => {
	await open( page, '&keys=openrouter' );
	expect( await options( page ) ).toEqual( [ 'openrouter', 'mock' ] );
	await expect( page.locator( '#flareo-provider .select__value' ) ).toHaveText( 'OpenRouter' );
	await expect( page.locator( '#flareo-service-model' ) ).toHaveAttribute( 'data-value', 'openai/gpt-5-mini' );
} );

test( 'Setup\'s key goes to the provider store, then the chatbot points at it', async ( { page } ) => {
	await page.goto( '/?screen=settings#setup' );
	await choose( page.locator( '#flareo-setup-provider' ), 'anthropic' );
	await page.locator( '#flareo-setup-key' ).fill( 'sk-ant-test-9z9z' );
	await page.getByRole( 'button', { name: 'Continue' } ).click();
	await expect( page.getByRole( 'heading', { name: 'What should the chatbot answer from?' } ) ).toBeVisible();
	const all = await page.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] );
	const iKey = all.findIndex( ( c ) => c.method === 'POST' && c.path.endsWith( '/admin/providers/anthropic' ) );
	const iSet = all.findIndex( ( c ) => c.method === 'POST' && c.path.endsWith( '/admin/settings' ) );
	expect( all[ iKey ].data ).toEqual( { key: 'sk-ant-test-9z9z' } );
	expect( iKey ).toBeLessThan( iSet );
	expect( all[ iSet ].data ).toEqual( { provider: 'anthropic' } );
} );
