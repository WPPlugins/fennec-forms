/**
 * Fennec Forms — conditional logic editor in the form builder.
 * Rule pickers list only fields above the current one (keys from the core
 * builder's fennecFormsBuilderFields()); rules on choice fields pick a value
 * from that field's options instead of free text.
 */
( function () {
	const list = document.getElementById( 'fennec-fields' );
	const ruleTemplate = document.getElementById( 'fennec-rule-template' );
	if ( ! list || ! ruleTemplate ) {
		return;
	}
	const i18n = window.fennecFormsLogic || {};
	const valuelessOperators = [ 'empty', 'not_empty' ];
	let ruleCounter = 0;

	// Swap the value control between free text and the chosen field's options.
	function syncValueControl( rule, field ) {
		const control = rule.querySelector( '.fennec-rule-value' );
		const choices = field && field.options.length ? field.options : null;
		const current = control.value || control.dataset.value || '';
		const wantSelect = !! choices;
		let next = control;
		if ( wantSelect !== ( 'SELECT' === control.tagName ) ) {
			next = document.createElement( wantSelect ? 'select' : 'input' );
			if ( ! wantSelect ) {
				next.type = 'text';
			}
			next.name = control.name;
			next.className = control.className;
			next.setAttribute( 'aria-label', control.getAttribute( 'aria-label' ) || '' );
			control.replaceWith( next );
		}
		if ( wantSelect ) {
			next.textContent = '';
			choices.forEach( ( option ) => next.add( new Option( option, option ) ) );
			if ( current && ! choices.includes( current ) ) {
				next.add( new Option( current + ' ⚠', current ) );
			}
		}
		next.value = current || ( wantSelect ? choices[ 0 ] : '' );
		next.dataset.value = next.value;
		return next;
	}

	function refreshRules() {
		const all = ( window.fennecFormsBuilderFields || ( () => [] ) )();
		Array.from( list.children ).forEach( function ( row, index ) {
			const earlier = all.slice( 0, index ).filter( ( field ) => field && field.input );
			row.querySelectorAll( '.fennec-rule' ).forEach( function ( rule ) {
				const select = rule.querySelector( '.fennec-rule-field' );
				const current = select.value || select.dataset.selected || '';
				select.textContent = '';
				select.add( new Option( i18n.chooseField || '—', '' ) );
				earlier.forEach( function ( field ) {
					select.add( new Option( field.label, field.key ) );
				} );
				if ( current && ! earlier.some( ( field ) => field.key === current ) ) {
					select.add( new Option( current + ' ⚠', current ) );
				}
				select.value = current;
				select.dataset.selected = current;

				const operator = rule.querySelector( '.fennec-rule-operator' ).value;
				const value = syncValueControl( rule, earlier.find( ( field ) => field.key === current ) );
				value.hidden = valuelessOperators.includes( operator );
			} );
		} );
	}

	function enable( row ) {
		const toggle = row.querySelector( '.fennec-logic-enabled' );
		if ( toggle ) {
			toggle.checked = true;
		}
	}

	list.addEventListener( 'click', function ( event ) {
		const row = event.target.closest( '.fennec-field-row' );
		if ( ! row ) {
			return;
		}
		if ( event.target.closest( '.fennec-add-rule' ) ) {
			// Only digits (optionally "n"-prefixed for unsaved rows) go into the template markup.
			const match = /^(n?)(\d+)$/.exec( row.dataset.index || '' );
			if ( ! match ) {
				return;
			}
			const index = match[ 1 ] + String( parseInt( match[ 2 ], 10 ) );
			const rule = String( parseInt( ruleCounter++, 10 ) );
			const html = ruleTemplate.innerHTML
				.replace( /__PREFIX__/g, 'fields[' + index + ']' )
				.replace( /__RULE__/g, 'r' + rule );
			row.querySelector( '.fennec-rules' ).insertAdjacentHTML( 'beforeend', html );
			enable( row );
		} else if ( event.target.closest( '.fennec-remove-rule' ) ) {
			event.target.closest( '.fennec-rule' ).remove();
		} else {
			return;
		}
		refreshRules();
	} );

	list.addEventListener( 'change', function ( event ) {
		const rule = event.target.closest( '.fennec-rule' );
		if ( rule && ! event.target.classList.contains( 'fennec-rule-value' ) ) {
			enable( event.target.closest( '.fennec-field-row' ) );
		}
		if ( rule ) {
			refreshRules();
		}
	} );

	list.addEventListener( 'fennec-forms:fields-changed', refreshRules );
	refreshRules();
} )();
