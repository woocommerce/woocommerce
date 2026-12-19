<?php
/**
 * ExtensibleAbilitiesLoader class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Internal\Abilities\Resources\CouponResource;
use Automattic\WooCommerce\Internal\Abilities\Resources\CustomerResource;
use Automattic\WooCommerce\Internal\Abilities\Resources\OrderItemResource;
use Automattic\WooCommerce\Internal\Abilities\Resources\OrderRefundResource;
use Automattic\WooCommerce\Internal\Abilities\Resources\OrderResource;
use Automattic\WooCommerce\Internal\Abilities\Resources\ProductAttributeResource;
use Automattic\WooCommerce\Internal\Abilities\Resources\ProductResource;
use Automattic\WooCommerce\Internal\Abilities\Resources\ProductReviewResource;
use Automattic\WooCommerce\Internal\Abilities\Resources\ProductTermResource;
use Automattic\WooCommerce\Internal\Abilities\Resources\ShippingMethodResource;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Core's resources with ExtensibleAbilities, fires the actions where extensions register theirs, and
 * passes the extension filter clauses of the list abilities to their queries.
 *
 * @internal
 *
 * @since 11.5.0
 */
class ExtensibleAbilitiesLoader {

	/**
	 * Query var that holds the extension filter clauses of a list ability.
	 *
	 * @internal
	 */
	public const EXTENSION_QUERY_VAR = 'woocommerce_extensible_abilities_query_args';

	/**
	 * Add the hooks. AbilitiesLoader calls this once.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 */
	final public static function init(): void {
		add_action( 'woocommerce_extensible_abilities_resources_init', array( __CLASS__, 'register_core_resources' ), 0 );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'init_extensions' ), 0 );
		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', array( __CLASS__, 'add_extension_query_args' ), 10, 2 );
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', array( __CLASS__, 'add_extension_query_args' ), 10, 2 );
	}

	/**
	 * Register the resources that Core's abilities format, so extensions can register fields on them.
	 *
	 * The query clauses name what each list ability runs. `include_ids` and `exclude_ids` hold the IDs of the
	 * objects the ability lists. Customers hold user IDs, not the customer IDs of the `include` and `exclude`
	 * inputs, and a customer `exclude_ids` keeps every guest.
	 *
	 * @internal
	 *
	 * @since 11.3.0
	 */
	public static function register_core_resources(): void {
		ProductResource::register();
		OrderResource::register();
		OrderItemResource::register();
		OrderRefundResource::register();
		CouponResource::register();
		CustomerResource::register();
		ProductReviewResource::register();
		ProductTermResource::register();
		ProductAttributeResource::register();
		ShippingMethodResource::register();
	}

	/**
	 * Add the extension filter clauses of a list ability to its WP_Query arguments.
	 *
	 * The posts storage ignores a meta_query argument, so a list ability puts the
	 * clauses in the EXTENSION_QUERY_VAR query var. Other queries do not have it,
	 * so a query that a hook runs inside the ability's query stays the same.
	 *
	 * @internal
	 *
	 * @since 11.3.0
	 *
	 * @param array $wp_query_args WP_Query arguments.
	 * @param array $query_vars    Query vars of wc_get_products() or wc_get_orders().
	 * @return array
	 */
	public static function add_extension_query_args( $wp_query_args, $query_vars ) {
		if ( empty( $query_vars[ self::EXTENSION_QUERY_VAR ] ) || ! is_array( $wp_query_args ) ) {
			return $wp_query_args;
		}

		unset( $wp_query_args[ self::EXTENSION_QUERY_VAR ] );
		return array_merge_recursive( $wp_query_args, $query_vars[ self::EXTENSION_QUERY_VAR ] );
	}

	/**
	 * Let extensions register their resources, then their ability fields, before the abilities build their schemas.
	 *
	 * @internal
	 *
	 * @since 11.3.0
	 */
	public static function init_extensions(): void {
		if ( ! did_action( 'woocommerce_extensible_abilities_resources_init' ) ) {
			/**
			 * Fires when extensions can register their resources with ExtensibleAbilities.
			 *
			 * Fires one time, before `woocommerce_extensible_abilities_init`. It also fires when the
			 * experimental `extensible_abilities` feature is off, because an ability that writes a
			 * resource reads the ID of its objects from the resource.
			 *
			 * @since 11.3.0
			 */
			do_action( 'woocommerce_extensible_abilities_resources_init' );
		}

		if ( did_action( 'woocommerce_extensible_abilities_init' ) || ! ExtensibleAbilities::is_enabled() ) {
			return;
		}

		/**
		 * Fires when extensions can register their fields with ExtensibleAbilities.
		 *
		 * Fires one time, only when the experimental `extensible_abilities` feature is on.
		 *
		 * @since 11.3.0
		 */
		do_action( 'woocommerce_extensible_abilities_init' );
	}
}
