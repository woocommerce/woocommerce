/**
 * Internal dependencies
 */
import { getCookie, generateRandomToken } from './utils';

/**
 * Remembers that this browser's `tk_ai` was rewritten as `SameSite=Lax`, so the rewrite, which restarts its expiry, happens once.
 */
export const LAX_MARKER_KEY = 'woocommerceanalytics_tk_ai_lax';

const ONE_YEAR_MS = 365 * 24 * 60 * 60 * 1000;

/**
 * Write `tk_ai` for this host only. Lax, so a link from another site still sends it.
 *
 * @param value - The anonymous visitor ID.
 */
function writeAnonId( value: string ): void {
	const expires = new Date( Date.now() + ONE_YEAR_MS ).toUTCString();
	const secure = window.location.protocol === 'https:' ? ' secure;' : '';
	document.cookie = `tk_ai=${ value }; path=/;${ secure } samesite=lax; expires=${ expires }`;
}

/**
 * Whether the Lax rewrite already ran, or cannot be remembered and so should not run.
 */
function shouldSkipLaxRewrite(): boolean {
	try {
		return window.localStorage.getItem( LAX_MARKER_KEY ) !== null;
	} catch {
		return true;
	}
}

/**
 * Remember that the Lax rewrite ran.
 *
 * @return Whether it was stored. When not, as with full storage, the rewrite would run on every page.
 */
function markRewrittenAsLax(): boolean {
	try {
		window.localStorage.setItem( LAX_MARKER_KEY, '1' );
		return true;
	} catch {
		return false;
	}
}

/**
 * Set the anonymous visitor ID if missing, and rewrite one written earlier as `SameSite=Strict`.
 */
export function maybeSetAnonId(): void {
	const anonId = getCookie( 'tk_ai' );

	if ( ! anonId ) {
		writeAnonId( generateRandomToken( 18 ) ); // 18 * 4/3 = 24 (base64 encoded chars)
		markRewrittenAsLax();
		return;
	}

	// WooCommerce's admin `tk_ai` (`woo:`) is a session cookie with no SameSite. Links already send it, and a rewrite would keep it a year.
	const lowerId = anonId.toLowerCase();
	if (
		lowerId.startsWith( 'woo:' ) ||
		lowerId.startsWith( 'woo%3a' ) ||
		shouldSkipLaxRewrite() ||
		! markRewrittenAsLax()
	) {
		return;
	}

	writeAnonId( anonId );
	// `getCookie()` returns null when s.js also wrote `tk_ai` on a parent domain. Keep that one: links from other sites already send it.
	if ( getCookie( 'tk_ai' ) === null ) {
		document.cookie = 'tk_ai=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT';
	}
}
