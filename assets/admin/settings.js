/**
 * Aegis Ads — saves Aegis → Advertising → Settings.
 *
 * Delegated from document, so it keeps working when the free plugin swaps the screen in
 * over AJAX. The form is not an .aegis-settings-form, so the free plugin leaves it alone.
 *
 * @package Aegis\Ads
 */
( function ( $ ) {
	'use strict';

	$( document ).on( 'submit', '.aegis-ads-settings-form', function ( e ) {
		e.preventDefault();

		if ( typeof window.aegisAdmin === 'undefined' ) {
			return;
		}

		const $form = $( this );
		const $submit = $form.find( '[type="submit"]' );
		const $status = $form.find( '.aegis-ads-settings-status' );
		const settings = {};

		$form.find( '[data-aad]' ).each( function () {
			const $field = $( this );
			const key = $field.data( 'aad' );

			settings[ key ] = $field.is( ':checkbox' ) ? ( $field.is( ':checked' ) ? '1' : '0' ) : String( $field.val() );
		} );

		// Checkbox lists travel as comma-separated strings so an empty list still clears the setting.
		$form.find( '[data-aegis-ui-list]' ).each( function () {
			const $list = $( this );

			settings[ $list.attr( 'data-aegis-ui-list' ) ] = $list
				.find( 'input:checked' )
				.map( function () {
					return this.value;
				} )
				.get()
				.join( ',' );
		} );

		$submit.prop( 'disabled', true );
		$status.text( window.aegisAdmin.saving || '' ).removeClass( 'is-error is-success' );

		$.post( window.aegisAdmin.ajaxUrl, {
			action: 'aegis_ads_save_settings',
			nonce: window.aegisAdmin.nonce,
			settings,
		} )
			.done( function ( response ) {
				if ( response && response.success ) {
					$status.text( window.aegisAdmin.saved || 'Saved.' ).addClass( 'is-success' );

					// A new Looker token comes back once; page loads after that only show a mask.
					if ( response.data && response.data.looker_token ) {
						$( '#aegis-ads-looker-token' ).val( response.data.looker_token );
						$form.find( '[data-aad="looker_rotate"]' ).prop( 'checked', false );
					}
				} else {
					$status.text( ( response && response.data && response.data.message ) || window.aegisAdmin.error || 'Error' ).addClass( 'is-error' );
				}
			} )
			.fail( function () {
				$status.text( window.aegisAdmin.error || 'Error' ).addClass( 'is-error' );
			} )
			.always( function () {
				$submit.prop( 'disabled', false );
			} );
	} );

	/**
	 * Show one settings section.
	 *
	 * @param {HTMLFormElement} form Form.
	 * @param {string}          id   Section id.
	 * @return {boolean} Whether the section exists.
	 */
	function showSection( form, id ) {
		const button = form.querySelector( '[data-aad-section="' + window.CSS.escape( id ) + '"]' );
		const section = form.querySelector( '#' + window.CSS.escape( id ) );

		if ( ! button || ! section ) {
			return false;
		}

		form.querySelectorAll( '.aegis-ui-subnav-item' ).forEach( function ( item ) {
			const on = item === button;
			item.classList.toggle( 'is-active', on );
			item.setAttribute( 'aria-selected', on ? 'true' : 'false' );
		} );
		form.querySelectorAll( '.aad-settings-section' ).forEach( function ( item ) {
			item.classList.toggle( 'is-active', item === section );
		} );

		return true;
	}

	// Section nav. The free plugin binds its own nav once on page load, which misses a screen opened over AJAX.
	$( document ).on( 'click', '.aegis-ads-settings-form .aegis-ui-subnav-item', function ( e ) {
		const id = this.getAttribute( 'data-aad-section' ) || '';
		const form = this.closest( '.aegis-ads-settings-form' );

		if ( ! form || ! showSection( form, id ) ) {
			return;
		}

		e.preventDefault();

		const url = new URL( window.location.href );
		url.hash = id;
		window.history.replaceState( null, '', url.toString() );
	} );

	function openHashedSection() {
		const form = document.querySelector( '.aegis-ads-settings-form' );
		const id = window.location.hash.replace( /^#/, '' );

		if ( form && id ) {
			showSection( form, id );
		}
	}

	$( openHashedSection );

	// Filter long term lists.
	$( document ).on( 'input', '.aad-checklist-filter', function () {
		const term = this.value.toLowerCase();

		$( this )
			.next( '.aegis-ui-checks' )
			.find( 'label' )
			.each( function () {
				this.hidden = term !== '' && ! this.textContent.toLowerCase().includes( term );
			} );
	} );
} )( window.jQuery );
