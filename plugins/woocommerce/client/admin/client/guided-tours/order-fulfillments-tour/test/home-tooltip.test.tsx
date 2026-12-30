/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';
import { useUserPreferences } from '@woocommerce/data';
import { navigateTo } from '@woocommerce/navigation';
import { recordEvent } from '@woocommerce/tracks';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { OrderFulfillmentsHomeTooltip } from '../home-tooltip';

jest.mock( '@woocommerce/data', () => ( {
	activityPanelStore: 'activity-panel',
	useUserPreferences: jest.fn(),
} ) );

jest.mock( '@woocommerce/navigation', () => ( {
	navigateTo: jest.fn(),
} ) );

jest.mock( '@woocommerce/tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useSelect: jest.fn(),
} ) );

type MockTourConfig = {
	steps: Array< { referenceElements: { desktop: string } } >;
	closeHandler: ( steps: unknown[], index: number, source: string ) => void;
	options: { callbacks: { onMinimize: () => void } };
};

let mockConfig: MockTourConfig | undefined;

jest.mock( '@woocommerce/components', () => ( {
	TourKit: ( { config }: { config: MockTourConfig } ) => {
		mockConfig = config;
		const close = ( source: string ) => () =>
			config.closeHandler( config.steps, 0, source );
		return (
			<div>
				<h2>Tooltip</h2>
				<button onClick={ close( 'done-btn' ) }>Get started</button>
				<button onClick={ close( 'skip-btn' ) }>Maybe later</button>
				<button onClick={ close( 'close-btn' ) }>Close</button>
				<button onClick={ config.options.callbacks.onMinimize }>
					Escape
				</button>
			</div>
		);
	},
} ) );

const NOW = 1767000000000;
const WEEK = 7 * 24 * 60 * 60 * 1000;
const HPOS_LINK = 'admin.php?page=wc-orders';
const LEGACY_LINK = 'edit.php?post_type=shop_order';

const updateUserPreferences = jest.fn();
const getActivityPanelCounts = jest.fn();

const mockPreferences = ( preferences = {}, isRequesting = false ) => {
	( useUserPreferences as jest.Mock ).mockReturnValue( {
		updateUserPreferences,
		isRequesting,
		order_fulfillments_tour_shown: '',
		order_fulfillments_tour_snoozed_until: '',
		...preferences,
	} );
};

const VISIBLE = { width: 160, right: 160, bottom: 200 } as DOMRect;
const FOLDED = { width: 160, right: 160, bottom: -900 } as DOMRect;
const HIDDEN = { width: 0, right: 0, bottom: 0 } as DOMRect;

const addMenu = ( link: string, linkRect = VISIBLE, menuRect = VISIBLE ) => {
	const menu = document.createElement( 'ul' );
	menu.innerHTML = `<li id="toplevel_page_woocommerce">
		<a href="admin.php?page=wc-admin">WooCommerce</a>
		<ul><li>${ link && `<a href="${ link }">Orders</a>` }</li></ul>
	</li>`;
	document.body.appendChild( menu );
	const [ menuLink, ordersLink ] = menu.querySelectorAll( 'a' );
	menuLink.getBoundingClientRect = () => menuRect;
	if ( ordersLink ) {
		ordersLink.getBoundingClientRect = () => linkRect;
	}
};

describe( 'OrderFulfillmentsHomeTooltip', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		jest.spyOn( Date, 'now' ).mockReturnValue( NOW );
		document.body.innerHTML = '';
		mockConfig = undefined;
		mockPreferences();
		getActivityPanelCounts.mockReturnValue( {
			orders_to_fulfill_count: 2,
		} );
		( useSelect as jest.Mock ).mockImplementation( ( mapSelect ) =>
			mapSelect( () => ( { getActivityPanelCounts } ) )
		);
	} );

	afterEach( () => {
		jest.restoreAllMocks();
	} );

	it.each( [
		[ 'orders table', HPOS_LINK ],
		[ 'legacy posts table', LEGACY_LINK ],
	] )( 'points at the Orders menu item of the %s', ( _case, link ) => {
		addMenu( link );
		render( <OrderFulfillmentsHomeTooltip /> );

		const target = mockConfig?.steps[ 0 ].referenceElements.desktop ?? '';
		expect( document.querySelector( target ) ).toHaveTextContent(
			'Orders'
		);
		expect( document.querySelector( target )?.tagName ).toBe( 'A' );
		expect( recordEvent ).toHaveBeenCalledTimes( 1 );
		expect( recordEvent ).toHaveBeenCalledWith(
			'fulfillment_tour_invite_viewed'
		);
	} );

	it( 'points at the WooCommerce icon when the menu is folded', () => {
		addMenu( HPOS_LINK, FOLDED );
		render( <OrderFulfillmentsHomeTooltip /> );

		expect( mockConfig?.steps[ 0 ].referenceElements.desktop ).toBe(
			'#toplevel_page_woocommerce > a'
		);

		fireEvent.click( screen.getByText( 'Close' ) );
		expect( screen.getByText( 'WooCommerce' ) ).toHaveFocus();
	} );

	it.each( [
		[ 'the menu is hidden', HPOS_LINK, HIDDEN, HIDDEN ],
		[ 'there is no Orders menu item', '', HIDDEN, VISIBLE ],
	] )( 'does not show when %s', ( _case, link, linkRect, menuRect ) => {
		addMenu( link, linkRect, menuRect );
		render( <OrderFulfillmentsHomeTooltip /> );

		expect( screen.queryByText( 'Tooltip' ) ).not.toBeInTheDocument();
		expect( recordEvent ).not.toHaveBeenCalled();
	} );

	it.each( [
		[
			'fulfillments are off',
			{ order_fulfillments_tour_shown: undefined },
			false,
		],
		[
			'the tour was seen',
			{ order_fulfillments_tour_shown: 'yes' },
			false,
		],
		[
			'it was postponed',
			{ order_fulfillments_tour_snoozed_until: NOW + 1 },
			false,
		],
		[ 'the preferences are loading', {}, true ],
	] )(
		'does not show or count orders when %s',
		( _case, preferences, isRequesting ) => {
			mockPreferences( preferences, isRequesting );
			addMenu( HPOS_LINK );
			render( <OrderFulfillmentsHomeTooltip /> );

			expect( screen.queryByText( 'Tooltip' ) ).not.toBeInTheDocument();
			expect( getActivityPanelCounts ).not.toHaveBeenCalled();
		}
	);

	it.each( [
		[ 'none are left', { orders_to_fulfill_count: 0 } ],
		[ 'the count failed', { orders_to_fulfill_count: null } ],
		[ 'the count is loading', undefined ],
	] )( 'does not show when %s', ( _case, counts ) => {
		getActivityPanelCounts.mockReturnValue( counts );
		addMenu( HPOS_LINK );
		render( <OrderFulfillmentsHomeTooltip /> );

		expect( screen.queryByText( 'Tooltip' ) ).not.toBeInTheDocument();
	} );

	it( 'comes back when the week is over', () => {
		mockPreferences( { order_fulfillments_tour_snoozed_until: NOW - 1 } );
		addMenu( HPOS_LINK );
		render( <OrderFulfillmentsHomeTooltip /> );

		expect( screen.getByText( 'Tooltip' ) ).toBeInTheDocument();
	} );

	it( 'opens the orders list and asks for the tour on "Get started"', () => {
		addMenu( HPOS_LINK );
		render( <OrderFulfillmentsHomeTooltip /> );
		fireEvent.click( screen.getByText( 'Get started' ) );

		expect( navigateTo ).toHaveBeenCalledWith( {
			url: expect.stringMatching(
				/admin\.php\?page=wc-orders&fulfillments_tour=1$/
			),
		} );
		expect( updateUserPreferences ).not.toHaveBeenCalled();
	} );

	it.each( [
		[
			'Maybe later',
			'skip-btn',
			{ order_fulfillments_tour_snoozed_until: NOW + WEEK },
		],
		[ 'Close', 'close-btn', { order_fulfillments_tour_shown: 'yes' } ],
		[ 'Escape', 'esc-key', { order_fulfillments_tour_shown: 'yes' } ],
	] )( 'closes and saves the choice on %s', ( button, source, saved ) => {
		addMenu( HPOS_LINK );
		render( <OrderFulfillmentsHomeTooltip /> );
		fireEvent.click( screen.getByText( button ) );

		expect( screen.queryByText( 'Tooltip' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Orders' ) ).toHaveFocus();
		expect( updateUserPreferences ).toHaveBeenCalledWith( saved );
		expect( recordEvent ).toHaveBeenLastCalledWith(
			'fulfillment_tour_invite_closed',
			{ source }
		);
	} );
} );
