/**
 * Fennec Forms admin screens: confirmation prompts on destructive links and
 * selects that submit their form on change (no inline event handlers).
 */
document.addEventListener( 'click', ( event ) => {
	const link = event.target.closest( '[data-fennec-confirm]' );
	if ( link && ! window.confirm( link.dataset.fennecConfirm ) ) {
		event.preventDefault();
	}
} );

document.addEventListener( 'change', ( event ) => {
	const select = event.target.closest( 'select[data-fennec-autosubmit]' );
	if ( select && select.form ) {
		select.form.submit();
	}
} );

// Deleting several entries at once cannot be undone: ask first.
document.addEventListener( 'submit', ( event ) => {
	const form = event.target;
	const chosen = [ 'bulk_action', 'bulk_action2' ].map( ( name ) => form.elements[ name ]?.value || '' ).find( ( value ) => value && value !== '-1' );
	if ( chosen === 'delete' && form.dataset.fennecConfirmDelete && ! window.confirm( form.dataset.fennecConfirmDelete ) ) {
		event.preventDefault();
	}
} );
