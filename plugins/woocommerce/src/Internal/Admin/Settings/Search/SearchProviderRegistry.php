<?php
/**
 * SearchProviderRegistry class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchResultKind;

defined( 'ABSPATH' ) || exit;

/**
 * Registry of settings search providers.
 *
 * A provider gives what can be found on settings screens that draw their own UI, which the search
 * can't discover by itself. Providers are registered each time the search collects what can be found:
 * for a search, and when a settings screen is opened from a search result. The rows of a provider
 * are kept between requests, see register().
 *
 * The registry and its action are experimental, like the settings search itself, and can change.
 */
class SearchProviderRegistry {

	/**
	 * What a provider row can say it is. Anything else is a generic item.
	 */
	private const ALLOWED_KINDS = array( SettingsSearchResultKind::SECTION, SettingsSearchResultKind::GROUP, SettingsSearchResultKind::SETTING, SettingsSearchResultKind::SUGGESTION );

	/**
	 * Seconds until the rows of a provider with a cache key expire.
	 */
	private const EXPIRATION_WITH_KEY = DAY_IN_SECONDS;

	/**
	 * Seconds until the rows of a provider without a cache key expire: it can't tell when they change.
	 */
	private const EXPIRATION_WITHOUT_KEY = HOUR_IN_SECONDS;

	/**
	 * Seconds until a provider that failed is tried again, so that one failing slowly doesn't slow down every search.
	 */
	private const EXPIRATION_AFTER_FAILURE = 5 * MINUTE_IN_SECONDS;

	/**
	 * Registered providers, keyed by provider id: the rows or the callback that returns them, and the cache key.
	 *
	 * @var array<string, array{rows: callable|array, cache_key: string|null, source: string}>
	 */
	private array $providers = array();

	/**
	 * Whether the registration action has already been fired.
	 *
	 * @var bool
	 */
	private bool $registration_done = false;

	/**
	 * The options of the settings search.
	 *
	 * @var SearchOptions
	 */
	private SearchOptions $options;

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
	 * @param SearchOptions $options The options of the settings search.
	 * @param SearchCache   $cache   The cache of the settings search.
	 */
	final public function init( SearchOptions $options, SearchCache $cache ): void {
		$this->options = $options;
		$this->cache   = $cache;
	}

	/**
	 * Register a provider.
	 *
	 * The rows can be given as a function that takes no arguments and returns them. The search then keeps
	 * them between requests and only calls the function again when they expire (after an hour) or, if the
	 * provider gives a cache key, when the key changes. The cache key is a string that describes what the
	 * rows are built from: for example the plugin version and the options that change them. With a cache
	 * key the rows are kept for a day, and changes are found as soon as they happen.
	 *
	 * The rows can also be given as they are. They are then built on every search, so this is only right
	 * for a few rows that need no work to build.
	 *
	 * Each row is an array with:
	 * 'id', 'tab' (id of an existing settings tab) and 'title', which are required; and optionally
	 * 'kind' ('section', 'group', 'setting' or 'suggestion', for the label shown in the results),
	 * 'section' (section id), 'section_label', 'group' (label of the group the item is in), 'description',
	 * 'tip', 'keywords' (array of strings), 'url' (defaults to the URL of the tab and section),
	 * 'capability' (needed to see the result, besides the one needed to see the settings) and
	 * 'selector' (CSS selector of what to scroll to and outline when the result is opened; without it,
	 * that's the element whose id or name is the row id, if there is one).
	 *
	 * @since 11.6.0
	 *
	 * @param string         $id   Provider id, normally the plugin slug. The results are shown as coming from the plugin,
	 *                             theme or must-use plugin that calls this method.
	 * @param callable|array $rows Function that returns the rows, or the rows.
	 * @param array          $args {
	 *     Optional arguments.
	 *
	 *     @type string $cache_key What the rows are built from. Only used when the rows are given as a function.
	 * }
	 */
	public function register( string $id, callable|array $rows, array $args = array() ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- To know which plugin registers the provider.
		$caller = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 1 )[0]['file'] ?? '';

		$this->providers[ $id ] = array(
			'rows'      => $rows,
			'cache_key' => is_scalar( $args['cache_key'] ?? null ) ? (string) $args['cache_key'] : null,
			'source'    => SearchEntries::get_source_of_file( (string) $caller ),
		);
	}

	/**
	 * Check if providers can return rows that need a network request to be built.
	 *
	 * The store owner can turn this off in the settings of the search. A provider that can make a request
	 * to another site must check this and leave those rows out when it returns false.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function are_network_requests_allowed(): bool {
		return $this->options->are_network_requests_allowed();
	}

	/**
	 * Get the entries of all the providers.
	 *
	 * @since 11.6.0
	 *
	 * @param array $settings The collected settings screens, see SettingsSearch: 'tabs' (plain text labels keyed by tab id),
	 *                        'section_labels' (keyed by "{tab id}|{section id}") and 'build' (id of the collection,
	 *                        the stored entries of a provider are only used with the same one).
	 * @return array[] Entries as built by SearchEntries::create().
	 */
	public function get_entries( array $settings ): array {
		if ( ! $this->registration_done ) {
			$this->registration_done = true;

			try {
				/**
				 * Fires when the settings search needs its providers, to register them.
				 *
				 * It fires in admin screens and in other requests, such as searches through the REST API and the
				 * abilities: register providers in all of them, not only in admin screens.
				 *
				 * Experimental: the action and the registry can change while the settings search is experimental.
				 *
				 * @since 11.6.0
				 *
				 * @param SearchProviderRegistry $registry The registry: call its register() method.
				 */
				do_action( 'woocommerce_settings_search_register_providers', $this );
			} catch ( \Throwable $e ) {
				$this->log_failure( 'Registering the settings search providers failed', $e );
			}
		}

		$entries = array();
		foreach ( $this->providers as $provider_id => $provider ) {
			$provider_id = (string) $provider_id;
			if ( ! is_callable( $provider['rows'] ) ) {
				array_push( $entries, ...$this->create_entries( $provider['rows'], $provider_id, $provider['source'], $settings ) );
				continue;
			}

			// The rows of each cache key are kept apart: a key can depend on the user, like the country of the
			// business in the Payments provider, and users who share the settings screens would replace each other's.
			$cache_name = 'provider_' . $provider_id . '|' . md5( $provider['cache_key'] ?? '' );
			$cache_key  = $settings['build'] . '|' . ( $provider['cache_key'] ?? '' );
			$cached     = $this->cache->get( $cache_name, $cache_key );
			if ( ! is_null( $cached ) ) {
				array_push( $entries, ...$cached );
				continue;
			}

			try {
				$found      = $this->create_entries( ( $provider['rows'] )(), $provider_id, $provider['source'], $settings );
				$expiration = is_null( $provider['cache_key'] ) ? self::EXPIRATION_WITHOUT_KEY : self::EXPIRATION_WITH_KEY;
			} catch ( \Throwable $e ) {
				$this->log_failure( sprintf( 'Settings search provider "%s" failed', $provider_id ), $e );
				$found      = array();
				$expiration = self::EXPIRATION_AFTER_FAILURE;
			}

			$this->cache->set( $cache_name, $cache_key, $found, $expiration );
			array_push( $entries, ...$found );
		}

		return $entries;
	}

	/**
	 * Build the entries for the rows of a provider, leaving out and logging the invalid rows.
	 *
	 * @param mixed  $rows           The rows, as given by the provider.
	 * @param string $provider_id    The provider id.
	 * @param string $source         Where the provider comes from, see SearchEntries::get_source_of_file().
	 * @param array  $settings       The collected settings screens, see get_entries().
	 * @return array[] Entries as built by SearchEntries::create().
	 */
	private function create_entries( mixed $rows, string $provider_id, string $source, array $settings ): array {
		$entries = array();
		$dropped = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$entry = is_array( $row ) ? $this->create_entry( $row, $source, $settings ) : null;
			if ( is_null( $entry ) ) {
				++$dropped;
			} else {
				$entries[] = $entry;
			}
		}

		if ( ! is_array( $rows ) || $dropped > 0 ) {
			wc_get_logger()->warning(
				sprintf( 'Settings search provider "%1$s" returned invalid data (%2$d rows dropped).', $provider_id, $dropped ),
				array( 'source' => 'settings-search' )
			);
		}

		return $entries;
	}

	/**
	 * Log an error raised by the code of a provider.
	 *
	 * @param string     $what  What failed.
	 * @param \Throwable $error The error.
	 */
	private function log_failure( string $what, \Throwable $error ): void {
		wc_get_logger()->warning(
			sprintf( '%1$s: %2$s: %3$s', $what, get_class( $error ), $error->getMessage() ),
			array( 'source' => 'settings-search' )
		);
	}

	/**
	 * Validate a row returned by a provider and build an entry from it.
	 *
	 * @param array  $row      The row.
	 * @param string $source   Where the provider comes from, see SearchEntries::get_source_of_file().
	 * @param array  $settings The collected settings screens, see get_entries().
	 * @return array|null Null when the row is not valid.
	 */
	private function create_entry( array $row, string $source, array $settings ): ?array {
		$tabs           = $settings['tabs'];
		$section_labels = $settings['section_labels'];
		$id             = is_scalar( $row['id'] ?? null ) ? (string) $row['id'] : '';
		$tab            = is_string( $row['tab'] ?? null ) ? $row['tab'] : '';
		$section        = is_string( $row['section'] ?? null ) ? $row['section'] : '';
		$title          = SearchEntries::clean_text( $row['title'] ?? '' );
		if ( '' === $id || '' === $title || ! isset( $tabs[ $tab ] ) ) {
			return null;
		}

		$url = is_string( $row['url'] ?? null ) ? esc_url_raw( $row['url'] ) : '';
		$url = '' === $url ? SearchEntries::get_url( $tab, $section, $id ) : $url;

		$breadcrumb = array(
			array(
				'label' => $tabs[ $tab ],
				'url'   => SearchEntries::get_url( $tab ),
			),
		);

		$section_label = $section_labels[ $tab . '|' . $section ] ?? SearchEntries::clean_text( $row['section_label'] ?? '' );
		if ( '' !== $section && '' !== $section_label && $section_label !== $title ) {
			$breadcrumb[] = array(
				'label' => $section_label,
				'url'   => SearchEntries::get_url( $tab, $section ),
			);
		}

		$group = SearchEntries::clean_text( $row['group'] ?? '' );
		if ( '' !== $group ) {
			$breadcrumb[] = array(
				'label' => $group,
				'url'   => $url,
			);
		}

		$breadcrumb[] = array(
			'label' => $title,
			'url'   => $url,
		);

		$kind = SettingsSearchResultKind::tryFrom( is_string( $row['kind'] ?? null ) ? $row['kind'] : '' );
		$kind = in_array( $kind, self::ALLOWED_KINDS, true ) ? $kind : SettingsSearchResultKind::ITEM;

		return SearchEntries::create(
			array(
				'kind'        => $kind->value,
				'id'          => $id,
				'tab'         => $tab,
				'section'     => $section,
				'title'       => $title,
				'description' => SearchEntries::clean_text( $row['description'] ?? '' ),
				'tip'         => SearchEntries::clean_text( $row['tip'] ?? '' ),
				'keywords'    => SearchEntries::clean_keywords( $row['keywords'] ?? null ),
				'url'         => $url,
				'breadcrumb'  => $breadcrumb,
				'source'      => $source,
				'capability'  => is_string( $row['capability'] ?? null ) ? $row['capability'] : '',
				'selector'    => is_string( $row['selector'] ?? null ) ? $row['selector'] : '',
			)
		);
	}
}
