/**
 * Internal dependencies
 */
import type { Store } from '../store-notices';

type Context = Record< string, unknown >;

let mockRegisteredStore: Store | null;
let mockContext: Context | null;
let mockProductCollectionContext: Context | null;
let mockRef: HTMLElement | null;

const mockStore = jest.fn( ( namespace, definition ) => {
	if ( namespace === 'woocommerce/store-notices' && definition?.state ) {
		mockRegisteredStore = definition as Store;
	}
	return mockRegisteredStore ?? {};
} );

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: mockStore,
		getContext: jest.fn( ( namespace?: string ) => {
			const context =
				namespace === 'woocommerce/product-collection'
					? mockProductCollectionContext
					: mockContext;
			if ( ! context ) {
				throw new Error( 'No context.' );
			}
			return context;
		} ),
		getElement: jest.fn( () => ( { ref: mockRef } ) ),
	} ),
	{ virtual: true }
);

const getRegisteredStore = (): Store => {
	if ( ! mockRegisteredStore ) {
		throw new Error( 'Store notices store was not registered.' );
	}
	return mockRegisteredStore;
};

describe( 'Store notices interactivity store', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockRegisteredStore = null;
		mockContext = { notices: [] };
		mockProductCollectionContext = null;
		mockRef = document.createElement( 'span' );

		jest.isolateModules( () => {
			jest.requireActual( '../store-notices' );
		} );
	} );

	it( 'keeps the notice HTML in the state and only a reference in the context', () => {
		const { state, actions } = getRegisteredStore();

		const id = actions.addNotice( {
			notice: 'Added <strong>Hoodie</strong> to the cart.',
			type: 'success',
			dismissible: true,
		} );

		expect( mockContext?.notices ).toEqual( [
			{ id, type: 'success', dismissible: true },
		] );
		expect( state.noticesHtml[ id ] ).toBe(
			'Added <strong>Hoodie</strong> to the cart.'
		);
	} );

	it( 'renders the HTML of a notice added through addNotice', () => {
		const { actions, callbacks } = getRegisteredStore();

		const id = actions.addNotice( {
			notice: 'Added <strong>Hoodie</strong> to the cart.',
			type: 'success',
			dismissible: true,
		} );
		mockContext = { notice: { id, type: 'success', dismissible: true } };

		callbacks.renderNoticeContent();

		expect( mockRef?.innerHTML ).toBe(
			'Added <strong>Hoodie</strong> to the cart.'
		);
	} );

	it( 'renders the HTML of a notice provided by the server state', () => {
		const { state, callbacks } = getRegisteredStore();

		state.noticesHtml[ 'store-notice-1' ] = 'Server <em>notice</em>.';
		mockContext = {
			notice: { id: 'store-notice-1', type: 'error', dismissible: true },
		};

		callbacks.renderNoticeContent();

		expect( mockRef?.innerHTML ).toBe( 'Server <em>notice</em>.' );
	} );

	it( 'renders nothing for a notice that is not in the state', () => {
		const { callbacks } = getRegisteredStore();

		mockContext = {
			notice: {
				id: 'unknown',
				type: 'error',
				notice: 'Notice <em>message</em>.',
			},
		};

		callbacks.renderNoticeContent();

		expect( mockRef?.innerHTML ).toBe( '' );
	} );

	it.each( [ 'constructor', 'toString', 'hasOwnProperty', '__proto__' ] )(
		'renders nothing for the ID %s',
		( id ) => {
			const { callbacks } = getRegisteredStore();

			mockContext = { notice: { id, type: 'error' } };

			callbacks.renderNoticeContent();

			expect( mockRef?.innerHTML ).toBe( '' );
		}
	);

	it( 'renders nothing when the notice ID is not a string', () => {
		const { callbacks } = getRegisteredStore();

		mockContext = { notice: { id: { notice: '<b>x</b>' } } };

		callbacks.renderNoticeContent();

		expect( mockRef?.innerHTML ).toBe( '' );
	} );

	it( 'ignores calls without a notice message', () => {
		const { state, actions } = getRegisteredStore();

		const id = actions.addNotice( {
			type: 'error',
			dismissible: true,
		} as unknown as Parameters< typeof actions.addNotice >[ 0 ] );

		expect( id ).toBe( '' );
		expect( mockContext?.notices ).toEqual( [] );
		expect( state.noticesHtml ).toEqual( {} );
	} );

	it( 'reuses the notice that has the same message', () => {
		const { actions } = getRegisteredStore();
		const notice = {
			notice: 'Out of stock.',
			type: 'error' as const,
			dismissible: true,
		};

		const first = actions.addNotice( notice );
		const second = actions.addNotice( notice );

		expect( second ).toBe( first );
		expect( mockContext?.notices ).toHaveLength( 1 );
	} );

	it( 'removes the notice HTML from the state when the notice is removed', () => {
		const { state, actions } = getRegisteredStore();

		const id = actions.addNotice( {
			notice: 'Out of stock.',
			type: 'error',
			dismissible: true,
		} );
		actions.removeNotice( id );

		expect( mockContext?.notices ).toEqual( [] );
		expect( state.noticesHtml ).toEqual( {} );
	} );

	it( 'removes the notice of the element when called with an event', () => {
		const { state, actions } = getRegisteredStore();

		const id = actions.addNotice( {
			notice: 'Out of stock.',
			type: 'error',
			dismissible: true,
		} );
		// The dismiss button runs inside the notice's own context.
		mockContext = {
			...mockContext,
			notice: { id, type: 'error', dismissible: true },
		};
		actions.removeNotice( new Event( 'click' ) as unknown as PointerEvent );

		expect( mockContext.notices ).toEqual( [] );
		expect( state.noticesHtml ).toEqual( {} );
	} );

	it( 'keeps the notices when removing an ID that is not in the list', () => {
		const { state, actions } = getRegisteredStore();

		const id = actions.addNotice( {
			notice: 'Out of stock.',
			type: 'error',
			dismissible: true,
		} );
		actions.removeNotice( 'not-in-the-list' );

		expect( mockContext?.notices ).toEqual( [
			{ id, type: 'error', dismissible: true },
		] );
		expect( state.noticesHtml ).toEqual( { [ id ]: 'Out of stock.' } );
	} );

	it( 'adds notices to the product collection list when there is one', () => {
		const { state, actions } = getRegisteredStore();
		mockProductCollectionContext = { notices: [] };

		const id = actions.addNotice( {
			notice: 'Added to cart.',
			type: 'success',
			dismissible: false,
		} );

		expect( mockProductCollectionContext.notices ).toEqual( [
			{ id, type: 'success', dismissible: false },
		] );
		expect( mockContext?.notices ).toEqual( [] );
		expect( state.noticesHtml[ id ] ).toBe( 'Added to cart.' );
	} );
} );
