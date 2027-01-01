/**
 * Preview: the real front end (theme styles, real markup and scripts) in an iframe.
 */
import { useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import {
	desktop,
	external,
	info,
	mobile,
	tablet,
	update,
	seen,
	Icon,
} from '@wordpress/icons';
import { EmptyState, Notice, SegmentedControl, cx } from '@fennec/admin-ui';

import { useBuilder } from '../store';

const DEVICES = {
	desktop: '100%',
	tablet: '768px',
	mobile: '390px',
};

export default function PreviewView( { onSave, reloadKey } ) {
	const { state, data, dirty } = useBuilder();
	const [ device, setDevice ] = useState( 'desktop' );
	const [ manual, setManual ] = useState( 0 );
	const { doc } = state;

	if ( ! doc.id ) {
		return (
			<div className="fb-preview fb-preview--empty">
				<EmptyState
					icon={ <Icon icon={ seen } size={ 28 } /> }
					title={ __( 'Save to preview', 'fennec-forms' ) }
					actions={
						<Button
							variant="primary"
							onClick={ () => onSave() }
							isBusy={ state.saving }
							disabled={ state.saving }
						>
							{ __( 'Save draft', 'fennec-forms' ) }
						</Button>
					}
				>
					<p>
						{ __(
							'The preview shows the real form on your site, with your theme. Save a draft first; only admins can see drafts.',
							'fennec-forms'
						) }
					</p>
				</EmptyState>
			</div>
		);
	}

	const src = data.urls.preview.replace(
		'fennec_forms_preview=0',
		`fennec_forms_preview=${ doc.id }`
	);

	return (
		<div className="fb-preview">
			<div className="fb-preview__bar">
				<SegmentedControl
					label={ __( 'Device', 'fennec-forms' ) }
					hideLabel
					size="small"
					value={ device }
					onChange={ setDevice }
					options={ [
						{
							value: 'desktop',
							label: __( 'Desktop', 'fennec-forms' ),
							icon: desktop,
							iconOnly: true,
						},
						{
							value: 'tablet',
							label: __( 'Tablet', 'fennec-forms' ),
							icon: tablet,
							iconOnly: true,
						},
						{
							value: 'mobile',
							label: __( 'Phone', 'fennec-forms' ),
							icon: mobile,
							iconOnly: true,
						},
					] }
				/>
				{ dirty && (
					<Notice tone="warning" className="fb-preview__notice">
						<p>
							{ __(
								'You have unsaved changes. This shows the last saved version.',
								'fennec-forms'
							) }
						</p>
					</Notice>
				) }
				<div className="fb-preview__tools">
					{ dirty ? (
						<Button
							variant="primary"
							size="compact"
							onClick={ () => onSave() }
							isBusy={ state.saving }
							disabled={ state.saving }
						>
							{ __( 'Save and refresh', 'fennec-forms' ) }
						</Button>
					) : (
						<Button
							icon={ update }
							label={ __( 'Reload preview', 'fennec-forms' ) }
							onClick={ () => setManual( manual + 1 ) }
						/>
					) }
					<Button
						variant="tertiary"
						icon={ external }
						iconPosition="right"
						href={ src }
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'Open in new tab', 'fennec-forms' ) }
					</Button>
				</div>
			</div>
			<div className={ cx( 'fb-preview__stage', `is-${ device }` ) }>
				<div
					className="fb-preview__frame"
					style={ { width: DEVICES[ device ] } }
				>
					<div className="fb-preview__chrome" aria-hidden="true">
						<span />
						<span />
						<span />
						<em>
							{ doc.status === 'publish'
								? __( 'Live form', 'fennec-forms' )
								: __(
										'Draft preview (admins only)',
										'fennec-forms'
									) }
						</em>
					</div>
					<iframe
						key={ `${ reloadKey }-${ manual }` }
						title={ __( 'Form preview', 'fennec-forms' ) }
						src={ src }
					/>
				</div>
				<p className="fb-preview__note">
					<Icon icon={ info } size={ 16 } />
					{ __(
						'Test submissions from the preview are real entries and send real emails.',
						'fennec-forms'
					) }
				</p>
			</div>
		</div>
	);
}
