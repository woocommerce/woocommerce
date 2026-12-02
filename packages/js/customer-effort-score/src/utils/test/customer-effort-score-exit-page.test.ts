/**
 * External dependencies
 */
import { dispatch, resolveSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	addCustomerEffortScoreExitPageListener,
	getExitPageData,
	triggerExitPageCesSurvey,
} from '../customer-effort-score-exit-page';

const mockGetOption = jest.fn().mockResolvedValue( 'yes' );

jest.mock( '@woocommerce/data', () => ( {
	optionsStore: 'options',
} ) );
jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useSelect: jest.fn(),
	dispatch: jest.fn(),
	resolveSelect: jest.fn( () => ( { getOption: mockGetOption } ) ),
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

describe( 'addCustomerEffortScoreExitPageListener', () => {
	const leavePage = async () => {
		window.dispatchEvent( new Event( 'unload' ) );
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	};

	afterEach( () => {
		jest.clearAllMocks();
		delete ( window as { wcTracks?: unknown } ).wcTracks;
		window.localStorage.clear();
	} );

	it( 'uses the tracking state printed on the page instead of requesting the option', async () => {
		( window as { wcTracks?: unknown } ).wcTracks = { isEnabled: true };

		addCustomerEffortScoreExitPageListener( 'printed_state', () => true );
		await leavePage();

		expect( mockGetOption ).not.toHaveBeenCalled();
		expect( getExitPageData() ).toContain( 'printed_state' );
	} );

	it( 'falls back to the tracking option when the page does not print the state', async () => {
		addCustomerEffortScoreExitPageListener( 'option_state', () => true );
		await leavePage();

		expect( resolveSelect ).toHaveBeenCalled();
		expect( getExitPageData() ).toContain( 'option_state' );
	} );
} );
