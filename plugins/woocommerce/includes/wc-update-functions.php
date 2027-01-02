<?php
/**
 * WooCommerce Updates
 *
 * Functions for updating data, used by the background updater. These functions must be included
 * in the list returned by WC_Install::get_db_update_callbacks.
 *
 * Please note that these functions are invoked when WooCommerce is updated from a previous version,
 * but NOT when WooCommerce is newly installed.
 *
 * Database schema changes must be incorporated to the SQL returned by WC_Install::get_schema, which is applied
 * via dbDelta at both install and update time. If any other kind of database change is required
 * at install time (e.g. populating tables), use the 'woocommerce_installed' hook.
 *
 * @package WooCommerce\Functions
 * @version 3.3.0
 */

defined( 'ABSPATH' ) || exit;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Admin\API\Reports\Cache as ReportsCache;
use Automattic\WooCommerce\Admin\API\Reports\Orders\DataStore as OrdersDataStore;
use Automattic\WooCommerce\Admin\Notes\Note;
use Automattic\WooCommerce\Admin\Notes\Notes;
use Automattic\WooCommerce\Database\Migrations\MigrationHelper;
use Automattic\WooCommerce\Enums\DefaultCustomerAddress;
use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\Admin\Marketing\MarketingSpecs;
use Automattic\WooCommerce\Internal\Admin\Notes\WooSubscriptionsNotes;
use Automattic\WooCommerce\Internal\AssignDefaultCategory;
use Automattic\WooCommerce\Internal\Caches\CouponCodeLookupInvalidator;
use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Internal\EmailEditor\WCTransactionalEmails\WCEmailPostsCleanup;
use Automattic\WooCommerce\Internal\EmailEditor\WCTransactionalEmails\WCEmailTemplateSyncBackfill;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\ProductAttributesLookup\DataRegenerator;
use Automattic\WooCommerce\Internal\ProductAttributesLookup\LookupDataStore;
use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register as Download_Directories;
use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Synchronize as Download_Directories_Sync;
use Automattic\WooCommerce\Internal\StockNotifications\StockNotifications;
use Automattic\WooCommerce\Internal\StockNotifications\Utilities\EmailNormalizer;
use Automattic\WooCommerce\Internal\Utilities\DatabaseUtil;
use Automattic\WooCommerce\Internal\VariationGallery\Telemetry as VariationGalleryTelemetry;
use Automattic\WooCommerce\Internal\Utilities\FilesystemUtil;
use Automattic\WooCommerce\Internal\Utilities\ProductUtil;
use Automattic\WooCommerce\Internal\VariationGallery\Package as VariationGalleryPackage;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Automattic\WooCommerce\Utilities\StringUtil;
use Automattic\WooCommerce\Blocks\InboxNotifications;
use Automattic\WooCommerce\Blocks\Options as BlockOptions;
use Automattic\WooCommerce\Blocks\Utils\BlockTemplateUtils;

/**
 * Update file paths for 2.0
 *
 * @return void
 */
function wc_update_200_file_paths() {
	global $wpdb;

	// Upgrade old style files paths to support multiple file paths.
	$existing_file_paths = $wpdb->get_results( "SELECT meta_value, meta_id, post_id FROM {$wpdb->postmeta} WHERE meta_key = '_file_path' AND meta_value != '';" );

	if ( $existing_file_paths ) {

		foreach ( $existing_file_paths as $existing_file_path ) {

			$old_file_path = trim( $existing_file_path->meta_value );

			if ( ! empty( $old_file_path ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				$file_paths = serialize( array( md5( $old_file_path ) => $old_file_path ) );

				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = '_file_paths', meta_value = %s WHERE meta_id = %d", $file_paths, $existing_file_path->meta_id ) );

				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}woocommerce_downloadable_product_permissions SET download_id = %s WHERE product_id = %d", md5( $old_file_path ), $existing_file_path->post_id ) );

			}
		}
	}
}

/**
 * Update permalinks for 2.0
 *
 * @return void
 */
function wc_update_200_permalinks() {
	// Setup default permalinks if shop page is defined.
	$permalinks   = get_option( 'woocommerce_permalinks' );
	$shop_page_id = wc_get_page_id( 'shop' );

	if ( empty( $permalinks ) && $shop_page_id > 0 ) {

		$base_slug = $shop_page_id > 0 && get_post( $shop_page_id ) ? get_page_uri( $shop_page_id ) : 'shop';

		$category_base = 'yes' === get_option( 'woocommerce_prepend_shop_page_to_urls' ) ? trailingslashit( $base_slug ) : '';
		$category_slug = get_option( 'woocommerce_product_category_slug' ) ? get_option( 'woocommerce_product_category_slug' ) : _x( 'product-category', 'slug', 'woocommerce' );
		$tag_slug      = get_option( 'woocommerce_product_tag_slug' ) ? get_option( 'woocommerce_product_tag_slug' ) : _x( 'product-tag', 'slug', 'woocommerce' );

		if ( 'yes' === get_option( 'woocommerce_prepend_shop_page_to_products' ) ) {
			$product_base = trailingslashit( $base_slug );
		} else {
			$product_slug = get_option( 'woocommerce_product_slug' );
			if ( false !== $product_slug && ! empty( $product_slug ) ) {
				$product_base = trailingslashit( $product_slug );
			} else {
				$product_base = trailingslashit( _x( 'product', 'slug', 'woocommerce' ) );
			}
		}

		if ( 'yes' === get_option( 'woocommerce_prepend_category_to_products' ) ) {
			$product_base .= trailingslashit( '%product_cat%' );
		}

		$permalinks = array(
			'product_base'   => untrailingslashit( $product_base ),
			'category_base'  => untrailingslashit( $category_base . $category_slug ),
			'attribute_base' => untrailingslashit( $category_base ),
			'tag_base'       => untrailingslashit( $category_base . $tag_slug ),
		);

		update_option( 'woocommerce_permalinks', $permalinks );
	}
}

/**
 * Update sub-category display options for 2.0
 *
 * @return void
 */
function wc_update_200_subcat_display() {
	// Update subcat display settings.
	if ( 'yes' === get_option( 'woocommerce_shop_show_subcategories' ) ) {
		if ( 'yes' === get_option( 'woocommerce_hide_products_when_showing_subcategories' ) ) {
			update_option( 'woocommerce_shop_page_display', 'subcategories' );
		} else {
			update_option( 'woocommerce_shop_page_display', 'both' );
		}
	}

	if ( 'yes' === get_option( 'woocommerce_show_subcategories' ) ) {
		if ( 'yes' === get_option( 'woocommerce_hide_products_when_showing_subcategories' ) ) {
			update_option( 'woocommerce_category_archive_display', 'subcategories' );
		} else {
			update_option( 'woocommerce_category_archive_display', 'both' );
		}
	}
}

/**
 * Update tax rates for 2.0
 *
 * @return void
 */
function wc_update_200_taxrates() {
	global $wpdb;

	// Update tax rates.
	$loop      = 0;
	$tax_rates = get_option( 'woocommerce_tax_rates' );

	if ( $tax_rates ) {
		foreach ( $tax_rates as $tax_rate ) {

			foreach ( $tax_rate['countries'] as $country => $states ) {

				$states = array_reverse( $states );

				foreach ( $states as $state ) {

					if ( '*' === $state ) {
						$state = '';
					}

					$wpdb->insert(
						$wpdb->prefix . 'woocommerce_tax_rates',
						array(
							'tax_rate_country'  => $country,
							'tax_rate_state'    => $state,
							'tax_rate'          => $tax_rate['rate'],
							'tax_rate_name'     => $tax_rate['label'],
							'tax_rate_priority' => 1,
							'tax_rate_compound' => ( 'yes' === $tax_rate['compound'] ) ? 1 : 0,
							'tax_rate_shipping' => ( 'yes' === $tax_rate['shipping'] ) ? 1 : 0,
							'tax_rate_order'    => $loop,
							'tax_rate_class'    => $tax_rate['class'],
						)
					);

					++$loop;
				}
			}
		}
	}

	$local_tax_rates = get_option( 'woocommerce_local_tax_rates' );

	if ( $local_tax_rates ) {
		foreach ( $local_tax_rates as $tax_rate ) {

			$location_type = ( 'postcode' === $tax_rate['location_type'] ) ? 'postcode' : 'city';

			if ( '*' === $tax_rate['state'] ) {
				$tax_rate['state'] = '';
			}

			$wpdb->insert(
				$wpdb->prefix . 'woocommerce_tax_rates',
				array(
					'tax_rate_country'  => $tax_rate['country'],
					'tax_rate_state'    => $tax_rate['state'],
					'tax_rate'          => $tax_rate['rate'],
					'tax_rate_name'     => $tax_rate['label'],
					'tax_rate_priority' => 2,
					'tax_rate_compound' => ( 'yes' === $tax_rate['compound'] ) ? 1 : 0,
					'tax_rate_shipping' => ( 'yes' === $tax_rate['shipping'] ) ? 1 : 0,
					'tax_rate_order'    => $loop,
					'tax_rate_class'    => $tax_rate['class'],
				)
			);

			$tax_rate_id = $wpdb->insert_id;

			if ( $tax_rate['locations'] ) {
				foreach ( $tax_rate['locations'] as $location ) {

					$wpdb->insert(
						$wpdb->prefix . 'woocommerce_tax_rate_locations',
						array(
							'location_code' => $location,
							'tax_rate_id'   => $tax_rate_id,
							'location_type' => $location_type,
						)
					);

				}
			}

			++$loop;
		}
	}

	update_option( 'woocommerce_tax_rates_backup', $tax_rates );
	update_option( 'woocommerce_local_tax_rates_backup', $local_tax_rates );
	delete_option( 'woocommerce_tax_rates' );
	delete_option( 'woocommerce_local_tax_rates' );
}

/**
 * Update order item line items for 2.0
 *
 * @return void
 */
function wc_update_200_line_items() {
	global $wpdb;

	// Now its time for the massive update to line items - move them to the new DB tables.
	// Reverse with UPDATE `wpwc_postmeta` SET meta_key = '_order_items' WHERE meta_key = '_order_items_old'.
	$order_item_rows = $wpdb->get_results(
		"SELECT meta_value, post_id FROM {$wpdb->postmeta} WHERE meta_key = '_order_items'"
	);

	foreach ( $order_item_rows as $order_item_row ) {

		$order_items = (array) maybe_unserialize( $order_item_row->meta_value );

		foreach ( $order_items as $order_item ) {

			if ( ! isset( $order_item['line_total'] ) && isset( $order_item['taxrate'] ) && isset( $order_item['cost'] ) ) {
				$order_item['line_tax']          = number_format( ( $order_item['cost'] * $order_item['qty'] ) * ( $order_item['taxrate'] / 100 ), 2, '.', '' );
				$order_item['line_total']        = $order_item['cost'] * $order_item['qty'];
				$order_item['line_subtotal_tax'] = $order_item['line_tax'];
				$order_item['line_subtotal']     = $order_item['line_total'];
			}

			$order_item['line_tax']          = isset( $order_item['line_tax'] ) ? $order_item['line_tax'] : 0;
			$order_item['line_total']        = isset( $order_item['line_total'] ) ? $order_item['line_total'] : 0;
			$order_item['line_subtotal_tax'] = isset( $order_item['line_subtotal_tax'] ) ? $order_item['line_subtotal_tax'] : 0;
			$order_item['line_subtotal']     = isset( $order_item['line_subtotal'] ) ? $order_item['line_subtotal'] : 0;

			$item_id = wc_add_order_item(
				$order_item_row->post_id,
				array(
					'order_item_name' => $order_item['name'],
					'order_item_type' => 'line_item',
				)
			);

			// Add line item meta.
			if ( $item_id ) {
				wc_add_order_item_meta( $item_id, '_qty', absint( $order_item['qty'] ) );
				wc_add_order_item_meta( $item_id, '_tax_class', $order_item['tax_class'] );
				wc_add_order_item_meta( $item_id, '_product_id', $order_item['id'] );
				wc_add_order_item_meta( $item_id, '_variation_id', $order_item['variation_id'] );
				wc_add_order_item_meta( $item_id, '_line_subtotal', wc_format_decimal( $order_item['line_subtotal'] ) );
				wc_add_order_item_meta( $item_id, '_line_subtotal_tax', wc_format_decimal( $order_item['line_subtotal_tax'] ) );
				wc_add_order_item_meta( $item_id, '_line_total', wc_format_decimal( $order_item['line_total'] ) );
				wc_add_order_item_meta( $item_id, '_line_tax', wc_format_decimal( $order_item['line_tax'] ) );

				$meta_rows = array();

				// Insert meta.
				if ( ! empty( $order_item['item_meta'] ) ) {
					foreach ( $order_item['item_meta'] as $key => $meta ) {
						// Backwards compatibility.
						if ( is_array( $meta ) && isset( $meta['meta_name'] ) ) {
							$meta_rows[] = '(' . $item_id . ',"' . esc_sql( $meta['meta_name'] ) . '","' . esc_sql( $meta['meta_value'] ) . '")';
						} else {
							$meta_rows[] = '(' . $item_id . ',"' . esc_sql( $key ) . '","' . esc_sql( $meta ) . '")';
						}
					}
				}

				// Insert meta rows at once.
				if ( count( $meta_rows ) > 0 ) {
					$wpdb->query(
						$wpdb->prepare(
							"INSERT INTO {$wpdb->prefix}woocommerce_order_itemmeta ( order_item_id, meta_key, meta_value )
							VALUES " . implode( ',', $meta_rows ) . ';', // @codingStandardsIgnoreLine
							$order_item_row->post_id
						)
					);
				}

				// Delete from DB (rename).
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->postmeta}
						SET meta_key = '_order_items_old'
						WHERE meta_key = '_order_items'
						AND post_id = %d",
						$order_item_row->post_id
					)
				);
			}

			unset( $meta_rows, $item_id, $order_item );
		}
	}

	// Do the same kind of update for order_taxes - move to lines.
	// Reverse with UPDATE `wpwc_postmeta` SET meta_key = '_order_taxes' WHERE meta_key = '_order_taxes_old'.
	$order_tax_rows = $wpdb->get_results(
		"SELECT meta_value, post_id FROM {$wpdb->postmeta}
		WHERE meta_key = '_order_taxes'"
	);

	foreach ( $order_tax_rows as $order_tax_row ) {

		$order_taxes = (array) maybe_unserialize( $order_tax_row->meta_value );

		if ( ! empty( $order_taxes ) ) {
			foreach ( $order_taxes as $order_tax ) {

				if ( ! isset( $order_tax['label'] ) || ! isset( $order_tax['cart_tax'] ) || ! isset( $order_tax['shipping_tax'] ) ) {
					continue;
				}

				$item_id = wc_add_order_item(
					$order_tax_row->post_id,
					array(
						'order_item_name' => $order_tax['label'],
						'order_item_type' => 'tax',
					)
				);

				// Add line item meta.
				if ( $item_id ) {
					wc_add_order_item_meta( $item_id, 'compound', absint( isset( $order_tax['compound'] ) ? $order_tax['compound'] : 0 ) );
					wc_add_order_item_meta( $item_id, 'tax_amount', wc_clean( $order_tax['cart_tax'] ) );
					wc_add_order_item_meta( $item_id, 'shipping_tax_amount', wc_clean( $order_tax['shipping_tax'] ) );
				}

				// Delete from DB (rename).
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->postmeta}
						SET meta_key = '_order_taxes_old'
						WHERE meta_key = '_order_taxes'
						AND post_id = %d",
						$order_tax_row->post_id
					)
				);
			}
		}
	}
}

/**
 * Update image settings for 2.0
 *
 * @return void
 */
function wc_update_200_images() {
	// Grab the pre 2.0 Image options and use to populate the new image options settings,
	// cleaning up afterwards like nice people do.
	foreach ( array( 'catalog', 'single', 'thumbnail' ) as $value ) {

		$old_settings = array_filter(
			array(
				'width'  => get_option( 'woocommerce_' . $value . '_image_width' ),
				'height' => get_option( 'woocommerce_' . $value . '_image_height' ),
				'crop'   => get_option( 'woocommerce_' . $value . '_image_crop' ),
			)
		);

		if ( ! empty( $old_settings ) && update_option( 'shop_' . $value . '_image_size', $old_settings ) ) {

			delete_option( 'woocommerce_' . $value . '_image_width' );
			delete_option( 'woocommerce_' . $value . '_image_height' );
			delete_option( 'woocommerce_' . $value . '_image_crop' );

		}
	}
}

/**
 * Update DB version for 2.0
 *
 * @return void
 */
function wc_update_200_db_version() {
	WC_Install::update_db_version( '2.0.0' );
}

/**
 * Update Brazilian States for 2.0.9
 *
 * @return void
 */
function wc_update_209_brazillian_state() {
	global $wpdb;

	// phpcs:disable WordPress.DB.SlowDBQuery

	// Update Brazilian state codes.
	$wpdb->update(
		$wpdb->postmeta,
		array(
			'meta_value' => 'BA',
		),
		array(
			'meta_key'   => '_billing_state',
			'meta_value' => 'BH',
		)
	);
	$wpdb->update(
		$wpdb->postmeta,
		array(
			'meta_value' => 'BA',
		),
		array(
			'meta_key'   => '_shipping_state',
			'meta_value' => 'BH',
		)
	);
	$wpdb->update(
		$wpdb->usermeta,
		array(
			'meta_value' => 'BA',
		),
		array(
			'meta_key'   => 'billing_state',
			'meta_value' => 'BH',
		)
	);
	$wpdb->update(
		$wpdb->usermeta,
		array(
			'meta_value' => 'BA',
		),
		array(
			'meta_key'   => 'shipping_state',
			'meta_value' => 'BH',
		)
	);

	// phpcs:enable WordPress.DB.SlowDBQuery
}

/**
 * Update DB version for 2.0.9
 *
 * @return void
 */
function wc_update_209_db_version() {
	WC_Install::update_db_version( '2.0.9' );
}

/**
 * Remove pages for 2.1
 *
 * @return void
 */
function wc_update_210_remove_pages() {
	// Pages no longer used.
	wp_trash_post( get_option( 'woocommerce_pay_page_id' ) );
	wp_trash_post( get_option( 'woocommerce_thanks_page_id' ) );
	wp_trash_post( get_option( 'woocommerce_view_order_page_id' ) );
	wp_trash_post( get_option( 'woocommerce_change_password_page_id' ) );
	wp_trash_post( get_option( 'woocommerce_edit_address_page_id' ) );
	wp_trash_post( get_option( 'woocommerce_lost_password_page_id' ) );
}

/**
 * Update file paths to support multiple files for 2.1
 *
 * @return void
 */
function wc_update_210_file_paths() {
	global $wpdb;

	// Upgrade file paths to support multiple file paths + names etc.
	$existing_file_paths = $wpdb->get_results( "SELECT meta_value, meta_id FROM {$wpdb->postmeta} WHERE meta_key = '_file_paths' AND meta_value != '';" );

	if ( $existing_file_paths ) {

		foreach ( $existing_file_paths as $existing_file_path ) {

			$needs_update = false;
			$new_value    = array();
			$value        = maybe_unserialize( trim( $existing_file_path->meta_value ) );

			if ( $value ) {
				foreach ( $value as $key => $file ) {
					if ( ! is_array( $file ) ) {
						$needs_update      = true;
						$new_value[ $key ] = array(
							'file' => $file,
							'name' => wc_get_filename_from_url( $file ),
						);
					} else {
						$new_value[ $key ] = $file;
					}
				}
				if ( $needs_update ) {
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
					$new_value = serialize( $new_value );

					$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = %s, meta_value = %s WHERE meta_id = %d", '_downloadable_files', $new_value, $existing_file_path->meta_id ) );
				}
			}
		}
	}
}

/**
 * Update DB version for 2.1
 *
 * @return void
 */
function wc_update_210_db_version() {
	WC_Install::update_db_version( '2.1.0' );
}

/**
 * Update shipping options for 2.2
 *
 * @return void
 */
function wc_update_220_shipping() {
	$woocommerce_ship_to_destination = 'shipping';

	if ( get_option( 'woocommerce_ship_to_billing_address_only' ) === 'yes' ) {
		$woocommerce_ship_to_destination = 'billing_only';
	} elseif ( get_option( 'woocommerce_ship_to_billing' ) === 'yes' ) {
		$woocommerce_ship_to_destination = 'billing';
	}

	add_option( 'woocommerce_ship_to_destination', $woocommerce_ship_to_destination, '', 'no' );
}

/**
 * Update order statuses for 2.2
 *
 * Keeping the internal statuses names as strings to avoid regression issues (not referencing Automattic\WooCommerce\Enums\OrderInternalStatus class).
 *
 * @return void
 */
function wc_update_220_order_status() {
	global $wpdb;
	$wpdb->query(
		"UPDATE {$wpdb->posts} as posts
		LEFT JOIN {$wpdb->term_relationships} AS rel ON posts.ID = rel.object_id
		LEFT JOIN {$wpdb->term_taxonomy} AS tax USING( term_taxonomy_id )
		LEFT JOIN {$wpdb->terms} AS term USING( term_id )
		SET posts.post_status = 'wc-pending'
		WHERE posts.post_type = 'shop_order'
		AND posts.post_status = 'publish'
		AND tax.taxonomy = 'shop_order_status'
		AND	term.slug LIKE 'pending%';"
	);
	$wpdb->query(
		"UPDATE {$wpdb->posts} as posts
		LEFT JOIN {$wpdb->term_relationships} AS rel ON posts.ID = rel.object_id
		LEFT JOIN {$wpdb->term_taxonomy} AS tax USING( term_taxonomy_id )
		LEFT JOIN {$wpdb->terms} AS term USING( term_id )
		SET posts.post_status = 'wc-processing'
		WHERE posts.post_type = 'shop_order'
		AND posts.post_status = 'publish'
		AND tax.taxonomy = 'shop_order_status'
		AND	term.slug LIKE 'processing%';"
	);
	$wpdb->query(
		"UPDATE {$wpdb->posts} as posts
		LEFT JOIN {$wpdb->term_relationships} AS rel ON posts.ID = rel.object_id
		LEFT JOIN {$wpdb->term_taxonomy} AS tax USING( term_taxonomy_id )
		LEFT JOIN {$wpdb->terms} AS term USING( term_id )
		SET posts.post_status = 'wc-on-hold'
		WHERE posts.post_type = 'shop_order'
		AND posts.post_status = 'publish'
		AND tax.taxonomy = 'shop_order_status'
		AND	term.slug LIKE 'on-hold%';"
	);
	$wpdb->query(
		"UPDATE {$wpdb->posts} as posts
		LEFT JOIN {$wpdb->term_relationships} AS rel ON posts.ID = rel.object_id
		LEFT JOIN {$wpdb->term_taxonomy} AS tax USING( term_taxonomy_id )
		LEFT JOIN {$wpdb->terms} AS term USING( term_id )
		SET posts.post_status = 'wc-completed'
		WHERE posts.post_type = 'shop_order'
		AND posts.post_status = 'publish'
		AND tax.taxonomy = 'shop_order_status'
		AND	term.slug LIKE 'completed%';"
	);
	$wpdb->query(
		"UPDATE {$wpdb->posts} as posts
		LEFT JOIN {$wpdb->term_relationships} AS rel ON posts.ID = rel.object_id
		LEFT JOIN {$wpdb->term_taxonomy} AS tax USING( term_taxonomy_id )
		LEFT JOIN {$wpdb->terms} AS term USING( term_id )
		SET posts.post_status = 'wc-cancelled'
		WHERE posts.post_type = 'shop_order'
		AND posts.post_status = 'publish'
		AND tax.taxonomy = 'shop_order_status'
		AND	term.slug LIKE 'cancelled%';"
	);
	$wpdb->query(
		"UPDATE {$wpdb->posts} as posts
		LEFT JOIN {$wpdb->term_relationships} AS rel ON posts.ID = rel.object_id
		LEFT JOIN {$wpdb->term_taxonomy} AS tax USING( term_taxonomy_id )
		LEFT JOIN {$wpdb->terms} AS term USING( term_id )
		SET posts.post_status = 'wc-refunded'
		WHERE posts.post_type = 'shop_order'
		AND posts.post_status = 'publish'
		AND tax.taxonomy = 'shop_order_status'
		AND	term.slug LIKE 'refunded%';"
	);
	$wpdb->query(
		"UPDATE {$wpdb->posts} as posts
		LEFT JOIN {$wpdb->term_relationships} AS rel ON posts.ID = rel.object_id
		LEFT JOIN {$wpdb->term_taxonomy} AS tax USING( term_taxonomy_id )
		LEFT JOIN {$wpdb->terms} AS term USING( term_id )
		SET posts.post_status = 'wc-failed'
		WHERE posts.post_type = 'shop_order'
		AND posts.post_status = 'publish'
		AND tax.taxonomy = 'shop_order_status'
		AND	term.slug LIKE 'failed%';"
	);
}

/**
 * Update variations for 2.2
 *
 * @return void
 */
function wc_update_220_variations() {
	global $wpdb;
	// Update variations which manage stock.
	$update_variations = $wpdb->get_results(
		"SELECT DISTINCT posts.ID AS variation_id, posts.post_parent AS variation_parent FROM {$wpdb->posts} as posts
		LEFT OUTER JOIN {$wpdb->postmeta} AS postmeta ON posts.ID = postmeta.post_id AND postmeta.meta_key = '_stock'
		LEFT OUTER JOIN {$wpdb->postmeta} as postmeta2 ON posts.ID = postmeta2.post_id AND postmeta2.meta_key = '_manage_stock'
		WHERE posts.post_type = 'product_variation'
		AND postmeta.meta_value IS NOT NULL
		AND postmeta.meta_value != ''
		AND postmeta2.meta_value IS NULL"
	);

	foreach ( $update_variations as $variation ) {
		$parent_backorders = get_post_meta( $variation->variation_parent, '_backorders', true );
		add_post_meta( $variation->variation_id, '_manage_stock', 'yes', true );
		add_post_meta( $variation->variation_id, '_backorders', $parent_backorders ? $parent_backorders : 'no', true );
	}
}

/**
 * Update attributes for 2.2
 *
 * @return void
 */
function wc_update_220_attributes() {
	global $wpdb;
	// Update taxonomy names with correct sanitized names.
	$attribute_taxonomies = $wpdb->get_results( 'SELECT attribute_name, attribute_id FROM ' . $wpdb->prefix . 'woocommerce_attribute_taxonomies' );

	foreach ( $attribute_taxonomies as $attribute_taxonomy ) {
		$sanitized_attribute_name = wc_sanitize_taxonomy_name( $attribute_taxonomy->attribute_name );
		if ( $sanitized_attribute_name !== $attribute_taxonomy->attribute_name ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1=1 FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_name = %s;", $sanitized_attribute_name ) ) ) {
				// Update attribute.
				$wpdb->update(
					"{$wpdb->prefix}woocommerce_attribute_taxonomies",
					array(
						'attribute_name' => $sanitized_attribute_name,
					),
					array(
						'attribute_id' => $attribute_taxonomy->attribute_id,
					)
				);

				// Update terms.
				$wpdb->update(
					$wpdb->term_taxonomy,
					array( 'taxonomy' => wc_attribute_taxonomy_name( $sanitized_attribute_name ) ),
					array( 'taxonomy' => 'pa_' . $attribute_taxonomy->attribute_name )
				);
			}
		}
	}

	delete_transient( 'wc_attribute_taxonomies' );
	WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
}

/**
 * Update DB version for 2.2
 *
 * @return void
 */
function wc_update_220_db_version() {
	WC_Install::update_db_version( '2.2.0' );
}

/**
 * Update options for 2.3
 *
 * @return void
 */
function wc_update_230_options() {
	// _money_spent and _order_count may be out of sync - clear them
	delete_metadata( 'user', 0, '_money_spent', '', true );
	delete_metadata( 'user', 0, '_order_count', '', true );
	delete_metadata( 'user', 0, '_last_order', '', true );

	// To prevent taxes being hidden when using a default 'no address' in a store with tax inc prices, set the woocommerce_default_customer_address to use the store base address by default.
	if ( DefaultCustomerAddress::NO_DEFAULT === get_option( 'woocommerce_default_customer_address', false ) && wc_prices_include_tax() ) {
		update_option( 'woocommerce_default_customer_address', DefaultCustomerAddress::BASE );
	}
}

/**
 * Update DB version for 2.3
 *
 * @return void
 */
function wc_update_230_db_version() {
	WC_Install::update_db_version( '2.3.0' );
}

/**
 * Update calc discount options for 2.4
 *
 * @return void
 */
function wc_update_240_options() {
	/**
	 * Coupon discount calculations.
	 * Maintain the old coupon logic for upgrades.
	 */
	update_option( 'woocommerce_calc_discounts_sequentially', 'yes' );
}

/**
 * Update shipping methods for 2.4
 *
 * @return void
 */
function wc_update_240_shipping_methods() {
	/**
	 * Flat Rate Shipping.
	 * Update legacy options to new math based options.
	 */
	$shipping_methods = array(
		'woocommerce_flat_rates'                        => new WC_Shipping_Legacy_Flat_Rate(),
		'woocommerce_international_delivery_flat_rates' => new WC_Shipping_Legacy_International_Delivery(),
	);
	foreach ( $shipping_methods as $flat_rate_option_key => $shipping_method ) {
		// Stop this running more than once if routine is repeated.
		if ( version_compare( $shipping_method->get_option( 'version', 0 ), '2.4.0', '<' ) ) {
			$shipping_classes  = WC()->shipping()->get_shipping_classes();
			$has_classes       = count( $shipping_classes ) > 0;
			$cost_key          = $has_classes ? 'no_class_cost' : 'cost';
			$min_fee           = $shipping_method->get_option( 'minimum_fee' );
			$math_cost_strings = array(
				'cost'          => array(),
				'no_class_cost' => array(),
			);

			$math_cost_strings[ $cost_key ][] = $shipping_method->get_option( 'cost' );
			$fee                              = $shipping_method->get_option( 'fee' );

			if ( $fee ) {
				$math_cost_strings[ $cost_key ][] = strstr( $fee, '%' ) ? '[fee percent="' . str_replace( '%', '', $fee ) . '" min="' . esc_attr( $min_fee ) . '"]' : $fee;
			}

			foreach ( $shipping_classes as $shipping_class ) {
				$rate_key                       = 'class_cost_' . $shipping_class->slug;
				$math_cost_strings[ $rate_key ] = $math_cost_strings['no_class_cost'];
			}

			$flat_rates = array_filter( (array) get_option( $flat_rate_option_key, array() ) );

			if ( $flat_rates ) {
				foreach ( $flat_rates as $shipping_class => $rate ) {
					$rate_key = 'class_cost_' . $shipping_class;
					if ( $rate['cost'] || $rate['fee'] ) {
						$math_cost_strings[ $rate_key ][] = $rate['cost'];
						$math_cost_strings[ $rate_key ][] = strstr( $rate['fee'], '%' ) ? '[fee percent="' . str_replace( '%', '', $rate['fee'] ) . '" min="' . esc_attr( $min_fee ) . '"]' : $rate['fee'];
					}
				}
			}

			if ( 'item' === $shipping_method->type ) {
				foreach ( $math_cost_strings as $key => $math_cost_string ) {
					$math_cost_strings[ $key ] = array_filter( array_map( 'trim', $math_cost_strings[ $key ] ) );
					if ( ! empty( $math_cost_strings[ $key ] ) ) {
						$last_key                                = max( 0, count( $math_cost_strings[ $key ] ) - 1 );
						$math_cost_strings[ $key ][0]            = '( ' . $math_cost_strings[ $key ][0];
						$math_cost_strings[ $key ][ $last_key ] .= ' ) * [qty]';
					}
				}
			}

			$math_cost_strings['cost'][] = $shipping_method->get_option( 'cost_per_order' );

			// Save settings.
			foreach ( $math_cost_strings as $option_id => $math_cost_string ) {
				$shipping_method->settings[ $option_id ] = implode( ' + ', array_filter( $math_cost_string ) );
			}

			$shipping_method->settings['version'] = '2.4.0';
			$shipping_method->settings['type']    = 'item' === $shipping_method->settings['type'] ? 'class' : $shipping_method->settings['type'];

			update_option( $shipping_method->plugin_id . $shipping_method->id . '_settings', $shipping_method->settings );
		}
	}
}

/**
 * Update API keys for 2.4
 *
 * @return void
 */
function wc_update_240_api_keys() {
	global $wpdb;
	/**
	 * Update the old user API keys to the new Apps keys.
	 */
	$api_users = $wpdb->get_results( "SELECT user_id FROM $wpdb->usermeta WHERE meta_key = 'woocommerce_api_consumer_key'" );
	$apps_keys = array();

	// Get user data.
	foreach ( $api_users as $_user ) {
		$user        = get_userdata( $_user->user_id );
		$apps_keys[] = array(
			'user_id'         => $user->ID,
			'permissions'     => $user->woocommerce_api_key_permissions,
			'consumer_key'    => wc_api_hash( $user->woocommerce_api_consumer_key ),
			'consumer_secret' => $user->woocommerce_api_consumer_secret,
			'truncated_key'   => substr( $user->woocommerce_api_consumer_secret, -7 ),
		);
	}

	if ( ! empty( $apps_keys ) ) {
		// Create new apps.
		foreach ( $apps_keys as $app ) {
			$wpdb->insert(
				$wpdb->prefix . 'woocommerce_api_keys',
				$app,
				array(
					'%d',
					'%s',
					'%s',
					'%s',
					'%s',
				)
			);
		}

		// Delete old user keys from usermeta.
		foreach ( $api_users as $_user ) {
			$user_id = intval( $_user->user_id );
			delete_user_meta( $user_id, 'woocommerce_api_consumer_key' );
			delete_user_meta( $user_id, 'woocommerce_api_consumer_secret' );
			delete_user_meta( $user_id, 'woocommerce_api_key_permissions' );
		}
	}
}

/**
 * Update webhooks for 2.4
 *
 * @return void
 */
function wc_update_240_webhooks() {
	// phpcs:disable WordPress.DB.SlowDBQuery

	/**
	 * Webhooks.
	 * Make sure order.update webhooks get the woocommerce_order_edit_status hook.
	 */
	$order_update_webhooks = get_posts(
		array(
			'posts_per_page' => -1,
			'post_type'      => 'shop_webhook',
			'meta_key'       => '_topic',
			'meta_value'     => 'order.updated',
		)
	);
	foreach ( $order_update_webhooks as $order_update_webhook ) {
		$webhook = new WC_Webhook( $order_update_webhook->ID );
		$webhook->set_topic( 'order.updated' );
	}

	// phpcs:enable WordPress.DB.SlowDBQuery
}

/**
 * Update refunds for 2.4
 *
 * @return void
 */
function wc_update_240_refunds() {
	global $wpdb;
	/**
	 * Refunds for full refunded orders.
	 * Update fully refunded orders to ensure they have a refund line item so reports add up.
	 */
	$refunded_orders = get_posts(
		array(
			'posts_per_page' => -1,
			'post_type'      => 'shop_order',
			'post_status'    => array( 'wc-refunded' ),
		)
	);

	// Ensure emails are disabled during this update routine.
	remove_all_actions( 'woocommerce_order_status_refunded_notification' );
	remove_all_actions( 'woocommerce_order_partially_refunded_notification' );
	remove_action( 'woocommerce_order_status_refunded', array( 'WC_Emails', 'send_transactional_email' ) );
	remove_action( 'woocommerce_order_partially_refunded', array( 'WC_Emails', 'send_transactional_email' ) );

	foreach ( $refunded_orders as $refunded_order ) {
		$order_total    = get_post_meta( $refunded_order->ID, '_order_total', true );
		$refunded_total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT SUM( postmeta.meta_value )
				FROM $wpdb->postmeta AS postmeta
				INNER JOIN $wpdb->posts AS posts ON ( posts.post_type = 'shop_order_refund' AND posts.post_parent = %d )
				WHERE postmeta.meta_key = '_refund_amount'
				AND postmeta.post_id = posts.ID",
				$refunded_order->ID
			)
		);

		if ( $order_total > $refunded_total ) {
			wc_create_refund(
				array(
					'amount'     => $order_total - $refunded_total,
					'reason'     => __( 'Order fully refunded', 'woocommerce' ),
					'order_id'   => $refunded_order->ID,
					'line_items' => array(),
					'date'       => $refunded_order->post_modified,
				)
			);
		}
	}

	wc_delete_shop_order_transients();
}

/**
 * Update DB version for 2.4
 *
 * @return void
 */
function wc_update_240_db_version() {
	WC_Install::update_db_version( '2.4.0' );
}

/**
 * Update variations for 2.4.1
 *
 * @return void
 */
function wc_update_241_variations() {
	global $wpdb;

	// Select variations that don't have any _stock_status implemented on WooCommerce 2.2.
	$update_variations = $wpdb->get_results(
		"SELECT DISTINCT posts.ID AS variation_id, posts.post_parent AS variation_parent
		FROM {$wpdb->posts} as posts
		LEFT OUTER JOIN {$wpdb->postmeta} AS postmeta ON posts.ID = postmeta.post_id AND postmeta.meta_key = '_stock_status'
		WHERE posts.post_type = 'product_variation'
		AND postmeta.meta_value IS NULL"
	);

	foreach ( $update_variations as $variation ) {
		// Get the parent _stock_status.
		$parent_stock_status = get_post_meta( $variation->variation_parent, '_stock_status', true );

		// Set the _stock_status.
		add_post_meta( $variation->variation_id, '_stock_status', $parent_stock_status ? $parent_stock_status : ProductStockStatus::IN_STOCK, true );

		// Delete old product children array.
		delete_transient( 'wc_product_children_' . $variation->variation_parent );
	}

	// Invalidate old transients such as wc_var_price.
	WC_Cache_Helper::get_transient_version( 'product', true );
}

/**
 * Update DB version for 2.4.1
 *
 * @return void
 */
function wc_update_241_db_version() {
	WC_Install::update_db_version( '2.4.1' );
}

/**
 * Update currency settings for 2.5
 *
 * @return void
 */
function wc_update_250_currency() {
	global $wpdb;
	// Fix currency settings for LAK currency.
	$current_currency = get_option( 'woocommerce_currency' );

	if ( 'KIP' === $current_currency ) {
		update_option( 'woocommerce_currency', 'LAK' );
	}

	// phpcs:disable WordPress.DB.SlowDBQuery

	// Update LAK currency code.
	$wpdb->update(
		$wpdb->postmeta,
		array(
			'meta_value' => 'LAK',
		),
		array(
			'meta_key'   => '_order_currency',
			'meta_value' => 'KIP',
		)
	);

	// phpcs:enable WordPress.DB.SlowDBQuery
}

/**
 * Update DB version for 2.5
 *
 * @return void
 */
function wc_update_250_db_version() {
	WC_Install::update_db_version( '2.5.0' );
}

/**
 * Update ship to countries options for 2.6
 *
 * @return void
 */
function wc_update_260_options() {
	// woocommerce_calc_shipping option has been removed in 2.6.
	if ( 'no' === get_option( 'woocommerce_calc_shipping' ) ) {
		update_option( 'woocommerce_ship_to_countries', 'disabled' );
	}
}

/**
 * Update term meta for 2.6
 *
 * @return void
 */
function wc_update_260_termmeta() {
	global $wpdb;
	/**
	 * Migrate term meta to WordPress tables.
	 */
	if ( get_option( 'db_version' ) >= 34370 && $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}woocommerce_termmeta';" ) ) {
		if ( $wpdb->query( "INSERT INTO {$wpdb->termmeta} ( term_id, meta_key, meta_value ) SELECT woocommerce_term_id, meta_key, meta_value FROM {$wpdb->prefix}woocommerce_termmeta;" ) ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}woocommerce_termmeta" );
			wp_cache_flush();
		}
	}
}

/**
 * Update zones for 2.6
 *
 * @return void
 */
function wc_update_260_zones() {
	global $wpdb;
	/**
	 * Old (table rate) shipping zones to new core shipping zones migration.
	 * zone_enabled and zone_type are no longer used, but it's safe to leave them be.
	 */
	if ( $wpdb->get_var( "SHOW COLUMNS FROM `{$wpdb->prefix}woocommerce_shipping_zones` LIKE 'zone_enabled';" ) ) {
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}woocommerce_shipping_zones CHANGE `zone_type` `zone_type` VARCHAR(40) NOT NULL DEFAULT '';" );
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}woocommerce_shipping_zones CHANGE `zone_enabled` `zone_enabled` INT(1) NOT NULL DEFAULT 1;" );
	}
}

/**
 * Update zone methods for 2.6
 *
 * @return void
 */
function wc_update_260_zone_methods() {
	global $wpdb;

	/**
	 * Shipping zones in WC 2.6.0 use a table named woocommerce_shipping_zone_methods.
	 * Migrate the old data out of woocommerce_shipping_zone_shipping_methods into the new table and port over any known options (used by table rates and flat rate boxes).
	 */
	if ( $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}woocommerce_shipping_zone_shipping_methods';" ) ) {
		$old_methods = $wpdb->get_results( "SELECT zone_id, shipping_method_type, shipping_method_order, shipping_method_id FROM {$wpdb->prefix}woocommerce_shipping_zone_shipping_methods;" );

		if ( $old_methods ) {
			$max_new_id = $wpdb->get_var( "SELECT MAX(instance_id) FROM {$wpdb->prefix}woocommerce_shipping_zone_methods" );
			$max_old_id = $wpdb->get_var( "SELECT MAX(shipping_method_id) FROM {$wpdb->prefix}woocommerce_shipping_zone_shipping_methods" );

			// Avoid ID conflicts.
			$wpdb->query( $wpdb->prepare( "ALTER TABLE {$wpdb->prefix}woocommerce_shipping_zone_methods AUTO_INCREMENT = %d;", max( $max_new_id, $max_old_id ) + 1 ) );

			// Store changes.
			$changes = array();

			// Move data.
			foreach ( $old_methods as $old_method ) {
				$wpdb->insert(
					$wpdb->prefix . 'woocommerce_shipping_zone_methods',
					array(
						'zone_id'      => $old_method->zone_id,
						'method_id'    => $old_method->shipping_method_type,
						'method_order' => $old_method->shipping_method_order,
					)
				);

				$new_instance_id = $wpdb->insert_id;

				// Move main settings.
				$older_settings_key = 'woocommerce_' . $old_method->shipping_method_type . '-' . $old_method->shipping_method_id . '_settings';
				$old_settings_key   = 'woocommerce_' . $old_method->shipping_method_type . '_' . $old_method->shipping_method_id . '_settings';
				add_option( 'woocommerce_' . $old_method->shipping_method_type . '_' . $new_instance_id . '_settings', get_option( $old_settings_key, get_option( $older_settings_key ) ) );

				// Handling for table rate and flat rate box shipping.
				if ( 'table_rate' === $old_method->shipping_method_type ) {
					// Move priority settings.
					add_option( 'woocommerce_table_rate_default_priority_' . $new_instance_id, get_option( 'woocommerce_table_rate_default_priority_' . $old_method->shipping_method_id ) );
					add_option( 'woocommerce_table_rate_priorities_' . $new_instance_id, get_option( 'woocommerce_table_rate_priorities_' . $old_method->shipping_method_id ) );

					// Move rates.
					$wpdb->update(
						$wpdb->prefix . 'woocommerce_shipping_table_rates',
						array(
							'shipping_method_id' => $new_instance_id,
						),
						array(
							'shipping_method_id' => $old_method->shipping_method_id,
						)
					);
				} elseif ( 'flat_rate_boxes' === $old_method->shipping_method_type ) {
					$wpdb->update(
						$wpdb->prefix . 'woocommerce_shipping_flat_rate_boxes',
						array(
							'shipping_method_id' => $new_instance_id,
						),
						array(
							'shipping_method_id' => $old_method->shipping_method_id,
						)
					);
				}

				$changes[ $old_method->shipping_method_id ] = $new_instance_id;
			}

			// $changes contains keys (old method ids) and values (new instance ids) if extra processing is needed in plugins.
			// Store this to an option so extensions can pick it up later, then fire an action.
			update_option( 'woocommerce_updated_instance_ids', $changes );
			do_action( 'woocommerce_updated_instance_ids', $changes );
		}
	}

	// Change ranges used to ...
	$wpdb->query( "UPDATE {$wpdb->prefix}woocommerce_shipping_zone_locations SET location_code = REPLACE( location_code, '-', '...' );" );
}

/**
 * Update refunds for 2.6
 *
 * @return void
 */
function wc_update_260_refunds() {
	global $wpdb;
	/**
	 * Refund item qty should be negative.
	 */
	$wpdb->query(
		"UPDATE {$wpdb->prefix}woocommerce_order_itemmeta as item_meta
		LEFT JOIN {$wpdb->prefix}woocommerce_order_items as items ON item_meta.order_item_id = items.order_item_id
		LEFT JOIN {$wpdb->posts} as posts ON items.order_id = posts.ID
		SET item_meta.meta_value = item_meta.meta_value * -1
		WHERE item_meta.meta_value > 0 AND item_meta.meta_key = '_qty' AND posts.post_type = 'shop_order_refund'"
	);
}

/**
 * Update DB version for 2.6
 *
 * @return void
 */
function wc_update_260_db_version() {
	WC_Install::update_db_version( '2.6.0' );
}

/**
 * Update webhooks for 3.0
 *
 * @return void
 */
function wc_update_300_webhooks() {
	// phpcs:disable WordPress.DB.SlowDBQuery

	/**
	 * Make sure product.update webhooks get the woocommerce_product_quick_edit_save
	 * and woocommerce_product_bulk_edit_save hooks.
	 */
	$product_update_webhooks = get_posts(
		array(
			'posts_per_page' => -1,
			'post_type'      => 'shop_webhook',
			'meta_key'       => '_topic',
			'meta_value'     => 'product.updated',
		)
	);
	foreach ( $product_update_webhooks as $product_update_webhook ) {
		$webhook = new WC_Webhook( $product_update_webhook->ID );
		$webhook->set_topic( 'product.updated' );
	}

	// phpcs:enable WordPress.DB.SlowDBQuery
}

/**
 * Add an index to the field comment_type to improve the response time of the query
 * used by WC_Comments::wp_count_comments() to get the number of comments by type.
 *
 * @return void
 */
function wc_update_300_comment_type_index() {
	global $wpdb;

	$index_exists = $wpdb->get_row( "SHOW INDEX FROM {$wpdb->comments} WHERE column_name = 'comment_type' and key_name = 'woo_idx_comment_type'" );

	if ( is_null( $index_exists ) ) {
		// Add an index to the field comment_type to improve the response time of the query
		// used by WC_Comments::wp_count_comments() to get the number of comments by type.
		$wpdb->query( "ALTER TABLE {$wpdb->comments} ADD INDEX woo_idx_comment_type (comment_type)" );
	}
}

/**
 * Update grouped products for 3.0
 *
 * @return void
 */
function wc_update_300_grouped_products() {
	global $wpdb;
	$parents = $wpdb->get_col( "SELECT DISTINCT( post_parent ) FROM {$wpdb->posts} WHERE post_parent > 0 AND post_type = 'product';" );
	foreach ( $parents as $parent_id ) {
		$parent = wc_get_product( $parent_id );
		if ( $parent && $parent->is_type( ProductType::GROUPED ) ) {
			$children_ids = get_posts(
				array(
					'post_parent'    => $parent_id,
					'posts_per_page' => -1,
					'post_type'      => 'product',
					'fields'         => 'ids',
				)
			);
			update_post_meta( $parent_id, '_children', $children_ids );

			// Update children to remove the parent.
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_parent' => 0,
				),
				array(
					'post_parent' => $parent_id,
				)
			);
		}
	}
}

/**
 * Update shipping tax classes for 3.0
 *
 * @return void
 */
function wc_update_300_settings() {
	$woocommerce_shipping_tax_class = get_option( 'woocommerce_shipping_tax_class' );
	if ( '' === $woocommerce_shipping_tax_class ) {
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
	} elseif ( 'standard' === $woocommerce_shipping_tax_class ) {
		update_option( 'woocommerce_shipping_tax_class', '' );
	}
}

/**
 * Convert meta values into term for product visibility.
 *
 * @return void
 */
function wc_update_300_product_visibility() {
	global $wpdb;

	WC_Install::create_terms();

	$featured_term = get_term_by( 'name', 'featured', 'product_visibility' );

	if ( $featured_term ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} SELECT post_id, %d, 0 FROM {$wpdb->postmeta} WHERE meta_key = '_featured' AND meta_value = 'yes';", $featured_term->term_taxonomy_id ) );
	}

	$exclude_search_term = get_term_by( 'name', 'exclude-from-search', 'product_visibility' );

	if ( $exclude_search_term ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} SELECT post_id, %d, 0 FROM {$wpdb->postmeta} WHERE meta_key = '_visibility' AND meta_value IN ('hidden', 'catalog');", $exclude_search_term->term_taxonomy_id ) );
	}

	$exclude_catalog_term = get_term_by( 'name', 'exclude-from-catalog', 'product_visibility' );

	if ( $exclude_catalog_term ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} SELECT post_id, %d, 0 FROM {$wpdb->postmeta} WHERE meta_key = '_visibility' AND meta_value IN ('hidden', 'search');", $exclude_catalog_term->term_taxonomy_id ) );
	}

	$outofstock_term = get_term_by( 'name', ProductStockStatus::OUT_OF_STOCK, 'product_visibility' );

	if ( $outofstock_term ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} SELECT post_id, %d, 0 FROM {$wpdb->postmeta} WHERE meta_key = '_stock_status' AND meta_value = 'outofstock';", $outofstock_term->term_taxonomy_id ) );
	}

	$rating_term = get_term_by( 'name', 'rated-1', 'product_visibility' );

	if ( $rating_term ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} SELECT post_id, %d, 0 FROM {$wpdb->postmeta} WHERE meta_key = '_wc_average_rating' AND ROUND( meta_value ) = 1;", $rating_term->term_taxonomy_id ) );
	}

	$rating_term = get_term_by( 'name', 'rated-2', 'product_visibility' );

	if ( $rating_term ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} SELECT post_id, %d, 0 FROM {$wpdb->postmeta} WHERE meta_key = '_wc_average_rating' AND ROUND( meta_value ) = 2;", $rating_term->term_taxonomy_id ) );
	}

	$rating_term = get_term_by( 'name', 'rated-3', 'product_visibility' );

	if ( $rating_term ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} SELECT post_id, %d, 0 FROM {$wpdb->postmeta} WHERE meta_key = '_wc_average_rating' AND ROUND( meta_value ) = 3;", $rating_term->term_taxonomy_id ) );
	}

	$rating_term = get_term_by( 'name', 'rated-4', 'product_visibility' );

	if ( $rating_term ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} SELECT post_id, %d, 0 FROM {$wpdb->postmeta} WHERE meta_key = '_wc_average_rating' AND ROUND( meta_value ) = 4;", $rating_term->term_taxonomy_id ) );
	}

	$rating_term = get_term_by( 'name', 'rated-5', 'product_visibility' );

	if ( $rating_term ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} SELECT post_id, %d, 0 FROM {$wpdb->postmeta} WHERE meta_key = '_wc_average_rating' AND ROUND( meta_value ) = 5;", $rating_term->term_taxonomy_id ) );
	}
}

/**
 * Update DB Version.
 *
 * @return void
 */
function wc_update_300_db_version() {
	WC_Install::update_db_version( '3.0.0' );
}

/**
 * Add an index to the downloadable product permissions table to improve performance of update_user_by_order_id.
 *
 * @return void
 */
function wc_update_310_downloadable_products() {
	global $wpdb;

	$index_exists = $wpdb->get_row( "SHOW INDEX FROM {$wpdb->prefix}woocommerce_downloadable_product_permissions WHERE column_name = 'order_id' and key_name = 'order_id'" );

	if ( is_null( $index_exists ) ) {
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}woocommerce_downloadable_product_permissions ADD INDEX order_id (order_id)" );
	}
}

/**
 * Find old order notes and ensure they have the correct type for exclusion.
 *
 * @return void
 */
function wc_update_310_old_comments() {
	global $wpdb;

	$wpdb->query( "UPDATE $wpdb->comments comments LEFT JOIN $wpdb->posts as posts ON comments.comment_post_ID = posts.ID SET comment_type = 'order_note' WHERE posts.post_type = 'shop_order' AND comment_type = '';" );
}

/**
 * Update DB Version.
 *
 * @return void
 */
function wc_update_310_db_version() {
	WC_Install::update_db_version( '3.1.0' );
}

/**
 * Update shop_manager capabilities.
 *
 * @return void
 */
function wc_update_312_shop_manager_capabilities() {
	$role = get_role( 'shop_manager' );
	$role->remove_cap( 'unfiltered_html' );
}

/**
 * Update DB Version.
 *
 * @return void
 */
function wc_update_312_db_version() {
	WC_Install::update_db_version( '3.1.2' );
}

/**
 * Update state codes for Mexico.
 *
 * @return void
 */
function wc_update_320_mexican_states() {
	global $wpdb;

	$mx_states = array(
		'Distrito Federal'    => 'CMX',
		'Jalisco'             => 'JAL',
		'Nuevo Leon'          => 'NLE',
		'Aguascalientes'      => 'AGS',
		'Baja California'     => 'BCN',
		'Baja California Sur' => 'BCS',
		'Campeche'            => 'CAM',
		'Chiapas'             => 'CHP',
		'Chihuahua'           => 'CHH',
		'Coahuila'            => 'COA',
		'Colima'              => 'COL',
		'Durango'             => 'DGO',
		'Guanajuato'          => 'GTO',
		'Guerrero'            => 'GRO',
		'Hidalgo'             => 'HGO',
		'Estado de Mexico'    => 'MEX',
		'Michoacan'           => 'MIC',
		'Morelos'             => 'MOR',
		'Nayarit'             => 'NAY',
		'Oaxaca'              => 'OAX',
		'Puebla'              => 'PUE',
		'Queretaro'           => 'QRO',
		'Quintana Roo'        => 'ROO',
		'San Luis Potosi'     => 'SLP',
		'Sinaloa'             => 'SIN',
		'Sonora'              => 'SON',
		'Tabasco'             => 'TAB',
		'Tamaulipas'          => 'TMP',
		'Tlaxcala'            => 'TLA',
		'Veracruz'            => 'VER',
		'Yucatan'             => 'YUC',
		'Zacatecas'           => 'ZAC',
	);

	foreach ( $mx_states as $old => $new ) {
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $wpdb->postmeta
				SET meta_value = %s
				WHERE meta_key IN ( '_billing_state', '_shipping_state' )
				AND meta_value = %s",
				$new,
				$old
			)
		);
		$wpdb->update(
			"{$wpdb->prefix}woocommerce_shipping_zone_locations",
			array(
				'location_code' => 'MX:' . $new,
			),
			array(
				'location_code' => 'MX:' . $old,
			)
		);
		$wpdb->update(
			"{$wpdb->prefix}woocommerce_tax_rates",
			array(
				'tax_rate_state' => strtoupper( $new ),
			),
			array(
				'tax_rate_state' => strtoupper( $old ),
			)
		);
	}
}

/**
 * Update DB Version.
 *
 * @return void
 */
function wc_update_320_db_version() {
	WC_Install::update_db_version( '3.2.0' );
}

/**
 * Update image settings to use new aspect ratios and widths.
 *
 * @return void
 */
function wc_update_330_image_options() {
	$old_thumbnail_size = get_option( 'shop_catalog_image_size', array() );
	$old_single_size    = get_option( 'shop_single_image_size', array() );

	if ( ! empty( $old_thumbnail_size['width'] ) ) {
		$width     = absint( $old_thumbnail_size['width'] );
		$height    = absint( $old_thumbnail_size['height'] );
		$hard_crop = ! empty( $old_thumbnail_size['crop'] );

		if ( ! $width ) {
			$width = 300;
		}

		if ( ! $height ) {
			$height = $width;
		}

		update_option( 'woocommerce_thumbnail_image_width', $width );

		// Calculate cropping mode from old image options.
		if ( ! $hard_crop ) {
			update_option( 'woocommerce_thumbnail_cropping', 'uncropped' );
		} elseif ( $width === $height ) {
			update_option( 'woocommerce_thumbnail_cropping', '1:1' );
		} else {
			$ratio    = $width / $height;
			$fraction = wc_decimal_to_fraction( $ratio );

			if ( $fraction ) {
				update_option( 'woocommerce_thumbnail_cropping', 'custom' );
				update_option( 'woocommerce_thumbnail_cropping_custom_width', $fraction[0] );
				update_option( 'woocommerce_thumbnail_cropping_custom_height', $fraction[1] );
			}
		}
	}

	// Single is uncropped.
	if ( ! empty( $old_single_size['width'] ) ) {
		update_option( 'woocommerce_single_image_width', absint( $old_single_size['width'] ) );
	}
}

/**
 * Migrate webhooks from post type to CRUD.
 *
 * @return void
 */
function wc_update_330_webhooks() {
	register_post_type( 'shop_webhook' );

	// Map statuses from post_type to Webhooks CRUD.
	$statuses = array(
		'publish' => 'active',
		'draft'   => 'paused',
		'pending' => 'disabled',
	);

	$posts = get_posts(
		array(
			'posts_per_page' => -1,
			'post_type'      => 'shop_webhook',
			'post_status'    => 'any',
		)
	);

	foreach ( $posts as $post ) {
		$webhook = new WC_Webhook();
		$webhook->set_name( $post->post_title );
		$webhook->set_status( isset( $statuses[ $post->post_status ] ) ? $statuses[ $post->post_status ] : 'disabled' );
		$webhook->set_delivery_url( get_post_meta( $post->ID, '_delivery_url', true ) );
		$webhook->set_secret( get_post_meta( $post->ID, '_secret', true ) );
		$webhook->set_topic( get_post_meta( $post->ID, '_topic', true ) );
		$webhook->set_api_version( get_post_meta( $post->ID, '_api_version', true ) );
		$webhook->set_user_id( $post->post_author );
		$webhook->set_pending_delivery( false );
		$webhook->save();

		wp_delete_post( $post->ID, true );
	}

	unregister_post_type( 'shop_webhook' );
}

/**
 * Assign default cat to all products with no cats.
 *
 * @return void
 */
function wc_update_330_set_default_product_cat() {
	/*
	 * When a product category is deleted, we need to check
	 * if the product has no categories assigned. Then assign
	 * it a default category.
	 */
	wc_get_container()->get( AssignDefaultCategory::class )->maybe_assign_default_product_cat();
}

/**
 * Update product stock status to use the new onbackorder status.
 *
 * @return void
 */
function wc_update_330_product_stock_status() {
	global $wpdb;

	if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) ) {
		return;
	}

	$min_stock_amount = (int) get_option( 'woocommerce_notify_no_stock_amount', 0 );

	// Get all products that have stock management enabled, stock less than or equal to min stock amount, and backorders enabled.
	$post_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT t1.post_id FROM $wpdb->postmeta t1
			INNER JOIN $wpdb->postmeta t2
				ON t1.post_id = t2.post_id
				AND t1.meta_key = '_manage_stock' AND t1.meta_value = 'yes'
				AND t2.meta_key = '_stock' AND t2.meta_value <= %d
			INNER JOIN $wpdb->postmeta t3
				ON t2.post_id = t3.post_id
				AND t3.meta_key = '_backorders' AND ( t3.meta_value = 'yes' OR t3.meta_value = 'notify' )",
			$min_stock_amount
		)
	);

	if ( empty( $post_ids ) ) {
		return;
	}

	$post_ids = array_map( 'absint', $post_ids );

	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
	// Set the status to onbackorder for those products.
	$wpdb->query(
		"UPDATE $wpdb->postmeta
		SET meta_value = 'onbackorder'
		WHERE meta_key = '_stock_status' AND post_id IN ( " . implode( ',', $post_ids ) . ' )'
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
}

/**
 * Clear addons page transients
 *
 * @return void
 */
function wc_update_330_clear_transients() {
	delete_transient( 'wc_addons_sections' );
	delete_transient( 'wc_addons_featured' );
}

/**
 * Set PayPal's sandbox credentials.
 *
 * @return void
 */
function wc_update_330_set_paypal_sandbox_credentials() {

	$paypal_settings = get_option( 'woocommerce_paypal_settings' );

	if ( isset( $paypal_settings['testmode'] ) && 'yes' === $paypal_settings['testmode'] ) {
		foreach ( array( 'api_username', 'api_password', 'api_signature' ) as $credential ) {
			if ( ! empty( $paypal_settings[ $credential ] ) ) {
				$paypal_settings[ 'sandbox_' . $credential ] = $paypal_settings[ $credential ];
			}
		}

		update_option( 'woocommerce_paypal_settings', $paypal_settings );
	}
}

/**
 * Update DB Version.
 *
 * @return void
 */
function wc_update_330_db_version() {
	WC_Install::update_db_version( '3.3.0' );
}

/**
 * Update state codes for Ireland and BD.
 *
 * @return void
 */
function wc_update_340_states() {
	$country_states = array(
		'IE' => array(
			'CK' => 'CO',
			'DN' => 'D',
			'GY' => 'G',
			'TY' => 'TA',
		),
		'BD' => array(
			'BAG'  => 'BD-05',
			'BAN'  => 'BD-01',
			'BAR'  => 'BD-02',
			'BARI' => 'BD-06',
			'BHO'  => 'BD-07',
			'BOG'  => 'BD-03',
			'BRA'  => 'BD-04',
			'CHA'  => 'BD-09',
			'CHI'  => 'BD-10',
			'CHU'  => 'BD-12',
			'COX'  => 'BD-11',
			'COM'  => 'BD-08',
			'DHA'  => 'BD-13',
			'DIN'  => 'BD-14',
			'FAR'  => 'BD-15',
			'FEN'  => 'BD-16',
			'GAI'  => 'BD-19',
			'GAZI' => 'BD-18',
			'GOP'  => 'BD-17',
			'HAB'  => 'BD-20',
			'JAM'  => 'BD-21',
			'JES'  => 'BD-22',
			'JHA'  => 'BD-25',
			'JHE'  => 'BD-23',
			'JOY'  => 'BD-24',
			'KHA'  => 'BD-29',
			'KHU'  => 'BD-27',
			'KIS'  => 'BD-26',
			'KUR'  => 'BD-28',
			'KUS'  => 'BD-30',
			'LAK'  => 'BD-31',
			'LAL'  => 'BD-32',
			'MAD'  => 'BD-36',
			'MAG'  => 'BD-37',
			'MAN'  => 'BD-33',
			'MEH'  => 'BD-39',
			'MOU'  => 'BD-38',
			'MUN'  => 'BD-35',
			'MYM'  => 'BD-34',
			'NAO'  => 'BD-48',
			'NAR'  => 'BD-43',
			'NARG' => 'BD-40',
			'NARD' => 'BD-42',
			'NAT'  => 'BD-44',
			'NAW'  => 'BD-45',
			'NET'  => 'BD-41',
			'NIL'  => 'BD-46',
			'NOA'  => 'BD-47',
			'PAB'  => 'BD-49',
			'PAN'  => 'BD-52',
			'PAT'  => 'BD-51',
			'PIR'  => 'BD-50',
			'RAJB' => 'BD-53',
			'RAJ'  => 'BD-54',
			'RAN'  => 'BD-56',
			'RANP' => 'BD-55',
			'SAT'  => 'BD-58',
			'SHA'  => 'BD-57',
			'SIR'  => 'BD-59',
			'SUN'  => 'BD-61',
			'SYL'  => 'BD-60',
			'TAN'  => 'BD-63',
			'THA'  => 'BD-64',
		),
	);

	update_option( 'woocommerce_update_340_states', $country_states );
}

/**
 * Update next state in the queue.
 *
 * @return bool True to run again, false if completed.
 */
function wc_update_340_state() {
	global $wpdb;

	$country_states = array_filter( (array) get_option( 'woocommerce_update_340_states', array() ) );

	if ( empty( $country_states ) ) {
		return false;
	}

	foreach ( $country_states as $country => $states ) {
		foreach ( $states as $old => $new ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE $wpdb->postmeta
					SET meta_value = %s
					WHERE meta_key IN ( '_billing_state', '_shipping_state' )
					AND meta_value = %s",
					$new,
					$old
				)
			);
			$wpdb->update(
				"{$wpdb->prefix}woocommerce_shipping_zone_locations",
				array(
					'location_code' => $country . ':' . $new,
				),
				array(
					'location_code' => $country . ':' . $old,
				)
			);
			$wpdb->update(
				"{$wpdb->prefix}woocommerce_tax_rates",
				array(
					'tax_rate_state' => strtoupper( $new ),
				),
				array(
					'tax_rate_state' => strtoupper( $old ),
				)
			);
			unset( $country_states[ $country ][ $old ] );

			if ( empty( $country_states[ $country ] ) ) {
				unset( $country_states[ $country ] );
			}
			break 2;
		}
	}

	if ( ! empty( $country_states ) ) {
		return update_option( 'woocommerce_update_340_states', $country_states );
	}

	delete_option( 'woocommerce_update_340_states' );

	return false;
}

/**
 * Set last active prop for users.
 *
 * @return void
 */
function wc_update_340_last_active() {
	global $wpdb;
	// @codingStandardsIgnoreStart.
	$wpdb->query(
		$wpdb->prepare( "
			INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value)
			SELECT DISTINCT users.ID, 'wc_last_active', %s
			FROM {$wpdb->users} as users
			LEFT OUTER JOIN {$wpdb->usermeta} AS usermeta ON users.ID = usermeta.user_id AND usermeta.meta_key = 'wc_last_active'
			WHERE usermeta.meta_value IS NULL
			",
			(string) strtotime( date( 'Y-m-d', current_time( 'timestamp', true ) ) )
		)
	);
	// @codingStandardsIgnoreEnd.
}

/**
 * Update DB Version.
 *
 * @return void
 */
function wc_update_340_db_version() {
	WC_Install::update_db_version( '3.4.0' );
}

/**
 * Remove duplicate foreign keys
 *
 * @return void
 */
function wc_update_343_cleanup_foreign_keys() {
	global $wpdb;

	$create_table_sql = $wpdb->get_var( "SHOW CREATE TABLE {$wpdb->prefix}wc_download_log", 1 );

	if ( ! empty( $create_table_sql ) ) {
		// Extract and remove the foreign key constraints matching %wc_download_log_ib%.
		if ( preg_match_all( '/CONSTRAINT `([^`]*wc_download_log_ib[^`]*)` FOREIGN KEY/', $create_table_sql, $matches ) && ! empty( $matches[1] ) ) {
			foreach ( $matches[1] as $foreign_key_name ) {
				$wpdb->query( "ALTER TABLE {$wpdb->prefix}wc_download_log DROP FOREIGN KEY `{$foreign_key_name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
	}
}

/**
 * Update DB version.
 *
 * @return void
 */
function wc_update_343_db_version() {
	WC_Install::update_db_version( '3.4.3' );
}

/**
 * Recreate user roles so existing users will get the new capabilities.
 *
 * @return void
 */
function wc_update_344_recreate_roles() {
	WC_Install::remove_roles();
	WC_Install::create_roles();
}

/**
 * Update DB version.
 *
 * @return void
 */
function wc_update_344_db_version() {
	WC_Install::update_db_version( '3.4.4' );
}

/**
 * Set the comment type to 'review' for product reviews that don't have a comment type.
 *
 * @return void
 */
function wc_update_350_reviews_comment_type() {
	global $wpdb;

	$wpdb->query(
		"UPDATE {$wpdb->prefix}comments JOIN {$wpdb->prefix}posts ON {$wpdb->prefix}posts.ID = {$wpdb->prefix}comments.comment_post_ID AND ( {$wpdb->prefix}posts.post_type = 'product' OR {$wpdb->prefix}posts.post_type = 'product_variation' ) SET {$wpdb->prefix}comments.comment_type = 'review' WHERE {$wpdb->prefix}comments.comment_type = ''"
	);
}

/**
 * Update DB Version.
 *
 * @return void
 */
function wc_update_350_db_version() {
	WC_Install::update_db_version( '3.5.0' );
}

/**
 * Drop the fk_wc_download_log_permission_id FK as we use a new one with the table and blog prefix for MS compatibility.
 *
 * @return void
 */
function wc_update_352_drop_download_log_fk() {
	global $wpdb;

	$create_table_sql = $wpdb->get_var( "SHOW CREATE TABLE {$wpdb->prefix}wc_download_log", 1 );

	if ( ! empty( $create_table_sql ) ) {
		if ( strpos( $create_table_sql, 'CONSTRAINT `fk_wc_download_log_permission_id` FOREIGN KEY' ) !== false ) {
			$wpdb->query( "ALTER TABLE {$wpdb->prefix}wc_download_log DROP FOREIGN KEY fk_wc_download_log_permission_id" ); // phpcs:ignore WordPress.WP.PreparedSQL.NotPrepared
		}
	}
}

/**
 * Remove edit_user capabilities from shop managers and use "translated" capabilities instead.
 * See wc_shop_manager_has_capability function.
 *
 * @return void
 */
function wc_update_354_modify_shop_manager_caps() {
	global $wp_roles;

	if ( ! class_exists( 'WP_Roles' ) ) {
		return;
	}

	if ( ! isset( $wp_roles ) ) {
		$wp_roles = new WP_Roles(); // @codingStandardsIgnoreLine
	}

	$wp_roles->remove_cap( 'shop_manager', 'edit_users' );
}

/**
 * Update DB Version.
 *
 * @return void
 */
function wc_update_354_db_version() {
	WC_Install::update_db_version( '3.5.4' );
}

/**
 * Update product lookup tables in bulk.
 *
 * @return void
 */
function wc_update_360_product_lookup_tables() {
	wc_update_product_lookup_tables();
}

/**
 * Renames ordering meta to be consistent across taxonomies.
 *
 * @return void
 */
function wc_update_360_term_meta() {
	global $wpdb;

	$wpdb->query( "UPDATE {$wpdb->termmeta} SET meta_key = 'order' WHERE meta_key LIKE 'order_pa_%';" );
}

/**
 * Add new user_order_remaining_expires to speed up user download permission fetching.
 *
 * @return void
 */
function wc_update_360_downloadable_product_permissions_index() {
	global $wpdb;

	$index_exists = $wpdb->get_row( "SHOW INDEX FROM {$wpdb->prefix}woocommerce_downloadable_product_permissions WHERE key_name = 'user_order_remaining_expires'" );

	if ( is_null( $index_exists ) ) {
		$wpdb->query( "ALTER TABLE {$wpdb->prefix}woocommerce_downloadable_product_permissions ADD INDEX user_order_remaining_expires (user_id,order_id,downloads_remaining,access_expires)" );
	}
}

/**
 * Update DB Version.
 *
 * @return void
 */
function wc_update_360_db_version() {
	WC_Install::update_db_version( '3.6.0' );
}

/**
 * Put tax classes into a DB table.
 *
 * @return void
 */
function wc_update_370_tax_rate_classes() {
	global $wpdb;

	$classes = array_map( 'trim', explode( "\n", get_option( 'woocommerce_tax_classes' ) ) );

	if ( $classes ) {
		foreach ( $classes as $class ) {
			if ( empty( $class ) ) {
				continue;
			}
			WC_Tax::create_tax_class( $class );
		}
	}
	delete_option( 'woocommerce_tax_classes' );
}

/**
 * Update currency settings for 3.7.0
 *
 * @return void
 */
function wc_update_370_mro_std_currency() {
	global $wpdb;

	// Fix currency settings for MRU and STN currency.
	$current_currency = get_option( 'woocommerce_currency' );

	if ( 'MRO' === $current_currency ) {
		update_option( 'woocommerce_currency', 'MRU' );
	}

	if ( 'STD' === $current_currency ) {
		update_option( 'woocommerce_currency', 'STN' );
	}

	// Update MRU currency code.
	$wpdb->update(
		$wpdb->postmeta,
		array(
			'meta_value' => 'MRU', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		),
		array(
			'meta_key'   => '_order_currency', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => 'MRO', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);

	// Update STN currency code.
	$wpdb->update(
		$wpdb->postmeta,
		array(
			'meta_value' => 'STN', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		),
		array(
			'meta_key'   => '_order_currency', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => 'STD', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
}

/**
 * Update DB Version.
 *
 * @return void
 */
function wc_update_370_db_version() {
	WC_Install::update_db_version( '3.7.0' );
}

/**
 * We've moved the MaxMind database to a new location, as per the TOS' requirement that the database not
 * be publicly accessible.
 *
 * @return void
 */
function wc_update_390_move_maxmind_database() {
	// Make sure to use all of the correct filters to pull the local database path.
	$old_path = apply_filters( 'woocommerce_geolocation_local_database_path', WP_CONTENT_DIR . '/uploads/GeoLite2-Country.mmdb', 2 );

	// Generate a prefix for the old file and store it in the integration as it would expect it.
	$prefix = wp_generate_password( 32, false );
	update_option( 'woocommerce_maxmind_geolocation_settings', array( 'database_prefix' => $prefix ) );

	// Generate the new path in the same way that the integration will.
	$uploads_dir = wp_upload_dir();
	$new_path    = trailingslashit( $uploads_dir['basedir'] ) . 'woocommerce_uploads/' . $prefix . '-GeoLite2-Country.mmdb';
	$new_path    = apply_filters( 'woocommerce_geolocation_local_database_path', $new_path, 2 );
	$new_path    = apply_filters( 'woocommerce_maxmind_geolocation_database_path', $new_path );

	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	@rename( $old_path, $new_path );
}

/**
 * So that we can best meet MaxMind's TOS, the geolocation database update cron should run once per 15 days.
 *
 * @return void
 */
function wc_update_390_change_geolocation_database_update_cron() {
	wp_clear_scheduled_hook( 'woocommerce_geoip_updater' );
	wp_schedule_event( time() + ( DAY_IN_SECONDS * 15 ), 'fifteendays', 'woocommerce_geoip_updater' );
}

/**
 * Update DB version.
 *
 * @return void
 */
function wc_update_390_db_version() {
	WC_Install::update_db_version( '3.9.0' );
}

/**
 * Increase column size
 *
 * @return void
 */
function wc_update_400_increase_size_of_column() {
	global $wpdb;
	$wpdb->query( "ALTER TABLE {$wpdb->prefix}wc_product_meta_lookup MODIFY COLUMN `min_price` decimal(19,4) NULL default NULL" );
	$wpdb->query( "ALTER TABLE {$wpdb->prefix}wc_product_meta_lookup MODIFY COLUMN `max_price` decimal(19,4) NULL default NULL" );
}

/**
 * Reset ActionScheduler migration status. Needs AS >= 3.0 shipped with WC >= 4.0.
 *
 * @return void
 */
function wc_update_400_reset_action_scheduler_migration_status() {
	if (
		class_exists( 'ActionScheduler_DataController' ) &&
		method_exists( 'ActionScheduler_DataController', 'mark_migration_incomplete' ) // @phpstan-ignore function.alreadyNarrowedType
	) {
		\ActionScheduler_DataController::mark_migration_incomplete();
	}
}

/**
 * Update DB version.
 *
 * @return void
 */
function wc_update_400_db_version() {
	WC_Install::update_db_version( '4.0.0' );
}

/**
 * Register attributes as terms for variable products, in increments of 100 products.
 *
 * This migration was added to support a new mechanism to improve the filtering of
 * variable products by attribute (https://github.com/woocommerce/woocommerce/pull/26260),
 * however that mechanism was later reverted (https://github.com/woocommerce/woocommerce/pull/27625)
 * due to numerous issues found. Thus the migration is no longer needed.
 *
 * @return bool true if the migration needs to be run again.
 */
function wc_update_440_insert_attribute_terms_for_variable_products() {
	return false;
}

/**
 * Update DB version.
 *
 * @return void
 */
function wc_update_440_db_version() {
	WC_Install::update_db_version( '4.4.0' );
}

/**
 * Update DB version to 4.5.0.
 *
 * @return void
 */
function wc_update_450_db_version() {
	WC_Install::update_db_version( '4.5.0' );
}

/**
 * Sanitize all coupons code.
 *
 * @return bool True to run again, false if completed.
 */
function wc_update_450_sanitize_coupons_code() {
	global $wpdb;

	$coupon_id      = 0;
	$last_coupon_id = get_option( 'woocommerce_update_450_last_coupon_id', '0' );

	$coupons = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT ID, post_title FROM $wpdb->posts WHERE ID > %d AND post_type = 'shop_coupon' LIMIT 10",
			$last_coupon_id
		),
		ARRAY_A
	);

	$codes_changed = false;
	$encode_emoji  = in_array( $wpdb->get_col_charset( $wpdb->posts, 'post_title' ), array( 'utf8', 'utf8mb3' ), true );

	foreach ( $coupons as $key => $data ) {
		$coupon_id = intval( $data['ID'] );
		$code      = wc_sanitize_coupon_code( $data['post_title'] );

		// Like coupon saves, keep emoji encoded when the column can't store them.
		if ( $encode_emoji ) {
			$code = wp_encode_emoji( $code );
		}

		if ( ! empty( $code ) && $data['post_title'] !== $code ) {
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_title' => $code,
				),
				array(
					'ID' => $coupon_id,
				),
				array(
					'%s',
				),
				array(
					'%d',
				)
			);

			// Clean post cache.
			clean_post_cache( $coupon_id );
			$codes_changed = true;
		}
	}

	// Remember the rewrite for the last batch, which is where the lookup cache is cleaned.
	if ( $codes_changed ) {
		update_option( 'woocommerce_update_450_codes_changed', 'yes' );
	}

	// Start the run again.
	if ( $coupon_id ) {
		return update_option( 'woocommerce_update_450_last_coupon_id', $coupon_id );
	}

	delete_option( 'woocommerce_update_450_last_coupon_id' );

	/*
	 * A rewritten code leaves its lookup entry behind under the old spelling, and those keys
	 * cannot be deleted one by one: wc_get_coupon_id_by_code() hashes the caller's raw input, so
	 * an entry can be keyed on a representation this function never sees. Rotating the group is
	 * what reaches all of them, and it runs here, once per migration, rather than in every batch
	 * that happened to rewrite something.
	 */
	if ( 'yes' === get_option( 'woocommerce_update_450_codes_changed' ) ) {
		delete_option( 'woocommerce_update_450_codes_changed' );
		wc_get_container()->get( CouponCodeLookupInvalidator::class )->invalidate_all();
	}

	return false;
}

/**
 * Fixes product review count that might have been incorrect.
 *
 * See @link https://github.com/woocommerce/woocommerce/issues/27688.
 *
 * @return bool True to run again, false if completed.
 */
function wc_update_500_fix_product_review_count() {
	global $wpdb;

	$product_id      = 0;
	$last_product_id = get_option( 'woocommerce_update_500_last_product_id', '0' );

	$products_data = $wpdb->get_results(
		$wpdb->prepare(
			"
				SELECT post_id, meta_value
				FROM $wpdb->postmeta
				JOIN $wpdb->posts
					ON $wpdb->postmeta.post_id = $wpdb->posts.ID
				WHERE
					post_type = 'product'
					AND post_status = 'publish'
					AND post_id > %d
					AND meta_key = '_wc_review_count'
				ORDER BY post_id ASC
				LIMIT 10
			",
			$last_product_id
		),
		ARRAY_A
	);

	if ( empty( $products_data ) ) {
		delete_option( 'woocommerce_update_500_last_product_id' );
		return false;
	}

	$product_ids_to_check = array_column( $products_data, 'post_id' );
	$actual_review_counts = WC_Comments::get_review_counts_for_product_ids( $product_ids_to_check );

	foreach ( $products_data as $product_data ) {
		$product_id           = intval( $product_data['post_id'] );
		$current_review_count = intval( $product_data['meta_value'] );

		if ( intval( $actual_review_counts[ $product_id ] ) !== $current_review_count ) {
			WC_Comments::maybe_update_product_average_rating( $product_id );
		}
	}

	// Start the run again.
	if ( $product_id ) {
		return update_option( 'woocommerce_update_500_last_product_id', $product_id );
	}

	delete_option( 'woocommerce_update_500_last_product_id' );
	return false;
}

/**
 * Update DB version to 5.0.0.
 *
 * @return void
 */
function wc_update_500_db_version() {
	WC_Install::update_db_version( '5.0.0' );
}

// phpcs:disable Squiz.Commenting.FunctionComment.InvalidReturnVoid -- return statement is in a nested function, not this one.
/**
 * Creates the refund and returns policy page.
 *
 * See @link https://github.com/woocommerce/woocommerce/issues/29235.
 *
 * @return void
 */
function wc_update_560_create_refund_returns_page() {
// phpcs:enable Squiz.Commenting.FunctionComment.InvalidReturnVoid
	/**
	 * Filter on the pages created to return what we expect.
	 *
	 * @param array $pages The default WC pages.
	 * @return array
	 */
	function filter_created_pages( $pages ) {
		$page_to_create = array( 'refund_returns' );

		return array_intersect_key( $pages, array_flip( $page_to_create ) );
	}

	add_filter( 'woocommerce_create_pages', 'filter_created_pages' );

	WC_Install::create_pages();

	remove_filter( 'woocommerce_create_pages', 'filter_created_pages' );
}

/**
 * Update DB version to 5.6.0.
 *
 * @return void
 */
function wc_update_560_db_version() {
	WC_Install::update_db_version( '5.6.0' );
}

/**
 * Migrate rate limit options to the new table.
 *
 * See @link https://github.com/woocommerce/woocommerce/issues/27103.
 *
 * @return void
 */
function wc_update_600_migrate_rate_limit_options() {
	global $wpdb;

	$rate_limits   = $wpdb->get_results(
		"
			SELECT option_name, option_value
			FROM $wpdb->options
			WHERE option_name LIKE 'woocommerce_rate_limit_add_payment_method_%'
		",
		ARRAY_A
	);
	$prefix_length = strlen( 'woocommerce_rate_limit_' );

	foreach ( $rate_limits as $rate_limit ) {
		$new_delay = (int) $rate_limit['option_value'] - time();

		// Migrate the limit if it hasn't expired yet.
		if ( 0 < $new_delay ) {
			$action_id = substr( $rate_limit['option_name'], $prefix_length );
			WC_Rate_Limiter::set_rate_limit( $action_id, $new_delay );
		}

		delete_option( $rate_limit['option_name'] );
	}
}

/**
 * Update DB version to 6.0.0.
 *
 * @return void
 */
function wc_update_600_db_version() {
	WC_Install::update_db_version( '6.0.0' );
}

/**
 * Create the product attributes lookup table and initiate its filling,
 * unless the table had been already created manually (via the tools page).
 *
 * @return false Always false, since the LookupDataStore class handles all the data filling process.
 */
function wc_update_630_create_product_attributes_lookup_table() {
	$data_store       = wc_get_container()->get( LookupDataStore::class );
	$data_regenerator = wc_get_container()->get( DataRegenerator::class );

	/**
	 * If the table exists and contains data, it was manually created by user before the migration ran.
	 * If the table exists but is empty, it was likely created right now via dbDelta, so a table regenerations is needed (unless one is in progress already).
	 */
	if ( ! $data_store->check_lookup_table_exists() || ( ! $data_store->lookup_table_has_data() && ! $data_store->regeneration_is_in_progress() ) ) {
		$data_regenerator->initiate_regeneration();
	}

	return false;
}

/**
 *
 * Update DB version to 6.3.0.
 *
 * @return void
 */
function wc_update_630_db_version() {
	WC_Install::update_db_version( '6.3.0' );
}

/**
 * Create the primary key for the product attributes lookup table if it doesn't exist already.
 *
 * @return bool Always false.
 */
function wc_update_640_add_primary_key_to_product_attributes_lookup_table() {
	wc_get_container()->get( DataRegenerator::class )->create_table_primary_index();

	return false;
}

/**
 *
 * Update DB version to 6.4.0.
 *
 * @return void
 */
function wc_update_640_db_version() {
	WC_Install::update_db_version( '6.4.0' );
}

/**
 * Add the standard WooCommerce upload directories to the Approved Product Download Directories list
 * and start populating it based on existing product download URLs, but do not enable the feature
 * (for existing installations, a site admin should review and make a conscious decision to enable).
 *
 * @return void
 */
function wc_update_650_approved_download_directories() {
	$directory_sync = wc_get_container()->get( Download_Directories_Sync::class );
	$directory_sync->init_hooks();
	$directory_sync->init_feature( true, false );
}

/**
 * In some cases, the approved download directories table may not have been successfully created during the update to
 * 6.5.0. If this was the case we will need to re-initialize the feature.
 *
 * @return void
 */
function wc_update_651_approved_download_directories() {
	global $wpdb;

	$download_directories = wc_get_container()->get( Download_Directories::class );
	$directory_sync       = wc_get_container()->get( Download_Directories_Sync::class );

	// Check if at least 1 row exists, without scanning the entire table.
	$is_populated = (bool) $wpdb->get_var(
		'SELECT 1 FROM ' . $download_directories->get_table() . ' LIMIT 1'
	);

	// If the table contains rules (or does not yet, but a sync is in-progress) we should do nothing else at this point.
	if ( $is_populated || $directory_sync->in_progress() ) {
		return;
	}

	// Otherwise, it seems reasonable to assume that the feature was not initialized as expected during the update to
	// 6.5.0. Let's give that another try.
	$directory_sync->init_hooks();
	$directory_sync->init_feature( true, false );
}

/**
 * Purges the comments count cache after 6.7.0 split reviews from the comments page.
 *
 * @return void
 */
function wc_update_670_purge_comments_count_cache() {
	if ( ! is_callable( 'WC_Comments::delete_comments_count_cache' ) ) {
		return;
	}

	WC_Comments::delete_comments_count_cache();
}
/**
 * Remove unnecessary foreign keys.
 *
 * @return void
 */
function wc_update_700_remove_download_log_fk() {
	global $wpdb;

	$create_table_sql = $wpdb->get_var( "SHOW CREATE TABLE {$wpdb->prefix}wc_download_log", 1 );

	if ( ! empty( $create_table_sql ) ) {
		if ( preg_match_all( '/CONSTRAINT `([^`]*)` FOREIGN KEY/', $create_table_sql, $matches ) && ! empty( $matches[1] ) ) {
			foreach ( $matches[1] as $foreign_key_name ) {
				$wpdb->query( "ALTER TABLE {$wpdb->prefix}wc_download_log DROP FOREIGN KEY `{$foreign_key_name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
	}
}

/**
 * Remove the transient data for recommended marketing extensions.
 *
 * @return void
 */
function wc_update_700_remove_recommended_marketing_plugins_transient() {
	delete_transient( 'wc_marketing_recommended_plugins' );
}

/**
 * Update the New Zealand state codes in the database
 * after they were updated in code to the CLDR standard.
 *
 * @return bool True if there are more records that need to be migrated, false otherwise.
 */
function wc_update_721_adjust_new_zealand_states() {
	return MigrationHelper::migrate_country_states(
		'NZ',
		array(
			'NL' => 'NTL',
			'AK' => 'AUK',
			'WA' => 'WKO',
			'BP' => 'BOP',
			'TK' => 'TKI',
			'GI' => 'GIS',
			'HB' => 'HKB',
			'MW' => 'MWT',
			'WE' => 'WGN',
			'NS' => 'NSN',
			'MB' => 'MBH',
			'TM' => 'TAS',
			'WC' => 'WTC',
			'CT' => 'CAN',
			'OT' => 'OTA',
			'SL' => 'STL',
		)
	);
}

/**
 * Update the Ukraine state codes in the database
 * after they were updated in code to the CLDR standard.
 *
 * @return bool True if there are more records that need to be migrated, false otherwise.
 */
function wc_update_721_adjust_ukraine_states() {
	return MigrationHelper::migrate_country_states(
		'UA',
		array(
			'VN' => 'UA05',
			'LH' => 'UA09',
			'VL' => 'UA07',
			'DP' => 'UA12',
			'DT' => 'UA14',
			'ZT' => 'UA18',
			'ZK' => 'UA21',
			'ZP' => 'UA23',
			'IF' => 'UA26',
			'KV' => 'UA32',
			'KH' => 'UA35',
			'LV' => 'UA46',
			'MY' => 'UA48',
			'OD' => 'UA51',
			'PL' => 'UA53',
			'RV' => 'UA56',
			'SM' => 'UA59',
			'TP' => 'UA61',
			'KK' => 'UA63',
			'KS' => 'UA65',
			'KM' => 'UA68',
			'CK' => 'UA71',
			'CH' => 'UA74',
			'CV' => 'UA77',
		)
	);
}

/**
 * Update the New Zealand state codes in the database after they were updated in code to the CLDR standard.
 *
 * This is a simple wrapper for the corresponding 7.2.1 update function. The reason we do this (instead of
 * reusing the original function directly) is for better traceability in the Action Scheduler log, in case
 * of problems.
 *
 * @return bool True if there are more records that need to be migrated, false otherwise.
 */
function wc_update_722_adjust_new_zealand_states() {
	return wc_update_721_adjust_new_zealand_states();
}

/**
 * Update the Ukraine state codes in the database after they were updated in code to the CLDR standard.
 *
 * This is a simple wrapper for the corresponding 7.2.1 update function. The reason we do this (instead of
 * reusing the original function directly) is for better traceability in the Action Scheduler log, in case
 * of problems.
 *
 * @return bool True if there are more records that need to be migrated, false otherwise.
 */
function wc_update_722_adjust_ukraine_states() {
	return wc_update_721_adjust_ukraine_states();
}

/**
 * Add new columns date_paid and date_completed to wp_wc_order_stats table in order to provide the option
 * of using the dates in the reports
 *
 * @return void
 */
function wc_update_750_add_columns_to_order_stats_table() {
	global $wpdb;

	$wpdb->query(
		"UPDATE {$wpdb->prefix}wc_order_stats AS order_stats
		INNER JOIN {$wpdb->postmeta} AS postmeta
			ON postmeta.post_id = order_stats.order_id
			and postmeta.meta_key = '_date_paid'
		SET order_stats.date_paid = IFNULL(FROM_UNIXTIME(postmeta.meta_value), '0000-00-00 00:00:00');"
	);

	$wpdb->query(
		"UPDATE {$wpdb->prefix}wc_order_stats AS order_stats
		INNER JOIN {$wpdb->postmeta} AS postmeta
			ON postmeta.post_id = order_stats.order_id
			and postmeta.meta_key = '_date_completed'
		SET order_stats.date_completed = IFNULL(FROM_UNIXTIME(postmeta.meta_value), '0000-00-00 00:00:00');"
	);
}

/**
 * Disable the experimental product management experience.
 *
 * @return void
 */
function wc_update_750_disable_new_product_management_experience() {
	if ( 'yes' === get_option( 'woocommerce_new_product_management_enabled' ) ) {
		update_option( 'woocommerce_new_product_management_enabled', 'no' );
	}
}

/**
 * Remove the multichannel marketing feature flag and options. This feature is now enabled by default.
 *
 * @return void
 */
function wc_update_770_remove_multichannel_marketing_feature_options() {
	delete_option( 'woocommerce_multichannel_marketing_enabled' );
	delete_option( 'woocommerce_marketing_overview_welcome_hidden' );
}

/**
 * Set a flag to indicate whether the blockified Product Grid Block should be used as a template.
 *
 * @return void
 */
function wc_update_790_blockified_product_grid_block() {
	update_option( BlockOptions::WC_BLOCK_USE_BLOCKIFIED_PRODUCT_GRID_BLOCK_AS_TEMPLATE, wc_bool_to_string( false ) );
}

/**
 * Migrate transaction data which was being incorrectly stored in the postmeta table to HPOS tables.
 *
 * @return bool Whether there are pending migration records.
 */
function wc_update_810_migrate_transactional_metadata_for_hpos() {
	global $wpdb;

	$data_synchronizer = wc_get_container()->get( DataSynchronizer::class );
	if ( ! $data_synchronizer->get_table_exists() ) {
		return false;
	}

	$orders_table      = OrdersTableDataStore::get_orders_table_name();
	$orders_meta_table = OrdersTableDataStore::get_meta_table_name();

	/**
	 * We are migrating payment_tokens meta that is stored in wp_postmeta table to the HPOS table. To do this with minimum db ops:
	 * 1. We join postmeta table with wc_orders table directly, this filters out orders that are yet to be migrated and any post with non-order post type.
	 * 2. A combination of filter on wc_orders_meta.meta_key = _payment_tokens in the join condition itself, along with a null check in a WHERE condition, allows us to only get the orders where the meta is not yet migrated.
	 */
	$select_query = "
SELECT post_id, '_payment_tokens', {$wpdb->postmeta}.meta_value
FROM {$wpdb->postmeta}
JOIN $orders_table ON {$wpdb->postmeta}.post_id = $orders_table.id
LEFT JOIN $orders_meta_table ON $orders_meta_table.order_id = $orders_table.id AND $orders_meta_table.meta_key = '_payment_tokens'
WHERE
	{$wpdb->postmeta}.meta_key = '_payment_tokens'
	AND $orders_meta_table.order_id IS NULL
	";

	// No need to get the data in application, we can insert directly. Sync setting does not matter as this data already exist in the post table. Limit the batch size to 250.
	$query =
		"
INSERT INTO $orders_meta_table (order_id, meta_key, meta_value)
$select_query
LIMIT 250
";
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- No user input in the query, everything hardcoded.
	$wpdb->query( $query );

	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- No user input in the query, everything hardcoded.
	$has_pending = $wpdb->query( "$select_query LIMIT 1;" );

	return ! empty( $has_pending );
}

/**
 * Rename the checkout template to page-checkout.
 *
 * @return void
 */
function wc_update_830_rename_checkout_template() {
	$template = get_block_template( BlockTemplateUtils::PLUGIN_SLUG . '//checkout', 'wp_template' );

	if ( $template && ! empty( $template->wp_id ) ) {
		if ( ! defined( 'WP_POST_REVISIONS' ) ) {
			define( 'WP_POST_REVISIONS', false );
		}
		wp_update_post(
			array(
				'ID'        => $template->wp_id,
				'post_name' => 'page-checkout',
			)
		);
	}
}

/**
 * Rename the cart template to page-cart.
 *
 * @return void
 */
function wc_update_830_rename_cart_template() {
	$template = get_block_template( BlockTemplateUtils::PLUGIN_SLUG . '//cart', 'wp_template' );

	if ( $template && ! empty( $template->wp_id ) ) {
		if ( ! defined( 'WP_POST_REVISIONS' ) ) {
			define( 'WP_POST_REVISIONS', false );
		}
		wp_update_post(
			array(
				'ID'        => $template->wp_id,
				'post_name' => 'page-cart',
			)
		);
	}
}

/**
 * Remove the transient data for recommended marketing extensions.
 *
 * This is removed because it is not used anymore.
 * It is replaced by `woocommerce_admin_marketing_recommendations_specs` transient that is created by `MarketingRecommendationsDataSourcePoller`.
 *
 * @return void
 */
function wc_update_860_remove_recommended_marketing_plugins_transient() {
	delete_transient( 'wc_marketing_recommended_plugins' );
}

/**
 * Create an .htaccess file and an empty index.html file to prevent listing of the default transient files directory,
 * if the directory exists.
 *
 * @return void
 */
function wc_update_870_prevent_listing_of_transient_files_directory() {
	$default_transient_files_dir = untrailingslashit( wp_upload_dir()['basedir'] ) . '/woocommerce_transient_files';
	if ( ! is_dir( $default_transient_files_dir ) ) {
		return;
	}

	// Use a direct filesystem: the transient files directory is inside wp-content/uploads and is
	// web-server writable, so honoring FS_METHOD is unnecessary and breaks on FTP-without-credentials setups.
	try {
		$wp_filesystem = FilesystemUtil::get_wp_filesystem_direct();
		$wp_filesystem->put_contents( $default_transient_files_dir . '/.htaccess', 'deny from all' );
		$wp_filesystem->put_contents( $default_transient_files_dir . '/index.html', '' );
	} catch ( \Exception $exception ) {
		// Best-effort: the directory remains usable without the no-listing files, but log so the failure leaves a trace.
		error_log( 'WooCommerce: wc_update_870 could not write transient files directory protection files: ' . $exception->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

/**
 * If it exists, remove the inbox note that asks users to connect to `Woo.com`.
 *
 * @return void
 */
function wc_update_890_update_connect_to_woocommerce_note() {
	$note = Notes::get_note_by_name( WooSubscriptionsNotes::CONNECTION_NOTE_NAME );
	if ( ! is_a( $note, 'Automattic\WooCommerce\Admin\Notes\Note' ) ) {
		return;
	}
	if ( ! str_contains( $note->get_title(), 'Woo.com' ) ) {
		return;
	}
	if ( $note->get_status() !== Note::E_WC_ADMIN_NOTE_SNOOZED && $note->get_status() !== Note::E_WC_ADMIN_NOTE_UNACTIONED ) {
		return;
	}
	Notes::delete_notes_with_name( WooSubscriptionsNotes::CONNECTION_NOTE_NAME );
}

/**
 * Disables the PayPal Standard gateway for stores that aren't using it.
 *
 * PayPal Standard has been deprecated since WooCommerce 5.5, but there are some stores that have it showing up in their
 * list of available Payment methods even if it's not setup. In WooCommerce 8.9 we will disable PayPal Standard for those stores
 * to reduce the amount of new connections to the legacy gateway.
 *
 * Shows an admin notice to inform the store owner that PayPal Standard has been disabled and suggests installing PayPal Payments.
 *
 * @return void
 */
function wc_update_890_update_paypal_standard_load_eligibility() {
	$paypal = class_exists( 'WC_Gateway_Paypal' ) ? WC_Gateway_Paypal::get_instance() : null;

	if ( ! $paypal ) {
		return;
	}

	// If PayPal is enabled or set to load, but the store hasn't setup PayPal Standard live API keys and doesn't have any PayPal Orders, disable it.
	if ( ( 'yes' === $paypal->enabled || 'yes' === $paypal->get_option( '_should_load' ) ) && ! $paypal->get_option( 'api_username' ) && ! $paypal->has_paypal_orders() ) {
		$paypal->update_option( '_should_load', wc_bool_to_string( false ) );
	}
}

/**
 * Create the woocommerce_history_of_autoinstalled_plugins option if it doesn't exist
 * as a copy of woocommerce_autoinstalled_plugins if it exists.
 *
 * @return void
 */
function wc_update_891_create_plugin_autoinstall_history_option() {
	$autoinstalled_plugins_history_info = get_site_option( 'woocommerce_history_of_autoinstalled_plugins' );
	if ( false === $autoinstalled_plugins_history_info ) {
		$autoinstalled_plugins_info = get_site_option( 'woocommerce_autoinstalled_plugins' );
		if ( false !== $autoinstalled_plugins_info ) {
			update_site_option( 'woocommerce_history_of_autoinstalled_plugins', $autoinstalled_plugins_info );
		}
	}
}

/**
 * Add woocommerce_show_lys_tour.
 *
 * @return void
 */
function wc_update_910_add_launch_your_store_tour_option() {
	add_option( 'woocommerce_show_lys_tour', 'yes' );
}

/**
 * Add woocommerce_hooked_blocks_version option for existing stores that are using a theme that supports the Block Hooks API
 *
 * @return void
 */
function wc_update_920_add_wc_hooked_blocks_version_option() {
	if ( ! wp_is_block_theme() && ! current_theme_supports( 'block-template-parts' ) ) {
		return;
	}

	$option_name  = 'woocommerce_hooked_blocks_version';
	$option_value = get_option( $option_name );

	// If the option already exists, we don't need to do anything.
	if ( false !== $option_value ) {
		return;
	}

	/**
	 * A list of theme slugs to execute this with.
	 * We are applying this filter to allow for the list to be extended by third-parties who were already using it.
	 *
	 * @since 8.4.0
	 */
	$theme_include_list               = apply_filters( 'woocommerce_hooked_blocks_theme_include_list', array( 'Twenty Twenty-Four', 'Twenty Twenty-Three', 'Twenty Twenty-Two', 'Tsubaki', 'Zaino', 'Thriving Artist', 'Amulet', 'Tazza' ) );
	$active_theme_name                = wp_get_theme()->get( 'Name' );
	$should_set_hooked_blocks_version = in_array( $active_theme_name, $theme_include_list, true );

	if ( $should_set_hooked_blocks_version ) {
		// Set 8.4.0 as the version for existing stores that are using a theme that supports the Block Hooks API.
		// This will ensure that the Block Hooks API is enabled for these stores and works as expected.
		// Existing stores that aren't running approved block themes will not have the Block Hooks API enabled.
		add_option( $option_name, '8.4.0' );
	} else {
		// For block themes that aren't approved themes set this option to "no" to completely disable hooked blocks.
		// This means we can assume the absence of the option is when a site is switching from a classic theme to a block theme for the first time.
		// Note: We have to use "no" instead of false since the latter is the default value for the option if it doesn't exist.
		add_option( $option_name, 'no' );
	}
}

/**
 * Remove user meta associated with the keys '_last_order', '_order_count' and '_money_spent'.
 *
 * New keys are now used for these, to improve compatibility with multisite networks.
 *
 * @return void
 */
function wc_update_910_remove_obsolete_user_meta() {
	global $wpdb;

	$deletions = $wpdb->query(
		"
		DELETE FROM $wpdb->usermeta
		WHERE meta_key IN (
			'_last_order',
			'_order_count',
			'_money_spent'
		)
	"
	);

	$logger = wc_get_logger();

	if ( null === $logger ) {
		return;
	}

	if ( false === $deletions ) {
		$logger->notice(
			'During the update to 9.1.0, WooCommerce attempted to remove user meta with the keys "_last_order", "_order_count" and "_money_spent" but was unable to do so.',
			array(
				'source' => 'wc-updater',
			)
		);
	} else {
		$logger->info(
			sprintf(
				1 === $deletions
					? 'During the update to 9.1.0, WooCommerce removed %d user meta row associated with the meta keys "_last_order", "_order_count" or "_money_spent".'
					: 'During the update to 9.1.0, WooCommerce removed %d user meta rows associated with the meta keys "_last_order", "_order_count" or "_money_spent".',
				number_format_i18n( $deletions )
			),
			array(
				'source' => 'wc-updater',
			)
		);
	}
}

/**
 * Add woocommerce_coming_soon option when it is not currently present.
 *
 * @return void
 */
function wc_update_930_add_woocommerce_coming_soon_option() {
	add_option( 'woocommerce_coming_soon', 'no' );
}

/**
 * Migrate Launch Your Store tour meta keys to the woocommerce_meta user data fields.
 *
 * @return void
 */
function wc_update_930_migrate_user_meta_for_launch_your_store_tour() {
	// Rename `woocommerce_launch_your_store_tour_hidden` meta key to `woocommerce_admin_launch_your_store_tour_hidden`.
	global $wpdb;
	$wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->usermeta}
			SET meta_key = %s
			WHERE meta_key = %s",
			'woocommerce_admin_launch_your_store_tour_hidden',
			'woocommerce_launch_your_store_tour_hidden'
		)
	);

	// Rename `woocommerce_coming_soon_banner_dismissed` meta key to `woocommerce_admin_coming_soon_banner_dismissed`.
	$wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->usermeta}
			SET meta_key = %s
			WHERE meta_key = %s",
			'woocommerce_admin_coming_soon_banner_dismissed',
			'woocommerce_coming_soon_banner_dismissed'
		)
	);
}

/**
 * Recreate FTS index if it already exists, so that phone number can be added to the index.
 *
 * @return void
 */
function wc_update_940_add_phone_to_order_address_fts_index(): void {
	$fts_already_exists = get_option( CustomOrdersTableController::HPOS_FTS_ADDRESS_INDEX_CREATED_OPTION ) === 'yes';
	if ( ! $fts_already_exists ) {
		return;
	}

	$hpos_controller = wc_get_container()->get( CustomOrdersTableController::class );
	$result          = $hpos_controller->recreate_order_address_fts_index();
	if ( ! $result['status'] ) {
		if ( class_exists( 'WC_Admin_Settings ' ) ) {
			WC_Admin_Settings::add_error( $result['message'] );
		}
	}
}

/**
 * Remove user meta associated with the key 'woocommerce_admin_help_panel_highlight_shown'.
 *
 * This key is no longer needed since the help panel spotlight tour has been removed.
 *
 * @return void
 */
function wc_update_940_remove_help_panel_highlight_shown() {
	global $wpdb;

	$meta_key = 'woocommerce_admin_help_panel_highlight_shown';

	$deletions = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM $wpdb->usermeta WHERE meta_key = %s",
			$meta_key
		)
	);

	// Get the WooCommerce logger to track the results of the deletion.
	$logger = wc_get_logger();

	if ( null === $logger ) {
		return;
	}

	if ( false === $deletions ) {
		$logger->notice(
			'During the update to 9.4.0, WooCommerce attempted to remove user meta with the key "woocommerce_admin_help_panel_highlight_shown", but was unable to do so.',
			array(
				'source' => 'wc-updater',
			)
		);
	} else {
		$logger->info(
			sprintf(
				1 === $deletions
					? 'During the update to 9.4.0, WooCommerce removed %d user meta row associated with the meta key "woocommerce_admin_help_panel_highlight_shown".'
					: 'During the update to 9.4.0, WooCommerce removed %d user meta rows associated with the meta key "woocommerce_admin_help_panel_highlight_shown".',
				number_format_i18n( $deletions )
			),
			array(
				'source' => 'wc-updater',
			)
		);
	}
}

/**
 * Set multisite customer visibility option for existing sites.
 *
 * If WooCommerce is updated from an earlier version to 10.0.0, and if it is a multisite network,
 * then set 'woocommerce_network_wide_customers' to 'yes' (but only if it has not already been
 * set).
 *
 * This preserves WooCommerce's historic handling of cross-network user visibility for existing
 * networks. New sites, or sites that are newly turned into networks at some later point, will
 * instead use updated and stricter handling.
 *
 * @return void
 */
function wc_update_1000_multisite_visibility_setting(): void {
	if ( ! is_multisite() ) {
		return;
	}

	$existing_site_option = get_site_option( 'woocommerce_network_wide_customers', '' );

	if ( is_string( $existing_site_option ) && strlen( $existing_site_option ) > 0 ) {
		return;
	}

	update_site_option( 'woocommerce_network_wide_customers', 'yes' );
}

/**
 * Autoloads woocommerce_allow_tracking option.
 *
 * @return void
 */
function wc_update_950_tracking_option_autoload() {
	$options = array(
		'woocommerce_allow_tracking' => 'yes',
	);
	wp_set_option_autoload_values( $options );
}

/**
 * Update the base color for emails as part of the WooCommerce rebranding,
 * but only if the user hasn't specified a custom color.
 *
 * @return void
 */
function wc_update_961_migrate_default_email_base_color() {
	$color = get_option( 'woocommerce_email_base_color' );
	if ( '#7f54b3' === $color ) {
		update_option( 'woocommerce_email_base_color', '#720eec' );
	}
}

/**
 * Add old refunded order items to the product_lookup_table.
 *
 * @return void
 */
function wc_update_1020_add_old_refunded_order_items_to_product_lookup_table() {
	global $wpdb;

	// Get every order ID where:
	// 1. the total sales is less than 0, and
	// 2. is not refunded shipping fee only, and
	// 3. is not refunded tax fee only.
	$refunded_orders = $wpdb->get_results(
		"SELECT order_stats.order_id, order_stats.num_items_sold
		FROM {$wpdb->prefix}wc_order_stats AS order_stats
		WHERE order_stats.total_sales < 0 # Refunded orders
			AND order_stats.total_sales != order_stats.shipping_total # Exclude refunded orders that only include a shipping refund
			AND order_stats.total_sales != order_stats.tax_total # Exclude refunded orders that only include a tax refund"
	);

	if ( $refunded_orders ) {
		update_option( 'woocommerce_analytics_uses_old_full_refund_data', 'yes' );
		foreach ( $refunded_orders as $refunded_order ) {
			if ( intval( $refunded_order->num_items_sold ) === 0 ) {
				$order = wc_get_order( $refunded_order->order_id );
				if ( ! $order ) {
					continue;
				}
				// If the refund order has no line items, mark it as a full refund in orders_meta table.
				// In the above query we already excluded orders for refunded shipping and tax, so it's safe to assume that the refund order without items is a full refund.
				// Note that the "full" refund here means it's created by changing the order status to "Refunded", not partially refund all the items in the order.
				if ( empty( $order->get_items() ) ) {
					wc_get_logger()->info( sprintf( 'Setting refund type to full for order_id: %s', $refunded_order->order_id ) );
					$order->update_meta_data( '_refund_type', 'full' );
					$order->save_meta_data();
				}
			}
		}
	}
}

/**
 * Remove the option woocommerce_order_attribution_install_banner_dismissed.
 * This data is now stored in the user meta table in the PR #55715.
 *
 * @return void
 */
function wc_update_980_remove_order_attribution_install_banner_dismissed_option() {
	delete_option( 'woocommerce_order_attribution_install_banner_dismissed' );
}

/**
 * One-time force enable the new Payments Settings page feature for all stores.
 *
 * @return void
 */
function wc_update_985_enable_new_payments_settings_page_feature() {
	update_option( 'woocommerce_feature_reactify-classic-payments-settings_enabled', 'yes' );
}

/**
 * Remove the transient wc_count_comments as this has migrated to use cache.
 *
 * @return void
 */
function wc_update_990_remove_wc_count_comments_transient() {
	delete_transient( 'wc_count_comments' );
}

/**
 * Remove all notes of type 'email' from wp_wc_admin_notes table.
 *
 * @return void
 */
function wc_update_990_remove_email_notes() {
	global $wpdb;

	$wpdb->delete(
		$wpdb->prefix . 'wc_admin_notes',
		array(
			'type' => 'email',
		),
		array( '%s' )
	);
}

/**
 * Remove the transient ptk_patterns.
 * This was used to store the Patterns Toolkit patterns in the database.
 * The patterns are now stored in the option ptk_patterns.
 *
 * @return void
 */
function wc_update_1000_remove_patterns_toolkit_transient() {
	delete_transient( 'ptk_patterns' );
}

/**
 * Add an index to (comment_date_gmt, comment_type, comment_approved, comment_post_ID)
 * on the comments table to improve the admin query that gets the latest 25 comments
 * while excluding reviews and internal notes.
 *
 * @return void
 */
function wc_update_1030_add_comments_date_type_index() {
	global $wpdb;
	$date_type_index_exists = $wpdb->get_row( "SHOW INDEX FROM {$wpdb->comments} WHERE key_name = 'woo_idx_comment_date_type'" );

	if ( is_null( $date_type_index_exists ) ) {
		// Improve performance of the admin comments query when fetching the latest 25 comments while excluding reviews and internal notes.
		$wpdb->query( "ALTER TABLE {$wpdb->comments} ADD INDEX woo_idx_comment_date_type (comment_date_gmt, comment_type, comment_approved, comment_post_ID)" );
	}
}

/**
 * Clean up the old last_fetch_patterns_request option and non-grouped actions after migration to using the `action_scheduler_ensure_recurring_actions` hook.
 *
 * In version 10.4.0, this functionality was replaced with Action Scheduler recurring actions.
 *
 * @return void
 */
function wc_update_1040_cleanup_legacy_ptk_patterns_fetching() {
	delete_option( 'last_fetch_patterns_request' );
	as_unschedule_all_actions( 'fetch_patterns' );
}

/**
 * Update brand permalink setting to take into account obsolete 'woocommerce_prepend_shop_page_to_urls' option, removed in WC 2.0.3.
 * This migration ensures any installations that still have this old option set will have their brand permalink updated appropriately.
 *
 * @since 10.5.0
 *
 * @return void
 */
function wc_update_1050_migrate_brand_permalink_setting() {
	if ( 'yes' !== get_option( 'woocommerce_prepend_shop_page_to_urls' ) ) {
		return;
	}

	$shop_page_id = wc_get_page_id( 'shop' );
	$shop_slug    = ( $shop_page_id > 0 && get_post( $shop_page_id ) ) ? get_page_uri( $shop_page_id ) : 'shop';

	if ( ! $shop_slug ) {
		return;
	}

	$slug = trailingslashit( $shop_slug ) . __( 'brand', 'woocommerce' );
	update_option( 'woocommerce_brand_permalink', $slug );
}

/**
 * Autoload frequently used options for performance improvements (see https://github.com/woocommerce/woocommerce/issues/61855)
 *
 * `$autoload_options` are frequently used options that may already be in the db but with `autoload = off`.
 * `$feature_options` are frequently used feature flag options that are not stored in the db.
 *
 * @return void
 */
function wc_update_1050_enable_autoload_options() {
	global $wpdb;

	$autoload_options = array(
		// Page ID options with autoload `off` in the db.
		'woocommerce_myaccount_page_id',
		'woocommerce_cart_page_id',
		'woocommerce_checkout_page_id',
		'woocommerce_terms_page_id',
		// Feature status options with autoload `off` in the db.
		'woocommerce_show_marketplace_suggestions',
		'woocommerce_enable_delayed_account_creation',
		'wc_feature_woocommerce_brands_enabled',
		'wc_connect_taxes_enabled',
		'woocommerce_logs_logging_enabled',
		'woocommerce_email_improvements_existing_store_enabled',
		'woocommerce_custom_orders_table_data_sync_enabled',
	);

	$feature_options = array(
		'fulfillments'         => 'woocommerce_feature_fulfillments_enabled',
		'push_notifications'   => 'woocommerce_feature_push_notifications_enabled',
		'cart_checkout_blocks' => 'woocommerce_feature_cart_checkout_blocks_enabled',
	);

	$features_controller = wc_get_container()->get( FeaturesController::class );

	foreach ( $feature_options as $key => $option ) {
		if ( false === get_option( $option, false ) ) {
			add_option( $option, wc_bool_to_string( $features_controller->feature_is_enabled( $key ) ), '', true );
		} else {
			$autoload_options[] = $option;
		}
	}

	$placeholders = implode( ', ', array_fill( 0, count( $autoload_options ), '%s' ) );

	$wpdb->query(
		$wpdb->prepare(
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"UPDATE {$wpdb->options} SET autoload = 'on' WHERE option_name IN ($placeholders)",
			...$autoload_options
		)
	);
}

/**
 * Remove deprecated marketplace feature option from the database.
 *
 * The marketplace feature flag was deprecated in 10.5.0 and is now always enabled.
 * The option is no longer needed as FeaturesUtil::feature_is_enabled('marketplace')
 * returns the deprecated_value directly without reading from the database.
 *
 * @since 10.5.0
 *
 * @return void
 */
function wc_update_1050_remove_deprecated_marketplace_option(): void {
	delete_option( 'woocommerce_feature_marketplace_enabled' );
}

/**
 * Add the `woo_idx_comment_approved_type` index to improve the performance of comment-related queries in the admin area.
 *
 * @since 10.6.0
 *
 * @return void
 */
function wc_update_1060_add_woo_idx_comment_approved_type_index(): void {
	global $wpdb;

	$comment_approved_type_index_exists = $wpdb->get_row( "SHOW INDEX FROM {$wpdb->comments} WHERE key_name = 'woo_idx_comment_approved_type'" );
	if ( null === $comment_approved_type_index_exists ) {
		// Improve performance of the admin comments query when counting approved comments while excluding internal notes.
		$wpdb->query( "ALTER TABLE {$wpdb->comments} ADD INDEX woo_idx_comment_approved_type (comment_approved, comment_type, comment_post_ID)" );
	}
}

/**
 * Previously added an admin notice about HPOS sync-on-read being disabled by default.
 *
 * HPOS sync-on-read status is now shown in Site Health.
 *
 * @since 10.7.0
 *
 * @return void
 */
function wc_update_1070_disable_hpos_sync_on_read(): void {
	// Intentionally empty. The admin notice this update function used to queue has been
	// replaced by a Site Health check, but the function must be kept so the 10.7.0 entry
	// in WC_Install::$db_updates remains valid for stores upgrading from older versions.
}

/**
 * Migrate the legacy analytics immediate import option to the renamed scheduled import option.
 *
 * In 10.5.0, `woocommerce_analytics_immediate_import` was renamed to
 * `woocommerce_analytics_scheduled_import` with inverted semantics, but no
 * migration was added. Stores that had opted into scheduled imports (legacy
 * value 'no') silently reverted to immediate imports on upgrade.
 *
 * @since 10.8.0
 *
 * @return void
 */
function wc_update_1080_migrate_analytics_import_option(): void {
	$legacy_option = 'woocommerce_analytics_immediate_import';
	$new_option    = 'woocommerce_analytics_scheduled_import';

	$legacy_value = get_option( $legacy_option, false );

	// Nothing to migrate if the legacy option was never set.
	if ( false === $legacy_value ) {
		return;
	}

	// If the new option already exists, just clean up the legacy option.
	if ( false !== get_option( $new_option, false ) ) {
		delete_option( $legacy_option );
		return;
	}

	// Invert the semantics: legacy 'yes' (immediate) = new 'no' (not scheduled),
	// legacy 'no' (not immediate) = new 'yes' (scheduled).
	$new_value = 'no' === $legacy_value ? 'yes' : 'no';

	// Only delete the legacy option if the new option was written successfully.
	// On failure, the runtime fallback in is_scheduled_import_enabled() can
	// still read the legacy option to preserve the store's preference.
	if ( add_option( $new_option, $new_value ) ) {
		delete_option( $legacy_option );
	}
}

/**
 * Reshape the `meta_key_value` index on `wc_orders_meta` to `(meta_key(50), meta_value(20))`.
 *
 * This is labeled as a 10.8.0-2 migration because originally there was a 10.8 migration that modified the
 * meta_key_value index to include only the meta_key column (see https://github.com/woocommerce/woocommerce/pull/63897),
 * but later it was discovered that this caused performance issues (as commented in the same pull request),
 * so this new migration was added. However sites where 10.8 beta was installed will already have run
 * the original migration (the one that removed meta_value from the index) and will have their db
 * version updated to 10.8, so this new migration wouldn't run. Hence the 10.8.0-2 marker, which
 * sorts between 10.8.0 and 10.8.1 via version_compare() and leaves the 10.8.1 slot free for any
 * future patch-release migrations. WooCommerce 10.8.0 beta 2 had a migration labeled as 10.8.0-1 already,
 * hence the need to go with 10.8.0-2 for this one.
 *
 * Handles two starting states transparently:
 *  - Pre-10.8 sites: the index is the original `(meta_key(100), meta_value(82))`.
 *  - 10.8 beta sites: the index has been changed to `(meta_key(100))` only.
 *
 * The new prefixes are sized from profiling a production-scale table: all meta_keys fit
 * within 47 chars (so `meta_key(50)` covers every existing key) and a 20-byte `meta_value`
 * prefix preserves full selectivity for the affected query patterns, keeping most of the
 * storage benefit of the slim attempt.
 *
 * @since 10.8.0
 *
 * @return void
 */
function wc_update_10802_restore_orders_meta_key_value_index(): void {
	global $wpdb;

	$table_name = $wpdb->prefix . 'wc_orders_meta';
	$index_name = 'meta_key_value';

	// Table only exists on sites with HPOS enabled. Skip if absent.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return;
	}

	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
	$columns = $wpdb->get_results(
		$wpdb->prepare(
			'SHOW INDEX FROM ' . $table_name . ' WHERE Key_name = %s',
			$index_name
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

	$already_correct =
		is_array( $columns ) && 2 === count( $columns ) &&
		'meta_key' === $columns[0]->Column_name && 50 === (int) $columns[0]->Sub_part &&
		'meta_value' === $columns[1]->Column_name && 20 === (int) $columns[1]->Sub_part;

	if ( $already_correct ) {
		return;
	}

	if ( empty( $columns ) ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table_name} ADD INDEX {$index_name} (meta_key(50), meta_value(20))" );
	} else {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table_name} DROP INDEX {$index_name}, ADD INDEX {$index_name} (meta_key(50), meta_value(20))" );
	}
}

/**
 * Backfill sync meta onto pre-existing `woo_email` posts so the template
 * divergence detector introduced in the same release (RSM-138) can classify
 * legacy installs safely.
 *
 * @since 10.8.0
 *
 * @return bool Always false. Once-per-site is enforced by the
 *              `woocommerce_db_version` fence in `$db_updates`.
 */
function wc_update_1080_backfill_email_template_sync_meta(): bool {
	return WCEmailTemplateSyncBackfill::run();
}

/**
 * Remove the option woocommerce_task_list_reminder_bar_hidden.
 * The task list reminder bar was removed in 10.9.0; this option is no longer used.
 *
 * @since 10.9.0
 *
 * @return void
 */
function wc_update_1090_remove_task_list_reminder_bar_hidden_option() {
	delete_option( 'woocommerce_task_list_reminder_bar_hidden' );
}

/**
 * Remove the deprecated push_notifications feature option from the database.
 *
 * The push_notifications feature flag was deprecated in 10.9.2 and is now always enabled.
 * The option is no longer needed as FeaturesUtil::feature_is_enabled('push_notifications')
 * returns the deprecated_value directly without reading from the database. Removing it also
 * clears the stale "no" value that wc_update_1050_enable_autoload_options() persisted for
 * stores upgrading across the 10.5.0 boundary.
 *
 * @since 10.9.2
 *
 * @return void
 */
function wc_update_10902_remove_deprecated_push_notifications_option(): void {
	delete_option( 'woocommerce_feature_push_notifications_enabled' );
}

/**
 * Set the stored value of the point_of_sale feature flag to enabled.
 *
 * The feature is deprecated as of 11.0.0 and always enabled in core, but the WooCommerce
 * mobile apps read this option via the wc/v3 settings REST API to decide whether POS can
 * be used, so the stored value must reflect the always-enabled state.
 *
 * @since 11.0.0
 *
 * @return void
 */
function wc_update_1100_enable_point_of_sale_feature() {
	update_option( 'woocommerce_feature_point_of_sale_enabled', 'yes' );
}

/**
 * Remove the deprecated variation gallery feature option from the database.
 *
 * The variation gallery feature flag is deprecated as of 11.1.0 and is now always enabled.
 * The option is no longer needed as FeaturesUtil::feature_is_enabled('variation_gallery')
 * returns the deprecated_value directly without reading from the database.
 *
 * @since 11.1.0
 *
 * @return void
 */
function wc_update_11101_remove_deprecated_variation_gallery_option(): void {
	delete_option( VariationGalleryPackage::ENABLE_OPTION_NAME );
}

/**
 * Delete the cached dashboard out-of-stock product count.
 *
 * @since 11.1.0
 *
 * @return void
 */
function wc_update_1110_delete_dashboard_outofstock_count_transient() {
	delete_transient( ProductUtil::OUTOFSTOCK_COUNT_TRANSIENT );
}

/**
 * Delete never-customized block email posts so those emails render from the
 * file templates again (picking up template updates and the current site
 * locale). Customized posts are kept untouched. See WOOPLUG-6171.
 *
 * @since 11.1.0
 *
 * @return bool Always false (one-shot migration).
 */
function wc_update_1110_cleanup_block_email_posts(): bool {
	return WCEmailPostsCleanup::run();
}

/**
 * Flush the persistent product count cache to purge potentially drifted counter values from v11.0-RC1.
 *
 * @since 11.1.0
 *
 * @return void
 */
function wc_update_1110_flush_product_count_cache() {
	if ( class_exists( \Automattic\WooCommerce\Caches\ProductCountCache::class ) ) {
		( new \Automattic\WooCommerce\Caches\ProductCountCache() )->flush( 'product' );
	}
}

/**
 * Clean up the state left behind by the removed abandoned cart recovery feature.
 *
 * The feature shipped in 11.0.x behind the experimental, default-off
 * `abandoned_cart_recovery` flag and has now been removed in full: the email, its
 * settings, the manual-send order action, the settings-page recommendations, and the
 * email-unsubscribe endpoint and table. Sites that opted in can be left holding
 * queued Action Scheduler sends, options and unsubscribe rows that no remaining code
 * reads, so clear them here rather than orphaning them.
 *
 *
 * Names are hardcoded rather than referenced through the classes that used to own
 * them, because those classes no longer exist.
 *
 * @since 11.2.0
 *
 * @return void
 */
function wc_update_1120_remove_abandoned_cart_recovery() {
	global $wpdb;

	// Cancel queued automated sends. Nothing listens to the hook any more, so a
	// due action would run as an inert no-op, but leaving it queued keeps dead
	// rows in the Action Scheduler store until then.
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'woocommerce_send_abandoned_cart_recovery_notification' );
	}

	delete_option( 'woocommerce_feature_abandoned_cart_recovery_enabled' );
	delete_option( 'woocommerce_customer_abandoned_cart_recovery_settings' );
	delete_option( 'woocommerce_abandoned_cart_recovery_recommendations_hidden' );
	delete_transient( 'wc_abandoned_cart_recovery_enabled_notice' );

	// The unsubscribes table only ever held opt-outs for this email, and the GDPR
	// eraser that covered it is gone too, so drop it rather than leave hashed
	// recipient addresses behind with no erasure path.
	$unsubscribes_table = $wpdb->prefix . 'wc_email_unsubscribes';
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name built from the wpdb prefix.
	$wpdb->query( "DROP TABLE IF EXISTS {$unsubscribes_table}" );
}

/**
 * Migrate the Back in Stock Notifications alpha opt-in from the
 * WOOCOMMERCE_BIS_ALPHA_ENABLED constant to the feature toggle.
 *
 * The option is written with update_option() rather than add_option() because
 * WC_Install::create_options() runs first and has already seeded every Features
 * screen checkbox with its default. No store can have chosen 'no' deliberately:
 * the toggle does not exist before this release.
 *
 * Writing the option fires 'updated_option', which FeaturesController turns into
 * FEATURE_ENABLED_CHANGED_ACTION, so the feature's own activation side effects
 * (the data retention task and the rewrite rules flush) run from there.
 *
 * @since 11.2.0
 *
 * @return void
 */
function wc_update_1120_migrate_stock_notifications_alpha_constant() {
	if ( ! Constants::is_true( 'WOOCOMMERCE_BIS_ALPHA_ENABLED' ) ) {
		return;
	}

	update_option( StockNotifications::ENABLE_OPTION_NAME, 'yes', true );
}

/**
 * Delete the retired Surface Cart and Checkout inbox note.
 *
 * @since 11.2.0
 *
 * @return void
 */
function wc_update_1120_delete_surface_cart_checkout_note(): void {
	InboxNotifications::delete_surface_cart_checkout_blocks_notification();
}

/**
 * Remove variation featured images that duplicate the parent product's featured image.
 *
 * The classic editor used to persist the inherited parent image onto variations on save,
 * freezing dynamic inheritance. Removing values that still equal the parent's canonical
 * thumbnail is display-neutral; diverged values may be deliberate and are kept. Skipped
 * for stores upgrading from before 10.9.0, which predates the variation gallery.
 * A database error stops the cleanup and is logged.
 *
 * @since 11.2.0
 *
 * @return bool True to run again for the next batch, false when completed.
 */
function wc_update_1120_cleanup_inherited_variation_images() {
	global $wpdb;

	$state_option     = 'woocommerce_update_1120_cleanup_state';
	$completed_option = 'woocommerce_update_1120_completed_at';
	$batch_size       = 250;

	// A manual db-version rollback replays all update callbacks; this one deletes data, so it must not run twice.
	if ( get_option( $completed_option ) ) {
		return false;
	}

	// Still the pre-update version here: the option is only bumped by the final update callback.
	if ( version_compare( (string) get_option( 'woocommerce_db_version' ), '10.9.0', '<' ) ) {
		return false;
	}

	$state = get_option( $state_option, array() );
	$state = is_array( $state ) ? $state : array();

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names cannot be prepared.
	$matching_variations = (array) $wpdb->get_results(
		$wpdb->prepare(
			"SELECT variation.ID AS variation_id,
				variation.post_parent AS parent_id,
				GROUP_CONCAT(DISTINCT variation_thumb.meta_value) AS inherited_image_ids
			FROM {$wpdb->posts} AS variation
			INNER JOIN {$wpdb->postmeta} AS variation_thumb
				ON variation_thumb.post_id = variation.ID
				AND variation_thumb.meta_key = '_thumbnail_id'
			INNER JOIN {$wpdb->postmeta} AS parent_thumb
				ON parent_thumb.post_id = variation.post_parent
				AND parent_thumb.meta_key = '_thumbnail_id'
			WHERE variation.ID > %d
				AND variation.post_type = 'product_variation'
				AND variation_thumb.meta_value <> ''
				AND variation_thumb.meta_value = parent_thumb.meta_value
			GROUP BY variation.ID
			ORDER BY variation.ID ASC
			LIMIT %d",
			(int) ( $state['last_processed_id'] ?? 0 ),
			$batch_size + 1
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	if ( '' !== $wpdb->last_error ) {
		wc_get_logger()->error(
			sprintf( 'Stopped cleaning up inherited variation images: %s', $wpdb->last_error ),
			array( 'source' => 'wc_update_1120_cleanup_inherited_variation_images' )
		);
		delete_option( $state_option );

		return false;
	}

	$has_more            = count( $matching_variations ) > $batch_size;
	$matching_variations = array_slice( $matching_variations, 0, $batch_size );

	$cleaned_count = (int) ( $state['cleaned_count'] ?? 0 );

	foreach ( $matching_variations as $matching_variation ) {
		// The join matches any parent thumbnail row; only the canonical value is safe to delete.
		$canonical_parent_thumbnail = (int) get_post_meta( (int) $matching_variation['parent_id'], '_thumbnail_id', true );
		$deleted_any                = false;

		foreach ( wp_parse_id_list( $matching_variation['inherited_image_ids'] ) as $inherited_image_id ) {
			if ( $inherited_image_id === $canonical_parent_thumbnail && delete_post_meta( (int) $matching_variation['variation_id'], '_thumbnail_id', $inherited_image_id ) ) {
				$deleted_any = true;
			}
		}

		if ( $deleted_any ) {
			++$cleaned_count;
		}
	}

	if ( $has_more ) {
		$last_processed = end( $matching_variations );
		update_option(
			$state_option,
			array(
				'last_processed_id' => (int) $last_processed['variation_id'],
				'cleaned_count'     => $cleaned_count,
			),
			false
		);

		return true;
	}

	delete_option( $state_option );
	update_option( $completed_option, time(), false );
	VariationGalleryTelemetry::record_event(
		VariationGalleryTelemetry::EVENT_INHERITED_IMAGE_CLEANUP_COMPLETED,
		array( 'cleaned_count' => $cleaned_count )
	);

	return false;
}

/**
 * Invalidate the Analytics report cache.
 *
 * Report responses are cached for a week and keyed on the query arguments alone, so a report
 * run before the update keeps serving its pre-update answer. That hides the corrected result
 * for category and product filters that have no product in common.
 *
 * @since 11.2.0
 *
 * @return void
 */
function wc_update_11201_invalidate_analytics_reports_cache() {
	if ( class_exists( \Automattic\WooCommerce\Admin\API\Reports\Cache::class ) ) {
		\Automattic\WooCommerce\Admin\API\Reports\Cache::invalidate();
	}
}

/**
 * Reset stale returning-customer markers on refund rows.
 *
 * Refund rows in the order stats table are written with a NULL returning_customer, but earlier
 * first-order recalculations could overwrite that marker and never restore it. Customer aggregates
 * now fall back to the order type for such rows; resetting the marker keeps them on the cheap path
 * and restores the Orders report fallback to the refunded order's value.
 *
 * Batches walk the table by order ID. A database error is logged and stops the migration without a retry.
 * Customer aggregates still use the order type, but unprocessed refunds keep their stale marker,
 * so the Orders report can retain an incorrect customer_type until those rows are reset.
 *
 * @since 11.2.0
 *
 * @return bool True to run again for the next batch, false when completed.
 */
function wc_update_11202_reset_refund_returning_customer_markers() {
	global $wpdb;

	$last_id_option    = 'woocommerce_update_11202_last_refund_order_id';
	$order_stats_table = $wpdb->prefix . 'wc_order_stats';
	$orders_table      = OrderUtil::get_table_for_orders();
	$hpos_enabled      = OrderUtil::custom_orders_table_usage_is_enabled();
	$order_id_column   = $hpos_enabled ? 'id' : 'ID';
	$order_type_column = $hpos_enabled ? 'type' : 'post_type';

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column names cannot be prepared.
	$refund_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT stats.order_id FROM {$order_stats_table} AS stats
			INNER JOIN {$orders_table} AS orders ON orders.{$order_id_column} = stats.order_id
			WHERE stats.order_id > %d AND stats.returning_customer IS NOT NULL AND orders.{$order_type_column} = 'shop_order_refund'
			ORDER BY stats.order_id ASC
			LIMIT 250",
			(int) get_option( $last_id_option, 0 )
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	if ( '' === $wpdb->last_error && ! empty( $refund_ids ) ) {
		$refund_ids      = array_map( 'intval', $refund_ids );
		$id_placeholders = implode( ', ', array_fill( 0, count( $refund_ids ), '%d' ) );
		$updated         = $wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name cannot be prepared; placeholders are generated per ID.
			$wpdb->prepare( "UPDATE {$order_stats_table} SET returning_customer = NULL WHERE order_id IN ( {$id_placeholders} )", $refund_ids )
		);

		if ( false !== $updated ) {
			update_option( $last_id_option, end( $refund_ids ), false );
			return true;
		}
	}

	if ( '' !== $wpdb->last_error ) {
		wc_get_logger()->error(
			sprintf( 'Stopped resetting refund returning-customer markers: %s', $wpdb->last_error ),
			array( 'source' => 'wc_update_11202_reset_refund_returning_customer_markers' )
		);
	}

	delete_option( $last_id_option );

	// Reports cached against half-migrated data would otherwise keep being served.
	wc_update_11201_invalidate_analytics_reports_cache();

	return false;
}

/**
 * Rewrite stored Back in Stock customer emails in canonical form (trimmed, lowercased).
 *
 * Lookups on `user_email` use plain SQL equality, so rows written before emails were
 * normalized would not match on a case-sensitive collation. Processes one batch per
 * call and requeues itself while rows remain. A database error stops the migration
 * and is logged instead of retried: an unnormalized row only keeps the pre-migration
 * lookup behaviour, and the log names it for manual repair.
 *
 * @since 11.2.0
 *
 * @return bool True when another batch remains, false when done.
 */
function wc_update_11203_normalize_stock_notification_emails() {
	global $wpdb;

	$last_id_option = 'woocommerce_update_11203_last_stock_notification_id';
	$table          = $wpdb->prefix . 'wc_stock_notifications';
	$batch_size     = 500;

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, user_email FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name cannot be prepared.
			(int) get_option( $last_id_option, 0 ),
			$batch_size
		)
	);

	if ( '' !== $wpdb->last_error ) {
		wc_get_logger()->error(
			sprintf( 'Stopped normalizing stock notification emails: %s', $wpdb->last_error ),
			array( 'source' => 'wc-updater' )
		);
		delete_option( $last_id_option );
		return false;
	}

	// Normalize in PHP rather than with SQL LOWER()/TRIM() so stored values match exactly
	// what EmailNormalizer produces at lookup time.
	foreach ( $rows as $row ) {
		$normalized = EmailNormalizer::normalize( (string) $row->user_email );
		if ( $normalized === $row->user_email ) {
			continue;
		}

		// Matching on the value read keeps a concurrent save (e.g. the privacy eraser) from being overwritten.
		$updated = $wpdb->update(
			$table,
			array( 'user_email' => $normalized ),
			array(
				'id'         => (int) $row->id,
				'user_email' => $row->user_email,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		if ( false === $updated ) {
			wc_get_logger()->error(
				sprintf( 'Stopped normalizing stock notification emails at notification #%d: %s', (int) $row->id, $wpdb->last_error ),
				array( 'source' => 'wc-updater' )
			);
			delete_option( $last_id_option );
			return false;
		}
	}

	if ( count( $rows ) === $batch_size ) {
		update_option( $last_id_option, (int) end( $rows )->id, false );
		return true;
	}

	delete_option( $last_id_option );

	return false;
}

/**
 * Persist the legacy variation price hash option for existing stores so get_option returns an explicit value.
 *
 * @return void
 */
function wc_update_1130_set_legacy_variation_price_hash_option() {
	if ( false === get_option( 'woocommerce_use_legacy_get_variations_price_hash' ) ) {
		add_option( 'woocommerce_use_legacy_get_variations_price_hash', 'yes', '', true );
	}
}

/**
 * Remove customer passwords from previously stored deferred email actions.
 *
 * Scan 100 actions per run, including completed and failed actions.
 *
 * @since 11.3.1
 * @return bool True when another batch remains.
 */
function wc_update_1131_redact_deferred_customer_passwords() {
	global $wpdb;

	$table          = $wpdb->prefix . 'actionscheduler_actions';
	$last_id_option = 'woocommerce_update_1131_last_deferred_email_action_id';
	$batch_size     = 100;
	$hook           = 'woocommerce_send_queued_transactional_email';

	$redact_args = static function ( array &$args ) use ( &$redact_args ): bool {
		$changed = false;
		foreach ( $args as $key => $value ) {
			if ( 'user_pass' === $key ) {
				unset( $args[ $key ] );
				$changed = true;
			} elseif ( is_array( $value ) ) {
				$changed = $redact_args( $args[ $key ] ) || $changed;
			}
		}
		return $changed;
	};

	$redact_row = static function ( $row ) use ( $wpdb, $table, $hook, $redact_args ): bool {
		$stored_args = ! empty( $row->extended_args ) ? $row->extended_args : $row->args;
		$args        = json_decode( $stored_args, true );
		if ( ! is_array( $args ) ) {
			return false;
		}
		if ( ! $redact_args( $args ) ) {
			return true;
		}

		$encoded = wp_json_encode( $args );
		if ( false === $encoded ) {
			return false;
		}

		// Action Scheduler stores long arguments in extended_args and their hash in args.
		$data = strlen( $encoded ) <= 191
			? array(
				'args'          => $encoded,
				'extended_args' => null,
			)
			: array(
				'args'          => md5( $encoded ),
				'extended_args' => $encoded,
			);

		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$updated = $wpdb->update(
				$table,
				$data,
				array(
					'action_id' => $row->action_id,
					'hook'      => $hook,
				)
			);

			if ( false !== $updated ) {
				return true;
			}
		}

		return false;
	};

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name uses the current site's trusted prefix.
			"SELECT action_id, args, extended_args FROM {$table} WHERE hook = %s AND action_id > %d ORDER BY action_id ASC LIMIT %d",
			$hook,
			(int) get_option( $last_id_option, 0 ),
			$batch_size
		)
	);

	if ( '' !== $wpdb->last_error ) {
		wc_get_logger()->error( sprintf( 'Stopped redacting deferred email passwords: %s', $wpdb->last_error ), array( 'source' => 'wc-updater' ) );
		return false;
	}

	foreach ( $rows as $row ) {
		if ( ! $redact_row( $row ) ) {
			wc_get_logger()->error( sprintf( 'Could not redact deferred email password from action #%d.', (int) $row->action_id ), array( 'source' => 'wc-updater' ) );
		}
	}

	if ( count( $rows ) === $batch_size ) {
		$last_id = (int) end( $rows )->action_id;
		if ( (int) get_option( $last_id_option, 0 ) >= $last_id || update_option( $last_id_option, $last_id, false ) ) {
			return true;
		}
		wc_get_logger()->error( 'Stopped redacting deferred email passwords: the progress cursor could not be saved.', array( 'source' => 'wc-updater' ) );
		return false;
	}

	delete_option( $last_id_option );
	return false;
}

/**
 * Delete the product attributes lookup rows of variations that are not published.
 *
 * Disabled variations (status 'private') used to keep their lookup rows, so attribute filters offered and
 * counted terms that only a disabled variation carried. Rows are now only written for published variations
 * and a status change refreshes them, but rows written before that are never revisited.
 *
 * Runs in batches of unpublished variations, so the lookup table is never locked wholesale: it is one of the
 * largest tables on a variation-heavy store, and every filtered catalogue page reads it. A database error, or a
 * progress cursor that can't be saved, is logged and stops the migration without a retry.
 *
 * @since 11.3.0
 *
 * @return bool True when another batch is left to process, false when done or stopped.
 */
function wc_update_1130_delete_unpublished_variation_lookup_rows() {
	global $wpdb;

	$lookup_data_store = wc_get_container()->get( LookupDataStore::class );
	if ( ! $lookup_data_store->check_lookup_table_exists() ) {
		return false;
	}

	$last_id_option = 'woocommerce_update_1130_last_unpublished_variation_id';
	$lookup_table   = $lookup_data_store->get_lookup_table_name();

	// Driving from the posts side keeps the batch bounded by unpublished variations, which are the selective
	// set here, and lets the query use the post_type/post_status index instead of scanning the lookup table.
	$variation_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts}
			WHERE ID > %d AND post_type = 'product_variation' AND post_status != %s
			ORDER BY ID ASC
			LIMIT 250",
			(int) get_option( $last_id_option, 0 ),
			ProductStatus::PUBLISH
		)
	);

	if ( '' === $wpdb->last_error && ! empty( $variation_ids ) ) {
		$variation_ids   = array_map( 'intval', $variation_ids );
		$id_placeholders = implode( ', ', array_fill( 0, count( $variation_ids ), '%d' ) );

		// Rows of a variation are always variation attribute rows, so matching on the id alone is enough. The
		// status is checked again here: with direct updates on, a variation re-enabled since the batch was
		// selected already has its rows back, and they must stay.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The table name comes from the data store, and trusted table names are interpolated directly because that is what WooCommerceInternal.DB.IdentifierPlaceholder.Unguarded asks for; placeholders are generated per ID.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE lookup FROM {$lookup_table} AS lookup
				INNER JOIN {$wpdb->posts} AS posts ON posts.ID = lookup.product_id
				WHERE lookup.product_id IN ( {$id_placeholders} ) AND posts.post_status != %s",
				array_merge( $variation_ids, array( ProductStatus::PUBLISH ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		if ( false !== $deleted ) {
			// A concurrent run (the queue plus `wp wc update`) may already have saved this id or a later one, and update_option()
			// reports that as false just like a failed write. It can also replace a later cursor with this one, which only makes a
			// run reselect variations whose rows are already gone. The variations stay unpublished, so without a saved cursor the
			// next run would pick the same batch again.
			$cursor = end( $variation_ids );
			if ( (int) get_option( $last_id_option, 0 ) >= $cursor || update_option( $last_id_option, $cursor, false ) ) {
				return true;
			}
			// Re-read from the database. If the other run created the option after this process found it missing, the stale
			// "missing" entry sits in 'notoptions', not under the option's own key.
			wp_cache_delete( $last_id_option, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			if ( (int) get_option( $last_id_option, 0 ) >= $cursor ) {
				return true;
			}
			wc_get_logger()->error(
				'Stopped deleting the lookup rows of unpublished variations: the progress cursor could not be saved.',
				array( 'source' => 'wc_update_1130_delete_unpublished_variation_lookup_rows' )
			);
		}
	}

	if ( '' !== $wpdb->last_error ) {
		wc_get_logger()->error(
			sprintf( 'Stopped deleting the lookup rows of unpublished variations: %s', $wpdb->last_error ),
			array( 'source' => 'wc_update_1130_delete_unpublished_variation_lookup_rows' )
		);
	}

	delete_option( $last_id_option );

	// The layered nav counts cached from the deleted rows would otherwise be served until they expire, a day later.
	WC_Cache_Helper::invalidate_attribute_count( wc_get_attribute_taxonomy_names() );

	return false;
}

/**
 * Delete the option that used to hold the back-in-stock restock admin notice.
 *
 * The notice is now stored per user in a transient. A notice pending at upgrade time would otherwise leave
 * an autoloaded row behind that nothing reads or deletes any more.
 *
 * @since 11.3.0
 */
function wc_update_1130_delete_stock_notification_sync_notice_option(): void {
	delete_option( 'wc_customer_stock_notifications_product_sync_notice' );
}

/**
 * Backfill the payment method on Analytics order stats rows written before the column existed.
 *
 * A database error is logged and stops the backfill without a retry.
 *
 * @since 11.3.0
 *
 * @return bool True when another batch is due, false when done or stopped.
 */
function wc_update_1130_backfill_order_stats_payment_method() {
	global $wpdb;

	$stats_table    = $wpdb->prefix . 'wc_order_stats';
	$last_id_option = 'woocommerce_update_1130_last_payment_method_order_id';

	if ( $stats_table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $stats_table ) ) ) {
		return false;
	}

	$order_ids = $wpdb->get_col(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name cannot be prepared.
			"SELECT order_id FROM {$stats_table} WHERE order_id > %d ORDER BY order_id ASC LIMIT 500",
			(int) get_option( $last_id_option, 0 )
		)
	);

	if ( '' === $wpdb->last_error && $order_ids ) {
		$id_list = implode( ',', array_map( 'absint', $order_ids ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table names and the id list are code-defined.
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$orders_table = OrdersTableDataStore::get_orders_table_name();
			$from_orders  = "UPDATE {$stats_table} stats
				JOIN {$orders_table} orders ON orders.id = stats.order_id
				SET stats.payment_method = orders.payment_method
				WHERE stats.order_id IN ({$id_list})
				AND stats.payment_method IS NULL
				AND orders.payment_method != ''";
			$refund_join  = "JOIN {$orders_table} refund_orders ON refund_orders.id = refunds.order_id AND refund_orders.type = 'shop_order_refund'";
		} else {
			$from_orders = "UPDATE {$stats_table} stats
				JOIN {$wpdb->postmeta} meta ON meta.post_id = stats.order_id AND meta.meta_key = '_payment_method'
				SET stats.payment_method = meta.meta_value
				WHERE stats.order_id IN ({$id_list})
				AND stats.payment_method IS NULL
				AND meta.meta_value != ''";
			$refund_join = "JOIN {$wpdb->posts} refund_orders ON refund_orders.ID = refunds.order_id AND refund_orders.post_type = 'shop_order_refund'";
		}

		// A refund holds no payment method of its own, so it takes the refunded order's. That order has the lower id, so its row is already filled.
		// The join on the order type leaves out other child orders, which the sync stores without the parent's payment method.
		$from_parents = "UPDATE {$stats_table} refunds
			{$refund_join}
			JOIN {$stats_table} parents ON parents.order_id = refunds.parent_id
			SET refunds.payment_method = parents.payment_method
			WHERE refunds.order_id IN ({$id_list})
			AND refunds.parent_id != 0
			AND refunds.payment_method IS NULL
			AND parents.payment_method IS NOT NULL";

		$updated = false !== $wpdb->query( $from_orders ) && false !== $wpdb->query( $from_parents );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		if ( $updated ) {
			update_option( $last_id_option, (int) end( $order_ids ), false );

			return true;
		}
	}

	if ( '' !== $wpdb->last_error ) {
		wc_get_logger()->error(
			sprintf( 'Stopped backfilling the Analytics payment method: %s', $wpdb->last_error ),
			array( 'source' => 'wc-updater' )
		);
	}

	delete_option( $last_id_option );

	// The report rows cached before the column was filled would otherwise be served for a week.
	ReportsCache::invalidate();
	// The same goes for the Orders report payment method filter, cached for a year.
	wp_cache_delete( OrdersDataStore::ORDERS_PAYMENT_METHODS_ALL_CACHE_KEY, 'woocommerce_analytics' );

	return false;
}

/**
 * Autoload frequently read options that existing stores may still have as autoload off.
 *
 * @since 11.4.0
 */
function wc_update_1140_re_enable_autoload_options(): void {
	wp_set_option_autoload_values(
		array(
			'woocommerce_cart_page_id'                    => true,
			'woocommerce_checkout_page_id'                => true,
			'woocommerce_myaccount_page_id'               => true,
			'woocommerce_terms_page_id'                   => true,
			'woocommerce_show_marketplace_suggestions'    => true,
			'woocommerce_enable_delayed_account_creation' => true,
			'woocommerce_logs_logging_enabled'            => true,
			'woocommerce_catalog_columns'                 => true,
			'woocommerce_catalog_rows'                    => true,
			'woocommerce_default_catalog_orderby'         => true,
			'woocommerce_custom_orders_table_data_sync_enabled' => true,
			'woocommerce_custom_orders_table_background_sync_mode' => true,
		)
	);
}

/**
 * Add the MPN lookup column and index for existing stores.
 *
 * @since 11.4.0
 */
function wc_update_1140_add_mpn_to_product_lookup_table(): void {
	global $wpdb;

	if ( ! $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->wc_product_meta_lookup} LIKE 'mpn'" ) ) {
		$wpdb->query( "ALTER TABLE {$wpdb->wc_product_meta_lookup} ADD COLUMN mpn varchar(100) NOT NULL DEFAULT '' AFTER global_unique_id" );
	}

	if ( ! $wpdb->get_var( "SHOW INDEX FROM {$wpdb->wc_product_meta_lookup} WHERE Key_name = 'mpn'" ) ) {
		$wpdb->query( "ALTER TABLE {$wpdb->wc_product_meta_lookup} ADD INDEX mpn (mpn(50))" );
	}
}

/**
 * Delete any REST API key assigned to a user that does not exist. Runs in batches of 250.
 *
 * @since 11.4.2
 */
function wc_update_1142_delete_api_keys_for_deleted_users(): bool {
	global $wpdb;

	$batch_size = 250;

	$key_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT k.key_id FROM {$wpdb->prefix}woocommerce_api_keys k
			LEFT JOIN {$wpdb->users} u ON k.user_id = u.ID
			WHERE u.ID IS NULL
			LIMIT %d",
			$batch_size
		)
	);

	if ( empty( $key_ids ) ) {
		return false;
	}

	$key_id_placeholders = implode( ', ', array_fill( 0, count( $key_ids ), '%d' ) );

	$wpdb->query(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $key_id_placeholders is a fixed string of %d placeholders built above, not user input.
			"DELETE FROM {$wpdb->prefix}woocommerce_api_keys WHERE key_id IN ( $key_id_placeholders )",
			$key_ids
		)
	);

	$logger = wc_get_logger();

	if ( '' !== $wpdb->last_error ) {
		if ( $logger ) {
			$logger->error(
				sprintf( 'Stopped deleting orphaned REST API keys: %s', $wpdb->last_error ),
				array( 'source' => 'wc-updater' )
			);
		}

		return false;
	}

	if ( $logger ) {
		$logger->info(
			sprintf(
				'During the update to 11.4.2, WooCommerce deleted %d REST API key(s) whose assigned user no longer exists.',
				count( $key_ids )
			),
			array(
				'source' => 'wc-updater',
			)
		);
	}

	return true;
}

/**
 * Remove PHP objects from product default attributes, where WooCommerce only stores strings.
 *
 * Rows are decoded without allowing classes and written directly, so a stored object is never created. A row holding an object that
 * can't be decoded is deleted; that product's default form values need to be set again.
 *
 * @since 11.2.2
 */
function wc_update_1122_remove_objects_from_default_attributes(): void {
	global $wpdb;

	// Objects serialize as O: or C:, so only matching rows are decoded. Each one is checked again below. LIKE rather than REGEXP, because
	// MySQL 5.7's REGEXP stops reading at a NUL byte, which a custom default value can contain.
	$meta_ids = $wpdb->get_col( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = '_default_attributes' AND ( meta_value LIKE '%O:%' OR meta_value LIKE '%C:%' )" );

	if ( '' !== $wpdb->last_error ) {
		wc_get_logger()->error(
			sprintf( 'Could not check product default attributes for PHP objects: %s', $wpdb->last_error ),
			array( 'source' => 'wc-updater' )
		);
		return;
	}

	$product_ids = array();

	foreach ( array_chunk( array_map( 'intval', $meta_ids ), 500 ) as $chunk ) {
		$rows = $wpdb->get_results( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_id IN (" . implode( ',', $chunk ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Integer IDs.

		foreach ( $rows as $row ) {
			$raw   = trim( $row->meta_value );
			$value = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Same as maybe_unserialize(), without objects.

			// WooCommerce stores a flat array of strings here. An object, an array holding non-scalars, or a row that can't be decoded is cleaned
			// when it contains object notation: the LIKE above also matches text such as "Info:" on case-insensitive collations, and the decoded
			// value isn't walked because it can reference itself. Object text inside the strings of a flat array is plain text, and stays.
			$may_hold_object = is_object( $value ) || false === $value || ( is_array( $value ) && array_filter( $value, 'is_scalar' ) !== $value );
			if ( ! $may_hold_object || ! preg_match( '/[OC]:\d+:"/', $raw ) ) {
				continue;
			}

			// Matched on the value read as well, so a row saved again in the meantime is left to that save.
			$where = array(
				'meta_id'    => $row->meta_id,
				'meta_value' => $row->meta_value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Matches the row by its primary key.
			);
			$done  = is_array( $value )
				? $wpdb->update( $wpdb->postmeta, array( 'meta_value' => serialize( array_filter( $value, 'is_scalar' ) ) ), $where ) // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Update data, stored in the same format WordPress uses.
				: $wpdb->delete( $wpdb->postmeta, $where );

			if ( false === $done ) {
				wc_get_logger()->error(
					sprintf( 'Could not remove PHP objects from the default attributes of product %d: %s', $row->post_id, $wpdb->last_error ),
					array( 'source' => 'wc-updater' )
				);
				continue;
			}

			// Nothing matched: the row was saved again after it was read.
			if ( ! $done ) {
				continue;
			}

			wp_cache_delete( (int) $row->post_id, 'post_meta' );
			$product_ids[] = (int) $row->post_id;
		}
	}

	if ( $product_ids ) {
		wc_get_logger()->warning(
			sprintf(
				'Removed PHP objects or other non-string values from the default attributes of these products. WooCommerce only stores strings there, so check these products\' default form values: %s',
				implode( ', ', array_unique( $product_ids ) )
			),
			array( 'source' => 'wc-updater' )
		);
	}
}

/**
 * Clear cached shipping zone and tax rate matches, so ZIP+4 postcodes cached before 11.3.1
 * are matched again against rules for their 5-digit ZIP code.
 *
 * The shipping transient version is bumped too, so shipping rates stored in a cart session
 * before the update are calculated again.
 *
 * @since 11.3.1
 */
function wc_update_1131_invalidate_postcode_match_caches(): void {
	WC_Cache_Helper::invalidate_cache_group( 'shipping_zones' );
	WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	WC_Cache_Helper::get_transient_version( 'shipping', true );
}

/**
 * Remove PTK (Patterns Toolkit) cached data left behind after remote pattern fetching was retired.
 *
 * @since 11.5.0
 */
function wc_update_1150_remove_ptk_patterns(): void {
	delete_option( 'ptk_patterns' );
}

/**
 * Fill unset back in stock notification options, keeping values a merchant or host saved.
 *
 * Stores using the feature keep how it works today. Others get sign-ups with double opt-in,
 * so turning the feature on later starts from verified sign-ups.
 *
 * @since 11.5.0
 *
 * @return void
 */
function wc_update_1150_set_stock_notification_defaults(): void {
	$enabled = 'yes' === get_option( StockNotifications::ENABLE_OPTION_NAME );

	add_option( 'woocommerce_customer_stock_notifications_allow_signups', $enabled ? 'no' : 'yes' );
	add_option( 'woocommerce_customer_stock_notifications_require_double_opt_in', $enabled ? 'no' : 'yes' );
}

/**
 * Delete the stored option of the retired extensible abilities feature flag.
 *
 * @since 11.6.0
 *
 * @return void
 */
function wc_update_1160_remove_deprecated_extensible_abilities_option(): void {
	delete_option( 'woocommerce_feature_extensible_abilities_enabled' );
}
