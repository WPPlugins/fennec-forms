/**
 * Reorderable list that works with a pointer (drag and drop) and a keyboard
 * (Space/Enter to pick up, arrows to move, Space/Enter to drop, Escape to cancel),
 * announcing every step to screen readers.
 *
 * Original code for the Fennec admin UI kit: a small React component on the
 * browser's native drag-and-drop events. No third-party library is used.
 *
 * License: GPL-2.0-or-later, the same as the plugins that ship it.
 */
import { useEffect, useId, useRef, useState } from '@wordpress/element';
import { Icon, dragHandle } from '@wordpress/icons';

import { cx } from './basics';
import { t } from '../utils/strings';

/**
 * Move one element of an array to a final index (pure helper, exported for apps).
 *
 * @param {Array}  list
 * @param {number} from
 * @param {number} to
 */
export function moveItem( list, from, to ) {
	const next = list.slice();
	const [ item ] = next.splice( from, 1 );
	next.splice( Math.max( 0, Math.min( to, next.length ) ), 0, item );
	return next;
}

/**
 * @param {Object}   props
 * @param {Array}    props.items
 * @param {Function} props.getKey        item => stable key.
 * @param {Function} props.getLabel      item => human label (announcements).
 * @param {Function} props.renderItem    ( item, { index, handle, isGrabbed, isDragging } ) => element.
 * @param {Function} props.onMove        ( fromIndex, toIndex ) => void.
 * @param {string}   props.label         Accessible list label.
 * @param {string}   props.className
 * @param {string}   props.itemClassName
 */
export function SortableList( {
	items,
	getKey,
	getLabel,
	renderItem,
	onMove,
	label,
	className,
	itemClassName,
} ) {
	const instructionsId = useId();
	const listRef = useRef();
	const [ grabbed, setGrabbed ] = useState( null ); // { key, origin }
	const [ dragKey, setDragKey ] = useState( null );
	const [ drop, setDrop ] = useState( null ); // { index, edge: 'before'|'after' }
	const [ message, setMessage ] = useState( '' );
	const focusKey = useRef( null );

	useEffect( () => {
		if ( focusKey.current ) {
			const handle = listRef.current?.querySelector(
				`[data-sortable-key="${ window.CSS.escape( focusKey.current ) }"] .fui-sortable__handle`
			);
			handle?.focus();
			focusKey.current = null;
		}
	} );

	const total = items.length;
	const indexOf = ( key ) =>
		items.findIndex( ( item ) => getKey( item ) === key );

	function keyDown( event, item, index ) {
		const key = getKey( item );
		const name = getLabel( item );
		const isGrabbed = grabbed?.key === key;
		if ( event.key === ' ' || event.key === 'Enter' ) {
			event.preventDefault();
			if ( isGrabbed ) {
				setGrabbed( null );
				setMessage( t( 'sortDropped', name, index + 1, total ) );
			} else {
				setGrabbed( { key, origin: index } );
				setMessage( t( 'sortPicked', name, index + 1, total ) );
			}
			return;
		}
		if ( ! isGrabbed ) {
			return;
		}
		if ( event.key === 'ArrowUp' || event.key === 'ArrowDown' ) {
			event.preventDefault();
			const to = event.key === 'ArrowUp' ? index - 1 : index + 1;
			if ( to < 0 || to >= total ) {
				return;
			}
			focusKey.current = key;
			onMove( index, to );
			setMessage( t( 'sortMoved', name, to + 1, total ) );
		} else if ( event.key === 'Escape' ) {
			event.preventDefault();
			event.stopPropagation();
			if ( grabbed.origin !== index ) {
				focusKey.current = key;
				onMove( index, grabbed.origin );
			}
			setGrabbed( null );
			setMessage( t( 'sortCancelled', name, grabbed.origin + 1, total ) );
		}
	}

	function dragOver( event, index ) {
		if ( ! dragKey ) {
			return;
		}
		event.preventDefault();
		event.dataTransfer.dropEffect = 'move';
		const rect = event.currentTarget.getBoundingClientRect();
		const edge =
			event.clientY < rect.top + rect.height / 2 ? 'before' : 'after';
		if ( drop?.index !== index || drop?.edge !== edge ) {
			setDrop( { index, edge } );
		}
	}

	function dropOn( event ) {
		event.preventDefault();
		const from = indexOf( dragKey );
		if ( from > -1 && drop ) {
			let to = drop.edge === 'after' ? drop.index + 1 : drop.index;
			if ( from < to ) {
				to -= 1;
			}
			if ( to !== from ) {
				onMove( from, to );
				setMessage(
					t( 'sortDropped', getLabel( items[ from ] ), to + 1, total )
				);
			}
		}
		setDragKey( null );
		setDrop( null );
	}

	return (
		<>
			<ul
				ref={ listRef }
				className={ cx( 'fui-sortable', className ) }
				aria-label={ label }
				onDrop={ dropOn }
				onDragOver={ ( event ) => dragKey && event.preventDefault() }
			>
				{ items.map( ( item, index ) => {
					const key = getKey( item );
					const isGrabbed = grabbed?.key === key;
					const handle = (
						<button
							type="button"
							className={ cx(
								'fui-sortable__handle',
								isGrabbed && 'is-grabbed'
							) }
							aria-label={ t( 'dragHandle', getLabel( item ) ) }
							aria-describedby={ instructionsId }
							aria-pressed={ isGrabbed }
							onKeyDown={ ( event ) =>
								keyDown( event, item, index )
							}
							onBlur={ () => isGrabbed && setGrabbed( null ) }
						>
							<Icon icon={ dragHandle } size={ 20 } />
						</button>
					);
					return (
						<li
							key={ key }
							data-sortable-key={ key }
							className={ cx(
								'fui-sortable__item',
								itemClassName,
								isGrabbed && 'is-grabbed',
								dragKey === key && 'is-dragging',
								drop?.index === index &&
									`is-drop-${ drop.edge }`
							) }
							draggable
							onDragStart={ ( event ) => {
								setDragKey( key );
								event.dataTransfer.effectAllowed = 'move';
								event.dataTransfer.setData(
									'text/plain',
									String( key )
								);
							} }
							onDragOver={ ( event ) => dragOver( event, index ) }
							onDragEnd={ () => {
								setDragKey( null );
								setDrop( null );
							} }
						>
							{ renderItem( item, {
								index,
								handle,
								isGrabbed,
								isDragging: dragKey === key,
							} ) }
						</li>
					);
				} ) }
			</ul>
			<p id={ instructionsId } className="screen-reader-text">
				{ t( 'sortInstructions' ) }
			</p>
			<div className="screen-reader-text" aria-live="assertive">
				{ message }
			</div>
		</>
	);
}
