/**
 * External dependencies
 */
import { ApiErrorResponse } from '@woocommerce/types';
import { createNotice } from '@woocommerce/base-utils';
import { dispatch, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	getNoticeContextFromErrorResponse,
	processErrorResponse,
} from '../process-error-response';
import { store as validationStore } from '../../validation';

jest.mock( '@wordpress/notices', () => ( {
	createNotice: jest.fn(),
} ) );

jest.mock( '@woocommerce/base-utils', () => ( {
	...jest.requireActual( '@woocommerce/base-utils' ),
	createNotice: jest.fn(),
} ) );

const errorResponse: ApiErrorResponse = {
	code: 'rest_invalid_param',
	message: 'Invalid parameter(s): billing_address, shipping_address',
	data: {
		status: 400,
		params: {
			billing_address:
				'Please ensure your government ID matches the confirmation.',
			shipping_address:
				'Please ensure your government ID matches the confirmation.',
		},
		details: {
			billing_address: {
				code: 'gov_id_mismatch',
				message:
					'Please ensure your government ID matches the confirmation.',
				data: null,
			},
			shipping_address: {
				code: 'gov_id_mismatch',
				message:
					'Please ensure your government ID matches the confirmation.',
				data: null,
			},
		},
	},
};

describe( 'getNoticeContextFromErrorResponse', () => {
	it( 'should generate notice contexts and ids for the correct fields/errors', () => {
		const result = getNoticeContextFromErrorResponse( errorResponse );

		expect( result ).toEqual( [
			{
				context: 'wc/checkout/billing-address',
				id: 'billing_address_gov_id_mismatch',
			},
			{
				context: 'wc/checkout/shipping-address',
				id: 'shipping_address_gov_id_mismatch',
			},
		] );
	} );

	it( 'should override the context if one is passed', () => {
		const context = 'test_context';
		const result = getNoticeContextFromErrorResponse(
			errorResponse,
			context
		);
		expect( result[ 0 ].context ).toEqual( 'test_context' );
	} );
} );

describe( 'processErrorResponse', () => {
	it( 'shows a rejected regulatory field in the regulatory fields section', () => {
		processErrorResponse( {
			code: 'woocommerce_rest_invalid_regulatory_field',
			message: 'Please enter a valid CPF or CNPJ.',
			data: { status: 400, field: 'br_tax_id' },
		} );

		expect( createNotice ).toHaveBeenCalledWith(
			'error',
			'Please enter a valid CPF or CNPJ.',
			{
				id: 'woocommerce_rest_invalid_regulatory_field',
				context: 'wc/checkout/regulatory-fields',
			}
		);

		expect(
			select( validationStore ).getValidationError(
				'regulatory_br_tax_id'
			)
		).toEqual( {
			message: 'Please enter a valid CPF or CNPJ.',
			hidden: false,
		} );

		// The next test counts every notice created so far, and the validation store is shared between tests.
		( createNotice as jest.Mock ).mockClear();
		void dispatch( validationStore ).clearValidationErrors( [
			'regulatory_br_tax_id',
		] );
	} );

	it( 'should dismiss old notices and create new ones', () => {
		processErrorResponse( errorResponse );
		expect( createNotice ).toHaveBeenCalledTimes( 2 );
		expect( createNotice ).toHaveBeenCalledWith(
			'error',
			'Please ensure your government ID matches the confirmation.',
			{
				id: 'billing_address_gov_id_mismatch',
				context: 'wc/checkout/billing-address',
			}
		);

		expect( createNotice ).toHaveBeenCalledWith(
			'error',
			'Please ensure your government ID matches the confirmation.',
			{
				id: 'shipping_address_gov_id_mismatch',
				context: 'wc/checkout/shipping-address',
			}
		);
	} );
} );
