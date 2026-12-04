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
 * Extra trailing fields are kept when an entry is rewritten, so a field can be added at the end.
 */
type FoundFromEntry = [ number[], string, string, ...unknown[] ];

/**
 * The store's order endpoint slugs and the paths of its My Account and Review Order pages, from Found_From::private_pages().
 */
export type PrivatePages = { segments: string[]; prefixes: string[] };

// Product pages, not products, so a grouped product's children share one entry.
const MAX_ENTRIES = 10;

// Every store request sends this cookie, and servers commonly reject a Cookie header over ~8 KB.
const MAX_COOKIE_LENGTH = 3000;

// How long after viewing a product page an add to the cart there is still credited; the cart item keeps it after that.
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

	const referrer = new URL( document.referrer );
	return hostWithoutWww( referrer.host ) ===
		hostWithoutWww( window.location.host )
		? referrer.pathname
		: '';
}

// Same as Found_From::PERSON_PREFIXES and Found_From::UUID in PHP.
const PERSON_SEGMENT =
	/\/(author|members|member|profile|profiles|user|users|ref|referral|affiliate|affiliates)\/[^/]+/gi;
const UUID = /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/gi;

/**
 * A path with search terms dropped and all-digit segments, names after profile prefixes and UUIDs as `0`, as the
 * server's page key has them, so order numbers, names and searches never sit in the cookie.
 *
 * @param path - Path.
 */
function withoutIdentifiers( path: string ): string {
	return path
		.replace( /\/search\/.*$/i, '/search' )
		.replace( /\/[0-9]+(?=\/|$)/g, '/0' )
		.replace( PERSON_SEGMENT, '/$1/0' )
		.replace( UUID, '0' );
}

/**
 * Whether a path may not be recorded, by the same rules the server applies to page keys.
 *
 * @param path         - Path.
 * @param privatePages - The store's private page paths and endpoint slugs.
 */
function isPrivatePage( path: string, privatePages: PrivatePages ): boolean {
	const lower = path.toLowerCase().replace( /\/+$/, '' );
	if ( lower.includes( '@' ) || lower.includes( '%40' ) ) {
		return true;
	}
	if (
		lower
			.split( '/' )
			.some( ( segment ) => privatePages.segments.includes( segment ) )
	) {
		return true;
	}

	return privatePages.prefixes.some(
		( prefix ) => lower === prefix || lower.startsWith( `${ prefix }/` )
	);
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
				entry.length >= 3 &&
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
 * The newest entries, as many as fit the cookie, encoded; an empty string when none fit or there are none.
 *
 * @param entries - Entries, oldest first.
 */
function encodeWithinLimit( entries: FoundFromEntry[] ): string {
	let kept = entries.slice( -MAX_ENTRIES );
	let value = encodeURIComponent( JSON.stringify( kept ) );
	while ( value.length > MAX_COOKIE_LENGTH && kept.length > 1 ) {
		kept = kept.slice( 1 );
		value = encodeURIComponent( JSON.stringify( kept ) );
	}

	return kept.length === 0 || value.length > MAX_COOKIE_LENGTH ? '' : value;
}

/**
 * Remember, for each product on this product page, the page the shopper reached it from.
 *
 * Skipped when the referrer is this page (a reload, or the redirect after adding to the cart), so the
 * page that first led here is kept.
 *
 * @param productIds   - The page's product and, for a grouped product, its children.
 * @param privatePages - The store's private page paths and endpoint slugs; a referrer matching them is stored as an empty path.
 */
export function rememberFoundFrom(
	productIds: number[],
	privatePages: PrivatePages
): void {
	if ( productIds.length === 0 ) {
		return;
	}

	const here = window.location.pathname;
	const from = referrerPath();
	if ( from === here ) {
		return;
	}

	const others = readEntries().filter( ( [ , page ] ) => page !== here );
	let value = encodeWithinLimit( [
		...others,
		[
			productIds,
			here,
			isPrivatePage( from, privatePages )
				? ''
				: withoutIdentifiers( from ),
		],
	] );
	if ( value === '' ) {
		// Still drop this page's earlier entry, so a previous visit is not credited for adds here.
		debug(
			'Skipping this page in the found-from cookie: its entry is too long'
		);
		value = encodeWithinLimit( others );
	}

	const secure = window.location.protocol === 'https:' ? ' secure;' : '';
	document.cookie = `${ FOUND_FROM_COOKIE }=${ value }; path=/;${ secure } samesite=strict; max-age=${ value ? MAX_AGE_SECONDS : 0 }`;
	debug( 'Remembered found-from for products %o: %s', productIds, from );
}
