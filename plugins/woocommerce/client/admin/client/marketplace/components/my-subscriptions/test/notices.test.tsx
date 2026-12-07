/**
 * External dependencies
 */
import { act, render, screen, fireEvent, within } from '@testing-library/react';
import { useReducedMotion } from '@wordpress/compose';
import { dispatch } from '@wordpress/data';

jest.mock( '../../../utils/functions', () => ( {
	removeNotice: jest.fn(),
} ) );

jest.mock( '@wordpress/compose', () => ( {
	...jest.requireActual( '@wordpress/compose' ),
	useReducedMotion: jest.fn( () => false ),
} ) );

/**
 * Internal dependencies
 */
import Notices from '../notices';
import { noticeStore } from '../../../contexts/notice-store';
import { NoticeAction, NoticeStatus } from '../../../contexts/types';

const showNotice = ( action: NoticeAction ) =>
	act( () => {
		void dispatch( noticeStore ).addNotice(
			'product-key',
			'Product Add-Ons couldn’t be updated.',
			NoticeStatus.Error,
			{ actions: [ action ] }
		);
	} );

// jsdom doesn't implement scrolling.
const scrollIntoView = jest.fn();
window.HTMLElement.prototype.scrollIntoView = scrollIntoView;

describe( 'Notices', () => {
	afterEach( () => {
		act( () => {
			void dispatch( noticeStore ).removeNotice( 'product-key' );
		} );
	} );

	it( 'renders an onClick-only action as a button, even with an empty url', () => {
		const onClick = jest.fn();
		render( <Notices /> );
		showNotice( { label: 'Try again', onClick, url: '' } );

		fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );

		expect( onClick ).toHaveBeenCalledTimes( 1 );
		expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
	} );

	it( 'renders a url action as a link in the same tab', () => {
		render( <Notices /> );
		showNotice( {
			label: 'Update WordPress',
			url: 'https://example.test/wp-admin/update-core.php',
		} );

		const link = screen.getByRole( 'link', { name: 'Update WordPress' } );
		expect( link ).toHaveAttribute(
			'href',
			'https://example.test/wp-admin/update-core.php'
		);
		expect( link ).not.toHaveAttribute( 'target' );
	} );

	it( 'renders an openInNewTab action as a link that opens in a new tab and runs its onClick', () => {
		const onClick = jest.fn();
		render( <Notices /> );
		showNotice( {
			label: 'Learn more',
			url: 'https://wordpress.org/support/update-php/',
			openInNewTab: true,
			onClick,
		} );

		const link = screen.getByRole( 'link', { name: /Learn more/ } );
		expect( link ).toHaveAttribute(
			'href',
			'https://wordpress.org/support/update-php/'
		);
		expect( link ).toHaveAttribute( 'target', '_blank' );

		fireEvent.click( link );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
	} );

	describe( 'when a new notice appears', () => {
		const addNotice = (
			productKey: string,
			message = 'Couldn’t open the review form.'
		) =>
			act( () => {
				void dispatch( noticeStore ).addNotice(
					productKey,
					message,
					NoticeStatus.Error
				);
			} );

		beforeEach( () => {
			scrollIntoView.mockClear();
			jest.mocked( useReducedMotion ).mockReturnValue( false );
		} );

		afterEach( () => {
			act( () => {
				void dispatch( noticeStore ).removeNotice( 'first-key' );
				void dispatch( noticeStore ).removeNotice( 'review-key' );
			} );
		} );

		it( 'scrolls the new notice into view below the header', () => {
			const { container } = render( <Notices /> );
			addNotice( 'first-key', 'Couldn’t update Product Add-Ons.' );
			scrollIntoView.mockClear();
			addNotice( 'review-key' );

			const notice = within( container )
				.getByText( 'Couldn’t open the review form.' )
				.closest(
					'.woocommerce-marketplace__my-subscriptions__notice'
				);
			expect( scrollIntoView ).toHaveBeenCalledTimes( 1 );
			expect( scrollIntoView.mock.instances[ 0 ] ).toBe( notice );
			expect( scrollIntoView ).toHaveBeenCalledWith( {
				block: 'nearest',
				behavior: 'smooth',
			} );
			expect(
				scrollIntoView.mock.instances[ 0 ].style.scrollMarginTop
			).toBe( '16px' );
		} );

		const addNoticeWithFocusOn = ( focused: 'row' | 'search' | null ) => {
			const { container } = render(
				<>
					<input aria-label="search" />
					<table className="woocommerce-marketplace__my-subscriptions__table">
						<tbody>
							<tr>
								<td>
									<button>row</button>
								</td>
							</tr>
						</tbody>
					</table>
					<Notices />
				</>
			);
			const before = focused
				? screen.getByRole( focused === 'row' ? 'button' : 'textbox' )
				: document.body;
			before.focus();
			addNotice( 'review-key' );

			const notice = within( container )
				.getByText( 'Couldn’t open the review form.' )
				.closest( '.components-notice' );
			return { before, notice };
		};

		it.each( [
			[ 'moves focus to it after a row action', 'row', true ],
			[ 'keeps focus in a field outside the table', 'search', false ],
			[ 'leaves focus on the body', null, false ],
		] as const )( '%s', ( _, focused, movesFocus ) => {
			const { before, notice } = addNoticeWithFocusOn( focused );

			expect( scrollIntoView ).toHaveBeenCalledTimes( 1 );
			expect( movesFocus ? notice : before ).toHaveFocus();
		} );

		// Without the tabindex left behind, clicking the notice later shows no focus outline.
		it( 'drops the tabindex it added once focus leaves', () => {
			const { before, notice } = addNoticeWithFocusOn( 'row' );

			before.focus();
			expect( notice ).not.toHaveAttribute( 'tabindex' );
		} );

		it( 'jumps instead of scrolling smoothly when reduced motion is preferred', () => {
			jest.mocked( useReducedMotion ).mockReturnValue( true );
			render( <Notices /> );
			addNotice( 'review-key' );

			expect( scrollIntoView ).toHaveBeenCalledWith( {
				block: 'nearest',
				behavior: 'auto',
			} );
		} );

		it( 'scrolls again when a notice replaces one with the same key', () => {
			render( <Notices /> );
			addNotice( 'review-key' );
			scrollIntoView.mockClear();
			addNotice( 'review-key' );

			expect( scrollIntoView ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'does not scroll for notices already there on first render', () => {
			addNotice( 'review-key' );
			render( <Notices /> );

			expect( scrollIntoView ).not.toHaveBeenCalled();
		} );
	} );
} );
