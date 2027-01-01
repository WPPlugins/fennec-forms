/**
 * Builder state: the form document, undo/redo history, selection, save status.
 */
import { createContext, useContext } from '@wordpress/element';

import {
	effectiveKeys,
	fromStored,
	isSavable,
	normalizeSettings,
	remapKeys,
} from './model';

const HISTORY_LIMIT = 100;
const COALESCE_MS = 1200;

/**
 * Comparable form of a document (ignores client-only ids).
 *
 * @param {Object} doc
 */
export function signature( doc ) {
	return JSON.stringify( {
		title: doc.title,
		status: doc.status,
		settings: doc.settings,
		fields: doc.fields.map( ( { uid, ...field } ) => ( {
			...field,
			options: field.options.map( ( { id, ...option } ) => option ),
		} ) ),
	} );
}

/**
 * @param {Object|null} form     Server form ({ id, title, status, fields, settings }).
 * @param {Object}      defaults Bootstrap defaults.
 */
export function docFromServer( form, defaults ) {
	return {
		id: form?.id || 0,
		title: form?.title || '',
		status: form?.status || 'draft',
		fields: ( form?.fields || [] ).map( fromStored ),
		settings: normalizeSettings( form?.settings, defaults.settings ),
	};
}

export function initialState( doc, saved ) {
	return {
		doc,
		past: [],
		future: [],
		last: null,
		savedSig: saved ? signature( doc ) : null,
		selected: null,
		saving: false,
		legacyDirty: false,
	};
}

/**
 * Reducer factory (needs type metadata to keep field keys and references consistent).
 *
 * @param {Object} types
 */
export function makeReducer( types ) {
	const withRemap = ( before, after ) =>
		remapKeys(
			after,
			effectiveKeys( before.fields, types ),
			effectiveKeys( after.fields, types )
		);

	return function reducer( state, action ) {
		switch ( action.type ) {
			case 'load':
				return {
					...initialState( action.doc, action.saved ),
					selected: action.select ?? null,
				};

			case 'edit': {
				const edited = action.recipe( state.doc );
				if ( ! edited || edited === state.doc ) {
					return state;
				}
				const doc = withRemap( state.doc, edited );
				const now = Date.now();
				const coalesce =
					action.coalesce &&
					state.last &&
					state.last.key === action.coalesce &&
					now - state.last.at < COALESCE_MS;
				return {
					...state,
					doc,
					past: coalesce
						? state.past
						: [
								...state.past,
								{ doc: state.doc, selected: state.selected },
							].slice( -HISTORY_LIMIT ),
					future: [],
					last: action.coalesce
						? { key: action.coalesce, at: now }
						: null,
					selected:
						action.select !== undefined
							? action.select
							: state.selected,
				};
			}

			case 'undo': {
				if ( ! state.past.length ) {
					return state;
				}
				const previous = state.past[ state.past.length - 1 ];
				return {
					...state,
					doc: previous.doc,
					past: state.past.slice( 0, -1 ),
					future: [
						{ doc: state.doc, selected: state.selected },
						...state.future,
					],
					last: null,
					selected: previous.doc.fields.some(
						( field ) => field.uid === previous.selected
					)
						? previous.selected
						: null,
				};
			}

			case 'redo': {
				if ( ! state.future.length ) {
					return state;
				}
				const next = state.future[ 0 ];
				return {
					...state,
					doc: next.doc,
					past: [
						...state.past,
						{ doc: state.doc, selected: state.selected },
					],
					future: state.future.slice( 1 ),
					last: null,
					selected: next.doc.fields.some(
						( field ) => field.uid === next.selected
					)
						? next.selected
						: null,
				};
			}

			case 'select':
				return state.selected === action.uid
					? state
					: { ...state, selected: action.uid };

			case 'saving':
				return { ...state, saving: action.saving };

			case 'legacy-dirty':
				return state.legacyDirty
					? state
					: { ...state, legacyDirty: true };

			case 'saved': {
				const server = docFromServer( action.form, action.defaults );
				// Keep client ids (selection, React keys) by pairing the fields the server kept, in order.
				const kept = action.sent.fields.filter( ( field ) =>
					isSavable( field, types )
				);
				const paired = kept.length === server.fields.length;
				if ( paired ) {
					server.fields = server.fields.map( ( field, index ) => ( {
						...field,
						uid: kept[ index ].uid,
					} ) );
				}
				const unchanged =
					signature( state.doc ) === signature( action.sent );
				if ( unchanged ) {
					return {
						...state,
						doc: server,
						savedSig: signature( server ),
						saving: false,
						legacyDirty: false,
						last: null,
						selected: server.fields.some(
							( field ) => field.uid === state.selected
						)
							? state.selected
							: null,
					};
				}
				// Edited while saving: keep the edits, adopt the id and the keys the server assigned.
				const keys = {};
				if ( paired ) {
					server.fields.forEach(
						( field ) => ( keys[ field.uid ] = field.key )
					);
				}
				return {
					...state,
					doc: {
						...state.doc,
						id: server.id,
						fields: state.doc.fields.map( ( field ) =>
							! field.key && keys[ field.uid ]
								? { ...field, key: keys[ field.uid ] }
								: field
						),
					},
					savedSig: signature( server ),
					saving: false,
					legacyDirty: false,
				};
			}

			default:
				return state;
		}
	};
}

export const BuilderContext = createContext( null );
export const useBuilder = () => useContext( BuilderContext );
