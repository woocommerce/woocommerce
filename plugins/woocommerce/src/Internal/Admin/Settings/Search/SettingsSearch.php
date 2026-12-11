<?php
/**
 * SettingsSearch class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchHighlights;
use Automattic\WooCommerce\Enums\SettingsSearchScope;
use Automattic\WooCommerce\Enums\SettingsSearchResultKind;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Search in the WooCommerce settings screens: tabs, sections, groups of settings and settings.
 *
 * The settings screen, the REST API and the abilities all get their results from here.
 */
class SettingsSearch {

	/**
	 * Id of the feature that enables the settings search.
	 */
	public const FEATURE_ID = 'settings_search';

	/**
	 * Default number of results per page.
	 */
	public const DEFAULT_PER_PAGE = 10;

	/**
	 * Seconds until the collected settings screens expire, for the changes that don't change their cache key.
	 */
	private const SETTINGS_EXPIRATION = DAY_IN_SECONDS;

	/**
	 * Seconds until they expire when a settings page or a form fields object could not be read, so it's tried again sooner.
	 */
	private const INCOMPLETE_SETTINGS_EXPIRATION = HOUR_IN_SECONDS;

	/**
	 * Cache name of the settings screens collected in an admin screen.
	 */
	private const ADMIN_SETTINGS = 'settings-admin';

	/**
	 * Cache name of the settings screens collected in other requests, such as search requests to the REST API.
	 */
	private const OTHER_SETTINGS = 'settings-other';

	/**
	 * Longest time a request can be collecting the settings screens for others before another one can start.
	 */
	private const COLLECTION_LOCK_SECONDS = MINUTE_IN_SECONDS;

	/**
	 * The crawler of settings pages.
	 *
	 * @var SettingsPagesCrawler
	 */
	private SettingsPagesCrawler $pages_crawler;

	/**
	 * The crawler of form fields objects.
	 *
	 * @var SettingsApiCrawler
	 */
	private SettingsApiCrawler $api_crawler;

	/**
	 * The builder of the entries of the search providers.
	 *
	 * @var SearchProviderEntries
	 */
	private SearchProviderEntries $provider_entries;

	/**
	 * The cache of the settings search.
	 *
	 * @var SearchCache
	 */
	private SearchCache $cache;

	/**
	 * Entries collected in this request, null if not collected yet.
	 *
	 * @var array[]|null
	 */
	private ?array $entries = null;

	/**
	 * The settings screens collected or read from the cache in this request, null if not done yet.
	 *
	 * @var array{build: string, tabs: array<string, string>, section_labels: array<string, string>, entries: array[]}|null
	 */
	private ?array $settings = null;

	/**
	 * What the entries and settings kept in this request were collected for, see forget_outdated().
	 *
	 * @var string
	 */
	private string $collected_for = '';

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param SettingsPagesCrawler  $pages_crawler     The crawler of settings pages.
	 * @param SettingsApiCrawler    $api_crawler       The crawler of form fields objects.
	 * @param SearchProviderEntries $provider_entries The builder of the entries of the search providers.
	 * @param SearchCache           $cache             The cache of the settings search.
	 */
	final public function init( SettingsPagesCrawler $pages_crawler, SettingsApiCrawler $api_crawler, SearchProviderEntries $provider_entries, SearchCache $cache ): void {
		$this->pages_crawler    = $pages_crawler;
		$this->api_crawler      = $api_crawler;
		$this->provider_entries = $provider_entries;
		$this->cache            = $cache;
	}

	/**
	 * Check if the settings search feature is enabled.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return FeaturesUtil::feature_is_enabled( self::FEATURE_ID );
	}

	/**
	 * Search the settings.
	 *
	 * @since 11.6.0
	 *
	 * @param string $query The text to search for.
	 * @param array  $args  {
	 *     Optional arguments.
	 *
	 *     @type SettingsSearchScope|string $scope Where to search: a scope or its value. Everything by default, and for unknown values.
	 *     @type string $tab      Return only the results under the tab with this id.
	 *     @type string $kind     Return only the results of this kind: 'tab', 'section', 'group', 'setting' or 'suggestion'.
	 *     @type int    $page     Page of results to return. Default 1.
	 *     @type int    $per_page Results per page. Default 10.
	 *     @type bool   $fuzzy    Whether to look for words with a typo when nothing is found. Default true.
	 *     @type SettingsSearchHighlights|string $highlights Whether to return where the words were found, and the unit of the offsets:
	 *                            a value of the enum or its string. Not returned by default, and for unknown values.
	 * }
	 * @return array {
	 *     @type array[] $results     The results of the requested page, see get_result().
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
		$scope    = $args['scope'] ?? null;
		$scope    = $scope instanceof SettingsSearchScope ? $scope : ( SettingsSearchScope::tryFrom( is_string( $scope ) ? $scope : '' ) ?? SettingsSearchScope::ALL );
		$tab      = is_string( $args['tab'] ?? null ) ? $args['tab'] : '';
		$kind     = is_string( $args['kind'] ?? null ) ? $args['kind'] : '';
		$per_page = max( 1, (int) ( $args['per_page'] ?? self::DEFAULT_PER_PAGE ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$unit     = $args['highlights'] ?? null;
		$unit     = $unit instanceof SettingsSearchHighlights ? $unit : ( SettingsSearchHighlights::tryFrom( is_string( $unit ) ? $unit : '' ) ?? SettingsSearchHighlights::NONE );
		$options  = array(
			'scope'      => $scope,
			'highlights' => $unit,
		);

		$entries = array_filter(
			$this->get_entries(),
			function ( array $entry ): bool {
				return '' === $entry['capability'] || current_user_can( $entry['capability'] );
			}
		);

		$is_fuzzy = false;
		$hits     = SearchEngine::search( $entries, $query, $options );
		if ( empty( $hits ) && ( $args['fuzzy'] ?? true ) ) {
			$hits     = SearchEngine::search( $entries, $query, array_merge( $options, array( 'fuzzy' => true ) ) );
			$is_fuzzy = ! empty( $hits );
		}

		// The counts are of everything found, so the filter links can show them next to the filter in use.
		$tabs  = $this->count_by_tab( $hits );
		$kinds = $this->count_by_kind( $hits );
		$hits  = array_filter(
			$hits,
			function ( array $hit ) use ( $tab, $kind ): bool {
				return ( '' === $tab || $hit['entry']['tab'] === $tab ) && ( '' === $kind || self::get_filter_kind( $hit['entry'] ) === $kind );
			}
		);

		$total       = count( $hits );
		$total_pages = (int) ceil( $total / $per_page );

		return array(
			// A page past the last one has nothing, and its offset could be too big for an integer.
			'results'     => $page > $total_pages ? array() : array_map( fn( array $hit ): array => $this->get_result( $hit, SettingsSearchHighlights::NONE !== $unit ), array_slice( array_values( $hits ), ( $page - 1 ) * $per_page, $per_page ) ),
			'total'       => $total,
			'total_pages' => $total_pages,
			'page'        => $page,
			'per_page'    => $per_page,
			'tabs'        => $tabs,
			'kinds'       => $kinds,
			'fuzzy'       => $is_fuzzy,
		);
	}

	/**
	 * Count the matches under each settings tab, in the order of the tabs.
	 *
	 * @param array[] $hits Matches as returned by SearchEngine::search().
	 * @return array[] One item per tab with matches: 'id', 'label' and 'count'.
	 */
	private function count_by_tab( array $hits ): array {
		$counts = array_count_values( array_column( array_column( $hits, 'entry' ), 'tab' ) );

		$tabs = array();
		foreach ( $this->get_tabs() as $tab_id => $label ) {
			if ( isset( $counts[ $tab_id ] ) ) {
				$tabs[] = array(
					'id'    => (string) $tab_id,
					'label' => $label,
					'count' => $counts[ $tab_id ],
				);
			}
		}

		return $tabs;
	}

	/**
	 * Count the matches of each kind that the search can be filtered by.
	 *
	 * @param array[] $hits Matches as returned by SearchEngine::search().
	 * @return array[] One item per kind with matches: 'id' and 'count'.
	 */
	private function count_by_kind( array $hits ): array {
		$counts = array_fill_keys( self::get_kinds(), 0 );
		foreach ( $hits as $hit ) {
			++$counts[ self::get_filter_kind( $hit['entry'] ) ];
		}

		$kinds = array();
		foreach ( array_filter( $counts ) as $kind_id => $count ) {
			$kinds[] = array(
				'id'    => $kind_id,
				'count' => $count,
			);
		}

		return $kinds;
	}

	/**
	 * Add the English title of each entry to its keywords, so that a store with WooCommerce in another language
	 * can be searched with the words of the documentation, which is in English.
	 *
	 * The settings screens are collected again in English. Both collections go through the same screens in the same
	 * order, so their entries are paired by position when they are of the same kinds; otherwise by key, which misses
	 * the groups and settings whose id is made from their title. Texts that are translated before that, when an
	 * object is created, stay in the language of the site: the names of the tabs, and the form fields of payment
	 * gateways and emails, for example. If the English collection fails, the entries are left as they are.
	 *
	 * @param array[] $found Entries in the order the crawlers found them, in the language of the request.
	 * @param array   $tabs  Tabs of the settings screen.
	 */
	private function add_english_titles( array &$found, array $tabs ): void {
		if ( ! switch_to_locale( 'en_US' ) ) {
			return;
		}

		try {
			$english = array_merge( $this->pages_crawler->crawl( $tabs ), $this->api_crawler->crawl( $tabs ) );
		} catch ( \Throwable $e ) {
			wc_get_logger()->warning(
				sprintf( 'The settings search could not collect the settings in English: %1$s: %2$s', get_class( $e ), $e->getMessage() ),
				array( 'source' => 'settings-search' )
			);
			return;
		} finally {
			restore_previous_locale();
		}

		$is_aligned = array_column( $english, 'kind' ) === array_column( $found, 'kind' );
		if ( ! $is_aligned ) {
			$positions = array();
			foreach ( $found as $position => $entry ) {
				$positions[ SearchEntries::get_key( $entry ) ] = $position;
			}
		}

		foreach ( $english as $position => $entry ) {
			$position = $is_aligned ? $position : ( $positions[ SearchEntries::get_key( $entry ) ] ?? null );
			$title    = $entry['title'];
			if ( is_null( $position ) || '' === $title || 0 === strcasecmp( $title, $found[ $position ]['title'] ) || in_array( $title, $found[ $position ]['keywords'], true ) ) {
				continue;
			}
			$found[ $position ]['keywords'][] = $title;
		}
	}

	/**
	 * Get the tabs of the settings screen: plain text labels keyed by tab id.
	 *
	 * @return array<string, string>
	 */
	private function get_tabs(): array {
		return $this->get_settings()['tabs'];
	}

	/**
	 * Get the kinds of results that the search can be filtered by.
	 *
	 * @since 11.6.0
	 *
	 * @return string[]
	 */
	public static function get_kinds(): array {
		return array( SettingsSearchResultKind::TAB->value, SettingsSearchResultKind::SECTION->value, SettingsSearchResultKind::GROUP->value, SettingsSearchResultKind::SETTING->value, SettingsSearchResultKind::SUGGESTION->value );
	}

	/**
	 * Get the kind that an entry counts as when filtering: the generic items of search providers go with the settings.
	 *
	 * @param array $entry The entry.
	 * @return string
	 */
	private static function get_filter_kind( array $entry ): string {
		return in_array( $entry['kind'], self::get_kinds(), true ) ? $entry['kind'] : SettingsSearchResultKind::SETTING->value;
	}

	/**
	 * Get everything that can be found, for all users.
	 *
	 * The capability of each provider row is checked when searching. The settings screens are collected for the
	 * capabilities of the current user and shared by users with the same ones: see SearchCache.
	 *
	 * @since 11.6.0
	 *
	 * @return array[] Entries as built by SearchEntries::create().
	 */
	public function get_entries(): array {
		$this->forget_outdated();
		if ( ! is_null( $this->entries ) ) {
			return $this->entries;
		}

		$settings = $this->get_settings();
		$entries  = $settings['entries'];
		foreach ( $this->provider_entries->get_entries( $settings ) as $entry ) {
			$entries[ SearchEntries::get_key( $entry ) ] = $entry;
		}

		$this->entries = array_values( $entries );

		return $this->entries;
	}

	/**
	 * Check if this admin screen should collect the settings screens for requests that are not for admin screens,
	 * because what is stored is missing or out of date.
	 *
	 * Some plugins only add their settings pages in admin screens, so a search request to the REST API, or an
	 * ability, doesn't find them when it collects the settings screens itself.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function needs_collection(): bool {
		return is_admin() && ! $this->cache->has( self::ADMIN_SETTINGS, $this->cache->get_settings_key() );
	}

	/**
	 * Collect the settings screens and the rows of the providers in this admin request, unless they are already
	 * stored or another request is collecting them, so that requests that are not for admin screens can use them.
	 *
	 * @since 11.6.0
	 *
	 * @return bool Whether this request collected them.
	 */
	public function collect_for_other_requests(): bool {
		if ( ! $this->needs_collection() || ! $this->cache->lock( self::ADMIN_SETTINGS, self::COLLECTION_LOCK_SECONDS ) ) {
			return false;
		}

		try {
			$this->get_entries();
		} finally {
			$this->cache->unlock( self::ADMIN_SETTINGS );
		}

		return true;
	}

	/**
	 * Get the tabs, sections, groups and settings that the settings screens declare, from the cache when possible.
	 *
	 * Admin screens store what they collect apart from other requests, which use it when there is something:
	 * see collect_for_other_requests().
	 *
	 * @return array{build: string, tabs: array<string, string>, section_labels: array<string, string>, entries: array[]}
	 *               'build' identifies each time they are collected, and 'entries' are keyed by SearchEntries::get_key().
	 */
	private function get_settings(): array {
		$this->forget_outdated();
		if ( ! is_null( $this->settings ) ) {
			return $this->settings;
		}

		$key            = $this->cache->get_settings_key();
		$own            = is_admin() ? self::ADMIN_SETTINGS : self::OTHER_SETTINGS;
		$this->settings = $this->read_stored_settings( array_unique( array( self::ADMIN_SETTINGS, $own ) ), $key );
		if ( is_null( $this->settings ) ) {
			$this->settings = $this->collect_settings();
			$is_complete    = ! $this->pages_crawler->has_failed() && ! $this->api_crawler->has_failed();
			$this->cache->set( $own, $key, $this->settings, $is_complete ? self::SETTINGS_EXPIRATION : self::INCOMPLETE_SETTINGS_EXPIRATION );
		}

		return $this->settings;
	}

	/**
	 * Forget what was collected earlier in this request when it's out of date, or was collected in another language
	 * or for a user with other capabilities.
	 */
	private function forget_outdated(): void {
		$collected_for = $this->cache->get_settings_key() . '|' . $this->cache->get_context();
		if ( $collected_for !== $this->collected_for ) {
			$this->collected_for = $collected_for;
			$this->entries       = null;
			$this->settings      = null;
		}
	}

	/**
	 * Read the first valid stored copy of the settings screens.
	 *
	 * @param string[] $names Names of the stored copies, in order of preference.
	 * @param string   $key   The key they must have been stored with.
	 * @return array{build: string, tabs: array<string, string>, section_labels: array<string, string>, entries: array[]}|null
	 *               In the format of get_settings(), or null if none is stored.
	 */
	private function read_stored_settings( array $names, string $key ): ?array {
		foreach ( $names as $name ) {
			$cached = $this->cache->get( $name, $key );
			if ( is_string( $cached['build'] ?? null ) && is_array( $cached['tabs'] ?? null ) && is_array( $cached['section_labels'] ?? null ) && is_array( $cached['entries'] ?? null ) ) {
				return array(
					'build'          => $cached['build'],
					'tabs'           => $cached['tabs'],
					'section_labels' => $cached['section_labels'],
					'entries'        => $cached['entries'],
				);
			}
		}

		return null;
	}

	/**
	 * Collect the settings screens by reading the settings pages and the form fields objects.
	 *
	 * @return array{build: string, tabs: array<string, string>, section_labels: array<string, string>, entries: array[]}
	 *               In the format of get_settings().
	 */
	private function collect_settings(): array {
		$tabs  = $this->pages_crawler->get_tabs();
		$found = array_merge( $this->pages_crawler->crawl( $tabs ), $this->api_crawler->crawl( $tabs ) );
		if ( 'en_US' !== determine_locale() ) {
			$this->add_english_titles( $found, $tabs );
		}

		// The same screen can be found by more than one crawler: the last one wins, in the position of the first.
		$entries = array();
		foreach ( $found as $entry ) {
			$entries[ SearchEntries::get_key( $entry ) ] = $entry;
		}

		$section_labels = array();
		foreach ( $entries as $entry ) {
			if ( SettingsSearchResultKind::SECTION->value === $entry['kind'] ) {
				$section_labels[ $entry['tab'] . '|' . $entry['section'] ] = $entry['title'];
			}
		}

		return array(
			'build'          => uniqid( '', true ),
			'tabs'           => $tabs,
			'section_labels' => $section_labels,
			'entries'        => $entries,
		);
	}

	/**
	 * Build the public result for a match of the search engine.
	 *
	 * @param array $hit             A match as returned by SearchEngine::search().
	 * @param bool  $with_highlights Whether the highlights were asked for.
	 * @return array The entry without its internal keys, plus 'matched' (names of the fields where the terms were found)
	 *               and, when asked for, 'highlights' (ranges per field, as pairs of start and length).
	 */
	private function get_result( array $hit, bool $with_highlights ): array {
		$result = $hit['entry'];
		unset( $result['capability'], $result['selector'] );

		$result['source_name'] = SearchEntries::get_source_name( (string) $result['source'] );

		$result['matched'] = $hit['matched'];
		if ( $with_highlights ) {
			$result['highlights'] = $hit['highlights'];
		}

		return $result;
	}
}
