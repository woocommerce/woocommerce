/**
 * External dependencies
 */
import debugFactory from 'debug';

const debug = debugFactory( 'wc-analytics:page-name' );

/**
 * Cookie holding the recent pages, oldest first: `<URL hash>~<page name>~<name of the page before>`, joined by `|`.
 * The server reads it too (`Found_From`), to credit an add to the cart to the page it was made on.
 */
export const RECENT_PAGES_COOKIE = 'woocommerceanalytics_pages';

// Enough to find the page before after a shopper opens several product tabs from one list, in about 300 bytes.
const MAX_RECENT_PAGES = 10;

// A link followed, or an add to the cart made, this long after the page was viewed still finds it.
const MAX_AGE_SECONDS = 2 * 24 * 60 * 60;

type RecentPage = { urlHash: string; page: string; fromPage: string };

/**
 * The page names `Page_Name::current()` gives, so a stored value can't carry anything else. Same as `Page_Name::is_valid()`.
 */
const PAGE_NAME = /^(?:front|shop|search|other|(?:product|post|term):[1-9][0-9]{0,18})$/;

/**
 * Whether a value is a page name `Page_Name::current()` gives.
 *
 * @param value - Value to check.
 */
export function isPageName( value: unknown ): value is string {
	return typeof value === 'string' && PAGE_NAME.test( value );
}

/**
 * 32-bit FNV-1a hash of the UTF-8 bytes, in base 36, so URLs, which can carry an order key, are never stored.
 * `Found_From` computes the same hash in PHP, which works on bytes.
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
 * A URL's hash for this store. A store under another one still receives that store's cookie, so each hashes its URLs
 * with its home URL.
 *
 * @param site - This store's home URL.
 * @param url  - URL without a fragment, as `document.referrer` has it.
 */
function urlHash( site: string, url: string ): string {
	return hash( `${ site } ${ url }` );
}

/**
 * This store's cookie value. A store at a parent path, such as the domain root, also sends one of this name; browsers
 * list the longest path first, which is this store's, and PHP's `$_COOKIE` keeps the first too.
 */
function readCookie(): string {
	const prefix = `${ RECENT_PAGES_COOKIE }=`;
	const cookie = document.cookie.split( '; ' ).find( ( part ) => part.startsWith( prefix ) );
	return cookie ? cookie.slice( prefix.length ) : '';
}

/**
 * The stored pages, dropping any that are malformed.
 */
function readRecentPages(): RecentPage[] {
	return readCookie()
		.split( '|' )
		.map( ( entry ) => entry.split( '~' ) )
		.filter(
			( fields ) =>
				fields.length === 3 &&
				/^[0-9a-z]{1,7}$/.test( fields[ 0 ] ) &&
				isPageName( fields[ 1 ] ) &&
				( fields[ 2 ] === '' || isPageName( fields[ 2 ] ) )
		)
		.map( ( [ entryHash, page, fromPage ] ) => ( { urlHash: entryHash, page, fromPage } ) );
}

/**
 * The page the shopper came from, with the page that led to it, when it is one of this store's recent pages;
 * otherwise empty names.
 *
 * @param site - This store's home URL.
 */
export function getPageBefore( site: string ): { page: string; fromPage: string } {
	const referrerHash = document.referrer ? urlHash( site, document.referrer ) : '';
	const match = readRecentPages().find( ( entry ) => entry.urlHash === referrerHash );
	return match ? { page: match.page, fromPage: match.fromPage } : { page: '', fromPage: '' };
}

/**
 * A URL's path without a trailing page number, so a page keeps its path through block pagination.
 *
 * @param url            - Absolute URL.
 * @param paginationBase - The store's pagination base, `page` unless the store renamed it.
 */
export function pathWithoutPageNumber( url: string, paginationBase = 'page' ): string {
	// The URL's path is percent-encoded, so a base such as `страница` only matches once encoded the same way.
	const base = encodeURIComponent( paginationBase ).replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
	return new URL( url ).pathname.replace( new RegExp( `(?:/${ base }/[0-9]+)?/?$` ), '' );
}

/**
 * Remember this page under its current URL, with the page that led to it.
 *
 * @param page        - This page's name.
 * @param fromPage    - The name of the page before, or an empty string.
 * @param site        - This store's home URL.
 * @param cookiePath  - This store's path, so other stores on the domain never receive the cookie.
 * @param replacedUrl - The URL this one replaced in the address bar, which is dropped: nothing can link from it now.
 */
export function rememberPage(
	page: string,
	fromPage: string,
	site: string,
	cookiePath: string,
	replacedUrl?: string
): void {
	const currentHash = urlHash( site, window.location.href.split( '#' )[ 0 ] );
	const dropped = new Set( [ currentHash ] );
	if ( replacedUrl ) {
		dropped.add( urlHash( site, replacedUrl.split( '#' )[ 0 ] ) );
	}
	const value = [
		...readRecentPages().filter( ( entry ) => ! dropped.has( entry.urlHash ) ),
		{ urlHash: currentHash, page, fromPage },
	]
		.slice( -MAX_RECENT_PAGES )
		.map( ( entry ) => `${ entry.urlHash }~${ entry.page }~${ entry.fromPage }` )
		.join( '|' );
	const secure = window.location.protocol === 'https:' ? ' secure;' : '';
	document.cookie = `${ RECENT_PAGES_COOKIE }=${ value }; path=${ cookiePath };${ secure } samesite=strict; max-age=${ MAX_AGE_SECONDS }`;
}

/**
 * Call back whenever the URL changes without loading a page, as block pagination and filters do through the
 * Interactivity API router, so the page is remembered under its new URL too.
 *
 * @param callback - Called after each change, with the URL a replaceState call replaced.
 */
export function onUrlChange( callback: ( replacedUrl?: string ) => void ): void {
	// Analytics must never break the store's own navigation, such as block pagination.
	const safeCallback = ( replacedUrl?: string ) => {
		try {
			callback( replacedUrl );
		} catch ( error ) {
			debug( 'Could not remember the page after a URL change: %o', error );
		}
	};

	for ( const method of [ 'pushState', 'replaceState' ] as const ) {
		const original = window.history[ method ];
		window.history[ method ] = function ( ...args: Parameters< History[ 'pushState' ] > ) {
			const previousUrl = window.location.href;
			const result = original.apply( window.history, args );
			safeCallback( method === 'replaceState' ? previousUrl : undefined );
			return result;
		};
	}
	window.addEventListener( 'popstate', () => safeCallback() );
}

/**
 * Remove the recent pages, for when statistics consent is withdrawn.
 *
 * @param cookiePath - This store's path, which the cookie was written under.
 */
export function forgetRecentPages( cookiePath = '/' ): void {
	document.cookie = `${ RECENT_PAGES_COOKIE }=; path=${ cookiePath }; expires=Thu, 01 Jan 1970 00:00:00 GMT`;
}
