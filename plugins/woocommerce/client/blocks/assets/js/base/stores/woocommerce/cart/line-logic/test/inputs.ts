/**
 * Internal dependencies
 */
import { computeChange, replayChanges } from '../index';
import {
	cases,
	getPermissions,
	getRecorded,
	getTargets,
} from './helpers/parity';
import type { RecordedCase } from './helpers/parity';

/**
 * Freezes a value and everything it holds, so that a write to it throws.
 *
 * @param value The value.
 * @return The value.
 */
const deepFreeze = < T >( value: T ): T => {
	if ( value && typeof value === 'object' && ! Object.isFrozen( value ) ) {
		Object.freeze( value );
		Object.values( value ).forEach( deepFreeze );
	}
	return value;
};

describe( 'line logic inputs', () => {
	it( 'are left as they were, and nothing is sent', () => {
		const fetchSpy = jest.spyOn( window, 'fetch' );
		const openSpy = jest.spyOn( XMLHttpRequest.prototype, 'open' );

		for ( const parityCase of cases ) {
			const recorded: RecordedCase = deepFreeze(
				JSON.parse( JSON.stringify( getRecorded( parityCase ) ) )
			);
			const before = JSON.stringify( recorded );
			const changes = deepFreeze(
				recorded.changes.map( ( { change } ) => change )
			);
			const targets = deepFreeze(
				Object.values( getTargets( parityCase, recorded ) )
			);

			for ( const change of changes ) {
				const result = computeChange(
					recorded.cart,
					recorded.products,
					change
				);
				targets.forEach( ( target ) =>
					result.quantityInCart( target )
				);
			}
			for ( const replay of parityCase.replays ?? [] ) {
				const result = replayChanges(
					recorded.cart,
					recorded.products,
					changes,
					deepFreeze( getPermissions( replay.permissions, recorded ) )
				);
				targets.forEach( ( target ) =>
					result.quantityInCart( target )
				);
			}

			expect( JSON.stringify( recorded ) ).toBe( before );
		}

		expect( fetchSpy ).not.toHaveBeenCalled();
		expect( openSpy ).not.toHaveBeenCalled();
	} );
} );
