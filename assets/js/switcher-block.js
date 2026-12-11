/**
 * Editor UI for the Language switcher block. Plain ES5 with WordPress
 * globals, so the plugin needs no build step. The block renders on the server.
 */
( function ( wp ) {
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var ToggleControl = wp.components.ToggleControl;
	var ServerSideRender = wp.serverSideRender;

	wp.blocks.registerBlockType( 'tonguana/switcher', {
		edit: function ( props ) {
			var a = props.attributes;
			var set = function ( key ) {
				return function ( value ) {
					var next = {};
					next[ key ] = value;
					props.setAttributes( next );
				};
			};
			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Switcher settings', 'tonguana' ) },
						el( SelectControl, {
							label: __( 'Style', 'tonguana' ),
							value: a.style,
							options: [
								{ label: __( 'List', 'tonguana' ), value: 'list' },
								{ label: __( 'Dropdown', 'tonguana' ), value: 'dropdown' },
							],
							onChange: set( 'style' ),
						} ),
						el( SelectControl, {
							label: __( 'Show', 'tonguana' ),
							value: a.display,
							options: [
								{ label: __( 'Native name (Français)', 'tonguana' ), value: 'native' },
								{ label: __( 'English name (French)', 'tonguana' ), value: 'name' },
								{ label: __( 'Code (FR)', 'tonguana' ), value: 'code' },
							],
							onChange: set( 'display' ),
						} ),
						el( ToggleControl, {
							label: __( 'Hide the current language', 'tonguana' ),
							checked: !! a.hideCurrent,
							onChange: set( 'hideCurrent' ),
						} ),
						el( ToggleControl, {
							label: __( 'Hide languages without a translation of this page', 'tonguana' ),
							help: __( 'Otherwise they link to that language’s home page.', 'tonguana' ),
							checked: !! a.hideUntranslated,
							onChange: set( 'hideUntranslated' ),
						} )
					)
				),
				el( ServerSideRender, { block: 'tonguana/switcher', attributes: a } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
