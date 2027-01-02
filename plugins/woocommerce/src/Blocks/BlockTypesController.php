<?php
declare(strict_types=1);

namespace Automattic\WooCommerce\Blocks;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry;
use Automattic\WooCommerce\Blocks\Assets\Api as AssetApi;
use Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry;
use Automattic\WooCommerce\Blocks\BlockTypes\Cart;
use Automattic\WooCommerce\Blocks\BlockTypes\Checkout;
use Automattic\WooCommerce\Blocks\BlockTypes\MiniCartContents;
use Automattic\WooCommerce\Internal\Blocks\BlockUsageIndex;
use Automattic\WooCommerce\Internal\Features\BlockEditorUnifiedAssets;
use Automattic\WooCommerce\Internal\ShopperLists\ShopperListsController;

/**
 * BlockTypesController class.
 *
 * @since 5.0.0
 * @internal
 */
final class BlockTypesController {

	/**
	 * Priority of the add_data_attributes render_block filter.
	 */
	private const DATA_ATTRIBUTES_PRIORITY = 10;

	/**
	 * Priority of the callback that ends the data attributes suspension. The lowest possible priority puts it ahead
	 * of other callbacks on the render end action, so one of those throwing cannot leave the filter suspended for
	 * the rest of the request.
	 */
	private const RESTORE_DATA_ATTRIBUTES_PRIORITY = PHP_INT_MIN;

	/**
	 * Option that maps block names to block type classes, per block type list (see get_block_class_map_key()). Each
	 * map also records which blocks are hooked to which anchors (blockHooks) and which block type class registers the
	 * style and script handles other blocks use, so a narrowed-down registration can include them.
	 */
	const BLOCK_CLASS_MAP_OPTION = 'woocommerce_block_type_classes';

	/**
	 * How many block class maps (one per block type list) are kept.
	 */
	const MAX_BLOCK_CLASS_MAPS = 3;

	/**
	 * Instance of the asset API.
	 *
	 * @var AssetApi
	 */
	protected $asset_api;

	/**
	 * Instance of the asset data registry.
	 *
	 * @var AssetDataRegistry
	 */
	protected $asset_data_registry;

	/**
	 * Controller for lazy-loaded blocks.
	 *
	 * @var BlockTypesLazyController
	 */
	private $lazy_blocks_controller;

	/**
	 * Holds the registered blocks that have WooCommerce blocks as their parents.
	 *
	 * @var array List of registered blocks.
	 */
	private $registered_blocks_with_woocommerce_parents;

	/**
	 * Whether register_blocks() has run in this request.
	 *
	 * Static because it mirrors the WordPress block-type registry, which is a process-global singleton: once
	 * any controller has registered the blocks they are registered for the whole request, regardless of which
	 * container instance owns the controller. Only tracks the AbstractBlock-based block types registered by
	 * register_blocks(); blocks registered through other paths are not reflected here.
	 *
	 * @var bool
	 */
	private static $register_blocks_has_run = false;

	/**
	 * Block type classes registered in this request by a narrowed-down registration, until every block is registered.
	 *
	 * @var string[]
	 */
	private static $registered_block_classes = array();

	/**
	 * Whether the block metadata collection has been registered in this request.
	 *
	 * @var bool
	 */
	private static $block_metadata_registered = false;

	/**
	 * The block class map for this request's block type list, read from BLOCK_CLASS_MAP_OPTION: 'classes' (block name
	 * => class), 'hooked' (anchor block name, or '*' for anchors outside WooCommerce => hooked block names) and
	 * 'assets' (style or script handle => class that registers it). Empty when unknown.
	 *
	 * @var array{classes?: array<string,string>, hooked?: array<string,string[]>, assets?: array<string,string>}|null
	 */
	private static $block_class_map = null;

	/**
	 * Whether the next full registration should record the block class map.
	 *
	 * @var bool
	 */
	private static $record_block_class_map = false;

	/**
	 * Constructor.
	 *
	 * @param AssetApi          $asset_api           Instance of the asset API.
	 * @param AssetDataRegistry $asset_data_registry Instance of the asset data registry.
	 */
	public function __construct( AssetApi $asset_api, AssetDataRegistry $asset_data_registry ) {
		$this->asset_api           = $asset_api;
		$this->asset_data_registry = $asset_data_registry;
		// The lazy controller is not extensible as we are in rolling migration phase, hence no constructor injection.
		$this->lazy_blocks_controller = new BlockTypesLazyController( $asset_api, $asset_data_registry );

		$this->init();
	}

	/**
	 * Initialize class features.
	 */
	protected function init() { // phpcs:ignore WooCommerce.Functions.InternalInjectionMethod.MissingPublic
		add_action( 'init', array( $this, 'register_blocks_on_init' ) );
		add_action( 'wp_loaded', array( $this, 'register_block_patterns' ) );
		add_filter( 'block_categories_all', array( $this, 'register_block_categories' ), 10, 2 );
		add_filter( 'render_block', array( $this, 'add_data_attributes' ), self::DATA_ATTRIBUTES_PRIORITY, 2 );
		add_action( 'woocommerce_login_form_end', array( $this, 'redirect_to_field' ) );
		add_action( 'woocommerce_register_form_end', array( $this, 'redirect_to_field' ) );
		add_filter( 'widget_types_to_hide_from_legacy_widget_block', array( $this, 'hide_legacy_widgets_with_block_equivalent' ) );
		add_filter( 'register_block_type_args', array( $this, 'enqueue_block_style_for_classic_themes' ), 10, 2 );
		add_filter( 'block_core_breadcrumbs_post_type_settings', array( $this, 'set_product_breadcrumbs_preferred_taxonomy' ), 10, 3 );
		add_filter( 'block_core_breadcrumbs_items', array( $this, 'apply_woocommerce_breadcrumb_filters' ), 10, 1 );

		// Hooks relevant to '\register_block_type_from_metadata' (blocks registration workflows).
		add_filter( 'block_type_metadata', array( $this, 'handle_block_type_metadata' ) );
		if ( is_admin() ) {
			add_filter( 'block_type_metadata_settings', array( $this, 'use_single_block_editor_style' ), 10, 2 );
		}
	}

	/**
	 * Get registered blocks that have WooCommerce blocks as their parents. Adds the value to the
	 * `registered_blocks_with_woocommerce_parents` cache if `init` has been fired.
	 *
	 * @return array Registered blocks with WooCommerce blocks as parents.
	 */
	public function get_registered_blocks_with_woocommerce_parent() {
		// If init has run and the cache is already set, return it.
		if ( did_action( 'init' ) && null !== $this->registered_blocks_with_woocommerce_parents ) {
			return $this->registered_blocks_with_woocommerce_parents;
		}

		$registered_blocks = \WP_Block_Type_Registry::get_instance()->get_all_registered();

		if ( ! is_array( $registered_blocks ) ) {
			return array();
		}

		$this->registered_blocks_with_woocommerce_parents = array_filter(
			$registered_blocks,
			function ( $block ) {
				if ( empty( $block->parent ) ) {
					return false;
				}
				if ( ! is_array( $block->parent ) ) {
					$block->parent = array( $block->parent );
				}
				$woocommerce_blocks = array_filter(
					$block->parent,
					function ( $parent_block_name ) {
						return 'woocommerce' === strtok( $parent_block_name, '/' );
					}
				);
				return ! empty( $woocommerce_blocks );
			}
		);
		return $this->registered_blocks_with_woocommerce_parents;
	}

	/**
	 * Register blocks on init, or only the ones saved content uses.
	 *
	 * On classic themes, saved content (tracked by BlockUsageIndex) is where WooCommerce blocks come from, so only
	 * those block types are registered. The hooks added here register any other WooCommerce block just before it
	 * renders, for example from content written straight to the database or code that calls do_blocks().
	 *
	 * @internal
	 */
	public function register_blocks_on_init(): void {
		if ( self::$register_blocks_has_run ) {
			return;
		}

		$used_block_names = array( BlockUsageIndex::ALL_BLOCKS );
		if ( $this->should_defer_registration() ) {
			$used_block_names = $this->get_block_names_for_request() ?? Package::container()->get( BlockUsageIndex::class )->get_used_block_names();
		}

		if ( in_array( BlockUsageIndex::ALL_BLOCKS, $used_block_names, true ) ) {
			$this->register_blocks();
			return;
		}

		// Priority 7 runs before block hooks are applied to post content (8) and before do_blocks (9), so blocks hooked to
		// the ones found are inserted and every nested block finds its type registered.
		add_filter( 'the_content', array( $this, 'register_blocks_for_content' ), 7 );
		add_filter( 'widget_block_content', array( $this, 'register_blocks_for_content' ), 7 );
		// Catches every other do_blocks() and render_block() call before the WP_Block is built, and early enough for
		// the pre_render_block callbacks of the blocks it registers to run for that same block.
		add_filter( 'pre_render_block', array( $this, 'register_blocks_for_rendered_block' ), 1, 2 );

		if ( ! empty( $used_block_names ) ) {
			$this->register_blocks_by_name( $used_block_names );
		}
	}

	/**
	 * The WooCommerce block names this request needs, when it is for one post, page or product that can be told
	 * from the URL already at init: that post's blocks plus site-wide ones (widgets, blocks rendered from code).
	 * Null for anything else (archives, the shop and blog pages, search, previews, query strings, unknown URLs), which
	 * then uses every block name saved content uses.
	 *
	 * @return string[]|null
	 */
	private function get_block_names_for_request(): ?array {
		/**
		 * Filters whether WooCommerce narrows block type registration down to the blocks of the post being viewed.
		 *
		 * When false, every block type that saved content anywhere on the site uses is registered instead.
		 *
		 * @since 11.5.0
		 *
		 * @param bool $per_page Whether registration is narrowed down per post.
		 */
		if ( ! apply_filters( 'woocommerce_block_registration_per_page', true ) ) {
			return null;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Only read to decide which block types to register.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? (string) wp_unslash( $_SERVER['HTTP_HOST'] ) : '';
		$query  = array_diff( array_keys( $_GET ), array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid', 'msclkid' ) );
		// phpcs:enable
		if ( 'GET' !== $method || '' === $uri || '' === $host || ! empty( $query ) ) {
			return null;
		}

		$path      = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home_path = trailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		if ( trailingslashit( $path ) === $home_path ) {
			$post_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		} else {
			$post_id = url_to_postid( set_url_scheme( 'http://' . $host . $path ) );
		}

		if ( $post_id <= 0 || (int) get_option( 'page_for_posts' ) === $post_id || ( function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) === $post_id ) ) {
			return null;
		}

		$index        = Package::container()->get( BlockUsageIndex::class );
		$post_names   = $index->get_block_names_for_post( $post_id );
		$global_names = $index->get_global_block_names();
		if ( null === $post_names || null === $global_names ) {
			return null;
		}

		return array_values( array_unique( array_merge( $post_names, $global_names ) ) );
	}

	/**
	 * Register the WooCommerce block types in content before it runs through do_blocks().
	 *
	 * @internal
	 *
	 * @param mixed $content The content being filtered.
	 * @return mixed The unchanged content.
	 */
	public function register_blocks_for_content( $content ) {
		if ( is_string( $content ) ) {
			$this->register_missing_blocks( BlockUsageIndex::get_block_names_in_content( $content ) );
		}

		return $content;
	}

	/**
	 * Register the WooCommerce block types in a block tree before it is rendered.
	 *
	 * @internal
	 *
	 * @param mixed $pre_render   The pre-rendered content, passed through unchanged.
	 * @param mixed $parsed_block The parsed block about to be rendered.
	 * @return mixed The unchanged pre-rendered content.
	 */
	public function register_blocks_for_rendered_block( $pre_render, $parsed_block = null ) {
		if ( is_array( $parsed_block ) ) {
			$this->register_missing_blocks( $this->get_block_names_in_tree( $parsed_block ) );
		}

		return $pre_render;
	}

	/**
	 * The WooCommerce block names in a parsed block and its inner blocks.
	 *
	 * @param array $parsed_block Parsed block.
	 * @return string[]
	 */
	private function get_block_names_in_tree( array $parsed_block ): array {
		$names = array();
		$name  = $parsed_block['blockName'] ?? null;
		if ( is_string( $name ) && 0 === strpos( $name, 'woocommerce/' ) ) {
			$names[] = $name;
		} elseif ( 'core/query' === $name && 0 === strpos( (string) ( $parsed_block['attrs']['namespace'] ?? '' ), 'woocommerce' ) ) {
			$names[] = BlockUsageIndex::PRODUCT_QUERY_BLOCK;
		}

		foreach ( $parsed_block['innerBlocks'] ?? array() as $inner_block ) {
			if ( is_array( $inner_block ) ) {
				$names = array_merge( $names, $this->get_block_names_in_tree( $inner_block ) );
			}
		}

		return BlockUsageIndex::add_implied_block_names( $names );
	}

	/**
	 * Register whichever of the given WooCommerce blocks are not registered yet, and remember that they render here.
	 *
	 * @param string[] $block_names Block names, or array( BlockUsageIndex::ALL_BLOCKS ).
	 */
	private function register_missing_blocks( array $block_names ): void {
		if ( self::$register_blocks_has_run || empty( $block_names ) ) {
			return;
		}

		$registry = \WP_Block_Type_Registry::get_instance();
		$missing  = array_values(
			array_unique(
				array_filter(
					$block_names,
					static fn( $name ) => BlockUsageIndex::ALL_BLOCKS === $name || ! $registry->is_registered( $name )
				)
			)
		);
		if ( empty( $missing ) ) {
			return;
		}

		if ( in_array( BlockUsageIndex::ALL_BLOCKS, $missing, true ) ) {
			$this->register_blocks();
		} else {
			$this->register_blocks_by_name( $missing );
		}
		Package::container()->get( BlockUsageIndex::class )->record_runtime_use( $missing );

		if ( self::$register_blocks_has_run ) {
			remove_filter( 'the_content', array( $this, 'register_blocks_for_content' ), 7 );
			remove_filter( 'widget_block_content', array( $this, 'register_blocks_for_content' ), 7 );
			remove_filter( 'pre_render_block', array( $this, 'register_blocks_for_rendered_block' ), 1 );
		}
	}

	/**
	 * Register the block types with the given names, or all of them when a name can't be matched to a class: the
	 * block class map is not recorded yet, or the name belongs to a removed block or to another plugin.
	 *
	 * @param string[] $block_names Full block names.
	 */
	private function register_blocks_by_name( array $block_names ): void {
		$map = $this->get_block_class_map();
		if ( null === $map ) {
			$this->register_blocks();
			return;
		}

		// Blocks hooked to the ones in use (blockHooks) must be registered before content is processed, or WordPress
		// never inserts them. Blocks hooked to anchors outside WooCommerce are always included.
		$hooked = $map['hooked'];
		foreach ( array_merge( array( '*' ), $block_names ) as $anchor ) {
			$block_names = array_merge( $block_names, $hooked[ $anchor ] ?? array() );
		}
		$block_names = array_values( array_unique( $block_names ) );

		$classes = array();
		foreach ( $block_names as $block_name ) {
			if ( ! isset( $map['classes'][ $block_name ] ) ) {
				$this->register_blocks();
				return;
			}
			$classes[] = __NAMESPACE__ . '\\BlockTypes\\' . $map['classes'][ $block_name ];
		}

		$this->register_block_classes( $classes );
		$this->register_asset_owners( $map['assets'] );

		// If the map sent a name to the wrong class, register everything and drop the map so the next request
		// records a new one.
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( $block_names as $block_name ) {
			if ( ! $registry->is_registered( $block_name ) ) {
				$this->forget_block_class_map();
				$this->register_blocks();
				return;
			}
		}
	}

	/**
	 * Register the block type classes that own style or script handles the registered WooCommerce blocks use but
	 * that are not registered yet, such as the All Products block's stylesheet that the product grid blocks use.
	 *
	 * @param array<string,string> $asset_owners Handle => block type class (relative to the BlockTypes namespace).
	 */
	private function register_asset_owners( array $asset_owners ): void {
		if ( empty( $asset_owners ) || self::$register_blocks_has_run ) {
			return;
		}

		$prefix   = __NAMESPACE__ . '\\BlockTypes\\';
		$registry = \WP_Block_Type_Registry::get_instance();
		$checked  = array();
		do {
			$owners = array();
			foreach ( $registry->get_all_registered() as $block_name => $block_type ) {
				if ( 0 !== strpos( $block_name, 'woocommerce/' ) || isset( $checked[ $block_name ] ) ) {
					continue;
				}
				$checked[ $block_name ] = true;
				$owners                 = array_merge(
					$owners,
					$this->get_missing_asset_owners( wp_styles(), array_merge( (array) $block_type->style_handles, (array) $block_type->view_style_handles ), $asset_owners ),
					$this->get_missing_asset_owners( wp_scripts(), array_merge( (array) $block_type->script_handles, (array) $block_type->view_script_handles ), $asset_owners )
				);
			}

			$owners = array_values( array_diff( array_unique( array_map( static fn( $owner ) => $prefix . $owner, $owners ) ), self::$registered_block_classes ) );
			if ( ! empty( $owners ) ) {
				$this->register_block_classes( $owners );
			}
		} while ( ! empty( $owners ) );
	}

	/**
	 * The block type classes that register the given handles, or the handles they depend on, when not registered.
	 *
	 * @param \WP_Dependencies     $dependencies Script or style dependencies.
	 * @param string[]             $handles      Handles a block uses.
	 * @param array<string,string> $asset_owners Handle => block type class.
	 * @return string[]
	 */
	private function get_missing_asset_owners( \WP_Dependencies $dependencies, array $handles, array $asset_owners ): array {
		$owners = array();
		$seen   = array();
		while ( ! empty( $handles ) ) {
			$handle = array_pop( $handles );
			if ( ! is_string( $handle ) || isset( $seen[ $handle ] ) ) {
				continue;
			}
			$seen[ $handle ] = true;
			if ( isset( $dependencies->registered[ $handle ] ) ) {
				$handles = array_merge( $handles, (array) $dependencies->registered[ $handle ]->deps );
			} elseif ( isset( $asset_owners[ $handle ] ) ) {
				$owners[] = $asset_owners[ $handle ];
			}
		}

		return $owners;
	}

	/**
	 * Drop the block class map for the current block type list.
	 */
	private function forget_block_class_map(): void {
		self::$block_class_map = array();
		$stored                = get_option( self::BLOCK_CLASS_MAP_OPTION );
		if ( is_array( $stored ) && isset( $stored[ $this->get_block_class_map_key() ] ) ) {
			unset( $stored[ $this->get_block_class_map_key() ] );
			update_option( self::BLOCK_CLASS_MAP_OPTION, $stored, false );
		}
	}

	/**
	 * Identifies the block type list the class map was recorded for: the WooCommerce version and the block types
	 * this request registers, which features and the woocommerce_get_block_types filter can change.
	 *
	 * @return string
	 */
	private function get_block_class_map_key(): string {
		return Constants::get_constant( 'WC_VERSION' ) . ':' . md5( implode( ',', $this->get_block_types() ) );
	}

	/**
	 * The block class map recorded for the current block type list (see $block_class_map). When it is missing or out
	 * of date, the next full registration records it.
	 *
	 * @return array{classes: array<string,string>, hooked: array<string,string[]>, assets: array<string,string>}|null
	 */
	private function get_block_class_map(): ?array {
		if ( null === self::$block_class_map ) {
			$stored                = get_option( self::BLOCK_CLASS_MAP_OPTION );
			$map                   = is_array( $stored ) ? ( $stored[ $this->get_block_class_map_key() ] ?? null ) : null;
			self::$block_class_map = is_array( $map ) && is_array( $map['classes'] ?? null ) && ! empty( $map['classes'] )
				? array(
					'classes' => $map['classes'],
					'hooked'  => is_array( $map['hooked'] ?? null ) ? $map['hooked'] : array(),
					'assets'  => is_array( $map['assets'] ?? null ) ? $map['assets'] : array(),
				)
				: array();
		}

		if ( empty( self::$block_class_map ) ) {
			self::$record_block_class_map = empty( self::$registered_block_classes );
			return null;
		}

		return self::$block_class_map;
	}

	/**
	 * Whether registration can be narrowed down to the blocks saved content uses: classic-theme front-end requests
	 * with a built index only, since block themes render template files that are not saved content.
	 *
	 * @return bool
	 */
	private function should_defer_registration(): bool {
		$defer = ! is_admin()
			&& ! wp_doing_ajax()
			&& ! wp_doing_cron()
			&& ! ( defined( 'WP_CLI' ) && WP_CLI )
			&& ! WC()->is_rest_api_request()
			&& ! wp_is_block_theme()
			&& ! current_theme_supports( 'block-template-parts' )
			&& Package::container()->get( BlockUsageIndex::class )->is_ready();

		/**
		 * Filters whether WooCommerce registers only the block types that saved content uses.
		 *
		 * By default this is true on front-end requests of classic themes once the block usage index is built; other
		 * WooCommerce block types are registered just before one renders. Return false if an extension checks the
		 * block type registry for WooCommerce blocks that are not in saved content, or unregisters WooCommerce block
		 * types on the front end.
		 *
		 * @since 11.5.0
		 *
		 * @param bool $defer Whether registration is narrowed down.
		 */
		return (bool) apply_filters( 'woocommerce_defer_block_registration', $defer );
	}

	/**
	 * Register blocks, hooking up assets and render functions as needed.
	 *
	 * @return void
	 */
	public function register_blocks() {
		if ( self::$register_blocks_has_run ) {
			return;
		}

		// Set before registering rather than after, so a registration failure is not retried on a later call.
		self::$register_blocks_has_run = true;
		$this->register_block_classes( null );
		self::$registered_block_classes = array();
	}

	/**
	 * Register the given block type classes, or all of them, skipping any this request already registered.
	 *
	 * @param string[]|null $only_classes Block class FQNs, or null for every block type.
	 */
	private function register_block_classes( ?array $only_classes ): void {
		if ( ! self::$block_metadata_registered ) {
			self::$block_metadata_registered = true;
			$this->register_block_metadata();
		}

		$block_classes = array_map( static fn( $type ) => __NAMESPACE__ . '\\BlockTypes\\' . $type, $this->get_block_types() );
		if ( null !== $only_classes ) {
			$block_classes = array_intersect( $block_classes, $only_classes );
		}
		$block_classes = array_values( array_diff( $block_classes, self::$registered_block_classes ) );
		if ( null !== $only_classes ) {
			self::$registered_block_classes = array_merge( self::$registered_block_classes, $block_classes );
		}

		$record_class_map = null === $only_classes && self::$record_block_class_map;
		$registry         = \WP_Block_Type_Registry::get_instance();
		$class_map        = array();
		$asset_owners     = array();
		$block_hooks      = array();
		$capture_hooks    = static function ( $metadata ) use ( &$block_hooks ) {
			// Read before filters such as SavedForLater's drop the hooks while a feature is off, so the map stays right
			// when the feature is switched on.
			if ( is_array( $metadata ) && is_string( $metadata['name'] ?? null ) && is_array( $metadata['blockHooks'] ?? null ) ) {
				$block_hooks[ $metadata['name'] ] = $metadata['blockHooks'];
			}
			return $metadata;
		};
		if ( $record_class_map ) {
			add_filter( 'block_type_metadata', $capture_hooks, PHP_INT_MAX );
		}

		// Blocks registered after the cache was built may have WooCommerce parents.
		$this->registered_blocks_with_woocommerce_parents = null;

		if ( $record_class_map ) {
			$styles_before  = array_keys( wp_styles()->registered );
			$scripts_before = array_keys( wp_scripts()->registered );
		}
		$lazy_classes = $this->lazy_blocks_controller->register_blocks( $block_classes );
		if ( $record_class_map ) {
			// Lazy blocks are registered together: custom style handles go to the block that registered them, and any
			// other new handle to the lazy block that uses it.
			$asset_owners = $this->lazy_blocks_controller->get_style_handle_owners();
			$new_handles  = array_flip( array_merge( array_diff( array_keys( wp_styles()->registered ), $styles_before ), array_diff( array_keys( wp_scripts()->registered ), $scripts_before ) ) );
			foreach ( $this->lazy_blocks_controller->get_registered_block_names() as $block_type_class => $block_name ) {
				$block_type = $registry->get_registered( $block_name );
				if ( ! $block_type ) {
					continue;
				}
				foreach ( array_merge( (array) $block_type->style_handles, (array) $block_type->view_style_handles, (array) $block_type->script_handles, (array) $block_type->view_script_handles ) as $handle ) {
					if ( is_string( $handle ) && isset( $new_handles[ $handle ] ) && ! isset( $asset_owners[ $handle ] ) ) {
						$asset_owners[ $handle ] = $block_type_class;
					}
				}
			}
		}
		foreach ( array_diff( $block_classes, $lazy_classes ) as $block_type_class ) {
			if ( $record_class_map ) {
				$names_before   = array_keys( $registry->get_all_registered() );
				$styles_before  = array_keys( wp_styles()->registered );
				$scripts_before = array_keys( wp_scripts()->registered );
			}
			new $block_type_class( $this->asset_api, $this->asset_data_registry, new IntegrationRegistry() );
			if ( $record_class_map ) {
				foreach ( array_diff( array_keys( $registry->get_all_registered() ), $names_before ) as $block_name ) {
					$class_map[ $block_name ] = $block_type_class;
				}
				$new_handles = array_merge( array_diff( array_keys( wp_styles()->registered ), $styles_before ), array_diff( array_keys( wp_scripts()->registered ), $scripts_before ) );
				foreach ( $new_handles as $handle ) {
					$asset_owners[ $handle ] = $block_type_class;
				}
			}
		}

		if ( $record_class_map ) {
			remove_filter( 'block_type_metadata', $capture_hooks, PHP_INT_MAX );
			self::$record_block_class_map = false;
			$class_map                    = array_merge( array_flip( $this->lazy_blocks_controller->get_registered_block_names() ), $class_map );
			$prefix                       = __NAMESPACE__ . '\\BlockTypes\\';
			foreach ( $class_map as $block_name => $block_type_class ) {
				$class_map[ $block_name ] = substr( $block_type_class, strlen( $prefix ) );
			}
			foreach ( $asset_owners as $handle => $block_type_class ) {
				$asset_owners[ $handle ] = substr( $block_type_class, strlen( $prefix ) );
			}

			$hooked = array();
			foreach ( array_keys( $class_map ) as $block_name ) {
				$block_type = $registry->get_registered( $block_name );
				$hooks      = array_merge( $block_hooks[ $block_name ] ?? array(), $block_type ? (array) $block_type->block_hooks : array() );
				foreach ( array_keys( $hooks ) as $anchor ) {
					$hooked[ isset( $class_map[ $anchor ] ) ? $anchor : '*' ][] = $block_name;
				}
			}
			$hooked = array_map( static fn( $names ) => array_values( array_unique( $names ) ), $hooked );

			self::$block_class_map = empty( $class_map ) ? array() : array(
				'classes' => $class_map,
				'hooked'  => $hooked,
				'assets'  => $asset_owners,
			);
			if ( ! empty( $class_map ) ) {
				// Keep a few maps, so requests whose block type list a filter changes don't keep replacing each other's.
				$stored = get_option( self::BLOCK_CLASS_MAP_OPTION );
				$stored = is_array( $stored ) ? $stored : array();
				unset( $stored[ $this->get_block_class_map_key() ] );
				$stored[ $this->get_block_class_map_key() ] = self::$block_class_map;
				update_option( self::BLOCK_CLASS_MAP_OPTION, array_slice( $stored, -self::MAX_BLOCK_CLASS_MAPS, null, true ), false );
			}
		}
	}

	/**
	 * Prepare block rendering for an email, and register the blocks if this request skipped that.
	 *
	 * Registration runs third-party code, and an error there must not stop the email from being sent.
	 *
	 * @internal
	 */
	public function register_blocks_for_email(): void {
		$this->suspend_data_attributes_for_email_render();

		if ( self::$register_blocks_has_run ) {
			return;
		}

		try {
			$this->register_blocks();
		} catch ( \Throwable $e ) {
			wc_caught_exception( $e, __METHOD__ );
		}
	}

	/**
	 * Stop adding data- attributes to blocks until the email render ends.
	 *
	 * No block that can appear in an email reads the attributes back, so in email HTML they are only weight. A
	 * filter an extension removed is left alone.
	 */
	private function suspend_data_attributes_for_email_render(): void {
		$data_attributes_callback = array( $this, 'add_data_attributes' );
		if ( self::DATA_ATTRIBUTES_PRIORITY !== has_filter( 'render_block', $data_attributes_callback ) ) {
			return;
		}

		remove_filter( 'render_block', $data_attributes_callback, self::DATA_ATTRIBUTES_PRIORITY );
		add_action( 'woocommerce_email_editor_render_end', array( $this, 'restore_data_attributes_after_email_render' ), self::RESTORE_DATA_ATTRIBUTES_PRIORITY );
	}

	/**
	 * Add the data- attributes filter back once the email render has ended.
	 *
	 * Only a suspension hooks this, and a render that never fired the end action is repaired by the next one.
	 *
	 * @internal
	 */
	public function restore_data_attributes_after_email_render(): void {
		add_filter( 'render_block', array( $this, 'add_data_attributes' ), self::DATA_ATTRIBUTES_PRIORITY, 2 );
		remove_action( 'woocommerce_email_editor_render_end', array( $this, 'restore_data_attributes_after_email_render' ), self::RESTORE_DATA_ATTRIBUTES_PRIORITY );
	}

	/**
	 * Whether register_blocks() has run in this request.
	 *
	 * Covers only the AbstractBlock-based block types that register_blocks() registers — blocks registered
	 * through other paths are not tracked. Used by the on-demand registration on the
	 * woocommerce_short_description filter (see Bootstrap::maybe_register_blocks_from_content) to avoid
	 * re-registering the block set when eager registration already ran on init.
	 *
	 * @since 11.1.0
	 *
	 * @return bool True if register_blocks() has already run.
	 */
	public function register_blocks_has_run() {
		return self::$register_blocks_has_run;
	}

	/**
	 * Register block metadata collections for WooCommerce blocks.
	 *
	 * This method handles the registration of block metadata by using WordPress's block metadata
	 * collection registration system. It includes a temporary workaround for WordPress 6.7's
	 * strict path validation that might fail for sites using symlinked plugins.
	 *
	 * If the registration fails due to path validation, blocks will fall back to regular
	 * registration without affecting functionality.
	 */
	public function register_block_metadata() {
		$meta_file_path = WC_ABSPATH . 'assets/client/blocks/blocks-json.php';
		if ( file_exists( $meta_file_path ) ) {
			add_filter( 'doing_it_wrong_trigger_error', array( __CLASS__, 'bypass_block_metadata_doing_it_wrong' ), 10, 4 );
			wp_register_block_metadata_collection( WC_ABSPATH . 'assets/client/blocks/', $meta_file_path );
			remove_filter( 'doing_it_wrong_trigger_error', array( __CLASS__, 'bypass_block_metadata_doing_it_wrong' ), 10 );
		}
	}

	/**
	 * Temporarily bypasses _doing_it_wrong() notices for block metadata collection registration.
	 *
	 * WordPress 6.7 introduced block metadata collections (with strict path validation).
	 * Any sites using symlinks for plugins will fail the validation which causes the metadata
	 * collection to not be registered. However, the blocks will still fall back to the regular
	 * registration and no functionality is affected.
	 * While this validation is being discussed in WordPress Core (#62140),
	 * this method allows registration to proceed by temporarily disabling
	 * the relevant notice.
	 *
	 * @param bool   $trigger       Whether to trigger the error.
	 * @param string $function      The function that was called.
	 * @param string $message       A message explaining what was done incorrectly.
	 * @param string $version       The version of WordPress where the message was added.
	 * @return bool Whether to trigger the error.
	 */
	public static function bypass_block_metadata_doing_it_wrong( $trigger, $function, $message, $version ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Universal.NamingConventions.NoReservedKeywordParameterNames.functionFound
		if ( 'WP_Block_Metadata_Registry::register_collection' === $function ) {
			return false;
		}
		return $trigger;
	}

	/**
	 * Register block patterns
	 */
	public function register_block_patterns() {
		register_block_pattern(
			'woocommerce/order-confirmation-totals-heading',
			array(
				'title'    => '',
				'inserter' => false,
				'content'  => '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">' . esc_html__( 'Order details', 'woocommerce' ) . '</h2><!-- /wp:heading -->',
			)
		);
		register_block_pattern(
			'woocommerce/order-confirmation-downloads-heading',
			array(
				'title'    => '',
				'inserter' => false,
				'content'  => '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">' . esc_html__( 'Downloads', 'woocommerce' ) . '</h2><!-- /wp:heading -->',
			)
		);
		register_block_pattern(
			'woocommerce/order-confirmation-shipping-heading',
			array(
				'title'    => '',
				'inserter' => false,
				'content'  => '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">' . esc_html__( 'Shipping address', 'woocommerce' ) . '</h2><!-- /wp:heading -->',
			)
		);
		register_block_pattern(
			'woocommerce/order-confirmation-billing-heading',
			array(
				'title'    => '',
				'inserter' => false,
				'content'  => '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">' . esc_html__( 'Billing address', 'woocommerce' ) . '</h2><!-- /wp:heading -->',
			)
		);
		register_block_pattern(
			'woocommerce/order-confirmation-additional-fields-heading',
			array(
				'title'    => '',
				'inserter' => false,
				'content'  => '<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">' . esc_html__( 'Additional information', 'woocommerce' ) . '</h2><!-- /wp:heading -->',
			)
		);
		// Referenced from the default Cart page content created at install; registration must not depend on the Cart block type being enabled, or the page renders nothing for the reference.
		$shop_permalink = WC()->call_function( 'wc_get_page_permalink', 'shop' );
		register_block_pattern(
			'woocommerce/cart-empty-message',
			array(
				'title'    => '',
				'inserter' => false,
				'content'  => '<!-- wp:heading {"textAlign":"center","className":"wc-block-cart__empty-cart__title"} --><h2 class="wp-block-heading has-text-align-center wc-block-cart__empty-cart__title">' . esc_html__( 'Your cart is empty', 'woocommerce' ) . '</h2><!-- /wp:heading --><!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_attr( esc_url( $shop_permalink ) ) . '">' . esc_html__( 'Return to shop', 'woocommerce' ) . '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->',
			)
		);
		register_block_pattern(
			'woocommerce/cart-new-in-store-message',
			array(
				'title'    => '',
				'inserter' => false,
				'content'  => '<!-- wp:heading {"textAlign":"center"} --><h2 class="wp-block-heading has-text-align-center">' . esc_html__( 'New in store', 'woocommerce' ) . '</h2><!-- /wp:heading -->',
			)
		);
		// This heading is what a merchant sees above the cart cross-sells, so it has to match what the
		// editor inserts: the same markup and the same string as the heading in
		// client/blocks/assets/js/blocks/product-collection/collections/cross-sells.tsx. The installed
		// Cart page only stores this pattern's slug, so this content is the single definition of it.
		//
		// The literal '…' is that shared msgid. The classic template templates/cart/cross-sells.php uses
		// the '&hellip;' spelling, which gettext treats as a separate string; bg_BG, mk_MK and th have
		// translated only that one, so they render this heading in English until they translate the
		// literal form — as they already do for an editor-inserted cross-sells block.
		register_block_pattern(
			'woocommerce/cart-cross-sells-message',
			array(
				'title'    => '',
				'inserter' => false,
				'content'  => '<!-- wp:heading {"textAlign":"left","style":{"spacing":{"margin":{"bottom":"1rem"}}}} --><h2 class="wp-block-heading has-text-align-left" style="margin-bottom:1rem">' . esc_html__( 'You may be interested in…', 'woocommerce' ) . '</h2><!-- /wp:heading -->',
			)
		);
	}

	/**
	 * Register block categories
	 *
	 * Used in combination with the `block_categories_all` filter, to append
	 * WooCommerce Blocks related categories to the Gutenberg editor.
	 *
	 * @param array $categories The array of already registered categories.
	 */
	public function register_block_categories( $categories ) {
		$woocommerce_block_categories = array(
			array(
				'slug'  => 'woocommerce',
				'title' => __( 'WooCommerce', 'woocommerce' ),
			),
			array(
				'slug'  => 'woocommerce-product-elements',
				'title' => __( 'WooCommerce Product Elements', 'woocommerce' ),
			),
		);

		return array_merge( $categories, $woocommerce_block_categories );
	}

	/**
	 * Check if a block should have data attributes appended on render. If it's in an allowed namespace, or the block
	 * has explicitly been added to the allowed block list, or if one of the block's parents is in the WooCommerce
	 * namespace it can have data attributes.
	 *
	 * @param string $block_name Name of the block to check.
	 *
	 * @return boolean
	 */
	public function block_should_have_data_attributes( $block_name ) {
		$block_namespace = strtok( $block_name ?? '', '/' );

		/**
		 * Filters the list of allowed block namespaces.
		 *
		 * This hook defines which block namespaces should have block name and attribute `data-` attributes appended on render.
		 *
		 * @since 5.9.0
		 *
		 * @param array $allowed_namespaces List of namespaces.
		 */
		$allowed_namespaces = array_merge( array( 'woocommerce', 'woocommerce-checkout' ), (array) apply_filters( '__experimental_woocommerce_blocks_add_data_attributes_to_namespace', array() ) );
		if ( in_array( $block_namespace, $allowed_namespaces, true ) ) {
			return true;
		}

		/**
		 * Filters the list of allowed Block Names
		 *
		 * This hook defines which block names should have block name and attribute data- attributes appended on render.
		 *
		 * @since 5.9.0
		 *
		 * @param array $allowed_namespaces List of namespaces.
		 */
		$allowed_blocks = (array) apply_filters( '__experimental_woocommerce_blocks_add_data_attributes_to_block', array() );
		if ( ! empty( $allowed_blocks ) && in_array( $block_name, $allowed_blocks, true ) ) {
			return true;
		}

		return ! empty( $block_name ) && isset( $this->get_registered_blocks_with_woocommerce_parent()[ $block_name ] );
	}

	/**
	 * Add data- attributes to blocks when rendered if the block is under the woocommerce/ namespace.
	 *
	 * @param string $content Block content.
	 * @param array  $block Parsed block data.
	 * @return string
	 */
	public function add_data_attributes( $content, $block ) {
		if ( ! is_string( $content ) || ! $this->block_should_have_data_attributes( $block['blockName'] ) ) {
			return $content;
		}

		$attributes         = (array) $block['attrs'];
		$exclude_attributes = array( 'className', 'align' );

		$processor = new \WP_HTML_Tag_Processor( $content );

		if (
			false === $processor->next_tag() || $processor->is_tag_closer()
		) {

			return $content;
		}

		foreach ( $attributes as $key  => $value ) {
			if ( ! is_string( $key ) || in_array( $key, $exclude_attributes, true ) ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			}
			if ( ! is_scalar( $value ) ) {
				$value = wp_json_encode( $value );
			}

			// For output consistency, we convert camelCase to kebab-case and output in lowercase.
			$key = strtolower( preg_replace( '/(?<!^|\ )[A-Z]/', '-$0', $key ) );

			$processor->set_attribute( "data-{$key}", $value );
		}

		// Set this last to prevent user-input from overriding it.
		$processor->set_attribute( 'data-block-name', $block['blockName'] );
		return $processor->get_updated_html();
	}

	/**
	 * Adds a redirect field to the login and registration forms so blocks can redirect users after they log in or register.
	 */
	public function redirect_to_field() {
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( empty( $_GET['redirect_to'] ) ) {
			return;
		}
		echo '<input type="hidden" name="redirect" value="' . esc_attr( esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) ) . '" />'; // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Hide legacy widgets with a feature complete block equivalent in the inserter
	 * and prevent them from showing as an option in the Legacy Widget block.
	 *
	 * @param array $widget_types An array of widgets hidden in core.
	 * @return array $widget_types An array including the WooCommerce widgets to hide.
	 */
	public function hide_legacy_widgets_with_block_equivalent( $widget_types ) {
		array_push(
			$widget_types,
			'woocommerce_product_search',
			'woocommerce_product_categories',
			'woocommerce_recent_reviews',
			'woocommerce_product_tag_cloud',
			'woocommerce_price_filter',
			'woocommerce_layered_nav',
			'woocommerce_layered_nav_filters',
			'woocommerce_rating_filter'
		);

		return $widget_types;
	}

	/**
	 * Delete product transients when a product is deleted.
	 *
	 * @deprecated since 10.6.0
	 * @return void
	 */
	public function delete_product_transients() {
		wc_deprecated_function( __METHOD__, '10.6.0' );
	}

	/**
	 * Get list of block types.
	 *
	 * @return array
	 */
	protected function get_block_types() {
		$block_types = array(
			'ActiveFilters',
			'AddToCartForm',
			'AllProducts',
			'AllReviews',
			'AttributeFilter',
			'Breadcrumbs',
			'CartLink',
			'CatalogSorting',
			'CategoryTitle',
			'CategoryDescription',
			'ClassicTemplate',
			'ClassicShortcode',
			'ComingSoon',
			'CouponCode',
			'CustomerAccount',
			'Dropdown',
			'EmailContent',
			'FeaturedCategory',
			'FeaturedProduct',
			'FilterWrapper',
			'HandpickedProducts',
			'MiniCart',
			'NextPreviousButtons',
			'StoreNotices',
			'PaymentMethodIcons',
			'PriceFilter',
			'ProductBestSellers',
			'ProductButton',
			'ProductCategories',
			'ProductCategory',
			'ProductCollection\Controller',
			'ProductCollection\NoResults',
			'ProductFilters',
			'ProductFilterStatus',
			'ProductFilterPrice',
			'ProductFilterPriceSlider',
			'ProductFilterAttribute',
			'ProductFilterRating',
			'ProductFilterActive',
			'ProductFilterRemovableChips',
			'ProductFilterClearButton',
			'ProductFilterCheckboxList',
			'ProductFilterChips',
			'ProductFilterTaxonomy',
			'ProductGallery',
			'ProductGalleryLargeImage',
			'ProductGalleryThumbnails',
			'ProductImage',
			'ProductImageGallery',
			'ProductMeta',
			'ProductNew',
			'ProductOnSale',
			'ProductPrice',
			'ProductTemplate',
			'ProductQuery',
			'ProductAverageRating',
			'ProductRating',
			'ProductRatingCounter',
			'ProductRatingStars',
			'ProductResultsCount',
			'ProductSaleBadge',
			'ProductSearch',
			'ProductSKU',
			'ProductStockIndicator',
			'ProductSummary',
			'ProductTag',
			'ProductTitle',
			'ProductTopRated',
			'ProductsByAttribute',
			'RatingFilter',
			'ReviewsByCategory',
			'ReviewsByProduct',
			'RelatedProducts',
			'SingleProduct',
			'StockFilter',
			'PageContentWrapper',
			'OrderConfirmation\Status',
			'OrderConfirmation\Summary',
			'OrderConfirmation\Totals',
			'OrderConfirmation\TotalsWrapper',
			'OrderConfirmation\Downloads',
			'OrderConfirmation\DownloadsWrapper',
			'OrderConfirmation\BillingAddress',
			'OrderConfirmation\ShippingAddress',
			'OrderConfirmation\BillingWrapper',
			'OrderConfirmation\ShippingWrapper',
			'OrderConfirmation\AdditionalInformation',
			'OrderConfirmation\AdditionalFieldsWrapper',
			'OrderConfirmation\AdditionalFields',
			'OrderConfirmation\CreateAccount',
			'ProductDetails',
			'ProductDescription',
			'ProductSpecifications',
			// Generic blocks that will be pushed upstream.
			'Accordion\AccordionGroup',
			'Accordion\AccordionItem',
			'Accordion\AccordionPanel',
			'Accordion\AccordionHeader',
			// End: generic blocks that will be pushed upstream.
			'Reviews\ProductReviews',
			'Reviews\ProductReviewRating',
			'Reviews\ProductReviewsTitle',
			'Reviews\ProductReviewForm',
			'Reviews\ProductReviewDate',
			'Reviews\ProductReviewContent',
			'Reviews\ProductReviewAuthorName',
			'Reviews\ProductReviewsPagination',
			'Reviews\ProductReviewsPaginationNext',
			'Reviews\ProductReviewsPaginationPrevious',
			'Reviews\ProductReviewsPaginationNumbers',
			'Reviews\ProductReviewTemplate',
		);

		$block_types = array_merge(
			$block_types,
			Cart::get_cart_block_types(),
			Checkout::get_checkout_block_types(),
			MiniCartContents::get_mini_cart_block_types()
		);

		// Registered unconditionally so content saved while the feature was on
		// doesn't surface an "unsupported block" notice once it's disabled. The
		// block gates its own auto-injection, rendering, and inserter visibility
		// on the `saved-for-later` feature (see SavedForLater).
		$block_types[] = 'SavedForLater';

		if ( wc_get_container()->get( ShopperListsController::class )->is_enabled( 'wishlist' ) ) {
			$block_types[] = 'Wishlist';
			$block_types[] = 'AddToWishlistButton';
		}

		if ( wp_is_block_theme() ) {
			$block_types[] = 'AddToCartWithOptions\AddToCartWithOptions';
			$block_types[] = 'AddToCartWithOptions\QuantitySelector';
			$block_types[] = 'AddToCartWithOptions\VariationDescription';
			$block_types[] = 'AddToCartWithOptions\VariationSelector';
			$block_types[] = 'AddToCartWithOptions\VariationSelectorAttribute';
			$block_types[] = 'AddToCartWithOptions\VariationSelectorAttributeName';
			$block_types[] = 'AddToCartWithOptions\GroupedProductSelector';
			$block_types[] = 'AddToCartWithOptions\GroupedProductItem';
			$block_types[] = 'AddToCartWithOptions\GroupedProductItemSelector';
			$block_types[] = 'AddToCartWithOptions\GroupedProductItemLabel';
		}

		/**
		 * Filters the list of allowed block types.
		 *
		 * @since 9.0.0
		 *
		 * @param array $block_types List of block types.
		 */
		return apply_filters( 'woocommerce_get_block_types', $block_types );
	}

	/**
	 * By default, when the classic theme is used, block style is always
	 * enqueued even if the block is not used on the page. We want WooCommerce
	 * store to always performant so we have to manually enqueue the block style
	 * on-demand for classic themes.
	 *
	 * @internal
	 *
	 * @param array  $args Block metadata.
	 * @param string $block_name Block name.
	 *
	 * @return array Block metadata.
	 */
	public function enqueue_block_style_for_classic_themes( $args, $block_name ) {

		// Repeatedly checking the theme is expensive. So statically cache this logic result and remove the filter if not needed.
		static $should_enqueue_block_style_for_classic_themes = null;
		if ( null === $should_enqueue_block_style_for_classic_themes ) {
			$should_enqueue_block_style_for_classic_themes = ! (
				is_admin() ||
				wp_should_load_separate_core_block_assets() ||
				wp_should_load_block_assets_on_demand() ||
				wp_is_block_theme()
			);
		}
		if ( ! $should_enqueue_block_style_for_classic_themes ) {
			remove_filter( 'register_block_type_args', array( $this, 'enqueue_block_style_for_classic_themes' ), 10 );

			return $args;
		}

		if (
			false === strpos( $block_name, 'woocommerce/' ) ||
			( empty( $args['style_handles'] ) && empty( $args['style'] )
			)
		) {
			return $args;
		}

		$style_handlers = $args['style_handles'] ?? $args['style'];

		add_filter(
			'render_block_' . $block_name,
			static function ( $html ) use ( $style_handlers ) {
				array_map( 'wp_enqueue_style', $style_handlers );

				return $html;
			},
			10
		);

		$args['style_handles'] = array();
		$args['style']         = array();

		return $args;
	}

	/**
	 * Use the WooCommerce asset version when a bundled block.json omits one.
	 *
	 * WordPress otherwise adds the WordPress version to stylesheets registered from that file.
	 *
	 * @internal
	 *
	 * @param array $metadata Block metadata.
	 * @return array Block metadata.
	 */
	public function handle_block_type_metadata( $metadata ) {
		if ( is_array( $metadata ) && '' === ( $metadata['version'] ?? '' ) && $this->is_woocommerce_block_metadata( $metadata ) ) {
			$metadata['version'] = $this->asset_api->wc_version;
		}

		return $metadata;
	}

	/**
	 * Use one shared editor stylesheet for WooCommerce blocks.
	 *
	 * WordPress loads `style` handles in both the frontend and editor. WooCommerce
	 * keeps those per-block handles for frontend performance, but removes them in
	 * admin so the block editor loads the combined stylesheet only.
	 *
	 * @internal
	 *
	 * @param array $settings Block settings.
	 * @param array $metadata Block metadata.
	 *
	 * @return array Block settings.
	 */
	public function use_single_block_editor_style( $settings, $metadata ) {
		if ( $this->is_woocommerce_block_metadata( $metadata ) && BlockEditorUnifiedAssets::is_enabled() ) {
			$settings['style_handles']        = array();
			$settings['style']                = array();
			$settings['editor_style_handles'] = array( 'wc-block-library-style' );
			$settings['editor_style']         = array( 'wc-block-library-style' );
		}

		return $settings;
	}

	/**
	 * Check whether block metadata belongs to a block bundled with WooCommerce.
	 *
	 * @param array $metadata Block metadata.
	 *
	 * @return bool Whether the metadata file is in the WooCommerce blocks directory.
	 */
	private function is_woocommerce_block_metadata( $metadata ) {
		static $blocks_path = null;
		if ( null === $blocks_path ) {
			$resolved_path = realpath( WC_ABSPATH . 'assets/client/blocks' );
			$blocks_path   = false === $resolved_path ? '' : trailingslashit( wp_normalize_path( $resolved_path ) );
		}

		if ( '' !== $blocks_path && ! empty( $metadata['file'] ) ) {
			return str_starts_with( wp_normalize_path( $metadata['file'] ), $blocks_path );
		}

		return false;
	}

	/**
	 * Set the preferred taxonomy and term for the breadcrumbs block on the product post type.
	 *
	 * @internal
	 *
	 * @param array  $settings The settings for the breadcrumbs block.
	 * @param string $post_type The post type.
	 * @param int    $post_id The current post ID.
	 * @return array The settings for the breadcrumbs block.
	 */
	public function set_product_breadcrumbs_preferred_taxonomy( $settings, $post_type, $post_id = 0 ) {
		return Package::container()->get( CoreBreadcrumbsCompatibility::class )->set_product_breadcrumbs_preferred_taxonomy( $settings, $post_type, $post_id );
	}

	/**
	 * Apply WooCommerce compatibility behavior to Core breadcrumb items.
	 *
	 * @internal
	 *
	 * @param array $items Array of breadcrumb items from Core.
	 * @return array Modified breadcrumb items.
	 */
	public function apply_woocommerce_breadcrumb_filters( $items ) {
		return Package::container()->get( CoreBreadcrumbsCompatibility::class )->apply_woocommerce_breadcrumb_filters( $items );
	}
}
