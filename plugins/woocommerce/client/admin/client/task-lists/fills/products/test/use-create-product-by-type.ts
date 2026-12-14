/**
 * External dependencies
 */
import { act, renderHook } from '@testing-library/react';
import { useDispatch } from '@wordpress/data';
import { navigateTo, parseAdminUrl } from '@woocommerce/navigation';
import { getAdminLink } from '@woocommerce/settings';

/**
 * Internal dependencies
 */
import { useCreateProductByType } from '../use-create-product-by-type';
import { productTypes } from '../constants';
import { createNoticesFromResponse } from '../../../../lib/notices';

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useDispatch: jest.fn(),
} ) );

jest.mock( '@woocommerce/navigation', () => ( {
	...jest.requireActual( '@woocommerce/navigation' ),
	navigateTo: jest.fn(),
} ) );

jest.mock( '../../../../lib/notices', () => ( {
	createNoticesFromResponse: jest.fn(),
} ) );

describe( 'useCreateProductByType', () => {
	const productTypeKeys = productTypes.map( ( { key } ) => key );

	beforeEach( () => {
		jest.clearAllMocks();
	} );

	// Keep in sync with the CSV templates in
	// plugins/woocommerce/src/Admin/API/Templates/{key}_product.csv.
	it( 'should offer exactly the product types that have a template CSV', () => {
		expect( [ ...productTypeKeys ].sort() ).toEqual( [
			'digital',
			'external',
			'grouped',
			'physical',
			'variable',
		] );
	} );

	it.each( productTypeKeys )(
		'should create the %s product from its template and open it in the editor',
		async ( type ) => {
			const createProductFromTemplate = jest
				.fn()
				.mockResolvedValue( { id: 42 } );
			( useDispatch as jest.Mock ).mockReturnValue( {
				createProductFromTemplate,
			} );
			const { result } = renderHook( () => useCreateProductByType() );

			await act( () => result.current.createProductByType( type ) );

			expect( createProductFromTemplate ).toHaveBeenCalledTimes( 1 );
			expect( createProductFromTemplate ).toHaveBeenCalledWith(
				{ template_name: type, status: 'draft' },
				{ _fields: [ 'id' ] }
			);

			expect( navigateTo ).toHaveBeenCalledTimes( 1 );
			const { url } = ( navigateTo as jest.Mock ).mock.calls[ 0 ][ 0 ];
			const { origin, pathname, searchParams } = parseAdminUrl( url );
			expect( origin + pathname ).toBe( getAdminLink( 'post.php' ) );
			expect( Array.from( searchParams ).sort() ).toEqual( [
				[ 'action', 'edit' ],
				[ 'post', '42' ],
				[ 'tutorial', 'true' ],
				[ 'tutorial_type', type ],
				[ 'wc_onboarding_active_task', 'products' ],
			] );
		}
	);

	it( 'should stay busy after navigating to the editor', async () => {
		( useDispatch as jest.Mock ).mockReturnValue( {
			createProductFromTemplate: jest.fn().mockResolvedValue( { id: 7 } ),
		} );
		const { result } = renderHook( () => useCreateProductByType() );

		await act( () => result.current.createProductByType( 'physical' ) );

		expect( navigateTo ).toHaveBeenCalledWith( {
			url: expect.stringContaining( 'post.php?post=7&action=edit' ),
		} );
		expect( result.current.requestingType ).toBe( 'physical' );
	} );

	it( 'should clear the busy state when the page is restored from the back/forward cache', async () => {
		( useDispatch as jest.Mock ).mockReturnValue( {
			createProductFromTemplate: jest.fn().mockResolvedValue( { id: 7 } ),
		} );
		const { result } = renderHook( () => useCreateProductByType() );
		await act( () => result.current.createProductByType( 'physical' ) );

		const pageShow = new Event( 'pageshow' );
		Object.defineProperty( pageShow, 'persisted', { value: true } );
		act( () => {
			window.dispatchEvent( pageShow );
		} );

		expect( result.current.requestingType ).toBeNull();
	} );

	it( 'should clear the busy state when the request fails', async () => {
		( useDispatch as jest.Mock ).mockReturnValue( {
			createProductFromTemplate: jest
				.fn()
				.mockRejectedValue( new Error( 'failed' ) ),
		} );
		const { result } = renderHook( () => useCreateProductByType() );

		await act( () => result.current.createProductByType( 'physical' ) );

		expect( result.current.requestingType ).toBeNull();
		expect( createNoticesFromResponse ).toHaveBeenCalled();
	} );
} );
