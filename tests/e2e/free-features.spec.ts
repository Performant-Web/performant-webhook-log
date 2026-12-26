import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { labRequests, webhookLab } from './utils/lab';
import { submitLoginForm } from './utils/login';

// SPEC §12 `free-features` (P2, §7, PRINCIPLES P7): log, view and send again work with no licence code present.
// The flow runs as a shop manager, through the screen only.
const SCREEN = '/wp-admin/admin.php?page=perfwhlog';
const SEED = 'wp eval-file wp-content/plugins/performant-webhook-log/tests/e2e/fixtures/seed-free-features.php';
const SHOP_PASSWORD = 'shop-pass-1';
// No licence field, upgrade link or locked control on the screen; "Pro" only as a whole word.
const LICENCE_WORDS = /licen|upgrade|\bpro\b/i;

async function expectNoLicenceWords( page: Page ): Promise< void > {
	const text = await page.locator( '#wpbody-content' ).innerText();
	expect( text.match( LICENCE_WORDS ), 'the screen shows no licence wording' ).toBeNull();
}

test.describe( 'Free features', () => {
	test.beforeAll( () => {
		webhookLab( 'on' );
	} );

	test.afterAll( () => {
		testsCli( `${ SEED } 0` );
		webhookLab( 'off' );
	} );

	test( 'log, view and send again work for a shop manager with no licence code', async ( { browser, requestUtils } ) => {
		const login = `shopmgr${ Date.now() }`;
		await requestUtils.createUser( {
			username: login,
			email: `${ login }@example.com`,
			password: SHOP_PASSWORD,
			roles: [ 'shop_manager' ],
		} );
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		await submitLoginForm( page, login, SHOP_PASSWORD );

		const rowId = testsCli( SEED ).trim();
		expect( rowId ).toMatch( /^[1-9]\d*$/ );
		labRequests(); // Forget the seeding delivery.

		// Log: the delivery is listed with its result, and the screen has no licence wording.
		const response = await page.goto( SCREEN );
		expect( response?.status(), 'the log loads for a shop manager' ).toBe( 200 );
		const row = page.locator( 'table.wp-list-table tbody tr', { hasText: 'Delivered (200)' } ).first();
		await expect( row ).toBeVisible();
		await expectNoLicenceWords( page );

		// View: the detail shows the topic, destination, code and duration.
		await row.getByRole( 'link' ).click();
		await expect( page ).toHaveURL( new RegExp( `delivery=${ rowId }` ) );
		const detail = page.locator( '#wpbody-content' );
		await expect( detail ).toContainText( 'order.created' );
		await expect( detail ).toContainText( 'ok.lab.test' );
		await expect( detail ).toContainText( /\d+ ms/ );
		await expectNoLicenceWords( page );

		// Send again: one confirmed press sends once and shows the result.
		const button = page.getByRole( 'button', { name: 'Send again' } );
		page.once( 'dialog', ( dialog ) => void dialog.accept() );
		await button.click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Sent again: Delivered (200).' );
		expect( labRequests() ).toHaveLength( 1 );
		await expect( page.getByRole( 'link', { name: 'View the new entry' } ) ).toHaveAttribute( 'href', /delivery=\d+/ );
		await expectNoLicenceWords( page );

		await context.close();
	} );
} );
