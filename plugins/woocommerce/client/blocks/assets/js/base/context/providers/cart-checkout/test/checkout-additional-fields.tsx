/**
 * External dependencies
 */
import { act, render, screen, waitFor } from '@testing-library/react';
import { dispatch } from '@wordpress/data';
import {
	cartStore,
	checkoutStore,
	paymentStore,
} from '@woocommerce/block-data';
import { previewCart } from '@woocommerce/resource-previews';
import { Form } from '@woocommerce/base-components/cart-checkout';
import { server, http, HttpResponse } from '@woocommerce/test-utils/msw';
import Ajv from 'ajv';

/**
 * Internal dependencies
 */
import { CheckoutProvider } from '../checkout-provider';

jest.mock( '@woocommerce/settings', () => {
	const settings = jest.requireActual( '@woocommerce/settings' );
	return {
		...settings,
		defaultFields: {
			...settings.defaultFields,
			'test/contact-note': {
				type: 'text',
				optionalLabel: 'Contact note',
			},
			'test/gift': { type: 'checkbox', optionalLabel: 'Gift' },
			'test/confirm': { type: 'text', optionalLabel: 'Confirm' },
			'test/conditional': {
				type: 'text',
				optionalLabel: 'Conditional note',
				hidden: {
					checkout: {
						type: 'object',
						properties: {
							customer_note: { const: 'Hide the field' },
						},
					},
				},
			},
			'test/unmounted': { type: 'text', optionalLabel: 'Unmounted note' },
		},
	};
} );

jest.mock( '@woocommerce/blocks-registry', () => {
	const regular = { bacs: { paymentMethodId: 'bacs' } };
	const express = {
		testExpress: {
			name: 'testExpress',
			paymentMethodId: 'test-express',
			title: 'Test express',
			description: 'Test express',
			gatewayId: 'test-express',
			supports: { style: [] },
			canMakePayment: () => true,
		},
	};
	return {
		...jest.requireActual( '@woocommerce/blocks-registry' ),
		getPaymentMethods: () => regular,
		getExpressPaymentMethods: () => express,
	};
} );

describe( 'untouched additional fields at checkout', () => {
	const previousParser = window.schemaParser;

	beforeEach( () => {
		window.schemaParser = new Ajv( { strict: false } );
	} );

	afterEach( () => {
		window.schemaParser = previousParser;
	} );

	it.each( [ false, true ] )(
		'submits the expected fields with express payment set to %s',
		async ( express ) => {
			const readBody = jest.fn();
			server.use(
				http.get( '/wc/store/v1/cart', () =>
					HttpResponse.json( previewCart )
				),
				http.post( '/wc/store/v1/checkout', async ( { request } ) => {
					readBody( await request.json() );
					return HttpResponse.json( {
						order_id: 100,
						customer_id: 0,
						order_notes: '',
						payment_result: {
							payment_status: 'success',
							payment_details: [],
							redirect_url: '',
						},
					} );
				} )
			);
			const checkout = dispatch( checkoutStore );
			const payment = dispatch( paymentStore );
			const cart = dispatch( cartStore );
			const values = { 'test/confirm': '' };
			await act( async () => {
				await checkout.__internalSetIdle();
				await checkout.__internalSetHasError( false );
				await checkout.setAdditionalFields( values );
				await checkout.__internalSetOrderNotes( '' );
				await payment.__internalSetActivePaymentMethod( '' );
				await cart.receiveCart( previewCart );
				await cart.finishResolution( 'getCartData' );
			} );

			render(
				<CheckoutProvider>
					<Form
						addressType="contact"
						fields={ [ 'test/contact-note' ] }
						values={ {} }
						onChange={ jest.fn() }
					/>
					<Form
						addressType="order"
						fields={ [
							'test/gift',
							'test/confirm',
							'test/conditional',
						] }
						values={ values }
						onChange={ jest.fn() }
					/>
				</CheckoutProvider>
			);
			expect(
				screen.getByRole( 'textbox', { name: /contact note/i } )
			).toHaveValue( '' );
			expect(
				screen.getByRole( 'checkbox', { name: /gift/i } )
			).not.toBeChecked();
			expect(
				screen.getByRole( 'textbox', { name: /conditional note/i } )
			).toBeInTheDocument();

			await act( async () => {
				await checkout.__internalSetOrderNotes( 'Hide the field' );
			} );
			expect(
				screen.queryByRole( 'textbox', { name: /conditional note/i } )
			).not.toBeInTheDocument();

			await act( async () => {
				await payment.__internalSetAvailableExpressPaymentMethods( {
					testExpress: {
						name: 'testExpress',
						title: 'Test express',
						description: 'Test express',
						gatewayId: 'test-express',
					},
				} );
				await payment.__internalSetActivePaymentMethod(
					express ? 'testExpress' : 'bacs'
				);
				await payment.__internalSetPaymentReady();
				await checkout.__internalSetProcessing();
			} );

			await waitFor( () =>
				expect( readBody ).toHaveBeenCalledTimes( 1 )
			);
			const body = readBody.mock.calls[ 0 ][ 0 ];
			expect( body.payment_method ).toBe(
				express ? 'test-express' : 'bacs'
			);
			expect( body.additional_fields ).toEqual( { 'test/confirm': '' } );
			expect( body.untouched_additional_fields ).toEqual(
				express ? undefined : [ 'test/contact-note', 'test/gift' ]
			);
		}
	);
} );
