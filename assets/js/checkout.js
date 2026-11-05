/**
 * ΑΦΜ autofill and classic checkout conditional visibility.
 *
 * Vanilla JS, no build step: enqueued only on the checkout page (see
 * Plugin::enqueue_checkout_assets()) and localized with `billitWooCheckout`
 * ({ restUrl, nonce }).
 *
 * Silent-on-error by design (spec): autofill is a convenience, never a
 * checkout blocker, so any failure here (network, bad JSON, missing DOM
 * nodes) is swallowed rather than surfaced to the buyer.
 */
( function () {
	'use strict';

	/**
	 * Validate a Greek ΑΦΜ with the same mod-11 checksum as
	 * CheckoutFields::afm_checksum_valid() on the PHP side.
	 *
	 * @param {string} afm The ΑΦΜ to validate.
	 * @return {boolean} Whether the ΑΦΜ is checksum-valid.
	 */
	function afmChecksumValid( afm ) {
		if ( ! /^\d{9}$/.test( afm ) ) {
			return false;
		}
		var digits = afm.split( '' ).map( Number );
		var sum = 0;
		for ( var i = 0; i < 8; i++ ) {
			sum += digits[ i ] * Math.pow( 2, 8 - i );
		}
		return ( sum % 11 ) % 10 === digits[ 8 ];
	}

	/**
	 * Debounce a function, delaying its invocation until `wait` ms have
	 * passed since the last call.
	 *
	 * @param {Function} fn   The function to debounce.
	 * @param {number}   wait Delay in milliseconds.
	 * @return {Function} The debounced function.
	 */
	function debounce( fn, wait ) {
		var timer = null;
		return function () {
			var args = arguments;
			var context = this;
			clearTimeout( timer );
			timer = setTimeout( function () {
				fn.apply( context, args );
			}, wait );
		};
	}

	/**
	 * Toggle the `.billit-invoice-only` classic checkout field rows based on
	 * the current `.billit-doc-type` select value. Block checkout has no
	 * equivalent toggle yet (see CheckoutFields::register_block_fields()'
	 * "Known v1 limitation" note) so this only touches classic markup.
	 *
	 * @return {void}
	 */
	function toggleClassicInvoiceFields() {
		var select = document.querySelector( '.billit-doc-type select' );

		if ( ! select ) {
			return;
		}

		var isInvoice = 'invoice' === select.value;

		document.querySelectorAll( '.billit-invoice-only' ).forEach( function ( field ) {
			var row = field.closest( '.form-row' );

			if ( row ) {
				row.style.display = isInvoice ? '' : 'none';
			}
		} );
	}

	/**
	 * Fill a field's value if (and only if) it is currently empty, so we
	 * never overwrite something the buyer already typed.
	 *
	 * @param {?Element} field The field element, if found.
	 * @param {*}        value The value to fill.
	 * @return {void}
	 */
	function fillIfEmpty( field, value ) {
		if ( field && ! field.value && value ) {
			field.value = value;
		}
	}

	/**
	 * Look up an ΑΦΜ via the vat-lookup proxy and fill the company/tax
	 * office/activity fields belonging to the same checkout (classic or
	 * block) where currently empty. Any failure (network, non-2xx, bad
	 * JSON, `found: false`) is silently ignored per spec.
	 *
	 * @param {string} afm The checksum-valid ΑΦΜ to look up.
	 * @return {void}
	 */
	function lookupAfm( afm ) {
		if ( ! window.billitWooCheckout ) {
			return;
		}

		var settings = window.billitWooCheckout;

		fetch( settings.restUrl + 'billit/v1/vat-lookup', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': settings.nonce,
			},
			body: JSON.stringify( { afm: afm } ),
		} )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( data ) {
				if ( ! data || ! data.found ) {
					return;
				}

				fillIfEmpty( document.getElementById( 'billit_company_name' ), data.company_name );
				fillIfEmpty( document.getElementById( 'billit_tax_office' ), data.tax_office );
				fillIfEmpty( document.getElementById( 'billit_activity' ), data.activity );

				fillIfEmpty( document.querySelector( '[id*="billit-company-name"]' ), data.company_name );
				fillIfEmpty( document.querySelector( '[id*="billit-tax-office"]' ), data.tax_office );
				fillIfEmpty( document.querySelector( '[id*="billit-activity"]' ), data.activity );
			} )
			.catch( function () {
				// Silent by design: autofill must never block checkout.
			} );
	}

	/**
	 * Whether an element is one of the ΑΦΜ fields (classic or block).
	 *
	 * @param {?Element} target The element to check.
	 * @return {boolean} Whether it's an ΑΦΜ field.
	 */
	function isAfmField( target ) {
		return !! target && ( 'billit_vat_number' === target.id || ( target.id && -1 !== target.id.indexOf( 'billit-vat-number' ) ) );
	}

	var onAfmInput = debounce( function ( event ) {
		var afm = event.target.value.trim();

		if ( afmChecksumValid( afm ) ) {
			lookupAfm( afm );
		}
	}, 600 );

	// Event delegation on `document`, rather than binding to elements found
	// at DOMContentLoaded time: block checkout renders its fields via React
	// after initial page load, so a one-time querySelectorAll would miss
	// them. `input`/`change` bubble, so delegation catches both classic
	// (present immediately) and block (mounted later) fields alike.
	document.addEventListener( 'input', function ( event ) {
		if ( isAfmField( event.target ) ) {
			onAfmInput( event );
		}
	} );

	document.addEventListener( 'change', function ( event ) {
		if ( event.target.closest && event.target.closest( '.billit-doc-type' ) ) {
			toggleClassicInvoiceFields();
		}
	} );

	document.addEventListener( 'DOMContentLoaded', toggleClassicInvoiceFields );
} )();
