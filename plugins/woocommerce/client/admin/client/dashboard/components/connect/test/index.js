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
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import ConnectedConnect, { Connect } from '../index.js';

jest.mock( '@wordpress/a11y', () => ( {
	speak: jest.fn(),
} ) );

// jsdom cannot navigate, so the tests record redirects and reloads instead. This branch has no
// `mockBrowserLocation` helper, so swap `window.location` for a stand-in, as Jest 29's jsdom allows.
const originalLocation = window.location;
const setHref = jest.fn();
const reload = jest.fn();

beforeEach( () => {
	setHref.mockClear();
	reload.mockClear();
	const location = {
		get href() {
			return 'https://store.test/wp-admin/';
		},
		set href( url ) {
			setHref( url );
		},
		reload,
	};
	delete window.location;
	Object.defineProperty( window, 'location', {
		configurable: true,
		get: () => location,
		set: setHref,
	} );
} );

afterEach( () => {
	Object.defineProperty( window, 'location', {
		configurable: true,
		writable: true,
		value: originalLocation,
	} );
} );

const AUTH_URL = 'https://jetpack.test/authorize';
const HELD_BACK = 'Held back after an earlier failure.';
const HELD_BACK_RESPONSE = {
	success: false,
	errors: [ HELD_BACK ],
	url: AUTH_URL,
};

// A request that stays pending until the test settles it.
const pendingRequest = () => {
	let settle;
	const request = jest.fn(
		() =>
			new Promise( ( resolve ) => {
				settle = resolve;
			} )
	);
	return { request, settle: ( value ) => settle( value ) };
};

// The Connect step after the unforced request failed, so it offers Retry.
const renderRetry = ( props ) => {
	const view = render(
		<Connect
			createNotice={ jest.fn() }
			error={ HELD_BACK }
			requestJetpackAuthUrl={ jest.fn() }
			{ ...props }
		/>
	);
	return { ...view, retry: view.getByRole( 'button', { name: 'Retry' } ) };
};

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
		const requestJetpackAuthUrl = jest
			.fn()
			.mockResolvedValue( { success: true, url: AUTH_URL } );
		const onConnect = jest.fn();
		const { retry } = renderRetry( {
			from: 'woocommerce-services',
			onConnect,
			redirectUrl: 'https://store.test/wp-admin/admin.php?page=wc-admin',
			requestJetpackAuthUrl,
		} );

		fireEvent.click( retry );

		await waitFor( () =>
			expect( setHref ).toHaveBeenCalledWith( AUTH_URL )
		);
		expect( requestJetpackAuthUrl ).toHaveBeenCalledWith( {
			redirectUrl: 'https://store.test/wp-admin/admin.php?page=wc-admin',
			from: 'woocommerce-services',
			force: true,
		} );
		expect( onConnect ).toHaveBeenCalled();
		expect( reload ).not.toHaveBeenCalled();
	} );

	it( 'announces it is connecting and ignores further clicks while pending', () => {
		const { request } = pendingRequest();
		const { retry } = renderRetry( { requestJetpackAuthUrl: request } );

		fireEvent.click( retry );
		fireEvent.click( retry );

		expect( request ).toHaveBeenCalledTimes( 1 );
		// Disabled, but still focusable for keyboard and screen reader users.
		expect( retry ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( speak ).toHaveBeenCalledWith( 'Connecting to WordPress.com…' );
	} );

	it.each( [
		[
			'a message',
			{ success: false, errors: [ 'The site could not be registered.' ] },
			'The site could not be registered.',
		],
		[ 'no response', undefined, 'Error requesting connection URL.' ],
		[
			'an empty message',
			{ success: false, errors: [ '' ] },
			'Error requesting connection URL.',
		],
	] )(
		'shows one error and stays on the page when the forced request fails with %s',
		async ( _case, response, message ) => {
			const createNotice = jest.fn();
			const onError = jest.fn();
			const { retry } = renderRetry( {
				createNotice,
				onError,
				requestJetpackAuthUrl: jest.fn().mockResolvedValue( response ),
			} );

			fireEvent.click( retry );

			await waitFor( () =>
				expect( createNotice ).toHaveBeenCalledWith( 'error', message )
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
			const { request, settle } = pendingRequest();
			const handler = jest.fn();
			const onConnect = jest.fn();
			const { retry, getByRole } = renderRetry( {
				onConnect,
				requestJetpackAuthUrl: request,
				[ handlerProp ]: handler,
			} );

			fireEvent.click( retry );
			fireEvent.click( getByRole( 'button', { name: buttonName } ) );
			settle( { success: true, url: AUTH_URL } );

			await waitFor( () =>
				expect( retry ).not.toHaveAttribute( 'aria-disabled', 'true' )
			);
			expect( handler ).toHaveBeenCalledTimes( 1 );
			expect( onConnect ).not.toHaveBeenCalled();
			expect( setHref ).not.toHaveBeenCalled();
		}
	);

	it( 'does not redirect when it unmounts while Retry is pending', async () => {
		const { request, settle } = pendingRequest();
		const onConnect = jest.fn();
		const { retry, unmount } = renderRetry( {
			onConnect,
			requestJetpackAuthUrl: request,
		} );

		fireEvent.click( retry );
		unmount();
		await settle( { success: true, url: AUTH_URL } );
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

const renderConnected = ( props, registry = createTestRegistry() ) =>
	render(
		<RegistryProvider value={ registry }>
			<ConnectedConnect
				redirectUrl="https://store.test/wp-admin/"
				{ ...props }
			/>
		</RegistryProvider>
	);

// Answers the render-time request with a held-back failure and a forced one with `forced`.
const fetchForced =
	( forced ) =>
	async ( { path } ) =>
		path.includes( 'force=true' ) ? forced : HELD_BACK_RESPONSE;

describe( 'Retry with the onboarding store', () => {
	it( 'sends a new forced request on every click, not the cached result', async () => {
		const forcedPaths = [];
		apiFetch.setFetchHandler( async ( { path } ) => {
			if ( path.includes( 'force=true' ) ) {
				forcedPaths.push( path );
			}
			return HELD_BACK_RESPONSE;
		} );
		const { findByRole } = renderConnected();
		const retry = await findByRole( 'button', { name: 'Retry' } );

		fireEvent.click( retry );
		await waitFor( () => expect( forcedPaths ).toHaveLength( 1 ) );
		// The caller passed no `from`, so Retry asks for the same flow the request on render did.
		expect( forcedPaths[ 0 ] ).not.toContain( 'from=' );
		await waitFor( () => expect( retry ).not.toHaveClass( 'is-busy' ) );
		fireEvent.click( retry );

		await waitFor( () => expect( forcedPaths ).toHaveLength( 2 ) );
	} );

	it.each( [
		[
			'a held-back registration reports no message',
			// After a 5xx failure the connection package keeps no message, so the response has an empty error.
			async () => ( { ...HELD_BACK_RESPONSE, errors: [ '' ] } ),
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
			const { findByRole, queryByRole } = renderConnected();

			expect(
				await findByRole( 'button', { name: 'Retry' } )
			).toBeInTheDocument();
			expect(
				queryByRole( 'button', { name: 'Connect' } )
			).not.toBeInTheDocument();
		}
	);

	it( 'reports a failed retry once, though its error replaces the cached one', async () => {
		apiFetch.setFetchHandler(
			fetchForced( {
				...HELD_BACK_RESPONSE,
				errors: [ 'The site could not be registered.' ],
			} )
		);
		const onNotice = jest.fn();
		const onError = jest.fn();
		const { findByRole } = renderConnected(
			{ onError },
			createTestRegistry( onNotice )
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
		const { getByRole, queryByRole } = renderConnected();

		await waitFor( () => expect( requested ).toBe( true ) );
		expect(
			getByRole( 'button', { name: 'Connect' } )
		).toBeInTheDocument();
		expect(
			queryByRole( 'button', { name: 'Retry' } )
		).not.toBeInTheDocument();
	} );

	it( 'keeps Retry busy while a successful retry redirects', async () => {
		apiFetch.setFetchHandler(
			fetchForced( { success: true, url: AUTH_URL } )
		);
		const { findByRole, queryByRole } = renderConnected();
		const retry = await findByRole( 'button', { name: 'Retry' } );

		fireEvent.click( retry );

		await waitFor( () =>
			expect( setHref ).toHaveBeenCalledWith( AUTH_URL )
		);
		// The success replaces the cached failure; the page must not offer Connect while it navigates.
		expect(
			queryByRole( 'button', { name: 'Connect' } )
		).not.toBeInTheDocument();
		expect( retry ).toHaveAttribute( 'aria-disabled', 'true' );
	} );
} );
