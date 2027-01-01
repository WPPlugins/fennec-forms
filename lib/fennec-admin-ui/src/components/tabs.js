/**
 * Accessible tabs (WAI-ARIA tabs pattern): roving tabindex, arrow keys, Home/End.
 *
 * Controlled: pass `selected` + `onSelect`. Render panels with <TabPanel>, using
 * the same `id` prefix, or render your own content keyed on `selected`.
 */
import { useRef } from '@wordpress/element';
import { Icon } from '@wordpress/icons';

import { cx } from './basics';

/**
 * @param {Object}   props
 * @param {Array}    props.tabs          [{ name, title, icon?, badge?, disabled? }]
 * @param {string}   props.selected      Selected tab name.
 * @param {Function} props.onSelect      Called with the tab name.
 * @param {string}   props.label         Accessible name of the tab list.
 * @param {string}   props.id            Prefix for tab/panel ids.
 * @param {string}   [props.orientation] horizontal | vertical.
 * @param {string}   [props.variant]     underline | segmented | pills | nav.
 * @param {string}   props.className
 * @param {number}   props.size
 */
export function Tabs( {
	tabs,
	selected,
	onSelect,
	label,
	id,
	orientation = 'horizontal',
	variant = 'underline',
	className,
	size,
} ) {
	const listRef = useRef();
	const enabled = tabs.filter( ( tab ) => ! tab.disabled );

	function focusTab( name ) {
		const button = listRef.current?.querySelector(
			`[data-tab="${ name }"]`
		);
		button?.focus();
	}

	function onKeyDown( event ) {
		const index = enabled.findIndex( ( tab ) => tab.name === selected );
		const prevKey = orientation === 'vertical' ? 'ArrowUp' : 'ArrowLeft';
		const nextKey = orientation === 'vertical' ? 'ArrowDown' : 'ArrowRight';
		let next = null;
		if ( event.key === nextKey ) {
			next = enabled[ ( index + 1 ) % enabled.length ];
		} else if ( event.key === prevKey ) {
			next = enabled[ ( index - 1 + enabled.length ) % enabled.length ];
		} else if ( event.key === 'Home' ) {
			next = enabled[ 0 ];
		} else if ( event.key === 'End' ) {
			next = enabled[ enabled.length - 1 ];
		}
		if ( next ) {
			event.preventDefault();
			onSelect( next.name );
			focusTab( next.name );
		}
	}

	return (
		// Roving tabindex: the selected tab is focusable; arrow keys move between tabs (WAI-ARIA tabs pattern).
		// eslint-disable-next-line jsx-a11y/interactive-supports-focus
		<div
			ref={ listRef }
			role="tablist"
			aria-label={ label }
			aria-orientation={ orientation }
			className={ cx(
				'fui-tabs',
				`fui-tabs--${ variant }`,
				`fui-tabs--${ orientation }`,
				size && `fui-tabs--${ size }`,
				className
			) }
			onKeyDown={ onKeyDown }
		>
			{ tabs.map( ( tab ) => {
				const isSelected = tab.name === selected;
				return (
					<button
						key={ tab.name }
						type="button"
						role="tab"
						id={ `${ id }-tab-${ tab.name }` }
						aria-controls={ `${ id }-panel-${ tab.name }` }
						aria-selected={ isSelected }
						tabIndex={ isSelected ? 0 : -1 }
						disabled={ tab.disabled }
						data-tab={ tab.name }
						className={ cx(
							'fui-tab',
							isSelected && 'is-selected'
						) }
						onClick={ () => onSelect( tab.name ) }
					>
						{ tab.icon && (
							<Icon
								icon={ tab.icon }
								size={ 20 }
								className="fui-tab__icon"
							/>
						) }
						<span className="fui-tab__title">{ tab.title }</span>
						{ tab.badge }
					</button>
				);
			} ) }
		</div>
	);
}

export function TabPanel( {
	id,
	name,
	selected,
	children,
	className,
	keepMounted = false,
} ) {
	const isSelected = name === selected;
	if ( ! isSelected && ! keepMounted ) {
		return null;
	}
	return (
		<div
			role="tabpanel"
			id={ `${ id }-panel-${ name }` }
			aria-labelledby={ `${ id }-tab-${ name }` }
			hidden={ ! isSelected }
			tabIndex={ 0 }
			className={ cx( 'fui-tabpanel', className ) }
		>
			{ children }
		</div>
	);
}
