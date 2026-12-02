/**
 * External dependencies
 */
import { render, screen, act } from '@testing-library/react';
import { addFilter, removeFilter } from '@wordpress/hooks';
import { recordPageView } from '@woocommerce/tracks';
import * as navigation from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import { PAGES_FILTER } from '../controller';
import { _Layout as Layout } from '../index';
import { NoMatch } from '../NoMatch';

// Backs useUser(), which _Layout uses to decide which pages the current user
// can open.
const mockedGetCurrentUser = jest.fn().mockReturnValue( {
	id: 1,
	is_super_admin: true,
} );

jest.mock( '@wordpress/data', () => {
	const actual = jest.requireActual( '@wordpress/data' );
	return {
		...actual,
		useSelect: jest.fn().mockImplementation( ( callback ) => {
			const selector = {
				getActivePlugins: jest.fn().mockReturnValue( [] ),
				isJetpackConnected: jest.fn().mockReturnValue( false ),
				getInstalledPlugins: jest.fn().mockReturnValue( [] ),
				isResolving: jest.fn().mockReturnValue( false ),
				hasFinishedResolution: jest.fn().mockReturnValue( true ),
				getCurrentUser: ( ...args ) => mockedGetCurrentUser( ...args ),
				getOption: jest.fn().mockReturnValue( 'wc-admin' ),
				getNotices: jest.fn().mockReturnValue( [] ),
				getNotes: jest.fn().mockReturnValue( [] ),
				hasStartedResolution: jest.fn().mockReturnValue( true ),
			};
			return callback( () => selector );
		} ),
	};
} );

jest.mock( '@woocommerce/data', () => {
	const originalModule = jest.requireActual( '@woocommerce/data' );
	return {
		...originalModule,
		useUserPreferences: jest.fn().mockReturnValue( {} ),
	};
} );

jest.mock( '@woocommerce/customer-effort-score', () => ( {
	CustomerEffortScoreModalContainer: () => null,
	triggerExitPageCesSurvey: jest.fn(),
} ) );

jest.mock( '@woocommerce/components', () => ( {
	...jest.requireActual( '@woocommerce/components' ),
	Spinner: jest.fn( () => <div>spinner</div> ),
} ) );

jest.mock( '~/activity-panel', () => null );

jest.mock( '~/utils/admin-settings', () => {
	const adminSetting = jest.requireActual( '~/utils/admin-settings' );
	return {
		...adminSetting,
		getAdminSetting: jest.fn().mockImplementation( ( name, ...args ) => {
			if ( name === 'woocommerceTranslation' ) {
				return 'WooCommerce';
			}
			return adminSetting.getAdminSetting( name, ...args );
		} ),
	};
} );

jest.mock( '@woocommerce/navigation', () => ( {
	...jest.requireActual( '@woocommerce/navigation' ),
	getHistory: jest.fn(),
} ) );

const mockedGetHistory = navigation.getHistory;

describe( 'Layout', () => {
	beforeEach( () => {
		jest.spyOn( window, 'wpNavMenuClassChange' ).mockImplementation(
			jest.fn()
		);
		jest.useFakeTimers();
		jest.clearAllMocks();
		mockedGetCurrentUser.mockReturnValue( { id: 1, is_super_admin: true } );
	} );

	afterEach( () => {
		jest.useRealTimers();
		jest.clearAllTimers();
	} );

	function mockPath( pathname ) {
		const historyMock = {
			listen: jest.fn().mockImplementation( () => jest.fn() ),
			location: { pathname },
		};
		mockedGetHistory.mockReturnValue( historyMock );
	}

	it( 'should call recordPageView with correct parameters', () => {
		mockPath( '/analytics/overview' );
		render( <Layout /> );
		expect( recordPageView ).toHaveBeenCalledWith( 'analytics_overview', {
			jetpack_active: false,
			jetpack_connected: false,
			jetpack_installed: false,
		} );
	} );

	describe( 'NoMatch', () => {
		const message =
			'We couldn’t find that page. Check the address for a typo.';

		it( 'should render a loading spinner first and then the error message after the delay', () => {
			mockPath( '/incorrect-path' );
			render( <Layout /> );

			expect( screen.getByText( 'spinner' ) ).toBeInTheDocument();
			expect( screen.queryByText( message ) ).not.toBeInTheDocument();

			act( () => {
				jest.runOnlyPendingTimers();
			} );

			expect( screen.queryByText( 'spinner' ) ).not.toBeInTheDocument();
			expect(
				screen.getByRole( 'heading', { name: 'Page not found' } )
			).toBeInTheDocument();
			expect( screen.getByText( message ) ).toBeInTheDocument();
		} );

		it( 'should show an access denied message right away when the path matches a real page the user cannot access', () => {
			// /setup-wizard is a real, always-registered page requiring the
			// manage_woocommerce capability - simulate a user without it.
			mockedGetCurrentUser.mockReturnValue( {
				id: 2,
				is_super_admin: false,
				capabilities: {},
			} );
			mockPath( '/setup-wizard' );
			render( <Layout /> );

			// The page is known to exist, so there's no delay to wait out.
			expect( screen.queryByText( 'spinner' ) ).not.toBeInTheDocument();
			expect(
				screen.getByRole( 'heading', { name: 'Access denied' } )
			).toBeInTheDocument();
			expect(
				screen.getByText(
					'You do not have permission to view this page. Ask a site administrator for help.'
				)
			).toBeInTheDocument();
			expect( screen.queryByText( message ) ).not.toBeInTheDocument();
		} );

		it( 'should keep a registered page loading until the current user resolves, not fall through to not found', () => {
			mockedGetCurrentUser.mockReturnValue( undefined );
			mockPath( '/setup-wizard' );
			const { rerender } = render( <Layout /> );

			// Well past the catch-all's 3-second delay.
			act( () => {
				jest.advanceTimersByTime( 5000 );
			} );

			expect( screen.getByText( 'spinner' ) ).toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', { name: 'Page not found' } )
			).not.toBeInTheDocument();
			expect( screen.queryByText( message ) ).not.toBeInTheDocument();

			// Once the user loads without the capability, they're denied.
			mockedGetCurrentUser.mockReturnValue( {
				id: 2,
				is_super_admin: false,
				capabilities: {},
			} );
			rerender( <Layout /> );

			expect(
				screen.getByRole( 'heading', { name: 'Access denied' } )
			).toBeInTheDocument();
		} );

		it( 'should keep a registered page loading while the current user is an unresolved empty record', () => {
			// core-data's current user is `{}` until it resolves.
			mockedGetCurrentUser.mockReturnValue( {} );
			mockPath( '/setup-wizard' );
			render( <Layout /> );

			act( () => {
				jest.advanceTimersByTime( 5000 );
			} );

			expect( screen.getByText( 'spinner' ) ).toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', { name: 'Access denied' } )
			).not.toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', { name: 'Page not found' } )
			).not.toBeInTheDocument();
		} );

		it( 'should let an open page win over a denied page whose pattern differs only by parameter name', () => {
			const namespace = `woocommerce/woocommerce/test_${ PAGES_FILTER }`;
			mockedGetCurrentUser.mockReturnValue( {
				id: 2,
				is_super_admin: false,
				capabilities: {},
			} );
			// The denied page is registered first, so it would win a tie.
			addFilter( PAGES_FILTER, namespace, ( pages ) => [
				{
					breadcrumbs: [ 'Denied' ],
					container: () => <button>Denied page</button>,
					path: '/test/item/:slug',
					capability: 'manage_test_items',
				},
				{
					breadcrumbs: [ 'Open' ],
					container: () => <button>Open page</button>,
					path: '/test/item/:id',
				},
				...pages,
			] );

			mockPath( '/test/item/42' );
			render( <Layout /> );

			expect(
				screen.getByRole( 'button', { name: 'Open page' } )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', { name: 'Access denied' } )
			).not.toBeInTheDocument();

			removeFilter( PAGES_FILTER, namespace );
		} );

		it( 'should deny a path that only matches pages the user cannot open, rather than report it as not found', () => {
			const namespace = `woocommerce/woocommerce/test_${ PAGES_FILTER }`;
			mockedGetCurrentUser.mockReturnValue( {
				id: 2,
				is_super_admin: false,
				capabilities: {},
			} );
			addFilter( PAGES_FILTER, namespace, ( pages ) => [
				...pages,
				{
					breadcrumbs: [ 'Denied' ],
					container: () => <button>Denied page</button>,
					path: '/test/secret/:slug',
					capability: 'manage_test_items',
				},
			] );

			mockPath( '/test/secret/42' );
			render( <Layout /> );

			expect(
				screen.getByRole( 'heading', { name: 'Access denied' } )
			).toBeInTheDocument();
			expect( screen.queryByText( message ) ).not.toBeInTheDocument();

			removeFilter( PAGES_FILTER, namespace );
		} );

		it( 'should still show a not found message for an unmatched path even when the user lacks other capabilities', () => {
			mockedGetCurrentUser.mockReturnValue( {
				id: 2,
				is_super_admin: false,
				capabilities: {},
			} );
			mockPath( '/this-path-matches-nothing' );
			render( <Layout /> );

			act( () => {
				jest.runOnlyPendingTimers();
			} );

			expect(
				screen.getByRole( 'heading', { name: 'Page not found' } )
			).toBeInTheDocument();
			expect( screen.getByText( message ) ).toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', { name: 'Access denied' } )
			).not.toBeInTheDocument();
		} );

		it( 'should render the page added after the initial filter has been run, not show the error message', () => {
			const namespace = `woocommerce/woocommerce/test_${ PAGES_FILTER }`;
			const path = '/test/greeting';

			mockPath( path );
			render( <Layout /> );

			expect( screen.getByText( 'spinner' ) ).toBeInTheDocument();
			expect( screen.queryByText( message ) ).not.toBeInTheDocument();
			expect(
				screen.queryByRole( 'button', { name: 'Greet' } )
			).not.toBeInTheDocument();

			act( () => {
				addFilter( PAGES_FILTER, namespace, ( pages ) => {
					return [
						...pages,
						{
							breadcrumbs: [ 'Greeting' ],
							container: () => <button>Greet</button>,
							path,
						},
					];
				} );
			} );

			expect( screen.queryByText( 'spinner' ) ).not.toBeInTheDocument();
			expect( screen.queryByText( message ) ).not.toBeInTheDocument();
			expect(
				screen.getByRole( 'button', { name: 'Greet' } )
			).toBeInTheDocument();

			// Clean up the filter as filters are working globally.
			removeFilter( PAGES_FILTER, namespace );
		} );

		it( 'should still render pages registered after a NoMatch screen unmounts', () => {
			const namespace = `woocommerce/woocommerce/test_${ PAGES_FILTER }`;
			const path = '/test/late-greeting';

			mockPath( path );
			const { rerender } = render(
				<>
					<Layout />
					<NoMatch />
				</>
			);

			// Unmounting NoMatch must not tear down the layout's listener
			// for pages registered later.
			rerender( <Layout /> );

			act( () => {
				addFilter( PAGES_FILTER, namespace, ( pages ) => {
					return [
						...pages,
						{
							breadcrumbs: [ 'Late greeting' ],
							container: () => <button>Greet late</button>,
							path,
						},
					];
				} );
			} );

			expect(
				screen.getByRole( 'button', { name: 'Greet late' } )
			).toBeInTheDocument();

			removeFilter( PAGES_FILTER, namespace );
		} );
	} );

	describe( 'Pages added through the pages filter', () => {
		const namespace = `woocommerce/woocommerce/test_ext_${ PAGES_FILTER }`;
		const ExtensionPage = ( { params, path } ) => (
			<p>{ `params=${ JSON.stringify( params ) } path=${ path }` }</p>
		);

		beforeEach( () => {
			addFilter( PAGES_FILTER, namespace, ( pages ) => [
				...pages,
				{
					breadcrumbs: [ 'Extension item' ],
					container: ExtensionPage,
					path: '/test-ext/:id',
				},
				{
					breadcrumbs: [ 'Extension section' ],
					container: ExtensionPage,
					path: '/test-ext-section/*',
				},
			] );
		} );

		afterEach( () => {
			removeFilter( PAGES_FILTER, namespace );
		} );

		it.each( [
			[ '/test-ext/42', 'params={"id":"42"} path=/test-ext/42' ],
			[
				'/test-ext-section/a/b',
				'params={"*":"a/b"} path=/test-ext-section/a/b',
			],
			[
				'/test-ext/hello%20world',
				'params={"id":"hello world"} path=/test-ext/hello%20world',
			],
		] )(
			'should render %s with its params and path',
			( pathname, expected ) => {
				mockPath( pathname );
				render( <Layout /> );

				expect( screen.getByText( expected ) ).toBeInTheDocument();
			}
		);
	} );
} );
