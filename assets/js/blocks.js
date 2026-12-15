/**
 * CoolPay payment method for the WooCommerce Checkout block (no build step: plain ES5 on the globals
 * the block editor and the Checkout block already load).
 */
( function () {
	'use strict';

	var wc = window.wc || {};
	var registry = wc.wcBlocksRegistry;
	var settings = wc.wcSettings;
	var element = window.wp && window.wp.element;
	if ( ! registry || ! settings || ! element ) {
		return;
	}

	var data = settings.getSetting( 'coolpay_data', {} ) || {};
	var decode = window.wp.htmlEntities && window.wp.htmlEntities.decodeEntities
		? window.wp.htmlEntities.decodeEntities
		: function ( text ) {
			return text;
		};
	var title = decode( data.title || 'CoolPay' );
	var description = decode( data.description || '' );

	function Content() {
		return element.createElement( 'div', { className: 'coolpay-wc-blocks-description' }, description );
	}

	function Label( props ) {
		var components = props && props.components;
		if ( components && components.PaymentMethodLabel ) {
			return element.createElement( components.PaymentMethodLabel, { text: title } );
		}
		return element.createElement( 'span', null, title );
	}

	function canMakePayment( args ) {
		if ( ! data.configured || 'IDR' !== data.currency ) {
			return false;
		}
		var totals = ( args && args.cartTotals ) || {};
		var minorUnit = parseInt( totals.currency_minor_unit, 10 ) || 0;
		var total = parseInt( totals.total_price, 10 ) / Math.pow( 10, minorUnit );
		if ( ! isFinite( total ) ) {
			return false;
		}
		// The CoolPay limits apply to the amount in whole rupiah.
		total = Math.round( total );
		return total >= data.minAmount && total <= data.maxAmount;
	}

	registry.registerPaymentMethod( {
		name: 'coolpay',
		label: element.createElement( Label, null ),
		content: element.createElement( Content, null ),
		edit: element.createElement( Content, null ),
		canMakePayment: canMakePayment,
		ariaLabel: title,
		supports: {
			features: data.supports || [ 'products' ],
		},
	} );
} )();
