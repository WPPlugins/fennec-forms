( function () {
	const list = document.getElementById( 'fennec-fields' );
	const template = document.getElementById( 'fennec-field-template' );
	const addButton = document.getElementById( 'fennec-add-field' );
	if ( ! list || ! template || ! addButton ) {
		return;
	}
	const i18n = window.fennecFormsBuilder || {};

	// Merge tags: click to copy.
	document.querySelectorAll( '.fennec-merge-tags code' ).forEach( function ( code ) {
		code.title = i18n.copyTag || 'Click to copy';
		code.addEventListener( 'click', function () {
			if ( navigator.clipboard ) {
				navigator.clipboard.writeText( code.textContent ).then( function () {
					code.classList.add( 'is-copied' );
					setTimeout( () => code.classList.remove( 'is-copied' ), 1200 );
				} );
			}
		} );
	} );
	const types = i18n.types || {};
	let counter = list.children.length;

	// Mirrors Fields::sanitize_definitions() key derivation, so pickers reference
	// the keys the server will actually save.
	function sanitizeKey( value ) {
		return value.toLowerCase().replace( /[^a-z0-9_\-]/g, '' );
	}

	// One entry per row (null for rows the server would drop), in form order.
	function fields() {
		const used = {};
		return Array.from( list.children ).map( function ( row ) {
			const label = row.querySelector( '.fennec-field-label' ).value.trim().replace( /\s+/g, ' ' );
			if ( ! label ) {
				return null;
			}
			const explicit = sanitizeKey( row.querySelector( 'input[name$="[key]"]' ).value );
			let key = explicit || sanitizeKey( label.toLowerCase().replace( /[ -]/g, '_' ) ) || 'field';
			const base = key;
			let suffix = 2;
			while ( used[ key ] ) {
				key = base + '_' + suffix++;
			}
			used[ key ] = true;
			const type = row.querySelector( '.fennec-field-type' ).value;
			const meta = types[ type ] || {};
			const options = meta.options
				? row.querySelector( '.fennec-field-options textarea' ).value.split( /\r?\n/ ).map( ( o ) => o.split( '|' )[ 0 ].trim() ).filter( Boolean )
				: [];
			return { key: key, label: label, type: type, input: !! meta.input, options: options };
		} );
	}
	window.fennecFormsBuilderFields = fields;

	// Confirmation recipient picker follows the email fields as you edit.
	function syncConfirmPicker() {
		const picker = document.querySelector( 'select[name="settings[confirm_field]"]' );
		if ( ! picker ) {
			return;
		}
		const current = picker.value;
		const first = picker.options[ 0 ];
		picker.textContent = '';
		picker.add( first );
		fields().filter( ( f ) => f && 'email' === f.type ).forEach( function ( f ) {
			picker.add( new Option( f.label, f.key ) );
		} );
		picker.value = current;
	}

	// Extensions (e.g. conditional logic) listen for this to stay in sync.
	function changed() {
		syncConfirmPicker();
		list.dispatchEvent( new CustomEvent( 'fennec-forms:fields-changed', { bubbles: true } ) );
	}

	// Show the controls that apply to the row's type (mirrors Admin::field_row()).
	function syncRow( row ) {
		const type = row.querySelector( '.fennec-field-type' ).value;
		const meta = types[ type ] || {};
		const options = row.querySelector( '.fennec-field-options textarea' );
		row.dataset.type = type;
		row.dataset.input = meta.input ? '1' : '0';
		row.dataset.options = meta.options ? '1' : '0';
		row.dataset.placeholder = meta.placeholder ? '1' : '0';
		row.dataset.requirable = meta.requirable ? '1' : '0';
		row.querySelector( '.fennec-field-row__type' ).textContent = meta.label || type;
		row.querySelectorAll( '.fennec-config' ).forEach( ( block ) => ( block.hidden = block.dataset.forType !== type ) );
		if ( meta.options && ! options.value.trim() ) {
			options.value = i18n.defaultOptions || '';
		}
	}

	addButton.addEventListener( 'click', function () {
		const index = String( parseInt( counter++, 10 ) );
		const html = template.innerHTML.replace( /__INDEX__/g, 'n' + index );
		list.insertAdjacentHTML( 'beforeend', html );
		const row = list.lastElementChild;
		syncRow( row );
		changed();
		row.querySelector( '.fennec-field-label' ).focus();
	} );

	list.addEventListener( 'click', function ( event ) {
		const row = event.target.closest( '.fennec-field-row' );
		if ( ! row ) {
			return;
		}
		if ( event.target.closest( '.fennec-remove' ) ) {
			if ( window.confirm( i18n.confirmRemove || 'Remove this field?' ) ) {
				row.remove();
				changed();
			}
		} else if ( event.target.closest( '.fennec-move-up' ) && row.previousElementSibling ) {
			list.insertBefore( row, row.previousElementSibling );
			changed();
		} else if ( event.target.closest( '.fennec-move-down' ) && row.nextElementSibling ) {
			list.insertBefore( row.nextElementSibling, row );
			changed();
		}
	} );

	list.addEventListener( 'change', function ( event ) {
		if ( event.target.classList.contains( 'fennec-field-type' ) ) {
			syncRow( event.target.closest( '.fennec-field-row' ) );
			changed();
		}
	} );

	list.addEventListener( 'input', function ( event ) {
		if ( event.target.classList.contains( 'fennec-field-label' ) ) {
			const title = event.target.closest( '.fennec-field-row' ).querySelector( '.fennec-field-row__title' );
			title.textContent = event.target.value || title.textContent;
		}
		if ( event.target.classList.contains( 'fennec-field-label' ) || event.target.name.endsWith( '[key]' ) || event.target.name.endsWith( '[options]' ) ) {
			changed();
		}
	} );
} )();
