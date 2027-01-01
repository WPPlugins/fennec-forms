/**
 * Keyboard shortcut helpers shared by Fennec admin screens.
 *
 * Shortcuts are written as "mod+shift+z": `mod` is ⌘ on Apple platforms and Ctrl elsewhere.
 */

export const isApple = () =>
	typeof window !== 'undefined' &&
	/Mac|iPhone|iPad|iPod/i.test(
		window.navigator.platform || window.navigator.userAgent || ''
	);

const LABELS = {
	mod: () => ( isApple() ? '⌘' : 'Ctrl' ),
	shift: () => ( isApple() ? '⇧' : 'Shift' ),
	alt: () => ( isApple() ? '⌥' : 'Alt' ),
	up: () => '↑',
	down: () => '↓',
	enter: () => '↵',
	escape: () => 'Esc',
	backspace: () => '⌫',
	delete: () => 'Del',
};

/**
 * @param {string} shortcut e.g. "mod+s".
 * @return {string[]} Display keys.
 */
export function shortcutKeys( shortcut ) {
	return String( shortcut )
		.split( '+' )
		.map( ( part ) => {
			if ( LABELS[ part ] ) {
				return LABELS[ part ]();
			}
			return part.length === 1 ? part.toUpperCase() : part;
		} );
}

/**
 * Whether a keyboard event matches a shortcut string.
 *
 * @param {KeyboardEvent} event
 * @param {string}        shortcut
 */
export function matchesShortcut( event, shortcut ) {
	const parts = String( shortcut ).toLowerCase().split( '+' );
	const want = {
		mod: parts.includes( 'mod' ),
		shift: parts.includes( 'shift' ),
		alt: parts.includes( 'alt' ),
	};
	const mod = isApple() ? event.metaKey : event.ctrlKey;
	if (
		mod !== want.mod ||
		event.shiftKey !== want.shift ||
		event.altKey !== want.alt
	) {
		return false;
	}
	const key = parts[ parts.length - 1 ];
	const pressed = ( event.key || '' ).toLowerCase();
	const aliases = {
		up: 'arrowup',
		down: 'arrowdown',
		left: 'arrowleft',
		right: 'arrowright',
		escape: 'escape',
		esc: 'escape',
	};
	if ( pressed === ( aliases[ key ] || key ) ) {
		return true;
	}
	// Shift/Alt change event.key on some layouts (e.g. ⌥↑); fall back to the physical key.
	return (
		typeof event.code === 'string' &&
		event.code.toLowerCase() === 'key' + key
	);
}

/**
 * Whether focus is in something that types text (shortcuts like Delete must not fire there).
 *
 * @param {EventTarget|null} target
 */
export function isTypingTarget( target ) {
	if ( ! target || ! target.tagName ) {
		return false;
	}
	if ( target.isContentEditable ) {
		return true;
	}
	const tag = target.tagName;
	if ( tag === 'TEXTAREA' || tag === 'SELECT' ) {
		return true;
	}
	if ( tag !== 'INPUT' ) {
		return false;
	}
	return ! [
		'checkbox',
		'radio',
		'button',
		'submit',
		'range',
		'color',
		'file',
	].includes( ( target.type || 'text' ).toLowerCase() );
}
