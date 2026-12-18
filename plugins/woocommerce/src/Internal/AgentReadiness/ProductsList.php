<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\AgentReadiness;

defined( 'ABSPATH' ) || exit;

/**
 * Keeping each product's stored failures current when it is saved, and the Products list
 * filter behind Sales readiness' links to the products a check failed.
 *
 * @since 11.4.0
 */
class ProductsList {

	public const FILTER_PARAM = 'agent_readiness';

	/**
	 * What a save may change without changing a check's result. A checkout saves products with only these.
	 */
	private const STOCK_ONLY_CHANGES = array( 'stock_quantity', 'stock_status', 'total_sales', 'date_modified' );

	/**
	 * Meta the brand, MPN and GTIN checks read. A save can change only these, and get_changes() lists properties.
	 */
	private const READINESS_META = array( '_wc_gla_brand', '_wc_gla_mpn', ...ProductFields::GTIN_PLUGIN_META_KEYS );

	/**
	 * The most products tested again at the end of one request. Deleting a term thousands
	 * of products carry stays quick; the products past the limit wait for the next daily
	 * check, as every product did before the term hooks.
	 */
	private const RETEST_LIMIT = 100;

	/**
	 * Readiness service.
	 *
	 * @var AgentReadiness
	 */
	private AgentReadiness $agent_readiness;

	/**
	 * Ids of products being saved with stock changes only.
	 *
	 * @var array<int, true>
	 */
	private array $stock_only_saves = array();

	/**
	 * Parent ids of variations being deleted, by variation id.
	 *
	 * @var array<int, int>
	 */
	private array $deleted_variation_parents = array();

	/**
	 * Products to test again at the end of the request, keyed by the site they were noted on, then by product id.
	 *
	 * @var array<int, array<int, true>>
	 */
	private array $products_to_retest = array();

	/**
	 * Initialize dependencies.
	 *
	 * @internal
	 *
	 * @param AgentReadiness $agent_readiness     Readiness service.
	 */
	final public function init( AgentReadiness $agent_readiness ): void {
		$this->agent_readiness = $agent_readiness;
	}

	/**
	 * Register the hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_before_product_object_save', array( $this, 'handle_before_save' ) );
		add_action( 'woocommerce_after_product_object_save', array( $this, 'handle_after_save' ) );
		add_action( 'wp_trash_post', array( $this, 'handle_trash' ) );
		add_action( 'untrashed_post', array( $this, 'handle_untrash' ) );
		add_action( 'woocommerce_trash_product_variation', array( $this, 'handle_variation_removed' ) );
		add_action( 'woocommerce_before_delete_product_variation', array( $this, 'handle_before_variation_delete' ) );
		add_action( 'woocommerce_delete_product_variation', array( $this, 'handle_variation_removed' ) );
		add_action( 'added_post_meta', array( $this, 'handle_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'handle_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'handle_meta_change' ), 10, 3 );
		add_action( 'added_term_relationship', array( $this, 'handle_terms_changed' ), 10, 3 );
		add_action( 'deleted_term_relationships', array( $this, 'handle_terms_changed' ), 10, 3 );
		add_action( 'pre_get_posts', array( $this, 'apply_filter' ) );
		// Before other notices, so it sits right above the list it describes.
		add_action( 'admin_notices', array( $this, 'filter_notice' ), 1 );
	}

	/**
	 * The Products list showing the products with a stored value.
	 *
	 * @param string $value Check id or channel value.
	 */
	public static function url( string $value ): string {
		return add_query_arg(
			array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				self::FILTER_PARAM => $value,
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Note a save that changes only stock, before the changes are applied.
	 *
	 * @internal
	 *
	 * @param mixed $product Product being saved.
	 */
	public function handle_before_save( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$changes = array_keys( $product->get_changes() );
		if ( array() === array_diff( $changes, self::STOCK_ONLY_CHANGES ) && ! self::readiness_meta_changed( $product ) ) {
			$this->stock_only_saves[ $product->get_id() ] = true;
		}
	}

	/**
	 * Whether this save changes the brand, MPN or GTIN meta the checks read.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	private static function readiness_meta_changed( \WC_Product $product ): bool {
		foreach ( self::READINESS_META as $key ) {
			// The edit context skips getter filters, so a filtered value isn't taken for a change.
			if ( $product->get_meta( $key, true, 'edit' ) !== get_post_meta( $product->get_id(), $key, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Update a saved product's stored failures. A variation updates its parent.
	 *
	 * @internal
	 *
	 * @param mixed $product Saved product.
	 */
	public function handle_after_save( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$stock_only = isset( $this->stock_only_saves[ $product->get_id() ] );
		unset( $this->stock_only_saves[ $product->get_id() ] );
		if ( ! $stock_only ) {
			$this->retest( $product );
		}
	}

	/**
	 * Store a product's failures again, once a scan has run. A variation updates its parent.
	 *
	 * @param \WC_Product $product Product.
	 */
	private function retest( \WC_Product $product ): void {
		$product_id = $product instanceof \WC_Product_Variation ? $product->get_parent_id() : $product->get_id();
		// Tested now, so a term change earlier in this save isn't tested again at shutdown.
		unset( $this->products_to_retest[ get_current_blog_id() ][ $product_id ] );
		if ( ! $this->agent_readiness->has_report() ) {
			return;
		}
		$product = $this->reload( $product_id, $product );
		if ( null === $product ) {
			ProductFailures::forget( $product_id );
			return;
		}
		try {
			$result = $this->agent_readiness->check_product( $product );
		} catch ( \RuntimeException $exception ) {
			// The product is already saved. A failed barcode lookup must not replace the stored result or fail the save.
			return;
		}
		if ( null === $result ) {
			ProductFailures::forget( $product_id );
			return;
		}
		ProductFailures::store( $product_id, $result['checks'] );
	}

	/**
	 * Load the product from the database.
	 * The instance already in memory keeps variations that were removed in this request.
	 *
	 * @param int         $product_id Product id.
	 * @param \WC_Product $product    Product currently in memory.
	 */
	private function reload( int $product_id, \WC_Product $product ): ?\WC_Product {
		if ( $product_id <= 0 ) {
			return null;
		}
		$current = $product instanceof \WC_Product_Variation ? wc_get_product( $product_id ) : $product;
		$ids     = array( $product_id );
		if ( $current instanceof \WC_Product_Variable ) {
			$ids = array_merge( $ids, $current->get_children() );
		}
		ProductFields::forget_variations( $product_id );
		delete_transient( 'wc_product_children_' . $product_id );
		$cache = wc_get_container()->get( \Automattic\WooCommerce\Internal\Caches\ProductCache::class );
		foreach ( $ids as $id ) {
			$cache->remove( (int) $id );
		}
		$fresh = wc_get_product( $product_id );
		return $fresh instanceof \WC_Product ? $fresh : null;
	}

	/**
	 * Remove a trashed product's rows: the list and the counts show published products.
	 *
	 * @internal
	 *
	 * @param mixed $post_id Post id.
	 */
	public function handle_trash( $post_id ): void {
		if ( 'product' === get_post_type( $post_id ) ) {
			ProductFailures::forget( (int) $post_id );
		}
	}

	/**
	 * Test a restored product again.
	 *
	 * @internal
	 *
	 * @param mixed $post_id Post id.
	 */
	public function handle_untrash( $post_id ): void {
		$type = get_post_type( $post_id );
		if ( 'product' === $type ) {
			$this->handle_after_save( wc_get_product( (int) $post_id ) );
		} elseif ( 'product_variation' === $type ) {
			$this->handle_variation_removed( $post_id );
		}
	}

	/**
	 * Note a variation's parent before the variation is deleted, when it can still be read.
	 *
	 * @internal
	 *
	 * @param mixed $variation_id Variation id.
	 */
	public function handle_before_variation_delete( $variation_id ): void {
		$this->deleted_variation_parents[ (int) $variation_id ] = (int) wp_get_post_parent_id( (int) $variation_id );
	}

	/**
	 * Note a parent to test again after one of its variations is trashed, restored or deleted.
	 * Removing a variation doesn't save the parent. Removing many fires this once each, so the
	 * parent is tested once, at the end of the request.
	 *
	 * @internal
	 *
	 * @param mixed $variation_id Variation id.
	 */
	public function handle_variation_removed( $variation_id ): void {
		$variation_id = (int) $variation_id;
		$parent_id    = $this->deleted_variation_parents[ $variation_id ] ?? (int) wp_get_post_parent_id( $variation_id );
		unset( $this->deleted_variation_parents[ $variation_id ] );
		if ( $parent_id > 0 ) {
			$this->retest_at_shutdown( $parent_id );
		}
	}

	/**
	 * Note a product to test again when a category, brand or attribute term is added or removed.
	 * Terms aren't in get_changes(): the editor, quick and bulk edit save them before the product,
	 * and deleting a term removes it from each product without a save.
	 *
	 * @internal
	 *
	 * @param mixed $object_id Object id.
	 * @param mixed $tt_ids    Term taxonomy id or ids.
	 * @param mixed $taxonomy  Taxonomy.
	 */
	public function handle_terms_changed( $object_id, $tt_ids, $taxonomy ): void {
		unset( $tt_ids );
		$taxonomy = (string) $taxonomy;
		if ( 'product_cat' !== $taxonomy && ! in_array( $taxonomy, ProductFields::BRAND_TAXONOMIES, true ) && ! taxonomy_is_product_attribute( $taxonomy ) ) {
			return;
		}
		if ( 'product' === get_post_type( (int) $object_id ) ) {
			$this->retest_at_shutdown( (int) $object_id );
		}
	}

	/**
	 * Note a product to test again when a barcode plugin writes its brand, MPN or GTIN field
	 * outside a product save, for example with update_post_meta() after the save.
	 *
	 * @internal
	 *
	 * @param mixed $meta_id   Meta id, or ids for a delete.
	 * @param mixed $object_id Post id.
	 * @param mixed $meta_key  Meta key.
	 */
	public function handle_meta_change( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		// delete_post_meta_by_key() passes no post id; get_post_type( 0 ) would read the global post.
		if ( (int) $object_id <= 0 || ! in_array( $meta_key, self::READINESS_META, true ) ) {
			return;
		}
		$type = get_post_type( (int) $object_id );
		if ( 'product' === $type ) {
			$this->retest_at_shutdown( (int) $object_id );
		} elseif ( 'product_variation' === $type ) {
			$parent_id = (int) wp_get_post_parent_id( (int) $object_id );
			if ( $parent_id > 0 ) {
				$this->retest_at_shutdown( $parent_id );
			}
		}
	}

	/**
	 * Test a product again at the end of the request, once however many changes note it.
	 * Without a stored report there is nothing to update, so nothing is noted, and past
	 * RETEST_LIMIT products the rest wait for the next daily check.
	 *
	 * @param int $product_id Product id.
	 */
	private function retest_at_shutdown( int $product_id ): void {
		if ( ! $this->agent_readiness->has_report() ) {
			return;
		}
		$site_id = get_current_blog_id();
		if ( ! isset( $this->products_to_retest[ $site_id ][ $product_id ] ) && array_sum( array_map( 'count', $this->products_to_retest ) ) >= self::RETEST_LIMIT ) {
			return;
		}
		if ( false === has_action( 'shutdown', array( $this, 'retest_parents' ) ) ) {
			add_action( 'shutdown', array( $this, 'retest_parents' ) );
		}
		$this->products_to_retest[ $site_id ][ $product_id ] = true;
	}

	/**
	 * Test the noted products again. One deleted in the same request has its rows removed,
	 * so a deleted variable product doesn't keep counting. The name is from when only
	 * variation removals noted their parents here, and stays: it is a public hook callback.
	 *
	 * @internal
	 */
	public function retest_parents(): void {
		// Only the site current at shutdown: an id noted while switched to another site belongs to that site,
		// whose products wait for their next save or daily check, as with core's deferred product sync.
		$product_ids              = array_keys( $this->products_to_retest[ get_current_blog_id() ] ?? array() );
		$this->products_to_retest = array();
		ProductScan::prime_related( $product_ids );
		foreach ( $product_ids as $product_id ) {
			$product = 'product' === get_post_type( $product_id ) ? wc_get_product( $product_id ) : null;
			if ( $product instanceof \WC_Product ) {
				$this->retest( $product );
			} else {
				ProductFailures::forget( $product_id );
			}
		}
	}

	/**
	 * Limit the Products list to the chosen problem, or to the products behind one of the settings page's counts.
	 *
	 * @internal
	 *
	 * @param mixed $query Query.
	 */
	public function apply_filter( $query ): void {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A list filter that changes nothing.
		if ( ! $query instanceof \WP_Query || ! is_admin() || 'edit.php' !== $pagenow || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) || empty( $_GET[ self::FILTER_PARAM ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A list filter that changes nothing.
		$value = sanitize_text_field( wp_unslash( $_GET[ self::FILTER_PARAM ] ) );
		if ( in_array( $value, array( ProductScan::COUNT_AVAILABLE, ProductScan::COUNT_HIDDEN, ProductScan::COUNT_UNSUPPORTED ), true ) ) {
			// The list's own tax query stays a group of its own, as the meta query does below.
			$existing  = array_filter( (array) $query->get( 'tax_query' ) );
			$tax_query = array_merge( array( 'relation' => 'AND' ), ProductScan::count_query( $value ) );
			if ( array() !== $existing ) {
				$tax_query[] = $existing;
			}
			$query->set( 'tax_query', $tax_query ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			return;
		}
		// The list's own meta query stays a group of its own, so an OR in it can't widen this filter.
		$existing   = array_filter( (array) $query->get( 'meta_query' ) );
		$meta_query = array(
			'relation' => 'AND',
			array(
				'key'   => ProductFailures::META_KEY,
				'value' => $value,
			),
		);
		if ( array() !== $existing ) {
			$meta_query[] = $existing;
		}
		$query->set( 'meta_query', $meta_query ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	}

	/**
	 * Say above the Products list when it shows only the products from an AI shopping health link,
	 * with a way back to all products. Nothing else on the screen shows that filter. A failing check
	 * is named as the report names it, with the report's count, and links back to AI shopping health.
	 *
	 * @internal
	 */
	public function filter_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads whether the list filter is set.
		if ( ! $screen || 'edit-product' !== $screen->id || empty( $_GET[ self::FILTER_PARAM ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A list filter that changes nothing.
		$value = sanitize_text_field( wp_unslash( $_GET[ self::FILTER_PARAM ] ) );
		$count = ProductFailures::counts()[ $value ] ?? 0;
		$copy  = ReadinessCopy::product_check( $value, max( 1, $count ) );
		$title = null !== $copy && $count > 0 ? '<strong>' . esc_html( $copy['action'] ) . '</strong><br>' : '';
		$back  = null !== $copy ? sprintf( ' | <a href="%s">%s</a>', esc_url( ReadinessCheckPage::url() ), esc_html__( 'Back to AI shopping health', 'woocommerce' ) ) : '';
		printf(
			'<div class="notice notice-info"><p>%s%s <a href="%s">%s</a>%s</p></div>',
			$title, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			esc_html__( 'Showing only products from AI shopping health.', 'woocommerce' ),
			esc_url( admin_url( 'edit.php?post_type=product' ) ),
			esc_html__( 'Show all products', 'woocommerce' ),
			$back // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		);
	}
}
