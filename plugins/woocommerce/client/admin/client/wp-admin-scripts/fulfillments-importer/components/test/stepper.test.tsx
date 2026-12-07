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

		const list = screen.getByRole( 'list', { name: /import steps/i } );
		const items = list.querySelectorAll( 'li' );
		expect( items ).toHaveLength( 4 );

		const current = list.querySelector( '[aria-current="step"]' );
		expect( current ).not.toBeNull();
		expect( current?.textContent ).toContain( 'Mapping' );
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

		const completed = document.querySelectorAll( '.is-completed' );
		expect( completed.length ).toBe( 2 ); // upload + mapping

		const upcoming = document.querySelectorAll( '.is-upcoming' );
		expect( upcoming.length ).toBe( 1 ); // summary
	} );

	it( 'marks the summary as the current step once the import finished', () => {
		render( <Stepper currentStep="summary" /> );
		const current = document.querySelector( '[aria-current="step"]' );
		expect( current?.textContent ).toContain( 'Summary' );
		expect( document.querySelectorAll( '.is-completed' ) ).toHaveLength(
			3
		);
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
