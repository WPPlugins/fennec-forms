/**
 * Builder header: back, form name, view switcher, history, save / publish.
 */
import {
	Button,
	Dropdown,
	DropdownMenu,
	MenuGroup,
	MenuItem,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import {
	keyboard,
	moreVertical,
	redo,
	undo,
	shortcode as shortcodeIcon,
	external,
	backup,
	check,
} from '@wordpress/icons';
import {
	Badge,
	FennecMark,
	Tabs,
	cx,
	shortcutKeys,
	useToasts,
} from '@fennec/admin-ui';

import { useBuilder } from '../store';

function SaveState( { saving, dirty, everSaved } ) {
	let label = __( 'All changes saved', 'fennec-forms' );
	let tone = 'is-saved';
	if ( saving ) {
		label = __( 'Saving…', 'fennec-forms' );
		tone = 'is-saving';
	} else if ( dirty ) {
		label = everSaved
			? __( 'Unsaved changes', 'fennec-forms' )
			: __( 'Not saved yet', 'fennec-forms' );
		tone = 'is-dirty';
	}
	return (
		<span
			className={ cx( 'fb-save-state', tone ) }
			title={ label }
			role="status"
			aria-live="polite"
		>
			<span className="fb-save-state__dot" aria-hidden="true" />
			<span className="fb-save-state__label">{ label }</span>
		</span>
	);
}

export default function TopBar( { view, setView, onSave, onShortcuts } ) {
	const { state, data, dirty, actions } = useBuilder();
	const { show } = useToasts();
	const { doc } = state;
	const published = doc.status === 'publish';
	const shortcode = doc.id ? `[fennec_form id="${ doc.id }"]` : '';
	const mod = shortcutKeys( 'mod' )[ 0 ];

	return (
		<header className="fb-topbar">
			<div className="fb-topbar__start">
				<a
					className="fb-topbar__back"
					href={ data.urls.forms }
					aria-label={ __( 'Back to all forms', 'fennec-forms' ) }
					title={ __( 'All forms', 'fennec-forms' ) }
				>
					<FennecMark size={ 28 } />
				</a>
				<div className="fb-topbar__title">
					<input
						className="fb-title"
						value={ doc.title }
						placeholder={ __( 'Untitled form', 'fennec-forms' ) }
						aria-label={ __( 'Form name', 'fennec-forms' ) }
						onChange={ ( event ) =>
							actions.setTitle( event.target.value )
						}
						size={ Math.max(
							8,
							Math.min( 40, ( doc.title || '' ).length + 1 )
						) }
					/>
					<Badge tone={ published ? 'success' : 'neutral' }>
						{ published
							? __( 'Published', 'fennec-forms' )
							: __( 'Draft', 'fennec-forms' ) }
					</Badge>
				</div>
			</div>

			<Tabs
				id="fb-view"
				className="fb-topbar__views"
				label={ __( 'Builder view', 'fennec-forms' ) }
				variant="segmented"
				selected={ view }
				onSelect={ setView }
				tabs={ [
					{ name: 'build', title: __( 'Build', 'fennec-forms' ) },
					{
						name: 'settings',
						title: __( 'Settings', 'fennec-forms' ),
					},
					{ name: 'preview', title: __( 'Preview', 'fennec-forms' ) },
				] }
			/>

			<div className="fb-topbar__end">
				<div className="fb-topbar__history">
					<Button
						icon={ undo }
						label={ __( 'Undo', 'fennec-forms' ) }
						shortcut={ `${ mod }Z` }
						disabled={ ! state.past.length }
						onClick={ actions.undo }
					/>
					<Button
						icon={ redo }
						label={ __( 'Redo', 'fennec-forms' ) }
						shortcut={ `${ mod }⇧Z` }
						disabled={ ! state.future.length }
						onClick={ actions.redo }
					/>
				</div>
				<SaveState
					saving={ state.saving }
					dirty={ dirty }
					everSaved={ !! doc.id }
				/>
				{ !! doc.id && (
					<Dropdown
						contentClassName="fui fb-embed"
						popoverProps={ { placement: 'bottom-end' } }
						renderToggle={ ( { isOpen, onToggle } ) => (
							<Button
								icon={ shortcodeIcon }
								onClick={ onToggle }
								aria-expanded={ isOpen }
								variant="tertiary"
							>
								{ __( 'Embed', 'fennec-forms' ) }
							</Button>
						) }
						renderContent={ () => (
							<div className="fb-embed__body">
								<p className="fb-embed__title">
									{ __(
										'Add this form to a page',
										'fennec-forms'
									) }
								</p>
								<p className="fb-help">
									{ __(
										'In the block editor, add the "Fennec Form" block and pick this form. Anywhere else, paste the shortcode:',
										'fennec-forms'
									) }
								</p>
								<div className="fb-copy-row">
									<code>{ shortcode }</code>
									<Button
										size="small"
										variant="secondary"
										onClick={ () => {
											window.navigator.clipboard?.writeText(
												shortcode
											);
											show(
												__(
													'Shortcode copied',
													'fennec-forms'
												)
											);
										} }
									>
										{ __( 'Copy', 'fennec-forms' ) }
									</Button>
								</div>
								{ ! published && (
									<p className="fb-embed__warn">
										{ __(
											'Drafts only show to admins. Publish when it’s ready.',
											'fennec-forms'
										) }
									</p>
								) }
							</div>
						) }
					/>
				) }
				<DropdownMenu
					icon={ moreVertical }
					label={ __( 'More', 'fennec-forms' ) }
					popoverProps={ {
						className: 'fui',
						placement: 'bottom-end',
					} }
				>
					{ ( { onClose } ) => (
						<>
							<MenuGroup>
								<MenuItem
									icon={ keyboard }
									onClick={ () => {
										onShortcuts();
										onClose();
									} }
									shortcut="?"
								>
									{ __(
										'Keyboard shortcuts',
										'fennec-forms'
									) }
								</MenuItem>
								{ !! doc.id && (
									<MenuItem
										icon={ external }
										href={ `${ data.urls.entries }&form=${ doc.id }` }
									>
										{ __( 'View entries', 'fennec-forms' ) }
									</MenuItem>
								) }
							</MenuGroup>
							<MenuGroup>
								<MenuItem
									icon={ backup }
									href={ data.urls.classic }
									info={ __(
										'The previous, server-rendered builder',
										'fennec-forms'
									) }
								>
									{ __( 'Classic builder', 'fennec-forms' ) }
								</MenuItem>
							</MenuGroup>
						</>
					) }
				</DropdownMenu>
				{ published ? (
					<Button
						variant="primary"
						onClick={ () => onSave() }
						isBusy={ state.saving }
						disabled={ state.saving || ( ! dirty && !! doc.id ) }
						accessibleWhenDisabled
						className="fb-save"
						icon={ ! dirty && doc.id ? check : undefined }
						label={ __( 'Update', 'fennec-forms' ) }
						showTooltip
						shortcut={ `${ mod }S` }
					>
						{ dirty || ! doc.id
							? __( 'Update', 'fennec-forms' )
							: __( 'Up to date', 'fennec-forms' ) }
					</Button>
				) : (
					<>
						<Button
							variant="secondary"
							onClick={ () => onSave() }
							disabled={ state.saving }
							className="fb-save-draft"
							label={ __( 'Save draft', 'fennec-forms' ) }
							showTooltip
							shortcut={ `${ mod }S` }
						>
							{ __( 'Save draft', 'fennec-forms' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => onSave( 'publish' ) }
							isBusy={ state.saving }
							disabled={ state.saving }
							className="fb-publish"
						>
							{ __( 'Publish', 'fennec-forms' ) }
						</Button>
					</>
				) }
			</div>
		</header>
	);
}
