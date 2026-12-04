/**
 * External dependencies
 */
import debugFactory from 'debug';
/**
 * Internal dependencies
 */
import { getCookie } from './utils';

const debug = debugFactory( 'wc-analytics:page-name' );

/**
 * Cookie holding the recent pages, oldest first: `<URL hash>~<page name>~<name of the page before>`, joined by `|`.
 * The server reads it too, to credit an add to the cart to the page it was made on.
 */
export const RECENT_PAGES_COOKIE = 'woocommerceanalytics_pages';

// Enough to find the page before after a shopper opens several product tabs from one list, in about 300 bytes.
const MAX_RECENT_PAGES = 10;

// An add to the cart this long after the page was viewed still finds it.
const MAX_AGE_SECONDS = 2 * 24 * 60 * 60;

type RecentPage = { urlHash: string; page: string; fromPage: string };

/**
 * A page name's shape, `shop` or `product:12`, so a stored value can't carry anything else.
 */
const NAME_SHAPE = /^[a-z]+(:[0-9]+)?$/;

/**
 * 32-bit FNV-1a hash of the UTF-8 bytes, in base 36, so URLs, which can carry an order key, are never stored.
 * The server computes the same hash in PHP, which works on bytes.
 *
 * @param value - String to hash.
 */
function hash( value: string ): string {
	const bytes = encodeURIComponent( value ).replace( /%([0-9A-F]{2})/g, ( _, hex: string ) =>
		String.fromCharCode( parseInt( hex, 16 ) )
	);
	let result = 0x811c9dc5;
	for ( let i = 0; i < bytes.length; i++ ) {
		result ^= bytes.charCodeAt( i );
		result = Math.imul( result, 0x01000193 );
	}
	return ( result >>> 0 ).toString( 36 );
}

/**
 * A URL's hash for this store. Stores on one domain share the cookie, so each hashes its URLs with its home URL.
 *
 * @param site - This store's home URL.
 * @param url  - URL without a fragment, as `document.referrer` has it.
 */
function urlHash( site: string, url: string ): string {
	return hash( `${ site } ${ url }` );
}

/**
 * The stored pages, dropping any that are malformed.
 */
function readRecentPages(): RecentPage[] {
	return ( getCookie( RECENT_PAGES_COOKIE ) ?? '' )
		.split( '|' )
		.map( ( entry ) => entry.split( '~' ) )
		.filter(
			( fields ) =>
				fields.length === 3 &&
				/^[0-9a-z]{1,7}$/.test( fields[ 0 ] ) &&
				NAME_SHAPE.test( fields[ 1 ] ) &&
				( fields[ 2 ] === '' || NAME_SHAPE.test( fields[ 2 ] ) )
		)
		.map( ( [ entryHash, page, fromPage ] ) => ( { urlHash: entryHash, page, fromPage } ) );
}

/**
 * The name of the page the shopper came from, when it is one of this store's recent pages, otherwise an empty string.
 *
 * @param site - This store's home URL.
 */
export function getPageBefore( site: string ): string {
	if ( ! document.referrer ) {
		return '';
	}

	const referrerHash = urlHash( site, document.referrer );
	const match = readRecentPages().find( ( entry ) => entry.urlHash === referrerHash );
	return match ? match.page : '';
}

/**
 * Remember this page under its current URL, with the page that led to it.
 *
 * @param page     - This page's name.
 * @param fromPage - The name of the page before, or an empty string.
 * @param site     - This store's home URL.
 */
export function rememberPage( page: string, fromPage: string, site: string ): void {
	const currentHash = urlHash( site, window.location.href.split( '#' )[ 0 ] );
	const pages = readRecentPages();
	const previous = pages.find( ( entry ) => entry.urlHash === currentHash );
	// A page that posts back to itself, such as a product page's add-to-cart form, keeps the page that first led to it.
	const from = fromPage === page && previous ? previous.fromPage : fromPage;

	const value = [
		...pages.filter( ( entry ) => entry.urlHash !== currentHash ),
		{ urlHash: currentHash, page, fromPage: from },
	]
		.slice( -MAX_RECENT_PAGES )
		.map( ( entry ) => `${ entry.urlHash }~${ entry.page }~${ entry.fromPage }` )
		.join( '|' );
	const secure = window.location.protocol === 'https:' ? ' secure;' : '';
	document.cookie = `${ RECENT_PAGES_COOKIE }=${ value }; path=/;${ secure } samesite=strict; max-age=${ MAX_AGE_SECONDS }`;
}

/**
 * Call back whenever the URL changes without loading a page, as block pagination and filters do through the
 * Interactivity API router, so the page is remembered under its new URL too.
 *
 * @param callback - Called after each change.
 */
export function onUrlChange( callback: () => void ): void {
	// Analytics must never break the store's own navigation, such as block pagination.
	const safeCallback = () => {
		try {
			callback();
		} catch ( error ) {
			debug( 'Could not remember the page after a URL change: %o', error );
		}
	};

	for ( const method of [ 'pushState', 'replaceState' ] as const ) {
		const original = window.history[ method ];
		window.history[ method ] = function ( ...args: Parameters< History[ 'pushState' ] > ) {
			const result = original.apply( window.history, args );
			safeCallback();
			return result;
		};
	}
	window.addEventListener( 'popstate', safeCallback );
}

/**
 * Remove the recent pages, for when statistics consent is withdrawn.
 */
export function forgetRecentPages(): void {
	document.cookie = `${ RECENT_PAGES_COOKIE }=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT`;
}
