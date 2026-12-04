<?php
/**
 * SettingsSearch class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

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
	 * The registry of search providers.
	 *
	 * @var SearchProviderRegistry
	 */
	private SearchProviderRegistry $provider_registry;

	/**
	 * Entries collected in this request, null if not collected yet.
	 *
	 * @var array[]|null
	 */
	private ?array $entries = null;

	/**
	 * Tabs of the settings screen collected in this request.
	 *
	 * @var array<string, string>
	 */
	private array $tabs = array();

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param SettingsPagesCrawler   $pages_crawler     The crawler of settings pages.
	 * @param SettingsApiCrawler     $api_crawler       The crawler of form fields objects.
	 * @param SearchProviderRegistry $provider_registry The registry of search providers.
	 */
	final public function init( SettingsPagesCrawler $pages_crawler, SettingsApiCrawler $api_crawler, SearchProviderRegistry $provider_registry ): void {
		$this->pages_crawler     = $pages_crawler;
		$this->api_crawler       = $api_crawler;
		$this->provider_registry = $provider_registry;
	}

	/**
	 * Check if the settings search feature is enabled.
	 *
	 * @since 11.5.0
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return FeaturesUtil::feature_is_enabled( self::FEATURE_ID );
	}

	/**
	 * Search the settings.
	 *
	 * @since 11.5.0
	 *
	 * @param string $query The text to search for.
	 * @param array  $args  {
	 *     Optional arguments.
	 *
	 *     @type string $scope    Where to search, one of SearchEngine::get_scopes(). Default 'all'.
	 *     @type string $tab      Return only the results under the tab with this id.
	 *     @type string $kind     Return only the results of this kind: 'tab', 'section', 'group', 'setting' or 'suggestion'.
	 *     @type int    $page     Page of results to return. Default 1.
	 *     @type int    $per_page Results per page. Default 10.
	 *     @type bool   $fuzzy    Whether to look for words with a typo when nothing is found. Default true.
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
		$scope    = is_string( $args['scope'] ?? null ) ? $args['scope'] : 'all';
		$tab      = is_string( $args['tab'] ?? null ) ? $args['tab'] : '';
		$kind     = is_string( $args['kind'] ?? null ) ? $args['kind'] : '';
		$per_page = max( 1, (int) ( $args['per_page'] ?? self::DEFAULT_PER_PAGE ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );

		$entries = array_filter(
			$this->get_entries(),
			function ( array $entry ): bool {
				return '' === $entry['capability'] || current_user_can( $entry['capability'] );
			}
		);

		$is_fuzzy = false;
		$hits     = SearchEngine::search( $entries, $query, array( 'scope' => $scope ) );
		if ( empty( $hits ) && ( $args['fuzzy'] ?? true ) ) {
			$hits     = SearchEngine::search(
				$entries,
				$query,
				array(
					'scope' => $scope,
					'fuzzy' => true,
				)
			);
			$is_fuzzy = ! empty( $hits );
		}

		$counts      = array();
		$kind_counts = array_fill_keys( self::get_kinds(), 0 );
		foreach ( $hits as $hit ) {
			$counts[ $hit['entry']['tab'] ] = ( $counts[ $hit['entry']['tab'] ] ?? 0 ) + 1;
			++$kind_counts[ self::get_filter_kind( $hit['entry'] ) ];
		}
		$kinds = array();
		foreach ( array_filter( $kind_counts ) as $kind_id => $count ) {
			$kinds[] = array(
				'id'    => $kind_id,
				'count' => $count,
			);
		}
		$tabs = array();
		foreach ( $this->tabs as $tab_id => $label ) {
			if ( isset( $counts[ $tab_id ] ) ) {
				$tabs[] = array(
					'id'    => (string) $tab_id,
					'label' => $label,
					'count' => $counts[ $tab_id ],
				);
			}
		}

		if ( '' !== $tab ) {
			$hits = array_filter(
				$hits,
				function ( array $hit ) use ( $tab ): bool {
					return $hit['entry']['tab'] === $tab;
				}
			);
		}

		if ( '' !== $kind ) {
			$hits = array_filter(
				$hits,
				function ( array $hit ) use ( $kind ): bool {
					return self::get_filter_kind( $hit['entry'] ) === $kind;
				}
			);
		}

		$total = count( $hits );

		return array(
			'results'     => array_map( array( $this, 'get_result' ), array_slice( array_values( $hits ), ( $page - 1 ) * $per_page, $per_page ) ),
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
			'page'        => $page,
			'per_page'    => $per_page,
			'tabs'        => $tabs,
			'kinds'       => $kinds,
			'fuzzy'       => $is_fuzzy,
		);
	}

	/**
	 * Get the kinds of results that the search can be filtered by.
	 *
	 * @since 11.5.0
	 *
	 * @return string[]
	 */
	public static function get_kinds(): array {
		return array( SearchEntries::KIND_TAB, SearchEntries::KIND_SECTION, SearchEntries::KIND_GROUP, SearchEntries::KIND_SETTING, SearchEntries::KIND_SUGGESTION );
	}

	/**
	 * Get the kind that an entry counts as when filtering: the generic items of search providers go with the settings.
	 *
	 * @param array $entry The entry.
	 * @return string
	 */
	private static function get_filter_kind( array $entry ): string {
		return in_array( $entry['kind'], self::get_kinds(), true ) ? $entry['kind'] : SearchEntries::KIND_SETTING;
	}

	/**
	 * Get everything that can be found, for all users.
	 *
	 * @since 11.5.0
	 *
	 * @return array[] Entries as built by SearchEntries::create().
	 */
	public function get_entries(): array {
		if ( ! is_null( $this->entries ) ) {
			return $this->entries;
		}

		$this->tabs = $this->pages_crawler->get_tabs();

		// The same screen can be found by more than one crawler: the last one wins, in the position of the first.
		$entries = array();
		foreach ( array_merge( $this->pages_crawler->crawl( $this->tabs ), $this->api_crawler->crawl( $this->tabs ) ) as $entry ) {
			$entries[ SearchEntries::get_key( $entry ) ] = $entry;
		}

		$section_labels = array();
		foreach ( $entries as $entry ) {
			if ( SearchEntries::KIND_SECTION === $entry['kind'] ) {
				$section_labels[ $entry['tab'] . '|' . $entry['section'] ] = $entry['title'];
			}
		}

		foreach ( $this->provider_registry->get_entries( $this->tabs, $section_labels ) as $entry ) {
			$entries[ SearchEntries::get_key( $entry ) ] = $entry;
		}

		$this->entries = array_values( $entries );

		return $this->entries;
	}

	/**
	 * Build the public result for a match of the search engine.
	 *
	 * @param array $hit A match as returned by SearchEngine::search().
	 * @return array The entry without its internal keys, plus 'highlights' (ranges per field, as pairs of start
	 *               and length in UTF-16 code units) and 'matched' (names of the fields where the terms were found).
	 */
	private function get_result( array $hit ): array {
		$result = $hit['entry'];
		unset( $result['capability'], $result['selector'] );

		$result['highlights'] = $hit['highlights'];
		$result['matched']    = $hit['matched'];

		return $result;
	}
}
