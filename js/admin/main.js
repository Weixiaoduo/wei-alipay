/* global WooAlipay */
jQuery( function ( $ ) {
	'use strict';

	function updateSettingsSectionState() {
		var hash = window.location.hash || '#wei-alipay-section-tools';
		$( '.wei-alipay-settings-tabs .nav-tab' ).each( function () {
			var isCurrent = $( this ).attr( 'href' ) === hash;
			if ( isCurrent ) {
				$( this ).attr( 'aria-current', 'location' );
			} else {
				$( this ).removeAttr( 'aria-current' );
			}
		} );
	}
	$( '.wei-alipay-settings-tabs .nav-tab' ).each( function () {
		var target = document.querySelector( $( this ).attr( 'href' ) );
		if ( target && ! target.hasAttribute( 'tabindex' ) ) {
			target.setAttribute( 'tabindex', '-1' );
		}
	} );

	$( '.wei-alipay-settings-tabs' ).on( 'click', '.nav-tab', function () {
		var target = document.querySelector( $( this ).attr( 'href' ) );
		if ( target ) {
			window.setTimeout( function () {
				target.focus( { preventScroll: true } );
			}, 0 );
		}
	} );
	$( window ).on( 'hashchange', updateSettingsSectionState );
	updateSettingsSectionState();

	function showResult( type, message ) {
		$( '#wei-alipay-test-result' )
			.removeAttr( 'hidden' )
			.removeClass( 'notice-success notice-error' )
			.addClass( 'success' === type ? 'notice-success' : 'notice-error' )
			.empty()
			.append( $( '<p>' ).text( message ) );
	}

	$( '#wei-alipay-test-connection' ).on( 'click', function () {
		var button = $( this );
		var spinner = $( '.wei-alipay-settings .spinner' );
		button.prop( 'disabled', true );
		spinner.addClass( 'is-active' );
		$( '#wei-alipay-test-result' ).attr( 'hidden', true );

		$.ajax( {
			url: WooAlipay.ajax_url,
			type: 'POST',
			data: {
				nonce: $( '#woo_alipay_nonce' ).val(),
				action: 'woo_alipay_test_connection'
			}
		} ).done( function ( response ) {
			if ( response.success ) {
				showResult( 'success', WooAlipay.connection_success );
				return;
			}
			var serverMessage = response.data && 'string' === typeof response.data ? response.data : '';
			showResult( 'error', serverMessage ? WooAlipay.connection_failed + ': ' + serverMessage : WooAlipay.connection_failed );
		} ).fail( function () {
			showResult( 'error', WooAlipay.connection_network_error );
		} ).always( function () {
			spinner.removeClass( 'is-active' );
			button.prop( 'disabled', false );
		} );
	} );

	$( document ).on( 'click', '[data-wei-copy]', function () {
		var button = this;
		var target = document.querySelector( button.dataset.weiCopy );
		var showCopyStatus = function ( label ) {
			var original = button.dataset.weiOriginalLabel || button.textContent;
			button.dataset.weiOriginalLabel = original;
			button.textContent = label;
			window.setTimeout( function () { button.textContent = original; }, 1800 );
		};
		if ( ! target || ! navigator.clipboard ) {
			showCopyStatus( WooAlipay.copy_failed );
			return;
		}
		navigator.clipboard.writeText( target.textContent ).then( function () {
			showCopyStatus( WooAlipay.copied );
		} ).catch( function () {
			showCopyStatus( WooAlipay.copy_failed );
		} );
	} );
} );
