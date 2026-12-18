/**
 * External dependencies
 */
import debugFactory from 'debug';
/**
 * Internal dependencies
 */
import { Analytics } from './analytics';
import { isPageName } from './page-name';
import SessionManager from './session-manager';
import type { PageContext } from './types/shared';

const debug = debugFactory( 'wc-analytics:init' );

/**
 * This page's name with the store's home URL and path, or none when any is missing: without the site and path,
 * stores sharing a domain would read each other's pages.
 */
function pageContext(): PageContext | undefined {
	const { page, site, cookiePath, paginationBase, loadedUrl } = window.wcAnalytics;
	if ( ! page || ! site || ! cookiePath ) {
		return undefined;
	}
	// A name the server gives but this script does not know would be stored, then dropped when read back.
	if ( ! isPageName( page ) ) {
		debug( 'Not tracking an unknown page name: %s', page );
		return undefined;
	}
	// Page markup cached before the base was printed has none.
	return {
		page,
		site,
		cookiePath,
		paginationBase: paginationBase || 'page',
		url: loadedUrl || window.location.href,
	};
}

/**
 * Initialize analytics
 */
function initAnalytics() {
	const sessionManager = new SessionManager();
	const analytics = new Analytics( sessionManager, {
		eventQueue: window.wcAnalytics.eventQueue,
		commonProps: window.wcAnalytics.commonProps,
		features: window.wcAnalytics.features,
		pages: window.wcAnalytics.pages,
		pageContext: pageContext(),
	} );
	analytics.init();
}

initAnalytics();
