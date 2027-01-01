/**
 * Right pane: settings for the selected field (registry-driven), or the form
 * when nothing is selected. Add-ons add panels via `fennecForms.builder.inspectorPanels`.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import {
	Button,
	SelectControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { applyFilters } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import {
	copy,
	trash,
	funnel,
	settings as settingsIcon,
	Icon,
} from '@wordpress/icons';
import {
	Badge,
	FieldRow,
	Inspector as InspectorShell,
	Notice,
	Panel,
	SegmentedControl,
	Tabs,
	TabPanel,
	ToggleRow,
	useToasts,
} from '@fennec/admin-ui';

import { useBuilder } from '../store';
import { configDefaults, isSavable, newUid } from '../model';
import { TypeIcon } from '../icons';
import OptionsEditor from './options-editor';
import RulesEditor from './rules-editor';

/**
 * One type setting from the type's config_schema().
 * @param {Object}                         root0
 * @param {string}                         root0.name
 * @param {Object}                         root0.spec
 * @param {string|number|boolean|string[]} root0.value
 * @param {Function}                       root0.onChange
 * @param {Object}                         root0.field
 */
function ConfigControl( { name, spec, value, onChange, field } ) {
	const custom = applyFilters( 'fennecForms.builder.configControl', null, {
		name,
		spec,
		value,
		onChange,
		field,
	} );
	if ( custom ) {
		return custom;
	}
	const common = {
		__nextHasNoMarginBottom: true,
		label: spec.label,
		help: spec.help || undefined,
	};
	switch ( spec.type ) {
		case 'bool':
			return (
				<ToggleRow
					label={ spec.label }
					checked={ !! value }
					onChange={ ( next ) => onChange( next ) }
				/>
			);
		case 'select':
			return (
				<SelectControl
					{ ...common }
					__next40pxDefaultSize
					value={ String( value ?? spec.default ?? '' ) }
					options={ Object.entries( spec.choices || {} ).map(
						( [ choice, label ] ) => ( { value: choice, label } )
					) }
					onChange={ onChange }
				/>
			);
		case 'textarea':
		case 'html':
			return (
				<TextareaControl
					{ ...common }
					rows={ 4 }
					value={ String( value ?? '' ) }
					help={
						spec.type === 'html'
							? __(
									'Basic HTML is allowed: links, bold, lists.',
									'fennec-forms'
								)
							: undefined
					}
					onChange={ ( next ) => onChange( next, true ) }
				/>
			);
		case 'number':
			return (
				<TextControl
					{ ...common }
					__next40pxDefaultSize
					type="number"
					step="any"
					value={ String( value ?? '' ) }
					onChange={ ( next ) => onChange( next, true ) }
				/>
			);
		default:
			return (
				<TextControl
					{ ...common }
					__next40pxDefaultSize
					value={ String( value ?? '' ) }
					onChange={ ( next ) => onChange( next, true ) }
				/>
			);
	}
}

/**
 * Fields a rule on `field` may reference: input fields above it, with the key they save under.
 * @param {string} uptoUid
 */
export function useCandidates( uptoUid ) {
	const { state, types, keys } = useBuilder();
	return useMemo( () => {
		const out = [];
		for ( const field of state.doc.fields ) {
			if ( uptoUid && field.uid === uptoUid ) {
				break;
			}
			const meta = types[ field.type ];
			if (
				meta?.input &&
				isSavable( field, types ) &&
				keys[ field.uid ]
			) {
				out.push( {
					key: keys[ field.uid ],
					label: field.label,
					options: meta.options
						? field.options
								.map( ( option ) => option.label )
								.filter( Boolean )
						: [],
				} );
			}
		}
		return out;
	}, [ state.doc.fields, types, keys, uptoUid ] );
}

function extensionPanels( field, meta, tab, props ) {
	const panels =
		applyFilters( 'fennecForms.builder.inspectorPanels', [], {
			field,
			meta,
		} ) || [];
	return panels
		.filter(
			( panel ) =>
				( panel.tab || 'advanced' ) === tab &&
				( ! panel.types || panel.types.includes( field.type ) )
		)
		.map( ( panel ) => (
			<Panel
				key={ panel.name }
				title={ panel.title }
				badge={ panel.badge }
				initialOpen={ panel.initialOpen !== false }
			>
				{ panel.render( props ) }
			</Panel>
		) );
}

/**
 * Label of the inspector's first text box for a field.
 *
 * @param {Object}  field    Field.
 * @param {boolean} isLayout Whether the type is a layout element.
 * @return {string} Label.
 */
function labelFieldLabel( field, isLayout ) {
	if ( field.type === 'page_break' ) {
		return __( 'Step title', 'fennec-forms' );
	}
	if ( isLayout && field.type !== 'section' ) {
		return __( 'Name (only you see this)', 'fennec-forms' );
	}
	return __( 'Label', 'fennec-forms' );
}

/**
 * What the placeholder box means for a type (hidden: the value; select: the prompt).
 *
 * @param {string} type Field type.
 * @return {{label: string, help: (string|undefined)}} Copy.
 */
function placeholderCopy( type ) {
	if ( type === 'hidden' ) {
		return {
			label: __( 'Value', 'fennec-forms' ),
			help: __(
				'Fixed text, or a tag: {page_url}, {page_title}, {referrer}, {user_email}, {user_id}, {query:utm_source}.',
				'fennec-forms'
			),
		};
	}
	if ( type === 'select' ) {
		return {
			label: __( 'Prompt', 'fennec-forms' ),
			help: __(
				'First line of the dropdown, e.g. "Choose a plan".',
				'fennec-forms'
			),
		};
	}
	return { label: __( 'Placeholder', 'fennec-forms' ), help: undefined };
}

function FieldInspector( { field } ) {
	const { data, types, keys, actions } = useBuilder();
	const { show } = useToasts();
	const [ tab, setTab ] = useState( 'field' );
	const meta = types[ field.type ] || {
		label: field.type,
		input: true,
		configSchema: {},
	};
	const candidates = useCandidates( field.uid );
	const key = keys[ field.uid ];
	const update = ( patch, coalesce ) =>
		actions.updateField( field.uid, patch, coalesce );
	const setConfig = ( name, value, coalesce ) =>
		update(
			{ config: { ...field.config, [ name ]: value } },
			coalesce ? `config:${ name }` : undefined
		);
	const schema = Object.entries( meta.configSchema || {} ).filter(
		( [ name ] ) => ! ( meta.options && name === 'default' )
	);
	const extProps = {
		field,
		meta,
		updateField: update,
		candidates,
		data,
		fieldKey: key,
	};
	const isLayout = meta.input === false;

	useEffect( () => {
		if ( tab === 'logic' && ! meta.logic ) {
			setTab( 'field' );
		}
	}, [ field.uid, meta.logic, tab ] );

	const tabs = [
		{ name: 'field', title: __( 'Field', 'fennec-forms' ) },
		meta.logic !== false && {
			name: 'logic',
			title: __( 'Logic', 'fennec-forms' ),
			badge: field.conditions ? (
				<Icon icon={ funnel } size={ 14 } className="fb-tab-flag" />
			) : null,
		},
		{ name: 'advanced', title: __( 'Advanced', 'fennec-forms' ) },
	].filter( Boolean );

	const typeOptions = Object.entries( data.groups ).flatMap(
		( [ group, groupLabel ] ) =>
			Object.entries( types )
				.filter( ( [ , candidate ] ) => candidate.group === group )
				.map( ( [ typeKey, candidate ] ) => ( {
					value: typeKey,
					label: `${ groupLabel } › ${ candidate.label }`,
				} ) )
	);

	return (
		<InspectorShell
			className="fb-inspector"
			title={ field.label || __( 'Untitled', 'fennec-forms' ) }
			subtitle={ meta.label }
			icon={ <TypeIcon type={ field.type } meta={ meta } size={ 20 } /> }
			actions={
				<>
					<Button
						icon={ copy }
						size="small"
						label={ __( 'Duplicate', 'fennec-forms' ) }
						onClick={ () => actions.duplicateField( field.uid ) }
					/>
					<Button
						icon={ trash }
						size="small"
						isDestructive
						label={ __( 'Delete', 'fennec-forms' ) }
						onClick={ () => actions.removeField( field.uid ) }
					/>
				</>
			}
			tabs={
				<Tabs
					id="fb-inspector"
					label={ __( 'Field settings', 'fennec-forms' ) }
					tabs={ tabs }
					selected={ tab }
					onSelect={ setTab }
					size="small"
				/>
			}
		>
			<TabPanel id="fb-inspector" name="field" selected={ tab }>
				<Panel
					title={
						isLayout
							? __( 'Content', 'fennec-forms' )
							: __( 'Question', 'fennec-forms' )
					}
				>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ labelFieldLabel( field, isLayout ) }
						value={ field.label }
						onChange={ ( label ) => update( { label }, 'label' ) }
						className="fb-inspector-label"
					/>
					{ ! field.label.trim() && (
						<Notice tone="warning">
							<p>
								{ __(
									'Fields without a label are not saved.',
									'fennec-forms'
								) }
							</p>
						</Notice>
					) }
					{ field.type === 'file' && data.uploads?.problem && (
						<Notice tone="warning">
							<p>{ data.uploads.problem }</p>
						</Notice>
					) }
					{ field.type === 'product' &&
						! String( field.config?.price ?? '' ).trim() &&
						! String( field.config?.choices ?? '' ).trim() && (
							<Notice tone="warning">
								<p>
									{ __(
										'This product has no price yet. A new form stays a draft until every product has a price or priced options.',
										'fennec-forms'
									) }
								</p>
							</Notice>
						) }
					{ field.type !== 'page_break' &&
						field.type !== 'hidden' && (
							<TextareaControl
								__nextHasNoMarginBottom
								label={ __( 'Help text', 'fennec-forms' ) }
								help={ __(
									'Shown under the field.',
									'fennec-forms'
								) }
								rows={ 2 }
								value={ field.description }
								onChange={ ( description ) =>
									update( { description }, 'description' )
								}
							/>
						) }
					{ meta.placeholder && (
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ placeholderCopy( field.type ).label }
							help={ placeholderCopy( field.type ).help }
							value={ field.placeholder }
							onChange={ ( placeholder ) =>
								update( { placeholder }, 'placeholder' )
							}
						/>
					) }
				</Panel>
				{ meta.options && (
					<Panel
						title={ __( 'Options', 'fennec-forms' ) }
						badge={ <Badge>{ field.options.length }</Badge> }
					>
						<OptionsEditor
							field={ field }
							multiple={ field.type === 'checkbox' }
							onChange={ ( options, coalesce ) =>
								update( { options }, coalesce )
							}
							onDefaults={
								meta.configSchema?.default
									? ( labels ) =>
											setConfig(
												'default',
												labels.join( ', ' )
											)
									: null
							}
						/>
					</Panel>
				) }
				{ ( meta.requirable || meta.widths ) && (
					<Panel
						title={ __( 'Layout and validation', 'fennec-forms' ) }
					>
						{ meta.requirable && (
							<ToggleRow
								label={ __( 'Required', 'fennec-forms' ) }
								help={ __(
									'Visitors must answer before they can submit (or go to the next step).',
									'fennec-forms'
								) }
								checked={ field.required }
								onChange={ ( required ) =>
									update( { required } )
								}
							/>
						) }
						{ meta.widths && (
							<SegmentedControl
								label={ __( 'Width', 'fennec-forms' ) }
								value={ field.width || 'full' }
								options={ Object.entries( data.widths ).map(
									( [ value, label ] ) => ( { value, label } )
								) }
								onChange={ ( width ) => update( { width } ) }
							/>
						) }
					</Panel>
				) }
				{ !! schema.length && (
					<Panel
						title={ sprintf(
							/* translators: %s: field type */ __(
								'%s settings',
								'fennec-forms'
							),
							meta.label
						) }
					>
						{ schema.map( ( [ name, spec ] ) => (
							<ConfigControl
								key={ name }
								name={ name }
								spec={ spec }
								field={ field }
								value={ field.config?.[ name ] }
								onChange={ ( value, coalesce ) =>
									setConfig( name, value, coalesce )
								}
							/>
						) ) }
					</Panel>
				) }
				{ extensionPanels( field, meta, 'field', extProps ) }
			</TabPanel>

			<TabPanel id="fb-inspector" name="logic" selected={ tab }>
				<div className="fb-inspector__pad">
					<RulesEditor
						value={ field.conditions }
						onChange={ ( conditions ) => update( { conditions } ) }
						candidates={ candidates }
						toggleLabel={ __(
							'Show or hide this field based on earlier answers',
							'fennec-forms'
						) }
						toggleHelp={ __(
							'Hidden fields are never required and never stored.',
							'fennec-forms'
						) }
					/>
				</div>
				{ extensionPanels( field, meta, 'logic', extProps ) }
			</TabPanel>

			<TabPanel id="fb-inspector" name="advanced" selected={ tab }>
				<Panel title={ __( 'Field key', 'fennec-forms' ) }>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Key', 'fennec-forms' ) }
						help={ __(
							'Names this field in merge tags, webhooks, and exports. Lowercase letters, numbers, - and _. Changing it after launch breaks integrations that use the old key.',
							'fennec-forms'
						) }
						value={ field.key }
						placeholder={ key || '' }
						onChange={ ( next ) =>
							update(
								{
									key: next
										.toLowerCase()
										.replace( /[^a-z0-9_-]/g, '' ),
								},
								'key'
							)
						}
					/>
					{ key && meta.input !== false && (
						<FieldRow label={ __( 'Merge tag', 'fennec-forms' ) }>
							<div className="fb-copy-row">
								<code>{ `{field:${ key }}` }</code>
								<Button
									size="small"
									variant="tertiary"
									onClick={ () => {
										window.navigator.clipboard?.writeText(
											`{field:${ key }}`
										);
										show(
											__(
												'Merge tag copied',
												'fennec-forms'
											)
										);
									} }
								>
									{ __( 'Copy', 'fennec-forms' ) }
								</Button>
							</div>
						</FieldRow>
					) }
				</Panel>
				<Panel title={ __( 'Field type', 'fennec-forms' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Change type', 'fennec-forms' ) }
						help={ __(
							'Keeps the label, help text, and options where the new type uses them.',
							'fennec-forms'
						) }
						value={ field.type }
						options={
							types[ field.type ]
								? typeOptions
								: [
										{
											value: field.type,
											label: field.type,
										},
										...typeOptions,
									]
						}
						onChange={ ( type ) => {
							const next = types[ type ];
							update( {
								type,
								config: {
									...configDefaults( next ),
									...Object.fromEntries(
										Object.entries(
											field.config || {}
										).filter(
											( [ name ] ) =>
												name in
												( next?.configSchema || {} )
										)
									),
								},
								required: next?.requirable
									? field.required
									: false,
								conditions:
									next?.logic === false
										? null
										: field.conditions,
								options:
									next?.options && ! field.options.length
										? [
												{
													id: newUid(),
													label: __(
														'Option 1',
														'fennec-forms'
													),
													value: '',
												},
											]
										: field.options,
							} );
						} }
					/>
				</Panel>
				{ extensionPanels( field, meta, 'advanced', extProps ) }
			</TabPanel>
		</InspectorShell>
	);
}

function FormInspector() {
	const { state, types, actions, formSettingRef } = useBuilder();
	const { doc } = state;
	const inputs = doc.fields.filter(
		( field ) => types[ field.type ]?.input && field.type !== 'hidden'
	).length;
	const steps =
		doc.fields.filter( ( field ) => field.type === 'page_break' ).length +
		1;
	const { show } = useToasts();
	const shortcode = doc.id ? `[fennec_form id="${ doc.id }"]` : '';

	return (
		<InspectorShell
			className="fb-inspector"
			title={ __( 'Form', 'fennec-forms' ) }
			subtitle={ __( 'Select a field to edit it', 'fennec-forms' ) }
			icon={ <Icon icon={ settingsIcon } size={ 20 } /> }
		>
			<Panel title={ __( 'Basics', 'fennec-forms' ) }>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Form name', 'fennec-forms' ) }
					value={ doc.title }
					onChange={ ( title ) => actions.setTitle( title ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Submit button text', 'fennec-forms' ) }
					value={ doc.settings.submit_label }
					ref={ formSettingRef }
					onChange={ ( value ) =>
						actions.updateSettings(
							{ submit_label: value },
							'submit_label'
						)
					}
				/>
				<SegmentedControl
					label={ __( 'Status', 'fennec-forms' ) }
					value={ doc.status }
					options={ [
						{
							value: 'draft',
							label: __( 'Draft', 'fennec-forms' ),
						},
						{
							value: 'publish',
							label: __( 'Published', 'fennec-forms' ),
						},
					] }
					onChange={ ( status ) => actions.setStatus( status ) }
				/>
			</Panel>
			<Panel title={ __( 'At a glance', 'fennec-forms' ) }>
				<dl className="fb-stats">
					<div>
						<dt>{ __( 'Fields', 'fennec-forms' ) }</dt>
						<dd>{ inputs }</dd>
					</div>
					<div>
						<dt>{ __( 'Steps', 'fennec-forms' ) }</dt>
						<dd>{ steps }</dd>
					</div>
					<div>
						<dt>{ __( 'With logic', 'fennec-forms' ) }</dt>
						<dd>
							{
								doc.fields.filter(
									( field ) => field.conditions
								).length
							}
						</dd>
					</div>
				</dl>
			</Panel>
			<Panel title={ __( 'Embed', 'fennec-forms' ) }>
				{ shortcode ? (
					<>
						<div className="fb-copy-row">
							<code>{ shortcode }</code>
							<Button
								size="small"
								variant="tertiary"
								onClick={ () => {
									window.navigator.clipboard?.writeText(
										shortcode
									);
									show(
										__( 'Shortcode copied', 'fennec-forms' )
									);
								} }
							>
								{ __( 'Copy', 'fennec-forms' ) }
							</Button>
						</div>
						<p className="fb-help">
							{ __(
								'Or add the "Fennec Form" block in the editor and pick this form.',
								'fennec-forms'
							) }
						</p>
					</>
				) : (
					<p className="fb-help">
						{ __(
							'Save the form to get its shortcode and block.',
							'fennec-forms'
						) }
					</p>
				) }
			</Panel>
		</InspectorShell>
	);
}

export default function Inspector() {
	const { state } = useBuilder();
	const field = state.doc.fields.find(
		( item ) => item.uid === state.selected
	);
	return (
		<div className="fb-pane fb-pane--right">
			{ field ? (
				<FieldInspector key={ field.uid } field={ field } />
			) : (
				<FormInspector />
			) }
		</div>
	);
}
