/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import FormTokenField from '../';

describe( 'FormTokenField messages', () => {
	it.each( [
		{
			name: 'omitted',
			props: {},
			removeLabel: 'Remove item',
			announcement: 'Item removed.',
		},
		{
			name: 'partial',
			props: { messages: { removed: 'Selection cleared.' } },
			removeLabel: 'Remove item',
			announcement: 'Selection cleared.',
		},
		{
			name: 'complete',
			props: {
				messages: {
					added: 'Selection added.',
					removed: 'Selection removed.',
					remove: 'Remove selection',
					__experimentalInvalid: 'Invalid selection',
				},
			},
			removeLabel: 'Remove selection',
			announcement: 'Selection removed.',
		},
	] )(
		'uses the expected removal messages when overrides are $name',
		( { props, removeLabel, announcement } ) => {
			render(
				<FormTokenField
					suggestions={ [ 'Blue' ] }
					value={ [ 'Blue' ] }
					onChange={ jest.fn() }
					{ ...props }
				/>
			);

			fireEvent.click(
				screen.getByRole( 'button', { name: removeLabel } )
			);

			expect( screen.getByText( announcement ) ).toHaveAttribute(
				'aria-live',
				'assertive'
			);
		}
	);
} );
