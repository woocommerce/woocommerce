<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability;

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;
use Automattic\WooCommerce\Internal\StoreApi\Predictability\PredictableValues;
use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;
use Automattic\WooCommerce\StoreApi\StoreApi;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\CustomProduct;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\RequestHarness;
use Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\TracedCarts;

/**
 * The answer: which line values of a Store API cart response a client could compute exactly after each kind of change.
 * Each answer is worked out at the end of a Store API cart request served in-process.
 */
class PredictableValuesTest extends \WC_Unit_Test_Case {

	const ALL_KINDS = array( 'add_new', 'add_existing', 'update', 'remove' );

	const ADD_KINDS = array( 'add_new', 'add_existing' );

	const LINE_KINDS = array( 'update', 'remove' );

	/**
	 * The store's products.
	 *
	 * @var TracedCarts
	 */
	private $store;

	/**
	 * The harness serving the requests.
	 *
	 * @var RequestHarness
	 */
	private $harness;

	/**
	 * Creates the store and a cart with a simple line, a variation line, a managed-stock line and a line of a product
	 * sold individually.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->store = new TracedCarts();
		$this->store->create_store();
		$this->harness = new RequestHarness();
		$this->harness->begin();
		$this->harness->new_client( 'cookie' );
		$this->harness->request( 'GET', '/cart' );
		$this->harness->request(
			'POST',
			'/cart/add-item',
			array(
				'id'       => $this->store->products['simple']->get_id(),
				'quantity' => 2,
			)
		);
		$this->harness->request(
			'POST',
			'/cart/add-item',
			array(
				'id'        => $this->store->products['variable']->get_id(),
				'quantity'  => 1,
				'variation' => $this->store->variations['small'],
			)
		);
		$this->harness->request(
			'POST',
			'/cart/add-item',
			array(
				'id'       => $this->store->products['managed']->get_id(),
				'quantity' => 2,
			)
		);
		$this->harness->request(
			'POST',
			'/cart/add-item',
			array(
				'id'       => $this->store->products['sold_individually']->get_id(),
				'quantity' => 1,
			)
		);
	}

	/**
	 * Restores what the harness changed. The parent teardown, which rolls the database back and restores the hooks,
	 * runs even when setting up failed before the harness began or the harness cannot restore its state.
	 */
	public function tearDown(): void {
		try {
			if ( $this->harness ) {
				$this->harness->end();
			}
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox With WordPress and WooCommerce alone, the answer lists exactly the values the client formulas compute, for every line and every WooCommerce product type.
	 */
	public function test_lists_the_formula_values_on_a_store_with_woocommerce_alone(): void {
		$answer = $this->answer();

		$this->assertCount( 4, $this->harness_cart()['items'], 'The cart holds the four lines.' );
		$this->assertSame( $this->formula_values( self::LINE_KINDS ), $this->normalize( $answer['properties'] ) );
		$this->assertSame( array(), $answer['lines'] );
		foreach ( array( 'simple', 'variable', 'variation', 'grouped', 'external' ) as $type ) {
			$this->assertSame( $this->formula_values( self::ADD_KINDS ), $this->normalize( $answer['productTypes'][ $type ] ), "Adds of $type products." );
		}
	}

	/**
	 * Third-party callbacks on hooks of the model, with the values and kinds each takes out.
	 *
	 * @return array
	 */
	public function provide_third_party_callbacks(): array {
		$all       = array( 'items', 'items.*.quantity', 'items_count', 'items.*.parent_item_key' );
		$quantity  = array( 'items.*.quantity', 'items_count' );
		$unchanged = function ( $value ) {
			return $value;
		};
		return array(
			'a count filter that returns its input'        => array( 'woocommerce_cart_contents_count', $unchanged, array( 'items_count' ), self::ALL_KINDS ),
			'an action that records adds'                  => array( 'woocommerce_add_to_cart', $unchanged, $all, array( 'add_new' ) ),
			'an action on quantity updates'                => array( 'woocommerce_after_cart_item_quantity_update', $unchanged, $all, array( 'add_existing', 'update' ) ),
			'an action on removals'                        => array( 'woocommerce_cart_item_removed', $unchanged, $all, array( 'remove' ) ),
			'a filter of the added quantity'               => array( 'woocommerce_add_to_cart_quantity', $unchanged, $quantity, self::ADD_KINDS ),
			'a validation of adds, as one-product-cart snippets use' => array( 'woocommerce_add_to_cart_validation', $unchanged, $all, self::ADD_KINDS ),
			'a Store API add validation'                   => array( 'woocommerce_store_api_validate_add_to_cart', $unchanged, $all, self::ADD_KINDS ),
			'the same validation on its misspelled deprecated name' => array( 'wooocommerce_store_api_validate_add_to_cart', $unchanged, $all, self::ADD_KINDS ),
			'the deprecated action WooCommerce fires when a quantity goes to 0' => array( 'woocommerce_before_cart_item_quantity_zero', $unchanged, $all, array( 'add_existing', 'update' ) ),
			'a callback on every hook, as debugging tools add' => array( 'all', $unchanged, $all, self::ALL_KINDS ),
			'a filter of whether a variation is visible'   => array( 'woocommerce_variation_is_visible', $unchanged, array( 'items', 'items_count' ), self::ALL_KINDS ),
			'an action before totals are calculated'       => array( 'woocommerce_before_calculate_totals', $unchanged, $all, self::ALL_KINDS ),
			'a filter of the parent line'                  => array( 'woocommerce_store_api_cart_item_parent_item_key', $unchanged, array( 'items.*.parent_item_key' ), self::ALL_KINDS ),
			'a price filter, as currency plugins add'      => array( 'woocommerce_product_get_price', $unchanged, array( 'items', 'items_count' ), self::ALL_KINDS ),
			'a filter on the deprecated stock name'        => array( 'woocommerce_get_stock_quantity', $unchanged, $quantity, self::ALL_KINDS ),
			'a filter of the manage-stock setting'         => array( 'option_woocommerce_manage_stock', $unchanged, $quantity, self::ALL_KINDS ),
			'a filter of every setting read'               => array( 'pre_option', $unchanged, array( 'items', 'items.*.quantity', 'items_count' ), self::ALL_KINDS ),
			'a response filter that acts on other routes'  => array( 'rest_post_dispatch', $unchanged, $all, self::ALL_KINDS ),
			'a filter of which source of the posted parameters a route reads first' => array( 'rest_request_parameter_order', $unchanged, $all, self::ALL_KINDS ),
			'floatval in place of intval on stock amounts' => array( 'woocommerce_stock_amount', 'floatval', $quantity, self::ALL_KINDS ),
			'a capability filter, as membership plugins add' => array( 'map_meta_cap', $unchanged, array(), self::ALL_KINDS ),
		);
	}

	/**
	 * @testdox A third-party callback takes out of the answer the values its hook lets it change, in the kinds where the hook takes part, whether or not it changes anything: $hook.
	 * @dataProvider provide_third_party_callbacks
	 *
	 * @param string   $hook     Hook.
	 * @param callable $callback Callback.
	 * @param string[] $values   Values it takes out.
	 * @param string[] $kinds    Kinds it takes them out of.
	 */
	public function test_a_third_party_callback_takes_out_the_values_of_its_hook( string $hook, $callback, array $values, array $kinds ): void {
		if ( isset( ( new Model() )->get()['deprecated'][ $hook ] ) ) {
			// In REST requests WooCommerce logs a deprecated hook instead of raising a notice; keep it out of the output.
			$error_log = ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restored below.
		}
		if ( 'woocommerce_stock_amount' === $hook ) {
			$this->harness->add_site_code(
				function () {
					remove_filter( 'woocommerce_stock_amount', 'intval' );
				}
			);
		}
		$this->harness->add_site_code(
			function () use ( $hook, $callback ) {
				add_filter( $hook, $callback );
			}
		);

		try {
			$answer = $this->answer();
		} finally {
			if ( isset( $error_log ) ) {
				ini_set( 'error_log', (string) $error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the log set above.
			}
		}
		if ( isset( $error_log, $this->caught_deprecated[ $hook ] ) ) {
			// WordPress reports a deprecated name only when the request that works out the answer runs it.
			$this->setExpectedDeprecated( $hook );
		}

		$this->assertSame( $this->formula_values( self::ALL_KINDS, $values, $kinds ), $this->simple_product_lists( $answer ) );
	}

	/**
	 * @testdox A deprecated name with no callback takes nothing out of the answer.
	 */
	public function test_a_deprecated_name_without_callbacks_takes_nothing_out(): void {
		$this->assertFalse( has_filter( 'woocommerce_get_stock_quantity' ) );

		$this->assertSame( $this->formula_values(), $this->simple_product_lists( $this->answer() ) );
	}

	/**
	 * @testdox A callback that a plugin registers only when REST requests start counts in that request, and not in the next request once it is gone.
	 */
	public function test_reads_the_callbacks_of_each_request(): void {
		$plugin = $this->harness->add_site_code(
			function () {
				add_action(
					'rest_api_init',
					function () {
						add_filter(
							'woocommerce_cart_contents_count',
							function ( $count ) {
								return $count;
							}
						);
					}
				);
			}
		);

		$with_plugin = $this->answer();
		$this->harness->remove_site_code( $plugin );
		$without_plugin = $this->answer();

		$this->assertSame( $this->formula_values( self::ALL_KINDS, array( 'items_count' ), self::ALL_KINDS ), $this->simple_product_lists( $with_plugin ) );
		$this->assertSame( $this->formula_values(), $this->simple_product_lists( $without_plugin ) );
	}

	/**
	 * @testdox A WordPress callback that is not on the reviewed list takes out what a third-party callback on its hook would.
	 */
	public function test_an_unreviewed_wordpress_callback_counts_as_third_party(): void {
		$this->harness->add_site_code(
			function () {
				add_filter( 'sanitize_title', 'sanitize_title_with_dashes', 20, 3 );
			}
		);

		$answer = $this->answer();

		$this->assertSame( $this->formula_values( self::ALL_KINDS, array( 'items', 'items.*.quantity', 'items_count' ), self::ALL_KINDS ), $this->simple_product_lists( $answer ) );
	}

	/**
	 * @testdox A reviewed callback's method on another object of the same class counts as third-party.
	 */
	public function test_a_reviewed_method_on_another_object_counts_as_third_party(): void {
		$this->harness->add_site_code(
			function () {
				$other_session = ( new \ReflectionClass( \WC_Cart_Session::class ) )->newInstanceWithoutConstructor();
				add_action( 'woocommerce_add_to_cart', array( $other_session, 'persistent_cart_update' ) );
			}
		);

		$answer = $this->answer();

		$this->assertSame( $this->formula_values( self::ALL_KINDS, array( 'items', 'items.*.quantity', 'items_count', 'items.*.parent_item_key' ), array( 'add_new' ) ), $this->simple_product_lists( $answer ) );
	}

	/**
	 * @testdox Callbacks in the extension registry, even one that changes the cart while it returns its data, and a site's own pluggable functions take nothing out, as none feeds a line value.
	 */
	public function test_extension_registry_and_pluggable_functions_take_nothing_out(): void {
		$changed = false;
		$extend  = StoreApi::container()->get( ExtendSchema::class );
		$extend->register_endpoint_data(
			array(
				'endpoint'        => CartItemSchema::IDENTIFIER,
				'namespace'       => 'traced-extension',
				'data_callback'   => function ( array $cart_item ) use ( &$changed ) {
					// Misuse, outside the guarantee: a data callback that changes the cart.
					$changed = WC()->cart->set_quantity( $cart_item['key'], 2, false ) || $changed;
					return array( 'note' => 'x' );
				},
				'schema_callback' => function () {
					return array();
				},
			)
		);
		$model   = new class() extends Model {
			/**
			 * The model, with WooCommerce's definition of wc_tax_enabled in another file, as on a site that defines its own.
			 *
			 * @return array
			 */
			public function get(): array {
				$model                                        = parent::get();
				$model['pluggable']['wc_tax_enabled']['file'] = 'woocommerce.php';
				return $model;
			}
		};
		$service = new PredictableValues();
		$service->init( $model );

		try {
			$answer = $this->answer( $service );
		} finally {
			// The registry outlives the test, and its callback would change the cart of every later cart response.
			( function () {
				unset( $this->extend_data[ CartItemSchema::IDENTIFIER ]['traced-extension'] );
			} )->call( $extend );
		}

		$this->assertTrue( $changed, 'The data callback changed the cart.' );
		$this->assertSame( $this->formula_values(), $this->simple_product_lists( $answer ) );
	}

	/**
	 * @testdox An add of a product type whose class is not WooCommerce's own lists nothing, while adds of WooCommerce's types keep their values.
	 */
	public function test_adds_of_other_product_classes_list_nothing(): void {
		CustomProduct::register();
		CustomProduct::create();

		$answer = $this->answer();

		$this->assertArrayNotHasKey( CustomProduct::TYPE, $answer['productTypes'] );
		$this->assertSame( $this->formula_values(), $this->simple_product_lists( $answer ) );
	}

	/**
	 * @testdox A line of a class that extends a WooCommerce class takes items and quantities out of every change except its own removal.
	 */
	public function test_a_line_of_another_class_lists_only_its_own_removal(): void {
		CustomProduct::register();
		$product = CustomProduct::create();
		$this->harness->request(
			'POST',
			'/cart/add-item',
			array(
				'id'       => $product->get_id(),
				'quantity' => 1,
			)
		);
		$key = $this->store->key_of( $this->harness_cart(), $product->get_id() );

		$answer = $this->answer();

		$stripped = array( 'items', 'items.*.quantity', 'items_count' );
		$this->assertSame( $this->formula_values( self::ALL_KINDS, $stripped, self::ALL_KINDS ), $this->simple_product_lists( $answer ) );
		$this->assertSame( array( $key ), array_keys( $answer['lines'] ) );
		$this->assertSame( $this->formula_values( self::LINE_KINDS, $stripped, array( 'update' ) ), $this->normalize( $answer['lines'][ $key ] ) );
	}

	/**
	 * Lines that a user who can edit products keeps in their cart although the product is not published.
	 *
	 * @return array
	 */
	public function provide_unpublished_lines(): array {
		return array(
			'a draft product'                         => array( 'unpublished', null ),
			'a variation of a draft variable product' => array( 'variable', 'small' ),
		);
	}

	/**
	 * @testdox A line whose product, or the product it belongs to, is not published takes items and items_count out of every change except its own removal: $role.
	 * @dataProvider provide_unpublished_lines
	 *
	 * @param string      $role      The store's product that is not published.
	 * @param string|null $variation The variation of it the line holds, if any.
	 */
	public function test_a_line_of_an_unpublished_product_lists_only_its_own_removal( string $role, ?string $variation ): void {
		$product = $this->store->products[ $role ];
		$product->set_status( ProductStatus::DRAFT );
		$product->save();
		$this->harness->new_client( 'cookie', self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->harness->request( 'GET', '/cart' );
		$this->harness->request(
			'POST',
			'/cart/add-item',
			array(
				'id'       => $this->store->products['simple']->get_id(),
				'quantity' => 1,
			)
		);
		$this->harness->request(
			'POST',
			'/cart/add-item',
			array(
				'id'       => $product->get_id(),
				'quantity' => 1,
			) + ( $variation ? array( 'variation' => $this->store->variations[ $variation ] ) : array() )
		);
		$cart = $this->harness_cart();
		$key  = current( array_diff( array_column( $cart['items'], 'key' ), array( $this->store->key_of( $cart, $this->store->products['simple']->get_id() ) ) ) );

		$answer = $this->answer();

		$this->assertCount( 2, $cart['items'], 'The cart keeps the line of the product that is not published.' );
		$stripped = array( 'items', 'items_count' );
		$this->assertSame( $this->formula_values( self::ALL_KINDS, $stripped, self::ALL_KINDS ), $this->simple_product_lists( $answer ) );
		$this->assertSame( array( $key ), array_keys( $answer['lines'] ) );
		$this->assertSame( $this->formula_values( self::LINE_KINDS, $stripped, array( 'update' ) ), $this->normalize( $answer['lines'][ $key ] ) );
	}

	/**
	 * @testdox The answer lists no value of the cart response other than the four line values.
	 */
	public function test_lists_only_the_line_values(): void {
		$answer = $this->answer();

		$values = array_keys( $answer['properties'] );
		foreach ( $answer['productTypes'] as $type_values ) {
			$values = array_merge( $values, array_keys( $type_values ) );
		}
		$this->assertSame( array(), array_diff( $values, array( 'items', 'items.*.quantity', 'items_count', 'items.*.parent_item_key' ) ) );
	}

	/**
	 * Serves a cart read and works out the answer at its end.
	 *
	 * @param PredictableValues|null $service The answer service; the container's by default.
	 * @return array
	 */
	private function answer( ?PredictableValues $service = null ): array {
		$service = $service ?? wc_get_container()->get( PredictableValues::class );
		$answer  = null;
		$this->harness->request(
			'GET',
			'/cart',
			null,
			array(
				'after' => function () use ( $service, &$answer ) {
					$answer = $service->get_for_cart( WC()->cart );
				},
			)
		);
		return $answer;
	}

	/**
	 * The lists a client reads for a simple product's line and for an add of a simple product, as value => kinds:
	 * "properties" for updates and removals, the simple type's entry in "productTypes" for adds. Neither may hold the
	 * other's kinds.
	 *
	 * @param array $answer The answer.
	 * @return array
	 */
	private function simple_product_lists( array $answer ): array {
		$lists = array();
		foreach ( array( $answer['properties'], $answer['productTypes']['simple'] ?? array() ) as $list ) {
			foreach ( $list as $value => $kinds ) {
				$lists[ $value ] = array_merge( $lists[ $value ] ?? array(), $kinds );
			}
		}
		$this->assertSame( array(), array_intersect( self::ADD_KINDS, array_merge( array(), ...array_values( $answer['properties'] ) ) ), 'No list for lines holds an add kind.' );
		$this->assertSame( array(), array_intersect( self::LINE_KINDS, array_merge( array(), ...array_values( $answer['productTypes']['simple'] ?? array() ) ) ), 'No list for adds holds an update or removal.' );
		return $this->normalize( $lists );
	}

	/**
	 * The cart of the last response.
	 *
	 * @return array
	 */
	private function harness_cart(): array {
		return $this->harness->request( 'GET', '/cart' )['body'];
	}

	/**
	 * The values the client formulas compute, as value => kinds, for some kinds, less some values in some kinds.
	 *
	 * @param string[] $kinds         Kinds.
	 * @param string[] $without       Values to take out.
	 * @param string[] $without_kinds Kinds to take them out of.
	 * @return array
	 */
	private function formula_values( array $kinds = self::ALL_KINDS, array $without = array(), array $without_kinds = array() ): array {
		$formulas = ( new Model() )->get()['formulas'];
		$by_value = array();
		foreach ( $kinds as $kind ) {
			foreach ( $formulas[ $kind ] as $value ) {
				if ( ! in_array( $kind, $without_kinds, true ) || ! in_array( $value, $without, true ) ) {
					$by_value[ $value ][] = $kind;
				}
			}
		}
		return $this->normalize( $by_value );
	}

	/**
	 * Sorts value => kinds so answers compare regardless of order.
	 *
	 * @param array $by_value Value => kinds.
	 * @return array
	 */
	private function normalize( array $by_value ): array {
		ksort( $by_value );
		foreach ( $by_value as $value => $kinds ) {
			sort( $kinds );
			$by_value[ $value ] = $kinds;
		}
		return $by_value;
	}
}
