/**
 * External dependencies
 */
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { type RecommendedPaymentMethod } from '@woocommerce/data';

/**
 * Internal dependencies
 */
import { PaymentMethodListItem } from '../list-item';

// Kept apart from list-item.test.tsx, which mocks the tooltip, so the real
// @wordpress/ui Tooltip decides when the explanation opens.

const requiredCard: RecommendedPaymentMethod = {
	id: 'card',
	_order: 0,
	title: 'Credit/debit card',
	description: 'Accepts all major credit and debit cards.',
	icon: 'https://example.com/icon.png',
	enabled: true,
	required: true,
	extraTitle: '',
	extraDescription: '',
	extraIcon: '',
};

const renderRequiredCard = () =>
	render(
		<PaymentMethodListItem
			method={ requiredCard }
			paymentMethodsState={ { card: true } }
			setPaymentMethodsState={ jest.fn() }
			isExpanded
			initialVisibilityStatus
		/>
	);

describe( 'PaymentMethodListItem required method tooltip', () => {
	it( 'names the locked switch inside the group after the method', () => {
		renderRequiredCard();

		const group = screen.getByRole( 'group', {
			name: 'Credit/debit card is required and can’t be turned off.',
		} );

		expect(
			within( group ).getByRole( 'checkbox', {
				name: 'Credit/debit card',
			} )
		).toBeDisabled();
	} );

	it( 'shows the explanation when the locked toggle gets keyboard focus', async () => {
		renderRequiredCard();
		expect(
			screen.queryByText(
				'Credit/debit card is required and can’t be turned off.'
			)
		).not.toBeInTheDocument();

		await userEvent.tab();

		expect(
			screen.getByRole( 'group', {
				name: 'Credit/debit card is required and can’t be turned off.',
			} )
		).toHaveFocus();
		expect(
			await screen.findByText(
				'Credit/debit card is required and can’t be turned off.'
			)
		).toBeInTheDocument();
	} );

	it( 'shows the explanation when the locked toggle is hovered', async () => {
		renderRequiredCard();

		await userEvent.hover(
			screen.getByRole( 'group', {
				name: 'Credit/debit card is required and can’t be turned off.',
			} )
		);

		expect(
			await screen.findByText(
				'Credit/debit card is required and can’t be turned off.'
			)
		).toBeInTheDocument();
	} );
} );
