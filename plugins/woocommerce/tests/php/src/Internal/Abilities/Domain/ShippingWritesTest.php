<?php
/**
 * ShippingWritesTest class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AfterSaveContext;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Abilities\ValidationContext;
use Automattic\WooCommerce\Internal\Abilities\AbilitiesLoader;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;

/**
 * Tests for the shipping-zone-create, -update and -delete and shipping-zone-method-create, -update and -delete abilities.
 */
class ShippingWritesTest extends \WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	private const GERMANY = array(
		array(
			'code' => 'DE',
			'type' => 'country',
		),
	);

	/**
	 * Administrator used as the current user.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Init action count restored in tearDown.
	 *
	 * @var int|null
	 */
	private $original_init_count;

	/**
	 * Create the administrator once for the class.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Start each test from an empty abilities registry, so the abilities register again.
	 */
	public function setUp(): void {
		global $wp_actions;

		if ( ! function_exists( 'wp_register_ability' ) ) {
			require_once WC_ABSPATH . 'vendor/wordpress/abilities-api/includes/bootstrap.php';
		}

		// The Abilities API registry refuses to initialize before `init` has fired.
		$this->original_init_count = $wp_actions['init'] ?? null;
		$wp_actions['init']        = max( 1, (int) ( $wp_actions['init'] ?? 0 ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		parent::setUp();
		$this->isolate_extensible_abilities();

		wc_get_container()->get( AbilitiesLoader::class )->init();
		self::reset_registries();
		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * Leave the registries and the init count as the next test expects them.
	 */
	public function tearDown(): void {
		global $wp_actions;

		try {
			self::reset_registries();
		} finally {
			parent::tearDown();
		}

		if ( null !== $this->original_init_count ) {
			$wp_actions['init'] = $this->original_init_count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		} else {
			unset( $wp_actions['init'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * Run an ability as the current user, with its permission check.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Ability input.
	 * @return mixed|\WP_Error
	 */
	private function run_ability( string $name, array $input = array() ) {
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, "Ability {$name} should be registered." );

		return $ability->execute( $input );
	}

	/**
	 * Drop every registered ability, so the next read registers them again.
	 */
	private static function reset_registries(): void {
		global $wp_actions;

		foreach ( array( 'WP_Abilities_Registry', 'WP_Ability_Categories_Registry' ) as $registry ) {
			if ( class_exists( $registry ) ) {
				$instance = new \ReflectionProperty( $registry, 'instance' );
				$instance->setAccessible( true );
				$instance->setValue( null, null );
			}
		}
		unset( $wp_actions['wp_abilities_api_init'], $wp_actions['wp_abilities_api_categories_init'] );
	}

	/**
	 * Create a zone for Germany through the ability.
	 *
	 * @return int Zone ID.
	 */
	private function create_germany_zone(): int {
		$result = $this->run_ability(
			'woocommerce/shipping-zone-create',
			array(
				'name'      => 'Germany',
				'locations' => array(
					array(
						'code' => 'DE',
						'type' => 'country',
					),
				),
			)
		);
		$this->assertNotWPError( $result );

		return $result['zone']['id'];
	}

	/**
	 * Register an extension method that extends a Core one, and add it to the default zone.
	 *
	 * @return int Instance ID.
	 */
	private function add_test_carrier_method(): int {
		$carrier = new class() extends \WC_Shipping_Flat_Rate {
			/**
			 * Give the subclass its own method ID.
			 *
			 * @param int $instance_id Instance ID.
			 */
			public function __construct( $instance_id = 0 ) {
				parent::__construct( $instance_id );
				$this->id = 'test_carrier';
			}
		};
		add_filter(
			'woocommerce_shipping_methods',
			static function ( array $methods ) use ( $carrier ): array {
				$methods['test_carrier'] = $carrier;
				return $methods;
			}
		);

		return ( new \WC_Shipping_Zone( 0 ) )->add_shipping_method( 'test_carrier' );
	}

	/**
	 * Add a Core method to a zone through the ability.
	 *
	 * @param int    $zone_id   Zone ID.
	 * @param string $method_id Core method ID.
	 * @param array  $input     Extra input, such as enabled or settings.
	 * @return int Instance ID.
	 */
	private function add_method( int $zone_id, string $method_id, array $input = array() ): int {
		$result = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array_merge(
				array(
					'zone_id'   => $zone_id,
					'method_id' => $method_id,
				),
				$input
			)
		);
		$this->assertNotWPError( $result );

		return $result['method']['instance_id'];
	}

	/**
	 * Put one product at the price in a fresh cart shipping to Germany, and return the offered rates.
	 *
	 * @param float $price Product price.
	 * @return array<string, string> Cost by method ID.
	 */
	private function rates_for_cart_of( float $price ): array {
		WC()->cart->empty_cart();
		WC()->customer->set_shipping_country( 'DE' );
		WC()->customer->set_billing_country( 'DE' );

		$product = new \WC_Product_Simple();
		$product->set_regular_price( (string) $price );
		$product->save();
		$this->assertNotFalse( WC()->cart->add_to_cart( $product->get_id(), 1 ), 'The fixture product should reach the cart.' );
		WC()->cart->calculate_totals();

		$rates = array();
		foreach ( WC()->shipping()->get_packages()[0]['rates'] ?? array() as $rate ) {
			$rates[ $rate->get_method_id() ] = $rate->get_cost();
		}
		ksort( $rates );

		return $rates;
	}

	/**
	 * @testdox Should let an agent set up a zone with a flat rate and free shipping over a minimum.
	 */
	public function test_sets_up_a_zone_with_flat_rate_and_free_shipping_over_a_minimum(): void {
		$zone_id = $this->create_germany_zone();

		$flat_rate = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => $zone_id,
				'method_id' => 'flat_rate',
				'settings'  => array( 'cost' => '5' ),
			)
		);
		$free      = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => $zone_id,
				'method_id' => 'free_shipping',
				'settings'  => array( 'min_amount' => '50' ),
			)
		);

		$this->assertNotWPError( $flat_rate );
		$this->assertNotWPError( $free );
		$this->assertSame( 'min_amount', ( (array) $free['method']['settings'] )['requires'], 'A minimum sent alone should become the free shipping requirement.' );
		$this->assertSame( array( 'flat_rate' => '5' ), $this->rates_for_cart_of( 40 ), 'Below the minimum only the flat rate applies.' );
		$this->assertSame(
			array(
				'flat_rate'     => '5',
				'free_shipping' => '0',
			),
			$this->rates_for_cart_of( 60 ),
			'Above the minimum free shipping is offered too.'
		);

		$zones = $this->run_ability( 'woocommerce/shipping-zones-query', array( 'include' => array( $zone_id ) ) );
		$this->assertSame( array( 'flat_rate', 'free_shipping' ), array_column( $zones['zones'][0]['methods'], 'method_id' ) );

		$pickup = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => $zone_id,
				'method_id' => 'local_pickup',
				'enabled'   => false,
				'order'     => 0,
			)
		);
		$stored = \WC_Shipping_Zones::get_shipping_method( $pickup['method']['instance_id'] );
		$this->assertSame( array( 'no', 0 ), array( $stored->enabled, (int) $stored->method_order ), 'An explicit enabled state and order should be stored on create.' );
	}

	/**
	 * @testdox Should charge the new cost in a cart whose rates were already calculated.
	 */
	public function test_cost_change_reaches_a_cart_with_calculated_rates(): void {
		$zone_id = $this->create_germany_zone();
		$created = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => $zone_id,
				'method_id' => 'flat_rate',
				'settings'  => array( 'cost' => '5' ),
			)
		);
		$this->assertSame( array( 'flat_rate' => '5' ), $this->rates_for_cart_of( 40 ) );

		$updated = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $created['method']['instance_id'],
				'settings'    => array( 'cost' => '10 + [qty] * 2' ),
			)
		);

		$this->assertNotWPError( $updated );
		$this->assertSame( '10 + [qty] * 2', ( (array) $updated['method']['settings'] )['cost'] );
		WC()->cart->calculate_totals();
		$this->assertSame( '12', WC()->shipping()->get_packages()[0]['rates'][ 'flat_rate:' . $created['method']['instance_id'] ]->get_cost() );
	}

	/**
	 * @testdox Should roll back the settings and keep the old cart rates when the rest of the write fails.
	 */
	public function test_failed_write_rolls_back_the_settings(): void {
		global $wpdb;

		$zone_id = $this->create_germany_zone();
		$created = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => $zone_id,
				'method_id' => 'flat_rate',
				'settings'  => array( 'cost' => '5' ),
			)
		);
		$this->rates_for_cart_of( 40 );

		$break_method_update = static function ( string $query ) use ( $wpdb ): string {
			return 0 === strpos( $query, "UPDATE `{$wpdb->prefix}woocommerce_shipping_zone_methods`" ) ? 'UPDATE no_such_table SET x = 1' : $query;
		};
		add_filter( 'query', $break_method_update );
		$suppress = $wpdb->suppress_errors( true );
		$updated  = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $created['method']['instance_id'],
				'enabled'     => false,
				'settings'    => array( 'cost' => '7' ),
			)
		);
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break_method_update );

		$this->assertWPError( $updated );
		$this->assertSame( 'woocommerce_ability_shipping_method_update_failed', $updated->get_error_code() );
		$this->assertSame( '5', get_option( "woocommerce_flat_rate_{$created['method']['instance_id']}_settings" )['cost'] );
		WC()->cart->calculate_totals();
		$this->assertSame( '5', WC()->shipping()->get_packages()[0]['rates'][ 'flat_rate:' . $created['method']['instance_id'] ]->get_cost() );

		$not_an_array = static fn() => 'broken';
		add_filter( 'woocommerce_shipping_flat_rate_instance_settings_values', $not_an_array );
		$filtered     = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $created['method']['instance_id'],
				'settings'    => array( 'cost' => '8' ),
			)
		);
		remove_filter( 'woocommerce_shipping_flat_rate_instance_settings_values', $not_an_array );

		$this->assertWPError( $filtered );
		$this->assertSame( '5', get_option( "woocommerce_flat_rate_{$created['method']['instance_id']}_settings" )['cost'] ?? null, 'A filter that returns a non-array should not replace the settings.' );
	}

	/**
	 * @testdox Should keep the free shipping requirement already stored when only the minimum changes.
	 */
	public function test_minimum_keeps_a_stored_requirement(): void {
		$created = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => 0,
				'method_id' => 'free_shipping',
				'settings'  => array( 'requires' => 'coupon' ),
			)
		);

		$updated = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $created['method']['instance_id'],
				'settings'    => array( 'min_amount' => '75' ),
			)
		);

		$settings = (array) $updated['method']['settings'];
		$this->assertSame( 'coupon', $settings['requires'] );
		$this->assertSame( '75', $settings['min_amount'] );
	}

	/**
	 * @testdox Should store free text as sent and the coupon rule checkbox as yes or no.
	 */
	public function test_writes_text_and_checkbox_settings(): void {
		$created = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => 0,
				'method_id' => 'free_shipping',
				'settings'  => array(
					'title'            => 'Free \\ fast',
					'ignore_discounts' => true,
				),
			)
		);
		$this->assertSame( 'Free \\ fast', $created['method']['title'] );
		$this->assertSame( 'yes', ( (array) $created['method']['settings'] )['ignore_discounts'] );

		$updated = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $created['method']['instance_id'],
				'enabled'     => false,
				'settings'    => array( 'ignore_discounts' => false ),
			)
		);

		$this->assertFalse( $updated['method']['enabled'] );
		$this->assertSame( 'no', ( (array) $updated['method']['settings'] )['ignore_discounts'] );
	}

	/**
	 * @testdox Should refuse settings the method rejects, and leave no method behind.
	 * @testWith ["flat_rate", {"min_amount": "50"}, "woocommerce_ability_shipping_method_setting_unknown"]
	 *           ["flat_rate", {"cost": "10 +"}, "woocommerce_ability_shipping_method_setting_invalid"]
	 *           ["flat_rate", {"cost": "5,50"}, "woocommerce_ability_shipping_method_setting_invalid"]
	 *           ["local_pickup", {"cost": "5,50"}, "woocommerce_ability_shipping_method_setting_invalid"]
	 *           ["free_shipping", {"min_amount": "5,50"}, "woocommerce_ability_shipping_method_setting_invalid"]
	 *           ["free_shipping", {"min_amount": "-5"}, "woocommerce_ability_shipping_method_setting_invalid"]
	 *           ["free_shipping", {"min_amount": ","}, "woocommerce_ability_shipping_method_setting_invalid"]
	 *           ["free_shipping", {"min_amount": ""}, "woocommerce_ability_shipping_method_setting_invalid"]
	 *
	 * @param string $method_id Method to add.
	 * @param array  $settings  Settings to send.
	 * @param string $code      Expected error code.
	 */
	public function test_refuses_bad_settings_without_adding_the_method( string $method_id, array $settings, string $code ): void {
		$zone_id = $this->create_germany_zone();

		$result = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => $zone_id,
				'method_id' => $method_id,
				'settings'  => $settings,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array(), ( new \WC_Shipping_Zone( $zone_id ) )->get_shipping_methods(), 'The method should be removed again.' );
	}

	/**
	 * @testdox A rejected shipping amount leaves the previous amount in place.
	 *
	 * @testWith ["flat_rate", "cost", ".", ",", "5,50"]
	 *           ["local_pickup", "cost", ".", ",", "5,50"]
	 *           ["free_shipping", "min_amount", ".", ",", "5,50"]
	 *           ["flat_rate", "cost", ",", " ", "5 50"]
	 *           ["local_pickup", "cost", ".", "'", "5'50"]
	 *           ["free_shipping", "min_amount", ",", ".", "1.234.50"]
	 *
	 * @param string $method_id          Method to update.
	 * @param string $field              Setting to change.
	 * @param string $decimal_separator  Store decimal separator.
	 * @param string $thousand_separator Store thousands separator.
	 * @param string $amount             Invalid amount.
	 */
	public function test_refuses_invalid_amount_without_changing_the_method( string $method_id, string $field, string $decimal_separator, string $thousand_separator, string $amount ): void {
		update_option( 'woocommerce_price_decimal_sep', $decimal_separator );
		update_option( 'woocommerce_price_thousand_sep', $thousand_separator );
		$instance_id = $this->add_method( $this->create_germany_zone(), $method_id, array( 'settings' => array( $field => "7{$decimal_separator}50" ) ) );

		$result = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $instance_id,
				'enabled'     => false,
				'settings'    => array( $field => $amount ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_shipping_method_setting_invalid', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( '7.50', get_option( "woocommerce_{$method_id}_{$instance_id}_settings" )[ $field ] );

		$rates = $this->rates_for_cart_of( 40 );
		$this->assertSame( 'free_shipping' === $method_id ? '0' : '7.50', $rates[ $method_id ] ?? null, 'Checkout should still offer the original rate.' );
	}

	/**
	 * @testdox Should remove the method again when it cannot be read back after adding it.
	 */
	public function test_removes_a_method_it_cannot_read_back(): void {
		$zone_id    = $this->create_germany_zone();
		$unregister = static function ( array $methods ): array {
			unset( $methods['flat_rate'] );
			return $methods;
		};
		add_action(
			'woocommerce_shipping_zone_method_added',
			static function () use ( $unregister ): void {
				add_filter( 'woocommerce_shipping_methods', $unregister );
			}
		);

		$result = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => $zone_id,
				'method_id' => 'flat_rate',
			)
		);
		remove_filter( 'woocommerce_shipping_methods', $unregister );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_shipping_method_create_failed', $result->get_error_code() );
		$this->assertSame( array(), ( new \WC_Shipping_Zone( $zone_id ) )->get_shipping_methods( false, 'admin' ), 'The method should be removed again.' );
	}

	/**
	 * @testdox Should refuse a zone or method that does not exist.
	 * @testWith ["woocommerce/shipping-zone-method-create", {"zone_id": 999999, "method_id": "flat_rate"}, "woocommerce_ability_shipping_zone_not_found"]
	 *           ["woocommerce/shipping-zone-method-update", {"instance_id": 999999, "enabled": true}, "woocommerce_ability_shipping_method_not_found"]
	 *           ["woocommerce/shipping-zone-method-delete", {"instance_id": 999999}, "woocommerce_ability_shipping_method_not_found"]
	 *           ["woocommerce/shipping-zone-update", {"id": 999999, "name": "Gone"}, "woocommerce_ability_shipping_zone_not_found"]
	 *           ["woocommerce/shipping-zone-delete", {"id": 999999}, "woocommerce_ability_shipping_zone_not_found"]
	 *
	 * @param string $ability Ability name.
	 * @param array  $input   Ability input.
	 * @param string $code    Expected error code.
	 */
	public function test_refuses_missing_targets( string $ability, array $input, string $code ): void {
		$result = $this->run_ability( $ability, $input );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * @testdox Should refuse settings for a method from an extension on create and update, even one that extends a Core method.
	 */
	public function test_refuses_extension_methods(): void {
		$instance_id = $this->add_test_carrier_method();

		$result = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $instance_id,
				'settings'    => array( 'cost' => '1' ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_shipping_method_settings_unsupported', $result->get_error_code() );
		$this->assertFalse( get_option( "woocommerce_test_carrier_{$instance_id}_settings" ), 'Nothing should be written for the extension method.' );

		$result = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => 0,
				'method_id' => 'test_carrier',
				'settings'  => array( 'cost' => '1' ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_shipping_method_settings_unsupported', $result->get_error_code() );
		$this->assertCount( 1, ( new \WC_Shipping_Zone( 0 ) )->get_shipping_methods(), 'No method should be added.' );
	}

	/**
	 * @testdox Should return and write the extension fields of a method, save what a stage callback sets, and show validators and after-save callbacks the changed method.
	 */
	public function test_extension_fields_of_a_method(): void {
		$primed      = array();
		$entries     = array();
		$validated   = array();
		$after_saved = array();
		$this->enable_extensible_abilities(
			static function () use ( &$primed, &$entries, &$validated, &$after_saved ): void {
				ExtensibleAbilities::register_prime(
					array(
						'resource'  => 'shipping_method',
						'namespace' => 'test-ext',
						'callback'  => static function ( array $objects ) use ( &$primed ): array {
							$primed = array_map( static fn( \WC_Shipping_Method $method ): int => $method->get_instance_id(), $objects );
							return array_fill_keys( $primed, true );
						},
					)
				);
				ExtensibleAbilities::register_field(
					array(
						'resource'            => 'shipping_method',
						'namespace'           => 'test-ext',
						'field'               => 'fee',
						'object_types'        => array( 'include' => array( 'test_carrier' ) ),
						'output_schema'       => array( 'type' => 'string' ),
						'input_schema'        => array( 'type' => 'string' ),
						'get_callback'        => static function ( \WC_Shipping_Method $method, $entry ) use ( &$entries ) {
							$entries[ $method->get_instance_id() ] = $entry;
							return get_option( 'test_fee_' . $method->get_instance_id(), '1' );
						},
						'after_save_callback' => static function ( \WC_Shipping_Method $method, string $fee ): void {
							update_option( 'test_fee_' . $method->get_instance_id(), $fee );
						},
					)
				);
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'shipping_method',
						'namespace'      => 'test-ext',
						'field'          => 'parked_at',
						'object_types'   => array( 'include' => array( 'test_carrier' ) ),
						'output_schema'  => array( 'type' => 'integer' ),
						'input_schema'   => array( 'type' => 'integer' ),
						'get_callback'   => static fn( \WC_Shipping_Method $method ): int => (int) $method->method_order,
						'stage_callback' => static function ( \WC_Shipping_Method $method, int $order ): void {
							$method->enabled      = 'no';
							$method->method_order = $order;
						},
					)
				);
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'shipping_method',
						'namespace'      => 'test-ext',
						'field'          => 'mode',
						'object_types'   => array( 'include' => array( 'test_carrier' ) ),
						'output_schema'  => array( 'type' => 'string' ),
						'input_schema'   => array( 'type' => 'string' ),
						'get_callback'   => static fn( \WC_Shipping_Method $method ): string => (string) ( get_option( $method->get_instance_option_key() )['test_mode'] ?? '' ),
						'stage_callback' => static function ( \WC_Shipping_Method $method, string $mode ): void {
							$method->instance_settings['test_mode'] = $mode;
						},
					)
				);
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'shipping_method',
						'namespace' => 'test-ext',
						'callback'  => static function ( ValidationContext $context ) use ( &$validated ): void {
							$method      = $context->object();
							$validated[] = array( $method->enabled, (int) $method->method_order, $method->get_option( 'cost' ), $method->get_title(), $method->get_option( 'requires', 'none' ) );
						},
					)
				);
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'shipping_method',
						'namespace' => 'test-ext',
						'callback'  => static function ( AfterSaveContext $context ) use ( &$after_saved ): void {
							foreach ( $context->saved() as $method ) {
								$after_saved[] = array( $method->get_instance_id(), $method->enabled, (int) $method->method_order, $method->get_title(), $method->get_option( 'requires' ) );
							}
						},
					)
				);
			}
		);
		$carrier = new class() extends \WC_Shipping_Flat_Rate {
			/**
			 * Typed setting property.
			 *
			 * @var int
			 */
			public int $delivery_days = 0;

			/**
			 * Give the subclass its own method ID.
			 *
			 * @param int $instance_id Instance ID.
			 */
			public function __construct( $instance_id = 0 ) {
				parent::__construct( $instance_id );
				$this->id = 'test_carrier';
			}
		};
		add_filter(
			'woocommerce_shipping_methods',
			static function ( array $methods ) use ( $carrier ): array {
				$methods['test_carrier'] = $carrier;
				return $methods;
			}
		);
		$instance_id = ( new \WC_Shipping_Zone( 0 ) )->add_shipping_method( 'test_carrier' );
		$flat_rate   = ( new \WC_Shipping_Zone( 0 ) )->add_shipping_method( 'flat_rate' );

		$update = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $instance_id,
				'enabled'     => false,
				'order'       => 5,
				'extensions'  => array( 'test-ext' => array( 'fee' => '7' ) ),
			)
		);
		$create = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => 0,
				'method_id' => 'flat_rate',
				'enabled'   => false,
				'settings'  => array(
					'cost'  => '3',
					'title' => 'Express',
				),
			)
		);
		$query  = $this->run_ability( 'woocommerce/shipping-zones-query', array( 'include' => array( 0 ) ) );

		$this->assertNotWPError( $update );
		$this->assertNotWPError( $create );
		$this->assertSame( array( 'no', 5 ), array_slice( $validated[0], 0, 2 ), 'The validator should see the new enabled state and order.' );
		$this->assertSame( array( 'no', '3', 'Express' ), array( $validated[1][0], $validated[1][2], $validated[1][3] ), 'The validator should read the new enabled state and settings of a new method through its getters.' );
		$this->assertSame( array( $create['method']['instance_id'], 'no', $create['method']['order'], 'Express' ), array_slice( $after_saved[1], 0, 4 ), 'The after-save callback should see the saved new method.' );
		$this->assertSame( '7', $update['method']['extensions']['test-ext']['fee'] );
		$this->assertEqualsCanonicalizing( array( $instance_id, $flat_rate, $create['method']['instance_id'] ), $primed );
		$this->assertTrue( $entries[ $instance_id ], 'The query should pass the primed entry to the field.' );
		$methods = array_column( $query['zones'][0]['methods'], null, 'instance_id' );
		$this->assertSame( '7', $methods[ $instance_id ]['extensions']['test-ext']['fee'] );
		$this->assertArrayNotHasKey( 'extensions', $methods[ $flat_rate ], 'A method of another type gets no field.' );

		$carrier_create = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'    => 0,
				'method_id'  => 'test_carrier',
				'extensions' => array(
					'test-ext' => array(
						'fee'  => '9',
						'mode' => 'test',
					),
				),
			)
		);
		$toggles        = did_action( 'woocommerce_shipping_zone_method_status_toggled' );
		$mode_update    = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $instance_id,
				'extensions'  => array( 'test-ext' => array( 'mode' => 'live' ) ),
			)
		);
		$toggles_after  = did_action( 'woocommerce_shipping_zone_method_status_toggled' );
		$free_shipping  = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => 0,
				'method_id' => 'free_shipping',
				'settings'  => array( 'title' => 'Free' ),
			)
		);
		$free_off       = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $free_shipping['method']['instance_id'],
				'enabled'     => false,
			)
		);

		$this->assertNotWPError( $carrier_create );
		$this->assertNotWPError( $free_shipping );
		$this->assertSame( '9', $carrier_create['method']['extensions']['test-ext']['fee'] );
		$this->assertSame( '9', get_option( 'test_fee_' . $carrier_create['method']['instance_id'] ), 'The field of a new extension method should be written.' );
		$this->assertNotWPError( $mode_update );
		$this->assertSame( 'test', get_option( 'woocommerce_test_carrier_' . $carrier_create['method']['instance_id'] . '_settings' )['test_mode'] ?? null, 'What a stage callback sets on a new method should be saved.' );
		$this->assertSame( 'live', get_option( "woocommerce_test_carrier_{$instance_id}_settings" )['test_mode'] ?? null, 'What a stage callback sets should be saved on an update that sends only the field.' );
		$this->assertSame( 'live', $mode_update['method']['extensions']['test-ext']['mode'] );
		$this->assertSame( 'none', $validated[4][4], 'A new method should answer get_option() with the empty value the caller passes.' );
		$this->assertSame( '', get_option( 'woocommerce_free_shipping_' . $free_shipping['method']['instance_id'] . '_settings' )['requires'] ?? null, 'The empty value of a read should not be saved.' );
		$this->assertSame( $toggles, $toggles_after, 'An update that does not change the enabled state should not report a toggle.' );
		$this->assertNotWPError( $free_off );
		$this->assertSame( '', end( $after_saved )[4], 'After-save callbacks should not see the empty value a validator read on an update that writes only the row.' );

		$fresh = ( new \WC_Shipping_Zone( 0 ) )->add_shipping_method( 'test_carrier' );
		update_option( "woocommerce_test_carrier_{$fresh}_settings", array( 'title' => 'Fresh' ) );
		$settings_writes = did_action( "update_option_woocommerce_test_carrier_{$fresh}_settings" );
		$fee_only        = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $fresh,
				'extensions'  => array( 'test-ext' => array( 'fee' => '6' ) ),
			)
		);

		$this->assertNotWPError( $fee_only );
		$this->assertSame( '6', get_option( 'test_fee_' . $fresh ) );
		$this->assertSame( $settings_writes, did_action( "update_option_woocommerce_test_carrier_{$fresh}_settings" ), 'An update that sends only a field with an after-save callback should not write the settings.' );

		$parked_create = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'    => 0,
				'method_id'  => 'test_carrier',
				'extensions' => array( 'test-ext' => array( 'parked_at' => 42 ) ),
			)
		);
		$parked_update = $this->run_ability(
			'woocommerce/shipping-zone-method-update',
			array(
				'instance_id' => $fresh,
				'extensions'  => array( 'test-ext' => array( 'parked_at' => 43 ) ),
			)
		);
		$this->assertNotWPError( $parked_create );
		$this->assertNotWPError( $parked_update );
		$created_row = \WC_Shipping_Zones::get_shipping_method( $parked_create['method']['instance_id'] );
		$updated_row = \WC_Shipping_Zones::get_shipping_method( $fresh );

		$this->assertSame( array( 'no', 42 ), array( $created_row->enabled, (int) $created_row->method_order ), 'The enabled state and order a stage callback sets should be saved on create.' );
		$this->assertSame( array( 'no', 43 ), array( $updated_row->enabled, (int) $updated_row->method_order ), 'The enabled state and order a stage callback sets should be saved on update.' );

		add_filter(
			'woocommerce_shipping_instance_form_fields_test_carrier',
			static function ( array $fields ): array {
				$fields['enabled']       = array(
					'type'    => 'checkbox',
					'default' => 'yes',
				);
				$fields['delivery_days'] = array(
					'type'    => 'number',
					'default' => '',
				);
				return $fields;
			}
		);
		$save_on_add = static function ( $new_instance_id, $type ): void {
			if ( 'test_carrier' === $type ) {
				update_option( "woocommerce_test_carrier_{$new_instance_id}_settings", array( 'title' => 'Hooked' ) );
			}
		};
		add_action( 'woocommerce_shipping_zone_method_added', $save_on_add, 10, 2 );
		$explicit_off = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => 0,
				'method_id' => 'test_carrier',
				'enabled'   => false,
			)
		);
		remove_action( 'woocommerce_shipping_zone_method_added', $save_on_add );
		$hooked_title = end( $after_saved )[3] ?? null;
		$staged_off   = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'    => 0,
				'method_id'  => 'test_carrier',
				'extensions' => array( 'test-ext' => array( 'parked_at' => 44 ) ),
			)
		);

		$this->assertSame( 'no', \WC_Shipping_Zones::get_shipping_method( $explicit_off['method']['instance_id'] )->enabled, 'An instance setting named enabled should not override the enabled state the input sent.' );
		$this->assertSame( 'Hooked', get_option( 'woocommerce_test_carrier_' . $explicit_off['method']['instance_id'] . '_settings' )['title'] ?? null, 'A create that sends no settings should keep the settings a method-added callback saved.' );
		$this->assertSame( 'Hooked', $hooked_title, 'The after-save callback should see the settings a method-added callback saved.' );
		$this->assertSame( 'no', \WC_Shipping_Zones::get_shipping_method( $staged_off['method']['instance_id'] )->enabled, 'An instance setting named enabled should not override the enabled state a stage callback set.' );
		$this->assertFalse( has_filter( 'woocommerce_shipping_free_shipping_option' ), 'The create should remove the filter it adds.' );

		$save_cost_on_add = static function ( $new_instance_id, $type ): void {
			if ( 'flat_rate' === $type ) {
				update_option( "woocommerce_flat_rate_{$new_instance_id}_settings", array( 'cost' => '9' ) );
			}
			if ( 'free_shipping' === $type ) {
				update_option( "woocommerce_free_shipping_{$new_instance_id}_settings", array( 'requires' => '' ) );
			}
		};
		add_action( 'woocommerce_shipping_zone_method_added', $save_cost_on_add, 10, 2 );
		$partial = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => 0,
				'method_id' => 'flat_rate',
				'settings'  => array( 'title' => 'Partial' ),
			)
		);
		$minimum = $this->run_ability(
			'woocommerce/shipping-zone-method-create',
			array(
				'zone_id'   => 0,
				'method_id' => 'free_shipping',
				'settings'  => array( 'min_amount' => '50' ),
			)
		);
		remove_action( 'woocommerce_shipping_zone_method_added', $save_cost_on_add );

		$this->assertNotWPError( $partial );
		$partial_settings = get_option( 'woocommerce_flat_rate_' . $partial['method']['instance_id'] . '_settings' );
		$this->assertSame( array( 'Partial', '9' ), array( $partial_settings['title'] ?? null, $partial_settings['cost'] ?? null ), 'A create should keep the settings a method-added callback saved that the input did not send.' );
		$this->assertNotWPError( $minimum );
		$this->assertSame( 'min_amount', get_option( 'woocommerce_free_shipping_' . $minimum['method']['instance_id'] . '_settings' )['requires'] ?? null, 'A create should keep the requires setting it inferred from the minimum over what a method-added callback saved.' );
	}

	/**
	 * @testdox Should remove one method, leave the others offered at checkout, and refuse a repeated call.
	 */
	public function test_deletes_a_method_and_keeps_the_others(): void {
		$zone_id      = $this->create_germany_zone();
		$flat_rate_id = $this->add_method( $zone_id, 'flat_rate', array( 'settings' => array( 'cost' => '5' ) ) );
		$pickup_id    = $this->add_method( $zone_id, 'local_pickup' );
		$deleted      = 0;
		add_action(
			'woocommerce_shipping_zone_method_deleted',
			static function () use ( &$deleted ): void {
				++$deleted;
			}
		);

		$result = $this->run_ability( 'woocommerce/shipping-zone-method-delete', array( 'instance_id' => $pickup_id ) );
		$replay = $this->run_ability( 'woocommerce/shipping-zone-method-delete', array( 'instance_id' => $pickup_id ) );

		$this->assertNotWPError( $result );
		$this->assertSame( $pickup_id, $result['method']['instance_id'] );
		$this->assertSame( 'local_pickup', $result['method']['method_id'] );
		$this->assertSame( $zone_id, $result['zone_id'] );
		$this->assertSame( 1, $result['remaining_enabled_methods'] );
		$this->assertSame( array( $flat_rate_id ), array_keys( ( new \WC_Shipping_Zone( $zone_id ) )->get_shipping_methods() ) );
		$this->assertSame( array( 'flat_rate' => '5' ), $this->rates_for_cart_of( 40 ), 'The flat rate should still be offered.' );
		$this->assertWPError( $replay );
		$this->assertSame( 'woocommerce_ability_shipping_method_not_found', $replay->get_error_code() );
		$this->assertSame( 1, $deleted, 'The deleted hook should fire once.' );
	}

	/**
	 * @testdox Should report no enabled methods left when the last enabled one is removed, even with a disabled one still in the zone.
	 */
	public function test_reports_when_the_last_enabled_method_is_removed(): void {
		$zone_id      = $this->create_germany_zone();
		$flat_rate_id = $this->add_method( $zone_id, 'flat_rate', array( 'settings' => array( 'cost' => '5' ) ) );
		$this->add_method( $zone_id, 'free_shipping', array( 'enabled' => false ) );

		$result = $this->run_ability( 'woocommerce/shipping-zone-method-delete', array( 'instance_id' => $flat_rate_id ) );

		$this->assertNotWPError( $result );
		$this->assertSame( 0, $result['remaining_enabled_methods'] );
		$this->assertCount( 1, ( new \WC_Shipping_Zone( $zone_id ) )->get_shipping_methods(), 'The disabled method should stay.' );
		$this->assertSame( array(), $this->rates_for_cart_of( 40 ), 'Checkout should offer no shipping to the zone.' );
	}

	/**
	 * @testdox Should remove a method from an extension, which the other method writes refuse, without reporting its settings.
	 */
	public function test_deletes_extension_methods(): void {
		$instance_id = $this->add_test_carrier_method();

		$result = $this->run_ability( 'woocommerce/shipping-zone-method-delete', array( 'instance_id' => $instance_id ) );

		$this->assertNotWPError( $result );
		$this->assertSame( 'test_carrier', $result['method']['method_id'] );
		$this->assertSame( 0, $result['zone_id'] );
		$this->assertArrayNotHasKey( 'settings', $result['method'] );
		$this->assertFalse( \WC_Shipping_Zones::get_shipping_method( $instance_id ) );
	}

	/**
	 * @testdox Should report the extension fields of a deleted method, and show validators and after-save callbacks the delete.
	 */
	public function test_delete_runs_the_extension_steps(): void {
		$validated   = array();
		$after_saved = array();
		$this->enable_extensible_abilities(
			static function () use ( &$validated, &$after_saved ): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'      => 'shipping_method',
						'namespace'     => 'test-ext',
						'field'         => 'fee',
						'object_types'  => array( 'include' => array( 'test_carrier' ) ),
						'output_schema' => array( 'type' => 'string' ),
						'get_callback'  => static fn( \WC_Shipping_Method $method ): string => (string) get_option( 'test_fee_' . $method->get_instance_id(), '' ),
					)
				);
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'shipping_method',
						'namespace' => 'test-ext',
						'callback'  => static function ( ValidationContext $context ) use ( &$validated ): void {
							$validated[] = array( $context->object()->get_instance_id(), $context->deleting() );
						},
					)
				);
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'shipping_method',
						'namespace' => 'test-ext',
						'callback'  => static function ( AfterSaveContext $context ) use ( &$after_saved ): void {
							$after_saved[] = array(
								count( $context->saved() ),
								array_map( static fn( \WC_Shipping_Method $method ): int => $method->get_instance_id(), $context->deleted() ),
							);
						},
					)
				);
			}
		);
		$instance_id = $this->add_test_carrier_method();
		update_option( 'test_fee_' . $instance_id, '4' );

		$result = $this->run_ability( 'woocommerce/shipping-zone-method-delete', array( 'instance_id' => $instance_id ) );

		$this->assertNotWPError( $result );
		$this->assertSame( '4', $result['method']['extensions']['test-ext']['fee'] );
		$this->assertSame( array( array( $instance_id, true ) ), $validated, 'The validator should see the method with deleting set.' );
		$this->assertSame( array( array( 0, array( $instance_id ) ) ), $after_saved, 'The after-save callback should get the deleted method and nothing saved.' );
		$this->assertFalse( \WC_Shipping_Zones::get_shipping_method( $instance_id ) );
	}

	/**
	 * @testdox Should let a validator refuse a delete, and then keep the method.
	 */
	public function test_a_validator_can_refuse_a_delete(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'shipping_method',
						'namespace' => 'test-ext',
						'callback'  => static fn( ValidationContext $context ) => $context->deleting() ? new \WP_Error( 'test_keep', 'Keep it.' ) : null,
					)
				);
			}
		);
		$instance_id = $this->add_method( $this->create_germany_zone(), 'flat_rate', array( 'settings' => array( 'cost' => '5' ) ) );

		$result = $this->run_ability( 'woocommerce/shipping-zone-method-delete', array( 'instance_id' => $instance_id ) );

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_keep', $result->get_error_code() );
		$this->assertInstanceOf( \WC_Shipping_Method::class, \WC_Shipping_Zones::get_shipping_method( $instance_id ), 'The method should stay.' );
	}

	/**
	 * @testdox Should restore the method and its settings when an after-save callback refuses the delete.
	 */
	public function test_refused_delete_rolls_back(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'shipping_method',
						'namespace' => 'test-ext',
						'callback'  => static fn( AfterSaveContext $context ) => array() === $context->deleted() ? null : new \WP_Error( 'test_undo', 'Undo it.' ),
					)
				);
			}
		);
		$zone_id     = $this->create_germany_zone();
		$instance_id = $this->add_method( $zone_id, 'flat_rate', array( 'settings' => array( 'cost' => '5' ) ) );

		$result = $this->run_ability( 'woocommerce/shipping-zone-method-delete', array( 'instance_id' => $instance_id ) );

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_undo', $result->get_error_code() );
		$this->assertInstanceOf( \WC_Shipping_Method::class, \WC_Shipping_Zones::get_shipping_method( $instance_id ), 'The method should be back.' );
		$this->assertSame( '5', get_option( 'woocommerce_flat_rate_' . $instance_id . '_settings' )['cost'] ?? null, 'Its settings should be back.' );
		$this->assertSame( array( 'flat_rate' => '5' ), $this->rates_for_cart_of( 40 ), 'Checkout should offer the method again.' );
	}

	/**
	 * @testdox Should refuse to delete a method for a user who may edit shipping settings but not delete them.
	 */
	public function test_delete_requires_settings_delete_permission(): void {
		$instance_id = ( new \WC_Shipping_Zone( 0 ) )->add_shipping_method( 'flat_rate' );
		add_filter(
			'woocommerce_rest_check_permissions',
			static function ( $permission, $context ) {
				return 'delete' === $context ? false : $permission;
			},
			10,
			2
		);

		$result = $this->run_ability( 'woocommerce/shipping-zone-method-delete', array( 'instance_id' => $instance_id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		$this->assertInstanceOf( \WC_Shipping_Method::class, \WC_Shipping_Zones::get_shipping_method( $instance_id ), 'The method should stay.' );
		$this->assertNotWPError(
			$this->run_ability(
				'woocommerce/shipping-zone-method-update',
				array(
					'instance_id' => $instance_id,
					'enabled'     => false,
				)
			),
			'Editing should still be allowed.'
		);
	}

	/**
	 * @testdox Should create a zone with state and postcode locations in the given order.
	 */
	public function test_creates_a_zone_with_locations(): void {
		$result = $this->run_ability(
			'woocommerce/shipping-zone-create',
			array(
				'name'      => 'California <b>metro</b>',
				'order'     => 3,
				'locations' => array(
					array(
						'code' => 'US:CA',
						'type' => 'state',
					),
					array(
						'code' => '90*',
						'type' => 'postcode',
					),
				),
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( 'California metro', $result['zone']['name'] );
		$this->assertSame( 3, $result['zone']['order'] );
		$this->assertSame(
			array(
				array(
					'code' => 'US:CA',
					'type' => 'state',
				),
				array(
					'code' => '90*',
					'type' => 'postcode',
				),
			),
			$result['zone']['locations']
		);
		$this->assertSame( array(), $result['zone']['methods'] );
	}

	/**
	 * @testdox Should refuse a zone without locations, which would match every address, or with a code longer than the column.
	 * @testWith [[]]
	 *           [[{"code": "%s", "type": "postcode"}]]
	 *
	 * @param array $locations Locations to send.
	 */
	public function test_refuses_zone_locations_that_cannot_be_saved( array $locations ): void {
		$zone_count = count( \WC_Shipping_Zones::get_zones() );
		if ( isset( $locations[0]['code'] ) ) {
			$locations[0]['code'] = str_repeat( '1', 201 );
		}

		$result = $this->run_ability(
			'woocommerce/shipping-zone-create',
			array(
				'name'      => 'Everywhere',
				'locations' => $locations,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertCount( $zone_count, \WC_Shipping_Zones::get_zones(), 'No zone should be created.' );
	}

	/**
	 * @testdox Should refuse a location code WooCommerce does not know, or one that does not fit its type, and save nothing.
	 * @testWith ["XX", "country"]
	 *           ["UK", "country"]
	 *           ["US:ZZ", "state"]
	 *           ["DE:BY", "state"]
	 *           ["XX", "continent"]
	 *           ["US:CA", "country"]
	 *           ["DE", "state"]
	 *           ["EU", "country"]
	 *
	 * @param string $code Location code.
	 * @param string $type Location type.
	 */
	public function test_refuses_unknown_location_codes( string $code, string $type ): void {
		$zone_count = count( \WC_Shipping_Zones::get_zones() );

		$result = $this->run_ability(
			'woocommerce/shipping-zone-create',
			array(
				'name'      => 'Nowhere',
				'locations' => array(
					array(
						'code' => $code,
						'type' => $type,
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_shipping_zone_location_invalid', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertStringContainsString( "{$code} ({$type})", $result->get_error_message() );
		$this->assertCount( $zone_count, \WC_Shipping_Zones::get_zones(), 'No zone should be created.' );
	}

	/**
	 * @testdox Should refuse a postcode that is empty once cleaned, or longer than 200 characters as stored, and save nothing.
	 * @dataProvider provide_postcodes_that_cannot_be_stored
	 *
	 * @param string $code Postcode pattern.
	 */
	public function test_refuses_postcodes_that_cannot_be_stored( string $code ): void {
		$zone_count = count( \WC_Shipping_Zones::get_zones() );

		$result = $this->run_ability(
			'woocommerce/shipping-zone-create',
			array(
				'name'      => 'Nowhere',
				'locations' => array(
					array(
						'code' => $code,
						'type' => 'postcode',
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_shipping_zone_location_invalid', $result->get_error_code() );
		$this->assertCount( $zone_count, \WC_Shipping_Zones::get_zones(), 'No zone should be created.' );
	}

	/**
	 * Postcodes that fit the input schema but not the stored form.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_postcodes_that_cannot_be_stored(): array {
		return array(
			'only spaces'                   => array( '   ' ),
			'ellipses that expand past 200' => array( str_repeat( "\u{2026}", 67 ) ),
		);
	}

	/**
	 * @testdox Should name every bad location code in one error.
	 */
	public function test_names_every_bad_location_code_in_one_error(): void {
		$result = $this->run_ability(
			'woocommerce/shipping-zone-create',
			array(
				'name'      => 'Mixed',
				'locations' => array(
					array(
						'code' => 'UK',
						'type' => 'country',
					),
					array(
						'code' => 'DE',
						'type' => 'country',
					),
					array(
						'code' => 'US:ZZ',
						'type' => 'state',
					),
					array(
						'code' => 'XX',
						'type' => 'continent',
					),
				),
			)
		);

		$this->assertWPError( $result );
		$message = $result->get_error_message();
		foreach ( array( 'UK (country)', 'US:ZZ (state)', 'XX (continent)' ) as $bad ) {
			$this->assertStringContainsString( $bad, $message );
		}
		$this->assertStringNotContainsString( 'DE (country)', $message, 'A valid code should not be named.' );
	}

	/**
	 * @testdox Should save known codes of each type in the form WooCommerce stores, so the zone matches an address.
	 */
	public function test_saves_known_location_codes_in_stored_form(): void {
		$result = $this->run_ability(
			'woocommerce/shipping-zone-create',
			array(
				'name'      => 'Known',
				'locations' => array(
					array(
						'code' => 'gb',
						'type' => 'country',
					),
					array(
						'code' => 'us:ca',
						'type' => 'state',
					),
					array(
						'code' => 'MA:MAAGD',
						'type' => 'state',
					),
					array(
						'code' => 'eu',
						'type' => 'continent',
					),
					array(
						'code' => 'sw1a*',
						'type' => 'postcode',
					),
				),
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame(
			array( 'GB', 'US:CA', 'MA:maagd', 'EU', 'SW1A*' ),
			array_column( $result['zone']['locations'], 'code' )
		);
		$package = array(
			'destination' => array(
				'country'  => 'GB',
				'state'    => '',
				'postcode' => 'SW1A 1AA',
			),
		);
		$this->assertSame( $result['zone']['id'], \WC_Shipping_Zones::get_zone_matching_package( $package )->get_id() );
	}

	/**
	 * @testdox Should refuse a zone name with nothing left after cleaning.
	 */
	public function test_refuses_an_empty_zone_name(): void {
		$result = $this->run_ability(
			'woocommerce/shipping-zone-create',
			array(
				'name'      => '  <b></b> ',
				'locations' => self::GERMANY,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_shipping_zone_name_empty', $result->get_error_code() );
	}

	/**
	 * @testdox Should refuse every shipping write while shipping is turned off, and save nothing.
	 */
	public function test_refuses_writes_while_shipping_is_disabled(): void {
		$instance_id = ( new \WC_Shipping_Zone( 0 ) )->add_shipping_method( 'flat_rate' );
		$zone_id     = $this->create_germany_zone();
		$zone_count  = count( \WC_Shipping_Zones::get_zones() );
		update_option( 'woocommerce_ship_to_countries', 'disabled' );

		$results = array(
			$this->run_ability(
				'woocommerce/shipping-zone-create',
				array(
					'name'      => 'Refused',
					'locations' => self::GERMANY,
				)
			),
			$this->run_ability(
				'woocommerce/shipping-zone-method-create',
				array(
					'zone_id'   => 0,
					'method_id' => 'free_shipping',
				)
			),
			$this->run_ability(
				'woocommerce/shipping-zone-method-update',
				array(
					'instance_id' => $instance_id,
					'settings'    => array( 'cost' => '9' ),
				)
			),
			$this->run_ability( 'woocommerce/shipping-zone-method-delete', array( 'instance_id' => $instance_id ) ),
			$this->run_ability(
				'woocommerce/shipping-zone-update',
				array(
					'id'   => $zone_id,
					'name' => 'Renamed',
				)
			),
			$this->run_ability( 'woocommerce/shipping-zone-delete', array( 'id' => $zone_id ) ),
		);

		foreach ( $results as $result ) {
			$this->assertWPError( $result );
			$this->assertSame( 'woocommerce_ability_shipping_disabled', $result->get_error_code() );
		}
		$this->assertStringNotContainsString( 'Turn it on', $results[3]->get_error_message(), 'A delete should not suggest turning shipping on for the whole store.' );
		$this->assertStringNotContainsString( 'Turn it on', $results[5]->get_error_message(), 'A zone delete should not suggest turning shipping on for the whole store.' );
		$this->assertCount( $zone_count, \WC_Shipping_Zones::get_zones(), 'No zone should be created or deleted.' );
		$this->assertSame( 'Germany', ( new \WC_Shipping_Zone( $zone_id ) )->get_zone_name(), 'The zone should keep its name.' );
		$this->assertCount( 1, ( new \WC_Shipping_Zone( 0 ) )->get_shipping_methods(), 'No method should be added or removed.' );
		$this->assertFalse( get_option( "woocommerce_flat_rate_{$instance_id}_settings" ), 'The flat rate settings should stay untouched.' );
	}

	/**
	 * @testdox Should let a shop manager write shipping, and refuse a user who cannot manage WooCommerce.
	 */
	public function test_requires_settings_permission(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertWPError(
			$this->run_ability(
				'woocommerce/shipping-zone-create',
				array(
					'name'      => 'Refused',
					'locations' => self::GERMANY,
				)
			)
		);
		$this->assertWPError(
			$this->run_ability(
				'woocommerce/shipping-zone-method-create',
				array(
					'zone_id'   => 0,
					'method_id' => 'flat_rate',
				)
			)
		);
		$this->assertSame( array(), ( new \WC_Shipping_Zone( 0 ) )->get_shipping_methods() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertGreaterThan( 0, $this->create_germany_zone() );
	}

	/**
	 * @testdox Should replace the zone's regions, keep its name and methods, and return the old regions so sending them back undoes the change.
	 */
	public function test_updates_zone_locations_and_undoes_with_previous(): void {
		$zone_id             = $this->create_germany_zone();
		$flat_rate_id        = $this->add_method( $zone_id, 'flat_rate', array( 'settings' => array( 'cost' => '5' ) ) );
		$germany_and_austria = array_merge(
			self::GERMANY,
			array(
				array(
					'code' => 'at',
					'type' => 'country',
				),
			)
		);

		$result = $this->run_ability(
			'woocommerce/shipping-zone-update',
			array(
				'id'        => $zone_id,
				'locations' => $germany_and_austria,
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'DE', 'AT' ), array_column( $result['zone']['locations'], 'code' ), 'Codes should be saved in stored form.' );
		$this->assertSame( 'Germany', $result['zone']['name'] );
		$this->assertSame( array( $flat_rate_id ), array_column( $result['zone']['methods'], 'instance_id' ) );
		$this->assertEquals( (object) array( 'locations' => self::GERMANY ), $result['previous'], 'Previous should hold only the sent field, as stored before.' );

		$undo = $this->run_ability(
			'woocommerce/shipping-zone-update',
			array_merge( array( 'id' => $zone_id ), (array) $result['previous'] )
		);

		$this->assertNotWPError( $undo );
		$this->assertSame( self::GERMANY, $undo['zone']['locations'] );
		$this->assertSame( array( 'flat_rate' => '5' ), $this->rates_for_cart_of( 40 ), 'Checkout in Germany should still offer the zone\'s rate.' );
	}

	/**
	 * @testdox Should rename and reorder a zone without touching its regions.
	 */
	public function test_renames_and_reorders_a_zone(): void {
		$zone_id = $this->create_germany_zone();

		$result = $this->run_ability(
			'woocommerce/shipping-zone-update',
			array(
				'id'    => $zone_id,
				'name'  => ' Central <b>Europe</b> ',
				'order' => 4,
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( 'Central Europe', $result['zone']['name'] );
		$this->assertSame( 4, $result['zone']['order'] );
		$this->assertSame( self::GERMANY, $result['zone']['locations'] );
		$this->assertEquals(
			(object) array(
				'name'  => 'Germany',
				'order' => 0,
			),
			$result['previous']
		);
		$stored = new \WC_Shipping_Zone( $zone_id );
		$this->assertSame( array( 'Central Europe', 4 ), array( $stored->get_zone_name(), $stored->get_zone_order() ) );
	}

	/**
	 * @testdox Should leave out of previous a stored value the input refuses, such as an empty region list.
	 */
	public function test_previous_leaves_out_values_that_are_not_valid_input(): void {
		$zone = new \WC_Shipping_Zone( null );
		$zone->set_zone_name( 'Unfinished' );
		$zone->save();

		$result = $this->run_ability(
			'woocommerce/shipping-zone-update',
			array(
				'id'        => $zone->get_id(),
				'name'      => 'Germany',
				'locations' => self::GERMANY,
			)
		);

		$this->assertNotWPError( $result );
		$this->assertEquals( (object) array( 'name' => 'Unfinished' ), $result['previous'] );
	}

	/**
	 * @testdox Should leave out of previous stored regions the input refuses, such as the code UK saved through REST.
	 */
	public function test_previous_leaves_out_regions_the_input_refuses(): void {
		$zone_id = $this->create_germany_zone();
		$zone    = new \WC_Shipping_Zone( $zone_id );
		$zone->add_location( 'UK', 'country' );
		$zone->save();

		$result = $this->run_ability(
			'woocommerce/shipping-zone-update',
			array(
				'id'        => $zone_id,
				'name'      => 'Germany only',
				'locations' => self::GERMANY,
			)
		);

		$this->assertNotWPError( $result );
		$this->assertEquals( (object) array( 'name' => 'Germany' ), $result['previous'] );
	}

	/**
	 * @testdox Should return the stored values in previous, not what view filters make of them.
	 */
	public function test_previous_holds_stored_values_without_view_filters(): void {
		$zone_id = $this->create_germany_zone();
		add_filter( 'woocommerce_shipping_zone_get_zone_name', static fn( $name ) => "Decorated {$name}" );

		$result = $this->run_ability(
			'woocommerce/shipping-zone-update',
			array(
				'id'   => $zone_id,
				'name' => 'Deutschland',
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( 'Germany', $result['previous']->name ?? null );
	}

	/**
	 * @testdox Should refuse an update that sends no change, or a bad name or region, and save nothing.
	 * @testWith [{}, "woocommerce_ability_shipping_zone_no_fields"]
	 *           [{"name": " <b></b> "}, "woocommerce_ability_shipping_zone_name_empty"]
	 *           [{"name": "Renamed", "locations": [{"code": "UK", "type": "country"}]}, "woocommerce_ability_shipping_zone_location_invalid"]
	 *
	 * @param array  $input Input besides the zone ID.
	 * @param string $code  Expected error code.
	 */
	public function test_refuses_bad_zone_updates( array $input, string $code ): void {
		$zone_id = $this->create_germany_zone();

		$result = $this->run_ability( 'woocommerce/shipping-zone-update', array_merge( array( 'id' => $zone_id ), $input ) );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$stored = new \WC_Shipping_Zone( $zone_id );
		$this->assertSame( 'Germany', $stored->get_zone_name() );
		$this->assertSame( array( 'DE' ), array_column( $stored->get_zone_locations(), 'code' ) );
	}

	/**
	 * @testdox Should refuse to change or delete the zone for locations no other zone covers, and keep its methods.
	 * @testWith ["woocommerce/shipping-zone-update", {"id": 0, "name": "Elsewhere"}]
	 *           ["woocommerce/shipping-zone-delete", {"id": 0}]
	 *
	 * @param string $ability Ability name.
	 * @param array  $input   Ability input.
	 */
	public function test_refuses_the_rest_of_the_world_zone( string $ability, array $input ): void {
		$instance_id = ( new \WC_Shipping_Zone( 0 ) )->add_shipping_method( 'flat_rate' );

		$result = $this->run_ability( $ability, $input );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_shipping_zone_rest_of_world', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( array( $instance_id ), array_keys( ( new \WC_Shipping_Zone( 0 ) )->get_shipping_methods() ) );
	}

	/**
	 * @testdox Should delete a zone with its methods and their settings, return what was deleted, and refuse a repeated call.
	 */
	public function test_deletes_a_zone_with_its_methods(): void {
		$zone_id      = $this->create_germany_zone();
		$flat_rate_id = $this->add_method( $zone_id, 'flat_rate', array( 'settings' => array( 'cost' => '5' ) ) );
		$this->assertSame( array( 'flat_rate' => '5' ), $this->rates_for_cart_of( 40 ), 'The fixture zone should offer its rate first.' );
		$deleted = 0;
		add_action(
			'woocommerce_delete_shipping_zone',
			static function () use ( &$deleted ): void {
				++$deleted;
			}
		);

		$result = $this->run_ability( 'woocommerce/shipping-zone-delete', array( 'id' => $zone_id ) );
		$replay = $this->run_ability( 'woocommerce/shipping-zone-delete', array( 'id' => $zone_id ) );

		$this->assertNotWPError( $result );
		$this->assertSame( $zone_id, $result['zone']['id'] );
		$this->assertSame( self::GERMANY, $result['zone']['locations'] );
		$this->assertSame( array( $flat_rate_id ), array_column( $result['zone']['methods'], 'instance_id' ) );
		$this->assertSame( '5', $result['zone']['methods'][0]['settings']->cost, 'The deleted method should be reported with its settings.' );
		$this->assertFalse( \WC_Shipping_Zones::get_shipping_method( $flat_rate_id ), 'The method should be gone.' );
		$this->assertFalse( get_option( "woocommerce_flat_rate_{$flat_rate_id}_settings" ), 'The method settings should be gone.' );
		$this->assertSame( array(), $this->rates_for_cart_of( 40 ), 'Germany should fall back to the zone for uncovered locations, which has no methods.' );
		$this->assertWPError( $replay );
		$this->assertSame( 'woocommerce_ability_shipping_zone_not_found', $replay->get_error_code() );
		$this->assertSame( 1, $deleted, 'The deleted hook should fire once.' );
	}

	/**
	 * @testdox Should show the zone and method validators and after-save callbacks the zone delete, each with its own objects.
	 */
	public function test_zone_delete_runs_the_extension_steps(): void {
		$seen = array();
		$this->enable_extensible_abilities(
			static function () use ( &$seen ): void {
				$ids = array(
					'shipping_zone'   => static fn( \WC_Shipping_Zone $zone ): int => (int) $zone->get_id(),
					'shipping_method' => static fn( \WC_Shipping_Method $method ): int => $method->get_instance_id(),
				);
				foreach ( $ids as $resource => $id ) {
					ExtensibleAbilities::register_validator(
						array(
							'resource'  => $resource,
							'namespace' => 'test-ext',
							'callback'  => static function ( ValidationContext $context ) use ( &$seen, $resource, $id ): void {
								$seen[ $resource ]['validated'][] = array( $id( $context->object() ), $context->deleting() );
							},
						)
					);
					ExtensibleAbilities::register_after_save(
						array(
							'resource'  => $resource,
							'namespace' => 'test-ext',
							'callback'  => static function ( AfterSaveContext $context ) use ( &$seen, $resource, $id ): void {
								$seen[ $resource ]['deleted'] = array_map( $id, $context->deleted() );
							},
						)
					);
				}
			}
		);
		$zone_id      = $this->create_germany_zone();
		$flat_rate_id = $this->add_method( $zone_id, 'flat_rate', array( 'settings' => array( 'cost' => '5' ) ) );
		$seen         = array();

		$result = $this->run_ability( 'woocommerce/shipping-zone-delete', array( 'id' => $zone_id ) );

		$this->assertNotWPError( $result );
		$this->assertSame(
			array(
				'shipping_zone'   => array(
					'validated' => array( array( $zone_id, true ) ),
					'deleted'   => array( $zone_id ),
				),
				'shipping_method' => array(
					'validated' => array( array( $flat_rate_id, true ) ),
					'deleted'   => array( $flat_rate_id ),
				),
			),
			$seen
		);
	}

	/**
	 * @testdox Should let a shipping method validator refuse a zone delete, and then keep the zone and its methods.
	 */
	public function test_a_method_validator_can_refuse_a_zone_delete(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'shipping_method',
						'namespace' => 'test-ext',
						'callback'  => static fn( ValidationContext $context ) => $context->deleting() ? new \WP_Error( 'test_keep', 'Keep it.' ) : null,
					)
				);
			}
		);
		$zone_id      = $this->create_germany_zone();
		$flat_rate_id = $this->add_method( $zone_id, 'flat_rate', array( 'settings' => array( 'cost' => '5' ) ) );

		$result = $this->run_ability( 'woocommerce/shipping-zone-delete', array( 'id' => $zone_id ) );

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_keep', $result->get_error_code() );
		$this->assertSame( array( 'flat_rate' => '5' ), $this->rates_for_cart_of( 40 ), 'The zone and its method should stay.' );
		$this->assertInstanceOf( \WC_Shipping_Method::class, \WC_Shipping_Zones::get_shipping_method( $flat_rate_id ) );
	}

	/**
	 * @testdox Should restore the zone, its methods and their settings when an after-save callback refuses the zone delete.
	 */
	public function test_refused_zone_delete_rolls_back(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'shipping_method',
						'namespace' => 'test-ext',
						'callback'  => static fn( AfterSaveContext $context ) => array() === $context->deleted() ? null : new \WP_Error( 'test_undo', 'Undo it.' ),
					)
				);
			}
		);
		$zone_id      = $this->create_germany_zone();
		$flat_rate_id = $this->add_method( $zone_id, 'flat_rate', array( 'settings' => array( 'cost' => '5' ) ) );

		$result = $this->run_ability( 'woocommerce/shipping-zone-delete', array( 'id' => $zone_id ) );

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_undo', $result->get_error_code() );
		$this->assertSame( self::GERMANY, $this->run_ability( 'woocommerce/shipping-zones-query', array( 'include' => array( $zone_id ) ) )['zones'][0]['locations'] ?? null, 'The zone should be back.' );
		$this->assertSame( '5', get_option( 'woocommerce_flat_rate_' . $flat_rate_id . '_settings' )['cost'] ?? null, 'The method settings should be back.' );
		$this->assertSame( array( 'flat_rate' => '5' ), $this->rates_for_cart_of( 40 ), 'Checkout should offer the method again.' );
	}

	/**
	 * @testdox Should restore the zone and leave its method settings readable when a delete hook throws.
	 */
	public function test_zone_delete_rolls_back_when_the_delete_hook_throws(): void {
		$zone_id      = $this->create_germany_zone();
		$flat_rate_id = $this->add_method( $zone_id, 'flat_rate', array( 'settings' => array( 'cost' => '5' ) ) );
		add_action(
			'woocommerce_delete_shipping_zone',
			static function (): void {
				throw new \RuntimeException( 'Sync failed.' );
			}
		);

		try {
			$this->run_ability( 'woocommerce/shipping-zone-delete', array( 'id' => $zone_id ) );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Sync failed.', $e->getMessage() );
		}

		$this->assertSame( self::GERMANY, $this->run_ability( 'woocommerce/shipping-zones-query', array( 'include' => array( $zone_id ) ) )['zones'][0]['locations'] ?? null, 'The zone should be back.' );
		$this->assertSame( '5', get_option( 'woocommerce_flat_rate_' . $flat_rate_id . '_settings' )['cost'] ?? null, 'The method settings should be readable again.' );
	}

	/**
	 * @testdox Should let a shipping zone validator refuse a zone create or update, and then save nothing.
	 */
	public function test_a_zone_validator_can_refuse_a_zone_write(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'shipping_zone',
						'namespace' => 'test-ext',
						'callback'  => static fn( ValidationContext $context ) => 'Blocked' === $context->object()->get_zone_name() ? new \WP_Error( 'test_block', 'No.' ) : null,
					)
				);
			}
		);
		$zone_id = $this->create_germany_zone();

		$update = $this->run_ability(
			'woocommerce/shipping-zone-update',
			array(
				'id'   => $zone_id,
				'name' => 'Blocked',
			)
		);
		$create = $this->run_ability(
			'woocommerce/shipping-zone-create',
			array(
				'name'      => 'Blocked',
				'locations' => array(
					array(
						'code' => 'FR',
						'type' => 'country',
					),
				),
			)
		);

		$this->assertStringEndsWith( 'test_block', $update->get_error_code() );
		$this->assertStringEndsWith( 'test_block', $create->get_error_code() );
		$this->assertSame( array( $zone_id ), array_keys( \WC_Shipping_Zones::get_zones() ), 'No zone should be created.' );
		$this->assertNotSame( 'Blocked', ( new \WC_Shipping_Zone( $zone_id ) )->get_zone_name() );
	}

	/**
	 * @testdox Should refuse to delete a zone for a user who may edit shipping settings but not delete them.
	 */
	public function test_zone_delete_requires_settings_delete_permission(): void {
		$zone_id = $this->create_germany_zone();
		add_filter(
			'woocommerce_rest_check_permissions',
			static function ( $permission, $context ) {
				return 'delete' === $context ? false : $permission;
			},
			10,
			2
		);

		$result = $this->run_ability( 'woocommerce/shipping-zone-delete', array( 'id' => $zone_id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		$this->assertNotWPError(
			$this->run_ability(
				'woocommerce/shipping-zone-update',
				array(
					'id'   => $zone_id,
					'name' => 'Still here',
				)
			),
			'Editing should still be allowed.'
		);
	}
}
