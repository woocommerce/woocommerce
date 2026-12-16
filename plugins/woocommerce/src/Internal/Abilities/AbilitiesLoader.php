<?php
/**
 * Abilities loader class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Abilities\ActionableAbility;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderAddNote;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderNotesQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderRefundCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderRefundsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderSendEmail;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderUpdateStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\CustomersQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\CustomerUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrdersQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\CouponsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\CouponCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\CouponUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\CouponDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\PaymentGatewayUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\PaymentGatewaysQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductAttributeCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductAttributesQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductTermCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductTermDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductTermsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductReviewReply;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductTermUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductReviewsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductReviewUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZoneCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZoneMethodCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZoneMethodDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZoneMethodUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZonesQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\SystemStatusGet;
use Automattic\WooCommerce\Internal\Abilities\Domain\SystemStatusToolRun;
use Automattic\WooCommerce\Internal\Abilities\Domain\SystemStatusToolsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxRateCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxRateDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxRatesQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxRateUpdate;
use Automattic\WooCommerce\Internal\AgentReadiness\ReportAbility;
use Automattic\WooCommerce\Internal\AgentReadiness\RunCheckAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\StoreSettingsGet;
use Automattic\WooCommerce\Internal\Abilities\Domain\SettingsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\SettingsUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\SettingsGroupsQuery;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks WooCommerce ability definitions into the WordPress Abilities API.
 */
class AbilitiesLoader {

	/**
	 * Whether the loader hooks have been registered.
	 *
	 * @var bool
	 */
	private static bool $initialized = false;

	/**
	 * Canonical WooCommerce domain ability definition classes.
	 *
	 * @var array<int, class-string>
	 */
	private const CORE_ABILITY_DEFINITION_CLASSES = array(
		OrdersQuery::class,
		CouponsQuery::class,
		CouponCreate::class,
		CouponUpdate::class,
		CouponDelete::class,
		OrderAddNote::class,
		OrderCreate::class,
		OrderNotesQuery::class,
		OrderRefundsQuery::class,
		OrderRefundCreate::class,
		OrderSendEmail::class,
		OrderDelete::class,
		OrderUpdate::class,
		OrderUpdateStatus::class,
		PaymentGatewaysQuery::class,
		PaymentGatewayUpdate::class,
		ProductsQuery::class,
		ProductTermsQuery::class,
		ProductTermCreate::class,
		ProductTermUpdate::class,
		ProductTermDelete::class,
		ProductReviewsQuery::class,
		ProductReviewUpdate::class,
		ProductReviewReply::class,
		ProductAttributesQuery::class,
		ProductAttributeCreate::class,
		ProductCreate::class,
		ProductDelete::class,
		ProductUpdate::class,
		ReportAbility::class,
		RunCheckAbility::class,
		ShippingZonesQuery::class,
		SystemStatusGet::class,
		SystemStatusToolsQuery::class,
		SystemStatusToolRun::class,
		ShippingZoneCreate::class,
		ShippingZoneMethodCreate::class,
		ShippingZoneMethodUpdate::class,
		ShippingZoneMethodDelete::class,
		TaxRatesQuery::class,
		TaxRateCreate::class,
		TaxRateUpdate::class,
		TaxRateDelete::class,
		CustomersQuery::class,
		StoreSettingsGet::class,
		SettingsQuery::class,
		SettingsUpdate::class,
		SettingsGroupsQuery::class,
		CustomerUpdate::class,
	);

	/**
	 * Log source for ability registration notices.
	 *
	 * @var string
	 */
	private const LOG_SOURCE = 'woocommerce-abilities';

	/**
	 * Ability instances registered by this loader in the current request.
	 *
	 * @var array<string, object>
	 */
	private static array $registered_abilities = array();

	/**
	 * Query var that holds the extension filter clauses of a list ability.
	 *
	 * @internal
	 */
	public const EXTENSION_QUERY_VAR = 'woocommerce_extensible_abilities_query_args';

	/**
	 * Initialize ability registration hooks.
	 *
	 * @internal
	 *
	 * @since 10.9.0
	 */
	final public function init(): void {
		if ( self::$initialized ) {
			return;
		}

		AbilitiesCategories::init();
		add_action( 'woocommerce_extensible_abilities_resources_init', array( __CLASS__, 'register_core_resources' ), 0 );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'init_extensions' ), 0 );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', array( __CLASS__, 'add_extension_query_args' ), 10, 2 );
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', array( __CLASS__, 'add_extension_query_args' ), 10, 2 );

		add_filter( 'posts_join', array( OrdersQuery::class, 'join_search_matches' ), 10, 2 );

		self::$initialized = true;
	}

	/**
	 * Register the resources that Core's abilities format, so extensions can register fields on them.
	 *
	 * The query clauses name what each list ability runs. `include_ids` and `exclude_ids` hold the IDs of the
	 * objects the ability lists. Customers hold user IDs, not the customer IDs of the `include` and `exclude`
	 * inputs, and a customer `exclude_ids` keeps every guest. A product term `meta_query` reads term meta,
	 * and a product review `meta_query` reads comment meta.
	 *
	 * @internal
	 *
	 * @since 11.3.0
	 */
	public static function register_core_resources(): void {
		$data_id    = static fn( \WC_Data $data ): int => $data->get_id();
		$data_type  = static fn( $data ): string => $data->get_type();
		$clean_data = static function ( \WC_Data $data ): void {
			$data_store = $data->get_data_store();
			if ( $data_store instanceof \WC_Data_Store && $data_store->has_callable( 'clean_object_cache' ) ) {
				$data_store->clean_object_cache( $data );
				return;
			}
			$data->delete_meta_cache();
		};
		ExtensibleAbilities::register_resource(
			'product',
			array(
				'object_id_callback'    => $data_id,
				'object_type_callback'  => $data_type,
				'parent_types_callback' => static fn( \WC_Product $product ): array => $product instanceof \WC_Product_Variation ? array( ProductType::VARIATION ) : array(),
				'query_clauses'         => array( 'meta_query', 'tax_query', 'include_ids', 'exclude_ids' ),
				'clean_cache_callback'  => $clean_data,
			)
		);
		ExtensibleAbilities::register_resource(
			'order',
			array(
				'object_id_callback'   => $data_id,
				'object_type_callback' => $data_type,
				'query_clauses'        => array( 'meta_query', 'include_ids', 'exclude_ids' ),
				'clean_cache_callback' => $clean_data,
			)
		);
		ExtensibleAbilities::register_resource(
			'order_item',
			array(
				'object_id_callback'   => $data_id,
				'object_type_callback' => $data_type,
				'clean_cache_callback' => $clean_data,
			)
		);
		ExtensibleAbilities::register_resource(
			'order_refund',
			array(
				'object_id_callback'   => $data_id,
				'object_type_callback' => $data_type,
				'query_clauses'        => array( 'include_ids', 'exclude_ids' ),
				'clean_cache_callback' => $clean_data,
			)
		);
		ExtensibleAbilities::register_resource(
			'coupon',
			array(
				'object_id_callback'   => $data_id,
				'object_type_callback' => static fn( \WC_Coupon $coupon ): string => $coupon->get_discount_type(),
				'clean_cache_callback' => $clean_data,
				'query_clauses'        => array( 'meta_query', 'include_ids', 'exclude_ids' ),
			)
		);
		ExtensibleAbilities::register_resource(
			'customer',
			array(
				'object_id_callback'   => $data_id,
				'object_type_callback' => static fn( \WC_Customer $customer ): string => $customer->get_role(),
				'query_clauses'        => array( 'include_ids', 'exclude_ids' ),
				'clean_cache_callback' => $clean_data,
			)
		);
		ExtensibleAbilities::register_resource(
			'product_review',
			array(
				'object_id_callback'   => static fn( \WP_Comment $comment ): int => (int) $comment->comment_ID,
				'object_type_callback' => static fn( \WP_Comment $comment ): string => $comment->comment_type,
				'query_clauses'        => array( 'meta_query', 'include_ids', 'exclude_ids' ),
				'clean_cache_callback' => static function ( \WP_Comment $comment, int $id ) use ( $clean_data ): void {
					clean_comment_cache( $id );
					wp_cache_delete( $id, 'comment_meta' );
					wp_cache_delete( 'comments-' . (int) $comment->comment_post_ID, 'counts' );
					\WC_Comments::delete_products_reviews_pending_moderation_counter();
					// A status change recounts the product's rating and saves the product.
					$product = wc_get_product( (int) $comment->comment_post_ID );
					if ( $product instanceof \WC_Product ) {
						$clean_data( $product );
					} else {
						clean_post_cache( (int) $comment->comment_post_ID );
					}
				},
			)
		);
		ExtensibleAbilities::register_resource(
			'product_term',
			array(
				'object_id_callback'   => static fn( \WP_Term $term ): int => $term->term_id,
				'object_type_callback' => static fn( \WP_Term $term ): string => $term->taxonomy,
				'query_clauses'        => array( 'meta_query', 'include_ids', 'exclude_ids' ),
				'clean_cache_callback' => static function ( \WP_Term $term, int $id ): void {
					global $wpdb;
					// A rolled-back delete restores the term's relationships and its children's parent, which the delete may have cached without it.
					$child_ids = array_map(
						'intval',
						$wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE parent = %d AND taxonomy = %s", $id, $term->taxonomy ) )
					);
					clean_term_cache( array_merge( array( $id ), $child_ids ), $term->taxonomy );
					wp_cache_delete( $id, 'term_meta' );
					$object_ids = get_objects_in_term( $id, $term->taxonomy );
					if ( is_array( $object_ids ) && $object_ids ) {
						clean_object_term_cache( $object_ids, get_taxonomy( $term->taxonomy )->object_type ?? array() );
					}
				},
			)
		);
		ExtensibleAbilities::register_resource(
			'shipping_method',
			array(
				'object_id_callback'   => static fn( \WC_Shipping_Method $method ): int => (int) $method->get_instance_id(),
				'object_type_callback' => static fn( \WC_Shipping_Method $method ): string => (string) $method->id,
				'clean_cache_callback' => static function ( \WC_Shipping_Method $method ): void {
					$option     = $method->get_instance_option_key();
					$notoptions = wp_cache_get( 'notoptions', 'options' );
					// A rolled back delete leaves the settings marked as missing, though the rollback restored them.
					if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
						wp_cache_delete( 'notoptions', 'options' );
						wp_cache_delete( 'alloptions', 'options' );
					} elseif ( array_key_exists( $option, wp_load_alloptions() ) ) {
						wp_cache_delete( 'alloptions', 'options' );
					}
					wp_cache_delete( $option, 'options' );
					\WC_Cache_Helper::get_transient_version( 'shipping', true );
				},
			)
		);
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

	/**
	 * Register all configured ability definitions.
	 *
	 * @since 10.9.0
	 */
	public static function register_abilities(): void {
		foreach ( self::get_ability_definition_classes() as $class_name ) {
			if ( ! is_string( $class_name ) || ! class_exists( $class_name ) ) {
				continue;
			}

			// Core's write abilities extend ActionableAbility, so WordPress builds them from their own class.
			$is_actionable = is_a( $class_name, ActionableAbility::class, true ) && self::is_core_ability_definition_class( $class_name );

			if ( ! $is_actionable && ! is_a( $class_name, AbilityDefinition::class, true ) ) {
				continue;
			}

			$ability_name = $is_actionable ? $class_name::ABILITY_NAME : $class_name::get_name();

			if ( '' === $ability_name ) {
				continue;
			}

			$is_core_ability = self::is_core_ability_definition_class( $class_name );

			if ( self::is_reserved_woocommerce_ability_name( $ability_name ) && ! $is_core_ability ) {
				continue;
			}

			if ( wp_has_ability( $ability_name ) ) {
				$existing_ability = wp_get_ability( $ability_name );

				if (
					$is_core_ability
					&& isset( self::$registered_abilities[ $ability_name ] )
					&& $existing_ability === self::$registered_abilities[ $ability_name ]
				) {
					continue;
				}

				if ( ! $is_core_ability ) {
					continue;
				}

				// Drop stale instance tracking before replacing a shadowed registration.
				unset( self::$registered_abilities[ $ability_name ] );
				wp_unregister_ability( $ability_name );
				self::log_replaced_reserved_ability( $ability_name, $class_name );
			}

			$args = $class_name::get_registration_args();
			if ( $is_actionable ) {
				$args['ability_class'] = $class_name;
			} elseif ( $is_core_ability ) {
				$args['ability_class'] = Ability::class;
			}

			$registered_ability = wp_register_ability( $ability_name, $args );

			if ( null !== $registered_ability ) {
				self::$registered_abilities[ $ability_name ] = $registered_ability;
			}
		}
	}

	/**
	 * Whether the current ability instance was registered by this loader.
	 *
	 * @internal
	 * @since 11.4.0
	 *
	 * @param string $ability_name Ability name.
	 * @return bool
	 */
	public static function is_registered_ability( string $ability_name ): bool {
		if ( ! isset( self::$registered_abilities[ $ability_name ] ) ) {
			return false;
		}
		if ( ! wp_has_ability( $ability_name ) ) {
			return false;
		}

		return wp_get_ability( $ability_name ) === self::$registered_abilities[ $ability_name ];
	}

	/**
	 * Log when WooCommerce replaces a pre-existing registration in its reserved namespace.
	 *
	 * @param string       $ability_name Ability name.
	 * @param class-string $class_name Ability definition class name.
	 */
	private static function log_replaced_reserved_ability( string $ability_name, string $class_name ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		wc_get_logger()->warning(
			'WooCommerce unregistered a previously registered ability before registering its canonical definition.',
			array(
				'source'           => self::LOG_SOURCE,
				'ability_name'     => $ability_name,
				'definition_class' => $class_name,
				'reserved_prefix'  => 'woocommerce/',
			)
		);
	}

	/**
	 * Check whether an ability definition class is provided by WooCommerce core.
	 *
	 * @param class-string $class_name Ability definition class name.
	 * @return bool
	 */
	private static function is_core_ability_definition_class( string $class_name ): bool {
		return in_array( $class_name, self::CORE_ABILITY_DEFINITION_CLASSES, true );
	}

	/**
	 * Check whether an ability name uses WooCommerce's reserved namespace.
	 *
	 * @param string $ability_name Ability name.
	 * @return bool
	 */
	private static function is_reserved_woocommerce_ability_name( string $ability_name ): bool {
		return 0 === strpos( $ability_name, 'woocommerce/' );
	}

	/**
	 * Get all ability definition classes that should be loaded.
	 *
	 * @return array<int, class-string>
	 */
	private static function get_ability_definition_classes(): array {
		/**
		 * Filter WooCommerce ability definition classes.
		 *
		 * Extensions can append autoloadable classes that implement
		 * {@see AbilityDefinition}. The loader will call get_name() and
		 * get_registration_args() on each definition class and register the ability on the
		 * Abilities API init hook. Returning a subset will not unregister core abilities;
		 * core classes are always retained.
		 *
		 * @since 10.9.0
		 * @since 11.4.0 Calls to abilities registered through this filter are recorded in usage tracking when the store allows it.
		 *
		 * @param array<int, class-string> $classes Ability definition class names.
		 */
		$classes = apply_filters( 'woocommerce_ability_definition_classes', self::CORE_ABILITY_DEFINITION_CLASSES );

		if ( ! is_array( $classes ) ) {
			$classes = array();
		}

		return array_values(
			array_unique(
				array_filter(
					array_merge( self::CORE_ABILITY_DEFINITION_CLASSES, $classes ),
					'is_string'
				)
			)
		);
	}
}
