/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import { getSettingWithCoercion } from '@woocommerce/settings';

/**
 * Internal dependencies
 */
import AddressLineFields from '../address-line-fields';

jest.mock( '@woocommerce/settings', () => ( {
	...jest.requireActual( '@woocommerce/settings' ),
	getSettingWithCoercion: jest.fn(
		jest.requireActual( '@woocommerce/settings' ).getSettingWithCoercion
	),
} ) );

jest.mock( '@woocommerce/blocks-components', () => ( {
	ValidatedTextInput: () => <div>ValidatedTextInput component</div>,
} ) );

jest.mock( '../../address-autocomplete/address-autocomplete', () => ( {
	AddressAutocomplete: () => <div>AddressAutocomplete component</div>,
} ) );
jest.mock( '../address-line-2-field', () => () => (
	<div>AddressLine2 component</div>
) );
describe( 'AddressLineFields', () => {
	it.each( [
		[
			[ { id: 'test', name: 'Test provider', branding_html: '' } ],
			'AddressAutocomplete component',
		],
		[ [], 'ValidatedTextInput component' ],
	] as const )(
		'selects the input for providers %j',
		( providers, expected ) => {
			jest.mocked( getSettingWithCoercion ).mockReturnValue( providers );
			render(
				<AddressLineFields
					formId="a"
					address1={ {
						field: {
							index: 0,
							key: 'address_1',
							required: true,
							label: 'Address 1',
							type: 'text',
							hidden: false,
							validation: [],
							autocomplete: 'address-line1',
							optionalLabel: 'Optional Address 1',
						},
						value: '',
					} }
					address2={ {
						field: {
							index: 1,
							key: 'address_2',
							required: false,
							label: 'Address 2',
							type: 'text',
							hidden: false,
							validation: [],
							autocomplete: 'address-line2',
							optionalLabel: 'Optional Address 2',
						},
						value: '',
					} }
					addressType="billing"
					onChange={ jest.fn() }
				/>
			);

			expect( screen.getByText( expected ) ).toBeInTheDocument();
		}
	);
} );
