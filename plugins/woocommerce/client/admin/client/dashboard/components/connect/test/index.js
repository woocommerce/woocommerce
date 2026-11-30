/**
 * External dependencies
 */
import { render, fireEvent, waitFor } from '@testing-library/react';
import { createElement } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	createReduxStore,
	createRegistry,
	RegistryProvider,
} from '@wordpress/data';
import { onboardingStore } from '@woocommerce/data';
import { mockBrowserLocation } from '@woocommerce/internal-js-tests';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import ConnectedConnect, { Connect } from '../index.js';

jest.mock( '@wordpress/a11y', () => ( {
	speak: jest.fn(),
} ) );

// jsdom cannot navigate, so the tests record redirects and reloads instead.
const setHref = mockBrowserLocation( 'href' );
const reload = mockBrowserLocation( 'reload' );

describe( 'Rendering', () => {
	it( 'should render an abort button when the abort handler is provided', async () => {
		const { container } = render(
			<Connect
				createNotice={ () => {} }
				onAbort={ () => {} }
				requestJetpackAuthUrl={ jest.fn() }
			/>
		);

		const buttons = container.querySelectorAll( 'button' );

		expect( buttons.length ).toBe( 2 );
		expect( buttons[ 1 ].textContent ).toBe( 'Abort' );
	} );
} );

describe( 'Retry', () => {
	it( 'requests a forced authorization URL and redirects when it succeeds', async () => {
		const requestJetpackAuthUrl = jest.fn().mockResolvedValue( {
			success: true,
			url: 'https://jetpack.test/authorize',
		} );
		const onConnect = jest.fn();
		const { getByRole } = render(
			<Connect
				createNotice={ jest.fn() }
				error="Held back after an earlier failure."
				from="woocommerce-services"
				onConnect={ onConnect }
				redirectUrl="https://store.test/wp-admin/admin.php?page=wc-admin"
				requestJetpackAuthUrl={ requestJetpackAuthUrl }
			/>
		);

		fireEvent.click( getByRole( 'button', { name: 'Retry' } ) );

		await waitFor( () =>
			expect( setHref ).toHaveBeenCalledWith(
				'https://jetpack.test/authorize'
			)
		);
		expect( requestJetpackAuthUrl ).toHaveBeenCalledWith( {
			redirectUrl: 'https://store.test/wp-admin/admin.php?page=wc-admin',
			from: 'woocommerce-services',
			force: true,
		} );
		expect( onConnect ).toHaveBeenCalled();
		expect( reload ).not.toHaveBeenCalled();
	} );

	it( 'shows the returned error and stays on the page when the forced request fails', async () => {
		const createNotice = jest.fn();
		const requestJetpackAuthUrl = jest.fn().mockResolvedValue( {
			success: false,
			errors: [ 'The site could not be registered.' ],
			url: 'https://jetpack.test/authorize',
		} );
		const { getByRole } = render(
			<Connect
				createNotice={ createNotice }
				error="Held back after an earlier failure."
				requestJetpackAuthUrl={ requestJetpackAuthUrl }
			/>
		);

		fireEvent.click( getByRole( 'button', { name: 'Retry' } ) );

		await waitFor( () =>
			expect( createNotice ).toHaveBeenCalledWith(
				'error',
				'The site could not be registered.'
			)
		);
		expect( setHref ).not.toHaveBeenCalled();
	} );

	it( 'ignores clicks on Retry while its request is pending', async () => {
		const requestJetpackAuthUrl = jest.fn( () => new Promise( () => {} ) );
		const { getByRole } = render(
			<Connect
				createNotice={ jest.fn() }
				error="Held back after an earlier failure."
				requestJetpackAuthUrl={ requestJetpackAuthUrl }
			/>
		);
		const retry = getByRole( 'button', { name: 'Retry' } );

		fireEvent.click( retry );
		fireEvent.click( retry );

		expect( requestJetpackAuthUrl ).toHaveBeenCalledTimes( 1 );
		// Disabled, but still focusable for keyboard and screen reader users.
		expect( retry ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'tells screen reader users it is connecting while Retry waits', () => {
		const { getByRole } = render(
			<Connect
				createNotice={ jest.fn() }
				error="Held back after an earlier failure."
				requestJetpackAuthUrl={ jest.fn(
					() => new Promise( () => {} )
				) }
			/>
		);

		fireEvent.click( getByRole( 'button', { name: 'Retry' } ) );

		expect( speak ).toHaveBeenCalledWith( 'Connecting to WordPress.com…' );
	} );

	it.each( [
		[ 'no response', undefined ],
		[ 'an empty message', { success: false, errors: [ '' ] } ],
	] )(
		'shows a generic error once when the forced request fails with %s',
		async ( _case, response ) => {
			const createNotice = jest.fn();
			const onError = jest.fn();
			const { getByRole } = render(
				<Connect
					createNotice={ createNotice }
					error="Held back after an earlier failure."
					onError={ onError }
					requestJetpackAuthUrl={ jest
						.fn()
						.mockResolvedValue( response ) }
				/>
			);

			fireEvent.click( getByRole( 'button', { name: 'Retry' } ) );

			await waitFor( () =>
				expect( createNotice ).toHaveBeenCalledWith(
					'error',
					'Error requesting connection URL.'
				)
			);
			expect( onError ).toHaveBeenCalledTimes( 1 );
			expect( setHref ).not.toHaveBeenCalled();
		}
	);

	it.each( [
		[ 'Skip', 'onSkip', 'No thanks' ],
		[ 'Abort', 'onAbort', 'Abort' ],
	] )(
		'does not connect or redirect when the merchant chooses %s while Retry is pending',
		async ( _choice, handlerProp, buttonName ) => {
			let resolveRequest;
			const requestJetpackAuthUrl = jest.fn(
				() =>
					new Promise( ( resolve ) => {
						resolveRequest = resolve;
					} )
			);
			const handler = jest.fn();
			const onConnect = jest.fn();
			const { getByRole } = render(
				<Connect
					createNotice={ jest.fn() }
					error="Held back after an earlier failure."
					onConnect={ onConnect }
					requestJetpackAuthUrl={ requestJetpackAuthUrl }
					{ ...{ [ handlerProp ]: handler } }
				/>
			);
			const retry = getByRole( 'button', { name: 'Retry' } );

			fireEvent.click( retry );
			fireEvent.click( getByRole( 'button', { name: buttonName } ) );
			resolveRequest( {
				success: true,
				url: 'https://jetpack.test/authorize',
			} );

			await waitFor( () =>
				expect( retry ).not.toHaveAttribute( 'aria-disabled', 'true' )
			);
			expect( handler ).toHaveBeenCalledTimes( 1 );
			expect( onConnect ).not.toHaveBeenCalled();
			expect( setHref ).not.toHaveBeenCalled();
		}
	);

	it( 'does not redirect when it unmounts while Retry is pending', async () => {
		let resolveRequest;
		const onConnect = jest.fn();
		const { getByRole, unmount } = render(
			<Connect
				createNotice={ jest.fn() }
				error="Held back after an earlier failure."
				onConnect={ onConnect }
				requestJetpackAuthUrl={ jest.fn(
					() =>
						new Promise( ( resolve ) => {
							resolveRequest = resolve;
						} )
				) }
			/>
		);

		fireEvent.click( getByRole( 'button', { name: 'Retry' } ) );
		unmount();
		await resolveRequest( {
			success: true,
			url: 'https://jetpack.test/authorize',
		} );
		await Promise.resolve();

		expect( onConnect ).not.toHaveBeenCalled();
		expect( setHref ).not.toHaveBeenCalled();
	} );
} );

const createTestRegistry = ( onNotice = () => {} ) => {
	const registry = createRegistry();
	registry.register( onboardingStore );
	// The component sends its notices here; the test only needs the store to exist.
	registry.register(
		createReduxStore( 'core/notices', {
			reducer: ( state = [] ) => state,
			actions: {
				createNotice: ( ...args ) => {
					onNotice( ...args );
					return { type: 'CREATE_NOTICE' };
				},
			},
		} )
	);
	return registry;
};

describe( 'Retry with the onboarding store', () => {
	it( 'sends a new forced request on every click, not the cached result', async () => {
		const forcedPaths = [];
		apiFetch.setFetchHandler( async ( { path } ) => {
			if ( path.includes( 'force=true' ) ) {
				forcedPaths.push( path );
			}
			return {
				success: false,
				errors: [ 'Held back after an earlier failure.' ],
				url: 'https://jetpack.test/authorize',
			};
		} );
		const { findByRole } = render(
			<RegistryProvider value={ createTestRegistry() }>
				<ConnectedConnect redirectUrl="https://store.test/wp-admin/" />
			</RegistryProvider>
		);
		const retry = await findByRole( 'button', { name: 'Retry' } );

		fireEvent.click( retry );
		await waitFor( () => expect( forcedPaths ).toHaveLength( 1 ) );
		await waitFor( () => expect( retry ).not.toHaveClass( 'is-busy' ) );
		fireEvent.click( retry );

		await waitFor( () => expect( forcedPaths ).toHaveLength( 2 ) );
	} );

	it.each( [
		[
			'a held-back registration reports no message',
			// After a 5xx failure the connection package keeps no message, so the response has an empty error.
			async () => ( {
				success: false,
				errors: [ '' ],
				url: 'https://jetpack.test/authorize?scope',
			} ),
		],
		[
			'the request fails outright',
			async () => {
				throw {
					code: 'rest_cookie_invalid_nonce',
					message: 'Expired.',
				};
			},
		],
	] )(
		'offers Retry, not Connect, when %s',
		async ( _case, fetchHandler ) => {
			apiFetch.setFetchHandler( fetchHandler );
			const { findByRole, queryByRole } = render(
				<RegistryProvider value={ createTestRegistry() }>
					<ConnectedConnect redirectUrl="https://store.test/wp-admin/" />
				</RegistryProvider>
			);

			expect(
				await findByRole( 'button', { name: 'Retry' } )
			).toBeInTheDocument();
			expect(
				queryByRole( 'button', { name: 'Connect' } )
			).not.toBeInTheDocument();
		}
	);

	it( 'reports a failed retry once, though its error replaces the cached one', async () => {
		apiFetch.setFetchHandler( async ( { path } ) => ( {
			success: false,
			errors: [
				path.includes( 'force=true' )
					? 'The site could not be registered.'
					: 'Held back after an earlier failure.',
			],
			url: 'https://jetpack.test/authorize',
		} ) );
		const onNotice = jest.fn();
		const onError = jest.fn();
		const { findByRole } = render(
			<RegistryProvider value={ createTestRegistry( onNotice ) }>
				<ConnectedConnect
					onError={ onError }
					redirectUrl="https://store.test/wp-admin/"
				/>
			</RegistryProvider>
		);
		const retry = await findByRole( 'button', { name: 'Retry' } );
		// The failure that rendered Retry is reported on its own.
		await waitFor( () => expect( onError ).toHaveBeenCalledTimes( 1 ) );
		onNotice.mockClear();
		onError.mockClear();

		fireEvent.click( retry );

		await waitFor( () =>
			expect( retry ).not.toHaveAttribute( 'aria-disabled' )
		);
		expect( onNotice.mock.calls ).toEqual( [
			[ 'error', 'The site could not be registered.' ],
		] );
		expect( onError ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'offers Connect, not an error, while the first request is pending', async () => {
		let requested = false;
		apiFetch.setFetchHandler( () => {
			requested = true;
			return new Promise( () => {} );
		} );
		const { getByRole, queryByRole } = render(
			<RegistryProvider value={ createTestRegistry() }>
				<ConnectedConnect redirectUrl="https://store.test/wp-admin/" />
			</RegistryProvider>
		);

		await waitFor( () => expect( requested ).toBe( true ) );
		expect(
			getByRole( 'button', { name: 'Connect' } )
		).toBeInTheDocument();
		expect(
			queryByRole( 'button', { name: 'Retry' } )
		).not.toBeInTheDocument();
	} );

	it( 'keeps Retry busy while a successful retry redirects', async () => {
		apiFetch.setFetchHandler( async ( { path } ) =>
			path.includes( 'force=true' )
				? { success: true, url: 'https://jetpack.test/authorize' }
				: {
						success: false,
						errors: [ 'Held back after an earlier failure.' ],
						url: 'https://jetpack.test/authorize',
					}
		);
		const { findByRole, queryByRole } = render(
			<RegistryProvider value={ createTestRegistry() }>
				<ConnectedConnect redirectUrl="https://store.test/wp-admin/" />
			</RegistryProvider>
		);
		const retry = await findByRole( 'button', { name: 'Retry' } );

		fireEvent.click( retry );

		await waitFor( () =>
			expect( setHref ).toHaveBeenCalledWith(
				'https://jetpack.test/authorize'
			)
		);
		// The success replaces the cached failure; the page must not offer Connect while it navigates.
		expect(
			queryByRole( 'button', { name: 'Connect' } )
		).not.toBeInTheDocument();
		expect( retry ).toHaveAttribute( 'aria-disabled', 'true' );
	} );
} );
