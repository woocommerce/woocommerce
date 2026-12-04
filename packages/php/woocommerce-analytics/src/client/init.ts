/**
 * Internal dependencies
 */
import { Analytics } from './analytics';
import SessionManager from './session-manager';
import type { PageContext } from './types/shared';

/**
 * This page's name and the store's home URL, or none when either is missing: without the site, stores sharing a
 * domain would read each other's pages.
 */
function pageContext(): PageContext | undefined {
	const { page, site } = window.wcAnalytics;
	return page && site ? { page, site } : undefined;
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
