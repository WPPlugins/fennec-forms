/**
 * Builder app shell: state, actions, saving, shortcuts, unsaved-changes guard.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useReducer,
	useRef,
	useState,
} from '@wordpress/element';
import { applyFilters, doAction } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import {
	ToastProvider,
	isTypingTarget,
	matchesShortcut,
	moveItem,
	useToasts,
} from '@fennec/admin-ui';

import {
	BuilderContext,
	docFromServer,
	initialState,
	makeReducer,
	signature,
} from './store';
import {
	createField,
	duplicateField,
	effectiveKeys,
	fromStored,
	isSavable,
	normalizeSettings,
} from './model';
import { saveForm } from './api';
import TopBar from './components/top-bar';
import Palette from './components/palette';
import Canvas from './components/canvas';
import Inspector from './components/inspector';
import SettingsView from './components/settings-view';
import PreviewView from './components/preview-view';
import TemplateGallery from './components/template-gallery';
import ShortcutsModal from './components/shortcuts-modal';

function docFromTemplate( template, data ) {
	return {
		id: 0,
		title: template ? template.title : __( 'New form', 'fennec-forms' ),
		status: 'draft',
		fields: ( template?.fields || [] ).map( fromStored ),
		settings: normalizeSettings(
			template?.settings,
			data.defaults.settings
		),
	};
}

function initialView( data ) {
	if ( data.form ) {
		return {
			view: 'build',
			doc: docFromServer( data.form, data.defaults ),
			saved: true,
		};
	}
	const slug = new URLSearchParams( window.location.search ).get(
		'template'
	);
	const template = data.templates.find( ( item ) => item.slug === slug );
	if ( template || slug === 'blank' ) {
		return {
			view: 'build',
			doc: docFromTemplate( template || null, data ),
			saved: false,
		};
	}
	return {
		view: 'gallery',
		doc: docFromTemplate( null, data ),
		saved: false,
	};
}

function Builder( { data } ) {
	const types = data.types;
	const start = useMemo( () => initialView( data ), [ data ] );
	const reducer = useMemo( () => makeReducer( types ), [ types ] );
	const [ state, dispatch ] = useReducer( reducer, null, () =>
		initialState( start.doc, start.saved )
	);
	const [ view, setView ] = useState( start.view );
	const [ shortcutsOpen, setShortcutsOpen ] = useState( false );
	const [ reloadKey, setReloadKey ] = useState( 0 );
	const { show } = useToasts();
	const nonce = useRef(
		document.querySelector( '#fennec-builder-nonce [name="_wpnonce"]' )
			?.value || data.nonces.save
	);
	const stateRef = useRef( state );
	stateRef.current = state;
	const formSettingRef = useRef();

	const { doc } = state;
	const keys = useMemo(
		() => effectiveKeys( doc.fields, types ),
		[ doc.fields, types ]
	);
	const dirty = state.legacyDirty || state.savedSig !== signature( doc );

	const edit = useCallback(
		( recipe, coalesce, select ) =>
			dispatch( { type: 'edit', recipe, coalesce, select } ),
		[]
	);

	const actions = useMemo( () => {
		const fieldIndex = ( uid ) =>
			stateRef.current.doc.fields.findIndex(
				( field ) => field.uid === uid
			);
		const api = {
			select: ( uid ) => dispatch( { type: 'select', uid } ),
			undo: () => dispatch( { type: 'undo' } ),
			redo: () => dispatch( { type: 'redo' } ),
			setTitle: ( title ) =>
				edit( ( current ) => ( { ...current, title } ), 'title' ),
			setStatus: ( status ) =>
				edit( ( current ) =>
					current.status === status ? current : { ...current, status }
				),
			updateSettings: ( patch, coalesce ) =>
				edit(
					( current ) => ( {
						...current,
						settings: {
							...current.settings,
							...( typeof patch === 'function'
								? patch( current.settings )
								: patch ),
						},
					} ),
					coalesce && `settings:${ coalesce }`
				),
			updateField: ( uid, patch, coalesce ) =>
				edit(
					( current ) => ( {
						...current,
						fields: current.fields.map( ( field ) =>
							field.uid === uid
								? {
										...field,
										...( typeof patch === 'function'
											? patch( field )
											: patch ),
									}
								: field
						),
					} ),
					coalesce && `field:${ uid }:${ coalesce }`
				),
			addField: ( type, at ) => {
				const meta = types[ type ];
				if ( ! meta ) {
					return;
				}
				const field = applyFilters(
					'fennecForms.builder.newField',
					createField( type, meta, {
						/* translators: %d: option number */
						option: __( 'Option %d', 'fennec-forms' ),
					} ),
					{ type, meta }
				);
				const current = stateRef.current;
				const selectedIndex = current.doc.fields.findIndex(
					( item ) => item.uid === current.selected
				);
				const index =
					at ??
					( selectedIndex > -1
						? selectedIndex + 1
						: current.doc.fields.length );
				edit(
					( docNow ) => {
						const fields = docNow.fields.slice();
						fields.splice( index, 0, field );
						return { ...docNow, fields };
					},
					undefined,
					field.uid
				);
				show(
					sprintf(
						/* translators: %s: field type */ __(
							'%s added',
							'fennec-forms'
						),
						meta.label
					),
					{ id: 'added', timeout: 2000 }
				);
			},
			removeField: ( uid ) => {
				const field = stateRef.current.doc.fields.find(
					( item ) => item.uid === uid
				);
				if ( ! field ) {
					return;
				}
				const index = fieldIndex( uid );
				const neighbor =
					stateRef.current.doc.fields[ index + 1 ] ||
					stateRef.current.doc.fields[ index - 1 ];
				edit(
					( current ) => ( {
						...current,
						fields: current.fields.filter(
							( item ) => item.uid !== uid
						),
					} ),
					undefined,
					neighbor?.uid ?? null
				);
				show(
					sprintf(
						/* translators: %s: field label */ __(
							'Deleted “%s”',
							'fennec-forms'
						),
						field.label || types[ field.type ]?.label
					),
					{
						id: 'deleted',
						action: {
							label: __( 'Undo', 'fennec-forms' ),
							onClick: () => dispatch( { type: 'undo' } ),
						},
					}
				);
			},
			duplicateField: ( uid ) => {
				const index = fieldIndex( uid );
				if ( index < 0 ) {
					return;
				}
				const copy = duplicateField(
					stateRef.current.doc.fields[ index ],
					/* translators: %s: field label */
					__( '%s (copy)', 'fennec-forms' )
				);
				edit(
					( current ) => {
						const fields = current.fields.slice();
						fields.splice( index + 1, 0, copy );
						return { ...current, fields };
					},
					undefined,
					copy.uid
				);
			},
			moveField: ( from, to ) => {
				const total = stateRef.current.doc.fields.length;
				if ( to < 0 || to >= total || from === to ) {
					return;
				}
				edit( ( current ) => ( {
					...current,
					fields: moveItem( current.fields, from, to ),
				} ) );
			},
			focusFormSetting: () =>
				window.requestAnimationFrame( () =>
					formSettingRef.current?.focus()
				),
		};
		return api;
	}, [ edit, types, show ] );

	const save = useCallback(
		async ( status ) => {
			const current = stateRef.current;
			if ( current.saving ) {
				return;
			}
			const problems = current.doc.fields.filter(
				( field ) => ! isSavable( field, types )
			);
			if ( problems.length ) {
				setView( 'build' );
				dispatch( { type: 'select', uid: problems[ 0 ].uid } );
				show(
					__(
						'Some fields need a label (and choice fields at least one option) before you can save.',
						'fennec-forms'
					),
					{ tone: 'error', timeout: 7000 }
				);
				return;
			}
			let sent = current.doc;
			if ( status && status !== sent.status ) {
				sent = { ...sent, status };
				dispatch( {
					type: 'edit',
					recipe: ( docNow ) => ( { ...docNow, status } ),
				} );
			}
			dispatch( { type: 'saving', saving: true } );
			try {
				const result = await saveForm( sent, nonce.current, data.urls );
				nonce.current = result.nonce;
				dispatch( {
					type: 'saved',
					form: result.form,
					sent,
					defaults: data.defaults,
				} );
				if ( result.created ) {
					window.history.replaceState(
						null,
						'',
						result.urls.builder
					);
				}
				data.urls.classic = result.urls.classic;
				let message = __( 'Saved', 'fennec-forms' );
				if ( result.created ) {
					message =
						result.form.status === 'publish'
							? __( 'Form created and published', 'fennec-forms' )
							: __( 'Form created as a draft', 'fennec-forms' );
				} else if (
					status === 'publish' &&
					current.doc.status !== 'publish'
				) {
					message = __(
						'Published. Your form is live wherever it’s embedded.',
						'fennec-forms'
					);
				}
				if ( result.warning ) {
					show( result.warning, { tone: 'error', timeout: 9000 } );
				} else {
					show( message );
				}
				setReloadKey( ( key ) => key + 1 );
				doAction( 'fennecForms.builder.saved', result.form );
			} catch ( error ) {
				dispatch( { type: 'saving', saving: false } );
				show( error.message, { tone: 'error', timeout: 9000 } );
			}
		},
		[ data, types, show ]
	);

	// Keyboard shortcuts.
	useEffect( () => {
		if ( view === 'gallery' ) {
			return undefined;
		}
		function onKeyDown( event ) {
			if ( matchesShortcut( event, 'mod+s' ) ) {
				event.preventDefault();
				save();
				return;
			}
			if ( matchesShortcut( event, 'mod+z' ) ) {
				event.preventDefault();
				actions.undo();
				return;
			}
			if (
				matchesShortcut( event, 'mod+shift+z' ) ||
				matchesShortcut( event, 'mod+y' )
			) {
				event.preventDefault();
				actions.redo();
				return;
			}
			if ( isTypingTarget( event.target ) || event.defaultPrevented ) {
				return;
			}
			if (
				event.target.closest?.(
					'.components-modal__frame, .components-popover'
				)
			) {
				return;
			}
			const selected = stateRef.current.selected;
			if ( event.key === '?' ) {
				event.preventDefault();
				setShortcutsOpen( true );
			} else if ( event.key === '/' && view === 'build' ) {
				event.preventDefault();
				document
					.querySelector(
						'#fb-palette-search input, input#fb-palette-search'
					)
					?.focus();
			} else if ( view === 'build' && selected ) {
				const index = stateRef.current.doc.fields.findIndex(
					( field ) => field.uid === selected
				);
				if ( event.key === 'Escape' ) {
					actions.select( null );
				} else if (
					( event.key === 'Delete' || event.key === 'Backspace' ) &&
					! event.target.closest?.( '.fb-pane--right' )
				) {
					event.preventDefault();
					actions.removeField( selected );
				} else if ( matchesShortcut( event, 'mod+d' ) ) {
					event.preventDefault();
					actions.duplicateField( selected );
				} else if (
					event.altKey &&
					( event.key === 'ArrowUp' || event.key === 'ArrowDown' ) &&
					! event.target.closest?.( '.fb-field' )
				) {
					event.preventDefault();
					actions.moveField(
						index,
						event.key === 'ArrowUp' ? index - 1 : index + 1
					);
				}
			}
		}
		window.addEventListener( 'keydown', onKeyDown );
		return () => window.removeEventListener( 'keydown', onKeyDown );
	}, [ view, save, actions ] );

	// Unsaved-changes guard.
	useEffect( () => {
		if ( ! dirty || view === 'gallery' ) {
			return undefined;
		}
		const guard = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', guard );
		return () => window.removeEventListener( 'beforeunload', guard );
	}, [ dirty, view ] );

	// Classic extension sections (hosted in Settings → Add-ons) read fields like the classic builder.
	useEffect( () => {
		window.fennecFormsBuilderFields = () =>
			doc.fields.map( ( field ) =>
				isSavable( field, types )
					? {
							key: keys[ field.uid ],
							label: field.label,
							type: field.type,
							input: !! types[ field.type ]?.input,
							options: field.options.map(
								( option ) => option.label
							),
						}
					: null
			);
		document.dispatchEvent(
			new window.CustomEvent( 'fennec-forms:fields-changed' )
		);
	}, [ doc.fields, keys, types ] );

	useEffect( () => {
		const legacy = document.getElementById( 'fennec-builder-legacy' );
		if ( ! legacy ) {
			return undefined;
		}
		const mark = () => dispatch( { type: 'legacy-dirty' } );
		legacy.addEventListener( 'input', mark );
		legacy.addEventListener( 'change', mark );
		legacy.addEventListener( 'submit', ( event ) =>
			event.preventDefault()
		);
		return () => {
			legacy.removeEventListener( 'input', mark );
			legacy.removeEventListener( 'change', mark );
		};
	}, [] );

	const context = useMemo(
		() => ( {
			state,
			dispatch,
			data,
			types,
			keys,
			actions,
			dirty,
			formSettingRef,
		} ),
		[ state, data, types, keys, actions, dirty ]
	);

	if ( view === 'gallery' ) {
		return (
			<BuilderContext.Provider value={ context }>
				<TemplateGallery
					data={ data }
					onPick={ ( template ) => {
						dispatch( {
							type: 'load',
							doc: docFromTemplate( template, data ),
							saved: false,
						} );
						setView( 'build' );
					} }
				/>
			</BuilderContext.Provider>
		);
	}

	return (
		<BuilderContext.Provider value={ context }>
			<div className={ `fb-app is-${ view }` }>
				<TopBar
					view={ view }
					setView={ setView }
					onSave={ save }
					onShortcuts={ () => setShortcutsOpen( true ) }
				/>
				<main className="fb-main">
					{ view === 'build' && (
						<div
							className="fb-build"
							role="tabpanel"
							id="fb-view-panel-build"
							aria-labelledby="fb-view-tab-build"
						>
							<Palette />
							<Canvas />
							<Inspector />
						</div>
					) }
					{ view === 'settings' && (
						<div
							role="tabpanel"
							id="fb-view-panel-settings"
							aria-labelledby="fb-view-tab-settings"
							className="fb-view-panel"
						>
							<SettingsView />
						</div>
					) }
					{ view === 'preview' && (
						<div
							role="tabpanel"
							id="fb-view-panel-preview"
							aria-labelledby="fb-view-tab-preview"
							className="fb-view-panel"
						>
							<PreviewView
								onSave={ () => save() }
								reloadKey={ reloadKey }
							/>
						</div>
					) }
				</main>
				{ shortcutsOpen && (
					<ShortcutsModal
						onClose={ () => setShortcutsOpen( false ) }
					/>
				) }
			</div>
		</BuilderContext.Provider>
	);
}

export default function App( { data } ) {
	return (
		<ToastProvider>
			<Builder data={ data } />
		</ToastProvider>
	);
}
