/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Snackbar from '..';

describe( 'Snackbar', () => {
	it( 'should render the action as a link-style button', () => {
		render(
			<Snackbar actions={ [ { label: 'Undo' } ] }>Message</Snackbar>
		);

		const action = screen.getByRole( 'button', { name: 'Undo' } );

		expect( action ).toHaveClass(
			'components-snackbar__action',
			'is-link'
		);
		expect( action ).not.toHaveClass( 'is-tertiary' );
	} );
} );
