/**
 * Bluejuice Secure SMTP – admin screen. Source for admin.min.js.
 *
 * Fills the form from the selected provider preset and handles the copy button.
 * Field visibility per authentication method is done in CSS.
 */
( function () {
	'use strict';

	const data = window.bjsmtpAdmin || {};
	const providers = data.providers || {};

	document.querySelectorAll( '[data-bjsmtp-copy]' ).forEach( ( button ) => {
		button.addEventListener( 'click', () => {
			const input = document.querySelector( button.getAttribute( 'data-bjsmtp-copy' ) );
			if ( ! input ) {
				return;
			}
			const label = button.textContent;
			const done = () => {
				button.textContent = data.copied || 'Copied';
				window.setTimeout( () => {
					button.textContent = label;
				}, 1500 );
			};
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( input.value ).then( done );
			} else {
				input.select();
				document.execCommand( 'copy' );
				done();
			}
		} );
	} );

	const form = document.querySelector( '.bjsmtp-settings' );
	if ( ! form ) {
		return;
	}

	const field = ( id ) => form.querySelector( '#' + id );
	const provider = field( 'bjsmtp-provider' );
	const host = field( 'bjsmtp-host' );
	const port = field( 'bjsmtp-port' );
	const encryption = field( 'bjsmtp-encryption' );
	const tenant = field( 'bjsmtp-oauth-tenant' );
	const help = field( 'bjsmtp-provider-help' );
	const radios = form.querySelectorAll( '#bjsmtp-auth input[type="radio"]' );

	const setValue = ( el, value ) => {
		if ( el && ! el.disabled && value !== undefined && value !== null && value !== '' ) {
			el.value = String( value );
		}
	};

	const presetHosts = Object.values( providers )
		.map( ( p ) => p.host )
		.filter( Boolean );

	// Hide authentication methods the provider does not support (the checked one stays visible).
	const showAllowed = ( preset ) => {
		const allowed = ( preset && preset.auth ) || [];
		radios.forEach( ( radio ) => {
			const option = radio.closest( '.bjsmtp-auth-option' );
			if ( option ) {
				option.hidden = ! allowed.includes( radio.value ) && ! radio.checked;
			}
		} );
	};

	if ( provider ) {
		provider.addEventListener( 'change', () => {
			const preset = providers[ provider.value ];
			if ( ! preset ) {
				return;
			}
			if ( preset.host ) {
				setValue( host, preset.host );
			} else if ( host && ! host.disabled && presetHosts.includes( host.value ) ) {
				host.value = '';
			}
			setValue( port, preset.port );
			setValue( encryption, preset.encryption );
			setValue( tenant, preset.tenant );

			const checked = form.querySelector( '#bjsmtp-auth input:checked' );
			if ( ! checked || ! preset.auth.includes( checked.value ) ) {
				const fallback = form.querySelector( '#bjsmtp-auth input[value="' + preset.default_auth + '"]' );
				if ( fallback && ! fallback.disabled ) {
					fallback.checked = true;
				}
			}
			if ( help ) {
				help.textContent = preset.help || '';
			}
			showAllowed( preset );
		} );
		showAllowed( providers[ provider.value ] );
	}

	if ( encryption && port ) {
		encryption.addEventListener( 'change', () => {
			if ( port.disabled ) {
				return;
			}
			if ( 'smtps' === encryption.value && '587' === port.value ) {
				port.value = '465';
			} else if ( 'starttls' === encryption.value && '465' === port.value ) {
				port.value = '587';
			}
		} );
	}
}() );
