/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { EmailEditorPlugin } from '../email-editor-plugin';
import { useEmailCss, useIsEmailEditor } from '../../hooks';

jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ) );
jest.mock( '@wordpress/plugins', () => ( {
	PluginArea: ( { scope }: { scope: string } ) => (
		<div>Plugin area { scope }</div>
	),
} ) );
jest.mock( '../../hooks', () => ( {
	useEmailCss: jest.fn(),
	useIsEmailEditor: jest.fn(),
} ) );
jest.mock( '../../blocks', () => ( {
	getAllowedBlockNames: () => [ 'core/paragraph' ],
} ) );
jest.mock( '../../components/sidebar/settings-panel', () => ( {
	SettingsPanel: () => <div>Email settings panel</div>,
} ) );
jest.mock( '../../components/sidebar/template-settings-panel', () => ( {
	TemplateSettingsPanel: () => <div>Template settings panel</div>,
} ) );
jest.mock( '../../components/template-areas', () => ( {
	TemplateAreaEditingMode: () => null,
} ) );

const emailStyles = [ { css: 'body{}' } ];
const blockTypes = [ { name: 'core/paragraph' } ];
const updateEditorSettings = jest.fn();

function setup( {
	isEmailEditor = true,
	postType = 'woo_email',
	editorSettings = {},
}: {
	isEmailEditor?: boolean;
	postType?: string;
	editorSettings?: Record< string, unknown >;
} = {} ) {
	( useIsEmailEditor as jest.Mock ).mockReturnValue( isEmailEditor );
	( useEmailCss as jest.Mock ).mockReturnValue( [ emailStyles ] );
	( useDispatch as jest.Mock ).mockReturnValue( { updateEditorSettings } );
	( useSelect as jest.Mock ).mockImplementation( ( mapSelect ) =>
		mapSelect( ( store: string ) =>
			store === 'core/blocks'
				? { getBlockTypes: () => blockTypes }
				: {
						getEditorSettings: () => editorSettings,
						getCurrentPostType: () => postType,
					}
		)
	);
}

describe( 'EmailEditorPlugin', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'renders nothing outside the email editor', () => {
		setup( { isEmailEditor: false } );

		const { container } = render( <EmailEditorPlugin /> );

		expect( container ).toBeEmptyDOMElement();
		expect( updateEditorSettings ).not.toHaveBeenCalled();
	} );

	it( 'applies the email styles and allowed blocks to the editor settings', () => {
		setup( { editorSettings: { styles: [ { css: 'site styles' } ] } } );

		render( <EmailEditorPlugin /> );

		expect( updateEditorSettings ).toHaveBeenCalledWith( {
			styles: emailStyles,
			allowedBlockTypes: [ 'core/paragraph' ],
			responsiveEditingEnabled: false,
		} );
	} );

	it( 'leaves the editor settings alone when they already match', () => {
		setup();
		// Store the settings the plugin applies, then render again with them.
		const { rerender } = render( <EmailEditorPlugin /> );
		const appliedSettings = updateEditorSettings.mock.calls[ 0 ][ 0 ];
		updateEditorSettings.mockClear();
		setup( { editorSettings: appliedSettings } );

		rerender( <EmailEditorPlugin /> );

		expect( updateEditorSettings ).not.toHaveBeenCalled();
	} );

	it( 'renders the email settings and the integration plugins for an email', () => {
		setup();

		render( <EmailEditorPlugin /> );

		expect(
			screen.getByText( 'Email settings panel' )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Plugin area woocommerce-email-editor' )
		).toBeInTheDocument();
	} );

	it( 'renders the template settings when editing the email template', () => {
		setup( { postType: 'wp_template' } );

		render( <EmailEditorPlugin /> );

		expect(
			screen.getByText( 'Template settings panel' )
		).toBeInTheDocument();
		expect(
			screen.queryByText( 'Email settings panel' )
		).not.toBeInTheDocument();
	} );
} );
