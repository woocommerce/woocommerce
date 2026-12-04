/**
 * Internal dependencies
 */
import { Analytics } from './analytics';
import SessionManager from './session-manager';
import type { PageContext } from './types/shared';

/**
 * This page's name with the store's home URL and path, or none when any is missing: without the site and path,
 * stores sharing a domain would read each other's pages.
 */
function pageContext(): PageContext | undefined {
	const { page, site, cookiePath } = window.wcAnalytics;
	return page && site && cookiePath ? { page, site, cookiePath } : undefined;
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
