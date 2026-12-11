<?php
/**
 * SearchProviderRegistry class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Admin\Settings\Search;

use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchEntries;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Registry of settings search providers.
 *
 * EXPERIMENTAL: the settings search is an experimental feature. This class, the
 * woocommerce_settings_search_register_providers action that hands it to plugins, and the format of the rows
 * can change or be removed in any release, without a deprecation period. Don't rely on them in production code yet.
 *
 * A provider gives what can be found on settings screens that draw their own UI, which the search can't
 * discover by itself. Providers register in the woocommerce_settings_search_register_providers action, which
 * fires each time the search collects what can be found, in admin screens and in other requests such as
 * searches through the REST API and the abilities: register providers in all of them.
 *
 * @since 11.6.0
 */
class SearchProviderRegistry {

	/**
	 * Registered providers, keyed by provider id: the rows or the callback that returns them, the cache key,
	 * and where the provider comes from.
	 *
	 * @var array<string, array{rows: callable|array, cache_key: string|null, source: string}>
	 */
	private array $providers = array();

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
	 * EXPERIMENTAL: this method and the format of the rows can change in any release.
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
	 * EXPERIMENTAL: this method can change in any release.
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
	 * Get the registered providers, for the settings search to build their results.
	 *
	 * @internal Not part of the API, even once the settings search stops being experimental.
	 *
	 * @return array<string, array{rows: callable|array, cache_key: string|null, source: string}> Keyed by provider id.
	 */
	public function get_providers(): array {
		return $this->providers;
	}
}
