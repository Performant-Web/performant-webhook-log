import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { APIRequestContext } from '@playwright/test';
import { securityProbe, testsCli, wpCli } from '../utils/debug-log';
import { labRequests, webhookLab } from '../utils/lab';
import { submitLoginForm } from '../utils/login';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const NAMESPACE = '/performant-webhook-log/v1';
// WordPress's own index of our namespace comes first (it lists routes and carries no data of ours); then
// the routes of Rest\Routes (SPEC §9 component 14) and Admin\Diagnostics' (CORE C8).
const REST: string[] = [
	NAMESPACE,
	`${ NAMESPACE }/deliveries`,
	`${ NAMESPACE }/deliveries/(?P<id>\\d+)`,
	`${ NAMESPACE }/bodies`,
	`${ NAMESPACE }/deliveries/(?P<id>\\d+)/resend`,
	// Rest\IncomingRoutes (SPEC §9 component 20).
	`${ NAMESPACE }/incoming`,
	`${ NAMESPACE }/incoming/(?P<id>\\d+)`,
	`${ NAMESPACE }/incoming/paths`,
	`${ NAMESPACE }/diagnostics`,
];
const AJAX: string[] = [];
// Rows of the log are not changed by these: they save settings, remember a dismissal, and add or remove
// one of the owner's incoming paths (Admin\SettingsTab, F12).
const ADMIN_POST: string[] = [
	'admin_post_perfwhlog_add_path',
	'admin_post_perfwhlog_dismiss_disabled',
	'admin_post_perfwhlog_remove_path',
	'admin_post_perfwhlog_save_settings',
];

const SEED = 'wp eval-file wp-content/plugins/performant-webhook-log/tests/e2e/fixtures/seed-free-features.php';
const SUBSCRIBER_PASSWORD = 'subscriber-pass-1';

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };
type Call = { method: 'GET' | 'POST' | 'PUT' | 'DELETE'; path: string };

/** Every route of ours that answers someone (the namespace index is WordPress's own and public). */
function calls( rowId: string ): Call[] {
	return [
		{ method: 'GET', path: '/deliveries' },
		{ method: 'GET', path: `/deliveries/${ rowId }` },
		{ method: 'DELETE', path: `/deliveries/${ rowId }` },
		{ method: 'DELETE', path: '/bodies' },
		{ method: 'POST', path: `/deliveries/${ rowId }/resend` },
		{ method: 'GET', path: '/incoming' },
		{ method: 'GET', path: `/incoming/${ rowId }` },
		{ method: 'DELETE', path: `/incoming/${ rowId }` },
		{ method: 'GET', path: '/incoming/paths' },
		{ method: 'PUT', path: '/incoming/paths' },
		{ method: 'GET', path: '/diagnostics' },
	];
}

async function send( request: APIRequestContext, call: Call, nonce?: string ): Promise< number > {
	const response = await request.fetch( `/?rest_route=${ NAMESPACE }${ call.path }`, {
		method: call.method,
		headers: nonce === undefined ? {} : { 'X-WP-Nonce': nonce },
	} );
	return response.status();
}

async function nonceFor( request: APIRequestContext, action: string ): Promise< string > {
	const response = await request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ action }` );
	return ( ( await response.json() ) as Probe ).nonce;
}

const restNonce = ( request: APIRequestContext ) => nonceFor( request, 'wp_rest' );

/** Every option of ours, as stored: what an admin-post request must not change when it is refused. */
function ourOptions(): string {
	return wpCli( "option list --search='perfwhlog_*' --format=json" );
}

/** The admin-post actions, each as a request that would change an option if it were accepted. */
function adminPostCalls( nonce: ( action: string ) => string | undefined ): { name: string; send: ( request: APIRequestContext ) => Promise< number > }[] {
	const post = ( request: APIRequestContext, action: string, nonceAction: string, data: Record< string, string > ) =>
		request
			.fetch( `/wp-admin/admin-post.php?action=${ action }`, {
				method: 'POST',
				form: { ...data, ...( nonce( nonceAction ) === undefined ? {} : { _wpnonce: nonce( nonceAction ) as string } ) },
				maxRedirects: 0,
			} )
			.then( ( response ) => response.status() );
	return [
		{ name: 'perfwhlog_save_settings', send: ( request ) => post( request, 'perfwhlog_save_settings', 'perfwhlog_settings', { retention: '90', keep_data: '1', 'bodies[]': 'order.created' } ) },
		{ name: 'perfwhlog_dismiss_disabled', send: ( request ) => post( request, 'perfwhlog_dismiss_disabled&row=7', 'perfwhlog_dismiss_7', {} ) },
		{ name: 'perfwhlog_add_path', send: ( request ) => post( request, 'perfwhlog_add_path', 'perfwhlog_add_path', { path: '/e2e-security-path' } ) },
		{ name: 'perfwhlog_remove_path', send: ( request ) => post( request, 'perfwhlog_remove_path', 'perfwhlog_remove_path', { path: '/e2e-security-path' } ) },
	];
}

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test.describe( 'REST routes refuse', () => {
		test.beforeAll( () => webhookLab( 'on' ) );
		test.afterAll( () => {
			testsCli( `${ SEED } 0` );
			webhookLab( 'off' );
		} );

		test( 'anonymous users, subscribers and a missing or wrong nonce, and nothing changes', async ( { browser, page, requestUtils } ) => {
			const rowId = testsCli( SEED ).trim();
			expect( rowId ).toMatch( /^[1-9]\d*$/ );
			labRequests(); // Forget the seeding delivery.

			const login = `subscriber${ Date.now() }`;
			await requestUtils.createUser( { username: login, email: `${ login }@example.com`, password: SUBSCRIBER_PASSWORD, roles: [ 'subscriber' ] } );
			const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
			const subscriber = await context.newPage();
			await submitLoginForm( subscriber, login, SUBSCRIBER_PASSWORD );
			const subscriberNonce = await restNonce( subscriber.request );
			expect( subscriberNonce, "the subscriber's own valid nonce" ).toMatch( /^[0-9a-f]+$/ );

			const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
			for ( const call of calls( rowId ) ) {
				const label = `${ call.method } ${ call.path }`;
				expect( await send( anonymous.request, call ), `${ label }: anonymous` ).toBe( 401 );
				expect( await send( subscriber.request, call, subscriberNonce ), `${ label }: a subscriber with a valid nonce` ).toBe( 403 );
				expect( await send( page.request, call ), `${ label }: the administrator without a nonce` ).toBe( 401 );
				expect( await send( page.request, call, 'wrongnonce' ), `${ label }: the administrator with a wrong nonce` ).toBe( 403 );
			}

			// Nothing changed: no send, and the row is still there.
			expect( labRequests(), 'no delivery was sent' ).toEqual( [] );
			const adminNonce = await restNonce( page.request );
			expect( await send( page.request, { method: 'GET', path: `/deliveries/${ rowId }` }, adminNonce ), 'the row is still there' ).toBe( 200 );

			await context.close();
			await anonymous.close();
		} );
	} );
	test( 'admin-post actions refuse anonymous users, subscribers and a missing or wrong nonce, and nothing changes', async ( { browser, page, requestUtils } ) => {
		const login = `subscriber${ Date.now() }`;
		await requestUtils.createUser( { username: login, email: `${ login }@example.com`, password: SUBSCRIBER_PASSWORD, roles: [ 'subscriber' ] } );
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const subscriber = await context.newPage();
		await submitLoginForm( subscriber, login, SUBSCRIBER_PASSWORD );
		const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const before = ourOptions();

		for ( const { name, send: sendTo } of adminPostCalls( () => undefined ) ) {
			// No nonce: the administrator is stopped by the nonce check, the subscriber by the capability check.
			expect.soft( await sendTo( page.request ), `${ name }: the administrator without a nonce` ).toBe( 403 );
			expect.soft( await sendTo( subscriber.request ), `${ name }: a subscriber without a nonce` ).toBe( 403 );
			await sendTo( anonymous.request ); // Nothing handles it for anonymous users: it must change nothing.
		}
		const actions = [ 'perfwhlog_settings', 'perfwhlog_dismiss_7', 'perfwhlog_add_path', 'perfwhlog_remove_path' ];
		const asSubscriber = await Promise.all( actions.map( ( action ) => nonceFor( subscriber.request, action ) ) );
		const own = ( action: string ) => asSubscriber[ actions.indexOf( action ) ];
		for ( const { name, send: sendTo } of adminPostCalls( own ) ) {
			expect.soft( await sendTo( subscriber.request ), `${ name }: a subscriber with their own valid nonce` ).toBe( 403 );
		}
		for ( const { name, send: sendTo } of adminPostCalls( () => 'wrongnonce' ) ) {
			expect.soft( await sendTo( page.request ), `${ name }: the administrator with a wrong nonce` ).toBe( 403 );
		}

		expect( ourOptions(), 'no option of ours changed' ).toBe( before );
		await context.close();
		await anonymous.close();
	} );
} );
