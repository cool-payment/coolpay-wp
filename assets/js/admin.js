/**
 * CoolPay settings page: "Test connection" (for the mode selected in the form) and copying the callback URL.
 */
( function () {
	'use strict';

	var config = window.coolpayWcAdmin;
	if ( ! config ) {
		return;
	}
	var strings = config.strings || {};

	var button = document.getElementById( 'coolpay-wc-test-connection' );
	var result = document.getElementById( 'coolpay-wc-test-result' );
	var warnings = document.getElementById( 'coolpay-wc-test-warnings' );

	// Warnings go on their own lines, in the warning style, apart from the (green) success line.
	function showWarnings( list ) {
		if ( ! warnings ) {
			return;
		}
		warnings.textContent = '';
		( list || [] ).forEach( function ( text ) {
			var line = document.createElement( 'p' );
			line.className = 'coolpay-wc-test-warning';
			line.textContent = text;
			warnings.appendChild( line );
		} );
	}

	if ( button && result ) {
		button.addEventListener( 'click', function () {
			var modeField = document.getElementById( config.modeField );
			var mode = modeField && 'live' === modeField.value ? 'live' : 'sandbox';
			var keyField = document.getElementById( ( config.keyFields || {} )[ mode ] );
			var body = new window.FormData();
			body.append( 'action', config.action );
			body.append( 'nonce', config.nonce );
			body.append( 'mode', mode );
			body.append( 'secret_key', keyField ? keyField.value : '' );

			button.disabled = true;
			result.className = 'coolpay-wc-test-result is-busy';
			result.textContent = strings.testing;
			showWarnings( [] );

			window
				.fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( json ) {
					var ok = json && json.success;
					result.className = 'coolpay-wc-test-result ' + ( ok ? 'is-ok' : 'is-error' );
					result.textContent = ( json && json.data && json.data.message ) || strings.failed;
					showWarnings( ok && json.data && Array.isArray( json.data.warnings ) ? json.data.warnings : [] );
				} )
				.catch( function () {
					result.className = 'coolpay-wc-test-result is-error';
					result.textContent = strings.failed;
				} )
				.then( function () {
					button.disabled = false;
				} );
		} );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '.coolpay-wc-copy' ), function ( copy ) {
		copy.addEventListener( 'click', function () {
			var input = document.getElementById( copy.getAttribute( 'data-target' ) );
			if ( ! input ) {
				return;
			}
			input.select();
			var done = function () {
				copy.textContent = strings.copied;
			};
			if ( window.navigator.clipboard && window.navigator.clipboard.writeText ) {
				window.navigator.clipboard.writeText( input.value ).then( done, function () {} );
			} else if ( document.execCommand && document.execCommand( 'copy' ) ) {
				done();
			}
		} );
	} );
} )();
