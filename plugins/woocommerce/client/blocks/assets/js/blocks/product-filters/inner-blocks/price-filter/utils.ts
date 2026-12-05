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
	};
}

export type PriceRange = {
	min: number;
	max: number;
};

/**
 * Turn split points such as [10, 25, 50] into ranges: up to 10, 10 to 25,
 * 25 to 50, and from 50. An edge of 0 means no limit. Matches
 * ProductFilterPrice::get_price_ranges() on the server.
 */
export function getPriceRanges( splitPoints: unknown ): PriceRange[] {
	const points = [
		...new Set(
			( Array.isArray( splitPoints ) ? splitPoints : [] )
				.map( ( point ) => Math.trunc( Number( point ) ) )
				.filter( ( point ) => Number.isFinite( point ) && point > 0 )
		),
	].sort( ( a, b ) => a - b );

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
 * Suggest up to four round split points between the lowest and highest price,
 * from the series 1, 2.5, 5, 10, 25, 50, 100 and so on, spread evenly along it.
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

	// With five or fewer points, drop the cheapest one. It makes the narrowest range.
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
 * The first round price above `after`, from the same series as the suggestions.
 */
export function nextSplitPoint( after: number ): number {
	for ( let magnitude = 1; ; magnitude *= 10 ) {
		for ( const step of [ 1, 2.5, 5 ] ) {
			const point = step * magnitude;
			if ( Number.isInteger( point ) && point > after ) {
				return point;
			}
		}
	}
}

export function formatWholePrice( price: number ): string {
	return formatPrice( price, getCurrency( { minorUnit: 0 } ) );
}

/**
 * Label a price range the way the active filter chip words it. Matches
 * ProductFilterPrice::get_price_range_label() on the server.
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
			__( 'From %s', 'woocommerce' ),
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
