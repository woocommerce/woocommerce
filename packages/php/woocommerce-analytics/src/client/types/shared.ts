/**
 * Shared type definitions for WooCommerce Analytics
 */

/** The server writes only `session_id`, so `landing_page` and `expires` are missing then. */
export interface SessionCookieData {
	session_id: string;
	landing_page?: string;
	expires?: string;
	is_engaged?: boolean;
}

export interface AnalyticsConfig {
	eventQueue: Array< { eventName: string; props?: Record< string, unknown > } >;
	commonProps: Record< string, unknown >;
	features: Record< string, boolean >;
	pages: Record< string, boolean >;
	pageContext?: PageContext;
}

/**
 * This page's name, with the store's home URL and path its recent pages are kept under, its pagination base, and the
 * URL the page loaded at, which the name belongs to.
 */
export interface PageContext {
	page: string;
	site: string;
	cookiePath: string;
	paginationBase: string;
	url: string;
}

export type RecordEventFunction = ( event: string, properties?: Record< string, unknown > ) => void;

export interface QueuedEvent {
	eventName: string;
	props?: Record< string, unknown >;
}

export interface ApiEvent {
	event_name: string;
	properties: Record< string, unknown >;
}

export interface ApiFetchResponse {
	success: boolean;
	results: Array< { success: boolean; error?: string } >;
}
