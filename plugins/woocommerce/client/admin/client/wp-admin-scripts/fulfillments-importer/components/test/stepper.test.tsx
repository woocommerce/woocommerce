/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Stepper from '../stepper';

describe( 'Stepper', () => {
	it( 'renders the four steps in an ordered list with the active one marked aria-current', () => {
		render( <Stepper currentStep="mapping" /> );

		expect(
			screen.getByRole( 'list', { name: /import steps/i } )
		).toBeInTheDocument();
		const items = screen.getAllByRole( 'listitem' );
		expect( items ).toHaveLength( 4 );

		const current = items.filter(
			( item ) => item.getAttribute( 'aria-current' ) === 'step'
		);
		expect( current ).toHaveLength( 1 );
		expect( current[ 0 ] ).toHaveTextContent( 'Mapping' );
	} );

	// Safari drops the list role of a list without markers unless it is set.
	it( 'sets the list role on the unstyled list', () => {
		render( <Stepper currentStep="upload" /> );

		expect(
			screen.getByRole( 'list', { name: /import steps/i } )
		).toHaveAttribute( 'role', 'list' );
	} );

	it( 'marks earlier steps as completed and later as upcoming', () => {
		render( <Stepper currentStep="import" /> );

		const items = screen.getAllByRole( 'listitem' );
		expect( items[ 0 ] ).toHaveClass( 'is-completed' );
		expect( items[ 1 ] ).toHaveClass( 'is-completed' );
		expect( items[ 2 ] ).toHaveClass( 'is-current' );
		expect( items[ 3 ] ).toHaveClass( 'is-upcoming' );
	} );

	it( 'marks the summary as the current step once the import finished', () => {
		render( <Stepper currentStep="summary" /> );
		const items = screen.getAllByRole( 'listitem' );
		expect( items[ 3 ] ).toHaveAttribute( 'aria-current', 'step' );
		expect( items[ 3 ] ).toHaveTextContent( 'Summary' );
		expect(
			items.filter( ( item ) =>
				item.classList.contains( 'is-completed' )
			)
		).toHaveLength( 3 );
	} );

	it( 'tells assistive tech which steps are completed', () => {
		render( <Stepper currentStep="import" /> );

		const items = screen.getAllByRole( 'listitem' );
		expect( items.map( ( item ) => item.textContent ) ).toEqual( [
			'Upload (completed)',
			'Mapping (completed)',
			'3Import',
			'4Summary',
		] );
	} );
} );
