/**
 * External dependencies
 */
import { act, render, screen } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { dispatch, useSelect } from '@wordpress/data';
import { createElement } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { store } from '../';
import { withOptionsHydration } from '../with-options-hydration';

jest.mock( '@wordpress/api-fetch', () => jest.fn().mockResolvedValue( {} ) );

const OptionValue = ( { name }: { name: string } ) => {
	const value = useSelect(
		( select ) => select( store ).getOption( name ),
		[ name ]
	);

	return <span>{ String( value ) }</span>;
};

const renderHydrated = ( data: Record< string, unknown >, name: string ) => {
	const Hydrated = withOptionsHydration( data )( () => (
		<OptionValue name={ name } />
	) );
	render( <Hydrated /> );
};

// Lets queued resolvers and the options store's debounced batch fetch run.
const flushFetches = () =>
	act( () => new Promise( ( resolve ) => setTimeout( resolve, 150 ) ) );

describe( 'withOptionsHydration', () => {
	afterEach( () => {
		jest.clearAllMocks();
	} );

	it( 'gives children the preloaded value on first render without fetching it', async () => {
		renderHydrated( { preloaded_option: 'preloaded' }, 'preloaded_option' );

		expect( screen.getByText( 'preloaded' ) ).toBeInTheDocument();
		await flushFetches();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'keeps an option that was already received', async () => {
		const { startResolution, receiveOptions, finishResolution } =
			dispatch( store );
		await startResolution( 'getOption', [ 'received_option' ] );
		await receiveOptions( { received_option: 'received' } );
		await finishResolution( 'getOption', [ 'received_option' ] );

		renderHydrated( { received_option: 'preloaded' }, 'received_option' );

		expect( screen.getByText( 'received' ) ).toBeInTheDocument();
	} );
} );
