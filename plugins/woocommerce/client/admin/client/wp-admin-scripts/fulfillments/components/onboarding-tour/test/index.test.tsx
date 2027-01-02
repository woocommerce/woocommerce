/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';
import { useUserPreferences } from '@woocommerce/data';
import { getQuery } from '@woocommerce/navigation';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import OnboardingTour from '..';

jest.mock( '@woocommerce/data', () => ( {
	useUserPreferences: jest.fn(),
} ) );

jest.mock( '@woocommerce/navigation', () => ( {
	getQuery: jest.fn(),
} ) );

jest.mock( '@woocommerce/tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

type MockTourConfig = {
	placement: string;
	steps: Array< {
		referenceElements: { desktop: string };
		meta: { name: string; heading: string };
	} >;
	closeHandler: ( steps: unknown[], index: number, source: string ) => void;
	options: {
		callbacks: {
			onStepView: ( index: number ) => void;
			onNextStep: ( index: number ) => void;
			onPreviousStep: ( index: number ) => void;
			onMinimize: ( index: number ) => void;
		};
	};
};

let mockConfig: MockTourConfig | undefined;

jest.mock( '@woocommerce/components', () => ( {
	TourKit: ( { config }: { config: MockTourConfig } ) => {
		mockConfig = config;
		return (
			<div>
				<h2>{ config.steps[ 0 ].meta.heading }</h2>
				<button
					onClick={ () =>
						config.closeHandler( config.steps, 2, 'done-btn' )
					}
				>
					Finish
				</button>
				<button
					onClick={ () =>
						config.closeHandler( config.steps, 0, 'close-btn' )
					}
				>
					Close
				</button>
				<button
					onClick={ () => config.options.callbacks.onMinimize( 1 ) }
				>
					Escape
				</button>
			</div>
		);
	},
} ) );

const HEADING = 'Stay on top of fulfillment status';

const updateUserPreferences = jest.fn();
const onToggle = jest.fn();
const onShowOrder = jest.fn();
const onHideOrder = jest.fn();

const mockPreferences = (
	hasShownTour?: string,
	isRequesting = false,
	snoozedUntil?: number
) => {
	( useUserPreferences as jest.Mock ).mockReturnValue( {
		updateUserPreferences,
		isRequesting,
		order_fulfillments_tour_shown: hasShownTour,
		order_fulfillments_tour_snoozed_until: snoozedUntil,
	} );
};

const orderRow = ( id: number, rowClass: string, status: string ) => `
	<tr class="${ rowClass }"><td>
		<mark class="fulfillment-status fulfillments-trigger" data-order-id="${ id }" data-fulfillment-status="${ status }"></mark>
		<a class="fulfillments-trigger" data-order-id="${ id }"></a>
	</td></tr>`;

const renderTour = (
	rows: string,
	isColumnVisible = true,
	canStart = true
) => {
	const list = document.createElement( 'div' );
	list.innerHTML = `<table class="wp-list-table">
		<thead><tr><th class="column-fulfillment_status"></th></tr></thead>
		<tbody>${ rows }</tbody>
	</table>`;
	document.body.appendChild( list );
	// jsdom has no layout, so it never sets offsetParent.
	Object.defineProperty( list.querySelector( 'th' ), 'offsetParent', {
		value: isColumnVisible ? document.body : null,
	} );

	const props = { onToggle, onShowOrder, onHideOrder };
	const { rerender } = render(
		<OnboardingTour { ...props } canStart={ canStart } />
	);
	return ( canStartNow = true ) =>
		rerender( <OnboardingTour { ...props } canStart={ canStartNow } /> );
};

const UNFULFILLED_ROW = orderRow( 7, 'status-processing', 'no_fulfillments' );

describe( 'OnboardingTour', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockConfig = undefined;
		document.body.innerHTML = '';
		mockPreferences( '' );
		( getQuery as jest.Mock ).mockReturnValue( {} );
	} );

	it.each( [
		[ 'already closed', 'yes', false ],
		[ 'still loading', '', true ],
		[ 'not available', undefined, false ],
	] )(
		'does not start when the user preference is %s',
		( _case, hasShownTour, isRequesting ) => {
			mockPreferences( hasShownTour, isRequesting );

			renderTour( UNFULFILLED_ROW );

			expect( screen.queryByText( HEADING ) ).not.toBeInTheDocument();
			expect( onToggle ).not.toHaveBeenCalled();
		}
	);

	it.each( [
		[ 'there are no orders', '', true ],
		[
			'the only processing order is fulfilled',
			orderRow( 1, 'status-processing', 'fulfilled' ),
			true,
		],
		[
			'the only order is not paid for',
			orderRow( 1, 'status-pending', 'no_fulfillments' ),
			true,
		],
		[ 'the status column is hidden', UNFULFILLED_ROW, false ],
	] )( 'does not start when %s', ( _case, rows, isColumnVisible ) => {
		renderTour( rows, isColumnVisible );

		expect( screen.queryByText( HEADING ) ).not.toBeInTheDocument();
		expect( onToggle ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'orders table', 'status-processing', 'no_fulfillments' ],
		[ 'legacy posts table', 'status-wc-processing', 'no_fulfillments' ],
		[ 'orders table', 'status-processing', 'partially_fulfilled' ],
	] )(
		'starts on the first listed order when one is left to fulfill in the %s (%s, %s)',
		( _case, rowClass, status ) => {
			renderTour(
				orderRow( 1, 'status-completed', 'fulfilled' ) +
					orderRow( 2, rowClass, 'fulfilled' ) +
					orderRow( 3, rowClass, status ) +
					orderRow( 4, rowClass, status )
			);

			expect( screen.getByText( HEADING ) ).toBeInTheDocument();
			expect( mockConfig?.steps[ 1 ].referenceElements.desktop ).toBe(
				'a.fulfillments-trigger[data-order-id="1"]'
			);
			expect( onToggle ).toHaveBeenCalledWith( true );
			expect( recordEvent ).toHaveBeenCalledWith(
				'fulfillment_tour_started'
			);
		}
	);

	it( 'does not start on its own while it is postponed', () => {
		mockPreferences( '', false, Date.now() + 60000 );
		renderTour( UNFULFILLED_ROW );

		expect( screen.queryByText( HEADING ) ).not.toBeInTheDocument();
	} );

	it.each( [
		[ 'it was postponed', '', UNFULFILLED_ROW, true ],
		[
			'nothing listed is left to fulfill',
			'',
			orderRow( 1, 'status-completed', 'fulfilled' ),
			true,
		],
		[ 'it was already closed', 'yes', UNFULFILLED_ROW, false ],
		[ 'no orders are listed', '', '', false ],
	] )(
		'respects a request from Home when %s',
		( _case, hasShownTour, rows, isStarting ) => {
			( getQuery as jest.Mock ).mockReturnValue( {
				fulfillments_tour: '1',
			} );
			mockPreferences( hasShownTour, false, Date.now() + 60000 );
			renderTour( rows );

			expect( screen.queryAllByText( HEADING ) ).toHaveLength(
				isStarting ? 1 : 0
			);
			// Already postponed, so saving again would repeat on every render.
			expect( updateUserPreferences ).not.toHaveBeenCalled();
		}
	);

	it( 'waits until it may start, and then keeps running', () => {
		const rerender = renderTour( UNFULFILLED_ROW, true, false );
		expect( screen.queryByText( HEADING ) ).not.toBeInTheDocument();

		rerender( true );
		expect( screen.getByText( HEADING ) ).toBeInTheDocument();

		rerender( false );
		expect( screen.getByText( HEADING ) ).toBeInTheDocument();
	} );

	it( 'starts when the user preference was reset', () => {
		mockPreferences( 'no' );

		renderTour( UNFULFILLED_ROW );

		expect( screen.getByText( HEADING ) ).toBeInTheDocument();
	} );

	it( 'shows the order on the last step and hides it on the others', () => {
		renderTour( UNFULFILLED_ROW );
		const onStepView = mockConfig?.options.callbacks.onStepView;

		onStepView?.( 1 );
		expect( onShowOrder ).not.toHaveBeenCalled();

		onStepView?.( 2 );
		expect( onShowOrder ).toHaveBeenCalledWith( 7 );

		onHideOrder.mockClear();
		onStepView?.( 1 );
		expect( onHideOrder ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'moves the card beside the order as part of the step change', () => {
		renderTour( UNFULFILLED_ROW );
		const callbacks = mockConfig?.options.callbacks;

		act( () => callbacks?.onNextStep( 1 ) );
		expect( mockConfig?.placement ).toBe( 'bottom' );

		act( () => callbacks?.onNextStep( 2 ) );
		expect( mockConfig?.placement ).toBe( 'left' );

		act( () => callbacks?.onPreviousStep( 1 ) );
		expect( mockConfig?.placement ).toBe( 'bottom' );
	} );

	it( 'is postponed when it was requested but the status column is hidden', () => {
		( getQuery as jest.Mock ).mockReturnValue( {
			fulfillments_tour: '1',
		} );
		renderTour( UNFULFILLED_ROW, false );

		expect( screen.queryByText( HEADING ) ).not.toBeInTheDocument();
		expect( updateUserPreferences ).toHaveBeenCalledTimes( 1 );
		expect( updateUserPreferences ).toHaveBeenCalledWith( {
			order_fulfillments_tour_snoozed_until: expect.any( Number ),
		} );
	} );

	it( 'keeps the same step callback across re-renders', () => {
		const rerender = renderTour( UNFULFILLED_ROW );
		const onStepView = mockConfig?.options.callbacks.onStepView;

		rerender();

		// TourKit reports the step again whenever this callback changes.
		expect( mockConfig?.options.callbacks.onStepView ).toBe( onStepView );
	} );

	it.each( [
		[
			'Finish',
			'fulfillment_tour_completed',
			{ step: 'fulfillment-drawer', source: 'done-btn' },
		],
		[
			'Close',
			'fulfillment_tour_dismissed',
			{ step: 'fulfillment-status', source: 'close-btn' },
		],
		[
			'Escape',
			'fulfillment_tour_dismissed',
			{ step: 'fulfillment-details', source: 'esc-key' },
		],
	] )(
		'closes for good on %s, even when saving the preference fails',
		( button, event, eventProps ) => {
			const rerender = renderTour( UNFULFILLED_ROW );

			fireEvent.click( screen.getByRole( 'button', { name: button } ) );
			rerender();

			expect( screen.queryByText( HEADING ) ).not.toBeInTheDocument();
			expect( onToggle ).toHaveBeenLastCalledWith( false );
			expect( updateUserPreferences ).toHaveBeenCalledWith( {
				order_fulfillments_tour_shown: 'yes',
			} );
			expect( recordEvent ).toHaveBeenLastCalledWith( event, eventProps );
		}
	);
} );
