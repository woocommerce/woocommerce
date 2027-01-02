/**
 * External dependencies
 */
import { act, fireEvent, render } from '@testing-library/react';
import { getQuery } from '@woocommerce/navigation';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import FulfillmentsController from '..';

// The module mounts itself on import, which the tests do instead.
jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( '@wordpress/element' ),
	createRoot: () => ( { render: () => {} } ),
} ) );

jest.mock( '@woocommerce/navigation', () => ( { getQuery: jest.fn() } ) );
jest.mock( '@woocommerce/tracks', () => ( { recordEvent: jest.fn() } ) );

type DrawerProps = {
	isOpen: boolean;
	isInert: boolean;
	orderId: number | null;
	onClose: () => void;
};

type TourProps = {
	canStart: boolean;
	onToggle: ( isOpen: boolean ) => void;
	onShowOrder: ( orderId: number ) => void;
	onHideOrder: () => void;
};

let mockDrawer: DrawerProps;
let mockTour: TourProps | undefined;

jest.mock(
	'../components/user-interface/fulfillment-drawer/fulfillment-drawer',
	() => ( props: DrawerProps ) => {
		mockDrawer = props;
		return null;
	}
);

jest.mock( '../components/onboarding-tour', () => ( props: TourProps ) => {
	mockTour = props;
	return null;
} );

const getTrigger = () =>
	document.querySelector< HTMLElement >( 'a.fulfillments-trigger' );
const getRow = () => document.querySelector( 'tr' );

describe( 'FulfillmentsController', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		jest.clearAllMocks();
		mockTour = undefined;
		( getQuery as jest.Mock ).mockReturnValue( { page: 'wc-orders' } );
		document.body.innerHTML = `<table><tbody><tr class="type-shop_order"><td>
			<a href="#" class="fulfillments-trigger" data-order-id="7"></a>
		</td></tr></tbody></table>`;
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'keeps the order when the drawer is reopened right after closing', () => {
		render( <FulfillmentsController /> );

		act( () => mockTour?.onShowOrder( 7 ) );
		act( () => mockTour?.onHideOrder() );
		act( () => mockTour?.onShowOrder( 7 ) );
		act( () => jest.runAllTimers() );

		expect( mockDrawer ).toMatchObject( { isOpen: true, orderId: 7 } );
	} );

	it( 'clears the order after the drawer has closed', () => {
		render( <FulfillmentsController /> );

		act( () => mockTour?.onShowOrder( 7 ) );
		act( () => mockDrawer.onClose() );
		act( () => jest.runAllTimers() );

		expect( mockDrawer ).toMatchObject( { isOpen: false, orderId: null } );
	} );

	it( 'selects the row the tour shows, without counting it as opened by the merchant', () => {
		render( <FulfillmentsController /> );

		act( () => mockTour?.onShowOrder( 7 ) );
		expect( getRow() ).toHaveClass( 'is-selected' );
		expect( recordEvent ).not.toHaveBeenCalled();

		act( () => mockTour?.onHideOrder() );
		expect( getRow() ).not.toHaveClass( 'is-selected' );
	} );

	it( 'hands the drawer over from the row trigger when the tour ends', () => {
		render( <FulfillmentsController /> );

		act( () => mockTour?.onToggle( true ) );
		act( () => mockTour?.onShowOrder( 7 ) );
		expect( mockDrawer.isInert ).toBe( true );

		act( () => mockTour?.onToggle( false ) );
		expect( mockDrawer ).toMatchObject( { isOpen: true, isInert: false } );
		expect( getTrigger() ).toHaveFocus();
	} );

	it( 'does not let the tour start over an open drawer', () => {
		render( <FulfillmentsController /> );
		expect( mockTour?.canStart ).toBe( true );

		fireEvent.click( getTrigger() as HTMLElement );

		expect( mockTour?.canStart ).toBe( false );
	} );

	it.each( [ 'id', 'post' ] )(
		'leaves the tour out of the order details page (%s)',
		( param ) => {
			( getQuery as jest.Mock ).mockReturnValue( { [ param ]: '7' } );

			render( <FulfillmentsController /> );

			expect( mockTour ).toBeUndefined();
		}
	);
} );
