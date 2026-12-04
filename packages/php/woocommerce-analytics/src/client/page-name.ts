/**
 * External dependencies
 */
import debugFactory from 'debug';

const debug = debugFactory( 'wc-analytics:page-name' );

/**
 * localStorage key of the recent pages: `[URL hash, page name]` pairs, oldest first.
 */
export const RECENT_PAGES_KEY = 'woocommerceanalytics_pages';

// Enough to find the page before after a shopper opens a few product tabs from one list.
const MAX_RECENT_PAGES = 20;

type RecentPage = [ number, string ];

/**
 * 32-bit FNV-1a hash, so URLs, which can carry an order key, are never stored.
 *
 * @param value - String to hash.
 */
function hash( value: string ): number {
	let result = 0x811c9dc5;
	for ( let i = 0; i < value.length; i++ ) {
		result ^= value.charCodeAt( i );
		result = Math.imul( result, 0x01000193 );
	}
	return result >>> 0;
}

/**
 * The URL a later page receives as `document.referrer`, which never has a fragment.
 */
function currentUrl(): string {
	return window.location.href.split( '#' )[ 0 ];
}

/**
 * The stored pages, dropping any that are malformed. Storage can be unavailable, for example when the browser blocks it.
 */
function readRecentPages(): RecentPage[] {
	try {
		const parsed: unknown = JSON.parse( window.localStorage.getItem( RECENT_PAGES_KEY ) || '[]' );
		if ( ! Array.isArray( parsed ) ) {
			return [];
		}
		return parsed.filter(
			( entry ): entry is RecentPage =>
				Array.isArray( entry ) && Number.isInteger( entry[ 0 ] ) && typeof entry[ 1 ] === 'string'
		);
	} catch {
		return [];
	}
}

/**
 * The name of the page the shopper came from, when it is one of this store's recent pages, otherwise an empty string.
 *
 * @param site - This store's home URL. Stores on one domain share localStorage, so each hashes its URLs with its own.
 */
export function getPageBefore( site: string ): string {
	if ( ! document.referrer ) {
		return '';
	}

	const referrerHash = hash( `${ site } ${ document.referrer }` );
	const match = readRecentPages().find( ( [ urlHash ] ) => urlHash === referrerHash );
	return match ? match[ 1 ] : '';
}

/**
 * Remember this page's name under its current URL, so the next page can tell where the shopper came from.
 *
 * @param page - This page's name.
 * @param site - This store's home URL.
 */
export function rememberPage( page: string, site: string ): void {
	const urlHash = hash( `${ site } ${ currentUrl() }` );
	const pages = readRecentPages().filter( ( [ storedHash ] ) => storedHash !== urlHash );
	pages.push( [ urlHash, page ] );

	try {
		window.localStorage.setItem( RECENT_PAGES_KEY, JSON.stringify( pages.slice( -MAX_RECENT_PAGES ) ) );
	} catch {
		debug( 'Could not store the recent pages' );
	}
}

/**
 * Call back whenever the URL changes without loading a page, as block pagination and filters do through the
 * Interactivity API router, so the page is remembered under its new URL too.
 *
 * @param callback - Called after each change.
 */
export function onUrlChange( callback: () => void ): void {
	for ( const method of [ 'pushState', 'replaceState' ] as const ) {
		const original = window.history[ method ];
		window.history[ method ] = function ( ...args: Parameters< History[ 'pushState' ] > ) {
			const result = original.apply( window.history, args );
			callback();
			return result;
		};
	}
	window.addEventListener( 'popstate', callback );
}

/**
 * Remove the recent pages, for when statistics consent is withdrawn.
 */
export function forgetRecentPages(): void {
	try {
		window.localStorage.removeItem( RECENT_PAGES_KEY );
	} catch {
		debug( 'Could not remove the recent pages' );
	}
}
