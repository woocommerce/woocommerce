/**
 * External dependencies
 */
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { dispatch, select } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import {
	cartStore,
	checkoutStore,
	validationStore,
} from '@woocommerce/block-data';
import type { CartResponseRegulatoryField } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import FrontendBlock from '../frontend';
import { previewCart } from '../../../../../previews/cart';

const BRAZIL_TAX_ID: CartResponseRegulatoryField = {
	id: 'br_tax_id',
	label: 'CPF/CNPJ',
	required: true,
};

/**
 * Renders the section for a cart the server lists the given regulatory fields for.
 *
 * @param regulatoryFields Fields the cart response lists.
 */
const renderWith = ( regulatoryFields: CartResponseRegulatoryField[] ) => {
	act( () => {
		dispatch( cartStore ).finishResolution( 'getCartData' );
		dispatch( cartStore ).receiveCart( {
			...previewCart,
			regulatory_fields: regulatoryFields,
		} );
	} );

	return render(
		<FrontendBlock title="Identification details" description="">
			<></>
		</FrontendBlock>
	);
};

describe( 'Checkout regulatory fields block', () => {
	it( 'shows nothing when no regulatory field applies to the cart', () => {
		const { container } = renderWith( [] );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'asks for the CPF/CNPJ as a required field when the cart lists it', () => {
		renderWith( [ BRAZIL_TAX_ID ] );

		expect(
			screen.getByRole( 'heading', {
				name: 'Identification details',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'textbox', { name: 'CPF/CNPJ' } )
		).toBeRequired();
	} );

	it( 'keeps what the shopper types so it is sent with the order', async () => {
		const user = userEvent.setup();
		renderWith( [ BRAZIL_TAX_ID ] );

		// eslint-disable-next-line testing-library/no-unnecessary-act -- The store updates each keystroke triggers settle after user.type() returns.
		await act( async () => {
			await user.type(
				screen.getByRole( 'textbox', { name: 'CPF/CNPJ' } ),
				'529.982.247-25'
			);
		} );

		expect( select( checkoutStore ).getRegulatoryFields() ).toEqual( {
			br_tax_id: '529.982.247-25',
		} );
	} );

	it( 'shows the server message for a rejected value in the section and marks the field as invalid', () => {
		renderWith( [ BRAZIL_TAX_ID ] );

		act( () => {
			void dispatch( noticesStore ).createErrorNotice(
				'Please enter a valid CPF or CNPJ.',
				{
					id: 'woocommerce_rest_invalid_regulatory_field',
					context: 'wc/checkout/regulatory-fields',
				}
			);
			void dispatch( validationStore ).setValidationErrors( {
				regulatory_br_tax_id: {
					message: 'Please enter a valid CPF or CNPJ.',
					hidden: false,
				},
			} );
		} );

		expect(
			screen.getByRole( 'textbox', { name: 'CPF/CNPJ' } )
		).toBeInvalid();
		// Once in the notice and once under the field. The copy announced to screen readers in a hidden live region is not counted.
		expect(
			screen.getAllByText( 'Please enter a valid CPF or CNPJ.', {
				ignore: '.a11y-speak-region',
			} )
		).toHaveLength( 2 );

		act( () => {
			void dispatch( noticesStore ).removeNotice(
				'woocommerce_rest_invalid_regulatory_field',
				'wc/checkout/regulatory-fields'
			);
			void dispatch( validationStore ).clearValidationErrors( [
				'regulatory_br_tax_id',
			] );
		} );
	} );

	it( 'removes the rejection notice once the shopper edits the value', async () => {
		const user = userEvent.setup();
		renderWith( [ BRAZIL_TAX_ID ] );
		act( () => {
			void dispatch( noticesStore ).createErrorNotice(
				'Please enter a valid CPF or CNPJ.',
				{
					id: 'woocommerce_rest_invalid_regulatory_field',
					context: 'wc/checkout/regulatory-fields',
				}
			);
		} );

		// eslint-disable-next-line testing-library/no-unnecessary-act -- The store updates each keystroke triggers settle after user.type() returns.
		await act( async () => {
			await user.type(
				screen.getByRole( 'textbox', { name: 'CPF/CNPJ' } ),
				'5'
			);
		} );

		expect(
			select( noticesStore ).getNotices( 'wc/checkout/regulatory-fields' )
		).toHaveLength( 0 );
	} );

	it( 'removes the rejection notice when the section goes away', () => {
		renderWith( [ BRAZIL_TAX_ID ] );
		act( () => {
			void dispatch( noticesStore ).createErrorNotice(
				'Please enter a valid CPF or CNPJ.',
				{
					id: 'woocommerce_rest_invalid_regulatory_field',
					context: 'wc/checkout/regulatory-fields',
				}
			);
		} );

		act( () => {
			dispatch( cartStore ).receiveCart( {
				...previewCart,
				regulatory_fields: [],
			} );
		} );

		expect(
			select( noticesStore ).getNotices( 'wc/checkout/regulatory-fields' )
		).toHaveLength( 0 );
	} );
} );
