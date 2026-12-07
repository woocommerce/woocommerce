/**
 * External dependencies
 */
import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import AiShopping from '../ai-shopping';
import { trackReadiness } from '../tracks';
import type { ShoppingView } from '../types';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( '../tracks', () => ( { trackReadiness: jest.fn() } ) );
const mockedTrack = trackReadiness as jest.Mock;
const mockCreateSuccessNotice = jest.fn();
jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	dispatch: () => ( { createSuccessNotice: mockCreateSuccessNotice } ),
} ) );

const mockedFetch = apiFetch as unknown as jest.Mock;

const step = (
	fields: Partial< ShoppingView[ 'checklist' ][ 'steps' ][ number ] >
) => ( {
	id: 'https',
	state: 'required' as const,
	title: 'Use a secure connection (HTTPS)',
	badge: { intent: 'low' as const, text: 'Required' },
	lines: [ 'AI assistants only connect to stores with a secure connection.' ],
	link: {
		href: '/wp-admin/site-health.php',
		text: 'View Site Health',
		sr: '',
	},
	...fields,
} );

const pages = [
	{ value: '', label: 'Choose a page' },
	{ value: '12', label: 'Returns' },
];

const view = ( fields: Partial< ShoppingView > = {} ): ShoppingView => ( {
	parent: {
		href: '/wp-admin/admin.php?page=wc-settings&tab=ai-tools',
		text: 'AI tools',
	},
	title: 'AI shopping',
	description: 'Control how AI assistants shop your store.',
	ucp: {
		enabled: false,
		requirements: [
			{
				id: 'https',
				text: 'Needs HTTPS',
				link: {
					href: '/wp-admin/site-health.php',
					text: 'View Site Health',
				},
			},
		],
		title: 'Allow AI assistants to shop your store',
		description: 'Your products can be found by AI assistants.',
		learn_more: {
			href: 'https://woocommerce.com/document/woocommerce-ai/agentic-commerce/',
			text: 'Learn how it works',
		},
		turned_on: 'AI assistants can now shop your store.',
		turned_off: 'AI assistants can no longer shop your store.',
		path: '/wc/v3/agent-readiness/ucp',
		error_on:
			'AI shopping wasn’t turned on. Reload the page and try again.',
		error_off:
			'AI shopping wasn’t turned off. Reload the page and try again.',
		unsaved: 'Save your changes to see the updated status.',
	},
	coming_soon: null,
	visibility: {
		title: 'Product visibility',
		description: 'AI assistants can see the same products as shoppers.',
		empty: null,
		counts: [
			{
				id: 'available',
				label: 'Visible',
				count: '8,400',
				note: '',
				tip: '',
				tip_label: '',
				link: {
					href: '/edit.php?agent_readiness=available',
					text: 'View products',
				},
			},
			{
				id: 'hidden',
				label: 'Hidden',
				count: '2',
				note: '',
				tip: 'Products set to Hidden in Catalog visibility.',
				tip_label: 'More information about hidden products',
				link: {
					href: '/edit.php?agent_readiness=hidden',
					text: 'View products',
				},
			},
		],
	},
	checklist: {
		title: 'Setup checklist',
		badge: { intent: 'none', text: '1 step left' },
		summary:
			'Finish 1 required step to get your store ready for AI shopping.',
		steps: [ step( {} ) ],
		done: [
			{
				id: 'guest_checkout',
				title: 'Allow guest checkout',
				text: 'Guest checkout lets shoppers pay.',
			},
		],
		show_done: 'Show 1 completed step',
		hide_done: 'Hide completed steps',
	},
	policies: {
		title: 'Store policies',
		description: 'AI assistants share these pages with shoppers.',
		fields: [
			{
				id: 'woocommerce_refund_returns_page_id',
				name: 'woocommerce_refund_returns_page_id',
				label: 'Refund and returns policy',
				value: '',
				options: pages,
			},
			{
				id: 'woocommerce_terms_page_id',
				name: 'woocommerce_terms_page_id',
				label: 'Terms and conditions',
				value: '12',
				options: pages,
			},
		],
	},
	connection: {
		title: 'Connection URL',
		description: 'A separate address, just for AI assistants.',
		url: 'https://example.com/.well-known/ucp',
		copy: 'Copy',
		copied: 'Copied',
		test: {
			href: 'https://ucpplayground.com',
			text: 'Test the connection in UCP Playground',
		},
	},
	...fields,
} );

const renderPage = ( data: ShoppingView ) =>
	render(
		<form id="mainform">
			<AiShopping view={ data } />
		</form>
	);

const save = () => screen.getByRole( 'button', { name: 'Save' } );
const toggle = () =>
	screen.getByRole( 'checkbox', {
		name: /Allow AI assistants to shop your store/,
	} );

describe( 'AiShopping', () => {
	const { location } = window;

	beforeEach( () => {
		mockedFetch.mockReset();
		mockCreateSuccessNotice.mockReset();
		window.sessionStorage.clear();
		Object.defineProperty( window, 'location', {
			configurable: true,
			value: {
				...location,
				href: 'https://example.com/wp-admin/admin.php?page=wc-settings#x',
				hash: '',
				assign: jest.fn(),
			},
		} );
	} );

	afterEach( () => {
		window.onbeforeunload = null;
		Object.defineProperty( window, 'location', {
			configurable: true,
			value: location,
		} );
	} );

	it( 'shows the trail back to AI tools, and Save, off until a field changes, posting the settings form', () => {
		renderPage( view() );

		expect(
			screen.getByRole( 'link', { name: 'AI tools' } )
		).toHaveAttribute( 'href', view().parent.href );
		expect(
			screen.getByRole( 'heading', { level: 1, name: 'AI shopping' } )
		).toBeInTheDocument();
		expect( save() ).toHaveAttribute( 'form', 'mainform' );
		expect( save() ).toHaveAttribute( 'name', 'save' );
		expect( save() ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'lets the switch turn on while required steps are left, and lists them with Required and where to fix them', () => {
		renderPage( view( { ucp: { ...view().ucp, requirements: [] } } ) );

		expect( toggle() ).not.toBeChecked();
		expect( toggle() ).not.toBeDisabled();
		expect(
			screen.getByText(
				'Finish 1 required step to get your store ready for AI shopping.'
			)
		).toBeInTheDocument();
		expect( screen.getByText( '1 step left' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Required' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'View Site Health' } )
		).toHaveAttribute( 'href', '/wp-admin/site-health.php' );
		expect( screen.queryByText( /sales readiness/i ) ).toBeNull();
	} );

	it( 'names the policy a draft page’s Edit page button is for, for screen readers', () => {
		renderPage(
			view( {
				checklist: {
					...view().checklist,
					steps: [
						step( {
							id: 'refund_returns_page',
							state: 'open',
							badge: null,
							title: 'Publish your refund and returns policy page',
							link: {
								href: '/post.php?post=5&action=edit',
								text: 'Edit page',
								sr: 'Edit your refund and returns policy page',
							},
						} ),
					],
				},
			} )
		);

		const link = screen.getByRole( 'link', {
			name: 'Edit page',
			description: 'Edit your refund and returns policy page',
		} );
		expect( link ).toHaveAccessibleName( 'Edit page' );
		expect( link ).toHaveAttribute(
			'href',
			'/post.php?post=5&action=edit'
		);
		expect( screen.queryByText( 'Required' ) ).toBeNull();
	} );

	const comingSoon = {
		text: 'Your store is in coming soon mode, so AI assistants can’t find your products yet.',
		text_on:
			'Your store is in coming soon mode. Shoppers can’t see it yet, but AI assistants can already search your products and build carts.',
		link: {
			href: '/wp-admin/admin.php?page=wc-settings&tab=site-visibility',
			text: 'Change site visibility',
		},
	};

	it( 'in coming soon mode with AI shopping on, says AI assistants can already search the products', () => {
		renderPage(
			view( {
				ucp: { ...view().ucp, enabled: true },
				coming_soon: comingSoon,
			} )
		);

		expect(
			screen.getByText(
				/AI assistants can already search your products/,
				{
					selector: 'span',
				}
			)
		).toBeInTheDocument();
		expect(
			screen.queryByText( /can’t find your products/ )
		).not.toBeInTheDocument();
	} );

	it( 'says what to do in coming soon mode, with a way to change site visibility', () => {
		renderPage(
			view( {
				coming_soon: comingSoon,
			} )
		);

		expect(
			screen.getByText( /AI assistants can’t find your products yet/, {
				selector: 'span',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'Change site visibility' } )
		).toHaveAttribute(
			'href',
			'/wp-admin/admin.php?page=wc-settings&tab=site-visibility'
		);
	} );

	it( 'with every step done and AI shopping on, has no steps left and folds the completed ones', () => {
		renderPage(
			view( {
				ucp: {
					...view().ucp,
					enabled: true,
					requirements: [],
				},
				checklist: {
					...view().checklist,
					badge: null,
					summary: 'Your store is ready for AI shopping.',
					steps: [],
				},
			} )
		);

		expect( toggle() ).toBeChecked();
		expect( toggle() ).not.toBeDisabled();
		expect( screen.queryByText( /can now shop/ ) ).toBeNull();
		expect( screen.queryByText( /step left/ ) ).toBeNull();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Show 1 completed step' } )
		);
		expect(
			screen.getByText( 'Allow guest checkout' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Hide completed steps' } )
		).toBeInTheDocument();
	} );

	it( 'says product counts come after the first check, before there is a report', () => {
		renderPage(
			view( {
				visibility: {
					...view().visibility,
					empty: 'Product counts show after the first AI shopping health check.',
					counts: [],
				},
			} )
		);

		expect(
			screen.getByText(
				'Product counts show after the first AI shopping health check.'
			)
		).toBeInTheDocument();
		expect( screen.queryByText( 'View products' ) ).toBeNull();
	} );

	it( 'shows each count with a link to its products, and explains the ones that need it in a popover button', () => {
		renderPage( view() );

		expect( screen.getByText( '8,400' ) ).toBeInTheDocument();
		expect(
			screen.getAllByRole( 'link', { name: 'View products' } )
		).toHaveLength( 2 );
		expect(
			screen.getByRole( 'button', {
				name: 'More information about hidden products',
			} )
		).toBeInTheDocument();
	} );

	it( 'shows a count’s note under it, as in coming soon mode', () => {
		const [ visible, ...rest ] = view().visibility.counts;
		renderPage(
			view( {
				visibility: {
					...view().visibility,
					counts: [
						{ ...visible, note: 'Visible once your store is live' },
						...rest,
					],
				},
			} )
		);

		expect( screen.getByText( '8,400' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'Visible once your store is live' )
		).toBeInTheDocument();
	} );

	it( 'opens a count’s popover with its text and no heading', async () => {
		renderPage( view() );

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'More information about hidden products',
			} )
		);

		expect(
			await screen.findByText(
				'Products set to Hidden in Catalog visibility.'
			)
		).toBeInTheDocument();
		// The title stays for screen readers only.
		expect( screen.getByText( 'More information' ) ).toHaveAttribute(
			'data-visually-hidden'
		);
	} );

	it( 'submits the policy pages as the settings fields, and warns before leaving once one changes', () => {
		const { container } = renderPage(
			view( {
				policies: {
					...view().policies,
					// No published pages to choose from.
					fields: view().policies.fields.map( ( field ) => ( {
						...field,
						value: '',
						options: [ pages[ 0 ] ],
					} ) ),
				},
			} )
		);
		const input = ( id: string ) =>
			container.querySelector( `input[type="hidden"][name="${ id }"]` );

		expect(
			input( 'woocommerce_refund_returns_page_id' )?.getAttribute(
				'value'
			)
		).toBe( '' );
		expect(
			input( 'woocommerce_terms_page_id' )?.getAttribute( 'value' )
		).toBe( '' );
		expect(
			screen.getByRole( 'combobox', {
				name: 'Refund and returns policy',
			} )
		).toBeInTheDocument();
		expect( window.onbeforeunload ).toBeNull();
	} );

	it( 'marks the form changed when a policy page is chosen, and lets Save leave without the prompt', () => {
		const { container } = renderPage( view() );

		fireEvent.change(
			screen.getByRole( 'combobox', {
				name: 'Refund and returns policy',
			} ),
			{ target: { value: '12' } }
		);

		expect(
			container.querySelector(
				'input[name="woocommerce_refund_returns_page_id"]'
			)?.value
		).toBe( '12' );
		expect(
			container.querySelector( 'input[name="woocommerce_terms_page_id"]' )
				?.value
		).toBe( '12' );
		expect( save() ).not.toHaveAttribute( 'aria-disabled', 'true' );
		expect( typeof window.onbeforeunload ).toBe( 'function' );

		save().addEventListener( 'click', ( event ) => event.preventDefault() );
		fireEvent.click( save() );
		expect( window.onbeforeunload ).toBeNull();
	} );

	it( 'saves the switch on its own and reloads the page', async () => {
		mockedFetch.mockResolvedValue( { enabled: true } );
		renderPage( view() );

		fireEvent.click( toggle() );
		await waitFor( () => expect( mockedFetch ).toHaveBeenCalled() );
		await screen.findByRole( 'checkbox', { name: /Allow AI assistants/ } );

		expect( mockedFetch ).toHaveBeenCalledWith( {
			path: '/wc/v3/agent-readiness/ucp',
			method: 'POST',
			data: { enabled: true },
		} );
		expect( window.location.assign ).toHaveBeenCalledWith(
			'https://example.com/wp-admin/admin.php?page=wc-settings'
		);
		expect(
			window.sessionStorage.getItem( 'wc-ai-shopping-snackbar' )
		).toBe( 'AI assistants can now shop your store.' );
		expect( mockCreateSuccessNotice ).not.toHaveBeenCalled();
	} );

	it( 'does not say AI assistants can shop the store when it turns on but needs attention', async () => {
		mockedFetch.mockResolvedValue( {
			enabled: true,
			status: 'needs_attention',
		} );
		renderPage( view() );

		fireEvent.click( toggle() );
		await waitFor( () => expect( mockedFetch ).toHaveBeenCalled() );
		await screen.findByRole( 'checkbox', { name: /Allow AI assistants/ } );

		expect( window.location.assign ).toHaveBeenCalledWith(
			'https://example.com/wp-admin/admin.php?page=wc-settings'
		);
		expect(
			window.sessionStorage.getItem( 'wc-ai-shopping-snackbar' )
		).toBeNull();
		expect( mockCreateSuccessNotice ).not.toHaveBeenCalled();
	} );

	it( 'with unsaved fields, does not say AI assistants can shop the store when it turns on but needs attention, and says to save', async () => {
		mockedFetch.mockResolvedValue( {
			enabled: true,
			status: 'needs_attention',
		} );
		renderPage( view() );
		fireEvent.change(
			screen.getByRole( 'combobox', {
				name: 'Refund and returns policy',
			} ),
			{ target: { value: '12' } }
		);

		fireEvent.click( toggle() );
		await waitFor( () => expect( mockedFetch ).toHaveBeenCalled() );
		await screen.findByRole( 'checkbox', { name: /Allow AI assistants/ } );

		expect( window.location.assign ).not.toHaveBeenCalled();
		expect( toggle() ).toBeChecked();
		expect( mockCreateSuccessNotice ).not.toHaveBeenCalled();
		expect(
			window.sessionStorage.getItem( 'wc-ai-shopping-snackbar' )
		).toBeNull();
		expect(
			screen.getByText( 'Save your changes to see the updated status.' )
		).toBeInTheDocument();
	} );

	it( 'shows the switch’s snackbar on the page that loads after it saves, once', () => {
		window.sessionStorage.setItem(
			'wc-ai-shopping-snackbar',
			'AI assistants can no longer shop your store.'
		);
		renderPage( view() );

		expect( mockCreateSuccessNotice ).toHaveBeenCalledTimes( 1 );
		expect( mockCreateSuccessNotice ).toHaveBeenCalledWith(
			'AI assistants can no longer shop your store.',
			{ type: 'snackbar' }
		);
		expect(
			window.sessionStorage.getItem( 'wc-ai-shopping-snackbar' )
		).toBeNull();
	} );

	it( 'does not reload over unsaved fields, and says to save them', async () => {
		mockedFetch.mockResolvedValue( { enabled: false } );
		renderPage( view( { ucp: { ...view().ucp, enabled: true } } ) );
		fireEvent.change(
			screen.getByRole( 'combobox', {
				name: 'Refund and returns policy',
			} ),
			{ target: { value: '12' } }
		);
		expect(
			screen.getByRole( 'textbox', { name: 'Connection URL' } )
		).toBeInTheDocument();

		fireEvent.click( toggle() );
		await waitFor( () => expect( mockedFetch ).toHaveBeenCalled() );
		await screen.findByRole( 'checkbox', { name: /Allow AI assistants/ } );

		expect( window.location.assign ).not.toHaveBeenCalled();
		expect( toggle() ).not.toBeChecked();
		expect( mockCreateSuccessNotice ).toHaveBeenCalledWith(
			'AI assistants can no longer shop your store.',
			{ type: 'snackbar' }
		);
		expect(
			screen.getByText( 'Save your changes to see the updated status.' )
		).toBeInTheDocument();
		// The address stops answering once it is off, even before the page reloads.
		expect(
			screen.queryByRole( 'textbox', { name: 'Connection URL' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'link', {
				name: /Test the connection in UCP Playground/,
			} )
		).not.toBeInTheDocument();
	} );

	it( 'warns about each required step left, on or off, in the switch’s description, with where to fix it', () => {
		for ( const enabled of [ false, true ] ) {
			// So each pass checks its own click.
			mockedTrack.mockClear();
			const { unmount } = renderPage(
				view( { ucp: { ...view().ucp, enabled } } )
			);

			expect( toggle() ).not.toBeDisabled();
			expect( toggle() ).toHaveAccessibleDescription(
				/Needs HTTPS View Site Health/
			);
			const links = screen.getAllByRole( 'link', {
				name: 'View Site Health',
			} );
			// The warning's link, and the Setup checklist step's.
			expect( links ).toHaveLength( 2 );
			expect( links[ 0 ] ).toHaveAttribute(
				'href',
				'/wp-admin/site-health.php'
			);
			fireEvent.click( links[ 0 ] );
			expect( mockedTrack ).toHaveBeenCalledWith( 'link_clicked', {
				surface: 'shopping',
				area: 'requirement',
				check_id: 'https',
			} );
			unmount();
		}

<<<<<<< HEAD
		expect( toggle() ).not.toBeChecked();
		expect( toggle() ).not.toBeDisabled();
		expect(
			screen.getByText( 'Finish the required steps first.' )
		).toBeInTheDocument();
		expect( window.location.assign ).not.toHaveBeenCalled();
=======
		renderPage( view( { ucp: { ...view().ucp, requirements: [] } } ) );
		expect( screen.queryByText( 'Needs HTTPS' ) ).toBeNull();
>>>>>>> 9e44c73381 (AI shopping: on by default for new stores, switch never disabled, connection URL and store access while off (#71850))
	} );

	it( 'says which way the switch failed when there is no reason to give, such as when offline', async () => {
		mockedFetch.mockRejectedValue( {
			code: 'fetch_error',
			message: 'You are probably offline.',
		} );
		renderPage( view() );

		fireEvent.click( toggle() );
		await screen.findByText(
			'AI shopping wasn’t turned on. Reload the page and try again.'
		);
		expect( toggle() ).not.toBeChecked();
	} );

	it( 'says AI shopping was not turned off when turning it off fails', async () => {
		mockedFetch.mockRejectedValue( {
			code: 'internal_server_error',
			message: 'There has been a critical error.',
		} );
		renderPage( view( { ucp: { ...view().ucp, enabled: true } } ) );

		fireEvent.click( toggle() );
		await screen.findByText(
			'AI shopping wasn’t turned off. Reload the page and try again.'
		);
		expect( toggle() ).toBeChecked();
	} );

	it( 'shows the connection URL read only, with Copy and a link to test it', () => {
		renderPage( view( { ucp: { ...view().ucp, enabled: true } } ) );

		const url = screen.getByRole( 'textbox', { name: 'Connection URL' } );
		expect( url ).toHaveValue( 'https://example.com/.well-known/ucp' );
		expect( url ).toHaveAttribute( 'readonly' );
		expect(
			screen.getByRole( 'button', { name: 'Copy' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', {
				name: /Test the connection in UCP Playground/,
			} )
		).toHaveAttribute( 'href', 'https://ucpplayground.com' );
		expect(
			screen.getByRole( 'link', { name: /Learn how it works/ } )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woocommerce-ai/agentic-commerce/'
		);
	} );

	it( 'shows no connection URL or test link while AI shopping is off, only why', () => {
		renderPage(
			view( {
				connection: {
					...view().connection,
					description: 'Available once AI shopping is on.',
					url: '',
				},
			} )
		);

		expect(
			screen.getByText( 'Available once AI shopping is on.' )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'textbox', { name: 'Connection URL' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Copy' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'link', {
				name: /Test the connection in UCP Playground/,
			} )
		).not.toBeInTheDocument();
	} );

	it( 'records the Setup checklist, product visibility, Learn how it works, coming soon and connection URL clicks', () => {
		mockedTrack.mockClear();
		renderPage(
			view( {
				ucp: { ...view().ucp, enabled: true, requirements: [] },
				coming_soon: {
					text: 'Your store is in coming soon mode.',
					text_on:
						'Your store is in coming soon mode. AI assistants can search it.',
					link: {
						href: '/wp-admin/admin.php?page=wc-settings&tab=site-visibility',
						text: 'Change site visibility',
					},
				},
			} )
		);
		const click = ( name: string | RegExp, index = 0 ) =>
			fireEvent.click( screen.getAllByRole( 'link', { name } )[ index ] );

		click( 'View Site Health' );
		click( 'View products', 1 );
		click( /Learn how it works/ );
		click( 'Change site visibility' );
		click( /Test the connection in UCP Playground/ );
		fireEvent.click( screen.getByRole( 'button', { name: 'Copy' } ) );

		const calls = mockedTrack.mock.calls.map( ( [ name, props ] ) => [
			name,
			props,
		] );
		expect( calls ).toEqual( [
			[
				'link_clicked',
				{
					surface: 'shopping',
					area: 'setup',
					check_id: 'https',
					state: 'required',
				},
			],
			[
				'link_clicked',
				{
					surface: 'shopping',
					area: 'product_visibility',
					count_id: 'hidden',
				},
			],
			[ 'link_clicked', { surface: 'shopping', area: 'learn_more' } ],
			[ 'link_clicked', { surface: 'shopping', area: 'coming_soon' } ],
			[
				'link_clicked',
				{ surface: 'shopping', area: 'connection_url_test' },
			],
			[
				'link_clicked',
				{ surface: 'shopping', area: 'connection_url_copy' },
			],
		] );
	} );

	it( 'goes to a policy field from a link, on load and from the Setup checklist on this page', () => {
		const scroll = jest.fn();
		Element.prototype.scrollIntoView = scroll;
		window.location.hash = '#woocommerce_terms_page_id';
		renderPage( view() );

		expect( scroll ).toHaveBeenCalled();
		expect( document.activeElement ).toBe(
			screen.getByLabelText( 'Terms and conditions' )
		);

		scroll.mockClear();
		window.location.hash = '#woocommerce_refund_returns_page_id';
		act( () => {
			window.dispatchEvent( new HashChangeEvent( 'hashchange' ) );
		} );

		expect( scroll ).toHaveBeenCalled();
		expect( document.activeElement ).toBe(
			screen.getByLabelText( 'Refund and returns policy' )
		);
		window.location.hash = '';
	} );

	it( 'ignores a hash that is not a valid encoded id', () => {
		window.location.hash = '#%E0%A4%A';
		renderPage( view() );

		expect(
			screen.getByLabelText( 'Terms and conditions' )
		).toBeInTheDocument();
		window.location.hash = '';
	} );

	it( 'copies the connection URL, says Copied, then goes back to Copy', async () => {
		jest.useFakeTimers();
		const writeText = jest.fn().mockResolvedValue( undefined );
		Object.defineProperty( navigator, 'clipboard', {
			value: { writeText },
			configurable: true,
		} );
		renderPage( view( { ucp: { ...view().ucp, enabled: true } } ) );

		fireEvent.click( screen.getByRole( 'button', { name: 'Copy' } ) );

		expect( writeText ).toHaveBeenCalledWith(
			'https://example.com/.well-known/ucp'
		);
		expect(
			await screen.findByRole( 'button', { name: 'Copied' } )
		).toBeInTheDocument();
		act( () => {
			jest.advanceTimersByTime( 2000 );
		} );
		expect(
			screen.getByRole( 'button', { name: 'Copy' } )
		).toBeInTheDocument();
		jest.useRealTimers();
	} );

	it( 'keeps Copy when the browser has no clipboard or refuses to write', async () => {
		Object.defineProperty( navigator, 'clipboard', {
			value: undefined,
			configurable: true,
		} );
		renderPage( view( { ucp: { ...view().ucp, enabled: true } } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Copy' } ) );
		expect(
			screen.getByRole( 'button', { name: 'Copy' } )
		).toBeInTheDocument();

		Object.defineProperty( navigator, 'clipboard', {
			value: {
				writeText: jest.fn().mockRejectedValue( new Error( 'denied' ) ),
			},
			configurable: true,
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Copy' } ) );
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Copy' } )
			).toBeInTheDocument()
		);
		expect(
			screen.queryByRole( 'button', { name: 'Copied' } )
		).not.toBeInTheDocument();
	} );
} );
