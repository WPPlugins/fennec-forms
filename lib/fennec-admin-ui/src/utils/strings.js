/**
 * UI strings the kit renders itself.
 *
 * The kit is bundled into several plugins, each with its own text domain, so it
 * does not call __() with a domain of its own. Each plugin passes translated
 * strings once at start-up: setStrings( { dismiss: __( 'Dismiss', 'your-text-domain' ) } ).
 * sprintf-style placeholders: %1$s = item label, %2$d = position, %3$d = total.
 */
const strings = {
	dismiss: 'Dismiss',
	close: 'Close',
	dragHandle: 'Move %1$s',
	sortInstructions:
		'Press Space or Enter to pick up. Use the arrow keys to move, Space or Enter to drop, Escape to cancel.',
	sortPicked: '%1$s picked up. Position %2$d of %3$d.',
	sortMoved: '%1$s moved to position %2$d of %3$d.',
	sortDropped: '%1$s dropped at position %2$d of %3$d.',
	sortCancelled: 'Move cancelled. %1$s returned to position %2$d of %3$d.',
};

export function setStrings( overrides ) {
	Object.assign( strings, overrides || {} );
}

export function t( name, ...args ) {
	let text = strings[ name ] ?? name;
	args.forEach( ( arg, index ) => {
		text = text.replace(
			new RegExp( `%${ index + 1 }\\$[sd]`, 'g' ),
			String( arg )
		);
	} );
	return text;
}
