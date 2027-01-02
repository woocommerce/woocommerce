/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	formatPrice,
	getCurrency,
	getCurrencyFromPriceResponse,
} from '@woocommerce/price-format';
import {
	objectHasProp,
	Currency,
	isString,
	type CurrencyResponse,
	type WCStoreV1ProductsCollectionProps,
} from '@woocommerce/types';

function formatPriceInt( price: string | number, currency: Currency ) {
	const priceInt = typeof price === 'number' ? price : parseInt( price, 10 );
	return priceInt / 10 ** currency.minorUnit;
}

export function getPriceFilterData(
	results: WCStoreV1ProductsCollectionProps
) {
	if ( ! objectHasProp( results, 'price_range' ) ) {
		return {
			currentMin: 0,
			currentMax: 0,
			min: 0,
			max: 0,
		};
	}

	const currency = getCurrencyFromPriceResponse(
		results.price_range as CurrencyResponse
	);

	const minPrice =
		objectHasProp( results.price_range, 'min_price' ) &&
		isString( results.price_range.min_price )
			? formatPriceInt( results.price_range.min_price, currency )
			: 0;
	const maxPrice =
		objectHasProp( results.price_range, 'max_price' ) &&
		isString( results.price_range.max_price )
			? formatPriceInt( results.price_range.max_price, currency )
			: 0;

	return {
		currentMin: minPrice,
		currentMax: maxPrice,
		min: minPrice,
		max: maxPrice,
		currency,
	};
}

export type PriceRange = {
	min: number;
	max: number;
};

/**
 * Check that a saved range end is a number or text, as the shop page expects.
 * Hand-edited block markup can hold anything else.
 */
export function isPricePoint( point: unknown ): point is number | string {
	return typeof point === 'number' || typeof point === 'string';
}

// The shop page shows at most this many ranges.
export const MAX_PRICE_RANGES = 10;

/**
 * Turn the prices where ranges end, such as [10, 25, 50], into ranges: up to
 * 10, 10 to 25, 25 to 50, and 50 and up. An end of 0 means no limit. The shop
 * page builds ranges the same way, from the lowest ends up to MAX_PRICE_RANGES.
 */
export function getPriceRanges(
	splitPoints: unknown,
	maxRanges = Infinity
): PriceRange[] {
	const points = [
		...new Set(
			( Array.isArray( splitPoints ) ? splitPoints : [] )
				.filter( isPricePoint )
				.map( ( point ) => Math.trunc( Number( point ) ) )
				// Skip prices too big to count in cents without losing precision.
				.filter(
					( point ) => point > 0 && point <= Number.MAX_SAFE_INTEGER
				)
		),
	]
		.sort( ( a, b ) => a - b )
		.slice( 0, maxRanges - 1 );

	if ( points.length === 0 ) {
		return [];
	}

	return [
		...points.map( ( point, index ) => ( {
			min: index === 0 ? 0 : points[ index - 1 ],
			max: point,
		} ) ),
		{ min: points[ points.length - 1 ], max: 0 },
	];
}

/**
 * Get a range's value, such as "10|25" or "100|". The shop page uses the same form.
 */
export function getPriceRangeValue( range: PriceRange ): string {
	return `${ range.min || '' }|${ range.max || '' }`;
}

/**
 * Suggest up to four round prices where ranges end, between the store's lowest
 * and highest price. They come from 1, 2.5, 5, 10, 25, 50, 100 and so on,
 * spaced evenly.
 */
export function suggestSplitPoints( min: number, max: number ): number[] {
	const candidates: number[] = [];
	for ( let magnitude = 1; magnitude < max; magnitude *= 10 ) {
		for ( const step of [ 1, 2.5, 5 ] ) {
			const point = step * magnitude;
			if ( Number.isInteger( point ) && point > min && point < max ) {
				candidates.push( point );
			}
		}
	}

	if ( candidates.length === 0 ) {
		return max > 1 ? [ Math.round( ( min + max ) / 2 ) ] : [];
	}

	// With five or fewer round prices, keep the top four. The cheapest would make the narrowest range.
	if ( candidates.length <= 5 ) {
		return candidates.slice( -4 );
	}

	return [ 0, 1, 2, 3 ].map(
		( index ) =>
			candidates[
				Math.round( ( index * ( candidates.length - 1 ) ) / 3 )
			]
	);
}

/**
 * Get the next round price above `after`, such as 25 after 10.
 */
export function nextSplitPoint( after: number ): number {
	for ( let magnitude = 1; Number.isFinite( magnitude ); magnitude *= 10 ) {
		for ( const step of [ 1, 2.5, 5 ] ) {
			const point = step * magnitude;
			if ( Number.isInteger( point ) && point > after ) {
				return point;
			}
		}
	}
	// No bigger round price exists, so the new range is a duplicate and gets removed.
	return after;
}

export function formatWholePrice( price: number ): string {
	return formatPrice( price, getCurrency( { minorUnit: 0 } ) );
}

/**
 * Label a price range, such as "$10 - $25". The shop page and the active
 * filter chip use the same words.
 */
export function getPriceRangeLabel( { min, max }: PriceRange ): string {
	if ( ! min ) {
		return sprintf(
			/* translators: %s is the formatted maximum price. */
			__( 'Up to %s', 'woocommerce' ),
			formatWholePrice( max )
		);
	}
	if ( ! max ) {
		return sprintf(
			/* translators: %s is the formatted minimum price. */
			__( '%s & up', 'woocommerce' ),
			formatWholePrice( min )
		);
	}
	return sprintf(
		/* translators: %1$s and %2$s are the formatted minimum and maximum prices respectively. */
		__( '%1$s - %2$s', 'woocommerce' ),
		formatWholePrice( min ),
		formatWholePrice( max )
	);
}
