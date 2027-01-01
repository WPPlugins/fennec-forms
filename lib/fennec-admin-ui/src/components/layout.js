/**
 * Inspector (right-hand sidebar) and Modal.
 */
import { Button, Modal as CoreModal } from '@wordpress/components';
import { close } from '@wordpress/icons';

import { cx } from './basics';
import { t } from '../utils/strings';

/**
 * Sidebar that edits the selected thing. Put <Panel>s inside.
 * @param {Object}   root0
 * @param {string}   root0.title
 * @param {string}   root0.subtitle
 * @param {Element}  root0.icon
 * @param {Element}  root0.actions
 * @param {Function} root0.onClose
 * @param {Element}  root0.children
 * @param {Element}  root0.footer
 * @param {string}   root0.className
 * @param {string}   root0.label
 * @param {Array}    root0.tabs
 */
export function Inspector( {
	title,
	subtitle,
	icon,
	actions,
	onClose,
	children,
	footer,
	className,
	label,
	tabs,
} ) {
	return (
		<aside
			className={ cx( 'fui-inspector', className ) }
			aria-label={
				label || ( typeof title === 'string' ? title : undefined )
			}
		>
			<header className="fui-inspector__header">
				{ icon && (
					<span className="fui-inspector__icon">{ icon }</span>
				) }
				<div className="fui-inspector__heading">
					<h2 className="fui-inspector__title">{ title }</h2>
					{ subtitle && (
						<p className="fui-inspector__subtitle">{ subtitle }</p>
					) }
				</div>
				{ actions && (
					<div className="fui-inspector__actions">{ actions }</div>
				) }
				{ onClose && (
					<Button
						icon={ close }
						size="small"
						label={ t( 'close' ) }
						onClick={ onClose }
					/>
				) }
			</header>
			{ tabs && <div className="fui-inspector__tabs">{ tabs }</div> }
			<div className="fui-inspector__body">{ children }</div>
			{ footer && (
				<footer className="fui-inspector__footer">{ footer }</footer>
			) }
		</aside>
	);
}

/**
 * Fennec-styled modal on top of core's accessible Modal (focus trap, Escape, labelling).
 *
 * @param {Object}   props
 * @param {string}   props.title
 * @param {Function} props.onClose
 * @param {Element}  props.children
 * @param {Element}  props.footer
 * @param {string}   [props.size]    small | medium | large | fill.
 * @param {string}   props.className
 */
export function Modal( {
	title,
	onClose,
	children,
	footer,
	size = 'medium',
	className,
	...rest
} ) {
	return (
		<CoreModal
			title={ title }
			onRequestClose={ onClose }
			size={ size }
			className={ cx( 'fui', 'fui-modal', className ) }
			overlayClassName="fui-modal-overlay"
			{ ...rest }
		>
			<div className="fui-modal__body">{ children }</div>
			{ footer && <div className="fui-modal__footer">{ footer }</div> }
		</CoreModal>
	);
}
