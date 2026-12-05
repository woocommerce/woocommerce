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
 * A provider is a function that returns what can be found on settings screens that draw their own UI,
 * which the search can't discover by itself. It's called when the search collects what can be found:
 * for a search, and when a settings screen is opened from a search result.
 *
 * The registry and its action are experimental, like the settings search itself, and can change.
 */
class SearchProviderRegistry {

	/**
	 * What a provider row can say it is. Anything else is a generic item.
	 */
	private const ALLOWED_KINDS = array( SettingsSearchResultKind::SECTION, SettingsSearchResultKind::GROUP, SettingsSearchResultKind::SETTING, SettingsSearchResultKind::SUGGESTION );

	/**
	 * Registered provider callbacks, keyed by provider id.
	 *
	 * @var array<string, callable>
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
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param SearchOptions $options The options of the settings search.
	 */
	final public function init( SearchOptions $options ): void {
		$this->options = $options;
	}

	/**
	 * Register a provider.
	 *
	 * The callback takes no arguments and returns a list of rows. Each row is an array with:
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
	 * @param string   $id       Provider id, normally the plugin slug. It's shown as the source of the results.
	 * @param callable $callback Function that returns the rows.
	 */
	public function register( string $id, callable $callback ): void {
		$this->providers[ $id ] = $callback;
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
	 * @param array<string, string> $tabs           Tabs of the settings screen: plain text labels keyed by tab id.
	 * @param array<string, string> $section_labels Known section labels, keyed by "{tab id}|{section id}".
	 * @return array[] Entries as built by SearchEntries::create().
	 */
	public function get_entries( array $tabs, array $section_labels ): array {
		if ( ! $this->registration_done ) {
			$this->registration_done = true;

			try {
				/**
				 * Fires when the settings search needs its providers, to register them.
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
		foreach ( $this->providers as $provider_id => $callback ) {
			try {
				$rows = $callback();
			} catch ( \Throwable $e ) {
				$this->log_failure( sprintf( 'Settings search provider "%s" failed', $provider_id ), $e );
				continue;
			}

			$dropped = 0;
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$entry = is_array( $row ) ? $this->create_entry( $row, (string) $provider_id, $tabs, $section_labels ) : null;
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
	 * @param array  $row            The row.
	 * @param string $provider_id    The provider id.
	 * @param array  $tabs           Tab labels keyed by tab id.
	 * @param array  $section_labels Section labels keyed by "{tab id}|{section id}".
	 * @return array|null Null when the row is not valid.
	 */
	private function create_entry( array $row, string $provider_id, array $tabs, array $section_labels ): ?array {
		$id      = is_scalar( $row['id'] ?? null ) ? (string) $row['id'] : '';
		$tab     = is_string( $row['tab'] ?? null ) ? $row['tab'] : '';
		$section = is_string( $row['section'] ?? null ) ? $row['section'] : '';
		$title   = SearchEntries::clean_text( $row['title'] ?? '' );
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
				'source'      => $provider_id,
				'capability'  => is_string( $row['capability'] ?? null ) ? $row['capability'] : '',
				'selector'    => is_string( $row['selector'] ?? null ) ? $row['selector'] : '',
			)
		);
	}
}
