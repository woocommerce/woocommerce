/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { dispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { useValidationNotices } from '../use-validation-notices';

jest.mock( '@wordpress/data', () => ( {
	dispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );
jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );

const createNotice = jest.fn();
const removeNotice = jest.fn();
const getNotices = jest.fn();

function setup( storeNotices: Array< { id: string } > = [] ) {
	getNotices.mockReturnValue( storeNotices );
	( useSelect as jest.Mock ).mockImplementation( ( mapSelect ) =>
		mapSelect( () => ( { getNotices } ) )
	);
	( dispatch as jest.Mock ).mockReturnValue( {
		createNotice,
		removeNotice,
	} );
}

describe( 'useValidationNotices', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'uses the email-validation context by default', () => {
		setup();
		const { result } = renderHook( () => useValidationNotices() );

		result.current.addValidationNotice( 'missing-link', 'Add a link' );
		result.current.removeValidationNotice( 'missing-link' );

		expect( getNotices ).toHaveBeenCalledWith( 'email-validation' );
		expect( createNotice ).toHaveBeenCalledWith( 'error', 'Add a link', {
			id: 'email-validation/missing-link',
			isDismissible: false,
			actions: [],
			context: 'email-validation',
		} );
		expect( removeNotice ).toHaveBeenCalledWith(
			'email-validation/missing-link',
			'email-validation'
		);
	} );

	it( 'uses the given context', () => {
		setup();
		const { result } = renderHook( () => useValidationNotices( 'global' ) );

		result.current.addValidationNotice( 'missing-link', 'Add a link' );
		result.current.removeValidationNotice( 'missing-link' );

		expect( getNotices ).toHaveBeenCalledWith( 'global' );
		expect( createNotice ).toHaveBeenCalledWith(
			'error',
			'Add a link',
			expect.objectContaining( {
				id: 'email-validation/missing-link',
				context: 'global',
			} )
		);
		expect( removeNotice ).toHaveBeenCalledWith(
			'email-validation/missing-link',
			'global'
		);
	} );

	it( 'counts only its own notices in a shared context', () => {
		setup( [
			{ id: 'editor-save' },
			{ id: 'missing-link' },
			{ id: 'email-validation/missing-link' },
		] );
		const { result } = renderHook( () => useValidationNotices( 'global' ) );

		expect( result.current.notices ).toEqual( [
			{ id: 'email-validation/missing-link' },
		] );
		expect( result.current.hasValidationNotice( 'missing-link' ) ).toBe(
			true
		);
		expect( result.current.hasValidationNotice( 'editor-save' ) ).toBe(
			false
		);
	} );

	it( 'reports no validation notice when the context has only other notices', () => {
		setup( [ { id: 'editor-save' }, { id: 'missing-link' } ] );
		const { result } = renderHook( () => useValidationNotices( 'global' ) );

		expect( result.current.notices ).toEqual( [] );
		expect( result.current.hasValidationNotice() ).toBe( false );
		expect( result.current.hasValidationNotice( 'missing-link' ) ).toBe(
			false
		);
	} );
} );
