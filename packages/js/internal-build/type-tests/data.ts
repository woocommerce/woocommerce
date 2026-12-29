/**
 * External dependencies
 */
import {
	createReduxStore,
	dispatch,
	resolveSelect,
	suspendSelect,
	useDispatch,
	useRegistry,
	useSelect,
} from '@wordpress/data';

/**
 * Internal dependencies
 */
import type { Equal, Expect } from './assertions';

// Adapted from the options store's withOptionsHydration and updateOptions.
type Options = Record< string, string >;

const optionsStore = createReduxStore( 'wc/admin/options', {
	reducer: ( state: Options = {} ) => state,
	selectors: {
		getOption: ( state: Options, name: string ) => state[ name ],
	},
	actions: {
		*updateOptions( options: Options ) {
			yield { type: 'RECEIVE_OPTIONS', options };
			return { success: true };
		},
	},
} );

declare module '@wordpress/data' {
	interface StoreRegistry {
		'wc/admin/options': typeof optionsStore;
	}
}

const optionName = 'woocommerce_currency';

export function useOptionsStoreTypes() {
	const registry = useRegistry();
	const { getOption, hasFinishedResolution } =
		registry.select( 'wc/admin/options' );
	const option = getOption( optionName );
	const hasResolved = hasFinishedResolution( 'getOption', [ optionName ] );
	const selectedOption = useSelect( ( select ) =>
		select( optionsStore ).getOption( optionName )
	);
	const update = useDispatch()( optionsStore ).updateOptions( {
		[ optionName ]: 'USD',
	} );

	// @ts-expect-error The selector expects a string option name.
	getOption( 42 );

	return { option, hasResolved, selectedOption, update };
}

export const resolvedOption =
	resolveSelect( optionsStore ).getOption( optionName );
export const suspendedOption =
	suspendSelect( 'wc/admin/options' ).getOption( optionName );
const { finishResolution } = dispatch( optionsStore );
export const finished = finishResolution( 'getOption', [ optionName ] );

// @ts-expect-error The name must refer to a selector on this store.
void finishResolution( 'getOptions', [ optionName ] );

type OptionsStoreTypes = ReturnType< typeof useOptionsStoreTypes >;

export type DataTypeTests = [
	Expect< Equal< OptionsStoreTypes[ 'option' ], string > >,
	Expect< Equal< OptionsStoreTypes[ 'hasResolved' ], boolean > >,
	Expect< Equal< OptionsStoreTypes[ 'selectedOption' ], string > >,
	Expect<
		Equal< OptionsStoreTypes[ 'update' ], Promise< { success: boolean } > >
	>,
	Expect< Equal< typeof resolvedOption, Promise< string > > >,
	Expect< Equal< typeof suspendedOption, string > >,
	Expect< Equal< typeof finished, Promise< void > > >,
];
