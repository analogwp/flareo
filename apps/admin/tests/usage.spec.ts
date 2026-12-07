// Stage 1 A7: usage (rest-v1 §3.3) in Settings → Chatbot → Pricing and cost: a per-day chart for 7/30/90 days,
// cost or answers, the numbers as a table, by model, the empty period, and the monthly budget. dev/mock-api.ts.
import { expect, test, type Page } from '@playwright/test';

const open = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=settings${ query }#agent` );
	await expect( p.getByRole( 'radiogroup', { name: 'Period' } ) ).toBeVisible();
};
/** The hidden radio's label is what a person clicks (the segmented control). */
const pick = ( p: Page, group: string, name: string ) => p.getByRole( 'radiogroup', { name: group } ).locator( 'label', { hasText: name } ).click();
const usageGets = async ( p: Page ) => ( await p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string }[] ) ).filter( ( c ) => c.method === 'GET' && c.path.includes( '/admin/usage' ) ).map( ( c ) => c.path );

test( 'chart, totals and by model for 30 days; 7 and 90 days refetch @mobile', async ( { page } ) => {
	await open( page );
	const chart = page.getByRole( 'img', { name: 'Estimated cost per day' } );
	await expect( chart ).toBeVisible();
	await expect( chart.locator( 'rect.usage__bar' ) ).toHaveCount( 30 );
	await expect( page.locator( '[data-stat="calls"]' ) ).not.toHaveText( '0' );
	await expect( page.locator( 'table.usage__models' ) ).toContainText( 'claude-haiku-5-5' );
	await pick( page, 'Period', '7 days' );
	await expect( page.getByRole( 'radio', { name: '7 days' } ) ).toBeChecked();
	await expect( chart.locator( 'rect.usage__bar' ) ).toHaveCount( 7 );
	await pick( page, 'Period', '90 days' );
	await expect( chart.locator( 'rect.usage__bar' ) ).toHaveCount( 90 );
	const gets = await usageGets( page );
	expect( gets ).toHaveLength( 2 ); // the 30-day view came with the page (preloaded /admin/usage)
	for ( const g of gets ) expect( g ).toMatch( /from=\d{4}-\d{2}-\d{2}&to=\d{4}-\d{2}-\d{2}/ );
} );

test( 'Answers instead of cost; the numbers as a table; the chart has a text summary', async ( { page } ) => {
	await open( page );
	await pick( page, 'Show', 'Answers' );
	const chart = page.getByRole( 'img', { name: 'Answers per day' } );
	await expect( chart ).toBeVisible();
	await expect( chart ).toHaveAccessibleDescription( /answers in 30 days\. Busiest: / );
	await page.getByText( 'Show the numbers' ).click();
	await expect( page.locator( '.usage__table tbody tr' ) ).toHaveCount( 30 );
} );

// DSGN screenshot review round 2: on a small site every day costs under a cent; the busiest day still fills the chart.
test( 'the tallest bar fills the chart, also when every day costs under a cent', async ( { page } ) => {
	for ( const query of [ '', '&usage=cheap' ] ) {
		await open( page, query );
		await expect( page.getByRole( 'img', { name: 'Estimated cost per day' } ) ).toBeVisible();
		// CSS, not a role chain: evaluateAll through getByRole on the chart's SVG crashes Firefox's page under Playwright.
		const bars = page.locator( '.usage__chart rect.usage__bar' );
		await expect( bars ).toHaveCount( 30 );
		const tallest = Math.max( ...( await bars.evaluateAll( ( r ) => r.map( ( x ) => Number( x.getAttribute( 'height' ) ) ) ) ) );
		expect( tallest, query || 'default' ).toBe( 156 ); // H - 4 in the viewBox
	}
	await expect( page.locator( '.usage__chart' ) ).toContainText( 'max $0.006' ); // the busiest day, 58 answers × $0.0001; not the $0.01 floor
} );

test( 'an empty period says so, no chart', async ( { page } ) => {
	await open( page, '&usage=empty' );
	await expect( page.getByText( 'No answers in this period yet.' ) ).toBeVisible();
	await expect( page.locator( '.usage__chart' ) ).toHaveCount( 0 );
	await expect( page.getByText( 'No cap. This month so far: $0.00.' ) ).toBeVisible();
} );

test( 'budget: over 80% warns; it is set in AI API Provider (1.1), linked from here', async ( { page } ) => {
	await open( page, '&usage=budget' );
	const meter = page.locator( '#flareo-budget-state' );
	await expect( meter ).toHaveClass( /progress--warning/ );
	await expect( meter.getByRole( 'progressbar' ) ).toHaveAttribute( 'aria-valuenow', '92' );
	await expect( meter ).toContainText( 'Over 80% of the budget is used.' );
	await expect( page.locator( '#flareo-budget' ) ).toHaveCount( 0 );
	await expect( page.getByRole( 'link', { name: 'Change the budget in Connections → API Providers →' } ) ).toHaveAttribute( 'href', /page=flareo&tab=providers$/ );
} );
