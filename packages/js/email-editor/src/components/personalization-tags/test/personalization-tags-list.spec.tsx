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

// The row's own button: it carries the tag name as its label.
const getRowButton = ( name: string ) =>
	within( getRow( name ) ).getByRole( 'button', { name } );

const openActionsMenu = async ( name: string ) =>
	userEvent.click(
		within( getRow( name ) ).getByRole( 'button', { name: 'Actions' } )
	);

describe( 'PersonalizationTagsList', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'lists every tag with its token and category, sorted by category', () => {
		renderList();

		const rowNames = screen
			.getAllByText( ( content ) =>
				[ 'Customer Email', 'Payment URL', 'Unsubscribe URL' ].includes(
					content
				)
			)
			.map( ( name ) => name.textContent );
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
		expect(
			screen.queryByRole( 'button', { name: 'Next page' } )
		).not.toBeInTheDocument();
	} );

	it( 'splits more than 100 tags into pages', async () => {
		const manyTags = Array.from( { length: 101 }, ( _, index ) => {
			const number = String( index + 1 ).padStart( 3, '0' );
			return createTag(
				`Tag ${ number }`,
				`test/tag-${ number }`,
				'Customer'
			);
		} );
		renderList( { tagList: manyTags } );

		expect( screen.getAllByRole( 'row' ) ).toHaveLength( 100 );
		expect( screen.queryByText( 'Tag 101' ) ).not.toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Next page' } )
		);

		expect( screen.getAllByRole( 'row' ) ).toHaveLength( 1 );
		expect( screen.getByText( 'Tag 101' ) ).toBeInTheDocument();
		expect( recordEvent ).not.toHaveBeenCalled();
		expect( recordEventOnce ).not.toHaveBeenCalled();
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

		await userEvent.click( getRowButton( 'Payment URL' ) );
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
		[
			'clicking its row',
			( name: string ) => userEvent.click( getRowButton( name ) ),
		],
		[
			'pressing Enter on its row',
			async ( name: string ) => {
				getRowButton( name ).focus();
				await userEvent.keyboard( '{Enter}' );
			},
		],
		[
			'clicking its Insert action',
			( name: string ) =>
				userEvent.click(
					within( getRow( name ) ).getByRole( 'button', {
						name: 'Insert',
					} )
				),
		],
	] )( 'inserts a tag by %s', async ( _, activate ) => {
		const { onInsert } = renderList();

		await activate( 'Customer Email' );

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

	it.each( [
		[
			'a Link tag where links are allowed',
			'Unsubscribe URL',
			{ canInsertLink: true },
			[ 'Insert', 'Insert as link' ],
		],
		[
			'a Link tag where links are not allowed',
			'Unsubscribe URL',
			{ canInsertLink: false },
			[ 'Insert' ],
		],
		[
			'a tag in another category',
			'Payment URL',
			{ canInsertLink: true },
			[ 'Insert' ],
		],
		[
			'a URL tag in a Button block',
			'Payment URL',
			{ selectedBlockName: 'core/button' },
			[ 'Insert', 'Set as URL' ],
		],
		[
			'another tag in a Button block',
			'Customer Email',
			{ selectedBlockName: 'core/button' },
			[ 'Insert' ],
		],
	] )(
		'lists the actions that apply to %s in its menu',
		async ( _, name, options, expected ) => {
			renderList( options );

			await openActionsMenu( name );

			const items = await screen.findAllByRole( 'menuitem' );
			expect( items.map( ( item ) => item.textContent ) ).toEqual(
				expected
			);
		}
	);

	it( 'opens the link window from Insert as link', async () => {
		const { closeCallback, openLinkModal } = renderList( {
			canInsertLink: true,
		} );

		await openActionsMenu( 'Unsubscribe URL' );
		await userEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Insert as link' } )
		);

		expect( closeCallback ).toHaveBeenCalled();
		expect( openLinkModal ).toHaveBeenCalledWith( tags[ 2 ] );
		expect( recordEvent ).toHaveBeenCalledWith(
			'personalization_tags_modal_tag_insert_as_link_clicked',
			{
				tag: '[woocommerce/unsubscribe-url]',
				activeCategory: null,
				openedBy: 'block-controls',
			}
		);
		expect( recordEvent ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'sets the button URL from Set as URL', async () => {
		const { closeCallback } = renderList( {
			selectedBlockName: 'core/button',
		} );

		await openActionsMenu( 'Payment URL' );
		await userEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Set as URL' } )
		);

		expect( updateBlockAttributes ).toHaveBeenCalledWith( 'block-1', {
			url: '[woocommerce/order-payment-url]',
		} );
		expect( closeCallback ).toHaveBeenCalled();
		expect( recordEvent ).toHaveBeenCalledWith(
			'personalization_tags_modal_tag_set_as_url_clicked',
			{
				tag: '[woocommerce/order-payment-url]',
				activeCategory: null,
				openedBy: 'block-controls',
			}
		);
		expect( recordEvent ).toHaveBeenCalledTimes( 1 );
	} );
} );
