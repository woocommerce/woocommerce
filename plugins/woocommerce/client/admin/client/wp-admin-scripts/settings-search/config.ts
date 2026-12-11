/**
 * External dependencies
 */
import { addQueryArgs } from '@wordpress/url';

export type SearchResult = {
	kind: string;
	id: string;
	title: string;
	description: string;
	url: string;
	breadcrumb: Array< { label: string; url: string } >;
	highlights: Record< string, Array< [ number, number ] > >;
	source_name?: string;
};

export type SettingsSearchConfig = {
	restPath: string;
	settingsUrl: string;
	searchArg: string;
	highlightArg: string;
	scopeArg: string;
	scope: string;
	scopeLabels: Record< string, string >;
	query: string;
	highlight: string;
	highlightTitle: string;
	highlightSelector: string;
	isResults: boolean;
	previewEnabled: boolean;
	dropdownLength: number;
	showBadges: boolean;
	showSourceBadges: boolean;
	highlightEnabled: boolean;
	markResults: boolean;
	shortcutEnabled: boolean;
	kindLabels: Record< string, string >;
	needsCollection: boolean;
	ajaxUrl: string;
	collectAction: string;
	collectNonce: string;
};

declare global {
	interface Window {
		wcSettingsSearch?: SettingsSearchConfig;
	}
}

export const config: SettingsSearchConfig = {
	restPath: '/wc-admin/settings/search',
	settingsUrl: 'admin.php?page=wc-settings',
	searchArg: 'wc_settings_search',
	highlightArg: 'wc_settings_highlight',
	scopeArg: 'wc_settings_search_scope',
	scope: 'all',
	scopeLabels: {},
	query: '',
	highlight: '',
	highlightTitle: '',
	highlightSelector: '',
	isResults: false,
	previewEnabled: true,
	dropdownLength: 6,
	showBadges: true,
	showSourceBadges: false,
	highlightEnabled: true,
	markResults: true,
	shortcutEnabled: true,
	kindLabels: {},
	needsCollection: false,
	ajaxUrl: 'admin-ajax.php',
	collectAction: 'wc_settings_search_collect',
	collectNonce: '',
	...( window.wcSettingsSearch ?? {} ),
};

/**
 * Add the searched text to a URL, and the search scope when it's not the default one.
 */
export const withSearch = ( url: string, query: string, scope: string ) =>
	addQueryArgs( url, {
		[ config.searchArg ]: query,
		...( scope === 'all' ? {} : { [ config.scopeArg ]: scope } ),
	} );
