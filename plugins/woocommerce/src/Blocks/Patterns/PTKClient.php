<?php
namespace Automattic\WooCommerce\Blocks\Patterns;

/**
 * PatternsToolkit class.
 *
 * @internal
 * @deprecated since 11.5, unwired and kept as a stub only.
 */
class PTKClient {
	/**
	 *  The Patterns Toolkit API URL
	 */
	const PATTERNS_TOOLKIT_URL = 'https://public-api.wordpress.com/rest/v1/ptk/patterns/';

	/**
	 * Constructor.
	 */
	public function __construct() {
	}

	/**
	 * Fetch the WooCommerce patterns from the Patterns Toolkit (PTK) API.
	 *
	 * @param array $options Options for fetching patterns.
	 * @return array
	 */
	public function fetch_patterns( array $options = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- deprecated stub
		wc_deprecated_function( __METHOD__, '11.5.0' );
		return array();
	}

	/**
	 * Validate the patterns toolkit patterns.
	 *
	 * @param array $patterns The patterns to validate.
	 * @return bool
	 */
	public function is_valid_schema( $patterns ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- deprecated stub
		wc_deprecated_function( __METHOD__, '11.5.0' );
		return true;
	}
}
