/* Delete button of the detail view. Needs JS: it calls the REST route with the wp_rest nonce. */
( function () {
	'use strict';
	const cfg = window.perfwhlogAdmin;
	const box = document.getElementById( 'perfwhlog-actions' );
	if ( ! cfg || ! box ) {
		return;
	}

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
			.fetch( cfg.root + box.getAttribute( 'data-id' ), {
				method: 'DELETE',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce },
			} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					if ( response.ok ) {
						window.location.href = cfg.listUrl;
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
