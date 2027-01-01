/**
 * Canvas: the form as visitors will see it, with selection, drag and drop,
 * inline label editing, and a floating toolbar on the selected field.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	arrowDown,
	arrowUp,
	copy,
	trash,
	Icon,
	dragHandle,
	unseen,
	funnel,
	pageBreak,
	plus,
} from '@wordpress/icons';
import {
	Badge,
	EmptyState,
	Toolbar,
	cx,
	isTypingTarget,
} from '@fennec/admin-ui';

import { useBuilder } from '../store';
import { isSavable } from '../model';
import FieldPreview from './field-preview';
import { TypeIcon } from '../icons';

export const FIELD_TYPE_MIME = 'application/x-fennec-field-type';

/**
 * Always-visible summary of a field's conditional logic, e.g. "Shown when Plan is “Premium”".
 *
 * @param {Object} props
 * @param {Object} props.conditions Field conditions ({ action, match, rules }).
 */
function LogicNote( { conditions } ) {
	const { state, data, keys } = useBuilder();
	const rules = conditions?.rules || [];
	if ( ! rules.length ) {
		return null;
	}
	const labels = {};
	state.doc.fields.forEach( ( item ) => {
		labels[ keys[ item.uid ] || item.key ] = item.label;
	} );
	const [ first ] = rules;
	const operator = data.operators?.[ first.operator ] || first.operator;
	const clause = ( data.valueless || [] ).includes( first.operator )
		? `${ labels[ first.field ] || first.field } ${ operator }`
		: `${ labels[ first.field ] || first.field } ${ operator } “${
				first.value
			}”`;
	const summary =
		conditions.action === 'hide'
			? sprintf(
					/* translators: %s: first rule, e.g. Plan is "Premium" */
					__( 'Hidden when %s', 'fennec-forms' ),
					clause
				)
			: sprintf(
					/* translators: %s: first rule, e.g. Plan is "Premium" */
					__( 'Shown when %s', 'fennec-forms' ),
					clause
				);
	const more = rules.length - 1;
	return (
		<span className="fb-field__logic-note">
			<Icon icon={ funnel } size={ 14 } />
			<span>
				{ summary }
				{ more > 0 &&
					` ${
						conditions.match === 'any'
							? sprintf(
									/* translators: %d: number of other rules */ _n(
										'or %d more rule',
										'or %d more rules',
										more,
										'fennec-forms'
									),
									more
								)
							: sprintf(
									/* translators: %d: number of other rules */ _n(
										'and %d more rule',
										'and %d more rules',
										more,
										'fennec-forms'
									),
									more
								)
					}` }
			</span>
		</span>
	);
}

function InlineLabel( { field, onChange, onDone } ) {
	const ref = useRef();
	useEffect( () => {
		ref.current?.focus();
		ref.current?.select();
	}, [] );
	return (
		<input
			ref={ ref }
			className="fb-inline-label"
			value={ field.label }
			aria-label={ __( 'Field label', 'fennec-forms' ) }
			onChange={ ( event ) => onChange( event.target.value ) }
			onBlur={ onDone }
			onKeyDown={ ( event ) => {
				if ( event.key === 'Enter' || event.key === 'Escape' ) {
					event.preventDefault();
					event.stopPropagation();
					onDone( true );
				}
			} }
			onClick={ ( event ) => event.stopPropagation() }
		/>
	);
}

function FieldToolbar( { index, total, actions, uid } ) {
	return (
		<Toolbar
			label={ __( 'Field tools', 'fennec-forms' ) }
			className="fb-field__toolbar"
			onClick={ ( event ) => event.stopPropagation() }
		>
			<span className="fb-field__grip" aria-hidden="true">
				<Icon icon={ dragHandle } size={ 20 } />
			</span>
			<Button
				icon={ arrowUp }
				label={ __( 'Move up', 'fennec-forms' ) }
				shortcut="⌥↑"
				disabled={ index === 0 }
				onClick={ () => actions.moveField( index, index - 1 ) }
			/>
			<Button
				icon={ arrowDown }
				label={ __( 'Move down', 'fennec-forms' ) }
				shortcut="⌥↓"
				disabled={ index === total - 1 }
				onClick={ () => actions.moveField( index, index + 1 ) }
			/>
			<Button
				icon={ copy }
				label={ __( 'Duplicate', 'fennec-forms' ) }
				onClick={ () => actions.duplicateField( uid ) }
			/>
			<Button
				icon={ trash }
				label={ __( 'Delete', 'fennec-forms' ) }
				isDestructive
				onClick={ () => actions.removeField( uid ) }
			/>
		</Toolbar>
	);
}

function problem( field, types ) {
	if ( isSavable( field, types ) ) {
		return null;
	}
	return field.label.trim()
		? __( 'Add at least one option', 'fennec-forms' )
		: __( 'Needs a label', 'fennec-forms' );
}

function FieldCard( {
	field,
	index,
	total,
	stepNumber,
	dragging,
	onDragStart,
	onDragEnd,
} ) {
	const { state, data, types, actions } = useBuilder();
	const meta = types[ field.type ] || { label: field.type, input: true };
	const selected = state.selected === field.uid;
	const [ editing, setEditing ] = useState( false );
	const ref = useRef();
	const issue = problem( field, types );

	useEffect( () => {
		if (
			selected &&
			ref.current &&
			! ref.current.contains( ref.current.ownerDocument.activeElement )
		) {
			ref.current.scrollIntoView( {
				block: 'nearest',
				behavior: 'smooth',
			} );
		}
	}, [ selected ] );

	const stopEditing = ( refocus ) => {
		setEditing( false );
		if ( refocus ) {
			ref.current?.focus();
		}
	};

	function onKeyDown( event ) {
		if ( event.target !== ref.current || isTypingTarget( event.target ) ) {
			return;
		}
		if ( event.key === 'Enter' ) {
			event.preventDefault();
			actions.select( field.uid );
			setEditing( true );
		} else if (
			( event.key === 'ArrowUp' || event.key === 'ArrowDown' ) &&
			event.altKey
		) {
			event.preventDefault();
			actions.moveField(
				index,
				event.key === 'ArrowUp' ? index - 1 : index + 1
			);
		} else if ( event.key === 'ArrowUp' || event.key === 'ArrowDown' ) {
			event.preventDefault();
			const sibling =
				event.key === 'ArrowUp'
					? ref.current.previousElementSibling
					: ref.current.nextElementSibling;
			if ( sibling?.dataset?.uid ) {
				actions.select( sibling.dataset.uid );
				sibling.focus();
			}
		}
	}

	const common = {
		ref,
		'data-uid': field.uid,
		role: 'option',
		'aria-selected': selected,
		tabIndex: 0,
		draggable: ! editing,
		onDragStart: ( event ) => onDragStart( event, field ),
		onDragEnd,
		onKeyDown,
		onClick: ( event ) => {
			event.stopPropagation();
			if (
				selected &&
				event.target.closest(
					'.fb-label-target, .fennec-form__section-title'
				)
			) {
				setEditing( true );
				return;
			}
			actions.select( field.uid );
		},
		onDoubleClick: ( event ) => {
			event.stopPropagation();
			actions.select( field.uid );
			setEditing( true );
		},
		onFocus: ( event ) =>
			event.target === ref.current && actions.select( field.uid ),
	};

	const label = editing ? (
		<InlineLabel
			field={ field }
			onChange={ ( value ) =>
				actions.updateField( field.uid, { label: value }, 'label' )
			}
			onDone={ stopEditing }
		/>
	) : (
		<span className="fb-label-target">
			{ field.label || (
				<em className="fb-muted">
					{ __( 'Untitled', 'fennec-forms' ) }
				</em>
			) }
		</span>
	);

	const chrome = (
		<>
			{ selected && ! editing && (
				<FieldToolbar
					index={ index }
					total={ total }
					actions={ actions }
					uid={ field.uid }
				/>
			) }
			<span className="fb-field__chip" aria-hidden="true">
				<TypeIcon type={ field.type } meta={ meta } size={ 16 } />
				{ meta.label }
				{ field.conditions && (
					<Icon
						icon={ funnel }
						size={ 14 }
						className="fb-field__logic"
					/>
				) }
			</span>
			{ issue && (
				<span className="fb-field__issue" role="status">
					{ issue }
				</span>
			) }
		</>
	);

	if ( field.type === 'page_break' ) {
		return (
			<div
				{ ...common }
				aria-label={ sprintf(
					/* translators: 1: step number, 2: step title */ __(
						'Step %1$d: %2$s',
						'fennec-forms'
					),
					stepNumber,
					field.label
				) }
				className={ cx(
					'fb-field',
					'fb-step-break',
					selected && 'is-selected',
					dragging && 'is-dragging'
				) }
			>
				{ chrome }
				<span className="fb-step-break__line" aria-hidden="true" />
				<span className="fb-step-break__label">
					<Icon icon={ pageBreak } size={ 18 } />
					<span className="fb-step-break__number">
						{ sprintf(
							/* translators: %d: step number */ __(
								'Step %d',
								'fennec-forms'
							),
							stepNumber
						) }
					</span>
					<span className="fb-step-break__title">{ label }</span>
				</span>
				<span className="fb-step-break__line" aria-hidden="true" />
			</div>
		);
	}

	if ( field.type === 'hidden' ) {
		return (
			<div
				{ ...common }
				aria-label={ sprintf(
					/* translators: %s: field label */ __(
						'Hidden field: %s',
						'fennec-forms'
					),
					field.label
				) }
				className={ cx(
					'fennec-form__field',
					'fb-field',
					'fb-hidden-field',
					selected && 'is-selected',
					dragging && 'is-dragging'
				) }
			>
				{ chrome }
				<Icon icon={ unseen } size={ 18 } />
				<span className="fb-hidden-field__label">{ label }</span>
				<code className="fb-hidden-field__value">
					{ field.placeholder || __( '(empty)', 'fennec-forms' ) }
				</code>
			</div>
		);
	}

	const isLayout = meta.input === false;
	const width = meta.widths === false ? 'full' : field.width || 'full';
	const labelEl = isLayout ? null : (
		<span className="fennec-form__label">
			{ label }
			{ field.required && meta.requirable !== false && (
				<span className="fennec-form__required" aria-hidden="true">
					{ ' *' }
				</span>
			) }
		</span>
	);

	return (
		<div
			{ ...common }
			aria-label={ sprintf(
				/* translators: 1: field label, 2: field type */ __(
					'%1$s (%2$s)',
					'fennec-forms'
				),
				field.label || __( 'Untitled', 'fennec-forms' ),
				meta.label
			) }
			className={ cx(
				'fennec-form__field',
				`fennec-form__field--${ field.type }`,
				`fennec-form__field--w-${ width }`,
				'fb-field',
				selected && 'is-selected',
				dragging && 'is-dragging',
				issue && 'has-issue'
			) }
		>
			{ chrome }
			{ labelEl }
			{ field.type === 'section' && editing ? (
				label
			) : (
				<FieldPreview field={ field } meta={ meta } data={ data } />
			) }
			{ field.description && (
				<p className="fennec-form__desc">{ field.description }</p>
			) }
			{ field.conditions && (
				<LogicNote conditions={ field.conditions } />
			) }
		</div>
	);
}

export default function Canvas() {
	const { state, data, types, actions } = useBuilder();
	const { fields, settings } = state.doc;
	const gridRef = useRef();
	const dragUid = useRef( null );
	const [ draggingUid, setDraggingUid ] = useState( null );
	const [ drop, setDrop ] = useState( null );

	const breaks = fields.filter(
		( field ) => field.type === 'page_break'
	).length;
	let stepCounter = 1;

	function isOurDrag( event ) {
		return (
			dragUid.current ||
			Array.from( event.dataTransfer?.types || [] ).includes(
				FIELD_TYPE_MIME
			)
		);
	}

	function dropTarget( x, y ) {
		const grid = gridRef.current;
		const cards = Array.from(
			grid.querySelectorAll( ':scope > [data-uid]' )
		);
		const gridRect = grid.getBoundingClientRect();
		for ( let index = 0; index < cards.length; index++ ) {
			const rect = cards[ index ].getBoundingClientRect();
			if (
				y < rect.top ||
				( y <= rect.bottom && x < rect.left + rect.width / 2 )
			) {
				const sameRow = y >= rect.top && y <= rect.bottom;
				return sameRow && rect.width < gridRect.width * 0.9
					? {
							index,
							vertical: true,
							top: rect.top - gridRect.top,
							left: rect.left - gridRect.left - 7,
							height: rect.height,
						}
					: {
							index,
							top: rect.top - gridRect.top - 8,
							left: rect.left - gridRect.left,
							width: rect.width,
						};
			}
		}
		const last = cards[ cards.length - 1 ]?.getBoundingClientRect();
		return last
			? {
					index: cards.length,
					top: last.bottom - gridRect.top + 7,
					left: 0,
					width: gridRect.width,
				}
			: { index: 0, top: 0, left: 0, width: gridRect.width };
	}

	function onDragOver( event ) {
		if ( ! isOurDrag( event ) ) {
			return;
		}
		event.preventDefault();
		event.dataTransfer.dropEffect = dragUid.current ? 'move' : 'copy';
		const target = dropTarget( event.clientX, event.clientY );
		if (
			! drop ||
			drop.index !== target.index ||
			drop.top !== target.top ||
			drop.left !== target.left
		) {
			setDrop( target );
		}
	}

	function onDrop( event ) {
		if ( ! isOurDrag( event ) ) {
			return;
		}
		event.preventDefault();
		const target = drop || dropTarget( event.clientX, event.clientY );
		const type = event.dataTransfer.getData( FIELD_TYPE_MIME );
		if ( type ) {
			actions.addField( type, target.index );
		} else if ( dragUid.current ) {
			const from = fields.findIndex(
				( field ) => field.uid === dragUid.current
			);
			let to = target.index;
			if ( from > -1 && from < to ) {
				to -= 1;
			}
			if ( from > -1 && from !== to ) {
				actions.moveField( from, to );
			}
		}
		dragUid.current = null;
		setDraggingUid( null );
		setDrop( null );
	}

	function onDragStart( event, field ) {
		dragUid.current = field.uid;
		event.dataTransfer.effectAllowed = 'move';
		event.dataTransfer.setData( 'text/plain', field.label || field.type );
		window.requestAnimationFrame( () => setDraggingUid( field.uid ) );
	}

	function onDragEnd() {
		dragUid.current = null;
		setDraggingUid( null );
		setDrop( null );
	}

	const accent = data.canvas?.accent;
	const inputCount = fields.filter(
		( field ) => types[ field.type ]?.input && field.type !== 'hidden'
	).length;

	return (
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions -- background click only clears the selection (Escape does too).
		<div className="fb-canvas" onClick={ () => actions.select( null ) }>
			<div className="fb-canvas__meta">
				<span>
					{ sprintf(
						/* translators: %d: number of questions */ _n(
							'%d question',
							'%d questions',
							inputCount,
							'fennec-forms'
						),
						inputCount
					) }
					{ breaks > 0 &&
						` · ${ sprintf( /* translators: %d: number of steps */ _n( '%d step', '%d steps', breaks + 1, 'fennec-forms' ), breaks + 1 ) }` }
				</span>
				<span className="fb-canvas__hint">
					{ __(
						'Double-click a label to rename. Drag to reorder.',
						'fennec-forms'
					) }
				</span>
			</div>
			<div
				className="fb-paper fennec-form"
				style={ accent ? { '--fennec-accent': accent } : undefined }
			>
				{ breaks > 0 && (
					<div className="fb-step-start">
						<Badge tone="gold">
							{ sprintf(
								/* translators: %d: total steps */ __(
									'Step 1 of %d',
									'fennec-forms'
								),
								breaks + 1
							) }
						</Badge>
					</div>
				) }
				{ /* Fields (role=option) are the focus stops; the listbox itself only groups them. */ }
				{ /* eslint-disable-next-line jsx-a11y/interactive-supports-focus */ }
				<div
					ref={ gridRef }
					className={ cx(
						'fennec-form__grid',
						'fb-grid',
						drop && 'is-drop-active'
					) }
					role="listbox"
					aria-label={ __( 'Form fields', 'fennec-forms' ) }
					onDragOver={ onDragOver }
					onDrop={ onDrop }
					onDragLeave={ ( event ) =>
						! event.currentTarget.contains( event.relatedTarget ) &&
						setDrop( null )
					}
				>
					{ fields.map( ( field, index ) => {
						if ( field.type === 'page_break' ) {
							stepCounter += 1;
						}
						return (
							<FieldCard
								key={ field.uid }
								field={ field }
								index={ index }
								total={ fields.length }
								stepNumber={ stepCounter }
								dragging={ draggingUid === field.uid }
								onDragStart={ onDragStart }
								onDragEnd={ onDragEnd }
							/>
						);
					} ) }
					{ ! fields.length && (
						<div className="fb-canvas__empty">
							<EmptyState
								icon={ <Icon icon={ plus } size={ 28 } /> }
								title={ __(
									'Start with a field',
									'fennec-forms'
								) }
								compact
							>
								<p>
									{ __(
										'Drag a field here from the left, or click one to add it.',
										'fennec-forms'
									) }
								</p>
							</EmptyState>
						</div>
					) }
					{ drop && (
						<span
							className={ cx(
								'fb-drop-indicator',
								drop.vertical && 'is-vertical'
							) }
							style={
								drop.vertical
									? {
											top: drop.top,
											left: drop.left,
											height: drop.height,
										}
									: {
											top: drop.top,
											left: drop.left,
											width: drop.width,
										}
							}
							aria-hidden="true"
						/>
					) }
				</div>
				<div className="fennec-form__actions">
					<button
						type="button"
						className={ cx(
							'fennec-form__submit',
							'wp-element-button',
							'fb-submit',
							state.selected === null && 'is-form-selected'
						) }
						onClick={ ( event ) => {
							event.stopPropagation();
							actions.select( null );
							actions.focusFormSetting( 'submit_label' );
						} }
					>
						{ settings.submit_label ||
							__( 'Submit', 'fennec-forms' ) }
					</button>
				</div>
			</div>
		</div>
	);
}
