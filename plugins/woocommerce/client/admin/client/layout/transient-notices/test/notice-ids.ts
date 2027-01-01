/**
 * External dependencies
 */
import { createRegistry, dispatch, select } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import '@woocommerce/notices';

describe( 'generated notice ids', () => {
	// TransientNotices lists both stores together and dismisses a notice by removing its id from both.
	it( 'do not clash between core/notices and core/notices2', () => {
		// The shared test setup stubs core/notices in the default registry.
		const registry = createRegistry();
		registry.register( noticesStore );

		registry.dispatch( noticesStore ).createNotice( 'info', 'First' );
		dispatch( 'core/notices2' ).createNotice( 'info', 'Second' );

		const [ notice ] = registry.select( noticesStore ).getNotices();
		const [ notice2 ] = select( 'core/notices2' ).getNotices();

		expect( notice.content ).toBe( 'First' );
		expect( notice2.content ).toBe( 'Second' );
		expect( notice2.id ).not.toBe( notice.id );
	} );
} );
