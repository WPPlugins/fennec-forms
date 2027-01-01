/**
 * Keyboard shortcut reference.
 */
import { __ } from '@wordpress/i18n';
import { Kbd, Modal } from '@fennec/admin-ui';

export default function ShortcutsModal( { onClose } ) {
	const groups = [
		{
			title: __( 'Everywhere', 'fennec-forms' ),
			items: [
				[ 'mod+s', __( 'Save', 'fennec-forms' ) ],
				[ 'mod+z', __( 'Undo', 'fennec-forms' ) ],
				[ 'mod+shift+z', __( 'Redo', 'fennec-forms' ) ],
				[ '?', __( 'Show these shortcuts', 'fennec-forms' ) ],
			],
		},
		{
			title: __( 'Building', 'fennec-forms' ),
			items: [
				[ '/', __( 'Search fields', 'fennec-forms' ) ],
				[
					'up',
					__(
						'Select the previous field (↓ for next)',
						'fennec-forms'
					),
				],
				[
					'alt+up',
					__(
						'Move the selected field up (⌥↓ / Alt+↓ down)',
						'fennec-forms'
					),
				],
				[ 'enter', __( 'Rename the selected field', 'fennec-forms' ) ],
				[
					'mod+d',
					__( 'Duplicate the selected field', 'fennec-forms' ),
				],
				[
					'backspace',
					__( 'Delete the selected field', 'fennec-forms' ),
				],
				[ 'escape', __( 'Deselect', 'fennec-forms' ) ],
			],
		},
	];
	return (
		<Modal
			title={ __( 'Keyboard shortcuts', 'fennec-forms' ) }
			onClose={ onClose }
			size="medium"
			className="fb-shortcuts"
		>
			{ groups.map( ( group ) => (
				<section key={ group.title } className="fb-shortcuts__group">
					<h3>{ group.title }</h3>
					<dl>
						{ group.items.map( ( [ shortcut, label ] ) => (
							<div key={ shortcut }>
								<dt>{ label }</dt>
								<dd>
									<Kbd shortcut={ shortcut } />
								</dd>
							</div>
						) ) }
					</dl>
				</section>
			) ) }
		</Modal>
	);
}
