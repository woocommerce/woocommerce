/**
 * External dependencies
 */
import debugFactory from 'debug';
/**
 * Internal dependencies
 */
import { getCookie } from './utils';

const debug = debugFactory( 'wc-analytics:found-from' );

/**
 * Read by Found_From::cookie_entry() in PHP when the product is added to the cart from its own page.
 */
export const FOUND_FROM_COOKIE = 'woocommerceanalytics_found_from';

/**
 * `[product ids, product page path, path of the page that led there]`; the last path is empty when off-site or unknown.
 */
type FoundFromEntry = [ number[], string, string ];

// Product pages, not products, so a grouped product's children share one entry.
const MAX_ENTRIES = 10;

// Leaves room for the store's other cookies under the ~4 KB a browser keeps per cookie.
const MAX_COOKIE_LENGTH = 3000;

// As long as a guest cart lasts.
const MAX_AGE_SECONDS = 2 * 24 * 60 * 60;

/**
 * A host lower-cased without `www.`, matching how the server compares hosts.
 *
 * @param host - Host.
 */
function hostWithoutWww( host: string ): string {
	return host.toLowerCase().replace( /^www\./, '' );
}

/**
 * The path of the page that led here when it is on this store, otherwise an empty string.
 */
function referrerPath(): string {
	if ( ! document.referrer ) {
		return '';
	}

	try {
		const referrer = new URL( document.referrer );
		return hostWithoutWww( referrer.host ) ===
			hostWithoutWww( window.location.host )
			? referrer.pathname
			: '';
	} catch {
		return '';
	}
}

/**
 * The stored entries, oldest first, dropping any that are malformed.
 */
function readEntries(): FoundFromEntry[] {
	const raw = getCookie( FOUND_FROM_COOKIE );
	if ( ! raw ) {
		return [];
	}

	try {
		const parsed: unknown = JSON.parse( decodeURIComponent( raw ) );
		if ( ! Array.isArray( parsed ) ) {
			return [];
		}
		return parsed.filter(
			( entry ): entry is FoundFromEntry =>
				Array.isArray( entry ) &&
				entry.length === 3 &&
				Array.isArray( entry[ 0 ] ) &&
				entry[ 0 ].every( ( id: unknown ) => Number.isInteger( id ) ) &&
				typeof entry[ 1 ] === 'string' &&
				typeof entry[ 2 ] === 'string'
		);
	} catch {
		return [];
	}
}

/**
 * Remember, for each product on this product page, the page the shopper reached it from.
 *
 * Skipped when the referrer is this page (a reload, or the redirect after adding to the cart), so the
 * page that first led here is kept.
 *
 * @param productIds - The page's product and, for a grouped product, its children.
 */
export function rememberFoundFrom( productIds: number[] ): void {
	if ( productIds.length === 0 ) {
		return;
	}

	const here = window.location.pathname;
	const from = referrerPath();
	if ( from === here ) {
		return;
	}

	let entries = readEntries().filter( ( [ , page ] ) => page !== here );
	entries.push( [ productIds, here, from ] );
	entries = entries.slice( -MAX_ENTRIES );

	let value = encodeURIComponent( JSON.stringify( entries ) );
	while ( value.length > MAX_COOKIE_LENGTH && entries.length > 1 ) {
		entries.shift();
		value = encodeURIComponent( JSON.stringify( entries ) );
	}
	if ( value.length > MAX_COOKIE_LENGTH ) {
		debug( 'Skipping the found-from cookie: one entry is too long' );
		return;
	}

	const secure = window.location.protocol === 'https:' ? ' secure;' : '';
	document.cookie = `${ FOUND_FROM_COOKIE }=${ value }; path=/;${ secure } samesite=strict; max-age=${ MAX_AGE_SECONDS }`;
	debug( 'Remembered found-from for products %o: %s', productIds, from );
}
