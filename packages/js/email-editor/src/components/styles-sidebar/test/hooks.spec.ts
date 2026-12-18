/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useHasBackgroundScreen } from '../hooks';
import { useHasStylesBackgroundPanel } from '../../../private-apis';

let mockThemeSettings: Record< string, unknown > = {};

jest.mock( '@wordpress/data', () => ( {
	useSelect: ( mapSelect ) =>
		mapSelect( () => ( {
			getTheme: () => ( { settings: mockThemeSettings } ),
		} ) ),
} ) );

jest.mock( '../../../store', () => ( {
	storeName: 'email-editor/editor',
} ) );

jest.mock( '../../../private-apis', () => ( {
	useHasStylesBackgroundPanel: jest.fn(),
} ) );

describe( 'useHasBackgroundScreen', () => {
	beforeEach( () => {
		jest.mocked( useHasStylesBackgroundPanel ).mockReset();
	} );

	it( 'asks core with the theme color settings and background images and gradients off', () => {
		mockThemeSettings = { color: { background: false, text: true } };
		jest.mocked( useHasStylesBackgroundPanel ).mockReturnValue( false );

		const { result } = renderHook( () => useHasBackgroundScreen() );

		expect( result.current ).toBe( false );
		expect( useHasStylesBackgroundPanel ).toHaveBeenCalledWith( {
			color: { background: false, text: true },
			background: {
				backgroundImage: false,
				backgroundSize: false,
				gradient: false,
			},
		} );
	} );

	it( 'shows the screen when core reports a background control', () => {
		mockThemeSettings = { color: { background: true } };
		jest.mocked( useHasStylesBackgroundPanel ).mockReturnValue( true );

		const { result } = renderHook( () => useHasBackgroundScreen() );

		expect( result.current ).toBe( true );
	} );
} );
