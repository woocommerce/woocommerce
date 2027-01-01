/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { getQuery } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import variations from '../variations';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( '@woocommerce/navigation', () => ( {
	getQuery: jest.fn( () => ( {} ) ),
} ) );

describe( 'variations autocompleter', () => {
	const hadWcSettings = 'wcSettings' in window;
	const originalWcSettings = window.wcSettings;
	const variation = {
		id: 1,
		name: 'T-shirt',
		attributes: [ { option: 'Red' }, { option: 'Large' } ],
		sku: 'TSHIRT-RED-LARGE',
	};

	afterEach( () => {
		if ( hadWcSettings ) {
			window.wcSettings = originalWcSettings;
		} else {
			delete window.wcSettings;
		}
	} );

	it( 'uses the default separator when wcSettings is unavailable', () => {
		delete window.wcSettings;

		expect( variations.getOptionKeywords( variation ) ).toEqual( [
			'T-shirt - Red, Large',
			'TSHIRT-RED-LARGE',
		] );
	} );

	it( 'uses the separator configured in wcSettings', () => {
		window.wcSettings = {
			variationTitleAttributesSeparator: ' | ',
			countries: {},
		};

		expect( variations.getOptionKeywords( variation ) ).toEqual( [
			'T-shirt | Red, Large',
			'TSHIRT-RED-LARGE',
		] );
	} );
} );

describe( 'variations autocompleter options', () => {
	const mockedApiFetch = apiFetch as unknown as jest.Mock;
	const mockedGetQuery = getQuery as jest.Mock;

	beforeEach( () => {
		mockedApiFetch.mockReset();
		mockedApiFetch.mockResolvedValue( [] );
	} );

	afterEach( () => {
		mockedGetQuery.mockReturnValue( {} );
	} );

	it( "searches a single product's variations", () => {
		mockedGetQuery.mockReturnValue( { products: '42' } );

		variations.options( 'red' );

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: expect.stringMatching(
				/^\/wc-analytics\/products\/42\/variations\?search=red&/
			),
		} );
	} );

	it.each( [
		[ 'a path traversal', 'x/../../../wp/v2/settings' ],
		[ 'a method override', '10?_method=POST&title=x' ],
		[ 'a list of IDs', '1,2' ],
		[ 'a trailing newline', '42\n' ],
		[ 'a fullwidth digit', '\uFF14\uFF12' ],
		[ 'an array of IDs', [ '1', '2' ] ],
		[ 'a non-numeric string', 'abc' ],
		[ 'an empty string', '' ],
		[ 'no value', undefined ],
	] )( 'searches all variations when products is %s', ( _, products ) => {
		mockedGetQuery.mockReturnValue( { products } );

		variations.options( 'red' );

		expect( mockedApiFetch ).toHaveBeenCalledWith( {
			path: expect.stringMatching(
				/^\/wc-analytics\/variations\?search=red&/
			),
		} );
	} );
} );
