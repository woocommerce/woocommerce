/**
 * External dependencies
 */
import { dispatch, resolveSelect } from '@wordpress/data';
import { getPlugin, registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import {
	EDITOR_PLUGIN_NAME,
	experimentalInitializeEmailEditorPlugin,
	experimentalRegisterEmailEditorPlugin,
} from '..';
import { EmailEditorPlugin } from '../email-editor-plugin';
import { initBlocks } from '../../blocks';
import { initEntityActions } from '../../entity-actions';

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/data', () => ( {
	dispatch: jest.fn(),
	resolveSelect: jest.fn(),
} ) );
jest.mock(
	'@wordpress/dom-ready',
	() => ( callback: () => void ) => callback()
);
jest.mock( '@wordpress/plugins', () => ( {
	getPlugin: jest.fn(),
	registerPlugin: jest.fn(),
} ) );
jest.mock( '@wordpress/preferences', () => ( { store: 'core/preferences' } ) );
jest.mock( '../email-editor-plugin', () => ( {
	EmailEditorPlugin: () => null,
} ) );
jest.mock( '../../blocks', () => ( { initBlocks: jest.fn() } ) );
jest.mock( '../../disable-collab', () => ( { disableCollab: jest.fn() } ) );
jest.mock( '../../entity-actions', () => ( { initEntityActions: jest.fn() } ) );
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
const setDefaults = jest.fn();
const getEntityRecords = jest.fn();

describe( 'experimentalRegisterEmailEditorPlugin', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		( getPlugin as jest.Mock ).mockReturnValue( undefined );
		( dispatch as jest.Mock ).mockReturnValue( {
			setEditorConfig,
			setEmailPost,
			setDefaults,
		} );
		( resolveSelect as jest.Mock ).mockReturnValue( { getEntityRecords } );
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
		// The JavaScript part of the email post actions, such as Move to trash.
		expect( initEntityActions ).toHaveBeenCalled();
	} );

	it( 'starts loading the templates list for an email', () => {
		experimentalRegisterEmailEditorPlugin();

		expect( resolveSelect ).toHaveBeenCalledWith( 'core' );
		expect( getEntityRecords ).toHaveBeenCalledWith(
			'postType',
			'wp_template',
			{ per_page: -1 }
		);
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

	it( 'hides the welcome guides after the post editor sets their defaults', async () => {
		let editorLoaded: ( value?: unknown ) => void = () => undefined;
		window._wpLoadBlockEditor = new Promise( ( resolve ) => {
			editorLoaded = resolve;
		} );

		experimentalRegisterEmailEditorPlugin();
		expect( setDefaults ).not.toHaveBeenCalled();

		editorLoaded();
		await window._wpLoadBlockEditor;

		expect( dispatch ).toHaveBeenCalledWith( 'core/preferences' );
		expect( setDefaults ).toHaveBeenCalledWith( 'core/edit-post', {
			welcomeGuide: false,
			welcomeGuideTemplate: false,
		} );
	} );
} );

describe( 'experimentalInitializeEmailEditorPlugin', () => {
	const initializeEditor = jest.fn();

	beforeEach( () => {
		jest.clearAllMocks();
		( getPlugin as jest.Mock ).mockReturnValue( undefined );
		( dispatch as jest.Mock ).mockReturnValue( {
			setEditorConfig,
			setEmailPost,
			setDefaults,
		} );
		( resolveSelect as jest.Mock ).mockReturnValue( { getEntityRecords } );
		window.WooCommerceEmailEditor = {
			current_post_id: 'theme//email-template',
			current_post_type: 'wp_template',
			post_editor_settings: { richEditingEnabled: true },
		} as typeof window.WooCommerceEmailEditor;
		window.wp = { editPost: { initializeEditor } };
		delete window._wpLoadBlockEditor;
	} );

	it( 'starts the post editor for the template with the plugin', async () => {
		experimentalInitializeEmailEditorPlugin( 'editor-root' );
		await window._wpLoadBlockEditor;

		expect( initializeEditor ).toHaveBeenCalledWith(
			'editor-root',
			'wp_template',
			'theme//email-template',
			{ richEditingEnabled: true },
			{}
		);
		expect( registerPlugin ).toHaveBeenCalledWith( EDITOR_PLUGIN_NAME, {
			render: EmailEditorPlugin,
		} );
		expect( getEntityRecords ).not.toHaveBeenCalled();
	} );

	it( 'sets up the blocks after the post editor registers them', async () => {
		const calls: string[] = [];
		initializeEditor.mockImplementation( () => calls.push( 'editor' ) );
		( initBlocks as jest.Mock ).mockImplementation( () =>
			calls.push( 'blocks' )
		);

		experimentalInitializeEmailEditorPlugin( 'editor-root' );
		await window._wpLoadBlockEditor;
		await Promise.resolve();

		expect( calls ).toEqual( [ 'editor', 'blocks' ] );
	} );
} );
