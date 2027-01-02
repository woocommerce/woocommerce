/**
 * External dependencies
 */
import * as iAPI from '@wordpress/interactivity';
import type { SelectableItemsParentStore } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import { decodeHtmlEntities } from '../../utils/html-entities';
import type {
	ActiveFilterItem,
	FilterItemFields,
	FilterOptionItem,
	ProductFiltersContext,
} from './types';
import { getClosestColor } from './utils/get-closest-color';
import { getFocusableElements } from '../../utils/get-focusable-elements';
import { reload } from '../../utils/navigation';
import { PRODUCT_FILTERS_STORE_NAME } from './constants';

const {
	getContext,
	getElement,
	store,
	getServerContext,
	getConfig,
	withSyncEvent,
} = iAPI;

const BLOCK_NAME = PRODUCT_FILTERS_STORE_NAME;

let pendingNavigation: { source: string; destination: string } | undefined;
let hasWarnedSelectedItems = false;

window.addEventListener( 'popstate', () => {
	pendingNavigation = undefined;
} );

type ValidFilterOptionItem = FilterOptionItem & {
	type: string;
	value: string;
};

function isValidFilterOptionItem(
	item: FilterOptionItem
): item is ValidFilterOptionItem {
	return (
		typeof item.type === 'string' &&
		item.type.length > 0 &&
		typeof item.value === 'string' &&
		item.value.length > 0
	);
}

function getFilterLabel( item: ValidFilterOptionItem ): string {
	const label = item.ariaLabel ?? item.label;
	return typeof label === 'string' && label.length > 0 ? label : item.value;
}

function selectFilter( item: ValidFilterOptionItem ) {
	const context = getContext< ProductFiltersContext >();
	const newActiveFilter: ActiveFilterItem = {
		value: item.value,
		type: item.type,
		label: getFilterLabel( item ),
		activeLabel: context.activeLabelTemplate.replace(
			'{{label}}',
			getFilterLabel( item )
		),
	};
	if ( item.attributeQueryType ) {
		newActiveFilter.attributeQueryType = item.attributeQueryType;
	}
	const isSingle = context.selectionMode === 'single';
	const newActiveFilters = context.activeFilters.filter(
		( activeFilter ) =>
			! (
				activeFilter.type === newActiveFilter.type &&
				( isSingle || activeFilter.value === newActiveFilter.value )
			)
	);

	newActiveFilters.push( newActiveFilter );

	context.activeFilters = newActiveFilters;
}

function unselectFilter( item: ValidFilterOptionItem ) {
	actions.removeActiveFiltersBy(
		( activeFilter ) =>
			activeFilter.type === item.type && activeFilter.value === item.value
	);
}

const productFiltersStore = {
	state: {
		get params() {
			const params: Record< string, string > = {};

			function addParam( key: string, value: string ) {
				if ( key in params && params[ key ].length > 0 ) {
					return ( params[ key ] = `${ params[ key ] },${ value }` );
				}
				params[ key ] = value;
			}

			const config = getConfig( BLOCK_NAME );
			const taxonomyParamsMap = config?.taxonomyParamsMap || {};

			state.activeFilters.forEach( ( filter ) => {
				// todo: refactor this to use params data from Automattic\WooCommerce\Internal\ProductFilters\Params.
				const { type, value } = filter;

				if ( ! value ) {
					return;
				}

				if ( type === 'price' ) {
					const [ min, max ] = value.split( '|' );
					if ( min ) {
						params.min_price = min;
					}
					if ( max ) {
						params.max_price = max;
					}
				}

				if ( type === 'status' ) {
					addParam( 'filter_stock_status', value );
				}

				if ( type === 'rating' ) {
					addParam( `rating_filter`, value );
				}

				if ( type.includes( 'attribute' ) ) {
					const [ , slug ] = type.split( '/' );
					addParam( `filter_${ slug }`, value );
					params[ `query_type_${ slug }` ] =
						filter.attributeQueryType || 'or';
				}

				if ( type.includes( 'taxonomy' ) ) {
					const [ , taxonomy ] = type.split( '/' );
					const paramKey = taxonomyParamsMap[ taxonomy ];
					addParam( paramKey, value );
				}
			} );
			return params;
		},
		get activeFilters() {
			const { activeFilters } = getContext< ProductFiltersContext >();
			return activeFilters
				.filter( ( item ) => !! item.value )
				.sort( ( a, b ) => {
					return a.activeLabel
						.toLowerCase()
						.localeCompare( b.activeLabel.toLowerCase() );
				} )
				.map( ( item ) => ( {
					...item,
					activeLabel: decodeHtmlEntities( item.activeLabel ),
					uid: `${ item.type }/${ item.value }`,
				} ) );
		},
		/**
		 * @deprecated Since 11.5.0. Read `selected` on `state.selectableItems`
		 * instead; it now also holds active values that have no option.
		 * Filters without options, such as the price slider, have no items:
		 * read `state.activeFilters` for them.
		 * It will be removed in a future release.
		 */
		get selectedItems(): FilterOptionItem[] {
			if ( ! hasWarnedSelectedItems ) {
				hasWarnedSelectedItems = true;
				// eslint-disable-next-line no-console
				console.warn(
					'state.selectedItems is deprecated since WooCommerce 11.5.0 and will be removed in a future release. Use selected on state.selectableItems instead, or state.activeFilters for filters without options, such as the price slider.'
				);
			}
			const { filterType } = getContext< ProductFiltersContext >();
			return state.activeFilters
				.filter( ( item ) => item.type === filterType )
				.map( ( item ) => ( {
					...item,
					id: `${ item.type }-${ item.value }`,
					label: decodeHtmlEntities(
						item.label ??
							state.selectableItems.find(
								( option ) => option.value === item.value
							)?.label ??
							item.activeLabel
					),
					selected: true,
				} ) );
		},
		get selectableItems() {
			// Items are server-owned (narrow on every navigation); read
			// from server context so they refresh post-navigation.
			// `getContext()` soft-merges and would keep the stale client
			// snapshot.
			const server = getServerContext
				? getServerContext< ProductFiltersContext >()
				: getContext< ProductFiltersContext >();
			const items = server.items;
			if ( ! Array.isArray( items ) ) {
				return [];
			}
			return items.map( ( item ) => ( {
				...item,
				selected: state.activeFilters.some(
					( filter ) =>
						filter.type === item.type && filter.value === item.value
				),
			} ) );
		},
		get overlayDialogRole() {
			const { isOverlayOpened } = getContext< ProductFiltersContext >();
			return isOverlayOpened ? 'dialog' : null;
		},
		get overlayDialogAriaModal() {
			const { isOverlayOpened } = getContext< ProductFiltersContext >();
			return isOverlayOpened ? true : null;
		},
	},
	actions: {
		openOverlay: () => {
			const context = getContext< ProductFiltersContext >();
			context.openButtonRef = getElement().ref;
			context.isOverlayOpened = true;
			if ( document.getElementById( 'wpadminbar' ) ) {
				const scrollTop = (
					document.documentElement ||
					document.body.parentNode ||
					document.body
				).scrollTop;
				document.body.style.setProperty(
					'--adminbar-mobile-padding',
					`max(calc(var(--wp-admin--admin-bar--height) - ${ scrollTop }px), 0px)`
				);
			}
		},
		closeOverlay: () => {
			const context = getContext< ProductFiltersContext >();
			context.isOverlayOpened = false;
			context.openButtonRef?.focus();
			context.openButtonRef = null;
		},
		closeOverlayOnBackdrop: ( event: MouseEvent ) => {
			if ( event.target === event.currentTarget ) {
				actions.closeOverlay();
			}
		},
		/**
		 * @deprecated Since 11.4.0.
		 */
		// eslint-disable-next-line @typescript-eslint/no-unused-vars
		closeOverlayOnEscape: ( event?: KeyboardEvent ) => {
			console.warn(
				'actions.closeOverlayOnEscape is deprecated since WooCommerce 11.4.0.'
			);
		},
		handleOverlayKeydown: withSyncEvent( ( event: KeyboardEvent ) => {
			const context = getContext< ProductFiltersContext >();
			if ( ! context.isOverlayOpened ) {
				return;
			}

			if ( event.key === 'Escape' ) {
				event.preventDefault();
				actions.closeOverlay();
				return;
			}

			if ( event.key !== 'Tab' ) {
				return;
			}

			const { ref: dialog } = getElement();
			if ( ! dialog ) {
				return;
			}

			const focusableElements = getFocusableElements( dialog );
			const first = focusableElements[ 0 ];
			const last = focusableElements[ focusableElements.length - 1 ];
			if ( ! first || ! last ) {
				return;
			}

			const active = dialog.ownerDocument.activeElement;
			const focusIsOutside = ! dialog.contains( active );

			if ( event.shiftKey && ( active === first || focusIsOutside ) ) {
				event.preventDefault();
				last.focus();
				return;
			}

			if ( ! event.shiftKey && ( active === last || focusIsOutside ) ) {
				event.preventDefault();
				first.focus();
			}
		} ),
		removeActiveFiltersBy: (
			callback: ( item: ActiveFilterItem ) => boolean
		) => {
			const context = getContext< ProductFiltersContext >();
			context.activeFilters = context.activeFilters.filter(
				( item ) => ! callback( item )
			);
		},
		toggle: ( itemArg?: FilterOptionItem | Event ) => {
			const context = getContext< ProductFiltersContext >();
			const item =
				itemArg && ! ( itemArg instanceof Event )
					? itemArg
					: context.item;
			if ( ! item || ! isValidFilterOptionItem( item ) ) {
				return;
			}
			const isSelected = state.activeFilters.some(
				( f ) => f.type === item.type && f.value === item.value
			);
			if ( isSelected ) {
				unselectFilter( item );
			} else {
				selectFilter( item );
			}
			void actions.navigate();
		},
		*navigate() {
			const context = getServerContext
				? getServerContext< ProductFiltersContext >()
				: getContext< ProductFiltersContext >();

			const config = getConfig( BLOCK_NAME );
			const { queryId } = context;
			const prefix = queryId === undefined ? '' : `wcp-${ queryId }-`;
			const currentUrl =
				pendingNavigation?.source === window.location.href
					? pendingNavigation.destination
					: window.location.href;
			const url = new URL(
				queryId === undefined ? config.canonicalUrl : currentUrl
			);
			url.search = new URL( currentUrl ).search;
			const { searchParams } = url;

			if ( queryId === undefined ) {
				searchParams.delete( 'paged' );
				searchParams.delete( 'product-page' );
			} else {
				searchParams.delete( `query-${ queryId }-page` );
			}

			for ( const key of config.filterParamKeys ??
				Object.keys( context.params ) ) {
				searchParams.delete( `${ prefix }${ key }` );
			}

			for ( const key in state.params ) {
				const value = state.params[ key ];
				let decodedValue = value;

				try {
					decodedValue = decodeURIComponent( value );
				} catch ( error ) {
					if ( error instanceof URIError ) {
						// eslint-disable-next-line no-console
						console.warn(
							'woocommerce/product-filters: Failed to decode filter parameter',
							key,
							error
						);
					}
				}

				searchParams.set( `${ prefix }${ key }`, decodedValue );
			}

			if ( currentUrl === url.href ) {
				return;
			}

			// Per-instance context (set when Product Filters is a descendant
			// of Product Collection) wins over the global config, which is
			// the fallback for the sibling-block layout.
			const forcePageReload =
				typeof context.forcePageReload === 'boolean'
					? context.forcePageReload
					: config?.forcePageReload;

			if ( forcePageReload ) {
				reload( url.href );
				return;
			}

			const navigation = {
				source: window.location.href,
				destination: url.href,
			};
			pendingNavigation = navigation;
			try {
				const routerModule: typeof import( '@wordpress/interactivity-router' ) =
					yield import( '@wordpress/interactivity-router' );

				if ( pendingNavigation === navigation ) {
					yield routerModule.actions.navigate( url.href );
				}
			} finally {
				if ( pendingNavigation === navigation ) {
					pendingNavigation = undefined;
				}
			}
		},
	},
	callbacks: {
		initOverlay: () => {
			const { ref: openButton } = getElement();
			if ( ! openButton ) {
				return;
			}
			const context = getContext< ProductFiltersContext >();
			const observer = new ResizeObserver( () => {
				// Responsive CSS hides the opener when filters become inline.
				if ( getComputedStyle( openButton ).display === 'none' ) {
					context.isOverlayOpened = false;
					context.openButtonRef = null;
				}
			} );
			observer.observe( openButton );
			return () => observer.disconnect();
		},
		focusOverlay: () => {
			const context = getContext< ProductFiltersContext >();
			if ( ! context.isOverlayOpened ) {
				return;
			}
			const { ref: dialog } = getElement();

			// Wait for the open class to make the drawer visible before focusing.
			const frame = requestAnimationFrame( () => {
				if ( context.isOverlayOpened ) {
					getFocusableElements( dialog )[ 0 ]?.focus();
				}
			} );
			return () => cancelAnimationFrame( frame );
		},
		initColors: () => {
			const el = getElement();
			if ( ! el.ref ) {
				return;
			}

			const style = el.ref.style;
			const hasBg = style.getPropertyValue(
				'--wc-product-filters-background-color'
			);
			const hasFg = style.getPropertyValue(
				'--wc-product-filters-text-color'
			);

			if ( ! hasBg ) {
				const bg = getClosestColor( el.ref, 'backgroundColor' );
				if ( bg ) {
					style.setProperty(
						'--wc-product-filters-background-color',
						bg
					);
				}
			}
			if ( ! hasFg ) {
				const fg = getClosestColor( el.ref, 'color' );
				if ( fg ) {
					style.setProperty( '--wc-product-filters-text-color', fg );
				}
			}
		},
		scrollLimit: () => {
			const { isOverlayOpened } = getContext< ProductFiltersContext >();
			if ( isOverlayOpened ) {
				document.body.style.overflow = 'hidden';
			} else {
				document.body.style.overflow = 'auto';
			}
		},
		syncActiveFiltersWithServer: () => {
			if ( ! getServerContext ) {
				return;
			}
			const context = getContext< ProductFiltersContext >();
			const serverContext = getServerContext< ProductFiltersContext >();

			context.activeFilters = Array.isArray( serverContext.activeFilters )
				? serverContext.activeFilters.map( ( item ) => ( { ...item } ) )
				: [];
		},
	},
};

// Compile-time protocol conformance check.
productFiltersStore satisfies SelectableItemsParentStore< FilterItemFields >;

export type ProductFiltersStore = typeof productFiltersStore;

const { state, actions } = store< ProductFiltersStore >(
	BLOCK_NAME,
	productFiltersStore
);
