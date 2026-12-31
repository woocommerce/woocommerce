/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { useRegisteredChannels } from '../useRegisteredChannels';

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );

it( 'preserves the optional Learn more URL separately from setup and manage destinations', () => {
	( useDispatch as jest.Mock ).mockReturnValue( {
		invalidateResolution: jest.fn(),
	} );
	( useSelect as jest.Mock ).mockImplementation( ( callback ) =>
		callback( () => ( {
			hasFinishedResolution: () => true,
			getRegisteredChannels: () => ( {
				data: [
					{
						slug: 'example-tool',
						settings_url: '/wp-admin/admin.php?page=example-tool',
						learn_more_url: 'https://example.com/learn?a=1&b=2',
					},
				],
			} ),
		} ) )
	);

	const { result } = renderHook( () => useRegisteredChannels() );

	expect( result.current.data?.[ 0 ] ).toEqual(
		expect.objectContaining( {
			learnMoreUrl: 'https://example.com/learn?a=1&b=2',
			setupUrl: '/wp-admin/admin.php?page=example-tool',
			manageUrl: '/wp-admin/admin.php?page=example-tool',
		} )
	);
} );
