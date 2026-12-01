/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useUser } from '../use-user';

const mockGetCurrentUser = jest.fn();

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useSelect: ( callback: ( select: () => unknown ) => unknown ) =>
		callback( () => ( {
			getCurrentUser: mockGetCurrentUser,
			hasStartedResolution: jest.fn().mockReturnValue( true ),
			hasFinishedResolution: jest.fn().mockReturnValue( false ),
		} ) ),
} ) );

describe( 'useUser() hook', () => {
	describe( 'currentUserCan', () => {
		it( 'returns false without throwing while the current user is an unresolved empty record', () => {
			// core-data's current user is `{}` until it resolves.
			mockGetCurrentUser.mockReturnValue( {} );
			const { result } = renderHook( () => useUser() );

			expect(
				result.current.currentUserCan( 'manage_woocommerce' )
			).toBe( false );
		} );

		it( 'returns false when the current user is undefined', () => {
			mockGetCurrentUser.mockReturnValue( undefined );
			const { result } = renderHook( () => useUser() );

			expect(
				result.current.currentUserCan( 'manage_woocommerce' )
			).toBe( false );
		} );

		it( 'returns whether the current user has the capability', () => {
			mockGetCurrentUser.mockReturnValue( {
				id: 1,
				is_super_admin: false,
				capabilities: { manage_woocommerce: true },
			} );
			const { result } = renderHook( () => useUser() );

			expect(
				result.current.currentUserCan( 'manage_woocommerce' )
			).toBe( true );
			expect( result.current.currentUserCan( 'manage_options' ) ).toBe(
				false
			);
		} );

		it( 'returns true for a super admin', () => {
			mockGetCurrentUser.mockReturnValue( {
				id: 1,
				is_super_admin: true,
			} );
			const { result } = renderHook( () => useUser() );

			expect( result.current.currentUserCan( 'manage_options' ) ).toBe(
				true
			);
		} );
	} );
} );
