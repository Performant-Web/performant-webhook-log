/* Delete button of the detail view. Needs JS: it calls the REST route with the wp_rest nonce. */
( function () {
	'use strict';
	const cfg = window.perfwhlogAdmin;
	const box = document.getElementById( 'perfwhlog-actions' );
	if ( ! cfg || ! box ) {
		return;
	}

	// The Incoming tab's view deletes through its own route and returns to its own list.
	const incoming = box.hasAttribute( 'data-incoming' ) && cfg.incoming;
	const root = incoming ? cfg.incoming.root : cfg.root;
	const listUrl = incoming ? cfg.incoming.listUrl : cfg.listUrl;

	const button = document.createElement( 'button' );
	button.type = 'button';
	button.className = 'button button-link-delete';
	button.textContent = cfg.i18n.delete;
	box.appendChild( button );

	let notice = null;

	function showError( message ) {
		if ( notice ) {
			notice.remove();
		}
		notice = document.createElement( 'div' );
		notice.className = 'notice notice-error inline';
		notice.setAttribute( 'role', 'alert' );
		const text = document.createElement( 'p' );
		text.textContent = message + ' ';
		const retry = document.createElement( 'button' );
		retry.type = 'button';
		retry.className = 'button';
		retry.textContent = cfg.i18n.tryAgain;
		retry.addEventListener( 'click', remove );
		text.appendChild( retry );
		notice.appendChild( text );
		box.parentNode.insertBefore( notice, box.nextSibling );
		button.disabled = false;
	}

	function remove() {
		button.disabled = true;
		window
			.fetch( root + box.getAttribute( 'data-id' ), {
				method: 'DELETE',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce },
			} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					if ( response.ok ) {
						window.location.href = listUrl;
						return;
					}
					showError( ( data && data.message ) || cfg.i18n.failed );
				} );
			} )
			.catch( function () {
				showError( cfg.i18n.failed );
			} );
	}

	button.addEventListener( 'click', remove );
} )();

/*
 * "Send again" (SPEC F7). One request per confirmed press: never on load, in a loop or on a timer.
 * The button is in the page but hidden; without this script it stays hidden, as it needs the REST nonce.
 */
( function () {
	'use strict';
	const cfg = window.perfwhlogAdmin;
	const box = document.getElementById( 'perfwhlog-resend' );
	const button = document.getElementById( 'perfwhlog-resend-button' );
	if ( ! cfg || ! box || ! button ) {
		return;
	}
	const label = button.textContent;
	let notice = null;
	button.hidden = false;

	function show( kind, message, link, retry ) {
		if ( notice ) {
			notice.remove();
		}
		notice = document.createElement( 'div' );
		notice.className = 'notice notice-' + kind + ' inline';
		notice.setAttribute( 'role', 'error' === kind ? 'alert' : 'status' );
		const text = document.createElement( 'p' );
		text.textContent = message;
		if ( link ) {
			const a = document.createElement( 'a' );
			a.href = link;
			a.textContent = cfg.i18n.viewNew;
			text.append( ' ', a );
		}
		if ( retry ) {
			const again = document.createElement( 'button' );
			again.type = 'button';
			again.className = 'button';
			again.textContent = cfg.i18n.tryAgain;
			again.addEventListener( 'click', send );
			text.append( ' ', again );
		}
		notice.appendChild( text );
		box.insertBefore( notice, button.parentNode.nextSibling );
		button.disabled = false;
		button.textContent = label;
	}

	function done( data ) {
		const code = Number( data.code ) || 0;
		let link = null;
		if ( data.row_id > 0 ) {
			link = cfg.entryUrl + '&delivery=' + Number( data.row_id );
		}
		show(
			code >= 200 && code <= 302 ? 'success' : 'warning',
			cfg.i18n.sentAgain.replace( '%s', data.result ) +
				( data.note ? ' ' + data.note : '' ),
			link,
			false
		);
	}

	function send() {
		button.disabled = true;
		button.textContent = cfg.i18n.sending;
		window
			.fetch( cfg.root + box.getAttribute( 'data-id' ) + '/resend', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce },
			} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					if ( response.ok ) {
						done( data );
						return;
					}
					show(
						'error',
						( data && data.message ) || cfg.i18n.resendFailed,
						null,
						response.status >= 500
					);
				} );
			} )
			.catch( function () {
				show( 'error', cfg.i18n.resendFailed, null, true );
			} );
	}

	button.addEventListener( 'click', function () {
		const host = box.getAttribute( 'data-host' );
		// The browser's own dialog: no build step, keyboard and screen-reader accessible (issue #33's decision).
		// eslint-disable-next-line no-alert
		if ( window.confirm( cfg.i18n.confirm.replace( '%s', host ) ) ) {
			send();
		}
	} );
} )();

/* "Delete stored bodies now" (SPEC F5): repeats the call while the server says it is not done. Hidden without JS. */
( function () {
	'use strict';
	const cfg = window.perfwhlogAdmin;
	const button = document.getElementById( 'perfwhlog-delete-bodies' );
	const result = document.getElementById( 'perfwhlog-delete-bodies-result' );
	if ( ! cfg || ! button || ! result ) {
		return;
	}
	button.hidden = false;

	function run( total ) {
		return window
			.fetch( cfg.bodiesUrl, {
				method: 'DELETE',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce },
			} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					if ( ! response.ok ) {
						throw new Error( 'failed' );
					}
					const sum = total + Number( data.cleared || 0 );
					return data.done ? sum : run( sum );
				} );
			} );
	}

	button.addEventListener( 'click', function () {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( cfg.i18n.confirmBodies ) ) {
			return;
		}
		button.disabled = true;
		result.textContent = '';
		run( 0 )
			.then( function ( total ) {
				result.textContent = cfg.i18n.bodiesDeleted.replace(
					'%s',
					total
				);
			} )
			.catch( function () {
				result.textContent = cfg.i18n.bodiesFailed;
			} )
			.then( function () {
				button.disabled = false;
			} );
	} );
} )();

/* "Copy diagnostics" (CORE C8): fetches the text on click, so the list render runs no extra query. Hidden without JS. */
( function () {
	'use strict';
	const cfg = window.perfwhlogAdmin;
	const button = document.getElementById( 'perfwhlog-copy-diagnostics' );
	const area = document.getElementById( 'perfwhlog-diagnostics-text' );
	if ( ! cfg || ! button || ! area ) {
		return;
	}
	button.hidden = false;

	function fallback( text, message ) {
		area.value = text;
		area.hidden = false;
		area.select();
		window.wp.a11y.speak( message );
	}

	// On a plain-HTTP admin navigator.clipboard is undefined. A refused copy must still
	// show the text, so both a missing API and a rejected write go to the fallback.
	function copy( text ) {
		if ( ! window.navigator.clipboard ) {
			fallback( text, cfg.i18n.copyFailed );
			return Promise.resolve();
		}
		return Promise.resolve()
			.then( function () {
				return window.navigator.clipboard.writeText( text );
			} )
			.then(
				function () {
					window.wp.a11y.speak( cfg.i18n.copied );
				},
				function () {
					fallback( text, cfg.i18n.copyFailed );
				}
			);
	}

	button.addEventListener( 'click', function () {
		button.disabled = true;
		area.hidden = true;
		window
			.fetch( cfg.diagUrl, {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce },
			} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'failed' );
				}
				return response.json();
			} )
			.then(
				function ( data ) {
					return copy( data.text );
				},
				function () {
					window.wp.a11y.speak( cfg.i18n.loadFailed );
				}
			)
			.then( function () {
				button.disabled = false;
			} );
	} );
} )();
