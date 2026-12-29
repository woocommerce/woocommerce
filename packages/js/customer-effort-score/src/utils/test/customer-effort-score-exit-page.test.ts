/**
 * External dependencies
 */
import { dispatch, resolveSelect } from '@wordpress/data';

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
} );
