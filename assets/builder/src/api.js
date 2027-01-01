/**
 * Server calls: save (the classic admin-post endpoint, answered as JSON) and
 * server-rendered previews for field types without a live preview.
 */
import { __ } from '@wordpress/i18n';

import { appendDeep, toFormData } from './model';

/**
 * Inputs printed by classic builder extensions into the hidden "Add-ons" form.
 */
export function legacyInputs() {
	const form = document.getElementById( 'fennec-builder-legacy' );
	if ( ! form ) {
		return null;
	}
	return {
		entries: new FormData( form ),
		names: Array.from( form.elements )
			.map( ( element ) => element.name )
			.filter( Boolean ),
	};
}

export class SaveError extends Error {
	constructor( message, status ) {
		super( message );
		this.status = status;
	}
}

/**
 * @param {Object} doc
 * @param {string} nonce
 * @param {Object} urls
 * @return {Promise<Object>} { form, created, nonce, urls }
 */
export async function saveForm( doc, nonce, urls ) {
	let response;
	try {
		response = await window.fetch( urls.adminPost, {
			method: 'POST',
			body: toFormData( doc, nonce, legacyInputs() ),
			credentials: 'same-origin',
			headers: { 'X-Fennec-Builder': 'json' },
		} );
	} catch {
		throw new SaveError(
			__(
				'Could not reach your site. Check your connection and try again.',
				'fennec-forms'
			),
			0
		);
	}
	const json = await response.json().catch( () => null );
	if ( response.ok && json?.success ) {
		return json.data;
	}
	if ( response.status === 403 ) {
		throw new SaveError(
			__(
				'Your session expired or you no longer have permission. Reload the page (your changes are kept in this tab until you do).',
				'fennec-forms'
			),
			403
		);
	}
	throw new SaveError(
		__( 'The form could not be saved. Please try again.', 'fennec-forms' ),
		response.status
	);
}

/**
 * Field in the shape the server sanitizer expects (for previews).
 *
 * @param {Object} field
 */
function forRender( field ) {
	return {
		uid: field.uid,
		key: field.key,
		type: field.type,
		label: field.label,
		placeholder: field.placeholder,
		description: field.description,
		width: field.width,
		options: field.options.map( ( option ) =>
			option.value
				? `${ option.label } | ${ option.value }`
				: option.label
		),
		config: { [ field.type ]: field.config },
	};
}

let queue = [];
let timer = null;

/**
 * Batched request for server-rendered controls. Resolves with the HTML (or '').
 *
 * @param {Object} field
 * @param {Object} data  Bootstrap data (urls, nonces).
 */
export function renderControl( field, data ) {
	return new Promise( ( resolve ) => {
		queue.push( { field: forRender( field ), resolve } );
		window.clearTimeout( timer );
		timer = window.setTimeout( async () => {
			const batch = queue;
			queue = [];
			const body = new FormData();
			body.append( 'action', 'fennec_forms_builder_render' );
			body.append( '_ajax_nonce', data.nonces.render );
			batch.forEach( ( item, index ) =>
				appendDeep( body, `fields[${ index }]`, item.field )
			);
			let html = {};
			try {
				const response = await window.fetch( data.urls.ajax, {
					method: 'POST',
					body,
					credentials: 'same-origin',
				} );
				const json = await response.json();
				html = json?.success ? json.data : {};
			} catch {
				html = {};
			}
			batch.forEach( ( item ) =>
				item.resolve( html[ item.field.uid ] || '' )
			);
		}, 40 );
	} );
}
