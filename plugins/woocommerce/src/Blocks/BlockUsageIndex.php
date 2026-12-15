<?php
/**
 * BlockUsageIndex class.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Blocks;

use Automattic\Jetpack\Constants;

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
	 * Index status once a full build has finished.
	 */
	const STATUS_COMPLETE = 'complete';

	/**
	 * Index status while a full build is scheduled but has not finished.
	 */
	const STATUS_PENDING = 'pending';

	/**
	 * How many times a build is scheduled before giving up, for example when it keeps running out of memory.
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
	public function init(): void {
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
		if ( null === $index || self::STATUS_COMPLETE !== $index['status'] ) {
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

		if ( null === $this->get_index() || ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( self::BUILD_ACTION, array(), 'woocommerce' ) ) {
			return;
		}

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
		if ( null === $index || self::STATUS_COMPLETE !== $index['status'] ) {
			return array( self::ALL_BLOCKS );
		}

		return in_array( self::ALL_BLOCKS, $index['blocks'], true ) ? array( self::ALL_BLOCKS ) : $index['blocks'];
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

		$sources = array();
		foreach ( array_chunk( array_map( 'intval', $post_ids ), self::BUILD_BATCH_SIZE ) as $batch ) {
			$placeholders = implode( ',', array_fill( 0, count( $batch ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The %d placeholders are built above.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID IN ( $placeholders )", $batch ) );
			foreach ( $rows as $row ) {
				$names = $this->get_block_names_in_post( (string) $row->post_content, (string) $row->post_excerpt );
				if ( ! empty( $names ) ) {
					$sources[ 'post:' . (int) $row->ID ] = $names;
				}
			}
		}

		$widget_names = $this->get_block_names_in_widgets();
		if ( ! empty( $widget_names ) ) {
			$sources['widgets'] = $widget_names;
		}

		$this->save_sources( $sources );
		$this->save_index( self::STATUS_COMPLETE, $sources, array( 'built_at' => time() ) );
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

		$this->save_index( self::STATUS_PENDING, array(), array( 'attempts' => $attempts + 1 ) );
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
		if ( null === $index || self::STATUS_COMPLETE !== $index['status'] ) {
			return;
		}

		$names   = self::normalize_names( $names );
		$sources = $this->get_sources();
		if ( (array) ( $sources[ $key ] ?? array() ) === $names ) {
			return;
		}

		if ( empty( $names ) ) {
			unset( $sources[ $key ] );
		} else {
			$sources[ $key ] = $names;
		}

		$this->save_sources( $sources );
		$this->save_index(
			self::STATUS_COMPLETE,
			$sources,
			array(
				'built_at'             => (int) ( $index['built_at'] ?? 0 ),
				'rebuild_requested_at' => (int) ( $index['rebuild_requested_at'] ?? 0 ),
			)
		);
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
	 * @param array<string, int>      $times   Build attempts while pending, when the index was built, and when a
	 *                                         background rebuild was last asked for.
	 */
	private function save_index( string $status, array $sources, array $times ): void {
		$blocks = array();
		foreach ( $sources as $names ) {
			$blocks = array_merge( $blocks, (array) $names );
		}

		$this->write_index(
			array(
				'version'              => self::VERSION,
				'wc_version'           => Constants::get_constant( 'WC_VERSION' ),
				'status'               => $status,
				'blocks'               => self::normalize_names( $blocks ),
				'attempts'             => (int) ( $times['attempts'] ?? 0 ),
				'built_at'             => (int) ( $times['built_at'] ?? 0 ),
				'rebuild_requested_at' => (int) ( $times['rebuild_requested_at'] ?? 0 ),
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
