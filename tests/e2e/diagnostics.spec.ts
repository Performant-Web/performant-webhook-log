import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// Copy diagnostics (CORE C8, #61). On a plain-HTTP admin the browser has no
// navigator.clipboard, and a refused copy must still show the text in the textarea.
const SCREEN = '/wp-admin/admin.php?page=perfwhlog';

test.describe( 'Copy diagnostics without the clipboard API', () => {
	test( 'shows the textarea with the diagnostics when navigator.clipboard is missing', async ( { page } ) => {
		await page.addInitScript( () => {
			Object.defineProperty( window.navigator, 'clipboard', { value: undefined, configurable: true } );
		} );

		await page.goto( SCREEN );
		await page.locator( '#perfwhlog-copy-diagnostics' ).click();

		const area = page.locator( '#perfwhlog-diagnostics-text' );
		await expect( area ).toBeVisible();
		await expect( area ).toHaveValue( /== Problems detected ==/ );
	} );
} );
