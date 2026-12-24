<?php
/**
 * Post Data
 *
 * Standardises certain post data on save.
 *
 * @package WooCommerce\Classes\Data
 * @version 2.2.0
 */

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Internal\ProductAttributesLookup\LookupDataStore as ProductAttributesLookupDataStore;
use Automattic\WooCommerce\Proxies\LegacyProxy;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Post data class.
 */
class WC_Post_Data {

	/**
	 * Editing term.
	 *
	 * @var object
	 */
	private static $editing_term = null;

	/**
	 * Hook in methods.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'clean_post_cache', array( __CLASS__, 'invalidate_products_last_modified' ), 10, 2 );
		add_action( 'clean_post_cache', array( __CLASS__, 'invalidate_db_block_templates_cache' ), 10, 2 );
		add_filter( 'post_type_link', array( __CLASS__, 'variation_post_link' ), 10, 2 );
		add_action( 'shutdown', array( __CLASS__, 'do_deferred_product_sync' ), 10 );
		add_action( 'set_object_terms', array( __CLASS__, 'force_default_term' ), 10, 5 );
		add_action( 'set_object_terms', array( __CLASS__, 'delete_product_query_transients' ) );
		add_action( 'deleted_term_relationships', array( __CLASS__, 'delete_product_query_transients' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'delete_product_query_transients' ) );
		add_action( 'woocommerce_product_set_visibility', array( __CLASS__, 'delete_product_query_transients' ) );
		add_action( 'woocommerce_product_type_changed', array( __CLASS__, 'product_type_changed' ), 10, 3 );

		add_action( 'edit_term', array( __CLASS__, 'edit_term' ), 10, 3 );
		add_action( 'edited_term', array( __CLASS__, 'edited_term' ), 10, 3 );
		add_filter( 'update_order_item_metadata', array( __CLASS__, 'update_order_item_metadata' ), 10, 5 );
		add_filter( 'update_post_metadata', array( __CLASS__, 'update_post_metadata' ), 10, 5 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'sanitize_coupon_code_on_save' ), 5, 3 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'wp_insert_post_data' ) );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'save_edited_coupon_without_code_as_draft' ), 10, 2 );
		add_filter( 'edit_post_title', array( __CLASS__, 'decode_coupon_code_for_editing' ), 10, 2 );
		add_filter( 'oembed_response_data', array( __CLASS__, 'filter_oembed_response_data' ), 10, 2 );
		add_filter( 'wp_untrash_post_status', array( __CLASS__, 'wp_untrash_post_status' ), 10, 3 );

		// Status transitions.
		add_action( 'transition_post_status', array( __CLASS__, 'transition_post_status' ), 10, 3 );
		add_action( 'delete_post', array( __CLASS__, 'delete_post_data' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'trash_post' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'untrash_post' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'before_delete_order' ) );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'before_delete_order' ) );

		// Meta cache flushing.
		add_action( 'updated_post_meta', array( __CLASS__, 'flush_object_meta_cache' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'flush_object_meta_cache' ), 10, 4 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'flush_object_meta_cache' ), 10, 4 );
		add_action( 'updated_order_item_meta', array( __CLASS__, 'flush_object_meta_cache' ), 10, 4 );

		// Product Variations - Attributes.
		// Priority 50 to make sure this runs after WooCommerce attribute migrations.
		add_action( 'woocommerce_attribute_updated', array( __CLASS__, 'handle_global_attribute_updated' ), 50, 3 );
		add_action( 'woocommerce_attribute_deleted', array( __CLASS__, 'handle_global_attribute_updated' ), 10, 3 );
		// Product Variations - Terms.
		add_action( 'edited_term', array( __CLASS__, 'handle_attribute_term_updated' ), 10, 3 );
		add_action( 'delete_term', array( __CLASS__, 'handle_attribute_term_deleted' ), 10, 4 );
		// Product Variations - Parent Product Updates Attributes.
		add_action( 'woocommerce_product_attributes_updated', array( __CLASS__, 'on_product_attributes_updated' ), 10, 1 );
		// Product Variations - Action Scheduler.
		add_action( 'wc_regenerate_product_variation_summaries', array( __CLASS__, 'regenerate_product_variation_summaries' ), 10, 1 );
		add_action( 'wc_regenerate_attribute_variation_summaries', array( __CLASS__, 'regenerate_attribute_variation_summaries' ), 10, 1 );
		add_action( 'wc_regenerate_term_variation_summaries', array( __CLASS__, 'regenerate_term_variation_summaries' ), 10, 2 );
	}

	/**
	 * Link to parent products when getting permalink for variation.
	 *
	 * @param string  $permalink Permalink.
	 * @param WP_Post $post      Post data.
	 *
	 * @return string
	 */
	public static function variation_post_link( $permalink, $post ) {
		if ( isset( $post->ID, $post->post_type ) && 'product_variation' === $post->post_type ) {
			$variation = wc_get_product( $post->ID );

			if ( $variation && $variation->get_parent_id() ) {
				return $variation->get_permalink();
			}
		}
		return $permalink;
	}

	/**
	 * Sync products queued to sync.
	 *
	 * @return void
	 */
	public static function do_deferred_product_sync() {
		global $wc_deferred_product_sync;

		// Syncing a product may defer more products (e.g. from hooks fired while saving it),
		// so the queue is drained in rounds, syncing each product at most once.
		$processed = array();
		while ( ! empty( $wc_deferred_product_sync ) ) {
			$product_ids              = array_diff( wp_parse_id_list( $wc_deferred_product_sync ), $processed );
			$wc_deferred_product_sync = array();

			foreach ( $product_ids as $product_id ) {
				self::deferred_product_sync( $product_id );
			}

			$processed = array_merge( $processed, $product_ids );
		}
	}

	/**
	 * Sync a product.
	 *
	 * @param int $product_id Product ID.
	 *
	 * @return void
	 */
	public static function deferred_product_sync( $product_id ) {
		$product = wc_get_product( $product_id );

		if ( is_callable( array( $product, 'sync' ) ) ) {
			$product->sync( $product );
		}
	}

	/**
	 * When a post status changes.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post data.
	 *
	 * @return void
	 */
	public static function transition_post_status( $new_status, $old_status, $post ) {
		if ( ( ProductStatus::PUBLISH === $new_status || ProductStatus::PUBLISH === $old_status ) && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			self::delete_product_query_transients();
		}

		if ( ProductStatus::PUBLISH === $new_status && ProductStatus::PUBLISH !== $old_status && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			/**
			 * Fires when a product or product variation transitions to published status.
			 *
			 * @since 10.8.0
			 * @param int $product_id The product or variation ID.
			 */
			do_action( 'woocommerce_product_published', $post->ID );
		}
	}

	/**
	 * Delete product view transients when needed e.g. when post status changes, or visibility/stock status is modified.
	 *
	 * @return void
	 */
	public static function delete_product_query_transients() {
		WC_Cache_Helper::get_transient_version( 'product_query', true );
	}

	/**
	 * Invalidate the cached products last modified timestamp when a product post cache is cleaned.
	 *
	 * This does not use wp_cache_set_last_changed() because the cached value is exposed to
	 * clients via the Last-Modified HTTP header for collection cache invalidation. WordPress
	 * core's last_changed pattern auto-seeds with the current time on cache miss, which is
	 * acceptable for opaque cache-key salts but would force all clients to unnecessarily
	 * invalidate their local caches. Instead, invalidating the cache here allows the read side
	 * in ProductQuery::get_last_modified() to fall back to the DB and re-seed with the real
	 * last modification time.
	 *
	 * @since 10.6.0
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public static function invalidate_products_last_modified( $post_id, $post ): void {
		if ( $post instanceof WP_Post && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			wp_cache_delete( 'last_modified', 'wc_products' );
		}
	}

	/**
	 * Invalidates cache entries related to fetching block templates from DB. Please reference to
	 * `Utils\BlockTemplateUtils::get_block_templates_from_db` for further details.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 *
	 * @internal
	 * @since 10.7.0
	 *
	 * @return void
	 */
	public static function invalidate_db_block_templates_cache( $post_id, $post ): void {
		if ( $post instanceof \WP_Post && in_array( $post->post_type, array( 'wp_template_part', 'wp_template' ), true ) ) {
			wp_cache_delete( $post->post_type . '-ids', 'woocommerce_blocks' );
		}
	}

	/**
	 * Handle type changes.
	 *
	 * @since 3.0.0
	 *
	 * @param WC_Product $product Product data.
	 * @param string     $from    Origin type.
	 * @param string     $to      New type.
	 *
	 * @return void
	 */
	public static function product_type_changed( $product, $from, $to ) {
		// Decide by class, so a type that extends WC_Product_Variable under its own name loses its variations too.
		$from_variable = is_a( WC_Product_Factory::get_product_classname( $product->get_id(), $from ), WC_Product_Variable::class, true );
		$should_delete = $from_variable && ! $product instanceof WC_Product_Variable;

		/**
		 * Filter to prevent variations from being deleted while switching from a variable product type to a variable product type.
		 *
		 * @since 5.0.0
		 *
		 * @param bool       $should_delete A boolean value of true will delete the variations.
		 * @param WC_Product $product Product data.
		 * @param string     $from    Origin type.
		 * @param string     $to      New type.
		 */
		if ( apply_filters( 'woocommerce_delete_variations_on_product_type_change', $should_delete, $product, $from, $to ) ) {
			// If the product is no longer variable, we should ensure all variations are removed.
			$data_store = WC_Data_Store::load( 'product-variable' );
			$data_store->delete_variations( $product->get_id(), true );
		}
	}

	/**
	 * When editing a term, check for product attributes.
	 *
	 * @param  int    $term_id  Term ID.
	 * @param  int    $tt_id    Term taxonomy ID.
	 * @param  string $taxonomy Taxonomy slug.
	 *
	 * @return void
	 */
	public static function edit_term( $term_id, $tt_id, $taxonomy ) {
		if ( strpos( $taxonomy, 'pa_' ) === 0 ) {
			self::$editing_term = get_term_by( 'id', $term_id, $taxonomy );
		} else {
			self::$editing_term = null;
		}
	}

	/**
	 * When a term is edited, check for product attributes and update variations.
	 *
	 * @param  int    $term_id  Term ID.
	 * @param  int    $tt_id    Term taxonomy ID.
	 * @param  string $taxonomy Taxonomy slug.
	 *
	 * @return void
	 */
	public static function edited_term( $term_id, $tt_id, $taxonomy ) {
		if ( ! is_null( self::$editing_term ) && strpos( $taxonomy, 'pa_' ) === 0 ) {
			$edited_term = get_term_by( 'id', $term_id, $taxonomy );

			if ( $edited_term->slug !== self::$editing_term->slug ) {
				global $wpdb;

				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = %s AND meta_value = %s;", $edited_term->slug, 'attribute_' . sanitize_title( $taxonomy ), self::$editing_term->slug ) );

				// Edit the decoded array, not the serialized text: a text replace also hits matching text inside other values and breaks their lengths.
				$old_slug = self::$editing_term->slug;
				$meta_ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = '_default_attributes' AND meta_value LIKE %s",
						'%' . $wpdb->esc_like( serialize( $taxonomy ) . serialize( $old_slug ) ) . '%' // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Matches the stored serialized form.
					)
				);

				foreach ( array_chunk( array_map( 'absint', $meta_ids ), 500 ) as $chunk ) {
					$rows     = $wpdb->get_results( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_id IN (" . implode( ',', $chunk ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- IDs are absint'd.
					$updates  = array();
					$post_ids = array();

					foreach ( $rows as $row ) {
						$default_attributes = @unserialize( trim( $row->meta_value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Same as maybe_unserialize(), without objects.

						// WooCommerce only stores strings here; leave rows holding anything else alone.
						if ( ! is_array( $default_attributes ) || array_filter( $default_attributes, 'is_scalar' ) !== $default_attributes || ( $default_attributes[ $taxonomy ] ?? null ) !== $old_slug ) {
							continue;
						}

						$default_attributes[ $taxonomy ] = $edited_term->slug;

						$updates[ (int) $row->meta_id ] = array(
							'old_value' => $row->meta_value,
							'new_value' => serialize( $default_attributes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Stored in the same format WordPress uses.
						);
						$post_ids[]                     = (int) $row->post_id;
					}

					if ( ! $updates ) {
						continue;
					}

					$updated = self::update_post_meta_batch( $updates );

					if ( false === $updated ) {
						wc_get_logger()->error(
							sprintf( 'Could not update the default attributes of products %1$s after a %2$s term was renamed: %3$s', implode( ', ', array_unique( $post_ids ) ), $taxonomy, $wpdb->last_error ),
							array( 'source' => 'product-attributes' )
						);
					}

					wp_cache_delete_multiple( array_unique( $post_ids ), 'post_meta' );
				}
			}
		} else {
			self::$editing_term = null;
		}
	}

	/**
	 * Update post metadata in one query, preserving concurrent edits.
	 *
	 * Each CASE branch assigns a replacement only when the row still holds its original value, compared under the column's collation; ELSE keeps newer values.
	 * Writes bypass metadata hooks. The caller must invalidate the affected post meta caches.
	 *
	 * @param array<int, array{old_value: string, new_value: string}> $updates Original and replacement stored values, keyed by metadata ID.
	 * @return bool Whether the query succeeded.
	 */
	private static function update_post_meta_batch( array $updates ): bool {
		global $wpdb;

		if ( ! $updates ) {
			return true;
		}

		$cases = array();
		foreach ( $updates as $meta_id => $values ) {
			$cases[ (int) $meta_id ] = $wpdb->prepare(
				'WHEN meta_id = %d AND meta_value = %s THEN %s',
				$meta_id,
				$values['old_value'],
				$values['new_value']
			);
		}

		return false !== $wpdb->query( "UPDATE {$wpdb->postmeta} SET meta_value = CASE " . implode( ' ', $cases ) . ' ELSE meta_value END WHERE meta_id IN (' . implode( ',', array_keys( $cases ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built from prepared fragments and integer IDs.
	}

	/**
	 * Ensure floats are correctly converted to strings based on PHP locale.
	 *
	 * @param  null   $check      Whether to allow updating metadata for the given type.
	 * @param  int    $object_id  Object ID.
	 * @param  string $meta_key   Meta key.
	 * @param  mixed  $meta_value Meta value. Must be serializable if non-scalar.
	 * @param  mixed  $prev_value If specified, only update existing metadata entries with the specified value. Otherwise, update all entries.
	 * @return null|bool
	 */
	public static function update_order_item_metadata( $check, $object_id, $meta_key, $meta_value, $prev_value ) {
		if ( ! empty( $meta_value ) && is_float( $meta_value ) ) {

			// Convert float to string.
			$meta_value = wc_float_to_string( $meta_value );

			// Update meta value with new string.
			update_metadata( 'order_item', $object_id, $meta_key, $meta_value, $prev_value );

			return true;
		}
		return $check;
	}

	/**
	 * Ensure floats are correctly converted to strings based on PHP locale.
	 *
	 * @param  null   $check      Whether to allow updating metadata for the given type.
	 * @param  int    $object_id  Object ID.
	 * @param  string $meta_key   Meta key.
	 * @param  mixed  $meta_value Meta value. Must be serializable if non-scalar.
	 * @param  mixed  $prev_value If specified, only update existing metadata entries with the specified value. Otherwise, update all entries.
	 * @return null|bool
	 */
	public static function update_post_metadata( $check, $object_id, $meta_key, $meta_value, $prev_value ) {
		// Delete product cache if someone uses meta directly.
		if ( in_array( get_post_type( $object_id ), array( 'product', 'product_variation' ), true ) ) {
			wp_cache_delete( 'product-' . $object_id, 'products' );
		}

		if ( ! empty( $meta_value ) && is_float( $meta_value ) && ! registered_meta_key_exists( 'post', $meta_key ) && in_array( get_post_type( $object_id ), array_merge( wc_get_order_types(), array( 'shop_coupon', 'product', 'product_variation' ) ), true ) ) {

			// Convert float to string.
			$meta_value = wc_float_to_string( $meta_value );

			// Update meta value with new string.
			update_metadata( 'post', $object_id, $meta_key, $meta_value, $prev_value );

			return true;
		}
		return $check;
	}

	/**
	 * Forces the order posts to have a title in a certain format (containing the date).
	 * Forces certain product data based on the product's type, e.g. grouped products cannot have a parent.
	 *
	 * @param array $data An array of slashed post data.
	 * @return array
	 */
	public static function wp_insert_post_data( $data ) {
		if ( 'shop_order' === $data['post_type'] && isset( $data['post_date'] ) ) {
			$order_title = 'Order';
			if ( $data['post_date'] ) {
				$order_title .= ' &ndash; ' . date_i18n( 'F j, Y @ h:i A', strtotime( $data['post_date'] ) );
			}
			$data['post_title'] = $order_title;
		} elseif ( 'product' === $data['post_type'] && isset( $_POST['product-type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Cleaned input selects known product types only.
			$product_type = wc_clean( wp_unslash( $_POST['product-type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Cleaned input selects known product types only.
			switch ( $product_type ) {
				case ProductType::GROUPED:
				case ProductType::VARIABLE:
					$data['post_parent'] = 0;
					break;
			}
		} elseif ( 'product' === $data['post_type'] && ProductStatus::AUTO_DRAFT === $data['post_status'] ) {
			$data['post_title'] = 'AUTO-DRAFT';
		}

		return $data;
	}

	/**
	 * Saves a coupon as a draft instead of publishing it when its code is left empty on the coupon edit screen.
	 *
	 * @since 11.4.0
	 * @param array $data    An array of slashed post data.
	 * @param array $postarr An array of sanitized, but otherwise unmodified post data.
	 * @return array
	 */
	public static function save_edited_coupon_without_code_as_draft( $data, $postarr ) {
		if (
			! is_array( $data )
			|| ! is_array( $postarr )
			|| 'shop_coupon' !== ( $data['post_type'] ?? '' )
			|| ! in_array( $data['post_status'] ?? '', array( 'publish', 'future', 'private' ), true )
			|| '' !== trim( wc_format_coupon_code( wp_unslash( (string) ( $data['post_title'] ?? '' ) ) ) )
		) {
			return $data;
		}

		// Only the coupon submitted from the edit screen, not other coupons saved during the same request.
		$edited_post_id = isset( $_POST['post_ID'] ) ? absint( wp_unslash( $_POST['post_ID'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce is verified below.
		if (
			0 === $edited_post_id
			|| absint( $postarr['ID'] ?? 0 ) !== $edited_post_id
			|| empty( $_POST['woocommerce_meta_nonce'] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' )
		) {
			return $data;
		}

		$data['post_status'] = 'draft';

		return $data;
	}

	/**
	 * Sanitize coupon codes with wc_sanitize_coupon_code() when coupons are saved, so they're stored the same way for every user.
	 *
	 * Uses the title passed to wp_insert_post(), because WordPress has already run kses on `$data` for some users.
	 *
	 * @since 11.3.0
	 * @internal
	 *
	 * @param array $data                An array of slashed, sanitized post data.
	 * @param array $postarr             An array of sanitized post data.
	 * @param array $unsanitized_postarr An array of slashed post data as passed to wp_insert_post().
	 * @return array
	 */
	public static function sanitize_coupon_code_on_save( $data, $postarr, $unsanitized_postarr ) {
		global $wpdb;

		if ( ! is_array( $data ) || 'shop_coupon' !== ( $data['post_type'] ?? '' ) ) {
			return $data;
		}

		$title = wc_sanitize_coupon_code( wp_unslash( $unsanitized_postarr['post_title'] ?? $data['post_title'] ) );

		// Like wp_insert_post(), encode emoji when the column can't store them.
		if ( in_array( $wpdb->get_col_charset( $wpdb->posts, 'post_title' ), array( 'utf8', 'utf8mb3' ), true ) ) {
			$title = wp_encode_emoji( $title );
		}

		$data['post_title'] = wp_slash( $title );

		return $data;
	}

	/**
	 * Decode coupon codes for the title field on the coupon edit screen.
	 *
	 * WordPress encodes titles again for editing, so the field would otherwise show `&amp;` instead of `&`.
	 *
	 * @since 11.3.0
	 * @internal
	 *
	 * @param string $title   Post title.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	public static function decode_coupon_code_for_editing( $title, $post_id ) {
		if ( ! is_string( $title ) || 'shop_coupon' !== get_post_type( $post_id ) ) {
			return $title;
		}

		return html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, get_bloginfo( 'charset' ) );
	}

	/**
	 * Change embed data for certain post types.
	 *
	 * @since 3.2.0
	 * @param array   $data The response data.
	 * @param WP_Post $post The post object.
	 * @return array
	 */
	public static function filter_oembed_response_data( $data, $post ) {
		if ( in_array( $post->post_type, array( 'shop_order', 'shop_coupon' ), true ) ) {
			return array();
		}
		return $data;
	}

	/**
	 * Removes variations etc. belonging to a deleted post, and clears transients.
	 *
	 * @internal Use the delete_post function instead.
	 * @since 9.8.0
	 *
	 * @param mixed $id ID of post being deleted.
	 *
	 * @return void
	 */
	public static function delete_post_data( $id ) {
		$container = wc_get_container();

		$post_type = self::get_post_type( $id );
		switch ( $post_type ) {
			case 'product':
				$data_store = WC_Data_Store::load( 'product-variable' );
				$data_store->delete_variations( $id, true );
				$data_store->delete_from_lookup_table( $id, 'wc_product_meta_lookup' );
				$container->get( ProductAttributesLookupDataStore::class )->on_product_deleted( $id );
				WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );

				$parent_id = wp_get_post_parent_id( $id );
				if ( $parent_id ) {
					wc_delete_product_transients( $parent_id );
				}

				break;
			case 'product_variation':
				$data_store = WC_Data_Store::load( 'product' );
				$data_store->delete_from_lookup_table( $id, 'wc_product_meta_lookup' );
				wc_delete_product_transients( wp_get_post_parent_id( $id ) );
				$container->get( ProductAttributesLookupDataStore::class )->on_product_deleted( $id );
				WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );

				break;
			case 'shop_order':
			case DataSynchronizer::PLACEHOLDER_ORDER_POST_TYPE:
				global $wpdb;

				$refunds = $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type = 'shop_order_refund' AND post_parent = %d", $id ) );

				if ( ! is_null( $refunds ) ) {
					foreach ( $refunds as $refund ) {
						wp_delete_post( $refund->ID, true );
					}
				}
				break;
		}
	}

	/**
	 * Removes variations etc. belonging to a deleted post, and clears transients, if the user has permission.
	 *
	 * @param mixed $id ID of post being deleted.
	 *
	 * @return void
	 */
	public static function delete_post( $id ) {
		$container = wc_get_container();
		if ( ! $container->get( LegacyProxy::class )->call_function( 'current_user_can', 'delete_posts' ) || ! $id ) {
			return;
		}

		self::delete_post_data( $id );
	}

	/**
	 * Trash post.
	 *
	 * @param mixed $id Post ID.
	 *
	 * @return void
	 */
	public static function trash_post( $id ) {
		if ( ! $id ) {
			return;
		}

		$post_type = self::get_post_type( $id );

		// If this is an order, trash any refunds too.
		if ( in_array( $post_type, wc_get_order_types( 'order-count' ), true ) ) {
			global $wpdb;

			$refunds = $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type = 'shop_order_refund' AND post_parent = %d", $id ) );

			foreach ( $refunds as $refund ) {
				$wpdb->update( $wpdb->posts, array( 'post_status' => OrderStatus::TRASH ), array( 'ID' => $refund->ID ) );
			}

			wc_delete_shop_order_transients( $id );

			// If this is a product, trash children variations.
		} elseif ( 'product' === $post_type ) {
			$data_store = WC_Data_Store::load( 'product-variable' );
			$data_store->delete_variations( $id, false );
			wc_get_container()->get( ProductAttributesLookupDataStore::class )->on_product_deleted( $id );
		} elseif ( 'product_variation' === $post_type ) {
			wc_get_container()->get( ProductAttributesLookupDataStore::class )->on_product_deleted( $id );
		}
	}

	/**
	 * Untrash post.
	 *
	 * @param mixed $id Post ID.
	 *
	 * @return void
	 */
	public static function untrash_post( $id ) {
		if ( ! $id ) {
			return;
		}

		$post_type = self::get_post_type( $id );

		if ( in_array( $post_type, wc_get_order_types( 'order-count' ), true ) ) {
			global $wpdb;

			$refunds = $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type = 'shop_order_refund' AND post_parent = %d", $id ) );

			foreach ( $refunds as $refund ) {
				$wpdb->update( $wpdb->posts, array( 'post_status' => OrderInternalStatus::COMPLETED ), array( 'ID' => $refund->ID ) );
			}

			wc_delete_shop_order_transients( $id );

		} elseif ( 'product' === $post_type ) {
			$data_store = WC_Data_Store::load( 'product-variable' );
			$data_store->untrash_variations( $id );

			wc_product_force_unique_sku( $id );
			self::clear_global_unique_id_if_necessary( $id );

			wc_get_container()->get( ProductAttributesLookupDataStore::class )->on_product_changed( $id );
		} elseif ( 'product_variation' === $post_type ) {
			wc_get_container()->get( ProductAttributesLookupDataStore::class )->on_product_changed( $id );
		}
	}

	/**
	 * Clear global unique id if it's not unique.
	 *
	 * @param mixed $id Post ID.
	 *
	 * @return void
	 */
	private static function clear_global_unique_id_if_necessary( $id ) {
		$product = wc_get_product( $id );
		if ( $product && ! wc_product_has_global_unique_id( $id, $product->get_global_unique_id() ) ) {
			$product->set_global_unique_id( '' );
			$product->save();
		}
	}

	/**
	 * Get the post type for a given post.
	 *
	 * @param int $id The post id.
	 * @return string The post type.
	 */
	private static function get_post_type( $id ) {
		return wc_get_container()->get( LegacyProxy::class )->call_function( 'get_post_type', $id );
	}

	/**
	 * Before deleting an order, do some cleanup.
	 *
	 * @since 3.2.0
	 * @param int $order_id Order ID.
	 *
	 * @return void
	 */
	public static function before_delete_order( $order_id ) {
		if ( OrderUtil::is_order( $order_id, wc_get_order_types() ) ) {
			// Clean up user.
			$order = wc_get_order( $order_id );

			// Check for `get_customer_id`, since this may be e.g. a refund order (which doesn't implement it).
			$customer_id = is_callable( array( $order, 'get_customer_id' ) ) ? $order->get_customer_id() : 0;

			if ( $customer_id > 0 && 'shop_order' === $order->get_type() ) {
				$customer    = new WC_Customer( $customer_id );
				$order_count = $customer->get_order_count();
				$order_count --;

				if ( 0 === $order_count ) {
					$customer->set_is_paying_customer( false );
					$customer->save();
				}

				// Delete order count and last order meta.
				delete_user_meta( $customer_id, '_order_count' );
				delete_user_meta( $customer_id, '_last_order' );
			}

			// Clean up items.
			self::delete_order_items( $order_id );
			self::delete_order_downloadable_permissions( $order_id );
		}
	}

	/**
	 * Remove item meta on permanent deletion.
	 *
	 * @param int $postid Post ID.
	 *
	 * @return void
	 */
	public static function delete_order_items( $postid ) {
		global $wpdb;

		if ( OrderUtil::is_order( $postid, wc_get_order_types() ) ) {
			do_action( 'woocommerce_delete_order_items', $postid );

			$wpdb->query(
				$wpdb->prepare(
					"
				DELETE {$wpdb->prefix}woocommerce_order_items, {$wpdb->prefix}woocommerce_order_itemmeta
				FROM {$wpdb->prefix}woocommerce_order_items
				JOIN {$wpdb->prefix}woocommerce_order_itemmeta ON {$wpdb->prefix}woocommerce_order_items.order_item_id = {$wpdb->prefix}woocommerce_order_itemmeta.order_item_id
				WHERE {$wpdb->prefix}woocommerce_order_items.order_id = %d;
					",
					$postid
				)
			);

			do_action( 'woocommerce_deleted_order_items', $postid );
		}
	}

	/**
	 * Remove downloadable permissions on permanent order deletion.
	 *
	 * @param int $postid Post ID.
	 *
	 * @return void
	 */
	public static function delete_order_downloadable_permissions( $postid ) {
		if ( OrderUtil::is_order( $postid, wc_get_order_types() ) ) {
			do_action( 'woocommerce_delete_order_downloadable_permissions', $postid );

			$data_store = WC_Data_Store::load( 'customer-download' );
			$data_store->delete_by_order_id( $postid );

			do_action( 'woocommerce_deleted_order_downloadable_permissions', $postid );
		}
	}

	/**
	 * Flush meta cache for CRUD objects on direct update.
	 *
	 * @param  int    $meta_id    Meta ID.
	 * @param  int    $object_id  Object ID.
	 * @param  string $meta_key   Meta key.
	 * @param  mixed  $meta_value Meta value.
	 *
	 * @return void
	 */
	public static function flush_object_meta_cache( $meta_id, $object_id, $meta_key, $meta_value ) {
		WC_Cache_Helper::invalidate_cache_group( 'object_' . $object_id );
	}

	/**
	 * Ensure default category gets set.
	 *
	 * @since 3.3.0
	 * @param int    $object_id Product ID.
	 * @param array  $terms     Terms array.
	 * @param array  $tt_ids    Term ids array.
	 * @param string $taxonomy  Taxonomy name.
	 * @param bool   $append    Are we appending or setting terms.
	 *
	 * @return void
	 */
	public static function force_default_term( $object_id, $terms, $tt_ids, $taxonomy, $append ) {
		if ( ! $append && 'product_cat' === $taxonomy && empty( $tt_ids ) && 'product' === get_post_type( $object_id ) ) {
			$default_term = absint( get_option( 'default_product_cat', 0 ) );
			$tt_ids       = array_map( 'absint', $tt_ids );

			if ( $default_term && ! in_array( $default_term, $tt_ids, true ) ) {
				wp_set_post_terms( $object_id, array( $default_term ), 'product_cat', true );
			}
		}
	}

	/**
	 * Recounts product terms when product visibility changes affect catalog display.
	 *
	 * @param int    $object_id   The object ID.
	 * @param array  $terms       An array of object terms.
	 * @param array  $tt_ids      An array of term taxonomy IDs.
	 * @param string $taxonomy    Taxonomy slug.
	 * @param bool   $append      Whether to append new terms to the old terms.
	 * @param array  $old_tt_ids  The old array of term taxonomy IDs.
	 *
	 * @since 10.4.0
	 * @deprecated 11.2.0 Product term-count consistency is now handled by the TermCount service.
	 *
	 * @return void
	 */
	public static function recount_terms_for_product_visibility_change( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		wc_deprecated_function( __FUNCTION__, '11.2.0' );

		if ( 'product_visibility' !== $taxonomy ) {
			return;
		}

		if ( $append ) {
			$modified_tt_ids = $tt_ids;
		} else {
			$modified_tt_ids = array_merge( array_diff( $tt_ids, $old_tt_ids ), array_diff( $old_tt_ids, $tt_ids ) );
		}

		if ( empty( $modified_tt_ids ) ) {
			return;
		}

		// Despite the name, wc_get_product_visibility_term_ids() actually returns an associative array with term_taxonomy_ids.
		$visibility_tt_ids = wc_get_product_visibility_term_ids();

		$tt_ids_modifying_term_counts = array();
		if ( ! empty( $visibility_tt_ids['exclude-from-catalog'] ) ) {
			$tt_ids_modifying_term_counts[] = $visibility_tt_ids['exclude-from-catalog'];
		}

		if ( ! empty( $visibility_tt_ids['outofstock'] ) && 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
			$tt_ids_modifying_term_counts[] = $visibility_tt_ids['outofstock'];
		}

		if ( ! empty( array_intersect( $modified_tt_ids, $tt_ids_modifying_term_counts ) ) ) {
			_wc_recount_terms_by_product( $object_id );
		}
	}

	/**
	 * Ensure statuses are correctly reassigned when restoring orders and products.
	 *
	 * @param string $new_status      The new status of the post being restored.
	 * @param int    $post_id         The ID of the post being restored.
	 * @param string $previous_status The status of the post at the point where it was trashed.
	 * @return string
	 */
	public static function wp_untrash_post_status( $new_status, $post_id, $previous_status ) {
		$post_types = array( 'shop_order', 'shop_coupon', 'product', 'product_variation' );

		if ( in_array( get_post_type( $post_id ), $post_types, true ) ) {
			$new_status = $previous_status;
		}

		return $new_status;
	}

	/**
	 * When setting stock level, ensure the stock status is kept in sync.
	 *
	 * @param  int    $meta_id    Meta ID.
	 * @param  int    $object_id  Object ID.
	 * @param  string $meta_key   Meta key.
	 * @param  mixed  $meta_value Meta value.
	 * @deprecated    3.3
	 *
	 * @return void
	 */
	public static function sync_product_stock_status( $meta_id, $object_id, $meta_key, $meta_value ) {}

	/**
	 * Update changed downloads.
	 *
	 * @deprecated  3.3.0 No action is necessary on changes to download paths since download_id is no longer based on file hash.
	 * @param int   $product_id   Product ID.
	 * @param int   $variation_id Variation ID. Optional product variation identifier.
	 * @param array $downloads    Newly set files.
	 *
	 * @return void
	 */
	public static function process_product_file_download_paths( $product_id, $variation_id, $downloads ) {
		wc_deprecated_function( __FUNCTION__, '3.3' );
	}

	/**
	 * Delete transients when terms are set.
	 *
	 * @deprecated   3.6
	 * @param int    $object_id  Object ID.
	 * @param mixed  $terms      An array of object terms.
	 * @param array  $tt_ids     An array of term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy slug.
	 * @param mixed  $append     Whether to append new terms to the old terms.
	 * @param array  $old_tt_ids Old array of term taxonomy IDs.
	 *
	 * @return void
	 */
	public static function set_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		if ( in_array( get_post_type( $object_id ), array( 'product', 'product_variation' ), true ) ) {
			self::delete_product_query_transients();
		}
	}

	/**
	 * Regenerates attribute summaries for a list of variations.
	 *
	 * @since 10.2.0
	 * @param array $variation_ids Array of variation IDs.
	 *
	 * @return void
	 */
	private static function regenerate_variation_summaries( $variation_ids ) {
		if ( empty( $variation_ids ) ) {
			return;
		}

		$variation_ids = array_unique( array_filter( array_map( 'intval', $variation_ids ) ) );

		foreach ( $variation_ids as $variation_id ) {
			self::regenerate_variation_attribute_summary( $variation_id );
		}
	}

	/**
	 * Regenerates the attribute summary for a single variation.
	 *
	 * @since 10.2.0
	 * @param int $variation_id Variation ID.
	 *
	 * @return void
	 */
	public static function regenerate_variation_attribute_summary( $variation_id ) {
		global $wpdb;

		$product = wc_get_product( $variation_id );
		if ( ! $product || ! $product->is_type( 'variation' ) ) {
			return;
		}

		$data_store = WC_Data_Store::load( 'product-variation' );
		if ( $data_store->has_callable( 'get_attribute_summary' ) ) {
			$new_summary     = $data_store->get_attribute_summary( $product );
			$current_excerpt = get_post_field( 'post_excerpt', $variation_id );
			if ( $new_summary === $current_excerpt ) {
				return;
			}

			/**
			* Update directly via $wpdb for performance: Avoid firing save_post hooks, loading full post objects,
			* and creating revisions. This is safe here as we're only updating post_excerpt.
			*/
			$wpdb->update(
				$wpdb->posts,
				array( 'post_excerpt' => $new_summary ),
				array( 'ID' => $variation_id )
			);
			clean_post_cache( $variation_id );
			/**
			* Fires after the attribute summary of a product variation has been updated.
			*
			* @since 10.2.0
			* @param int $variation_id The ID of the product variation.
			*/
			do_action( 'woocommerce_updated_product_attribute_summary', $variation_id );
		}
	}

	/**
	 * Gets the threshold for synchronous regeneration of variation summaries.
	 *
	 * @since 10.2.0
	 * @return int
	 */
	public static function get_variation_summaries_sync_threshold() {
		/**
		 * Filters the threshold for synchronous regeneration of variation attribute summaries.
		 * If the number of variations affected by an update is below this threshold, the summaries
		 * are regenerated synchronously. Otherwise, the regeneration is scheduled asynchronously.
		 *
		 * @since 10.2.0
		 * @param int $threshold The default threshold value (50).
		 * @return int The filtered threshold value.
		 */
		return absint( apply_filters( 'woocommerce_regenerate_variation_summaries_sync_threshold', 50 ) );
	}

	/**
	 * Handles updates to a global attribute by triggering variation summary regeneration.
	 *
	 * @since 10.2.0
	 * @param int    $attribute_id Attribute ID.
	 * @param string $attribute    Attribute name.
	 * @param string $old_slug     Old attribute slug.
	 *
	 * @return void
	 */
	public static function handle_global_attribute_updated( $attribute_id, $attribute, $old_slug ) {
		// We use this trigger for both updates and deletions of global attributes.
		// They pass different parameters to $old_slug - deleted attributes include the "pa_" prefix, while updated attributes do not.
		// Remove it if existing for consistency.
		if ( strpos( $old_slug, 'pa_' ) === 0 ) {
			$old_slug = substr( $old_slug, 3 );
		}
		$taxonomy  = 'pa_' . $old_slug;
		$threshold = self::get_variation_summaries_sync_threshold();
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$args = array(
			'post_type'      => 'product_variation',
			'post_status'    => 'any',
			'posts_per_page' => $threshold + 1,
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'     => 'attribute_' . $taxonomy,
					'compare' => 'EXISTS',
				),
			),
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query

		$variation_ids = get_posts( $args );

		if ( empty( $variation_ids ) ) {
			return;
		}

		if ( count( $variation_ids ) <= $threshold ) {
			// Update variation summaries that used this product attribute, but
			// wait until shutdown. This will allow WooC to carry out post_meta migrations
			// if the slug of the attribute changed.
			add_action(
				'shutdown',
				function () use ( $variation_ids ) {
					self::regenerate_variation_summaries( $variation_ids );
				}
			);
		} else {
			$new_slug     = ! empty( $attribute['attribute_name'] ) ? $attribute['attribute_name'] : $old_slug;
			$new_taxonomy = 'pa_' . $new_slug;

			self::schedule_variation_summary_regeneration(
				'wc_regenerate_attribute_variation_summaries',
				array( $new_taxonomy ),
				'Taxonomy: ' . $taxonomy . ', Attribute ID: ' . $attribute_id
			);
		}
	}

	/**
	 * Regenerates variation summaries for all variations using a specific attribute taxonomy.
	 *
	 * @since 10.2.0
	 * @param string $taxonomy Attribute taxonomy.
	 *
	 * @return void
	 */
	public static function regenerate_attribute_variation_summaries( $taxonomy ) {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$variation_ids = get_posts(
			array(
				'post_type'   => 'product_variation',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_query'  => array(
					array(
						'key'     => 'attribute_' . $taxonomy,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		self::regenerate_variation_summaries( $variation_ids );
	}

	/**
	 * Handles regeneration of variation summaries when a variable product's attributes are updated.
	 *
	 * @since 10.2.0
	 * @param WC_Product $product The variable product whose attributes were updated.
	 *
	 * @return void
	 */
	public static function on_product_attributes_updated( $product ) {
		if ( $product->is_type( 'variable' ) ) {
			global $wpdb;
			$threshold     = self::get_variation_summaries_sync_threshold();
			$variation_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT ID
					FROM {$wpdb->posts}
					WHERE post_parent = %d
					AND post_type = %s
					LIMIT %d
					",
					$product->get_id(),
					'product_variation',
					$threshold + 1
				)
			);

			if ( empty( $variation_ids ) ) {
				return;
			}

			if ( count( $variation_ids ) <= $threshold ) {
				// If the number of variations is below the threshold, regenerate summaries synchronously.
				$variation_ids = $product->get_children();
				self::regenerate_variation_summaries( $variation_ids );
			} else {
				self::schedule_variation_summary_regeneration(
					'wc_regenerate_product_variation_summaries',
					array( $product->get_id() ),
					'Product ID: ' . $product->get_id()
				);
			}
		}
	}

	/**
	 * Regenerates variation summaries for all variations of a variable product.
	 *
	 * @since 10.2.0
	 * @param int $product_id Variable product ID.
	 *
	 * @return void
	 */
	public static function regenerate_product_variation_summaries( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			return;
		}

		$variation_ids = $product->get_children();
		self::regenerate_variation_summaries( $variation_ids );
	}

	/**
	 * Hook called after a term is updated to handle updates for product variations.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 *
	 * @return void
	 */
	public static function handle_attribute_term_updated( $term_id, $tt_id, $taxonomy ) {
		if ( strpos( $taxonomy, 'pa_' ) !== 0 ) {
			return;
		}

		$new_term = get_term( $term_id, $taxonomy );
		if ( is_wp_error( $new_term ) || ! $new_term ) {
			return;
		}

		$meta_key = 'attribute_' . $taxonomy;
		global $wpdb;

		$threshold     = self::get_variation_summaries_sync_threshold();
		$variation_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.post_id
				FROM $wpdb->postmeta pm
				INNER JOIN $wpdb->posts p ON pm.post_id = p.ID
				WHERE pm.meta_key = %s
				AND pm.meta_value = %s
				AND p.post_type = 'product_variation'
				LIMIT %d
				",
				$meta_key,
				$new_term->slug,
				$threshold + 1
			)
		);
		if ( empty( $variation_ids ) ) {
			return;
		}

		if ( count( $variation_ids ) <= $threshold ) {
			// If the number of variations is below the threshold, regenerate summaries synchronously.
			self::regenerate_variation_summaries( $variation_ids );
		} else {
			self::schedule_variation_summary_regeneration(
				'wc_regenerate_term_variation_summaries',
				array( $taxonomy, $new_term->slug ),
				'Taxonomy: ' . $taxonomy . ', Term ID: ' . $term_id
			);
		}
	}

	/**
	 * Hook called after a term is deleted to handle updates for product variations.
	 *
	 * @param int     $term_id  Term ID.
	 * @param int     $tt_id    Term taxonomy ID.
	 * @param string  $taxonomy Taxonomy slug.
	 * @param WP_Term $deleted_term Copy of the already-deleted term.
	 *
	 * @return void
	 */
	public static function handle_attribute_term_deleted( $term_id, $tt_id, $taxonomy, $deleted_term ) {
		if ( strpos( $taxonomy, 'pa_' ) !== 0 ) {
			return;
		}

		$meta_key = 'attribute_' . $taxonomy;
		global $wpdb;
		$threshold     = self::get_variation_summaries_sync_threshold();
		$variation_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.post_id
				FROM $wpdb->postmeta pm
				INNER JOIN $wpdb->posts p ON pm.post_id = p.ID
				WHERE pm.meta_key = %s
				AND pm.meta_value = %s
				AND p.post_type = 'product_variation'
				LIMIT %d
				",
				$meta_key,
				$deleted_term->slug,
				$threshold + 1
			)
		);

		if ( empty( $variation_ids ) ) {
			return;
		}

		if ( count( $variation_ids ) <= $threshold ) {
			// If the number of variations is below the threshold, regenerate summaries synchronously.
			self::regenerate_variation_summaries( $variation_ids );
		} else {
			self::schedule_variation_summary_regeneration(
				'wc_regenerate_term_variation_summaries',
				array( $taxonomy, $deleted_term->slug ),
				'Taxonomy: ' . $taxonomy . ', Term ID: ' . $term_id
			);
		}
	}

	/**
	 * Schedule an asynchronous action to regenerate product variation summaries.
	 *
	 * This method uses the WooCommerce Action Scheduler to queue a single regeneration action
	 * for product variation summaries. It first checks whether an identical action with the
	 * given arguments is already scheduled to avoid duplicate jobs. If the Action Scheduler
	 * is not available, a warning is logged instead.
	 *
	 * @param string $action_name     The name/identifier of the scheduled action (hook name).
	 * @param array  $args            Arguments to pass to the scheduled action callback.
	 * @param string $warning_message Message to log when the Action Scheduler is unavailable.
	 * @param string $group           Optional. The Action Scheduler group to associate with
	 *                                the scheduled action. Default 'woocommerce'.
	 *
	 * @return void
	 */
	private static function schedule_variation_summary_regeneration( $action_name, $args, $warning_message, $group = 'woocommerce' ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			// Prevent duplicate scheduling of the action.
			$when = as_next_scheduled_action( $action_name, $args, $group );
			if ( ! $when ) {
				as_schedule_single_action( time() + 1, $action_name, $args, $group );
			}
		} else {
			wc_get_logger()->warning(
				'Action Scheduler unavailable for product variation summary regeneration. ' . $warning_message,
				array( 'source' => 'woocommerce-variations' )
			);
		}
	}

	/**
	 * Regenerates variation summaries for all variations using a specific term.
	 *
	 * @since 10.2.0
	 * @param string $taxonomy Taxonomy slug.
	 * @param string $term_slug Term slug.
	 *
	 * @return void
	 */
	public static function regenerate_term_variation_summaries( $taxonomy, $term_slug ) {
		global $wpdb;

		$variation_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
				WHERE pm.meta_key = %s
				AND pm.meta_value = %s
				AND p.post_type = %s",
				'attribute_' . $taxonomy,
				$term_slug,
				'product_variation'
			)
		);

		self::regenerate_variation_summaries( $variation_ids );
	}
}

WC_Post_Data::init();
