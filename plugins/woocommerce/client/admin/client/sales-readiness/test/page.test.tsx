/**
 * External dependencies
 */
import { render } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import SalesReadiness from '../index';
import SalesReadinessOverview from '../overview';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@woocommerce/tracks', () => ( { recordEvent: jest.fn() } ) );

const parent = {
	href: 'http://example.org/wp-admin/admin.php?page=wc-settings&tab=ai-tools',
	text: 'AI tools',
};

describe( 'SalesReadiness', () => {
	it( 'shows no spinner while the page loads its view', () => {
		( apiFetch as unknown as jest.Mock ).mockReturnValue(
			new Promise( () => undefined )
		);
		const { container } = render( <SalesReadiness parent={ parent } /> );

		expect( container.querySelector( '.components-spinner' ) ).toBeNull();
		expect( container ).toHaveTextContent( 'AI shopping health' );
	} );

	it( 'leads back to AI tools from its breadcrumb', () => {
		( apiFetch as unknown as jest.Mock ).mockReturnValue(
			new Promise( () => undefined )
		);
		const { getByRole } = render( <SalesReadiness parent={ parent } /> );

		expect( getByRole( 'link', { name: 'AI tools' } ) ).toHaveAttribute(
			'href',
			parent.href
		);
		expect(
			getByRole( 'heading', { level: 1, name: 'AI shopping health' } )
		).toBeInTheDocument();
	} );

	it( 'shows no spinner while the AI tools Overview loads its view', () => {
		( apiFetch as unknown as jest.Mock ).mockReturnValue(
			new Promise( () => undefined )
		);
		const { container } = render( <SalesReadinessOverview /> );

		expect( container.querySelector( '.components-spinner' ) ).toBeNull();
		expect( container ).toBeEmptyDOMElement();
	} );
} );
