/**
 * Left pane: field palette (grouped by the type registry, searchable, drag or
 * click to add) and an outline of the form (keyboard-sortable list).
 */
import { useMemo, useState } from '@wordpress/element';
import { SearchControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Icon, funnel, unseen } from '@wordpress/icons';
import { EmptyState, SortableList, Tabs, TabPanel, cx } from '@fennec/admin-ui';

import { useBuilder } from '../store';
import { TypeIcon } from '../icons';
import { FIELD_TYPE_MIME } from './canvas';

function PaletteItem( { type, meta, onAdd } ) {
	return (
		<li>
			<button
				type="button"
				className="fb-palette__item"
				draggable
				onDragStart={ ( event ) => {
					event.dataTransfer.effectAllowed = 'copy';
					event.dataTransfer.setData( FIELD_TYPE_MIME, type );
					event.dataTransfer.setData( 'text/plain', meta.label );
				} }
				onClick={ () => onAdd( type ) }
				title={ meta.description || meta.label }
				aria-describedby={
					meta.description ? `fb-palette-desc-${ type }` : undefined
				}
			>
				<span className="fb-palette__icon">
					<TypeIcon type={ type } meta={ meta } size={ 20 } />
				</span>
				<span className="fb-palette__label">{ meta.label }</span>
			</button>
			{ meta.description && (
				<span
					id={ `fb-palette-desc-${ type }` }
					className="screen-reader-text"
				>
					{ meta.description }
				</span>
			) }
		</li>
	);
}

function FieldsTab() {
	const { data, types, actions } = useBuilder();
	const [ search, setSearch ] = useState( '' );

	const groups = useMemo( () => {
		const needle = search.trim().toLowerCase();
		return Object.entries( data.groups )
			.map( ( [ group, label ] ) => ( {
				group,
				label,
				types: Object.entries( types ).filter(
					( [ key, meta ] ) =>
						meta.group === group &&
						( ! needle ||
							meta.label.toLowerCase().includes( needle ) ||
							key.includes( needle ) ||
							( meta.description || '' )
								.toLowerCase()
								.includes( needle ) )
				),
			} ) )
			.filter( ( entry ) => entry.types.length );
	}, [ data.groups, types, search ] );

	return (
		<div className="fb-palette">
			<div className="fb-palette__search">
				<SearchControl
					__nextHasNoMarginBottom
					id="fb-palette-search"
					label={ __( 'Search fields', 'fennec-forms' ) }
					placeholder={ __( 'Search fields', 'fennec-forms' ) }
					value={ search }
					onChange={ setSearch }
				/>
			</div>
			{ groups.map( ( entry ) => (
				<section
					className="fb-palette__group"
					key={ entry.group }
					aria-labelledby={ `fb-group-${ entry.group }` }
				>
					<h3
						className="fb-palette__heading"
						id={ `fb-group-${ entry.group }` }
					>
						{ entry.label }
					</h3>
					<ul className="fb-palette__grid">
						{ entry.types.map( ( [ key, meta ] ) => (
							<PaletteItem
								key={ key }
								type={ key }
								meta={ meta }
								onAdd={ ( type ) => actions.addField( type ) }
							/>
						) ) }
					</ul>
				</section>
			) ) }
			{ ! groups.length && (
				<EmptyState
					compact
					title={ __( 'No matching fields', 'fennec-forms' ) }
				>
					<p>
						{ __(
							'Try "email", "choice", or "upload".',
							'fennec-forms'
						) }
					</p>
				</EmptyState>
			) }
		</div>
	);
}

function OutlineTab() {
	const { state, types, keys, actions } = useBuilder();
	const { fields } = state.doc;
	if ( ! fields.length ) {
		return (
			<EmptyState compact title={ __( 'No fields yet', 'fennec-forms' ) }>
				<p>
					{ __(
						'Fields you add appear here in order. Reorder them with the mouse or the keyboard.',
						'fennec-forms'
					) }
				</p>
			</EmptyState>
		);
	}
	return (
		<div className="fb-outline">
			<SortableList
				label={ __( 'Form outline', 'fennec-forms' ) }
				items={ fields }
				getKey={ ( field ) => field.uid }
				getLabel={ ( field ) =>
					field.label || types[ field.type ]?.label || field.type
				}
				onMove={ ( from, to ) => actions.moveField( from, to ) }
				renderItem={ ( field, { handle } ) => (
					<div
						className={ cx(
							'fb-outline__row',
							state.selected === field.uid && 'is-selected',
							field.type === 'page_break' && 'is-break'
						) }
					>
						{ handle }
						<button
							type="button"
							className="fb-outline__select"
							onClick={ () => actions.select( field.uid ) }
							aria-current={
								state.selected === field.uid
									? 'true'
									: undefined
							}
						>
							<TypeIcon
								type={ field.type }
								meta={ types[ field.type ] }
								size={ 18 }
							/>
							<span className="fb-outline__label">
								{ field.label ||
									__( 'Untitled', 'fennec-forms' ) }
								{ field.required && (
									<span
										className="fb-outline__required"
										title={ __(
											'Required',
											'fennec-forms'
										) }
									>
										{ ' *' }
									</span>
								) }
							</span>
							{ field.conditions && (
								<Icon
									icon={ funnel }
									size={ 14 }
									className="fb-outline__flag"
								/>
							) }
							{ field.type === 'hidden' && (
								<Icon
									icon={ unseen }
									size={ 14 }
									className="fb-outline__flag"
								/>
							) }
						</button>
						<code
							className="fb-outline__key"
							title={ __( 'Field key', 'fennec-forms' ) }
						>
							{ keys[ field.uid ] || '—' }
						</code>
					</div>
				) }
			/>
			<p className="fb-outline__hint">
				{ sprintf(
					/* translators: %d: number of fields */ __(
						'%d items. Focus a handle and press Space to move it with the arrow keys.',
						'fennec-forms'
					),
					fields.length
				) }
			</p>
		</div>
	);
}

export default function Palette() {
	const [ tab, setTab ] = useState( 'fields' );
	return (
		<div className="fb-pane fb-pane--left">
			<div className="fb-pane__tabs">
				<Tabs
					id="fb-left"
					label={ __( 'Fields and outline', 'fennec-forms' ) }
					variant="segmented"
					selected={ tab }
					onSelect={ setTab }
					tabs={ [
						{
							name: 'fields',
							title: __( 'Add fields', 'fennec-forms' ),
						},
						{
							name: 'outline',
							title: __( 'Outline', 'fennec-forms' ),
						},
					] }
				/>
			</div>
			<div className="fb-pane__body">
				<TabPanel id="fb-left" name="fields" selected={ tab }>
					<FieldsTab />
				</TabPanel>
				<TabPanel id="fb-left" name="outline" selected={ tab }>
					<OutlineTab />
				</TabPanel>
			</div>
		</div>
	);
}
