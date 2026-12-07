/**
 * External dependencies
 */
import { dispatch } from '@wordpress/data';
import { getPlugin, registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { EDITOR_PLUGIN_NAME, experimentalRegisterEmailEditorPlugin } from '..';
import { EmailEditorPlugin } from '../email-editor-plugin';
import { initBlocks } from '../../blocks';

jest.mock( '@wordpress/data', () => ( { dispatch: jest.fn() } ) );
jest.mock(
	'@wordpress/dom-ready',
	() => ( callback: () => void ) => callback()
);
jest.mock( '@wordpress/plugins', () => ( {
	getPlugin: jest.fn(),
	registerPlugin: jest.fn(),
} ) );
jest.mock( '../email-editor-plugin', () => ( {
	EmailEditorPlugin: () => null,
} ) );
jest.mock( '../../blocks', () => ( { initBlocks: jest.fn() } ) );
jest.mock( '../../disable-collab', () => ( { disableCollab: jest.fn() } ) );
jest.mock( '../../events', () => ( {
	initDomTracking: jest.fn(),
	initEventCollector: jest.fn(),
	initStoreTracking: jest.fn(),
} ) );
jest.mock( '../../layouts/flex-email', () => ( {
	initializeLayout: jest.fn(),
} ) );
jest.mock( '../../middleware/content-validation', () => ( {
	initContentValidationMiddleware: jest.fn(),
} ) );
jest.mock( '../../store', () => ( {
	createStore: jest.fn(),
	storeName: 'email-editor/editor',
} ) );
jest.mock( '../../store/settings', () => ( {
	getEditorConfigFromWindow: jest.fn( () => ( { urls: {} } ) ),
} ) );
jest.mock( '../../text-hooks', () => ( { initTextHooks: jest.fn() } ) );

const setEditorConfig = jest.fn();
const setEmailPost = jest.fn();

describe( 'experimentalRegisterEmailEditorPlugin', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		( getPlugin as jest.Mock ).mockReturnValue( undefined );
		( dispatch as jest.Mock ).mockReturnValue( {
			setEditorConfig,
			setEmailPost,
		} );
		window.WooCommerceEmailEditor = {
			current_post_id: '12',
			current_post_type: 'woo_email',
		} as typeof window.WooCommerceEmailEditor;
		delete window._wpLoadBlockEditor;
	} );

	it( 'registers the plugin for the email post from the window data', () => {
		experimentalRegisterEmailEditorPlugin();

		expect( registerPlugin ).toHaveBeenCalledWith( EDITOR_PLUGIN_NAME, {
			render: EmailEditorPlugin,
		} );
		expect( setEditorConfig ).toHaveBeenCalledWith( { urls: {} } );
		expect( setEmailPost ).toHaveBeenCalledWith( '12', 'woo_email' );
	} );

	it( 'does nothing when the plugin is already registered', () => {
		( getPlugin as jest.Mock ).mockReturnValue( { name: 'registered' } );

		experimentalRegisterEmailEditorPlugin();

		expect( registerPlugin ).not.toHaveBeenCalled();
		expect( setEmailPost ).not.toHaveBeenCalled();
		expect( initBlocks ).not.toHaveBeenCalled();
	} );

	it( 'sets up the blocks after the post editor has loaded', async () => {
		let editorLoaded: ( value?: unknown ) => void = () => undefined;
		window._wpLoadBlockEditor = new Promise( ( resolve ) => {
			editorLoaded = resolve;
		} );

		experimentalRegisterEmailEditorPlugin();
		expect( initBlocks ).not.toHaveBeenCalled();

		editorLoaded();
		await window._wpLoadBlockEditor;

		expect( initBlocks ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'sets up the blocks right away outside the post editor', () => {
		experimentalRegisterEmailEditorPlugin();

		expect( initBlocks ).toHaveBeenCalledTimes( 1 );
	} );
} );
