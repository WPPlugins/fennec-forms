/**
 * Canvas preview of one field's control, using the front end's markup and
 * classes (front.css is loaded in the builder) so the canvas looks like the site.
 *
 * Core types render instantly in JS (mirrors of includes/Field/*::render()).
 * Other types (add-ons) and HTML content are rendered by the server with the
 * type's own render(), unless an extension supplies a preview through the
 * `fennecForms.builder.fieldPreview` filter.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';

import { renderControl } from '../api';
import { fileMaxBytes, formatSize } from '../uploads';

/**
 * Makes its content non-interactive (no focus, no clicks) — the canvas is a picture of the form.
 * @param {Object}  root0
 * @param {Element} root0.children
 * @param {string}  root0.className
 */
function Inert( { children, className } ) {
	const ref = useRef();
	useEffect( () => {
		ref.current?.setAttribute( 'inert', '' );
	}, [] );
	return (
		<div ref={ ref } className={ className }>
			{ children }
		</div>
	);
}

const defaults = ( field ) =>
	String( field.config?.default || '' )
		.split( ',' )
		.map( ( item ) => item.trim() )
		.filter( Boolean );

function Choices( { field, inputType } ) {
	const selected = defaults( field );
	const options = field.options.filter( ( option ) => option.label.trim() );
	return (
		<div className="fennec-form__choices">
			{ options.map( ( option ) => (
				<span className="fennec-form__choice" key={ option.id }>
					<input
						type={ inputType }
						readOnly
						checked={ selected.includes( option.label ) }
						tabIndex={ -1 }
					/>
					<span>{ option.label }</span>
				</span>
			) ) }
		</div>
	);
}

function Parts( { parts } ) {
	return (
		<div className="fennec-form__parts">
			{ parts.map( ( part ) => (
				<div
					className={ `fennec-form__part fennec-form__part--${ part.width }` }
					key={ part.key }
				>
					<input type="text" readOnly tabIndex={ -1 } />
					<span className="fennec-form__sublabel">
						{ part.label }
					</span>
				</div>
			) ) }
		</div>
	);
}

function fileHint( field, data ) {
	const types = String( field.config?.types || '' )
		.split( ',' )
		.map( ( item ) => item.trim().replace( /^\./, '' ) )
		.filter( Boolean );
	return sprintf(
		/* translators: 1: allowed extensions, 2: max size like "10 MB" */
		__( 'Allowed: %1$s. Up to %2$s each.', 'fennec-forms' ),
		types.join( ', ' ),
		formatSize(
			fileMaxBytes( field, Number( data?.uploads?.maxBytes ) || 0 )
		)
	);
}

function ServerControl( { field, data } ) {
	const [ html, setHtml ] = useState( null );
	const signature = JSON.stringify( [
		field.type,
		field.label,
		field.placeholder,
		field.options,
		field.config,
	] );
	useEffect( () => {
		let live = true;
		const timer = window.setTimeout( () => {
			renderControl( field, data ).then(
				( result ) => live && setHtml( result )
			);
		}, 250 );
		return () => {
			live = false;
			window.clearTimeout( timer );
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- re-render only when what the server renders changes.
	}, [ signature ] );
	if ( html === null ) {
		return <div className="fb-control-skeleton" aria-hidden="true" />;
	}
	if ( html === '' ) {
		return (
			<p className="fb-control-note">
				{ __(
					'Preview not available for this field type.',
					'fennec-forms'
				) }
			</p>
		);
	}
	// Markup comes from the field type's render() on the server, passed through wp_kses() before it is sent.
	return (
		<div
			className="fb-server-control"
			dangerouslySetInnerHTML={ { __html: html } }
		/>
	);
}

export function renderCoreControl( field, data ) {
	const placeholder = field.placeholder || undefined;
	switch ( field.type ) {
		case 'text':
		case 'email':
		case 'phone':
		case 'url':
			return (
				<input
					type={
						{ email: 'email', phone: 'tel' }[ field.type ] || 'text'
					}
					placeholder={ placeholder }
					readOnly
					tabIndex={ -1 }
				/>
			);
		case 'number':
			return (
				<input
					type="number"
					placeholder={ placeholder }
					readOnly
					tabIndex={ -1 }
				/>
			);
		case 'date':
			return <input type="date" readOnly tabIndex={ -1 } />;
		case 'time':
			return <input type="time" readOnly tabIndex={ -1 } />;
		case 'textarea':
			return (
				<textarea
					rows={ Math.max( 2, Number( field.config?.rows ) || 5 ) }
					placeholder={ placeholder }
					readOnly
					tabIndex={ -1 }
				/>
			);
		case 'select': {
			const chosen = defaults( field )[ 0 ];
			return (
				<select
					value={ chosen || '' }
					disabled={ false }
					onChange={ () => {} }
					tabIndex={ -1 }
				>
					<option value="">
						{ placeholder || __( '— Select —', 'fennec-forms' ) }
					</option>
					{ field.options
						.filter( ( option ) => option.label.trim() )
						.map( ( option ) => (
							<option key={ option.id } value={ option.label }>
								{ option.label }
							</option>
						) ) }
				</select>
			);
		}
		case 'radio':
			return <Choices field={ field } inputType="radio" />;
		case 'checkbox':
			return <Choices field={ field } inputType="checkbox" />;
		case 'name':
			return field.config?.format === 'full' ? (
				<Parts
					parts={ [
						{
							key: 'full',
							label: __( 'Full name', 'fennec-forms' ),
							width: 'full',
						},
					] }
				/>
			) : (
				<Parts
					parts={ [
						{
							key: 'first',
							label: __( 'First', 'fennec-forms' ),
							width: 'half',
						},
						{
							key: 'last',
							label: __( 'Last', 'fennec-forms' ),
							width: 'half',
						},
					] }
				/>
			);
		case 'address':
			return (
				<Parts
					parts={ [
						{
							key: 'line1',
							label: __( 'Street address', 'fennec-forms' ),
							width: 'full',
						},
						{
							key: 'line2',
							label: __(
								'Apartment, suite, etc.',
								'fennec-forms'
							),
							width: 'full',
						},
						{
							key: 'city',
							label: __( 'City', 'fennec-forms' ),
							width: 'half',
						},
						{
							key: 'region',
							label: __(
								'State / Province / Region',
								'fennec-forms'
							),
							width: 'half',
						},
						{
							key: 'postcode',
							label: __( 'Postal code', 'fennec-forms' ),
							width: 'half',
						},
						{
							key: 'country',
							label: __( 'Country', 'fennec-forms' ),
							width: 'half',
						},
					] }
				/>
			);
		case 'file':
			return (
				<>
					<span className="fb-file">
						<span className="fb-file__button">
							{ __( 'Choose file', 'fennec-forms' ) }
						</span>
						<span className="fb-file__name">
							{ field.config?.multiple
								? __( 'No files chosen', 'fennec-forms' )
								: __( 'No file chosen', 'fennec-forms' ) }
						</span>
					</span>
					<p className="fennec-form__hint">
						{ fileHint( field, data ) }
					</p>
				</>
			);
		case 'section':
			return (
				<h3 className="fennec-form__section-title">{ field.label }</h3>
			);
		default:
			return null;
	}
}

export default function FieldPreview( { field, meta, data } ) {
	const custom = applyFilters( 'fennecForms.builder.fieldPreview', null, {
		field,
		meta,
		data,
	} );
	if ( custom ) {
		return <Inert className="fb-control">{ custom }</Inert>;
	}
	if ( field.type === 'hidden' ) {
		return null;
	}
	const core = renderCoreControl( field, data );
	return (
		<Inert className="fb-control">
			{ core || <ServerControl field={ field } data={ data } /> }
		</Inert>
	);
}
