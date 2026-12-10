/**
 * External dependencies
 */
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import '@testing-library/jest-dom';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { PersonalizationTagsList } from '../personalization-tags-list';
import { recordEvent, recordEventOnce } from '../../../events';
import type { PersonalizationTag } from '../../../store';

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useSelect: jest.fn(),
	useDispatch: jest.fn(),
} ) );

jest.mock( '@wordpress/block-editor', () => ( {
	store: {},
} ) );

jest.mock( '../../../events', () => ( {
	recordEvent: jest.fn(),
	recordEventOnce: jest.fn(),
} ) );

const createTag = (
	name: string,
	token: string,
	category: string
): PersonalizationTag => ( {
	name,
	token,
	category,
	valueToInsert: `[${ token }]`,
	attributes: [],
	postTypes: [ 'woo_email' ],
} );

const tags = [
	createTag( 'Customer Email', 'woocommerce/customer-email', 'Customer' ),
	createTag( 'Payment URL', 'woocommerce/order-payment-url', 'Order' ),
	createTag( 'Unsubscribe URL', 'woocommerce/unsubscribe-url', 'Link' ),
];

const updateBlockAttributes = jest.fn();

const renderList = ( {
	selectedBlockName = 'core/paragraph',
	canInsertLink = false,
	tagList = tags,
} = {} ) => {
	( useSelect as jest.Mock ).mockImplementation( ( selector ) =>
		selector( () => ( {
			getSelectedBlockClientId: () => 'block-1',
			getBlockName: () => selectedBlockName,
		} ) )
	);
	( useDispatch as jest.Mock ).mockReturnValue( { updateBlockAttributes } );
	const props = {
		tags: tagList,
		onInsert: jest.fn(),
		canInsertLink,
		closeCallback: jest.fn(),
		openLinkModal: jest.fn(),
		openedBy: 'block-controls',
	};
	render( <PersonalizationTagsList { ...props } /> );
	return props;
};

const getRow = ( name: string ) =>
	screen.getByRole( 'row', {
		name: ( accessibleName ) => accessibleName.includes( name ),
	} );

describe( 'PersonalizationTagsList', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'lists every tag with its token and category, sorted by category', () => {
		renderList();

		const rowNames = screen
			.getAllByRole( 'row' )
			.slice( 1 )
			.map(
				( row ) =>
					within( row ).getAllByRole( 'button' )[ 0 ].textContent
			);
		expect( rowNames ).toEqual( [
			'Customer Email',
			'Unsubscribe URL',
			'Payment URL',
		] );
		const row = getRow( 'Payment URL' );
		expect(
			within( row ).getByText( '[woocommerce/order-payment-url]' )
		).toBeInTheDocument();
		expect( within( row ).getByText( 'Order' ) ).toBeInTheDocument();
	} );

	it( 'narrows the list by the search term', async () => {
		renderList();

		await userEvent.type(
			screen.getByRole( 'searchbox', { name: 'Search tags' } ),
			'payment'
		);

		await waitFor( () =>
			expect(
				screen.queryByText( 'Customer Email' )
			).not.toBeInTheDocument()
		);
		expect( screen.getByText( 'Payment URL' ) ).toBeInTheDocument();
		expect( recordEventOnce ).toHaveBeenCalledWith(
			'personalization_tags_modal_search_control_input_updated',
			{ openedBy: 'block-controls' }
		);
		expect( recordEvent ).not.toHaveBeenCalled();
	} );

	it( 'finds a tag by its token when the inserted text has attributes', async () => {
		renderList( {
			tagList: [
				...tags,
				{
					name: 'Order Date',
					token: '[woocommerce/order-date]',
					category: 'Order',
					valueToInsert: '[woocommerce/order-date format="F j, Y"]',
					attributes: [],
					postTypes: [ 'woo_email' ],
				},
			],
		} );

		await userEvent.paste(
			screen.getByRole( 'searchbox', { name: 'Search tags' } ),
			'[woocommerce/order-date]'
		);

		await waitFor( () =>
			expect(
				screen.queryByText( 'Payment URL' )
			).not.toBeInTheDocument()
		);
		expect( screen.getByText( 'Order Date' ) ).toBeInTheDocument();
	} );

	it( 'does not offer the search-only token as a column', async () => {
		renderList();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Category' } )
		);

		expect(
			await screen.findByRole( 'menuitem', { name: 'Hide column' } )
		).toBeInTheDocument();
		expect( screen.queryByText( 'Insert left' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'Insert right' ) ).not.toBeInTheDocument();
	} );

	it( 'narrows the list by category and records the active category', async () => {
		renderList();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Add filter' } )
		);
		await userEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Category' } )
		);
		expect( recordEvent ).not.toHaveBeenCalled();
		await userEvent.click(
			await screen.findByRole( 'option', { name: 'Order' } )
		);

		await waitFor( () =>
			expect(
				screen.queryByText( 'Customer Email' )
			).not.toBeInTheDocument()
		);
		expect( recordEvent ).toHaveBeenCalledWith(
			'personalization_tags_modal_category_filter_changed',
			{ categories: 'Order', openedBy: 'block-controls' }
		);
		expect( recordEvent ).toHaveBeenCalledTimes( 1 );
		expect( recordEventOnce ).not.toHaveBeenCalled();

		await userEvent.click(
			within( getRow( 'Payment URL' ) ).getByRole( 'button', {
				name: 'Payment URL',
			} )
		);
		expect( recordEvent ).toHaveBeenCalledWith(
			'personalization_tags_modal_tag_insert_button_clicked',
			{
				insertedTag: '[woocommerce/order-payment-url]',
				activeCategory: 'Order',
				openedBy: 'block-controls',
			}
		);
	} );

	it.each( [
		[ 'its name', 'Customer Email' ],
		[ 'the Insert action', 'Insert' ],
	] )( 'inserts a tag by clicking %s', async ( _, buttonName ) => {
		const { onInsert } = renderList();

		await userEvent.click(
			within( getRow( 'Customer Email' ) ).getByRole( 'button', {
				name: buttonName,
			} )
		);

		expect( onInsert ).toHaveBeenCalledWith(
			'[woocommerce/customer-email]'
		);
		expect( recordEvent ).toHaveBeenCalledWith(
			'personalization_tags_modal_tag_insert_button_clicked',
			{
				insertedTag: '[woocommerce/customer-email]',
				activeCategory: null,
				openedBy: 'block-controls',
			}
		);
	} );

	it( 'offers Insert as link only for Link tags where links are allowed', async () => {
		const { closeCallback, openLinkModal } = renderList( {
			canInsertLink: true,
		} );

		expect(
			within( getRow( 'Payment URL' ) ).queryByRole( 'button', {
				name: 'Insert as link',
			} )
		).not.toBeInTheDocument();

		await userEvent.click(
			within( getRow( 'Unsubscribe URL' ) ).getByRole( 'button', {
				name: 'Insert as link',
			} )
		);

		expect( closeCallback ).toHaveBeenCalled();
		expect( openLinkModal ).toHaveBeenCalledWith( tags[ 2 ] );
	} );

	it( 'hides Insert as link where links are not allowed', () => {
		renderList();

		expect(
			screen.queryByRole( 'button', { name: 'Insert as link' } )
		).not.toBeInTheDocument();
	} );

	it( 'offers Set as URL only for URL tags in a Button block', async () => {
		const { closeCallback } = renderList( {
			selectedBlockName: 'core/button',
		} );

		expect(
			within( getRow( 'Customer Email' ) ).queryByRole( 'button', {
				name: 'Set as URL',
			} )
		).not.toBeInTheDocument();

		await userEvent.click(
			within( getRow( 'Payment URL' ) ).getByRole( 'button', {
				name: 'Set as URL',
			} )
		);

		expect( updateBlockAttributes ).toHaveBeenCalledWith( 'block-1', {
			url: '[woocommerce/order-payment-url]',
		} );
		expect( closeCallback ).toHaveBeenCalled();
	} );

	it( 'hides Set as URL outside a Button block', () => {
		renderList();

		expect(
			screen.queryByRole( 'button', { name: 'Set as URL' } )
		).not.toBeInTheDocument();
	} );
} );
