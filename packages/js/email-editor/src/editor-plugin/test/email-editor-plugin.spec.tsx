/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { EmailEditorPlugin } from '../email-editor-plugin';
import {
	useContentValidation,
	useEmailCss,
	useIsEmailEditor,
} from '../../hooks';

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
	useContentValidation: jest.fn(),
	useEmailCss: jest.fn(),
	useIsEmailEditor: jest.fn(),
	useNoticeOverrides: jest.fn(),
	useRemoveSavingFailedNotices: jest.fn(),
} ) );
jest.mock( '../../store', () => ( { storeName: 'email-editor/editor' } ) );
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
jest.mock( '../../components/preview', () => ( {
	SendPreview: () => <div>Send preview</div>,
} ) );
jest.mock( '../../components/sidebar', () => ( {
	BlockCompatibilityWarnings: () => <div>Block compatibility warnings</div>,
} ) );
jest.mock( '../../components/template-canvas-affordance', () => ( {
	TemplateCanvasAffordance: () => <div>Template canvas affordance</div>,
} ) );
jest.mock( '../../components/template-select', () => ( {
	TemplateSelection: () => <div>Template selection</div>,
} ) );

const emailStyles = [ { css: 'body{}' } ];
const emailFeatures = { layout: { contentSize: '660px' } };
const blockTypes = [ { name: 'core/paragraph' } ];
const updateEditorSettings = jest.fn();
const removeEditorPanel = jest.fn();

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
	( useDispatch as jest.Mock ).mockReturnValue( {
		updateEditorSettings,
		removeEditorPanel,
	} );
	( useSelect as jest.Mock ).mockImplementation( ( mapSelect ) =>
		mapSelect( ( store: string ) => {
			if ( store === 'core/blocks' ) {
				return { getBlockTypes: () => blockTypes };
			}
			if ( store === 'email-editor/editor' ) {
				return {
					getInitialEditorSettings: () => ( {
						__experimentalFeatures: emailFeatures,
					} ),
				};
			}
			return {
				getEditorSettings: () => editorSettings,
				getCurrentPostType: () => postType,
			};
		} )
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

	it( 'applies the email styles, theme settings and allowed blocks to the editor settings', () => {
		setup( { editorSettings: { styles: [ { css: 'site styles' } ] } } );

		render( <EmailEditorPlugin /> );

		expect( updateEditorSettings ).toHaveBeenCalledWith( {
			styles: emailStyles,
			__experimentalFeatures: emailFeatures,
			allowedBlockTypes: [ 'core/paragraph' ],
			responsiveEditingEnabled: false,
		} );
	} );

	it( 'applies the email theme settings again when the site theme settings replace them', () => {
		setup();
		const { rerender } = render( <EmailEditorPlugin /> );
		const appliedSettings = updateEditorSettings.mock.calls[ 0 ][ 0 ];
		setup( { editorSettings: appliedSettings } );
		rerender( <EmailEditorPlugin /> );
		updateEditorSettings.mockClear();
		setup( {
			editorSettings: {
				...appliedSettings,
				__experimentalFeatures: { layout: { contentSize: '645px' } },
			},
		} );

		rerender( <EmailEditorPlugin /> );

		expect( updateEditorSettings ).toHaveBeenCalledWith(
			expect.objectContaining( {
				__experimentalFeatures: emailFeatures,
			} )
		);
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

	it( 'renders the email editor parts and the integration plugins for an email', () => {
		setup();

		render( <EmailEditorPlugin /> );

		[
			'Email settings panel',
			'Template selection',
			'Template canvas affordance',
			'Send preview',
			'Block compatibility warnings',
			'Plugin area woocommerce-email-editor',
		].forEach( ( text ) =>
			expect( screen.getByText( text ) ).toBeInTheDocument()
		);
	} );

	it( 'hides the post summary rows', () => {
		setup();

		render( <EmailEditorPlugin /> );

		expect( removeEditorPanel ).toHaveBeenCalledWith( 'post-status' );
	} );

	it( 'shows validation errors in the notices context of the post editor', () => {
		setup();

		render( <EmailEditorPlugin /> );

		expect( useContentValidation ).toHaveBeenCalledWith( 'global' );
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
