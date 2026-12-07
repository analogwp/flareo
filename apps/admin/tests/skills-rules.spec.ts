// D36 (DSGN design/skills-rules; SMM 21; WPD #129 REST): Context → Skills and Rules (a lazy chunk), and the chatbot's
// Follow Rules / Use Skills switches. Per-item saves (no save bar). Built admin.js + build/admin-skills against
// dev/mock-skills.ts (?skills=empty|full, ?rules=empty|near, ?srfail=<path>).
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';

const skills = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=context&tab=skills${ query }` );
	await expect( p.locator( '.sr-card .skeleton' ) ).toHaveCount( 0 );
};
const rules = async ( p: Page, query = '' ) => {
	await p.goto( `/?screen=context&tab=rules${ query }` );
	await expect( p.locator( '.rules__meter' ) ).toBeVisible();
	await expect( p.locator( '.sr-card .skeleton' ) ).toHaveCount( 0 );
};
const calls = ( p: Page ) => p.evaluate( () => ( window as any ).__kbCalls as { method: string; path: string; data?: any }[] );
const writes = async ( p: Page, re: RegExp ) => ( await calls( p ) ).filter( ( c ) => c.method !== 'GET' && re.test( c.path.split( '?' )[ 0 ] ) ).map( ( c ) => [ c.method, c.path.split( '?' )[ 0 ].replace( '/p21-flareo/v1', '' ), c.data ] );
const row = ( p: Page, slug: string ) => p.locator( `.srow[data-skill="${ slug }"]` );
const toast = ( p: Page ) => p.locator( '.toast' );
/** WCAG 2.2 AA rules on the tab's body (the frame's two banners are the page's, as on every screen). */
const axe = async ( p: Page ) => ( await new AxeBuilder( { page: p } ).include( '.plugin__body' ).withTags( [ 'wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa' ] ).analyze() ).violations;
const noOverflow = async ( p: Page ) => expect( await p.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 0 );

/* ------------------------------------------------------------------ Skills */

test( 'Skills: rows by name with a switch, badge, "Off" note and when-to-use; axe clean @mobile', async ( { page } ) => {
	await skills( page );
	await expect( page.locator( '.srow .prow__title' ) ).toHaveText( [ /^Edit WooCommerce/, /^Manage users safely/, /^Tidy up/, /^Update the opening hours/, /^Work with SEO/, /^Write and publish/ ] );
	await expect( row( page, 'update-the-opening-hours' ).locator( '.badge' ) ).toHaveText( 'Custom' );
	await expect( row( page, 'manage-users-safely' ).locator( '.badge' ) ).toHaveText( 'Built-in' );
	await expect( row( page, 'manage-users-safely' ).locator( '.srow__off' ) ).toHaveText( 'Off: apps don\'t see it' );
	await expect( page.getByRole( 'checkbox', { name: 'Use “Manage users safely”' } ) ).not.toBeChecked();
	await expect( page.getByRole( 'checkbox', { name: 'Use “Write and publish a post”' } ) ).toBeChecked();
	await expect( page.getByRole( 'button', { name: /^Write and publish a post/ } ) ).toHaveAttribute( 'aria-expanded', 'false' );
	await expect( page.locator( '.save-bar' ) ).toHaveCount( 0 );
	await noOverflow( page );
	expect( await axe( page ) ).toEqual( [] );
} );

test( 'Skills: a switch saves at once with no toast; a failure flips it back with the danger toast', async ( { page } ) => {
	await skills( page, '&srfail=/admin/skills/tidy-up-the-media-library' );
	const sw = page.getByRole( 'checkbox', { name: 'Use “Write and publish a post”' } );
	await sw.uncheck( { force: true } ); // the input is visually hidden in the switch
	await expect( row( page, 'write-and-publish-a-post' ).locator( '.srow__off' ) ).toBeVisible();
	expect( await writes( page, /\/admin\/skills/ ) ).toEqual( [ [ 'PUT', '/admin/skills/write-and-publish-a-post', { enabled: false } ] ] );
	await expect( toast( page ) ).toHaveCount( 0 );
	const bad = page.getByRole( 'checkbox', { name: 'Use “Tidy up the media library”' } );
	await bad.uncheck( { force: true } );
	await expect( bad ).toBeChecked();
	await expect( toast( page ) ).toContainText( 'Couldn\'t save. Try again.' );
} );

test( 'Skills: a custom skill edits in place; Save sends only what changed; Preview shows HTML as text', async ( { page } ) => {
	await skills( page );
	await page.getByRole( 'button', { name: /^Update the opening hours/ } ).click();
	const region = page.getByRole( 'region', { name: /^Update the opening hours/ } );
	await expect( region.getByRole( 'heading', { name: 'Edit skill' } ) ).toBeAttached();
	const save = region.getByRole( 'button', { name: 'Save', exact: true } );
	await expect( save ).toHaveAttribute( 'aria-disabled', 'true' );
	await expect( region.locator( '.sr-count' ) ).toHaveText( [ '24 / 80', '77 / 200', /^0\.\d KB of 20 KB$/ ] );
	// Preview: the Markdown subset; the <b> and <script> in the body are text, never elements.
	await region.getByText( 'Preview', { exact: true } ).click();
	const preview = region.locator( '.sr-preview' );
	await expect( preview.locator( 'h4' ) ).toHaveText( 'Update the opening hours' );
	await expect( preview.locator( 'ol > li strong' ) ).toHaveText( 'Find both places.' );
	await expect( preview.locator( 'code' ) ).toHaveText( 'flareo/posts-list' );
	await expect( preview ).toContainText( '<b>Mon–Fri</b>' );
	await expect( preview ).toContainText( '<script>alert(1)</script>' );
	await expect( preview.locator( 'b, script, a, img' ) ).toHaveCount( 0 );
	await expect( region.getByText( 'HTML shows as text here. Apps get the skill exactly as written.' ) ).toBeVisible();
	await region.getByText( 'Write', { exact: true } ).click();
	await region.getByLabel( 'Name' ).fill( 'Update our opening hours' );
	await expect( save ).not.toHaveAttribute( 'aria-disabled', /.*/ );
	await save.click();
	await expect( toast( page ) ).toContainText( 'Skill saved.' );
	expect( await writes( page, /\/admin\/skills/ ) ).toEqual( [ [ 'PUT', '/admin/skills/update-the-opening-hours', { name: 'Update our opening hours' } ] ] );
	// The editor stays open and the row line updates.
	await expect( page.getByRole( 'button', { name: /^Update our opening hours/ } ) ).toHaveAttribute( 'aria-expanded', 'true' );
} );

test( 'Skills: leaving a changed editor asks first; Keep editing stays, Discard goes', async ( { page } ) => {
	await skills( page );
	await page.getByRole( 'button', { name: /^Update the opening hours/ } ).click();
	await page.getByLabel( 'When to use' ).fill( 'When asked about hours.' );
	await page.getByRole( 'button', { name: /^Tidy up the media library/ } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Discard changes?' } );
	await expect( dialog ).toContainText( 'Your changes to Update the opening hours aren\'t saved.' );
	await dialog.getByRole( 'button', { name: 'Keep editing' } ).click();
	await expect( page.getByLabel( 'When to use' ) ).toHaveValue( 'When asked about hours.' );
	await page.getByRole( 'button', { name: /^Tidy up the media library/ } ).click();
	await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Discard' } ).click();
	await expect( page.getByRole( 'button', { name: /^Tidy up the media library/ } ) ).toHaveAttribute( 'aria-expanded', 'true' );
	expect( await writes( page, /\/admin\/skills/ ) ).toEqual( [] );
} );

test( 'Skills: a built-in is read-only; Duplicate to edit opens the copy, turns the built-in off, says so', async ( { page } ) => {
	await skills( page );
	await page.getByRole( 'button', { name: /^Write and publish a post/ } ).click();
	const region = page.getByRole( 'region', { name: /^Write and publish a post/ } );
	await expect( region.locator( '.notice' ) ).toContainText( 'This is a built-in skill.' );
	await expect( region.locator( 'input, textarea' ) ).toHaveCount( 0 );
	await expect( region.locator( '.sr-preview h4' ) ).toHaveText( 'Write and publish a post' );
	await region.getByRole( 'button', { name: 'Duplicate to edit' } ).click();
	await expect( toast( page ) ).toContainText( 'Copied to “Write and publish a post (copy)”. The built-in is turned off, so apps use your copy.' );
	await expect( page.locator( '#flareo-skill-name-write-and-publish-a-post-copy' ) ).toBeFocused();
	await expect( page.getByRole( 'checkbox', { name: 'Use “Write and publish a post”' } ) ).not.toBeChecked();
	await expect( row( page, 'write-and-publish-a-post-copy' ).locator( '.badge' ) ).toHaveText( 'Custom' );
	expect( await writes( page, /\/admin\/skills/ ) ).toEqual( [ [ 'POST', '/admin/skills/write-and-publish-a-post/duplicate', undefined ] ] );
} );

test( 'Skills: Add skill → New skill card; empty fields stop it inline; a taken name is the server\'s toast; then it saves @mobile', async ( { page } ) => {
	await skills( page );
	await page.getByRole( 'button', { name: 'Add skill' } ).click();
	await expect( page.getByRole( 'heading', { name: 'New skill' } ) ).toBeFocused();
	await expect( page.getByRole( 'button', { name: 'Add skill' } ) ).toHaveCount( 0 );
	await expect( page.locator( '.srow--open .badge' ).first() ).toHaveText( 'Not saved yet' );
	await expect( page.getByRole( 'button', { name: 'Delete skill' } ) ).toHaveCount( 0 );
	await page.getByLabel( 'Name' ).fill( 'Manage Users Safely' );
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( page.getByText( 'Add a “When to use” line, so apps know when to load it.' ) ).toBeVisible();
	await expect( page.getByLabel( 'When to use' ) ).toBeFocused();
	expect( await writes( page, /\/admin\/skills/ ) ).toEqual( [] );
	await page.getByLabel( 'When to use' ).fill( 'When asked to add a team member.' );
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( toast( page ) ).toContainText( 'A skill called “Manage Users Safely” already exists. Choose another name.' );
	await page.getByLabel( 'Name' ).fill( 'Add a team member' );
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( toast( page ).last() ).toContainText( 'Skill saved.' );
	await expect( row( page, 'add-a-team-member' ) ).toHaveClass( /srow--open/ );
	await expect( page.getByRole( 'heading', { name: 'New skill' } ) ).toHaveCount( 0 );
	await noOverflow( page );
} );

test( 'Skills: Cancel on an untouched New skill closes with no prompt; Delete asks, then focus moves on', async ( { page } ) => {
	await skills( page );
	await page.getByRole( 'button', { name: 'Add skill' } ).click();
	await page.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
	await expect( page.getByRole( 'button', { name: 'Add skill' } ) ).toBeFocused();
	await page.getByRole( 'button', { name: /^Update the opening hours/ } ).click();
	await page.getByRole( 'button', { name: 'Delete skill' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Delete “Update the opening hours”?' } );
	await expect( dialog ).toContainText( 'Apps stop seeing it right away. This can\'t be undone.' );
	await dialog.getByRole( 'button', { name: 'Delete skill' } ).click();
	await expect( row( page, 'update-the-opening-hours' ) ).toHaveCount( 0 );
	await expect( page.getByRole( 'button', { name: /^Work with SEO/ } ) ).toBeFocused();
	expect( await writes( page, /\/admin\/skills/ ) ).toEqual( [ [ 'DELETE', '/admin/skills/update-the-opening-hours', undefined ] ] );
} );

test( 'Skills: search filters by name and when-to-use; no match offers Clear search', async ( { page } ) => {
	await skills( page );
	const search = page.getByRole( 'searchbox', { name: 'Search skills…' } );
	await search.fill( 'alt text' );
	await expect( page.locator( '.srow' ) ).toHaveCount( 1 );
	await search.fill( 'zebra' );
	await expect( page.getByRole( 'status' ).filter( { hasText: 'No skills match “zebra”.' } ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Clear search' } ).click();
	await expect( page.locator( '.srow' ) ).toHaveCount( 6 );
} );

test( 'Skills: empty, and the 100-skill limit (Add is aria-disabled and points to the notice)', async ( { page } ) => {
	await skills( page, '&skills=empty' );
	await expect( page.getByRole( 'heading', { name: 'No skills yet' } ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Add skill' } ).click();
	await expect( page.getByRole( 'heading', { name: 'New skill' } ) ).toBeFocused();
	await skills( page, '&skills=full' );
	const add = page.getByRole( 'button', { name: 'Add skill' } );
	await expect( add ).toHaveAttribute( 'aria-disabled', 'true' );
	await expect( page.locator( '.notice--warning' ) ).toHaveText( 'You have 100 skills, the most a site can have. Delete one to add another.' );
	await add.click( { force: true } ); // Playwright waits on aria-disabled; a real click focuses the notice
	await expect( page.locator( '#flareo-skills-limit' ) ).toBeFocused();
	await expect( page.getByRole( 'heading', { name: 'New skill' } ) ).toHaveCount( 0 );
} );

/* ------------------------------------------------------------------ Rules */

const meter = ( p: Page ) => p.getByRole( 'meter' );

test( 'Rules: an ordered list with the meter; editing an on rule moves the meter; Save → "Rule saved." @mobile', async ( { page } ) => {
	await rules( page );
	await expect( page.locator( 'ol.sr-list > li' ) ).toHaveCount( 5 );
	await expect( page.locator( '#flareo-rules-meter' ) ).toHaveText( '291 of 6,000 characters used by rules that are on' );
	await expect( meter( page ) ).toHaveAttribute( 'aria-valuenow', '291' );
	await expect( page.getByText( 'Apps read rules from top to bottom.' ) ).toBeVisible();
	const text = page.getByRole( 'textbox', { name: 'Rule 1', exact: true } );
	await text.fill( 'Write plainly.' );
	await expect( meter( page ) ).toHaveAttribute( 'aria-valuenow', String( 291 - 61 + 14 ) );
	await expect( page.locator( '.rrow' ).first().locator( '.sr-count' ) ).toHaveText( '14 / 1,000' );
	await page.locator( '.rrow' ).first().getByRole( 'button', { name: 'Save' } ).click();
	await expect( toast( page ) ).toContainText( 'Rule saved.' );
	expect( await writes( page, /\/admin\/rules/ ) ).toEqual( [ [ 'PUT', '/admin/rules/11', { text: 'Write plainly.' } ] ] );
	await expect( page.locator( '.rrow' ).first().getByRole( 'button', { name: 'Save' } ) ).toHaveCount( 0 );
	// Cancel puts the text back.
	await page.getByRole( 'textbox', { name: 'Rule 2', exact: true } ).fill( 'Changed' );
	await page.locator( '.rrow' ).nth( 1 ).getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( page.getByRole( 'textbox', { name: 'Rule 2', exact: true } ) ).toHaveValue( /^Never publish/ );
	await noOverflow( page );
	expect( await axe( page ) ).toEqual( [] );
} );

test( 'Rules: near the limit warns; turning a rule on that would go over is refused under its row, with no request', async ( { page } ) => {
	await rules( page, '&rules=near' );
	await expect( page.locator( '.progress--warning' ) ).toBeVisible();
	await expect( page.getByText( 'Almost full. Shorten a rule or turn one off.' ) ).toBeVisible();
	const sw = page.getByRole( 'checkbox', { name: 'Use rule 5' } );
	await sw.click( { force: true } );
	await expect( sw ).not.toBeChecked();
	await expect( page.locator( '.rrow' ).nth( 4 ).getByRole( 'alert' ) ).toHaveText( 'Rules that are on can\'t be longer than 6,000 characters in total. Shorten a rule or turn one off.' );
	expect( await writes( page, /\/admin\/rules/ ) ).toEqual( [] );
	// A longer text on an on rule that would go over: Save is aria-disabled, with the same message.
	await page.getByRole( 'textbox', { name: 'Rule 1', exact: true } ).fill( 'x'.repeat( 900 ) );
	await expect( page.locator( '.rrow' ).first().getByRole( 'button', { name: 'Save' } ) ).toHaveAttribute( 'aria-disabled', 'true' );
	await expect( page.locator( '.rrow' ).first().getByRole( 'alert' ) ).toContainText( '6,000 characters in total' );
} );

test( 'Rules: keyboard reorder: Space picks up, arrows move (announced), Enter saves the order; Esc puts it back', async ( { page } ) => {
	await rules( page );
	const grip = page.getByRole( 'button', { name: 'Move rule 3' } );
	await grip.focus();
	await page.keyboard.press( 'Space' );
	await expect( page.locator( '.rrow--grabbed' ) ).toHaveCount( 1 );
	await expect( page.locator( '.rrow--grabbed .field__hint' ) ).toHaveText( 'Use the arrow keys to move it, then Enter.' );
	await page.keyboard.press( 'ArrowUp' );
	await page.keyboard.press( 'ArrowUp' );
	await expect( page.locator( '[aria-live="polite"]' ) ).toHaveText( 'Rule moved to position 1 of 5.' );
	await expect( page.locator( '#flareo-rule-grip-13' ) ).toBeFocused();
	await page.keyboard.press( 'Enter' );
	await expect( page.locator( '.rrow--grabbed' ) ).toHaveCount( 0 );
	expect( await writes( page, /\/admin\/rules/ ) ).toEqual( [ [ 'PUT', '/admin/rules/order', { ids: [ 13, 11, 12, 14, 15 ] } ] ] );
	await expect( page.getByRole( 'textbox', { name: 'Rule 1', exact: true } ) ).toHaveValue( /^Use British spelling/ );
	// Esc puts it back and saves nothing.
	await page.locator( '#flareo-rule-grip-15' ).focus();
	await page.keyboard.press( 'Enter' );
	await page.keyboard.press( 'ArrowUp' );
	await page.keyboard.press( 'Escape' );
	await expect( page.getByRole( 'textbox', { name: 'Rule 5', exact: true } ) ).toHaveValue( /^During the December sale/ );
	expect( await writes( page, /\/admin\/rules/ ) ).toHaveLength( 1 );
} );

test( 'Rules: drag by the grip reorders and saves on release', async ( { page } ) => {
	await rules( page );
	const from = await page.locator( '#flareo-rule-grip-11' ).boundingBox();
	const to = await page.locator( '.rrow' ).nth( 2 ).boundingBox();
	await page.mouse.move( from!.x + from!.width / 2, from!.y + from!.height / 2 );
	await page.mouse.down();
	await page.mouse.move( from!.x + 10, to!.y + to!.height - 4, { steps: 8 } );
	await page.mouse.up();
	await expect.poll( () => writes( page, /\/admin\/rules\/order/ ) ).toEqual( [ [ 'PUT', '/admin/rules/order', { ids: [ 12, 13, 11, 14, 15 ] } ] ] );
} );

test( 'Rules: Add rule (example placeholder, on), Cancel removes it; Delete asks first', async ( { page } ) => {
	await rules( page );
	await page.getByRole( 'button', { name: 'Add rule' } ).click();
	const fresh = page.getByRole( 'textbox', { name: 'Rule 6', exact: true } );
	await expect( fresh ).toBeFocused();
	await expect( fresh ).toHaveAttribute( 'placeholder', /^(Write in plain|Never publish|Use British)/ );
	await expect( page.getByRole( 'checkbox', { name: 'Use rule 6' } ) ).toBeChecked();
	await fresh.fill( 'Sign posts as “The Acme team”.' );
	await page.locator( '.rrow' ).last().getByRole( 'button', { name: 'Save' } ).click();
	await expect( toast( page ) ).toContainText( 'Rule saved.' );
	expect( await writes( page, /\/admin\/rules/ ) ).toEqual( [ [ 'POST', '/admin/rules', { text: 'Sign posts as “The Acme team”.', enabled: true } ] ] );
	await page.getByRole( 'button', { name: 'Add rule' } ).click();
	await page.locator( '.rrow' ).last().getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( page.locator( '.rrow' ) ).toHaveCount( 6 );
	await page.getByRole( 'button', { name: 'Delete rule 2' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Delete this rule?' } );
	await expect( dialog ).toContainText( 'Apps stop following it right away.' );
	await dialog.getByRole( 'button', { name: 'Delete' } ).click();
	await expect( page.locator( '.rrow' ) ).toHaveCount( 5 );
	await expect( page.locator( '#flareo-rule-grip-13' ) ).toBeFocused();
} );

test( 'Rules: empty state with its own Add rule field (disabled while empty) @mobile', async ( { page } ) => {
	await rules( page, '&rules=empty' );
	await expect( page.getByRole( 'heading', { name: 'No rules yet' } ) ).toBeVisible();
	await expect( page.locator( '#flareo-rules-meter' ) ).toHaveText( '0 of 6,000 characters used by rules that are on' );
	const add = page.getByRole( 'button', { name: 'Add rule' } );
	await expect( add ).toHaveAttribute( 'aria-disabled', 'true' );
	await page.getByLabel( 'Add rule' ).fill( 'Write in plain English.' );
	await add.click();
	await expect( page.getByRole( 'textbox', { name: 'Rule 1', exact: true } ) ).toHaveValue( 'Write in plain English.' );
	await noOverflow( page );
} );

test( 'Skills and Rules in dark and at 375: no overflow, axe clean', async ( { page } ) => {
	await page.addInitScript( () => window.localStorage.setItem( 'flareo-admin-theme', 'dark' ) );
	await page.setViewportSize( { width: 375, height: 800 } );
	await skills( page );
	await page.getByRole( 'button', { name: /^Update the opening hours/ } ).click();
	await expect( page.getByLabel( 'Name' ) ).toBeVisible();
	await noOverflow( page );
	expect( await axe( page ) ).toEqual( [] );
	await rules( page );
	await noOverflow( page );
	expect( await axe( page ) ).toEqual( [] );
} );

/* --------------------------------------------------------- Chatbot switches */

test( 'Chatbot → Instructions: Follow Rules and Use Skills (off), before "Try with real AI"; they save with the bar', async ( { page } ) => {
	await page.goto( '/?screen=settings#agent' );
	const follow = page.getByRole( 'checkbox', { name: /^Follow Rules/ } );
	const use = page.getByRole( 'checkbox', { name: /^Use Skills/ } );
	await expect( follow ).not.toBeChecked();
	await expect( use ).not.toBeChecked();
	const labels = await page.locator( '.instructions .toggle' ).allTextContents();
	expect( labels.findIndex( ( t ) => t.startsWith( 'Follow Rules' ) ) ).toBeLessThan( labels.findIndex( ( t ) => t.startsWith( 'Try with real AI' ) ) );
	await expect( page.getByText( 'Visitors may see their effect in answers, so leave out anything private.' ) ).toBeVisible();
	await expect( page.getByText( 'No rules or skills yet.' ) ).toHaveCount( 0 ); // the mock site has some
	await use.check( { force: true } );
	await page.locator( '.save-bar' ).getByRole( 'button', { name: /^Sav/ } ).click();
	await expect( page.locator( '.save-bar__message' ) ).toHaveText( 'All changes saved' );
	expect( ( await calls( page ) ).filter( ( c ) => c.method === 'POST' && c.path.includes( '/admin/settings' ) ).map( ( c ) => c.data ) ).toEqual( [ { use_skills: true } ] );
	await expect( page.getByText( 'The chatbot\'s search index is updating to include your skills.' ) ).toBeVisible();
} );

test( 'Chatbot switches: with no rules or skills, a hint links to Context → Rules @mobile', async ( { page } ) => {
	await page.goto( '/?screen=settings&rules=empty&skills=empty#agent' );
	await expect( page.getByText( 'No rules or skills yet.' ) ).toBeVisible();
	await expect( page.getByRole( 'link', { name: 'Add them in Context.' } ) ).toHaveAttribute( 'href', /page=flareo-context&tab=rules$/ );
	await expect( page.getByRole( 'checkbox', { name: /^Follow Rules/ } ) ).toBeEnabled();
} );
