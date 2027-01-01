/**
 * Form document model: normalizing server data, field keys, and serializing
 * back to the classic `fields[...]` / `settings[...]` POST shape.
 *
 * Mirrors Fields::sanitize_definitions() where the app needs to predict what
 * the server will store (field keys, which fields are dropped). Keep in step.
 */

let uidCounter = 0;
export const newUid = () =>
	`f${ Date.now().toString( 36 ) }${ ( uidCounter++ ).toString( 36 ) }`;

/** Definition keys the builder edits directly (everything else is carried as-is). */
export const CORE_KEYS = [
	'key',
	'type',
	'label',
	'required',
	'placeholder',
	'options',
	'option_values',
	'description',
	'width',
	'config',
	'conditions',
];

/**
 * Stored definition → editable field. Options become [{ label, value }].
 *
 * @param {Object} stored
 */
export function fromStored( stored ) {
	const values =
		stored.option_values && typeof stored.option_values === 'object'
			? stored.option_values
			: {};
	const field = {
		...stored,
		uid: newUid(),
		key: stored.key || '',
		type: stored.type || 'text',
		label: stored.label ?? '',
		required: !! stored.required,
		placeholder: stored.placeholder || '',
		description: stored.description || '',
		width: stored.width || 'full',
		config:
			stored.config && ! Array.isArray( stored.config )
				? { ...stored.config }
				: {},
		options: ( stored.options || [] ).map( ( label ) => ( {
			id: newUid(),
			label: String( label ),
			value:
				values[ label ] !== undefined ? String( values[ label ] ) : '',
		} ) ),
		conditions:
			stored.conditions && stored.conditions.rules
				? {
						...stored.conditions,
						rules: stored.conditions.rules.map( ( rule ) => ( {
							...rule,
						} ) ),
					}
				: null,
	};
	delete field.option_values;
	return field;
}

/**
 * Settings from the server may be an object or (when empty) an array.
 *
 * @param {Object|Array} settings
 * @param {Object}       defaults
 */
export function normalizeSettings( settings, defaults ) {
	return {
		...defaults,
		...( settings && ! Array.isArray( settings ) ? settings : {} ),
	};
}

/**
 * Default values from a type's config_schema.
 *
 * @param {Object} meta Type metadata.
 */
export function configDefaults( meta ) {
	const out = {};
	Object.entries( meta?.configSchema || {} ).forEach( ( [ name, spec ] ) => {
		out[ name ] = spec.default ?? ( spec.type === 'bool' ? false : '' );
	} );
	return out;
}

/**
 * A new field of a type, ready to edit.
 *
 * @param {string} type
 * @param {Object} meta Type metadata.
 * @param {Object} i18n { option: 'Option %d' }.
 */
export function createField( type, meta, i18n = {} ) {
	const optionLabel = ( n ) =>
		( i18n.option || 'Option %d' ).replace( '%d', n );
	return {
		uid: newUid(),
		key: '',
		type,
		label: meta?.label || type,
		// A consent box only means something when it must be ticked.
		required: type === 'consent',
		placeholder: type === 'hidden' ? '{page_url}' : '',
		description: '',
		width: 'full',
		config: configDefaults( meta ),
		options: meta?.options
			? [ 1, 2, 3 ].map( ( n ) => ( {
					id: newUid(),
					label: optionLabel( n ),
					value: '',
				} ) )
			: [],
		conditions: null,
	};
}

/**
 * A copy with a fresh identity (key cleared so the server derives a new one).
 *
 * @param {Object} field
 * @param {string} suffix e.g. " (copy)".
 */
export function duplicateField( field, suffix ) {
	return {
		...field,
		uid: newUid(),
		key: '',
		label: suffix.includes( '%s' )
			? suffix.replace( '%s', field.label )
			: `${ field.label }${ suffix }`,
		config: { ...field.config },
		options: field.options.map( ( option ) => ( {
			...option,
			id: newUid(),
		} ) ),
		conditions: field.conditions
			? {
					...field.conditions,
					rules: field.conditions.rules.map( ( rule ) => ( {
						...rule,
					} ) ),
				}
			: null,
	};
}

/**
 * Mirrors sanitize_key().
 * @param {*} value
 */
export const sanitizeKey = ( value ) =>
	String( value || '' )
		.toLowerCase()
		.replace( /[^a-z0-9_-]/g, '' );

/**
 * Mirrors sanitize_text_field() closely enough for labels.
 * @param {*} value
 */
const cleanLabel = ( value ) =>
	String( value || '' )
		.replace( /<[^>]*>/g, '' )
		.replace( /\s+/g, ' ' )
		.trim();

/**
 * Whether the server will keep a field (it drops unlabeled fields and choice fields without options).
 *
 * @param {Object} field
 * @param {Object} types
 */
export function isSavable( field, types ) {
	if ( ! cleanLabel( field.label ) ) {
		return false;
	}
	const meta = types[ field.type ];
	return ! (
		meta?.options &&
		! field.options.some( ( option ) => cleanLabel( option.label ) )
	);
}

/**
 * Key each field will be saved under, by uid (null for fields the server drops).
 *
 * @param {Array}  fields
 * @param {Object} types
 * @return {Object} uid => key|null
 */
export function effectiveKeys( fields, types ) {
	const used = {};
	const out = {};
	fields.forEach( ( field ) => {
		if ( ! isSavable( field, types ) ) {
			out[ field.uid ] = null;
			return;
		}
		let key = sanitizeKey( field.key );
		if ( ! key ) {
			key =
				sanitizeKey(
					cleanLabel( field.label )
						.toLowerCase()
						.replace( /[ -]/g, '_' )
				) || 'field';
		}
		const base = key;
		let suffix = 2;
		while ( used[ key ] ) {
			key = `${ base }_${ suffix++ }`;
		}
		used[ key ] = true;
		out[ field.uid ] = key;
	} );
	return out;
}

/**
 * Keep references working when a field's saved key would change (e.g. renaming
 * a field that has no explicit key yet): conditions, the confirmation-email
 * field, any { field, operator } rule inside settings (add-ons may store some), and
 * {field:key} merge tags in settings text.
 *
 * @param {Object} doc    Document after the edit.
 * @param {Object} before uid => key before the edit.
 * @param {Object} after  uid => key after the edit.
 */
export function remapKeys( doc, before, after ) {
	const renames = {};
	Object.keys( after ).forEach( ( uid ) => {
		if ( before[ uid ] && after[ uid ] && before[ uid ] !== after[ uid ] ) {
			renames[ before[ uid ] ] = after[ uid ];
		}
	} );
	if ( ! Object.keys( renames ).length ) {
		return doc;
	}
	// A key can move to a different field (swap); only rename keys no field still owns.
	const owned = new Set( Object.values( after ) );
	Object.keys( renames ).forEach(
		( from ) => owned.has( from ) && delete renames[ from ]
	);
	if ( ! Object.keys( renames ).length ) {
		return doc;
	}
	const rename = ( key ) => renames[ key ] || key;
	const walk = ( value ) => {
		if ( typeof value === 'string' ) {
			return value.replace( /\{field:([a-z0-9_-]+)\}/g, ( match, key ) =>
				renames[ key ] ? `{field:${ renames[ key ] }}` : match
			);
		}
		if ( Array.isArray( value ) ) {
			return value.map( walk );
		}
		if ( value && typeof value === 'object' ) {
			const out = {};
			Object.entries( value ).forEach( ( [ k, v ] ) => {
				out[ k ] =
					k === 'field' &&
					typeof v === 'string' &&
					'operator' in value
						? rename( v )
						: walk( v );
			} );
			return out;
		}
		return value;
	};
	return {
		...doc,
		fields: doc.fields.map( ( field ) =>
			field.conditions
				? {
						...field,
						conditions: {
							...field.conditions,
							rules: field.conditions.rules.map( ( rule ) => ( {
								...rule,
								field: rename( rule.field ),
							} ) ),
						},
					}
				: field
		),
		settings: {
			...walk( doc.settings ),
			confirm_field: rename( doc.settings.confirm_field ),
		},
	};
}

/**
 * Split fields into steps at page breaks (mirrors Renderer::steps()).
 *
 * @param {Array} fields
 * @return {Array} [{ breakField|null, fields: [] }]
 */
export function toSteps( fields ) {
	const steps = [ { breakField: null, fields: [] } ];
	fields.forEach( ( field ) => {
		if ( field.type === 'page_break' ) {
			steps.push( { breakField: field, fields: [] } );
		} else {
			steps[ steps.length - 1 ].fields.push( field );
		}
	} );
	return steps;
}

/**
 * Append a nested value in PHP's bracket notation.
 *
 * @param {FormData} data
 * @param {string}   name
 * @param {*}        value
 */
export function appendDeep( data, name, value ) {
	if ( value === null || value === undefined ) {
		return;
	}
	if ( typeof value === 'boolean' ) {
		data.append( name, value ? '1' : '0' );
	} else if ( Array.isArray( value ) ) {
		value.forEach( ( item, index ) =>
			appendDeep( data, `${ name }[${ index }]`, item )
		);
	} else if ( typeof value === 'object' ) {
		Object.entries( value ).forEach( ( [ key, item ] ) =>
			appendDeep( data, `${ name }[${ key }]`, item )
		);
	} else {
		data.append( name, String( value ) );
	}
}

/**
 * The document as the classic builder's POST body.
 *
 * @param {Object} doc     { id, title, status, fields, settings }.
 * @param {string} nonce   fennec_forms_save_{id} nonce.
 * @param {Object} [extra] Classic extension inputs: { entries: FormData, names: string[] }.
 */
export function toFormData( doc, nonce, extra ) {
	const data = new FormData();
	data.append( 'action', 'fennec_forms_save' );
	data.append( 'form', String( doc.id || 0 ) );
	data.append( '_wpnonce', nonce );
	data.append( 'title', doc.title );
	data.append( 'status', doc.status );
	doc.fields.forEach( ( field, index ) => {
		const base = `fields[${ index }]`;
		data.append( `${ base }[key]`, field.key || '' );
		data.append( `${ base }[type]`, field.type );
		data.append( `${ base }[label]`, field.label );
		if ( field.required ) {
			data.append( `${ base }[required]`, '1' );
		}
		data.append( `${ base }[placeholder]`, field.placeholder || '' );
		data.append( `${ base }[description]`, field.description || '' );
		data.append( `${ base }[width]`, field.width || 'full' );
		data.append(
			`${ base }[options]`,
			field.options
				.filter( ( option ) => option.label.trim() )
				.map( ( option ) =>
					option.value.trim()
						? `${ option.label.trim() } | ${ option.value.trim() }`
						: option.label.trim()
				)
				.join( '\n' )
		);
		appendDeep(
			data,
			`${ base }[config][${ field.type }]`,
			field.config || {}
		);
		if ( field.conditions && field.conditions.rules.length ) {
			data.append( `${ base }[conditions][enabled]`, '1' );
			data.append(
				`${ base }[conditions][action]`,
				field.conditions.action
			);
			data.append(
				`${ base }[conditions][match]`,
				field.conditions.match
			);
			field.conditions.rules.forEach( ( rule, ruleIndex ) => {
				appendDeep(
					data,
					`${ base }[conditions][rules][${ ruleIndex }]`,
					{
						field: rule.field,
						operator: rule.operator,
						value: rule.value ?? '',
					}
				);
			} );
		} else {
			data.append( `${ base }[conditions][enabled]`, '0' );
		}
		// Extension data travels as-is; extensions sanitize it through fennec_forms_sanitize_field.
		Object.entries( field ).forEach( ( [ key, value ] ) => {
			if ( ! CORE_KEYS.includes( key ) && key !== 'uid' ) {
				appendDeep( data, `${ base }[${ key }]`, value );
			}
		} );
	} );
	// Settings that classic extension inputs post themselves (even unchecked ones) are left to those inputs.
	const owned = new Set();
	( extra?.names || [] ).forEach( ( name ) => {
		const match = /^settings\[([^\]]+)\]/.exec( name );
		if ( match ) {
			owned.add( match[ 1 ] );
		}
	} );
	Object.entries( doc.settings ).forEach(
		( [ key, value ] ) =>
			! owned.has( key ) &&
			appendDeep( data, `settings[${ key }]`, value )
	);
	if ( extra?.entries ) {
		for ( const [ name, value ] of extra.entries.entries() ) {
			data.append( name, value );
		}
	}
	return data;
}
