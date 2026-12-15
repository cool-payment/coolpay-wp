/**
 * Thank-you page: asks the store for the payment status until CoolPay has confirmed it.
 */
( function () {
	'use strict';

	var config = window.coolpayWcThankyou;
	var box = document.getElementById( 'coolpay-wc-status' );
	if ( ! config || ! box || ! window.fetch ) {
		return;
	}
	var text = box.querySelector( '.coolpay-wc-status__text' );
	var strings = config.strings || {};
	var started = Date.now();
	var timer = null;
	var busy = false;

	function render( status ) {
		box.setAttribute( 'data-status', status );
		if ( text && strings[ status ] ) {
			text.textContent = strings[ status ];
		}
	}

	function stop() {
		if ( timer ) {
			window.clearInterval( timer );
			timer = null;
		}
	}

	function poll() {
		if ( busy ) {
			return;
		}
		if ( Date.now() - started > ( config.maxDuration || 900000 ) ) {
			stop();
			render( 'timeout' );
			return;
		}
		busy = true;
		window
			.fetch( config.statusUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } } )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( body ) {
				busy = false;
				if ( ! body || ! body.status ) {
					return;
				}
				render( body.status );
				if ( 'pending' !== body.status ) {
					stop();
				}
			} )
			.catch( function () {
				busy = false;
			} );
	}

	if ( 'pending' === box.getAttribute( 'data-status' ) ) {
		poll();
		timer = window.setInterval( poll, config.interval || 3000 );
	}
} )();
