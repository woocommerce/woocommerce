/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import ConnectForm from '~/dashboard/components/connect';
import { Connect } from '../connect';
import { SetupStepProps } from '../setup';

jest.mock( '~/dashboard/components/connect', () => ( {
	__esModule: true,
	default: jest.fn( () => null ),
} ) );

describe( 'Connect', () => {
	it( 'asks WordPress.com for the WooCommerce Tax connection flow', () => {
		render(
			<Connect
				{ ...( {
					onDisable: jest.fn(),
					onManual: jest.fn(),
				} as unknown as SetupStepProps ) }
			/>
		);

		expect( ( ConnectForm as jest.Mock ).mock.calls[ 0 ][ 0 ].from ).toBe(
			'woocommerce-services'
		);
	} );
} );
