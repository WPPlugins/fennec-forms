/**
 * Text input / textarea with a merge-tag picker that inserts at the cursor.
 */
import { useId, useMemo, useRef } from '@wordpress/element';
import { Button, Dropdown, MenuGroup, MenuItem } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FieldRow } from '@fennec/admin-ui';

import { useBuilder } from '../store';
import { isSavable } from '../model';

/**
 * Merge tags available for the current form: {field:key} per input field, plus the general tags.
 */
export function useMergeTags() {
	const { state, data, types, keys } = useBuilder();
	return useMemo( () => {
		const fieldTags = state.doc.fields
			.filter(
				( field ) =>
					types[ field.type ]?.input !== false &&
					isSavable( field, types ) &&
					keys[ field.uid ]
			)
			.map( ( field ) => ( {
				tag: `{field:${ keys[ field.uid ] }}`,
				label: field.label,
			} ) );
		const general = Object.entries( data.mergeTags || {} ).map(
			( [ tag, label ] ) => ( { tag, label } )
		);
		return { fieldTags, general };
	}, [ state.doc.fields, data.mergeTags, types, keys ] );
}

const tagsIcon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		width="20"
		height="20"
		aria-hidden="true"
	>
		<path d="M9 5.5c-1.7 0-2.5.9-2.5 2.6v1.6c0 .9-.4 1.4-1.5 1.5v1.6c1.1.1 1.5.6 1.5 1.5v1.6c0 1.7.8 2.6 2.5 2.6h.8v-1.4h-.5c-.8 0-1.1-.4-1.1-1.3v-1.9c0-1-.4-1.6-1.3-1.9.9-.3 1.3-.9 1.3-1.9V8.2c0-.9.3-1.3 1.1-1.3h.5V5.5H9Zm6 0h-.8v1.4h.5c.8 0 1.1.4 1.1 1.3v1.9c0 1 .4 1.6 1.3 1.9-.9.3-1.3.9-1.3 1.9v1.9c0 .9-.3 1.3-1.1 1.3h-.5v1.4h.8c1.7 0 2.5-.9 2.5-2.6v-1.6c0-.9.4-1.4 1.5-1.5v-1.6c-1.1-.1-1.5-.6-1.5-1.5V8.1c0-1.7-.8-2.6-2.5-2.6Z" />
	</svg>
);

/**
 * @param {Object}   props
 * @param {string}   props.label
 * @param {string}   props.value
 * @param {Function} props.onChange
 * @param {boolean}  [props.multiline]
 * @param {number}   [props.rows]
 * @param {string}   [props.help]
 * @param {string}   [props.placeholder]
 * @param {boolean}  [props.fieldsOnly]  Only field tags (e.g. for URLs, where {all_fields} is empty).
 * @param {string}   [props.inputId]
 * @param {string}   props.className
 * @param {string}   props.code
 */
export default function MergeTagInput( {
	label,
	value,
	onChange,
	multiline,
	rows = 4,
	help,
	placeholder,
	fieldsOnly,
	inputId,
	className,
	code,
} ) {
	const generated = useId();
	const id = inputId || generated;
	const ref = useRef();
	const { fieldTags, general } = useMergeTags();

	function insert( tag, close ) {
		const input = ref.current;
		const current = value || '';
		const start = input
			? ( input.selectionStart ?? current.length )
			: current.length;
		const end = input
			? ( input.selectionEnd ?? current.length )
			: current.length;
		const next = current.slice( 0, start ) + tag + current.slice( end );
		onChange( next );
		close();
		window.requestAnimationFrame( () => {
			if ( input ) {
				input.focus();
				input.setSelectionRange(
					start + tag.length,
					start + tag.length
				);
			}
		} );
	}

	const picker = (
		<Dropdown
			className="fb-merge-tags"
			contentClassName="fui fb-merge-tags__popover"
			popoverProps={ { placement: 'bottom-end' } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					size="small"
					icon={ tagsIcon }
					onClick={ onToggle }
					aria-expanded={ isOpen }
					label={ __( 'Insert merge tag', 'fennec-forms' ) }
					showTooltip
				>
					{ __( 'Tags', 'fennec-forms' ) }
				</Button>
			) }
			renderContent={ ( { onClose } ) => (
				<div className="fb-merge-tags__menu">
					{ !! fieldTags.length && (
						<MenuGroup label={ __( 'Fields', 'fennec-forms' ) }>
							{ fieldTags.map( ( item ) => (
								<MenuItem
									key={ item.tag }
									onClick={ () =>
										insert( item.tag, onClose )
									}
									info={ item.tag }
								>
									{ item.label }
								</MenuItem>
							) ) }
						</MenuGroup>
					) }
					{ ! fieldsOnly && (
						<MenuGroup
							label={ __( 'Form and site', 'fennec-forms' ) }
						>
							{ general.map( ( item ) => (
								<MenuItem
									key={ item.tag }
									onClick={ () =>
										insert( item.tag, onClose )
									}
									info={ item.tag }
								>
									{ item.label }
								</MenuItem>
							) ) }
						</MenuGroup>
					) }
				</div>
			) }
		/>
	);

	const Tag = multiline ? 'textarea' : 'input';
	return (
		<FieldRow
			label={ label }
			htmlFor={ id }
			help={ help }
			actions={ picker }
			className={ className }
		>
			<Tag
				ref={ ref }
				id={ id }
				className={ `fb-input${ code ? ' fb-input--code' : '' }` }
				type={ multiline ? undefined : 'text' }
				rows={ multiline ? rows : undefined }
				value={ value || '' }
				placeholder={ placeholder }
				onChange={ ( event ) => onChange( event.target.value ) }
			/>
		</FieldRow>
	);
}
