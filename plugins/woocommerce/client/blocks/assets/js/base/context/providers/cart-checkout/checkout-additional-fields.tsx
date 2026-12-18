/**
 * External dependencies
 */
import { createContext, useContext, useMemo } from '@wordpress/element';
import type { ReactNode } from 'react';

type CheckoutAdditionalFields = {
	register: ( ids: string[] ) => () => void;
	getIds: () => string[];
};

const CheckoutAdditionalFieldsContext =
	createContext< CheckoutAdditionalFields | null >( null );

export const useCheckoutAdditionalFields = () =>
	useContext( CheckoutAdditionalFieldsContext );

export const CheckoutAdditionalFieldsProvider = ( {
	children,
}: {
	children: ReactNode;
} ) => {
	const registry = useMemo< CheckoutAdditionalFields >( () => {
		const mountedFields = new Set< string[] >();
		return {
			register: ( ids ) => {
				mountedFields.add( ids );
				return () => {
					mountedFields.delete( ids );
				};
			},
			getIds: () => [ ...new Set( [ ...mountedFields ].flat() ) ],
		};
	}, [] );

	return (
		<CheckoutAdditionalFieldsContext.Provider value={ registry }>
			{ children }
		</CheckoutAdditionalFieldsContext.Provider>
	);
};
