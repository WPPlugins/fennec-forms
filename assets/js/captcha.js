/**
 * reCAPTCHA v3: fetch a fresh token right before the form submits. When Google
 * does not answer, the form is sent without one and the server explains.
 */
( function () {
	const TIMEOUT = 8000;

	document.querySelectorAll( 'input[data-fennec-recaptcha]' ).forEach( function ( field ) {
		const form = field.form;
		let ready = false;
		let waiting = false;

		form.addEventListener( 'submit', function ( event ) {
			if ( ready || ! window.grecaptcha ) {
				return;
			}
			event.preventDefault();
			if ( waiting ) {
				return;
			}
			waiting = true;

			const send = function ( token ) {
				if ( ready ) {
					return;
				}
				field.value = token || '';
				ready = true;
				form.requestSubmit();
			};
			const timer = setTimeout( send, TIMEOUT, '' );
			const done = function ( token ) {
				clearTimeout( timer );
				send( token );
			};
			window.grecaptcha.ready( function () {
				try {
					window.grecaptcha.execute( field.dataset.fennecRecaptcha, { action: 'submit' } ).then( done, () => done( '' ) );
				} catch ( e ) {
					done( '' );
				}
			} );
		} );
	} );
} )();
