<?php
/**
 * SettingsSearch class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchHighlights;
use Automattic\WooCommerce\Enums\SettingsSearchScope;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchCache;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearch as SettingsSearchService;

defined( 'ABSPATH' ) || exit;

/**
 * Search in the WooCommerce settings screens from code.
 *
 * EXPERIMENTAL: the settings search is an experimental feature, behind the settings_search feature flag.
 * This class, its methods, its constants and the format of the results can change or be removed in any
 * release, without a deprecation period. Don't rely on them in production code yet.
 *
 * Get it from the WooCommerce container: wc_get_container()->get( SettingsSearch::class ).
 *
 * @since 11.6.0
 */
class SettingsSearch {

	/**
	 * Query argument with the searched text. The results screen is the settings screen with it and without a tab;
	 * a settings screen opened from a result has it too, so that the searched terms can be marked.
	 *
	 * EXPERIMENTAL: can change in any release.
	 *
	 * @since 11.6.0
	 */
	public const SEARCH_ARG = 'wc_settings_search';

	/**
	 * Query argument with the id of the setting to locate when a settings screen is opened from a result.
	 *
	 * EXPERIMENTAL: can change in any release.
	 *
	 * @since 11.6.0
	 */
	public const HIGHLIGHT_ARG = 'wc_settings_highlight';

	/**
	 * The search service.
	 *
	 * @var SettingsSearchService
	 */
	private SettingsSearchService $search;

	/**
	 * The cache of the settings search.
	 *
	 * @var SearchCache
	 */
	private SearchCache $cache;

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param SettingsSearchService $search The search service.
	 * @param SearchCache           $cache  The cache of the settings search.
	 */
	final public function init( SettingsSearchService $search, SearchCache $cache ): void {
		$this->search = $search;
		$this->cache  = $cache;
	}

	/**
	 * Check if the settings search feature is enabled. Nothing else in this class works when it's not.
	 *
	 * EXPERIMENTAL: can change in any release.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return SettingsSearchService::is_enabled();
	}

	/**
	 * Search the settings screens, for the current user: results that need a capability the user doesn't have
	 * are left out.
	 *
	 * EXPERIMENTAL: this method, its arguments and the format of the results can change in any release.
	 *
	 * @since 11.6.0
	 *
	 * @param string $query The text to search for. Words are matched where they start a word; text in double quotes is one term.
	 * @param array  $args  {
	 *     Optional arguments.
	 *
	 *     @type SettingsSearchScope|string $scope    Where to search. Everything by default, and for unknown values.
	 *     @type string                     $tab      Return only the results under the tab with this id.
	 *     @type string                     $kind     Return only the results of this kind: 'tab', 'section', 'group', 'setting' or 'suggestion'.
	 *     @type int                        $page     Page of results to return. Default 1.
	 *     @type int                        $per_page Results per page. Default 10.
	 *     @type bool                       $fuzzy    Whether to look for words with a typo when nothing is found. Default true.
	 *     @type SettingsSearchHighlights|string $highlights Whether to return where the words were found, and the unit
	 *                                      of the offsets. Not returned by default, and for unknown values.
	 * }
	 * @return array {
	 *     @type array[] $results     The results of the requested page. Each has 'kind', 'id', 'tab', 'section', 'title',
	 *                                'description', 'tip', 'keywords', 'url', 'breadcrumb' (list of 'label' and 'url'),
	 *                                'source' and 'source_name' (where the result comes from, empty name for WooCommerce),
	 *                                'matched' (the fields where the terms were found) and, when asked for, 'highlights'
	 *                                (matched ranges per field, as pairs of start and length in the unit asked for).
	 *     @type int     $total       Number of results, after applying the tab and kind filters.
	 *     @type int     $total_pages Number of pages.
	 *     @type int     $page        The returned page.
	 *     @type int     $per_page    Results per page.
	 *     @type array[] $tabs        Tabs having results, before applying the filters: 'id', 'label' and 'count'.
	 *     @type array[] $kinds       Kinds of results found, before applying the filters: 'id' and 'count'.
	 *     @type bool    $fuzzy       Whether the results are words similar to the searched ones.
	 * }
	 */
	public function search( string $query, array $args = array() ): array {
		return $this->search->search( $query, $args );
	}

	/**
	 * Make what the search collected from the settings screens out of date, so that it's collected again.
	 *
	 * EXPERIMENTAL: can change in any release.
	 *
	 * Saving a settings screen, updating plugins and switching features already do this. Call it when a plugin
	 * changes which settings pages, sections or settings it shows in another way, for example through its own
	 * REST API. Search providers don't need it: they give a cache key when registering.
	 *
	 * @since 11.6.0
	 */
	public function invalidate(): void {
		$this->cache->invalidate();
	}
}
