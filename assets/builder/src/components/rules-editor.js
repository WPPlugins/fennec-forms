/**
 * Conditional rules editor (show/hide + all/any + rules), shared by field logic
 * and by add-ons through the public API.
 * Same rule semantics as Conditions.php / front.js.
 */
import { Button, SelectControl, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { plus, closeSmall } from '@wordpress/icons';
import { Notice, ToggleRow } from '@fennec/admin-ui';

import { useBuilder } from '../store';

/**
 * @param {Object}      props
 * @param {Object|null} props.value         { action, match, rules: [{ field, operator, value }] } or null.
 * @param {Function}    props.onChange      ( value|null ) => void.
 * @param {Array}       props.candidates    Fields rules may use: [{ key, label, options: string[] }].
 * @param {boolean}     [props.allowAction] Offer show/hide (false: always "show"/"send").
 * @param {string}      [props.toggleLabel]
 * @param {string}      [props.toggleHelp]
 * @param {string}      [props.subject]     Sentence subject, e.g. "this field".
 * @param {boolean}     [props.optional]    Render without the on/off toggle (always on).
 */
export default function RulesEditor( {
	value,
	onChange,
	candidates,
	allowAction = true,
	toggleLabel,
	toggleHelp,
	subject,
	optional = true,
} ) {
	const { data } = useBuilder();
	const operators = Object.entries( data.operators ).map(
		( [ op, label ] ) => ( { value: op, label } )
	);
	const valueless = data.valueless || [];
	const enabled = !! value;

	const blankRule = () => ( {
		field: candidates[ 0 ]?.key || '',
		operator: 'is',
		value: '',
	} );
	const update = ( patch ) =>
		onChange( {
			action: 'show',
			match: 'all',
			rules: [],
			...( value || {} ),
			...patch,
		} );
	const updateRule = ( index, patch ) =>
		update( {
			rules: value.rules.map( ( rule, i ) =>
				i === index ? { ...rule, ...patch } : rule
			),
		} );

	const editor = enabled && (
		<div className="fb-rules">
			<div className="fb-rules__sentence">
				{ allowAction ? (
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Show or hide', 'fennec-forms' ) }
						hideLabelFromVision
						value={ value.action }
						options={ [
							{
								value: 'show',
								label: __( 'Show', 'fennec-forms' ),
							},
							{
								value: 'hide',
								label: __( 'Hide', 'fennec-forms' ),
							},
						] }
						onChange={ ( action ) => update( { action } ) }
					/>
				) : null }
				<span>
					{ subject || __( 'this field when', 'fennec-forms' ) }
				</span>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'All or any', 'fennec-forms' ) }
					hideLabelFromVision
					value={ value.match }
					options={ [
						{ value: 'all', label: __( 'all', 'fennec-forms' ) },
						{ value: 'any', label: __( 'any', 'fennec-forms' ) },
					] }
					onChange={ ( match ) => update( { match } ) }
				/>
				<span>{ __( 'of these match:', 'fennec-forms' ) }</span>
			</div>
			<ol className="fb-rules__list">
				{ value.rules.map( ( rule, index ) => {
					const candidate = candidates.find(
						( item ) => item.key === rule.field
					);
					const fieldOptions = candidates.map( ( item ) => ( {
						value: item.key,
						label: item.label,
					} ) );
					if ( rule.field && ! candidate ) {
						fieldOptions.push( {
							value: rule.field,
							label: `${ rule.field } ⚠`,
						} );
					}
					const choices = candidate?.options?.length
						? candidate.options
						: null;
					return (
						<li className="fb-rule" key={ index }>
							<SelectControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'Field', 'fennec-forms' ) }
								hideLabelFromVision
								value={ rule.field }
								options={ [
									{
										value: '',
										label: __(
											'— Field —',
											'fennec-forms'
										),
									},
									...fieldOptions,
								] }
								onChange={ ( field ) =>
									updateRule( index, { field, value: '' } )
								}
							/>
							<SelectControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __( 'Comparison', 'fennec-forms' ) }
								hideLabelFromVision
								value={ rule.operator }
								options={ operators }
								onChange={ ( operator ) =>
									updateRule( index, { operator } )
								}
							/>
							{ ! valueless.includes( rule.operator ) &&
								( choices ? (
									<SelectControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __( 'Value', 'fennec-forms' ) }
										hideLabelFromVision
										value={ rule.value }
										options={ [
											{
												value: '',
												label: __(
													'— Choose —',
													'fennec-forms'
												),
											},
											...choices.map( ( choice ) => ( {
												value: choice,
												label: choice,
											} ) ),
											...( rule.value &&
											! choices.includes( rule.value )
												? [
														{
															value: rule.value,
															label: `${ rule.value } ⚠`,
														},
													]
												: [] ),
										] }
										onChange={ ( next ) =>
											updateRule( index, { value: next } )
										}
									/>
								) : (
									<TextControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __( 'Value', 'fennec-forms' ) }
										hideLabelFromVision
										placeholder={ __(
											'Value',
											'fennec-forms'
										) }
										value={ rule.value || '' }
										onChange={ ( next ) =>
											updateRule( index, { value: next } )
										}
									/>
								) ) }
							<Button
								className="fb-rule__remove"
								icon={ closeSmall }
								size="small"
								label={ __( 'Remove rule', 'fennec-forms' ) }
								onClick={ () => {
									const rules = value.rules.filter(
										( _, i ) => i !== index
									);
									onChange(
										rules.length || ! optional
											? { ...value, rules }
											: null
									);
								} }
							/>
						</li>
					);
				} ) }
			</ol>
			<Button
				variant="secondary"
				size="compact"
				icon={ plus }
				onClick={ () =>
					update( { rules: [ ...value.rules, blankRule() ] } )
				}
				disabled={ ! candidates.length }
			>
				{ __( 'Add rule', 'fennec-forms' ) }
			</Button>
		</div>
	);

	if ( ! optional ) {
		return value ? editor : null;
	}

	return (
		<div className="fb-logic">
			<ToggleRow
				label={
					toggleLabel || __( 'Conditional logic', 'fennec-forms' )
				}
				help={ toggleHelp }
				checked={ enabled }
				disabled={ ! enabled && ! candidates.length }
				onChange={ ( on ) =>
					onChange(
						on
							? {
									action: 'show',
									match: 'all',
									rules: [ blankRule() ],
								}
							: null
					)
				}
			/>
			{ ! candidates.length && ! enabled && (
				<Notice tone="info">
					<p>
						{ __(
							'Rules can use fields above this one. Add or move a question above it first.',
							'fennec-forms'
						) }
					</p>
				</Notice>
			) }
			{ editor }
		</div>
	);
}
