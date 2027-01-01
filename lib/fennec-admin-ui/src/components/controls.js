/**
 * Form controls: ToggleRow, SegmentedControl.
 */
import { useId } from '@wordpress/element';
import { FormToggle } from '@wordpress/components';
import { Icon } from '@wordpress/icons';

import { cx } from './basics';

/**
 * A labelled on/off switch with help text — the unit of most settings screens.
 * @param {Object}   root0
 * @param {string}   root0.label
 * @param {string}   root0.help
 * @param {boolean}  root0.checked
 * @param {Function} root0.onChange
 * @param {boolean}  root0.disabled
 * @param {Element}  root0.badge
 * @param {string}   root0.className
 * @param {Element}  root0.children
 */
export function ToggleRow( {
	label,
	help,
	checked,
	onChange,
	disabled,
	badge,
	className,
	children,
} ) {
	const id = useId();
	return (
		<div
			className={ cx(
				'fui-toggle-row',
				checked && 'is-checked',
				disabled && 'is-disabled',
				className
			) }
		>
			<div className="fui-toggle-row__text">
				<label className="fui-toggle-row__label" htmlFor={ id }>
					{ label }
					{ badge }
				</label>
				{ help && (
					<p className="fui-toggle-row__help" id={ `${ id }-help` }>
						{ help }
					</p>
				) }
			</div>
			<FormToggle
				id={ id }
				checked={ !! checked }
				disabled={ disabled }
				aria-describedby={ help ? `${ id }-help` : undefined }
				onChange={ ( event ) => onChange( event.target.checked ) }
			/>
			{ checked && children && (
				<div className="fui-toggle-row__content">{ children }</div>
			) }
		</div>
	);
}

/**
 * One-of-few choice (radio group styled as a segmented control).
 *
 * @param {Object}   props
 * @param {string}   props.label     Accessible group label.
 * @param {string}   props.value     Selected value.
 * @param {Array}    props.options   [{ value, label, icon? }]
 * @param {Function} props.onChange
 * @param {string}   props.className
 * @param {boolean}  props.hideLabel
 * @param {number}   props.size
 */
export function SegmentedControl( {
	label,
	value,
	options,
	onChange,
	className,
	hideLabel,
	size,
} ) {
	const name = useId();
	return (
		<fieldset
			className={ cx(
				'fui-segmented',
				size && `fui-segmented--${ size }`,
				className
			) }
		>
			<legend
				className={
					hideLabel ? 'screen-reader-text' : 'fui-segmented__legend'
				}
			>
				{ label }
			</legend>
			<div className="fui-segmented__options">
				{ options.map( ( option ) => (
					<label
						key={ option.value }
						htmlFor={ `${ name }-${ option.value }` }
						className={ cx(
							'fui-segmented__option',
							option.value === value && 'is-selected'
						) }
						title={ option.title }
					>
						<input
							id={ `${ name }-${ option.value }` }
							type="radio"
							name={ name }
							value={ option.value }
							checked={ option.value === value }
							onChange={ () => onChange( option.value ) }
						/>
						{ option.icon && (
							<Icon icon={ option.icon } size={ 20 } />
						) }
						<span
							className={
								option.icon && option.iconOnly
									? 'screen-reader-text'
									: undefined
							}
						>
							{ option.label }
						</span>
					</label>
				) ) }
			</div>
		</fieldset>
	);
}
