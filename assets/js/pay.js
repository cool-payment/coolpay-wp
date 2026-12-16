/**
 * Order-pay page: opens the CoolPay popup with the session token. The popup's onSuccess only moves the
 * customer on to the thank-you page; the order is marked paid by the server (signed callback or session
 * status), never by this script.
 */
( function () {
	'use strict';

	var config = window.coolpayWcPay;
	var root = document.getElementById( 'coolpay-wc-pay' );
	if ( ! config || ! root ) {
		return;
	}
	var strings = config.strings || {};
	var message = root.querySelector( '.coolpay-wc-pay__message' );
	var button = document.getElementById( 'coolpay-wc-pay-button' );
	var leaving = false;
	var waitingForClose = false;
	var poller = null;
	var busy = false;
	var started = Date.now();

	function say( text, state ) {
		if ( message && text ) {
			message.textContent = text;
		}
		if ( state ) {
			root.setAttribute( 'data-state', state );
		}
	}

	function goToOrder( delay ) {
		if ( leaving ) {
			return;
		}
		leaving = true;
		if ( poller ) {
			window.clearTimeout( poller );
			poller = null;
		}
		window.setTimeout( function () {
			window.location.assign( config.thankYouUrl );
		}, delay || 0 );
	}

	function popupOpen() {
		var frames = document.getElementsByTagName( 'iframe' );
		for ( var i = 0; i < frames.length; i++ ) {
			if ( frames[ i ].src && 0 === frames[ i ].src.indexOf( config.popupOrigin + '/popup' ) ) {
				return true;
			}
		}
		return false;
	}

	// After a payment the popup shows its paid screen and closes by itself (or the customer closes it):
	// continue to the order as soon as it is gone, or after redirectDelay at most.
	function goToOrderWhenPopupCloses() {
		if ( waitingForClose || leaving ) {
			return;
		}
		waitingForClose = true;
		var waited = 0;
		var timer = window.setInterval( function () {
			waited += 250;
			if ( ! popupOpen() || waited >= ( config.redirectDelay || 10000 ) ) {
				window.clearInterval( timer );
				goToOrder( 0 );
			}
		}, 250 );
	}

	function useReloadButton() {
		if ( ! button ) {
			return;
		}
		button.textContent = strings.reload || 'Reload';
		button.onclick = function () {
			window.location.reload();
		};
	}

	// Every pollInterval at first; after slowAfter (about 15 minutes) only every slowInterval, so a tab left open
	// does not keep reading the payment status.
	function scheduleCheck() {
		if ( leaving ) {
			return;
		}
		var slow = Date.now() - started > ( config.slowAfter || 900000 );
		poller = window.setTimeout( checkStatus, slow ? config.slowInterval || 60000 : config.pollInterval || 5000 );
	}

	function checkStatus() {
		poller = null;
		if ( leaving || busy || ! config.statusUrl || ! window.fetch ) {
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
				if ( body && 'paid' === body.status ) {
					say( strings.paid, 'paid' );
					goToOrderWhenPopupCloses();
					return;
				}
				scheduleCheck();
			} )
			.catch( function () {
				busy = false;
				scheduleCheck();
			} );
	}

	function open() {
		if ( leaving ) {
			return;
		}
		if ( ! window.CoolPay || 'function' !== typeof window.CoolPay.pay ) {
			say( strings.loadError, 'error' );
			return;
		}
		say( strings.opening, 'open' );
		try {
			window.CoolPay.pay( config.token, {
				onSuccess: function () {
					// The popup shows its paid screen; the server confirms the payment on the next page.
					say( strings.paid, 'paid' );
					goToOrderWhenPopupCloses();
				},
				onError: function ( error ) {
					if ( error && 'checkout_session_closed' === error.code ) {
						if ( 'completed' === error.status ) {
							say( strings.paid, 'paid' );
							goToOrder( 1000 );
						} else {
							say( strings.expired, 'expired' );
							useReloadButton();
						}
						return;
					}
					say( ( error && error.message ) || strings.error, 'error' );
				},
				onClose: function () {
					if ( ! leaving ) {
						say( strings.closed, 'closed' );
					}
				},
			} );
		} catch ( err ) {
			say( strings.error, 'error' );
		}
	}

	if ( button ) {
		button.addEventListener( 'click', open );
	}
	if ( 'complete' === document.readyState ) {
		open();
	} else {
		window.addEventListener( 'load', open );
	}
	// Paid elsewhere (another tab, a bank app): move on as soon as the server knows.
	scheduleCheck();
} )();
