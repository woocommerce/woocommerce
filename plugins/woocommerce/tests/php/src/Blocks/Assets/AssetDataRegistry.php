<?php

namespace Automattic\WooCommerce\Tests\Blocks\Assets;

use Automattic\WooCommerce\Blocks\Assets\Api;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Tests\Blocks\Mocks\AssetDataRegistryMock;
use Automattic\WooCommerce\Blocks\Package;
use InvalidArgumentException;

/**
 * Tests for the AssetDataRegistry class.
 *
 * @since $VID:$
 */
class AssetDataRegistry extends \WP_UnitTestCase {
	private $registry;

	protected function setUp(): void {
		parent::setUp();

		$this->registry = new AssetDataRegistryMock(
			Package::container()->get( API::class )
		);
	}

	public function test_initial_data() {
		$this->assertEmpty( $this->registry->get() );
	}

	/**
	 * @testdox Currency data decodes HTML entities in the price separators.
	 */
	public function test_currency_data_decodes_separator_entities() {
		update_option( 'woocommerce_price_thousand_sep', '&nbsp;' );
		update_option( 'woocommerce_price_decimal_sep', '&#44;' );

		$method = new \ReflectionMethod( $this->registry, 'get_currency_data' );
		$method->setAccessible( true );
		$currency_data = $method->invoke( $this->registry );

		$this->assertSame( "\u{00A0}", $currency_data['thousandSeparator'] );
		$this->assertSame( ',', $currency_data['decimalSeparator'] );
	}

	/**
	 * @testdox Currency symbol position follows the filtered price format.
	 */
	public function test_currency_data_symbol_position_uses_filtered_price_format() {
		update_option( 'woocommerce_currency_pos', 'left' );
		add_filter(
			'woocommerce_price_format',
			function () {
				return '%2$s&nbsp;%1$s';
			}
		);

		$method = new \ReflectionMethod( $this->registry, 'get_currency_data' );
		$method->setAccessible( true );
		$currency_data = $method->invoke( $this->registry );

		$this->assertSame( 'right_space', $currency_data['symbolPosition'] );
	}

	public function test_add_data() {
		$this->registry->add( 'test', 'foo' );
		$this->assertEquals( [ 'test' => 'foo' ], $this->registry->get() );
	}

	/**
	 * @testdox Deprecated key check argument triggers deprecation notice for explicit values.
	 *
	 * @dataProvider deprecated_key_check_argument_values
	 *
	 * @param bool $check_key_exists Deprecated key check argument value.
	 */
	public function test_add_data_with_deprecated_key_check_argument_triggers_deprecation( $check_key_exists ) {
		$this->setExpectedDeprecated( 'Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry::add()' );

		$this->registry->add( 'test', 'foo', $check_key_exists );

		$this->assertEquals( [ 'test' => 'foo' ], $this->registry->get() );
	}

	/**
	 * Provides explicit deprecated key check argument values.
	 *
	 * @return array[]
	 */
	public function deprecated_key_check_argument_values() {
		return [
			'true'  => [ true ],
			'false' => [ false ],
		];
	}

	public function test_data_exists() {
		$this->registry->add( 'foo', 'lorem-ipsum' );
		$this->assertEquals( true, $this->registry->exists( 'foo' ) );
		$this->assertEquals( false, $this->registry->exists( 'bar' ) );
	}

	public function test_add_lazy_data() {
		$lazy = function () {
			return 'bar';
		};
		$this->registry->add( 'foo', $lazy );
		// should not be in data yet
		$this->assertEmpty( $this->registry->get() );
		$this->registry->execute_lazy_data();
		// should be in data now
		$this->assertEquals( [ 'foo' => 'bar' ], $this->registry->get() );
	}

	/**
	 * @testdox Callable objects and object methods are run before output, and the value they return is registered.
	 * @dataProvider provide_lazy_callables
	 *
	 * @param callable $callback The value passed to add().
	 * @param string   $expected The value the callback returns.
	 */
	public function test_add_runs_callable_objects_before_output( $callback, string $expected ): void {
		$this->registry->add( 'foo', $callback );
		$this->assertFalse( $this->registry->exists( 'foo' ), 'The callback should not run when it is added' );

		$this->registry->execute_lazy_data();

		$this->assertArrayHasKey( 'foo', $this->registry->get() );
		$this->assertSame( $expected, $this->registry->get()['foo'] );
	}

	/**
	 * Values that add() runs before output.
	 *
	 * @return array
	 */
	public function provide_lazy_callables(): array {
		return array(
			'closure'          => array( fn() => 'from closure', 'from closure' ),
			'object method'    => array( array( $this, 'lazy_value' ), 'from method' ),
			'invokable object' => array(
				new class() {
					/**
					 * Returns the lazy value.
					 *
					 * @return string
					 */
					public function __invoke() {
						return 'from invokable';
					}
				},
				'from invokable',
			),
		);
	}

	/**
	 * Lazy value used by provide_lazy_callables().
	 *
	 * @return string
	 */
	public function lazy_value(): string {
		return 'from method';
	}

	/**
	 * @testdox Strings and arrays other than object methods are registered as they are, even when they name a function or a static method.
	 * @dataProvider provide_callable_names
	 *
	 * @param string|array $value The value passed to add().
	 */
	public function test_add_registers_callable_names_as_values( $value ): void {
		$this->registry->add( 'foo', $value );
		$this->registry->execute_lazy_data();

		$this->assertArrayHasKey( 'foo', $this->registry->get() );
		$this->assertSame( $value, $this->registry->get()['foo'] );
	}

	/**
	 * Values that add() registers as they are, including ones that name a function or a static method.
	 *
	 * @return array
	 */
	public function provide_callable_names(): array {
		return array(
			'function name'         => array( 'time' ),
			'static method string'  => array( Package::class . '::get_version' ),
			'class and method list' => array( array( Package::class, 'get_version' ) ),
			'object without method' => array( array( $this, 'no_such_method' ) ),
			'list without index 0'  => array( array_filter( array( '', 'kept', 'also kept' ) ) ),
		);
	}

	public function test_invalid_key_on_adding_data() {
		$this->setExpectedException( 'PHPUnit_Framework_Error_Warning' );
		$this->registry->add( [ 'some_value' ], 'foo' );
	}

	/**
	 * @testdox Hydrating data does not trigger deprecation notice when key check argument is omitted.
	 */
	public function test_hydrate_data_from_api_request_without_key_check_argument_does_not_trigger_deprecation() {
		$this->registry->hydrate_data_from_api_request( 'test', '/wc/store/v1/test' );

		$this->assertEmpty( $this->registry->get() );
	}

	/**
	 * @testdox Hydrating data with deprecated key check argument triggers deprecation notice.
	 */
	public function test_hydrate_data_from_api_request_with_deprecated_key_check_argument_triggers_deprecation() {
		$this->setExpectedDeprecated( 'Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry::hydrate_data_from_api_request()' );

		$this->registry->hydrate_data_from_api_request( 'test', '/wc/store/v1/test', false );

		$this->assertEmpty( $this->registry->get() );
	}

	/**
	 * This tests the 'woocommerce_shared_settings' filter.
	 */
	public function test_woocommerce_filter_with_protected_data() {
		$this->registry->initialize_core_data();
		$original_data = $this->registry->get();
		add_filter( 'woocommerce_shared_settings', [ self::class, 'pdatcallback' ] );
		$data = $this->registry->get();
		$this->registry->initialize_core_data();
		$this->assertEquals( $original_data, $data );
	}

	public static function pdatcallback( $existing_data ) {
		$existing_data['locale']['siteLocale'] = 'cheeseburger';
		return $existing_data;
	}

	public static function ndcallback( $existing_data ) {
		$existing_data['cheeseburger'] = 'fries';
		return $existing_data;
	}

	public function test_woocommerce_filter_with_new_data() {
		$this->registry->initialize_core_data();
		$original_data = $this->registry->get();
		add_filter( 'woocommerce_shared_settings', [ self::class, 'ndcallback' ] );
		$this->registry->initialize_core_data();
		$data = $this->registry->get();
		$original_data['cheeseburger'] = 'fries';
		$this->assertEquals( $original_data, $data );
	}

	/**
	 * @testdox `experimentalCartSaveForLater` is registered as true when the `cart_save_for_later` feature is enabled.
	 */
	public function test_experimental_cart_save_for_later_setting_is_true_when_feature_enabled() {
		$features_controller = wc_get_container()->get( FeaturesController::class );
		$original_enabled    = $features_controller->feature_is_enabled( 'cart_save_for_later' );

		$features_controller->change_feature_enable( 'cart_save_for_later', true );
		try {
			$this->registry->initialize_core_data();
			$data = $this->registry->get();

			$this->assertArrayHasKey( 'experimentalCartSaveForLater', $data );
			$this->assertTrue( $data['experimentalCartSaveForLater'] );
		} finally {
			$features_controller->change_feature_enable( 'cart_save_for_later', $original_enabled );
		}
	}

	/**
	 * @testdox `experimentalCartSaveForLater` is registered as false when the `cart_save_for_later` feature is disabled.
	 */
	public function test_experimental_cart_save_for_later_setting_is_false_when_feature_disabled() {
		$features_controller = wc_get_container()->get( FeaturesController::class );
		$original_enabled    = $features_controller->feature_is_enabled( 'cart_save_for_later' );

		$features_controller->change_feature_enable( 'cart_save_for_later', false );
		try {
			$this->registry->initialize_core_data();
			$data = $this->registry->get();

			$this->assertArrayHasKey( 'experimentalCartSaveForLater', $data );
			$this->assertFalse( $data['experimentalCartSaveForLater'] );
		} finally {
			$features_controller->change_feature_enable( 'cart_save_for_later', $original_enabled );
		}
	}

	/**
	 * @testdox `preloadedApiRequestPaths` lists the paths passed to hydrate_api_request(), once each.
	 */
	public function test_preloaded_api_request_paths_lists_hydrated_paths() {
		$this->registry->hydrate_api_request( '/wc/store/v1/cart' );
		$this->registry->hydrate_api_request( '/wc/store/v1/test' );
		$this->registry->hydrate_api_request( '/wc/store/v1/cart' );

		$this->registry->initialize_core_data();

		$this->assertSame( array( '/wc/store/v1/cart', '/wc/store/v1/test' ), $this->registry->get()['preloadedApiRequestPaths'] );
	}

	/**
	 * @testdox `preloadedApiRequestPaths` is an empty list when nothing was preloaded.
	 */
	public function test_preloaded_api_request_paths_is_empty_without_hydration() {
		$this->registry->initialize_core_data();

		$this->assertSame( array(), $this->registry->get()['preloadedApiRequestPaths'] );
	}
}
