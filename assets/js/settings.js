/**
 * Doruva Linkchecker - Settings screen enhancements.
 */
( function ( document, UI ) {
	'use strict';

	function dependsOn( toggleId, fieldIds ) {
		var toggle = document.getElementById( toggleId );
		if ( ! toggle ) {
			return;
		}
		function sync() {
			fieldIds.forEach( function ( id ) {
				var el = document.getElementById( id );
				if ( ! el ) {
					return;
				}
				var field = el.closest( '.dlc-field' );
				el.disabled = ! toggle.checked;
				if ( field ) {
					field.classList.toggle( 'is-disabled', ! toggle.checked );
				}
			} );
		}
		toggle.addEventListener( 'change', sync );
		sync();
	}

	dependsOn( 'dlc-scan_meta', [ 'dlc-meta_keys' ] );
	dependsOn( 'dlc-check_external', [ 'dlc-check_interval', 'dlc-timeout', 'dlc-concurrency', 'dlc-host_delay' ] );
	dependsOn( 'dlc-email_digest', [ 'dlc-email_frequency', 'dlc-email_to' ] );

	// Disabled inputs are not submitted; re-enable right before saving so values are kept.
	var form = document.querySelector( '.dlc-settings' );
	if ( form ) {
		form.addEventListener( 'submit', function () {
			form.querySelectorAll( 'input:disabled, select:disabled' ).forEach( function ( el ) {
				el.disabled = false;
			} );
		} );
	}
	if ( UI ) {
		UI.scan.render();
		if ( UI.scan.state.status === 'running' ) {
			UI.scan.loop();
		}
		UI.headerActions();
	}
}( document, window.doruvaLCUI ) );
