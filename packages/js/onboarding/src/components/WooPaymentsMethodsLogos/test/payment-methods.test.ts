/**
 * Internal dependencies
 */
import { getPaymentMethodLogos } from '../payment-methods';

const everywhere =
	'visa mastercard amex discover applepay googlepay unionpay diners jcb';
const bundledForGB =
	'visa mastercard amex discover applepay googlepay clearpay klarna amazonpay unionpay diners jcb bancontact eps ideal alipay wechatpay multibanco';

describe( 'getPaymentMethodLogos', () => {
	it.each( [
		{
			title: 'the bundled availability and branding for the UK',
			country: 'GB',
			recommended: undefined,
			expected: bundledForGB,
		},
		{
			title: 'WooPay and the Cash App Afterpay branding for the US',
			country: 'US',
			recommended: undefined,
			expected:
				'visa mastercard amex discover woopay applepay googlepay cashappafterpay affirm klarna amazonpay unionpay diners jcb bancontact eps ideal alipay wechatpay multibanco',
		},
		{
			title: 'only the logos that apply everywhere without a country',
			country: null,
			recommended: undefined,
			expected: everywhere,
		},
		{
			title: 'the recommended methods over the bundled availability',
			country: 'GB',
			recommended: [
				{ id: 'card' },
				{ id: 'afterpay_clearpay' },
				{ id: 'affirm' },
				{ id: 'method_without_a_logo' },
			],
			expected:
				'visa mastercard amex discover clearpay affirm unionpay diners jcb',
		},
		{
			title: 'the bundled availability when there are no recommended methods',
			country: 'GB',
			recommended: [],
			expected: bundledForGB,
		},
	] )( 'returns $title', ( { country, recommended, expected } ) => {
		const names = getPaymentMethodLogos( country, recommended ).map(
			( { name } ) => name
		);

		expect( names.join( ' ' ) ).toBe( expected );
	} );
} );
