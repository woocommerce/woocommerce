<?php
/**
 * Abilities loader class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderAddNote;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderNotesQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderRefundCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderRefundsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderSendEmail;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderUpdateStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\CustomerCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\CustomersQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\CustomerUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ExtensionsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrdersQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\CouponsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\CouponCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\CouponUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\CouponDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\MarketingChannelsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\PaymentGatewayUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\PaymentGatewaysQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductAttributeCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductAttributeDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductAttributeUpdate;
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
use Automattic\WooCommerce\Internal\Abilities\Domain\ScheduledActionCancel;
use Automattic\WooCommerce\Internal\Abilities\Domain\ScheduledActionRun;
use Automattic\WooCommerce\Internal\Abilities\Domain\ScheduledActionsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZoneCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZoneDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZoneMethodCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZoneMethodDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZoneMethodUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZonesQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\ShippingZoneUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\StoreLogsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\SystemStatusGet;
use Automattic\WooCommerce\Internal\Abilities\Domain\SystemStatusToolRun;
use Automattic\WooCommerce\Internal\Abilities\Domain\SystemStatusToolsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxClassCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxClassDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxClassesQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxRateCreate;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxRateDelete;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxRatesQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\TaxRateUpdate;
use Automattic\WooCommerce\Internal\AgentReadiness\ReportAbility;
use Automattic\WooCommerce\Internal\AgentReadiness\RunCheckAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\StoreSettingsGet;
use Automattic\WooCommerce\Internal\Abilities\Domain\SettingsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\SettingsUpdate;
use Automattic\WooCommerce\Internal\Abilities\Domain\SetupTaskDismiss;
use Automattic\WooCommerce\Internal\Abilities\Domain\SetupTasksQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\SettingsGroupsQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\FeaturesQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\FeatureUpdate;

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
		ProductAttributeUpdate::class,
		ProductAttributeDelete::class,
		ProductCreate::class,
		ProductDelete::class,
		ProductUpdate::class,
		ReportAbility::class,
		RunCheckAbility::class,
		ShippingZonesQuery::class,
		SystemStatusGet::class,
		SystemStatusToolsQuery::class,
		SystemStatusToolRun::class,
		ScheduledActionsQuery::class,
		ScheduledActionRun::class,
		ScheduledActionCancel::class,
		StoreLogsQuery::class,
		ShippingZoneCreate::class,
		ShippingZoneUpdate::class,
		ShippingZoneDelete::class,
		ShippingZoneMethodCreate::class,
		ShippingZoneMethodUpdate::class,
		ShippingZoneMethodDelete::class,
		TaxClassesQuery::class,
		TaxClassCreate::class,
		TaxClassDelete::class,
		TaxRatesQuery::class,
		TaxRateCreate::class,
		TaxRateUpdate::class,
		TaxRateDelete::class,
		CustomersQuery::class,
		StoreSettingsGet::class,
		SettingsQuery::class,
		SettingsUpdate::class,
		SettingsGroupsQuery::class,
		SetupTasksQuery::class,
		SetupTaskDismiss::class,
		MarketingChannelsQuery::class,
		FeaturesQuery::class,
		FeatureUpdate::class,
		CustomerCreate::class,
		CustomerUpdate::class,
		ExtensionsQuery::class,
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
		ExtensibleAbilitiesLoader::init();
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );

		add_filter( 'posts_join', array( OrdersQuery::class, 'join_search_matches' ), 10, 2 );

		self::$initialized = true;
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
