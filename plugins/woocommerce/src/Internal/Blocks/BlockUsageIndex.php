<?php
/**
 * BlockUsageIndex class.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Blocks;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Blocks\BlockPatterns;
use Automattic\WooCommerce\Blocks\BlockTypesController;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Enums\BlockUsageIndexStatus;

/**
 * Records which WooCommerce blocks saved content on the site uses.
 *
 * Block types are registered on `init`, before the main query runs, so the content of the page being rendered is
 * not known at that point. This index is kept up to date when content is saved instead, so the decision at `init`
 * is a single read of an autoloaded option.
 *
 * The block names each source uses ('post:123', 'widgets', 'runtime') are kept in a separate option that is not
 * autoloaded, and only sources that use WooCommerce blocks are stored. The autoloaded option only holds the union of
 * those names, so it stays small however many posts use blocks. Every post type is covered (pages, products,
 * synced patterns, template parts, navigation menus), as are block widgets. Content changed without the usual save
 * hooks is covered by the render-time safety net in BlockTypesController.
 *
 * @internal
 *
 * @since 11.5.0
 */
class BlockUsageIndex {

	/**
	 * Name of the autoloaded option that stores the index status and the block names in use.
	 */
	const OPTION_NAME = 'woocommerce_block_usage_index';

	/**
	 * Name of the option that stores the block names each source uses.
	 */
	const SOURCES_OPTION_NAME = 'woocommerce_block_usage_sources';

	/**
	 * Action Scheduler hook that (re)builds the index.
	 */
	const BUILD_ACTION = 'woocommerce_build_block_usage_index';

	/**
	 * Index format version. Bumping it makes every site rebuild the index.
	 */
	const VERSION = 1;

	/**
	 * Name of the option that serves as a lock while the sources are read and written, so two requests can't
	 * overwrite each other's changes.
	 */
	const LOCK_OPTION_NAME = 'woocommerce_block_usage_lock';

	/**
	 * Seconds after which a lock that was never released is considered abandoned.
	 */
	const LOCK_TIMEOUT = 60;

	/**
	 * How many times a build, or a background rebuild, is scheduled in a row without finishing before giving up, for
	 * example when it keeps running out of memory.
	 */
	const MAX_BUILD_ATTEMPTS = 3;

	/**
	 * Stands for "every WooCommerce block", for content whose blocks can't be listed.
	 */
	const ALL_BLOCKS = '*';

	/**
	 * The legacy Products (Beta) block, saved as a core/query block with a WooCommerce namespace attribute.
	 */
	const PRODUCT_QUERY_BLOCK = 'woocommerce/product-query';

	/**
	 * Blocks that render other WooCommerce blocks they build themselves, bypassing the render hooks.
	 */
	const IMPLIED_BLOCKS = array(
		'woocommerce/product-image' => array( 'woocommerce/product-sale-badge' ),
		'woocommerce/add-to-cart-with-options-variation-selector-attribute-options' => array( 'woocommerce/dropdown', 'woocommerce/product-filter-chips' ),
	);

	/**
	 * How old a finished index gets before it is rebuilt in the background, which catches content written without the
	 * save hooks (imports, migrations, search and replace) and drops runtime entries that no longer apply.
	 */
	const REBUILD_INTERVAL = 7 * 24 * 60 * 60;

	/**
	 * How long to wait before asking for another background rebuild, if one was asked for but didn't finish.
	 */
	const REBUILD_RETRY_INTERVAL = 24 * 60 * 60;

	/**
	 * Delay before a background rebuild runs, so several plugin or theme changes in a row lead to one rebuild.
	 */
	const REBUILD_DELAY = 60;

	/**
	 * How deep pattern references are followed into pattern content.
	 */
	const MAX_PATTERN_DEPTH = 3;

	/**
	 * Posts whose content is read per query during a full build.
	 */
	const BUILD_BATCH_SIZE = 100;

	/**
	 * Hook into the places content is saved. Runs on every request: content is saved from the admin, REST and WP-CLI.
	 *
	 * @internal
	 */
	public function register_hooks(): void {
		add_action( 'wp_after_insert_post', array( $this, 'handle_post_saved' ), 10, 2 );
		add_action( 'deleted_post', array( $this, 'handle_post_deleted' ) );
		add_action( 'add_option_widget_block', array( $this, 'handle_widgets_saved' ), 10, 0 );
		add_action( 'update_option_widget_block', array( $this, 'handle_widgets_saved' ), 10, 0 );
		add_action( self::BUILD_ACTION, array( $this, 'build' ) );

		// Themes and plugins provide patterns, whose blocks are looked up when the index is built.
		add_action( 'switch_theme', array( $this, 'schedule_rebuild' ), 10, 0 );
		add_action( 'upgrader_process_complete', array( $this, 'schedule_rebuild' ), 10, 0 );
		add_action( 'activated_plugin', array( $this, 'handle_plugin_toggled' ) );
		add_action( 'deactivated_plugin', array( $this, 'handle_plugin_toggled' ) );
	}

	/**
	 * Whether a full build has finished. Schedules one when the site has no index yet, the index is from another
	 * WooCommerce version, or an earlier build never finished.
	 *
	 * @since 11.5.0
	 *
	 * @return bool
	 */
	public function is_ready(): bool {
		$index = $this->get_index();
		if ( null === $index || BlockUsageIndexStatus::COMPLETE !== $index['status'] ) {
			$this->schedule_build();
			return false;
		}

		$now = time();
		if ( (int) ( $index['built_at'] ?? 0 ) < $now - self::REBUILD_INTERVAL && (int) ( $index['rebuild_requested_at'] ?? 0 ) < $now - self::REBUILD_RETRY_INTERVAL ) {
			$index['rebuild_requested_at'] = $now;
			$this->write_index( $index );
			$this->schedule_rebuild();
		}

		return true;
	}

	/**
	 * Rebuild the index in the background, keeping the current one in use until the new one is ready.
	 *
	 * @internal
	 */
	public function schedule_rebuild(): void {
		if ( ! did_action( 'init' ) ) {
			add_action( 'init', array( $this, 'schedule_rebuild' ) );
			return;
		}

		$index = $this->get_index();
		if (
			null === $index
			|| (int) ( $index['rebuild_attempts'] ?? 0 ) >= self::MAX_BUILD_ATTEMPTS
			|| ! function_exists( 'as_has_scheduled_action' )
			|| as_has_scheduled_action( self::BUILD_ACTION, array(), 'woocommerce' )
		) {
			return;
		}

		$index['rebuild_attempts'] = (int) ( $index['rebuild_attempts'] ?? 0 ) + 1;
		$this->write_index( $index );
		as_schedule_single_action( time() + self::REBUILD_DELAY, self::BUILD_ACTION, array(), 'woocommerce', true );
	}

	/**
	 * Rebuild the index when another plugin is activated or deactivated.
	 *
	 * @internal
	 *
	 * @param string $plugin Plugin basename.
	 */
	public function handle_plugin_toggled( $plugin ): void {
		if ( defined( 'WC_PLUGIN_FILE' ) && plugin_basename( WC_PLUGIN_FILE ) === $plugin ) {
			return;
		}

		$this->schedule_rebuild();
	}

	/**
	 * The WooCommerce block names saved content uses, or array( ALL_BLOCKS ) when that can't be narrowed down,
	 * including while the index is missing or being built.
	 *
	 * @since 11.5.0
	 *
	 * @return string[]
	 */
	public function get_used_block_names(): array {
		$index = $this->get_index();
		if ( null === $index || BlockUsageIndexStatus::COMPLETE !== $index['status'] ) {
			return array( self::ALL_BLOCKS );
		}

		return in_array( self::ALL_BLOCKS, $index['blocks'], true ) ? array( self::ALL_BLOCKS ) : $index['blocks'];
	}

	/**
	 * The WooCommerce block names that site-wide sources use (block widgets, and blocks the safety net saw rendered
	 * from code), or null when the index is not ready or doesn't record them yet.
	 *
	 * @since 11.5.0
	 *
	 * @return string[]|null
	 */
	public function get_global_block_names(): ?array {
		$index = $this->get_index();
		if ( null === $index || BlockUsageIndexStatus::COMPLETE !== $index['status'] || ! is_array( $index['global'] ?? null ) ) {
			return null;
		}

		return $index['global'];
	}

	/**
	 * The WooCommerce block names one published post uses, read from its content and excerpt and from the synced
	 * patterns it includes. Null when that can't be told for sure: the post isn't published, or it (or a synced
	 * pattern in it) references a pattern, since patterns may not be registered yet when this runs.
	 *
	 * @since 11.5.0
	 *
	 * @param int $post_id Post ID.
	 * @param int $depth   How many synced patterns deep this post is.
	 * @return string[]|null
	 */
	public function get_block_names_for_post( int $post_id, int $depth = 0 ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ( 0 === $depth && 'publish' !== $post->post_status ) || $depth > self::MAX_PATTERN_DEPTH ) {
			return null;
		}

		$markup = (string) $post->post_content . (string) $post->post_excerpt;
		if ( 1 === preg_match( '/<!--\s+wp:pattern\s/', $markup ) ) {
			return null;
		}

		$names = $this->get_block_names_in_post( (string) $post->post_content, (string) $post->post_excerpt );
		if ( preg_match_all( '/<!--\s+wp:block\s+\{[^>]*"ref"\s*:\s*(\d+)/', $markup, $matches ) ) {
			foreach ( array_unique( array_map( 'intval', $matches[1] ) ) as $ref ) {
				$ref_names = $this->get_block_names_for_post( $ref, $depth + 1 );
				if ( null === $ref_names ) {
					return null;
				}
				$names = array_merge( $names, $ref_names );
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * The WooCommerce block names in block markup, including blocks inside registered patterns it references and
	 * blocks that the blocks found render themselves. An unregistered WooCommerce pattern yields ALL_BLOCKS.
	 *
	 * @since 11.5.0
	 *
	 * @param string $content Block markup.
	 * @return string[]
	 */
	public static function get_block_names_in_content( string $content ): array {
		return self::find_block_names( $content, 0 );
	}

	/**
	 * Whether register_woocommerce_patterns() already ran in this request.
	 *
	 * @var bool
	 */
	private static $patterns_registered = false;

	/**
	 * Register WooCommerce's own block patterns when this request skipped them. Requests that don't render blocks
	 * (cron, AJAX, some REST routes) skip pattern registration, but the index is built and posts are saved there
	 * too, and content such as the default cart page references WooCommerce patterns. Done once per request.
	 *
	 * @return bool Whether patterns were registered now.
	 */
	private static function register_woocommerce_patterns(): bool {
		if ( self::$patterns_registered || ! did_action( 'init' ) ) {
			return false;
		}
		self::$patterns_registered = true;

		$container = Package::container();
		$container->get( BlockTypesController::class )->register_block_patterns();
		$container->get( BlockPatterns::class )->register_block_patterns();

		return true;
	}

	/**
	 * Add the blocks that the given blocks render themselves.
	 *
	 * @since 11.5.0
	 *
	 * @param string[] $block_names Block names.
	 * @return string[]
	 */
	public static function add_implied_block_names( array $block_names ): array {
		foreach ( $block_names as $block_name ) {
			if ( isset( self::IMPLIED_BLOCKS[ $block_name ] ) ) {
				$block_names = array_merge( $block_names, self::IMPLIED_BLOCKS[ $block_name ] );
			}
		}

		return array_values( array_unique( $block_names ) );
	}

	/**
	 * Record WooCommerce blocks that rendered without the index knowing about them, so later requests register them.
	 *
	 * @since 11.5.0
	 *
	 * @param string[] $block_names Block names, or array( ALL_BLOCKS ).
	 */
	public function record_runtime_use( array $block_names ): void {
		$sources = $this->get_sources();
		$this->set_source( 'runtime', array_merge( (array) ( $sources['runtime'] ?? array() ), $block_names ) );
	}

	/**
	 * Update the index when a post of any type is saved, trashed or restored.
	 *
	 * @internal
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post object.
	 */
	public function handle_post_saved( $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || 'revision' === $post->post_type ) {
			return;
		}

		$names = in_array( $post->post_status, array( 'auto-draft', 'trash' ), true )
			? array()
			: $this->get_block_names_in_post( (string) $post->post_content, (string) $post->post_excerpt );

		$this->set_source( 'post:' . (int) $post_id, $names );
	}

	/**
	 * Remove a deleted post from the index.
	 *
	 * @internal
	 *
	 * @param int $post_id Post ID.
	 */
	public function handle_post_deleted( $post_id ): void {
		$this->set_source( 'post:' . (int) $post_id, array() );
	}

	/**
	 * Update the index when block widgets are saved.
	 *
	 * @internal
	 */
	public function handle_widgets_saved(): void {
		$this->set_source( 'widgets', $this->get_block_names_in_widgets() );
	}

	/**
	 * Build the index from scratch. Runs as an Action Scheduler action.
	 *
	 * One query finds the posts that mention a WooCommerce block, a pattern or a WooCommerce namespace, and their
	 * content is then read in batches.
	 *
	 * @internal
	 */
	public function build(): void {
		global $wpdb;

		// Posts saved from this second on are read again below, once the lock is held.
		$started_at = time();

		$block_like   = '%' . $wpdb->esc_like( 'wp:woocommerce/' ) . '%';
		$pattern_like = '%' . $wpdb->esc_like( 'wp:pattern' ) . '%';
		$wc_like      = '%' . $wpdb->esc_like( '"woocommerce' ) . '%';

		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_type <> 'revision'
				AND post_status NOT IN ( 'auto-draft', 'trash' )
				AND ( post_content LIKE %s OR post_excerpt LIKE %s OR post_content LIKE %s OR post_excerpt LIKE %s OR post_content LIKE %s OR post_excerpt LIKE %s )",
				$block_like,
				$block_like,
				$pattern_like,
				$pattern_like,
				$wc_like,
				$wc_like
			)
		);
		// A failed query returns no rows rather than false, so check for an error before trusting the result. The
		// current index (or the pending one, which a later attempt retries) stays as it is.
		if ( '' !== $wpdb->last_error ) {
			return;
		}

		$sources = array();
		if ( ! $this->read_posts_into_sources( array_map( 'intval', $post_ids ), $sources ) || ! $this->acquire_lock( 10 ) ) {
			return;
		}

		try {
			// Read again the posts saved or deleted while the build ran, since their saves went to the old sources.
			$changed_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_modified_gmt >= %s", gmdate( 'Y-m-d H:i:s', $started_at - 1 ) ) );
			if ( '' !== $wpdb->last_error ) {
				return;
			}
			foreach ( array_map( 'intval', $changed_ids ) as $post_id ) {
				unset( $sources[ 'post:' . $post_id ] );
			}
			if ( ! $this->read_posts_into_sources( array_map( 'intval', $changed_ids ), $sources ) || ! $this->remove_deleted_posts( $sources ) ) {
				return;
			}

			$widget_names = $this->get_block_names_in_widgets();
			if ( ! empty( $widget_names ) ) {
				$sources['widgets'] = $widget_names;
			}

			$this->save_sources( $sources );
			$this->save_index(
				BlockUsageIndexStatus::COMPLETE,
				$sources,
				array(
					'built_at'             => time(),
					'attempts'             => 0,
					'rebuild_requested_at' => 0,
					'rebuild_attempts'     => 0,
				)
			);
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Read the given posts and add the WooCommerce blocks each one uses to the sources.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @param array $sources  Sources to add to.
	 * @return bool False when a query failed.
	 */
	private function read_posts_into_sources( array $post_ids, array &$sources ): bool {
		global $wpdb;

		foreach ( array_chunk( $post_ids, self::BUILD_BATCH_SIZE ) as $batch ) {
			$placeholders = implode( ',', array_fill( 0, count( $batch ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The %d placeholders are built above.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_status, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID IN ( $placeholders )", $batch ) );
			if ( '' !== $wpdb->last_error ) {
				return false;
			}
			foreach ( $rows as $row ) {
				if ( 'revision' === $row->post_type || in_array( $row->post_status, array( 'auto-draft', 'trash' ), true ) ) {
					continue;
				}
				$names = $this->get_block_names_in_post( (string) $row->post_content, (string) $row->post_excerpt );
				if ( ! empty( $names ) ) {
					$sources[ 'post:' . (int) $row->ID ] = $names;
				}
			}
		}

		return true;
	}

	/**
	 * Drop the sources of posts that no longer exist.
	 *
	 * @param array $sources Sources.
	 * @return bool False when the query failed.
	 */
	private function remove_deleted_posts( array &$sources ): bool {
		global $wpdb;

		$post_ids = array();
		foreach ( array_keys( $sources ) as $key ) {
			if ( 0 === strpos( (string) $key, 'post:' ) ) {
				$post_ids[] = (int) substr( (string) $key, 5 );
			}
		}

		foreach ( array_chunk( $post_ids, self::BUILD_BATCH_SIZE ) as $batch ) {
			$placeholders = implode( ',', array_fill( 0, count( $batch ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The %d placeholders are built above.
			$existing = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ( $placeholders )", $batch ) );
			if ( '' !== $wpdb->last_error ) {
				return false;
			}
			foreach ( array_diff( $batch, array_map( 'intval', $existing ) ) as $post_id ) {
				unset( $sources[ 'post:' . $post_id ] );
			}
		}

		return true;
	}

	/**
	 * Take the lock that guards the sources, waiting up to the given number of seconds for another request to finish.
	 * A lock older than LOCK_TIMEOUT is taken over.
	 *
	 * @param int $wait_seconds How long to wait.
	 * @return bool Whether the lock was taken.
	 */
	private function acquire_lock( int $wait_seconds = 0 ): bool {
		global $wpdb;

		$give_up_at = microtime( true ) + $wait_seconds;
		do {
			$now = (string) time();
			// An INSERT on the unique option name is atomic, unlike add_option(), which updates an existing row.
			if ( 1 === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", self::LOCK_OPTION_NAME, $now ) ) ) {
				return true;
			}

			$locked_at = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION_NAME ) );
			if ( null !== $locked_at && (int) $locked_at < time() - self::LOCK_TIMEOUT
				&& 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::LOCK_OPTION_NAME, $locked_at ) )
			) {
				return true;
			}

			if ( microtime( true ) >= $give_up_at ) {
				return false;
			}
			usleep( 100000 );
		} while ( true );
	}

	/**
	 * Release the lock that guards the sources.
	 */
	private function release_lock(): void {
		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK_OPTION_NAME ) );
	}

	/**
	 * Schedule a full build, unless one is already scheduled or earlier attempts kept failing.
	 *
	 * @since 11.5.0
	 */
	public function schedule_build(): void {
		$index    = $this->get_index();
		$attempts = null === $index ? 0 : (int) ( $index['attempts'] ?? 0 );
		if ( $attempts >= self::MAX_BUILD_ATTEMPTS || ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( self::BUILD_ACTION, array(), 'woocommerce' ) ) {
			return;
		}

		$this->save_index(
			BlockUsageIndexStatus::PENDING,
			array(),
			array(
				'attempts'         => $attempts + 1,
				'built_at'         => 0,
				'rebuild_attempts' => 0,
			)
		);
		as_schedule_single_action( time(), self::BUILD_ACTION, array(), 'woocommerce', true );
	}

	/**
	 * The WooCommerce block names in block markup, following pattern references up to MAX_PATTERN_DEPTH.
	 *
	 * Serialized block attributes never contain a raw '>', so [^>]* stays inside one block comment.
	 *
	 * @param string $content Block markup.
	 * @param int    $depth   How many pattern references deep this content is.
	 * @return string[]
	 */
	private static function find_block_names( string $content, int $depth ): array {
		if ( false === strpos( $content, '<!--' ) ) {
			return array();
		}

		$names = array();
		if ( preg_match_all( '/<!--\s+wp:(woocommerce\/[a-z0-9][a-z0-9-]*)[\s\/]/', $content, $matches ) ) {
			$names = $matches[1];
		}
		if ( 1 === preg_match( '/<!--\s+wp:query\s+\{[^>]*"namespace"\s*:\s*"woocommerce/', $content ) ) {
			$names[] = self::PRODUCT_QUERY_BLOCK;
		}

		if ( preg_match_all( '/<!--\s+wp:pattern\s+(\{[^>]*\})\s*\/?-->/', $content, $matches ) ) {
			foreach ( $matches[1] as $attributes ) {
				$attributes = json_decode( $attributes, true );
				$slug       = is_array( $attributes ) && is_string( $attributes['slug'] ?? null ) ? $attributes['slug'] : '';
				$pattern    = '' !== $slug && $depth < self::MAX_PATTERN_DEPTH && class_exists( \WP_Block_Patterns_Registry::class )
					? \WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )
					: null;
				if ( null === $pattern && 0 === strpos( $slug, 'woocommerce' ) && $depth < self::MAX_PATTERN_DEPTH && self::register_woocommerce_patterns() ) {
					$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( $slug );
				}

				if ( is_array( $pattern ) && isset( $pattern['content'] ) && is_string( $pattern['content'] ) ) {
					$names = array_merge( $names, self::find_block_names( $pattern['content'], $depth + 1 ) );
				} elseif ( 0 === strpos( $slug, 'woocommerce' ) ) {
					// A WooCommerce pattern that isn't registered in this request: its blocks can't be listed.
					return array( self::ALL_BLOCKS );
				}
			}
		}

		if ( in_array( self::ALL_BLOCKS, $names, true ) ) {
			return array( self::ALL_BLOCKS );
		}

		return self::add_implied_block_names( array_values( array_unique( $names ) ) );
	}

	/**
	 * The WooCommerce block names in a post's content and excerpt (the product short description).
	 *
	 * @param string $content Post content.
	 * @param string $excerpt Post excerpt.
	 * @return string[]
	 */
	private function get_block_names_in_post( string $content, string $excerpt ): array {
		return array_values( array_unique( array_merge( self::get_block_names_in_content( $content ), self::get_block_names_in_content( $excerpt ) ) ) );
	}

	/**
	 * The WooCommerce block names in block widgets.
	 *
	 * @return string[]
	 */
	private function get_block_names_in_widgets(): array {
		$widgets = get_option( 'widget_block', array() );
		if ( ! is_array( $widgets ) ) {
			return array();
		}

		$names = array();
		foreach ( $widgets as $widget ) {
			if ( is_array( $widget ) && isset( $widget['content'] ) && is_string( $widget['content'] ) ) {
				$names = array_merge( $names, self::get_block_names_in_content( $widget['content'] ) );
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Set the block names of one source, writing only on change. A missing or pending index is left to the full build.
	 *
	 * @param string   $key   Source key.
	 * @param string[] $names Block names the source uses; empty to remove it.
	 */
	private function set_source( string $key, array $names ): void {
		$index = $this->get_index();
		if ( null === $index || BlockUsageIndexStatus::COMPLETE !== $index['status'] ) {
			return;
		}

		$names = self::normalize_names( $names );
		if ( (array) ( $this->get_sources()[ $key ] ?? array() ) === $names ) {
			return;
		}

		// Another request is updating the sources: rebuild a little later instead, so neither change is lost.
		if ( ! $this->acquire_lock( 2 ) ) {
			$this->schedule_rebuild();
			return;
		}

		try {
			// Read the sources from the database, not a cache another request may have made stale.
			wp_cache_delete( self::SOURCES_OPTION_NAME, 'options' );
			$sources = $this->get_sources();
			if ( empty( $names ) ) {
				unset( $sources[ $key ] );
			} else {
				$sources[ $key ] = $names;
			}

			$this->save_sources( $sources );
			$this->save_index( BlockUsageIndexStatus::COMPLETE, $sources, array() );
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Read the index, or null when it is missing, from an older format or from another WooCommerce version.
	 *
	 * @return array{status: string, blocks: string[], attempts?: int}|null
	 */
	private function get_index(): ?array {
		$index = get_option( self::OPTION_NAME );
		if (
			! is_array( $index )
			|| self::VERSION !== ( $index['version'] ?? null )
			|| Constants::get_constant( 'WC_VERSION' ) !== ( $index['wc_version'] ?? null )
			|| ! isset( $index['status'] )
			|| ! is_array( $index['blocks'] ?? null )
		) {
			return null;
		}

		return $index;
	}

	/**
	 * Read the block names each source uses.
	 *
	 * @return array<string, string[]>
	 */
	private function get_sources(): array {
		$sources = get_option( self::SOURCES_OPTION_NAME, array() );

		return is_array( $sources ) ? $sources : array();
	}

	/**
	 * Write the block names each source uses. Not autoloaded: it is only read when content is saved.
	 *
	 * @param array<string, string[]> $sources Block names per source, for sources that use WooCommerce blocks.
	 */
	private function save_sources( array $sources ): void {
		update_option( self::SOURCES_OPTION_NAME, array_map( array( self::class, 'normalize_names' ), $sources ), false );
	}

	/**
	 * Write the index, with the union of the block names the sources use. Autoloaded: it is read on every front-end
	 * request. Written only when it changes.
	 *
	 * @param string                  $status  Index status.
	 * @param array<string, string[]> $sources Block names per source.
	 * @param array<string, int>      $times   Counters and times to change (attempts, built_at, rebuild_requested_at,
	 *                                         rebuild_attempts); the others keep their current values.
	 */
	private function save_index( string $status, array $sources, array $times ): void {
		$blocks = array();
		$global = array();
		foreach ( $sources as $key => $names ) {
			foreach ( (array) $names as $name ) {
				$blocks[ $name ] = true;
				if ( 0 !== strpos( (string) $key, 'post:' ) ) {
					$global[ $name ] = true;
				}
			}
		}

		$current = $this->get_index() ?? array();
		$counter = static fn( string $field ): int => (int) ( $times[ $field ] ?? $current[ $field ] ?? 0 );
		$this->write_index(
			array(
				'version'              => self::VERSION,
				'wc_version'           => Constants::get_constant( 'WC_VERSION' ),
				'status'               => $status,
				'blocks'               => self::normalize_names( array_keys( $blocks ) ),
				'global'               => self::normalize_names( array_keys( $global ) ),
				'attempts'             => $counter( 'attempts' ),
				'built_at'             => $counter( 'built_at' ),
				'rebuild_requested_at' => $counter( 'rebuild_requested_at' ),
				'rebuild_attempts'     => $counter( 'rebuild_attempts' ),
			)
		);
	}

	/**
	 * Write the index option.
	 *
	 * @param array $index The index.
	 */
	private function write_index( array $index ): void {
		update_option( self::OPTION_NAME, $index, true );
	}

	/**
	 * Sort and de-duplicate block names.
	 *
	 * @param string[] $names Block names.
	 * @return string[]
	 */
	private static function normalize_names( array $names ): array {
		$names = array_values( array_unique( array_filter( $names, 'is_string' ) ) );
		sort( $names );

		return $names;
	}
}
