/**
 * External dependencies
 */
import { dispatch, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	addCustomerEffortScoreExitPageListener,
	getExitPageData,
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

describe( 'exit page listener', () => {
	const pageId = 'product_edit_view';
	const getOption = jest.fn();

	beforeEach( () => {
		( select as jest.Mock ).mockReturnValue( { getOption } );
		getOption.mockReturnValue( 'yes' );
	} );

	afterEach( () => {
		removeCustomerEffortScoreExitPageListener( pageId );
		window.localStorage.clear();
	} );

	it( 'records unsaved changes before pagehide returns', () => {
		addCustomerEffortScoreExitPageListener( pageId, () => true );
		window.dispatchEvent( new Event( 'pagehide' ) );
		expect( getExitPageData() ).toEqual( [ pageId ] );
	} );

	it.each( [ 'no', undefined ] )(
		'skips the exit when tracking is %s at navigation time',
		( tracking ) => {
			addCustomerEffortScoreExitPageListener( pageId, () => true );
			getOption.mockReturnValue( tracking );
			window.dispatchEvent( new Event( 'pagehide' ) );
			expect( getExitPageData() ).toEqual( [] );
		}
	);

	it( 'stops recording exits after removal', () => {
		addCustomerEffortScoreExitPageListener( pageId, () => true );
		removeCustomerEffortScoreExitPageListener( pageId );
		window.dispatchEvent( new Event( 'pagehide' ) );
		expect( getExitPageData() ).toEqual( [] );
	} );

	it( 'uses the latest unsaved state when registered again', () => {
		addCustomerEffortScoreExitPageListener( pageId, () => true );
		addCustomerEffortScoreExitPageListener( pageId, () => false );
		window.dispatchEvent( new Event( 'pagehide' ) );
		expect( getExitPageData() ).toEqual( [] );
	} );

	it( 'keeps an exit that was already queued before navigation', () => {
		window.localStorage.setItem(
			'customer-effort-score-exit-page',
			JSON.stringify( [ pageId ] )
		);
		addCustomerEffortScoreExitPageListener( pageId, () => true );
		window.dispatchEvent(
			new window.PageTransitionEvent( 'pagehide', { persisted: true } )
		);
		window.dispatchEvent(
			new window.PageTransitionEvent( 'pageshow', { persisted: true } )
		);
		expect( getExitPageData() ).toEqual( [ pageId ] );
	} );

	it( 'clears only the pending exit for a restored page', () => {
		window.localStorage.setItem(
			'customer-effort-score-exit-page',
			JSON.stringify( [ 'settings_change' ] )
		);
		addCustomerEffortScoreExitPageListener( pageId, () => true );
		window.dispatchEvent(
			new window.PageTransitionEvent( 'pagehide', { persisted: true } )
		);
		expect( getExitPageData() ).toEqual( [ 'settings_change', pageId ] );
		window.dispatchEvent(
			new window.PageTransitionEvent( 'pageshow', { persisted: true } )
		);
		expect( getExitPageData() ).toEqual( [ 'settings_change' ] );
	} );
} );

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
