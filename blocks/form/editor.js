( function ( wp ) {
	const el = wp.element.createElement;
	const { __ } = wp.i18n;
	const { useBlockProps, InspectorControls } = wp.blockEditor;
	const { PanelBody, SelectControl, Placeholder, Disabled, ExternalLink } = wp.components;
	const ServerSideRender = wp.serverSideRender;
	const forms = window.fennecFormsList || [];

	const options = [ { value: 0, label: __( '— Choose a form —', 'fennec-forms' ) } ].concat(
		forms.map( function ( form ) {
			const draft = form.status === 'publish' ? '' : ' ' + __( '(draft)', 'fennec-forms' );
			return { value: form.id, label: form.title + draft };
		} )
	);

	function FormPicker( props ) {
		return el( SelectControl, {
			label: __( 'Form', 'fennec-forms' ),
			value: props.value,
			options: options,
			onChange: function ( value ) {
				props.onChange( parseInt( value, 10 ) || 0 );
			},
			__nextHasNoMarginBottom: true,
		} );
	}

	wp.blocks.registerBlockType( 'fennec/form', {
		edit: function ( props ) {
			const formId = props.attributes.formId;
			const setFormId = function ( id ) {
				props.setAttributes( { formId: id } );
			};
			const blockProps = useBlockProps();

			const inspector = el(
				InspectorControls,
				null,
				el( PanelBody, { title: __( 'Form', 'fennec-forms' ) },
					el( FormPicker, { value: formId, onChange: setFormId } ),
					formId
						? el( ExternalLink, { href: window.fennecFormsAdminUrl + '&form=' + formId }, __( 'Edit this form', 'fennec-forms' ) )
						: null
				)
			);

			if ( ! formId ) {
				return el( 'div', blockProps, inspector,
					el( Placeholder, {
						icon: 'feedback',
						label: __( 'Fennec Form', 'fennec-forms' ),
						instructions: forms.length
							? __( 'Choose which form to display.', 'fennec-forms' )
							: __( 'You have not created any forms yet.', 'fennec-forms' ),
					},
						forms.length
							? el( FormPicker, { value: formId, onChange: setFormId } )
							: el( ExternalLink, { href: window.fennecFormsAdminUrl }, __( 'Create a form', 'fennec-forms' ) )
					)
				);
			}

			return el( 'div', blockProps, inspector,
				el( Disabled, null, el( ServerSideRender, { block: 'fennec/form', attributes: props.attributes } ) )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
