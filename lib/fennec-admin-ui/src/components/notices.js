/**
 * Inline notices and toasts.
 */
import {
	createContext,
	useCallback,
	useContext,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { Button } from '@wordpress/components';
import { Icon, check, caution, info, close } from '@wordpress/icons';

import { cx } from './basics';
import { t } from '../utils/strings';

const TONE_ICONS = { success: check, warning: caution, error: caution, info };

/**
 * Inline message. Tones: info | success | warning | error | pro.
 * @param {Object}   root0
 * @param {string}   root0.tone
 * @param {string}   root0.title
 * @param {Element}  root0.children
 * @param {Element}  root0.actions
 * @param {Function} root0.onDismiss
 * @param {string}   root0.className
 * @param {Element}  root0.icon
 */
export function Notice( {
	tone = 'info',
	title,
	children,
	actions,
	onDismiss,
	className,
	icon,
} ) {
	const shown = icon === undefined ? TONE_ICONS[ tone ] || info : icon;
	return (
		<div
			className={ cx( 'fui-notice', `fui-notice--${ tone }`, className ) }
			role={ tone === 'error' ? 'alert' : undefined }
		>
			{ shown && (
				<Icon icon={ shown } size={ 20 } className="fui-notice__icon" />
			) }
			<div className="fui-notice__content">
				{ title && <p className="fui-notice__title">{ title }</p> }
				{ children && (
					<div className="fui-notice__body">{ children }</div>
				) }
				{ actions && (
					<div className="fui-notice__actions">{ actions }</div>
				) }
			</div>
			{ onDismiss && (
				<Button
					className="fui-notice__dismiss"
					icon={ close }
					size="small"
					label={ t( 'dismiss' ) }
					onClick={ onDismiss }
				/>
			) }
		</div>
	);
}

const ToastContext = createContext( { show: () => {}, dismiss: () => {} } );

/**
 * Wrap an app once; call useToasts().show( message, { tone, action: { label, onClick }, timeout } ).
 * @param {Object}  root0
 * @param {Element} root0.children
 */
export function ToastProvider( { children } ) {
	const [ toasts, setToasts ] = useState( [] );
	const counter = useRef( 0 );

	const dismiss = useCallback(
		( id ) =>
			setToasts( ( list ) =>
				list.filter( ( toast ) => toast.id !== id )
			),
		[]
	);
	const show = useCallback( ( message, options = {} ) => {
		counter.current += 1;
		const id = options.id || `toast-${ counter.current }`;
		setToasts( ( list ) =>
			[
				...list.filter( ( toast ) => toast.id !== id ),
				{ id, message, tone: 'success', timeout: 4500, ...options },
			].slice( -4 )
		);
		return id;
	}, [] );
	const value = useMemo( () => ( { show, dismiss } ), [ show, dismiss ] );

	return (
		<ToastContext.Provider value={ value }>
			{ children }
			<div
				className="fui-toasts"
				aria-live="polite"
				aria-relevant="additions"
			>
				{ toasts.map( ( toast ) => (
					<Toast
						key={ toast.id }
						toast={ toast }
						onDismiss={ () => dismiss( toast.id ) }
					/>
				) ) }
			</div>
		</ToastContext.Provider>
	);
}

function Toast( { toast, onDismiss } ) {
	useEffect( () => {
		if ( ! toast.timeout ) {
			return undefined;
		}
		const timer = setTimeout( onDismiss, toast.timeout );
		return () => clearTimeout( timer );
	}, [ toast, onDismiss ] );
	return (
		<div
			className={ cx( 'fui-toast', `fui-toast--${ toast.tone }` ) }
			role={ toast.tone === 'error' ? 'alert' : 'status' }
		>
			<Icon
				icon={ TONE_ICONS[ toast.tone ] || info }
				size={ 20 }
				className="fui-toast__icon"
			/>
			<span className="fui-toast__message">{ toast.message }</span>
			{ toast.action && (
				<button
					type="button"
					className="fui-toast__action"
					onClick={ () => {
						toast.action.onClick();
						onDismiss();
					} }
				>
					{ toast.action.label }
				</button>
			) }
			<button
				type="button"
				className="fui-toast__close"
				aria-label={ t( 'dismiss' ) }
				onClick={ onDismiss }
			>
				<Icon icon={ close } size={ 18 } />
			</button>
		</div>
	);
}

export function useToasts() {
	return useContext( ToastContext );
}
