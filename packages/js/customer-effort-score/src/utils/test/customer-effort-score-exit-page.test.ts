/**
 * External dependencies
 */
import { dispatch, resolveSelect, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	addCustomerEffortScoreExitPageListener,
	removeCustomerEffortScoreExitPageListener,
	triggerExitPageCesSurvey,
} from '../customer-effort-score-exit-page';

jest.mock( '@woocommerce/data', () => ( {
	optionsStore: 'options',
} ) );
jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useSelect: jest.fn(),
	dispatch: jest.fn(),
	select: jest.fn(),
	resolveSelect: jest.fn().mockReturnValue( {
		getOption: jest.fn().mockResolvedValue( 'yes' ),
	} ),
} ) );

describe( 'triggerExitPageCesSurvey', () => {
	const addCESSurveyMock = jest.fn();
	beforeEach( () => {
		jest.clearAllMocks();
		( dispatch as jest.Mock ).mockReturnValue( {
			addCesSurvey: addCESSurveyMock,
		} );
	} );

	it( 'should not trigger addCESSurvey if local storage is empty', () => {
		triggerExitPageCesSurvey();
		expect( addCESSurveyMock ).not.toHaveBeenCalled();
	} );

	it( 'should not trigger addCESSurvey if copy does not exist for item, but clear localStorage still', () => {
		window.localStorage.setItem(
			'customer-effort-score-exit-page',
			JSON.stringify( [ 'random-id' ] )
		);
		triggerExitPageCesSurvey();
		expect( addCESSurveyMock ).not.toHaveBeenCalled();
		const list = window.localStorage.getItem(
			'customer-effort-score-exit-page'
		);
		expect( list ).toEqual( '[]' );
	} );

	it( 'should trigger addCESSurvey if copy does exist for item, and clear localStorage still', () => {
		window.localStorage.setItem(
			'customer-effort-score-exit-page',
			JSON.stringify( [ 'new_product' ] )
		);
		triggerExitPageCesSurvey();
		expect( addCESSurveyMock ).toHaveBeenCalled();
		const list = window.localStorage.getItem(
			'customer-effort-score-exit-page'
		);
		expect( list ).toEqual( '[]' );
	} );
} );

describe( 'customerEffortScoreExitPageListener', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		window.localStorage.clear();
		( select as jest.Mock ).mockReturnValue( undefined );
		( resolveSelect as jest.Mock ).mockReturnValue( {
			getOption: jest.fn().mockResolvedValue( 'yes' ),
		} );
	} );

	afterEach( () => {
		removeCustomerEffortScoreExitPageListener( 'settings_change' );
	} );

	it( 'should register pagehide and pageshow instead of unload and save synchronously on pagehide', async () => {
		const addListenerSpy = jest.spyOn( window, 'addEventListener' );

		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => true
		);

		expect( addListenerSpy ).toHaveBeenCalledWith(
			'pagehide',
			expect.any( Function )
		);
		expect( addListenerSpy ).toHaveBeenCalledWith(
			'pageshow',
			expect.any( Function )
		);
		expect( addListenerSpy ).not.toHaveBeenCalledWith(
			'unload',
			expect.any( Function )
		);

		await Promise.resolve();
		await Promise.resolve();

		window.dispatchEvent(
			new Event( 'pagehide' ) as PageTransitionEvent
		);

		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( JSON.stringify( [ 'settings_change' ] ) );

		addListenerSpy.mockRestore();
	} );

	it( 'should remove the page id when restored from bfcache on pageshow', async () => {
		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => true
		);

		await Promise.resolve();
		await Promise.resolve();

		window.dispatchEvent(
			new Event( 'pagehide' ) as PageTransitionEvent
		);
		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( JSON.stringify( [ 'settings_change' ] ) );

		const nonPersistedShow = new Event( 'pageshow' );
		Object.defineProperty( nonPersistedShow, 'persisted', { value: false } );
		window.dispatchEvent( nonPersistedShow );
		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( JSON.stringify( [ 'settings_change' ] ) );

		const persistedShow = new Event( 'pageshow' );
		Object.defineProperty( persistedShow, 'persisted', { value: true } );
		window.dispatchEvent( persistedShow );
		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( '[]' );
	} );

	it( 'should cleanly remove pagehide and pageshow listeners when removed', async () => {
		const removeListenerSpy = jest.spyOn( window, 'removeEventListener' );

		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => true
		);
		await Promise.resolve();
		await Promise.resolve();

		removeCustomerEffortScoreExitPageListener( 'settings_change' );

		expect( removeListenerSpy ).toHaveBeenCalledWith(
			'pagehide',
			expect.any( Function )
		);
		expect( removeListenerSpy ).toHaveBeenCalledWith(
			'pageshow',
			expect.any( Function )
		);

		window.dispatchEvent(
			new Event( 'pagehide' ) as PageTransitionEvent
		);
		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toBeNull();

		removeListenerSpy.mockRestore();
	} );

	it( 'should not throw out of pagehide when localStorage contains malformed JSON', async () => {
		window.localStorage.setItem( 'customer-effort-score-exit-page', '{bad' );

		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => true
		);
		await Promise.resolve();
		await Promise.resolve();

		expect( () => {
			window.dispatchEvent(
				new Event( 'pagehide' ) as PageTransitionEvent
			);
		} ).not.toThrow();
	} );

	it( 'should read updated tracking permission synchronously on pagehide', async () => {
		let liveOption = 'yes';
		( select as jest.Mock ).mockReturnValue( {
			getOption: () => liveOption,
		} );

		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => true
		);
		await Promise.resolve();
		await Promise.resolve();

		liveOption = 'no';
		window.dispatchEvent(
			new Event( 'pagehide' ) as PageTransitionEvent
		);
		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toBeNull();

		( resolveSelect as jest.Mock ).mockReturnValue( {
			getOption: jest.fn().mockResolvedValue( 'no' ),
		} );
		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => true
		);
		await Promise.resolve();
		await Promise.resolve();

		liveOption = 'yes';
		window.dispatchEvent(
			new Event( 'pagehide' ) as PageTransitionEvent
		);
		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( JSON.stringify( [ 'settings_change' ] ) );
	} );

	it( 'should not remove another tab exit entry on bfcache pageshow when this page did not record one', async () => {
		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => false
		);
		await Promise.resolve();
		await Promise.resolve();

		window.dispatchEvent(
			new Event( 'pagehide' ) as PageTransitionEvent
		);
		window.localStorage.setItem(
			'customer-effort-score-exit-page',
			JSON.stringify( [ 'settings_change' ] )
		);

		const persistedShow = new Event( 'pageshow' );
		Object.defineProperty( persistedShow, 'persisted', { value: true } );
		window.dispatchEvent( persistedShow );

		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( JSON.stringify( [ 'settings_change' ] ) );
	} );

	it( 'should not write an exit entry when unresolved permission resolves after persisted pageshow', async () => {
		const resolvers: Array< ( value: string ) => void > = [];
		( resolveSelect as jest.Mock ).mockReturnValue( {
			getOption: jest.fn(
				() =>
					new Promise< string >( ( resolve ) => {
						resolvers.push( resolve );
					} )
			),
		} );

		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => true
		);

		window.dispatchEvent(
			new Event( 'pagehide' ) as PageTransitionEvent
		);

		const persistedShow = new Event( 'pageshow' );
		Object.defineProperty( persistedShow, 'persisted', { value: true } );
		window.dispatchEvent( persistedShow );

		resolvers.forEach( ( resolve ) => resolve( 'yes' ) );
		await Promise.resolve();
		await Promise.resolve();
		await Promise.resolve();

		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toBeNull();
	} );

	it( 'should write and then remove an exit entry when unresolved permission resolves before persisted pageshow', async () => {
		const resolvers: Array< ( value: string ) => void > = [];
		( resolveSelect as jest.Mock ).mockReturnValue( {
			getOption: jest.fn(
				() =>
					new Promise< string >( ( resolve ) => {
						resolvers.push( resolve );
					} )
			),
		} );

		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => true
		);

		window.dispatchEvent(
			new Event( 'pagehide' ) as PageTransitionEvent
		);

		resolvers.forEach( ( resolve ) => resolve( 'yes' ) );
		await Promise.resolve();
		await Promise.resolve();
		await Promise.resolve();

		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( JSON.stringify( [ 'settings_change' ] ) );

		const persistedShow = new Event( 'pageshow' );
		Object.defineProperty( persistedShow, 'persisted', { value: true } );
		window.dispatchEvent( persistedShow );

		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( '[]' );
	} );

	it( 'should keep another tab exit entry on persisted pageshow when unresolved permission resolves after another tab wrote it', async () => {
		const resolvers: Array< ( value: string ) => void > = [];
		( resolveSelect as jest.Mock ).mockReturnValue( {
			getOption: jest.fn(
				() =>
					new Promise< string >( ( resolve ) => {
						resolvers.push( resolve );
					} )
			),
		} );

		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => true
		);

		window.dispatchEvent(
			new Event( 'pagehide' ) as PageTransitionEvent
		);

		window.localStorage.setItem(
			'customer-effort-score-exit-page',
			JSON.stringify( [ 'settings_change' ] )
		);

		resolvers.forEach( ( resolve ) => resolve( 'yes' ) );
		await Promise.resolve();
		await Promise.resolve();
		await Promise.resolve();

		const persistedShow = new Event( 'pageshow' );
		Object.defineProperty( persistedShow, 'persisted', { value: true } );
		window.dispatchEvent( persistedShow );

		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( JSON.stringify( [ 'settings_change' ] ) );
	} );

	it.each( [ false, true ] )(
		'retries failed restore cleanup unless another tab changed the list (changed: %s)',
		async ( changed ) => {
			const key = 'customer-effort-score-exit-page';
			let unsaved = true;
			addCustomerEffortScoreExitPageListener(
				'settings_change',
				() => unsaved
			);
			await Promise.resolve();
			await Promise.resolve();
			window.dispatchEvent( new Event( 'pagehide' ) );
			const entry = JSON.stringify( [ 'settings_change' ] );
			expect( window.localStorage.getItem( key ) ).toBe( entry );

			const spy = jest
				.spyOn( Storage.prototype, 'setItem' )
				.mockImplementationOnce( () => {
					throw new Error( 'Storage blocked' );
				} );
			const show = new Event( 'pageshow' );
			Object.defineProperty( show, 'persisted', { value: true } );
			window.dispatchEvent( show );
			spy.mockRestore();

			if ( changed ) {
				window.dispatchEvent( new StorageEvent( 'storage', { key } ) );
			}
			unsaved = false;
			window.dispatchEvent( new Event( 'pagehide' ) );
			expect( window.localStorage.getItem( key ) ).toBe(
				changed ? entry : '[]'
			);
		}
	);

	it( 'should swallow storage failures on bfcache pageshow and still reset state', async () => {
		addCustomerEffortScoreExitPageListener(
			'settings_change',
			() => true
		);
		await Promise.resolve();
		await Promise.resolve();

		window.dispatchEvent(
			new Event( 'pagehide' ) as PageTransitionEvent
		);
		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( JSON.stringify( [ 'settings_change' ] ) );

		const setItemSpy = jest
			.spyOn( Storage.prototype, 'setItem' )
			.mockImplementationOnce( () => {
				throw new Error( 'Storage blocked' );
			} );

		const persistedShow = new Event( 'pageshow' );
		Object.defineProperty( persistedShow, 'persisted', { value: true } );
		expect( () => {
			window.dispatchEvent( persistedShow );
		} ).not.toThrow();

		setItemSpy.mockRestore();

		window.localStorage.setItem(
			'customer-effort-score-exit-page',
			JSON.stringify( [ 'settings_change' ] )
		);
		window.dispatchEvent( persistedShow );
		expect(
			window.localStorage.getItem( 'customer-effort-score-exit-page' )
		).toEqual( JSON.stringify( [ 'settings_change' ] ) );
	} );
} );
