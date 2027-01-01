/**
 * Fennec Forms front end: conditional logic, multi-step navigation, and a fresh
 * security token for pages served from a cache.
 *
 * Logic mirrors includes/Conditions.php — the server re-evaluates on submit, so
 * this only controls what the visitor sees. Hidden fields are disabled so they
 * neither submit nor block native validation. Without JS every step shows at once.
 */
( function () {
	function valueOf( form, key ) {
		const prefix = 'fennec_f[' + key + ']';
		const inputs = Array.from( form.elements ).filter( ( el ) => el.name === prefix || ( el.name && el.name.startsWith( prefix + '[' ) ) );
		const picked = [];
		inputs.forEach( function ( input ) {
			if ( input.disabled ) {
				return;
			}
			if ( 'checkbox' === input.type ) {
				if ( input.checked ) {
					picked.push( input.value );
				}
			} else if ( 'radio' === input.type ) {
				if ( input.checked ) {
					picked.push( input.value );
				}
			} else if ( '' !== input.value.trim() ) {
				picked.push( input.value.trim() );
			}
		} );
		// Checkboxes and composite parts (name, address) yield several; blanks never count.
		return picked;
	}

	function isNumeric( value ) {
		return '' !== String( value ).trim() && isFinite( Number( value ) );
	}

	function ruleMatches( rule, items ) {
		const target = String( rule.value || '' ).trim().toLowerCase();
		const equals = ( item ) => item.trim().toLowerCase() === target;
		const contains = ( item ) => item.toLowerCase().includes( target );
		switch ( rule.operator ) {
			case 'empty':
				return 0 === items.length;
			case 'not_empty':
				return items.length > 0;
			case 'is':
				return items.some( equals );
			case 'is_not':
				return ! items.some( equals );
			case 'contains':
				return '' !== target && items.some( contains );
			case 'not_contains':
				return '' === target || ! items.some( contains );
			case 'gt':
			case 'lt':
				if ( 1 !== items.length || ! isNumeric( items[ 0 ] ) || ! isNumeric( target ) ) {
					return false;
				}
				return 'gt' === rule.operator ? Number( items[ 0 ] ) > Number( target ) : Number( items[ 0 ] ) < Number( target );
		}
		return false;
	}

	function isVisible( conditions, form ) {
		const results = conditions.rules.map( ( rule ) => ruleMatches( rule, valueOf( form, rule.field ) ) );
		const met = 'any' === conditions.match ? results.includes( true ) : ! results.includes( false );
		return 'hide' === conditions.action ? ! met : met;
	}

	// Document order = form order, and rules only reference earlier fields,
	// so a hidden field is already disabled (empty) when later rules read it.
	function apply( form ) {
		form.querySelectorAll( '[data-fennec-conditions]' ).forEach( function ( field ) {
			let conditions;
			try {
				conditions = JSON.parse( field.dataset.fennecConditions );
			} catch ( e ) {
				return;
			}
			const visible = isVisible( conditions, form );
			field.hidden = ! visible;
			field.querySelectorAll( 'input, select, textarea' ).forEach( function ( input ) {
				input.disabled = ! visible;
			} );
			field.querySelectorAll( '[data-fennec-required]' ).forEach( function ( input ) {
				input.required = visible;
				input.setAttribute( 'aria-required', String( visible ) );
			} );
		} );
	}

	function steps( form ) {
		const all = Array.from( form.querySelectorAll( '.fennec-form__step' ) );
		if ( all.length < 2 ) {
			return;
		}
		const progress = form.querySelector( '.fennec-form__progress' );
		const bar = form.querySelector( '.fennec-form__progress-bar' );
		const label = form.querySelector( '.fennec-form__progress-label' );
		const actions = form.querySelector( '.fennec-form__actions' );
		let current = 0;

		all.forEach( function ( step, index ) {
			const nav = document.createElement( 'div' );
			nav.className = 'fennec-form__nav';
			if ( index > 0 ) {
				nav.appendChild( button( form.dataset.prevLabel || 'Back', 'fennec-form__prev', () => go( index - 1, true ) ) );
			}
			if ( index < all.length - 1 ) {
				nav.appendChild( button( form.dataset.nextLabel || 'Next', 'fennec-form__next wp-element-button', function () {
					if ( valid( step ) ) {
						go( index + 1, true );
					}
				} ) );
			} else {
				// The real submit button joins Back on the last step.
				const submit = actions.querySelector( '[type=submit]' );
				submit.classList.add( 'fennec-form__next' );
				nav.appendChild( submit );
				actions.hidden = true;
			}
			step.appendChild( nav );
		} );

		function button( text, className, onClick ) {
			const el = document.createElement( 'button' );
			el.type = 'button';
			el.className = className;
			el.textContent = text;
			el.addEventListener( 'click', onClick );
			return el;
		}

		// Native constraint validation on the step's enabled controls only.
		function valid( step ) {
			const controls = Array.from( step.querySelectorAll( 'input, select, textarea' ) ).filter( ( el ) => ! el.disabled );
			const invalid = controls.find( ( el ) => ! el.checkValidity() );
			if ( invalid ) {
				invalid.reportValidity();
				return false;
			}
			return true;
		}

		function go( index, focus ) {
			current = index;
			all.forEach( ( step, i ) => ( step.hidden = i !== index ) );
			const title = all[ index ].dataset.title;
			label.textContent = ( form.dataset.stepLabel || 'Step %1$d of %2$d' ).replace( '%1$d', index + 1 ).replace( '%2$d', all.length ) + ( title ? ' — ' + title : '' );
			bar.style.width = Math.round( ( ( index + 1 ) / all.length ) * 100 ) + '%';
			if ( focus ) {
				form.scrollIntoView( { block: 'start', behavior: 'smooth' } );
				const first = all[ index ].querySelector( 'input:not([type=hidden]):not(:disabled), select:not(:disabled), textarea:not(:disabled)' );
				if ( first ) {
					first.focus( { preventScroll: true } );
				}
			}
		}

		// Enter in a text input advances instead of submitting early. Buttons, links, file
		// inputs and an input method's own Enter keep their normal behaviour.
		const TYPED = 'input:not([type=button]):not([type=submit]):not([type=reset]):not([type=file]):not([type=image])';
		form.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key && ! event.isComposing && event.target.matches( TYPED ) && current < all.length - 1 && event.target.closest( '.fennec-form__step' ) ) {
				event.preventDefault();
				if ( valid( all[ current ] ) ) {
					go( current + 1, true );
				}
			}
		} );

		progress.hidden = false;
		form.classList.add( 'fennec-form--steps-ready' );
		const failed = form.querySelector( '.fennec-form__field.has-error' );
		const start = failed ? all.indexOf( failed.closest( '.fennec-form__step' ) ) : 0;
		go( Math.max( 0, start ), false );
	}

	// The page may come from a cache and hold an expired nonce: ask for a new one as
	// soon as the visitor starts on the form. If that fails, the printed one is sent.
	function refreshNonce( form ) {
		const field = form.elements.fennec_nonce;
		const url = form.dataset.nonceUrl;
		if ( ! field || ! url || ! window.fetch ) {
			return;
		}
		form.addEventListener(
			'focusin',
			function () {
				window
					.fetch( url, { credentials: 'include', cache: 'no-store' } )
					.then( ( response ) => ( response.ok ? response.json() : null ) )
					.then( function ( answer ) {
						if ( answer && answer.success && 'string' === typeof answer.data ) {
							field.value = answer.data;
						}
					} )
					.catch( function () {} );
			},
			{ once: true }
		);
	}

	document.querySelectorAll( 'form.fennec-form' ).forEach( function ( form ) {
		refreshNonce( form );
		if ( form.querySelector( '[data-fennec-conditions]' ) ) {
			form.addEventListener( 'input', () => apply( form ) );
			form.addEventListener( 'change', () => apply( form ) );
			apply( form );
		}
		steps( form );
		// After a failed submission the page reloads with an error summary: move focus
		// there so screen readers announce it and keyboard users land on the links to each field.
		// Wait for load: the browser's jump to the form's #anchor resets focus to the page.
		const summary = form.querySelector( '.fennec-form__errors' );
		if ( summary ) {
			const focusSummary = () => summary.focus();
			if ( 'complete' === document.readyState ) {
				focusSummary();
			} else {
				window.addEventListener( 'load', () => window.requestAnimationFrame( focusSummary ), { once: true } );
			}
		}
	} );
} )();
