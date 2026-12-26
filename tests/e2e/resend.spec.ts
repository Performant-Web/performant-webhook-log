import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { labRequests, webhookLab } from './utils/lab';

// F7 main flow: Send again on the detail view, with the duplicate warning and the result (SPEC §12 `resend`).
const SEED = 'wp eval-file wp-content/plugins/performant-webhook-log/tests/e2e/fixtures/seed-resend.php';
const CONFIRM =
	'This sends this webhook again to ok.lab.test. If the receiver already got it, it may create a duplicate, such as a second order.';

test.describe( 'Send again', () => {
	test.beforeAll( () => {
		webhookLab( 'on' );
	} );

	test.afterAll( () => {
		testsCli( `${ SEED } 0` );
		webhookLab( 'off' );
	} );

	test( 'confirms, sends once, shows the result and refuses a second press at once', async ( { page } ) => {
		const rowId = testsCli( SEED ).trim();
		expect( rowId ).toMatch( /^[1-9]\d*$/ );
		labRequests(); // Forget the seeding delivery.

		await page.goto( `/wp-admin/admin.php?page=perfwhlog&delivery=${ rowId }` );
		await expect( page.getByText( "Sent with today's data, not the stored copy." ) ).toBeVisible();
		const button = page.getByRole( 'button', { name: 'Send again' } );

		let message = '';
		page.once( 'dialog', ( dialog ) => {
			message = dialog.message();
			void dialog.dismiss();
		} );
		await button.click();
		expect( message ).toBe( CONFIRM );
		await expect( button ).toBeEnabled();
		expect( labRequests(), 'cancel sends nothing' ).toHaveLength( 0 );

		page.once( 'dialog', ( dialog ) => void dialog.accept() );
		await button.click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Sent again: Delivered (200).' );
		expect( labRequests() ).toHaveLength( 1 );
		const newEntry = page.getByRole( 'link', { name: 'View the new entry' } );
		const newUrl = await newEntry.getAttribute( 'href' );
		expect( newUrl ).toMatch( /delivery=\d+/ );

		page.once( 'dialog', ( dialog ) => void dialog.accept() );
		await button.click();
		await expect( page.locator( '.notice-error' ) ).toContainText( 'Already sent just now' );
		expect( labRequests(), 'a refused press sends nothing' ).toHaveLength( 0 );

		await page.goto( newUrl as string );
		const resendOf = page.locator( 'tr', { has: page.locator( 'th', { hasText: 'Resend of' } ) } );
		await expect( resendOf ).toContainText( `Entry ${ rowId }` );
	} );
} );
