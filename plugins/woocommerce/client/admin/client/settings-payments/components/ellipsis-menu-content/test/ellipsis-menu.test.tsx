/**
 * External dependencies
 */
import { render, fireEvent, screen } from '@testing-library/react';
import {
	PaymentGatewayProvider,
	PaymentsProviderState,
	PaymentsProviderOnboardingState,
	PluginData,
} from '@woocommerce/data';

/**
 * Internal dependencies
 */
import { EllipsisMenuWrapper } from '../';

jest.mock( '@woocommerce/tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

const getWooPaymentsProvider = (
	state: Partial< PaymentsProviderState >,
	onboardingState: Partial< PaymentsProviderOnboardingState >
) =>
	( {
		id: 'woocommerce_payments',
		state: {
			enabled: false,
			account_connected: false,
			needs_setup: true,
			test_mode: false,
			dev_mode: false,
			...state,
		} as PaymentsProviderState,
		onboarding: {
			state: {
				started: false,
				completed: false,
				test_mode: false,
				...onboardingState,
			} as PaymentsProviderOnboardingState,
			_links: {
				reset: {
					href: 'http://example.com/onboarding/reset',
				},
			},
		},
		plugin: {
			slug: 'woocommerce-payments',
			file: 'woocommerce-payments/woocommerce-payments',
			status: 'active',
		} as PluginData,
		links: [],
		_type: 'gateway',
	} ) as unknown as PaymentGatewayProvider;

const openMenu = () => {
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Task List Options' } )
	);
};

describe( 'EllipsisMenuWrapper', () => {
	it( 'offers to restart onboarding when WooPayments has no account, even before onboarding started', () => {
		render(
			<EllipsisMenuWrapper
				label="Task List Options"
				provider={ getWooPaymentsProvider(
					{ account_connected: false },
					{ started: false }
				) }
			/>
		);

		openMenu();

		expect(
			screen.getByRole( 'button', { name: 'Restart onboarding' } )
		).toHaveClass( 'components-button__danger' );
		expect(
			screen.queryByRole( 'button', { name: 'Reset account' } )
		).not.toBeInTheDocument();
	} );

	it( 'offers to reset the account, not restart onboarding, when WooPayments has a test account', () => {
		render(
			<EllipsisMenuWrapper
				label="Task List Options"
				provider={ getWooPaymentsProvider(
					{ account_connected: true },
					{ started: true, test_mode: true }
				) }
			/>
		);

		openMenu();

		expect(
			screen.getByRole( 'button', { name: 'Reset account' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Restart onboarding' } )
		).not.toBeInTheDocument();
	} );

	it( 'asks to confirm restarting onboarding when WooPayments has no account', () => {
		render(
			<EllipsisMenuWrapper
				label="Task List Options"
				provider={ getWooPaymentsProvider(
					{ account_connected: false },
					{ started: true }
				) }
			/>
		);

		openMenu();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Restart onboarding' } )
		);

		expect(
			screen.getByRole( 'dialog', { name: 'Restart onboarding' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Yes, restart onboarding' } )
		).toBeInTheDocument();
	} );
} );
