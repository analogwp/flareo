// D16: our Select is a button that opens a listbox (no native <select> left). These helpers stand in for Playwright's
// selectOption() / toHaveValue() on it: pick an option by its value, and read the chosen value from the trigger.
import { expect, type Locator } from '@playwright/test';

/** Opens the Select whose trigger is `trigger` and picks the option with this value (searching for it if the list is windowed). */
export async function choose( trigger: Locator, value: string ) {
	await trigger.click();
	const list = trigger.page().locator( `#${ ( await trigger.getAttribute( 'aria-controls' ) )!.replace( /:/g, '\\:' ) }` );
	const opt = list.locator( `[role="option"][data-value="${ value }"]` );
	if ( ! ( await opt.count() ) ) await trigger.page().locator( '.select__search' ).fill( value );
	await opt.click();
	await expect( trigger ).toHaveAttribute( 'data-value', value );
}

/** The labels a Select offers, in order (it opens and closes the list). */
export async function optionsOf( trigger: Locator ): Promise< string[] > {
	await trigger.click();
	const list = trigger.page().locator( `#${ ( await trigger.getAttribute( 'aria-controls' ) )!.replace( /:/g, '\\:' ) }` );
	const out = await list.locator( '[role="option"] .select__label' ).allTextContents();
	await trigger.page().keyboard.press( 'Escape' );
	return out;
}

/** The values a Select offers, in order (it opens and closes the list). */
export async function valuesOf( trigger: Locator ): Promise< string[] > {
	await trigger.click();
	const list = trigger.page().locator( `#${ ( await trigger.getAttribute( 'aria-controls' ) )!.replace( /:/g, '\\:' ) }` );
	const out = await list.locator( '[role="option"]' ).evaluateAll( ( o ) => o.map( ( x ) => ( x as HTMLElement ).dataset.value ?? '' ) );
	await trigger.page().keyboard.press( 'Escape' );
	return out;
}
