/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useStyleProps } from '../use-style-props';

describe( 'useStyleProps shadow support', () => {
	it.each( [
		[ '4px 4px 8px #123456', '4px 4px 8px #123456' ],
		[ 'var:preset|shadow|natural', 'var(--wp--preset--shadow--natural)' ],
	] )( 'applies and clears shadow %s', ( shadow, expected ) => {
		const { result, rerender } = renderHook(
			( props ) => useStyleProps( props ),
			{ initialProps: { style: { shadow } } }
		);

		expect( result.current.style.boxShadow ).toBe( expected );

		rerender( { style: { shadow: '' } } );

		expect( result.current.style.boxShadow ).toBeUndefined();
	} );
} );
