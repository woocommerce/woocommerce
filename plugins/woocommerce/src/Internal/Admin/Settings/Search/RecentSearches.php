<?php
/**
 * RecentSearches class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

defined( 'ABSPATH' ) || exit;

/**
 * The recent settings searches of the current user that found something, most recent first.
 *
 * They are kept for each user and site, as many as the "Recent searches" option says.
 */
class RecentSearches {

	/**
	 * Name of the user option where the searches are kept.
	 */
	public const USER_OPTION = 'woocommerce_settings_search_recent';

	/**
	 * Longest search that is kept, in characters.
	 */
	private const MAX_LENGTH = 100;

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
	 * Get the recent searches of the current user, most recent first.
	 *
	 * @since 11.6.0
	 *
	 * @return string[]
	 */
	public function get(): array {
		$limit = $this->options->get_recent_searches();
		$user  = get_current_user_id();
		if ( 0 === $limit || 0 === $user ) {
			return array();
		}

		$searches = get_user_option( self::USER_OPTION, $user );

		return array_slice( array_values( array_filter( is_array( $searches ) ? $searches : array(), 'is_string' ) ), 0, $limit );
	}

	/**
	 * Forget the recent searches of the current user.
	 *
	 * @since 11.6.0
	 */
	public function clear(): void {
		$user = get_current_user_id();
		if ( 0 !== $user ) {
			delete_user_option( $user, self::USER_OPTION );
		}
	}

	/**
	 * Add a search as the most recent one of the current user, removing it from where it was if it was already there.
	 *
	 * @since 11.6.0
	 *
	 * @param string $search The searched text.
	 */
	public function add( string $search ): void {
		$search = trim( (string) preg_replace( '/\s+/u', ' ', $search ) );
		$limit  = $this->options->get_recent_searches();
		$user   = get_current_user_id();
		if ( '' === $search || mb_strlen( $search ) > self::MAX_LENGTH || 0 === $limit || 0 === $user ) {
			return;
		}

		$previous = $this->get();
		if ( ( $previous[0] ?? null ) === $search ) {
			return;
		}

		$others = array_filter(
			$previous,
			function ( string $earlier ) use ( $search ): bool {
				return mb_strtolower( $earlier, 'UTF-8' ) !== mb_strtolower( $search, 'UTF-8' );
			}
		);
		update_user_option( $user, self::USER_OPTION, array_slice( array_merge( array( $search ), $others ), 0, $limit ) );
	}
}
