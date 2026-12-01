/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { useRecommendedChannels } from '../useRecommendedChannels';
import { STORE_KEY } from '../../data-multichannel/constants';

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useSelect: jest.fn(),
} ) );
jest.mock( '~/utils/admin-settings', () => ( {
	getAdminSetting: () => ( { canInstallPlugins: true } ),
} ) );

const recommendations = [ 'first', 'second', 'third' ].map( ( product ) => ( {
	product,
} ) );
let activePlugins: string[];

beforeEach( () => {
	activePlugins = [];
	( useSelect as jest.Mock ).mockImplementation( ( callback ) =>
		callback( ( store: unknown ) =>
			store === STORE_KEY
				? {
						getRecommendedChannels: () => ( {
							data: recommendations,
						} ),
						hasFinishedResolution: () => true,
					}
				: { getActivePlugins: () => activePlugins }
		)
	);
} );

it.each( [ 'first', 'second' ] )(
	'preserves the position of %s during activation and removes it after refresh',
	async ( product ) => {
		const { result, rerender } = renderHook(
			( { pending } ) => useRecommendedChannels( pending ),
			{ initialProps: { pending: [] as string[] } }
		);
		expect( result.current.data ).toEqual( recommendations );
		rerender( { pending: [ product ] } );
		activePlugins = [ product ];
		rerender( { pending: [ product ] } );
		expect( result.current.data ).toEqual( recommendations );
		rerender( { pending: [] } );
		expect( result.current.data ).toEqual(
			recommendations.filter( ( channel ) => channel.product !== product )
		);
	}
);

it( 'preserves feed order when concurrent activations finish in reverse order', () => {
	const { result, rerender } = renderHook(
		( { pending } ) => useRecommendedChannels( pending ),
		{ initialProps: { pending: [ 'second', 'first' ] } }
	);
	activePlugins = [ 'first', 'second' ];
	rerender( { pending: [ 'second', 'first' ] } );
	expect( result.current.data ).toEqual( recommendations );
	rerender( { pending: [ 'first' ] } );
	expect( result.current.data ).toEqual( [
		recommendations[ 0 ],
		recommendations[ 2 ],
	] );
	rerender( { pending: [] } );
	expect( result.current.data ).toEqual( [ recommendations[ 2 ] ] );
} );

it( 'continues to hide active plugins for consumers without pending activations', () => {
	activePlugins = [ 'first' ];
	const { result } = renderHook( () => useRecommendedChannels() );
	expect( result.current.data ).toEqual( recommendations.slice( 1 ) );
} );
