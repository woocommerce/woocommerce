<?php

namespace Automattic\WooCommerce\Blocks\Patterns;

/**
 * PTKPatterns class.
 *
 * @internal
 * @deprecated since 11.5, unwired and kept as a stub only.
 */
class PTKPatternsStore {
	const OPTION_NAME = 'ptk_patterns';

	/**
	 * Hook and action name used to trigger fetching patterns.
	 */
	const FETCH_PATTERNS_ACTION = 'fetch_patterns';

	const CATEGORY_MAPPING = array( 'testimonials' => 'reviews' );

	/**
	 * Constructor for the class.
	 *
	 * @param PTKClient $ptk_client An instance of PatternsToolkit.
	 */
	public function __construct( PTKClient $ptk_client ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- deprecated stub
	}

	/**
	 * Resets the cached patterns when tracking is disabled and cancels old fetch jobs otherwise.
	 *
	 * @return void
	 */
	public function flush_or_fetch_patterns() {
		wc_deprecated_function( __METHOD__, '11.5.0' );
	}

	/**
	 * Cancel old fetch pattern actions.
	 * This is called by the `action_scheduler_ensure_recurring_actions` hook.
	 *
	 * @return void
	 */
	public function ensure_recurring_fetch_patterns_if_enabled() {
		wc_deprecated_function( __METHOD__, '11.5.0' );
	}

	/**
	 * Get the patterns from the Patterns Toolkit cache.
	 *
	 * @return array
	 */
	public function get_patterns() {
		wc_deprecated_function( __METHOD__, '11.5.0' );
		return array();
	}

	/**
	 * Cancel old fetch jobs when the WooCommerce plugin is updated.
	 *
	 * @param \WP_Upgrader $upgrader_object WP_Upgrader instance.
	 * @param array        $options         Array of bulk item update data.
	 *
	 * @return void
	 */
	public function fetch_patterns_on_plugin_update( $upgrader_object, $options ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- deprecated stub
		wc_deprecated_function( __METHOD__, '11.5.0' );
	}

	/**
	 * Reset the cached patterns to fetch them again from the PTK.
	 *
	 * @since 10.4.1 Unscheduling is deferred if Action Scheduler hasn't initialized yet.
	 * @return void
	 */
	public function flush_cached_patterns() {
		wc_deprecated_function( __METHOD__, '11.5.0' );
	}

	/**
	 * Reset the cached patterns and fetch them again from the PTK API.
	 *
	 * @return void
	 */
	public function fetch_patterns() {
		wc_deprecated_function( __METHOD__, '11.5.0' );
	}
}
