/**
 * "Add New": start from a blank form or a starter template.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Icon, arrowLeft, plus } from '@wordpress/icons';
import { FennecMark, PageHeader } from '@fennec/admin-ui';

import { TEMPLATE_ICONS, TypeIcon } from '../icons';

function Sketch( { fields, types } ) {
	const shown = fields
		.filter( ( field ) => field.type !== 'hidden' )
		.slice( 0, 5 );
	return (
		<div className="fb-gallery__sketch" aria-hidden="true">
			{ shown.map( ( field, index ) =>
				field.type === 'page_break' ? (
					<div className="fb-sketch__break" key={ index }>
						<span>{ field.label }</span>
					</div>
				) : (
					<div
						className={ `fb-sketch__field is-${ field.width || 'full' }` }
						key={ index }
					>
						<span className="fb-sketch__label">
							<TypeIcon
								type={ field.type }
								meta={ types[ field.type ] }
								size={ 12 }
							/>
							{ field.label }
						</span>
						{ types[ field.type ]?.input !== false && (
							<span
								className={ `fb-sketch__control is-${ field.type }` }
							/>
						) }
					</div>
				)
			) }
		</div>
	);
}

export default function TemplateGallery( { data, onPick } ) {
	const types = data.types;
	return (
		<div className="fb-gallery">
			<div className="fb-gallery__inner">
				<a className="fb-gallery__back" href={ data.urls.forms }>
					<Icon icon={ arrowLeft } size={ 18 } />
					{ __( 'All forms', 'fennec-forms' ) }
				</a>
				<PageHeader
					eyebrow={ __( 'New form', 'fennec-forms' ) }
					title={ __( 'What are you building?', 'fennec-forms' ) }
					description={ __(
						'Start from a template and make it yours, or start blank. Everything is editable.',
						'fennec-forms'
					) }
				/>
				<ul className="fb-gallery__grid">
					<li>
						<button
							type="button"
							className="fb-gallery__card is-blank"
							onClick={ () => onPick( null ) }
						>
							<span
								className="fb-gallery__blank"
								aria-hidden="true"
							>
								<Icon icon={ plus } size={ 32 } />
							</span>
							<span className="fb-gallery__title">
								{ __( 'Blank form', 'fennec-forms' ) }
							</span>
							<span className="fb-gallery__desc">
								{ __(
									'An empty canvas. Add exactly the fields you need.',
									'fennec-forms'
								) }
							</span>
						</button>
					</li>
					{ data.templates.map( ( template ) => {
						const inputs = template.fields.filter(
							( field ) =>
								types[ field.type ]?.input &&
								field.type !== 'hidden'
						).length;
						const steps =
							template.fields.filter(
								( field ) => field.type === 'page_break'
							).length + 1;
						return (
							<li key={ template.slug }>
								<button
									type="button"
									className="fb-gallery__card"
									onClick={ () => onPick( template ) }
									data-template={ template.slug }
								>
									<Sketch
										fields={ template.fields }
										types={ types }
									/>
									<span className="fb-gallery__head">
										<span className="fb-gallery__icon">
											<Icon
												icon={
													TEMPLATE_ICONS[
														template.icon
													] || TEMPLATE_ICONS.list
												}
												size={ 20 }
											/>
										</span>
										<span className="fb-gallery__title">
											{ template.title }
										</span>
									</span>
									<span className="fb-gallery__desc">
										{ template.description }
									</span>
									<span className="fb-gallery__meta">
										{ sprintf(
											/* translators: %d: number of fields */ _n(
												'%d field',
												'%d fields',
												inputs,
												'fennec-forms'
											),
											inputs
										) }
										{ steps > 1 &&
											` · ${ sprintf( /* translators: %d: number of steps */ _n( '%d step', '%d steps', steps, 'fennec-forms' ), steps ) }` }
										{ template.fields.some(
											( field ) => field.conditions
										) &&
											` · ${ __( 'conditional logic', 'fennec-forms' ) }` }
									</span>
								</button>
							</li>
						);
					} ) }
				</ul>
				<p className="fb-gallery__foot">
					<FennecMark size={ 18 } />
					{ __(
						'Templates are starting points. Change anything, then publish when it’s ready.',
						'fennec-forms'
					) }
				</p>
			</div>
		</div>
	);
}
