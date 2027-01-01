/**
 * Choice options: sortable rows with label, optional value ("Premium | 49"),
 * default selection, and bulk paste.
 */
import { useState } from '@wordpress/element';
import { Button, TextareaControl, ToggleControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { closeSmall, plus } from '@wordpress/icons';
import { Modal, SortableList, cx } from '@fennec/admin-ui';

import { newUid } from '../model';

const parseLines = ( text ) =>
	text
		.split( /\r?\n/ )
		.map( ( line ) => line.split( '|' ) )
		.filter( ( parts ) => parts[ 0 ].trim() )
		.map( ( parts ) => ( {
			id: newUid(),
			label: parts[ 0 ].trim(),
			value: ( parts[ 1 ] || '' ).trim(),
		} ) );

/**
 * @param {Object}   props
 * @param {Object}   props.field
 * @param {boolean}  props.multiple   Checkboxes (several defaults) vs single choice.
 * @param {Function} props.onChange   ( options, coalesceKey ) => void.
 * @param {Function} props.onDefaults ( labels[] ) => void; null when the type has no default setting.
 */
export default function OptionsEditor( {
	field,
	multiple,
	onChange,
	onDefaults,
} ) {
	const [ showValues, setShowValues ] = useState( () =>
		field.options.some( ( option ) => option.value )
	);
	const [ bulk, setBulk ] = useState( null );
	const defaults = String( field.config?.default || '' )
		.split( ',' )
		.map( ( item ) => item.trim() )
		.filter( Boolean );

	const setOption = ( id, patch, coalesce ) => {
		const before = field.options.find( ( option ) => option.id === id );
		onChange(
			field.options.map( ( option ) =>
				option.id === id ? { ...option, ...patch } : option
			),
			coalesce
		);
		// Keep the default selection pointing at a renamed option.
		if (
			onDefaults &&
			patch.label !== undefined &&
			before &&
			defaults.includes( before.label )
		) {
			onDefaults(
				defaults.map( ( label ) =>
					label === before.label ? patch.label : label
				)
			);
		}
	};

	const toggleDefault = ( label ) => {
		if ( ! onDefaults ) {
			return;
		}
		if ( multiple ) {
			onDefaults(
				defaults.includes( label )
					? defaults.filter( ( item ) => item !== label )
					: [ ...defaults, label ]
			);
		} else {
			onDefaults( defaults.includes( label ) ? [] : [ label ] );
		}
	};

	const addOption = () =>
		onChange( [
			...field.options,
			{
				id: newUid(),
				label: sprintf(
					/* translators: %d: option number */ __(
						'Option %d',
						'fennec-forms'
					),
					field.options.length + 1
				),
				value: '',
			},
		] );

	return (
		<div className={ cx( 'fb-options', showValues && 'has-values' ) }>
			<div className="fb-options__head" aria-hidden="true">
				<span />
				{ onDefaults && (
					<span className="fb-options__col-default">
						{ __( 'Default', 'fennec-forms' ) }
					</span>
				) }
				<span>{ __( 'Label', 'fennec-forms' ) }</span>
				{ showValues && <span>{ __( 'Value', 'fennec-forms' ) }</span> }
				<span />
			</div>
			<SortableList
				label={ __( 'Options', 'fennec-forms' ) }
				items={ field.options }
				getKey={ ( option ) => option.id }
				getLabel={ ( option ) =>
					option.label || __( 'Untitled option', 'fennec-forms' )
				}
				onMove={ ( from, to ) => {
					const next = field.options.slice();
					const [ moved ] = next.splice( from, 1 );
					next.splice( to, 0, moved );
					onChange( next );
				} }
				renderItem={ ( option, { handle, index } ) => (
					<div className="fb-option">
						{ handle }
						{ onDefaults && (
							<input
								type="checkbox"
								className={ cx(
									'fb-option__default',
									! multiple && 'is-single'
								) }
								checked={ defaults.includes( option.label ) }
								onChange={ () => toggleDefault( option.label ) }
								aria-label={ sprintf(
									/* translators: %s: option label */ __(
										'Selected by default: %s',
										'fennec-forms'
									),
									option.label
								) }
							/>
						) }
						<input
							type="text"
							className="fb-input fb-option__label"
							value={ option.label }
							aria-label={ sprintf(
								/* translators: %d: option number */ __(
									'Option %d label',
									'fennec-forms'
								),
								index + 1
							) }
							onChange={ ( event ) =>
								setOption(
									option.id,
									{
										label: event.target.value.replace(
											/\|/g,
											''
										),
									},
									`option:${ option.id }`
								)
							}
							onKeyDown={ ( event ) => {
								if ( event.key === 'Enter' ) {
									event.preventDefault();
									addOption();
									window.requestAnimationFrame( () => {
										const inputs = event.target
											.closest( '.fb-options' )
											?.querySelectorAll(
												'.fb-option__label'
											);
										inputs?.[ inputs.length - 1 ]?.focus();
									} );
								}
							} }
						/>
						{ showValues && (
							<input
								type="text"
								className="fb-input fb-option__value"
								value={ option.value }
								placeholder={ __( 'value', 'fennec-forms' ) }
								aria-label={ sprintf(
									/* translators: %d: option number */ __(
										'Option %d value',
										'fennec-forms'
									),
									index + 1
								) }
								onChange={ ( event ) =>
									setOption(
										option.id,
										{ value: event.target.value },
										`value:${ option.id }`
									)
								}
							/>
						) }
						<Button
							icon={ closeSmall }
							size="small"
							label={ __( 'Remove option', 'fennec-forms' ) }
							onClick={ () =>
								onChange(
									field.options.filter(
										( item ) => item.id !== option.id
									)
								)
							}
						/>
					</div>
				) }
			/>
			<div className="fb-options__actions">
				<Button
					variant="secondary"
					size="compact"
					icon={ plus }
					onClick={ addOption }
				>
					{ __( 'Add option', 'fennec-forms' ) }
				</Button>
				<Button
					variant="tertiary"
					size="compact"
					onClick={ () =>
						setBulk(
							field.options
								.map( ( option ) =>
									option.value
										? `${ option.label } | ${ option.value }`
										: option.label
								)
								.join( '\n' )
						)
					}
				>
					{ __( 'Bulk edit', 'fennec-forms' ) }
				</Button>
			</div>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Give options values', 'fennec-forms' ) }
				help={ __(
					'Visitors see the label; values feed conditional logic, calculations, and integrations.',
					'fennec-forms'
				) }
				checked={ showValues }
				onChange={ setShowValues }
			/>
			{ bulk !== null && (
				<Modal
					title={ __( 'Edit options in bulk', 'fennec-forms' ) }
					onClose={ () => setBulk( null ) }
					footer={
						<>
							<Button
								variant="tertiary"
								onClick={ () => setBulk( null ) }
							>
								{ __( 'Cancel', 'fennec-forms' ) }
							</Button>
							<Button
								variant="primary"
								onClick={ () => {
									const options = parseLines( bulk );
									onChange( options );
									if (
										options.some(
											( option ) => option.value
										)
									) {
										setShowValues( true );
									}
									setBulk( null );
								} }
							>
								{ __( 'Apply', 'fennec-forms' ) }
							</Button>
						</>
					}
				>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __(
							'One option per line. Add a value after a bar, e.g. "Premium | 49".',
							'fennec-forms'
						) }
						rows={ 10 }
						value={ bulk }
						onChange={ setBulk }
						className="fb-bulk"
					/>
				</Modal>
			) }
		</div>
	);
}
