/**
 * External dependencies
 */
import {
	act,
	render,
	screen,
	fireEvent,
	waitFor,
} from '@testing-library/react';
import React from 'react';

jest.mock( '../../../../../../utils/admin-settings', () => ( {
	ADMIN_URL: 'https://store.test/wp-admin/',
} ) );

jest.mock( '../../../../../utils/functions', () => ( {
	addNotice: jest.fn(),
	getReviewUrl: jest.fn(),
	removeNotice: jest.fn(),
} ) );

/**
 * Internal dependencies
 */
import {
	addNotice,
	getReviewUrl,
	removeNotice,
} from '../../../../../utils/functions';
import { NoticeStatus } from '../../../../../contexts/types';
import ActionsDropdownMenu from '../actions-dropdown-menu';
import { Subscription } from '../../../types';

function openMenu( subscription: Partial< Subscription > ) {
	render(
		<ActionsDropdownMenu
			subscription={
				{
					product_key: 'test-key',
					is_shared: false,
					...subscription,
				} as Subscription
			}
		/>
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Actions' } ) );
}

function clickReview() {
	fireEvent.click(
		screen.getByRole( 'menuitem', { name: 'Leave a review' } )
	);
}

describe( 'ActionsDropdownMenu', () => {
	let tab: {
		opener: unknown;
		location: { href: string };
		close: jest.Mock;
		document: typeof document;
	};

	beforeEach( () => {
		jest.clearAllMocks();
		tab = {
			opener: window,
			location: { href: '' },
			close: jest.fn(),
			document: document.implementation.createHTMLDocument( '' ),
		};
		jest.spyOn( window, 'open' ).mockReturnValue(
			tab as unknown as typeof window
		);
	} );

	afterEach( () => {
		jest.restoreAllMocks();
	} );

	it.each( [
		[
			'shows the review item when WooCommerce.com allows it',
			{ can_review: true },
			true,
		],
		[ 'hides the review item without can_review', {}, false ],
		[
			'hides the review item on rows without a product key',
			{ can_review: true, product_key: '' },
			false,
		],
	] )( '%s', ( _, subscription, expected ) => {
		openMenu( subscription );

		expect(
			Boolean(
				screen.queryByRole( 'menuitem', { name: 'Leave a review' } )
			)
		).toBe( expected );
	} );

	it( 'sends the tab it opened to the review link', async () => {
		( getReviewUrl as jest.Mock ).mockResolvedValue(
			'https://woocommerce.com/products/test/'
		);
		openMenu( { can_review: true } );

		clickReview();

		expect( window.open ).toHaveBeenCalledWith( '', '_blank' );
		expect( tab.document.title ).toBe( 'Opening WooCommerce.com…' );
		expect( tab.document.body.textContent ).toBe(
			'Opening WooCommerce.com…'
		);
		await waitFor( () =>
			expect( tab.location.href ).toBe(
				'https://woocommerce.com/products/test/'
			)
		);
		expect( tab.opener ).toBeNull();
		expect( addNotice ).not.toHaveBeenCalled();
	} );

	it( 'marks the row busy and ignores another click until the link arrives', async () => {
		let resolveUrl: ( url: string ) => void = () => {};
		( getReviewUrl as jest.Mock ).mockReturnValue(
			new Promise( ( resolve ) => ( resolveUrl = resolve ) )
		);
		openMenu( { can_review: true } );
		const toggle = screen.getByRole( 'button', { name: 'Actions' } );

		clickReview();
		expect( toggle ).toHaveAttribute( 'aria-busy', 'true' );
		fireEvent.click( toggle );
		clickReview();

		expect( getReviewUrl ).toHaveBeenCalledTimes( 1 );
		expect( window.open ).toHaveBeenCalledTimes( 1 );

		await act( async () => resolveUrl( 'https://woocommerce.com/' ) );
		expect( toggle ).not.toHaveAttribute( 'aria-busy' );
	} );

	it( 'offers the link in a notice, and stays on the page, when the browser blocks the tab', async () => {
		jest.mocked( window.open ).mockReturnValue( null );
		( getReviewUrl as jest.Mock ).mockResolvedValue(
			'https://woocommerce.com/products/test/'
		);
		openMenu( { can_review: true, product_name: 'Test Extension' } );

		clickReview();

		await waitFor( () => expect( addNotice ).toHaveBeenCalled() );
		expect( addNotice ).toHaveBeenCalledWith(
			'test-key',
			'Your link to review Test Extension is ready.',
			NoticeStatus.Info,
			{
				actions: [
					expect.objectContaining( {
						label: 'Leave a review',
						url: 'https://woocommerce.com/products/test/',
						openInNewTab: true,
					} ),
				],
			}
		);
		expect( window.location.href ).toBe( 'http://localhost/' );

		// The link is single-use, so following it removes the notice.
		jest.mocked( removeNotice ).mockClear();
		jest.mocked(
			addNotice
		).mock.calls[ 0 ][ 3 ]?.actions?.[ 0 ].onClick?.();
		expect( removeNotice ).toHaveBeenCalledWith( 'test-key' );
	} );

	it( 'still sends the tab to the link when its document cannot be written', async () => {
		( getReviewUrl as jest.Mock ).mockResolvedValue(
			'https://woocommerce.com/products/test/'
		);
		Object.defineProperty( tab, 'document', {
			get: () => {
				throw new Error( 'Blocked' );
			},
		} );
		openMenu( { can_review: true } );

		clickReview();

		await waitFor( () =>
			expect( tab.location.href ).toBe(
				'https://woocommerce.com/products/test/'
			)
		);
	} );

	it( 'closes the tab and shows the error when there is no link', async () => {
		( getReviewUrl as jest.Mock ).mockRejectedValue( {
			code: 'woocommerce_helper_review_url_failed',
			message: 'Try again later.',
		} );
		openMenu( { can_review: true } );

		clickReview();

		await waitFor( () => expect( tab.close ).toHaveBeenCalled() );
		expect( addNotice ).toHaveBeenCalledWith(
			'test-key',
			'Try again later.',
			NoticeStatus.Error
		);
		expect( tab.location.href ).toBe( '' );
	} );
} );
