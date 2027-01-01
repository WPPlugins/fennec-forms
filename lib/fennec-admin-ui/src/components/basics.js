/**
 * Small building blocks: Badge, Kbd, Card, Panel, EmptyState, Toolbar, FieldRow.
 */
import { useState, useId } from '@wordpress/element';
import { Icon, chevronDown } from '@wordpress/icons';

import { shortcutKeys } from '../utils/shortcuts';

const cx = ( ...names ) => names.filter( Boolean ).join( ' ' );
export { cx };

/**
 * @param {Object}                                                     props
 * @param {'neutral'|'gold'|'success'|'warning'|'danger'|'pro'|'info'} [props.tone]
 * @param {Element}                                                    props.children
 * @param {string}                                                     props.className
 */
export function Badge( { tone = 'neutral', children, className, ...rest } ) {
	return (
		<span
			className={ cx( 'fui-badge', `fui-badge--${ tone }`, className ) }
			{ ...rest }
		>
			{ children }
		</span>
	);
}

/**
 * Keyboard shortcut hint, e.g. <Kbd shortcut="mod+s" /> → ⌘S on macOS, Ctrl+S elsewhere.
 * @param {Object} root0
 * @param {string} root0.shortcut
 * @param {string} root0.className
 */
export function Kbd( { shortcut, className } ) {
	return (
		<span className={ cx( 'fui-kbd', className ) }>
			{ shortcutKeys( shortcut ).map( ( key ) => (
				<kbd key={ key }>{ key }</kbd>
			) ) }
		</span>
	);
}

export function Card( {
	title,
	description,
	actions,
	children,
	className,
	tone,
	as: Tag = 'section',
	...rest
} ) {
	const headingId = useId();
	return (
		<Tag
			className={ cx(
				'fui-card',
				tone && `fui-card--${ tone }`,
				className
			) }
			aria-labelledby={ title ? headingId : undefined }
			{ ...rest }
		>
			{ ( title || actions ) && (
				<header className="fui-card__header">
					<div className="fui-card__heading">
						{ title && (
							<h2 className="fui-card__title" id={ headingId }>
								{ title }
							</h2>
						) }
						{ description && (
							<p className="fui-card__description">
								{ description }
							</p>
						) }
					</div>
					{ actions && (
						<div className="fui-card__actions">{ actions }</div>
					) }
				</header>
			) }
			<div className="fui-card__body">{ children }</div>
		</Tag>
	);
}

/**
 * Collapsible section (inspector panels, settings groups).
 * @param {Object}  root0
 * @param {string}  root0.title
 * @param {Element} root0.badge
 * @param {boolean} root0.initialOpen
 * @param {Element} root0.children
 * @param {string}  root0.className
 * @param {Element} root0.actions
 */
export function Panel( {
	title,
	badge,
	initialOpen = true,
	children,
	className,
	actions,
} ) {
	const [ open, setOpen ] = useState( initialOpen );
	const bodyId = useId();
	return (
		<div className={ cx( 'fui-panel', open && 'is-open', className ) }>
			<div className="fui-panel__header">
				<button
					type="button"
					className="fui-panel__toggle"
					aria-expanded={ open }
					aria-controls={ bodyId }
					onClick={ () => setOpen( ! open ) }
				>
					<span className="fui-panel__title">{ title }</span>
					{ badge }
					<Icon
						icon={ chevronDown }
						size={ 20 }
						className="fui-panel__chevron"
					/>
				</button>
				{ actions && (
					<div className="fui-panel__actions">{ actions }</div>
				) }
			</div>
			<div className="fui-panel__body" id={ bodyId } hidden={ ! open }>
				{ children }
			</div>
		</div>
	);
}

export function EmptyState( {
	icon,
	title,
	children,
	actions,
	className,
	compact,
} ) {
	return (
		<div
			className={ cx(
				'fui-empty',
				compact && 'fui-empty--compact',
				className
			) }
		>
			{ icon && <div className="fui-empty__icon">{ icon }</div> }
			{ title && <p className="fui-empty__title">{ title }</p> }
			{ children && <div className="fui-empty__body">{ children }</div> }
			{ actions && <div className="fui-empty__actions">{ actions }</div> }
		</div>
	);
}

export function Toolbar( { label, children, className, ...rest } ) {
	return (
		<div
			role="toolbar"
			aria-label={ label }
			className={ cx( 'fui-toolbar', className ) }
			{ ...rest }
		>
			{ children }
		</div>
	);
}

export function ToolbarSeparator() {
	return <span className="fui-toolbar__separator" aria-hidden="true" />;
}

/**
 * Label + control + help, laid out consistently. Pass `htmlFor` when the child is a single control.
 * @param {Object}  root0
 * @param {string}  root0.label
 * @param {string}  root0.htmlFor
 * @param {string}  root0.help
 * @param {Element} root0.children
 * @param {Element} root0.actions
 * @param {string}  root0.className
 * @param {boolean} root0.inline
 */
export function FieldRow( {
	label,
	htmlFor,
	help,
	children,
	actions,
	className,
	inline,
} ) {
	return (
		<div
			className={ cx(
				'fui-field',
				inline && 'fui-field--inline',
				className
			) }
		>
			{ ( label || actions ) && (
				<div className="fui-field__head">
					{ label &&
						( htmlFor ? (
							<label
								className="fui-field__label"
								htmlFor={ htmlFor }
							>
								{ label }
							</label>
						) : (
							<span className="fui-field__label">{ label }</span>
						) ) }
					{ actions && (
						<span className="fui-field__actions">{ actions }</span>
					) }
				</div>
			) }
			<div className="fui-field__control">{ children }</div>
			{ help && <p className="fui-field__help">{ help }</p> }
		</div>
	);
}
