/**
 * External dependencies
 */
import { createHigherOrderComponent } from '@wordpress/compose';
import { useRegistry } from '@wordpress/data';
import { createElement, useRef } from '@wordpress/element';
import type { ComponentType } from 'react';

/**
 * Internal dependencies
 */
import { store } from './';
import { Options } from './types';

export const useOptionsHydration = ( data: Options ) => {
	const registry = useRegistry();
	const hasHydrated = useRef( false );

	// Hydrate during the first render, not in an effect. A child that selects an
	// option while rendering queues its fetch straight away, and that fetch still
	// runs if the option is hydrated afterwards.
	if ( hasHydrated.current || ! data ) {
		return;
	}
	hasHydrated.current = true;

	const { isResolving, hasFinishedResolution } = registry.select( store );
	const { startResolution, finishResolution, receiveOptions } =
		registry.dispatch( store );

	Object.keys( data ).forEach( ( name ) => {
		if (
			isResolving( 'getOption', [ name ] ) ||
			hasFinishedResolution( 'getOption', [ name ] )
		) {
			return;
		}
		void startResolution( 'getOption', [ name ] );
		void receiveOptions( { [ name ]: data[ name ] } );
		void finishResolution( 'getOption', [ name ] );
	} );
};

export const withOptionsHydration = ( data: Options ) =>
	createHigherOrderComponent<
		ComponentType< Record< string, unknown > >,
		ComponentType< Record< string, unknown > >
	>(
		( OriginalComponent ) => ( props ) => {
			useOptionsHydration( data );

			return <OriginalComponent { ...props } />;
		},
		'withOptionsHydration'
	);
