/**
 * Fennec Forms builder.
 *
 * Source for assets/builder/build/, built with `@wordpress/scripts` (the "Source
 * code" section of readme.txt has the steps). React and all `@wordpress/*` packages except the
 * icons come from WordPress core; the Fennec admin UI kit is the `fennec-admin-ui` script.
 *
 * Public API for add-ons (script dependency `fennec-forms-builder-app`,
 * global `window.fennecForms.builder`):
 *   - RulesEditor, MergeTagInput, OptionsEditor: builder controls to reuse.
 *   - useBuilder(): { state, data, types, keys, actions, dirty } inside builder panels.
 *   - useCandidates( uid|null ): fields a rule may reference (null = all).
 * JS filters (@wordpress/hooks):
 *   - fennecForms.builder.settingsTabs     ( tabs[], context ) => tabs[]  { name, title, icon?, badge?, render( context ) }
 *   - fennecForms.builder.inspectorPanels  ( panels[], { field, meta } ) => panels[]  { name, title, tab: field|logic|advanced, types?, render( props ) }
 *   - fennecForms.builder.fieldPreview     ( element|null, { field, meta, data } ) => element|null
 *   - fennecForms.builder.configControl    ( element|null, { name, spec, value, onChange, field } ) => element|null
 *   - fennecForms.builder.newField         ( field, { type, meta } ) => field
 * Actions: fennecForms.builder.saved ( form ).
 */
import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import { __ } from '@wordpress/i18n';
import { setStrings } from '@fennec/admin-ui';

import App from './app';
import './builder.scss';

export { default as RulesEditor } from './components/rules-editor';
export { default as MergeTagInput } from './components/merge-tag-input';
export { default as OptionsEditor } from './components/options-editor';
export { useCandidates } from './components/inspector';
export { useBuilder } from './store';

setStrings( {
	dismiss: __( 'Dismiss', 'fennec-forms' ),
	close: __( 'Close', 'fennec-forms' ),
	/* translators: %1$s: item name */
	dragHandle: __( 'Move %1$s', 'fennec-forms' ),
	sortInstructions: __(
		'Press Space or Enter to pick up. Use the arrow keys to move, Space or Enter to drop, Escape to cancel.',
		'fennec-forms'
	),
	/* translators: 1: item name, 2: position, 3: total */
	sortPicked: __( '%1$s picked up. Position %2$d of %3$d.', 'fennec-forms' ),
	/* translators: 1: item name, 2: position, 3: total */
	sortMoved: __( '%1$s moved to position %2$d of %3$d.', 'fennec-forms' ),
	/* translators: 1: item name, 2: position, 3: total */
	sortDropped: __( '%1$s dropped at position %2$d of %3$d.', 'fennec-forms' ),
	/* translators: 1: item name, 2: position, 3: total */
	sortCancelled: __(
		'Move cancelled. %1$s returned to position %2$d of %3$d.',
		'fennec-forms'
	),
} );

domReady( () => {
	const root = document.getElementById( 'fennec-forms-builder' );
	if ( ! root || ! window.fennecFormsBuilderData ) {
		return;
	}
	createRoot( root ).render( <App data={ window.fennecFormsBuilderData } /> );
} );
