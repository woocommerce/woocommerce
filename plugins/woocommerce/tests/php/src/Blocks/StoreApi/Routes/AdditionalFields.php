<?php
/**
 * Controller Tests.
 */

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use WC_Gateway_BACS;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

/**
 * AdditionalFields Controller Tests.
 *
 *
 * phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_print_r
 */
class AdditionalFields extends \WP_Test_REST_TestCase {
	use MockeryPHPUnitIntegration;
	use StoreApiRestTestCaseTrait;

	/**
	 * Product IDs shared by the class.
	 *
	 * @var int[]
	 */
	private static $product_ids = array();

	/**
	 * Fields to register.
	 *
	 * @var array
	 */
	protected $fields;

	/**
	 * Checkout fields controller.
	 * @var CheckoutFields
	 */
	protected $controller;

	/**
	 * Products to use in tests.
	 *
	 * @var array
	 */
	protected $products;

	/**
	 * Additional field values on the customer before the test, restored at teardown.
	 *
	 * @var array<string, mixed>
	 */
	private $previous_customer_field_values = array();

	/**
	 * Create immutable catalog rows shared by all test methods.
	 */
	public static function wpSetUpBeforeClass(): void {
		self::$product_ids = array_map(
			static fn( $product ) => $product->get_id(),
			self::create_class_fixture_products(
				array(
					array(
						'name'          => 'Test Product 1',
						'stock_status'  => ProductStockStatus::IN_STOCK,
						'regular_price' => 10,
						'weight'        => 10,
					),
					array(
						'name'          => 'Test Product 2',
						'stock_status'  => ProductStockStatus::IN_STOCK,
						'regular_price' => 10,
						'weight'        => 10,
					),
					array(
						'name'          => 'Virtual Test Product 3',
						'stock_status'  => ProductStockStatus::IN_STOCK,
						'regular_price' => 10,
						'weight'        => 10,
						'virtual'       => true,
					),
					array(
						'name'          => 'Downloadable Test Product 4',
						'stock_status'  => ProductStockStatus::IN_STOCK,
						'regular_price' => 10,
						'weight'        => 10,
						'downloadable'  => true,
					),
				)
			)
		);
	}

	/**
	 * Delete class products through WooCommerce data stores.
	 */
	public static function wpTearDownAfterClass(): void {
		self::delete_class_fixture_products( self::$product_ids );
	}

	/**
	 * Setup products and a cart, as well as register fields.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->previous_customer_field_values = $this->get_customer_additional_field_values();
		update_option( 'woocommerce_checkout_phone_field', 'optional' );
		add_filter( 'doing_it_wrong_trigger_error', '__return_false' );

		$this->initialize_store_api_server();

		$this->register_fields();
		$this->controller = Package::container()->get( CheckoutFields::class );

		$fixtures = new FixtureData();
		$fixtures->shipping_add_flat_rate();
		$fixtures->payments_enable_bacs();
		$this->products = array_map(
			'wc_get_product',
			self::$product_ids
		);
		$this->reset_session();
	}

	/**
	 * Tear down Rest API server and remove fields.
	 */
	public function tearDown(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		unset( WC()->countries->locale );
		WC()->cart->empty_cart();
		WC()->session->destroy_session();
		$this->unregister_fields();
		$this->restore_customer_additional_field_values();
		parent::tearDown();
	}

	/**
	 * Put the customer's additional field values back to what they were before the test.
	 *
	 * `WC()->customer` is built once for the whole process, so the values one test saves stay
	 * readable by the next one and decide what a conditional rule sees. Restoring them in memory
	 * is enough: the customer is read back from the session, which this teardown destroys.
	 */
	private function restore_customer_additional_field_values() {
		$customer = WC()->customer;

		if ( ! $customer ) {
			return;
		}

		foreach ( array_diff_key( $this->get_customer_additional_field_values(), $this->previous_customer_field_values ) as $key => $value ) {
			$customer->delete_meta_data( $key );
		}

		foreach ( $this->previous_customer_field_values as $key => $value ) {
			$customer->update_meta_data( $key, $value );
		}
	}

	/**
	 * Get the additional field values saved on the customer, keyed by meta key.
	 *
	 * @return array<string, mixed>
	 */
	private function get_customer_additional_field_values(): array {
		$customer = WC()->customer;
		$values   = array();

		if ( ! $customer ) {
			return $values;
		}

		$prefixes = array(
			CheckoutFields::BILLING_FIELDS_PREFIX,
			CheckoutFields::SHIPPING_FIELDS_PREFIX,
			CheckoutFields::OTHER_FIELDS_PREFIX,
		);

		foreach ( $customer->get_meta_data() as $meta ) {
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( (string) $meta->key, $prefix ) ) {
					$values[ $meta->key ] = $meta->value;
					break;
				}
			}
		}

		return $values;
	}

	/**
	 * Register fields for testing.
	 */
	private function register_fields() {
		$this->fields = array(
			array(
				'id'                => 'plugin-namespace/gov-id',
				'label'             => 'Government ID',
				'location'          => 'address',
				'type'              => 'text',
				'required'          => true,
				'attributes'        => array(
					'title'          => 'This is a gov id',
					'autocomplete'   => 'gov-id',
					'autocapitalize' => 'none',
					'maxLength'      => '30',
				),
				'sanitize_callback' => function ( $value ) {
					return trim( $value );
				},
				'validate_callback' => function ( $value ) {
					return strlen( $value ) > 3;
				},
			),
			array(
				'id'       => 'plugin-namespace/job-function',
				'label'    => 'What is your main role at your company?',
				'location' => 'contact',
				'required' => true,
				'type'     => 'select',
				'options'  => array(
					array(
						'label' => 'Director',
						'value' => 'director',
					),
					array(
						'label' => 'Engineering',
						'value' => 'engineering',
					),
					array(
						'label' => 'Customer Support',
						'value' => 'customer-support',
					),
					array(
						'label' => 'Other',
						'value' => 'other',
					),
				),
			),
			array(
				'id'       => 'plugin-namespace/leave-on-porch',
				'label'    => __( 'Please leave my package on the porch if I\'m not home', 'woocommerce' ),
				'location' => 'order',
				'type'     => 'checkbox',
			),
		);
		array_map( 'woocommerce_register_additional_checkout_field', $this->fields );
	}

	/**
	 * Unregister fields after testing.
	 */
	private function unregister_fields() {
		$fields = $this->controller->get_additional_fields();
		array_map( '__internal_woocommerce_blocks_deregister_checkout_field', array_keys( $fields ) );
	}

	/**
	 * delete the current user, and empties the cart.
	 */
	private function reset_session() {
		wp_set_current_user( 0 );
		$customer = get_user_by( 'email', 'testaccount@test.com' );

		if ( $customer ) {
			wp_delete_user( $customer->ID );
		}
		\wc_empty_cart();
		wc()->cart->add_to_cart( $this->products[0]->get_id(), 2 );
		wc()->cart->add_to_cart( $this->products[1]->get_id(), 1 );
	}

	/**
	 * Test if suite valid fields register without an error.
	 */
	public function test_fields_register_without_error() {
		// We first unregister existing fields.
		$this->unregister_fields();
		// add our callbacks.
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->never();
		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);
		// register fields.
		$this->register_fields();
	}

	/**
	 * Test that fields are registered in correct locations.
	 */
	public function test_fields_in_correct_locations() {
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'plugin-namespace/gov-id', $data['schema']['properties']['billing_address']['properties'] );
		$this->assertArrayHasKey( 'plugin-namespace/gov-id', $data['schema']['properties']['shipping_address']['properties'] );
		$this->assertArrayHasKey( 'plugin-namespace/job-function', $data['schema']['properties']['additional_fields']['properties'] );
		$this->assertArrayHasKey( 'plugin-namespace/leave-on-porch', $data['schema']['properties']['additional_fields']['properties'] );
	}

	/**
	 * Ensures registered fields show up in address schema.
	 */
	public function test_additional_fields_schema() {
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();
		$this->assertEquals(
			array(
				'description' => 'Government ID',
				'type'        => 'string',
				'context'     => array(
					'view',
					'edit',
				),
				'required'    => true,
			),
			$data['schema']['properties']['billing_address']['properties']['plugin-namespace/gov-id'],
			print_r( $data['schema']['properties']['billing_address']['properties'], true )
		);
	}

	/**
	 * Ensures select fields show an enum in the schema.
	 */
	public function test_select_enum_in_schema() {
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();
		$this->assertEquals(
			array(
				'description' => 'What is your main role at your company?',
				'type'        => 'string',
				'enum'        => array( 'director', 'engineering', 'customer-support', 'other' ),
				'context'     => array(
					'view',
					'edit',
				),
				'required'    => true,
			),
			$data['schema']['properties']['additional_fields']['properties']['plugin-namespace/job-function'],
			print_r( $data['schema']['properties']['additional_fields'], true )
		);
	}

	/**
	 * Ensures checkbox fields show up in the schema as optional booleans.
	 */
	public function test_checkbox_in_schema() {
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();
		$this->assertEquals(
			array(
				'description' => __( 'Please leave my package on the porch if I\'m not home', 'woocommerce' ),
				'type'        => 'boolean',
				'context'     => array(
					'view',
					'edit',
				),
				'required'    => false,
			),
			$data['schema']['properties']['additional_fields']['properties']['plugin-namespace/leave-on-porch'],
			print_r( $data['schema']['properties']['additional_fields'], true )
		);
	}

	/**
	 * Ensures optional fields show up in the schema as optional.
	 */
	public function test_optional_field_in_schema() {
		$id = 'plugin-namespace/optional-field';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Optional Field',
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			)
		);
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();
		$this->assertEquals(
			array(
				'description' => 'Optional Field',
				'type'        => 'string',
				'context'     => array(
					'view',
					'edit',
				),
				'required'    => false,
			),
			$data['schema']['properties']['additional_fields']['properties'][ $id ],
			print_r( $data['schema']['properties']['additional_fields'], true )
		);

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );
	}

	/**
	 * Ensure an error is triggered when a field is registered without an ID.
	 */
	public function test_missing_id_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				'A checkout field cannot be registered without an id.',
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);
		\woocommerce_register_additional_checkout_field(
			array(
				'label'    => 'Invalid ID',
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			)
		);
		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures the field didn't register.
		$this->assertEquals( \count( $this->controller->get_additional_fields() ), count( $this->fields ), \sprintf( 'An unexpected field is registered' ) );
	}

	/**
	 * Ensure an error is triggered when a field is registered with an invalid ID.
	 */
	public function test_invalid_id_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'invalid-id';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( \sprintf( 'Unable to register field with id: "%s". A checkout field id must consist of namespace/name.', $id ) ),

			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Invalid ID',
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			)
		);
		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures the field didn't register.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a field is registered without a label.
	 */
	public function test_missing_label_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/missing-label';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( \sprintf( 'Unable to register field with id: "%s". The field label is required.', $id ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			)
		);
		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures the field didn't register.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a field is registered without a location key.
	 */
	public function test_missing_location_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/missing-location';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( \sprintf( 'Unable to register field with id: "%s". The field location is required.', $id ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);
		\woocommerce_register_additional_checkout_field(
			array(
				'id'    => $id,
				'label' => 'Missing Location',
				'type'  => 'text',
			)
		);
		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures the field didn't register.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a field is registered with an invalid location key (contact, address, additional).
	 */
	public function test_invalid_location_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/invalid-location';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( \sprintf( 'Unable to register field with id: "%s". The field location is invalid.', $id ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Invalid Location',
				'location' => 'invalid',
				'type'     => 'text',
				'required' => false,
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures the field didn't register.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a field is registered with an existing id.
	 */
	public function test_already_registered_field() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/gov-id';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( \sprintf( 'Unable to register field with id: "%s". The field is already registered.', $id ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Government ID',
				'location' => 'address',
				'type'     => 'text',
				'required' => true,
			)
		);
	}

	/**
	 * Ensure an error is triggered when a field is registered with an invalid type (text, select, checkbox, date).
	 */
	public function test_invalid_type_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/invalid-type';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html(
					sprintf(
						'Unable to register field with id: "%s". Registering a field with type "%s" is not supported. The supported types are: %s.',
						$id,
						'invalid',
						implode( ', ', array( 'text', 'select', 'checkbox', 'date' ) )
					)
				),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Invalid Type',
				'location' => 'order',
				'type'     => 'invalid',
				'required' => false,
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures the field didn't register.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a field is registered with an invalid sanitize callback.
	 */
	public function test_invalid_sanitize_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/invalid-sanitize';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'Unable to register field with id: "%s". %s', $id, 'The sanitize_callback must be a valid callback.' ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'                => $id,
				'label'             => 'Invalid Sanitize',
				'location'          => 'order',
				'type'              => 'text',
				'sanitize_callback' => 'invalid_sanitize_callback',
				'required'          => false,
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures the field didn't register.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a field is registered with an invalid validate callback.
	 */
	public function test_invalid_validate_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/invalid-validate';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'Unable to register field with id: "%s". %s', $id, 'The validate_callback must be a valid callback.' ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'                => $id,
				'label'             => 'Invalid Validate',
				'location'          => 'order',
				'type'              => 'text',
				'validate_callback' => 'invalid_validate_callback',
				'required'          => false,
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures the field didn't register.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a field is registered with an invalid attributes prop.
	 */
	public function test_invalid_attribute_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/invalid-attribute';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'An invalid attributes value was supplied when registering field with id: "%s". %s', $id, 'Attributes must be a non-empty array.' ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'         => $id,
				'label'      => 'Invalid Attribute',
				'location'   => 'order',
				'attributes' => 'invalid',
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures it's registered without attributes.
		$this->assertEmpty( $this->controller->get_additional_fields()[ $id ]['attributes'] );

		// Fields should makes it to Store API.
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();
		$this->assertEquals(
			array(
				'description' => 'Invalid Attribute',
				'type'        => 'string',
				'context'     => array(
					'view',
					'edit',
				),
				'required'    => false,
			),
			$data['schema']['properties']['additional_fields']['properties'][ $id ],
			print_r( $data['schema']['properties']['additional_fields'], true )
		);

		// Unregister the field.
		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered anymore.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered if a field is registered with invalid attributes values.
	 */
	public function test_invalid_attributes_values_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/invalid-attribute-values';
		$invalid_attributes    = array( 'invalidAttribute' );
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'Invalid attribute found when registering field with id: "%s". Attributes: %s are not allowed.', $id, implode( ', ', $invalid_attributes ) ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'         => $id,
				'label'      => 'Invalid Attribute Values',
				'location'   => 'order',
				'attributes' => array(
					'title'            => 'title',
					'maxLength'        => '20',
					'autocomplete'     => 'gov-id',
					'autocapitalize'   => 'none',
					'invalidAttribute' => 'invalidAttribute',
				),
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures it's registered without invalid attributes.
		$this->assertArrayNotHasKey( 'invalidAttribute', $this->controller->get_additional_fields()[ $id ]['attributes'] );

		// Fields should still be registered regardless of the error.
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();
		$this->assertEquals(
			array(
				'description' => 'Invalid Attribute Values',
				'type'        => 'string',
				'context'     => array(
					'view',
					'edit',
				),
				'required'    => false,
			),
			$data['schema']['properties']['additional_fields']['properties'][ $id ],
			print_r( $data['schema']['properties']['additional_fields'], true )
		);

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered anymore.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a select is registered without options prop.
	 */
	public function test_missing_select_options_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/missing-options';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'Unable to register field with id: "%s". %s', $id, 'Fields of type "select" must have an array of "options".' ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Missing Options',
				'location' => 'order',
				'type'     => 'select',
				'required' => false,
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a select is registered with an invalid options array.
	 */
	public function test_invalid_select_options_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/invalid-options';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'Unable to register field with id: "%s". %s', $id, 'Fields of type "select" must have an array of "options" and each option must contain a "value" and "label" member.' ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Invalid Options',
				'location' => 'order',
				'type'     => 'select',
				'options'  => array( // numeric array instead of associative array.
					'invalidValue',
				),
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a select is registered with duplicate options.
	 */
	public function test_duplicate_select_options_in_registration() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/duplicate-options';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'Duplicate key found when registering field with id: "%s". The value in each option of "select" fields must be unique. Duplicate value "%s" found. The duplicate key will be removed.', $id, 'duplicate' ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Duplicate Options',
				'location' => 'order',
				'type'     => 'select',
				'options'  => array(
					array(
						'label' => 'Option 1',
						'value' => 'duplicate',
					),
					array(
						'label' => 'Option 2',
						'value' => 'duplicate',
					),
				),
				'required' => true,
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Fields should still be registered regardless of the error, but with no duplicate values.
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();

		$this->assertEquals(
			array( 'duplicate' ),
			$data['schema']['properties']['additional_fields']['properties'][ $id ]['enum'],
			print_r( $data['schema']['properties']['additional_fields'], true )
		);

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered anymore.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a checkbox is registered with invalid required property.
	 */
	public function test_invalid_required_prop_checkbox() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/checkbox-bad-required-value';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'Unable to register field with id: "%s". required: Rules must be defined as an array.', $id ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Checkbox Bad Required Value',
				'location' => 'order',
				'type'     => 'checkbox',
				'required' => 'string',
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Fields should not be registered.
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();

		$this->assertArrayNotHasKey(
			$id,
			$data['schema']['properties']['additional_fields']['properties']
		);

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure no error is triggered when a checkbox is registered with required property that is not boolean, but can be filtered to one.
	 */
	public function test_valid_required_prop_checkbox() {
		$id                    = 'plugin-namespace/checkbox-good-required-value';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->never();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Checkbox Bad Required Value',
				'location' => 'order',
				'type'     => 'checkbox',
				'required' => true,
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Fields should not be registered.
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();

		$this->assertEquals(
			true,
			$data['schema']['properties']['additional_fields']['properties'][ $id ]['required']
		);

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure a warning is triggered when a checkbox is registered with an error_message, but it is not required.
	 */
	public function test_error_message_non_required_checkbox() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/checkbox-non-required-error-message';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'Passing an error message to a non-required checkbox "%s" will have no effect. The error message has been removed from the field.', $id ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'            => $id,
				'label'         => 'Checkbox Non Required Error message',
				'location'      => 'order',
				'type'          => 'checkbox',
				'required'      => false,
				'error_message' => 'This field is required.',
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Fields should not be registered.
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();

		$this->assertArrayNotHasKey(
			'error_message',
			$data['schema']['properties']['additional_fields']['properties'][ $id ]
		);
		$this->assertEquals(
			false,
			$data['schema']['properties']['additional_fields']['properties'][ $id ]['required']
		);

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure a warning is triggered when a checkbox is registered with an invalid required prop.
	 */
	public function test_error_message_bad_required_value_checkbox() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/checkbox-non-required-error-message';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'Unable to register field with id: "%s". required: Rules must be defined as an array.', $id ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'            => $id,
				'label'         => 'Checkbox Non Required Error message',
				'location'      => 'order',
				'type'          => 'checkbox',
				'required'      => 'false',
				'error_message' => 'This field is required.',
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Fields should not be registered.
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();

		$this->assertArrayNotHasKey(
			$id,
			$data['schema']['properties']['additional_fields']['properties']
		);

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure a warning is triggered when a checkbox is registered with a non-string error_message.
	 */
	public function test_non_string_error_message_checkbox() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/checkbox-non-string-error-message';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'The error_message property for field with id: "%s" must be a string, you passed boolean. A default message will be shown.', $id ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'            => $id,
				'label'         => 'Checkbox Non Required Error message',
				'location'      => 'order',
				'type'          => 'checkbox',
				'required'      => true,
				'error_message' => false,
			)
		);

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		// Fields should not be registered.
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();

		$this->assertArrayNotHasKey(
			'error_message',
			$data['schema']['properties']['additional_fields']['properties'][ $id ]
		);
		$this->assertEquals(
			true,
			$data['schema']['properties']['additional_fields']['properties'][ $id ]['required']
		);

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensure an error is triggered when a field is registered with hidden set to true.
	 */
	public function test_register_hidden_field_error() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$id                    = 'plugin-namespace/hidden-field';
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs(
			array(
				'woocommerce_register_additional_checkout_field',
				\esc_html( sprintf( 'Registering a field with hidden set to true is not supported. The field "%s" will be registered as visible.', $id ) ),
			)
		)->once();

		add_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			),
			10,
			2
		);

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Hidden Field',
				'location' => 'address',
				'type'     => 'text',
				'hidden'   => true,
			)
		);

		// Fields should still be registered regardless of the error, but not hidden.
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/checkout' );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();

		$this->assertArrayHasKey( $id, $data['schema']['properties']['billing_address']['properties'] );

		\remove_action(
			'doing_it_wrong_run',
			array(
				$doing_it_wrong_mocker,
				'doing_it_wrong_run',
			)
		);

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * @testdox Date fields reject invalid dates before persistence and accept clean optional values.
	 *
	 * @testWith ["cart/update-customer", "billing", "2026-02-31", 400]
	 *           ["cart/update-customer", "shipping", "2026-02-29", 400]
	 *           ["cart/update-customer", "billing", "not-a-date", 400]
	 *           ["cart/update-customer", "billing", "0", 400]
	 *           ["cart/update-customer", "billing", "2024-02-29", 200]
	 *           ["cart/update-customer", "shipping", " 2026-08-26 ", 200]
	 *           ["cart/update-customer", "billing", "", 200]
	 *           ["cart/update-customer", "billing", null, 200]
	 *           ["checkout", "billing", "2026-02-31", 400]
	 *           ["checkout", "shipping", "2026-02-29", 400]
	 *           ["checkout", "billing", " 2026-08-26 ", 200]
	 *           ["checkout", "shipping", "", 200]
	 *           ["checkout", "contact", "2026-02-31", 400]
	 *           ["checkout", "order", "2026-02-29", 400]
	 *           ["checkout", "contact", " 2026-08-26 ", 200]
	 *           ["checkout", "order", " 2026-08-26 ", 200]
	 *
	 * @param string      $route           Store API route.
	 * @param string      $location        Field location or address group.
	 * @param string|null $value           Submitted date, or null to omit the field.
	 * @param int         $expected_status Expected response status.
	 */
	public function test_date_field_validation_before_persistence( string $route, string $location, ?string $value, int $expected_status ): void {
		$this->unregister_fields();
		$id         = 'test/delivery-date';
		$is_address = in_array( $location, array( 'billing', 'shipping' ), true );
		$group      = $is_address ? $location : 'other';
		$param      = $is_address ? $location . '_address' : 'additional_fields';

		$callback_calls = 0;

		woocommerce_register_additional_checkout_field(
			array(
				'id'                => $id,
				'label'             => 'Delivery date',
				'location'          => $is_address ? 'address' : $location,
				'type'              => 'date',
				'validate_callback' => static function () use ( &$callback_calls ) {
					++$callback_calls;
					return true;
				},
			)
		);
		$this->controller->persist_field_for_customer( $id, '2026-08-01', WC()->customer, $group );

		$address = array(
			'first_name' => 'Jane',
			'last_name'  => 'Doe',
			'address_1'  => '123 Main Street',
			'city'       => 'New York',
			'state'      => 'NY',
			'postcode'   => '10001',
			'country'    => 'US',
		);
		$params  = array(
			'billing_address'   => array_merge( $address, array( 'email' => 'jane@example.com' ) ),
			'shipping_address'  => $address,
			'payment_method'    => WC_Gateway_BACS::ID,
			'additional_fields' => array(),
		);
		if ( null !== $value ) {
			$params[ $param ][ $id ] = $value;
		}
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/' . $route );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params( $params );

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( $expected_status, $response->get_status(), wp_json_encode( $data ) );
		if ( 'cart/update-customer' === $route ) {
			$this->assertSame( 0, $callback_calls, 'Address type validation must not add calls to extension callbacks.' );
		}
		if ( 400 === $expected_status ) {
			$this->assertSame( 'rest_invalid_param', $data['code'] );
			$this->assertStringContainsString( 'Delivery date', wp_json_encode( $data['data']['details'] ) );
			$this->assertSame( '2026-08-01', $this->controller->get_field_from_object( $id, WC()->customer, $group ) );
			return;
		}

		$object   = 'checkout' === $route ? wc_get_order( $data['order_id'] ) : WC()->customer;
		$expected = null === $value ? '2026-08-01' : trim( $value );
		$this->assertSame( $expected, $this->controller->get_field_from_object( $id, $object, $group ) );
	}

	/**
	 * Ensures that placing an order with the correct values actually work.
	 */
	public function test_placing_order_with_valid_fields() {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'my-gov-id',

				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function'   => 'engineering',
					'plugin-namespace/leave-on-porch' => true,
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );
	}

	/**
	 * Ensures that placing an order with an invalid text value fails
	 */
	public function test_placing_order_with_invalid_text() {
		$id      = 'plugin-namespace/gov-id';
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name' => 'test',
					'last_name'  => 'test',
					'company'    => '',
					'address_1'  => 'test',
					'address_2'  => '',
					'city'       => 'test',
					'state'      => '',
					'postcode'   => 'cb241ab',
					'country'    => 'GB',
					'phone'      => '',
					'email'      => 'testaccount@test.com',
					$id          => array( 'array-instead-of-text' ),

				),
				'shipping_address'  => (object) array(
					'first_name' => 'test',
					'last_name'  => 'test',
					'company'    => '',
					'address_1'  => 'test',
					'address_2'  => '',
					'city'       => 'test',
					'state'      => '',
					'postcode'   => 'cb241ab',
					'country'    => 'GB',
					'phone'      => '',
					$id          => array( 'array-instead-of-text' ),

				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function'   => 'engineering',
					'plugin-namespace/leave-on-porch' => true,
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 400, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( \sprintf( 'Invalid %s provided.', $id ), $data['data']['params']['billing_address'], print_r( $data, true ) );
	}

	/**
	 * Ensures that a string is sanitized correctly via the provided sanitize callback.
	 */
	public function test_placing_order_sanitize_text() {
		$id = 'plugin-namespace/sanitize-text';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'                => $id,
				'label'             => 'Sanitize Text',
				'location'          => 'order',
				'type'              => 'text',
				'sanitize_callback' => function ( $value ) {
					return 'sanitized-' . $value;
				},
			)
		);
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
					$id                             => 'value',
				),
			)
		);

		$response          = rest_get_server()->dispatch( $request );
		$data              = $response->get_data();
		$additional_fields = (array) $data['additional_fields'];

		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( 'sanitized-value', $additional_fields[ $id ], print_r( $data, true ) );

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensures backslashes survive field validation. The request body is JSON-decoded and never
	 * magic-quoted, so Checkout::validate_callback() must not wp_unslash() the value before validating.
	 */
	public function test_placing_order_preserves_backslashes_in_validation() {
		$id = 'plugin-namespace/backslash-validate';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'                => $id,
				'label'             => 'Backslash Validate',
				'location'          => 'order',
				'type'              => 'text',
				'validate_callback' => function ( $value ) {
					// Passes only if the real backslash survived; wp_unslash() would have stripped it.
					return false !== strpos( $value, '\\' );
				},
			)
		);
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '5555551234',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '5555551234',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
					$id                             => 'C:\\Users',
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );
	}

	/**
	 * Ensures that the provided validate callback works and prevents an order.
	 */
	public function test_placing_order_validate_text() {
		$id = 'plugin-namespace/validate-text';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'                => $id,
				'label'             => 'Validate Text',
				'location'          => 'order',
				'type'              => 'text',
				'validate_callback' => function ( $value ) {
					if ( 'invalid' === $value ) {
						return new \WP_Error( 'invalid_value', 'Invalid value provided.' );
					}
					return true;
				},
			)
		);
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
					$id                             => 'invalid',
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 400, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( 'Invalid value provided.', $data['data']['params']['additional_fields'], print_r( $data, true ) );

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensures sanitize filters are being called.
	 */
	public function test_sanitize_filter() {
		$id = 'plugin-namespace/filter-sanitize';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Filter Sanitize',
				'location' => 'order',
				'type'     => 'text',
			)
		);

		add_filter(
			'woocommerce_sanitize_additional_field',
			function ( $value, $key ) use ( $id ) {
				if ( $key === $id ) {
					return 'sanitized-' . $value;
				}
				return $value;
			},
			10,
			2
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
					$id                             => 'value',
				),
			)
		);

		$response          = rest_get_server()->dispatch( $request );
		$data              = $response->get_data();
		$additional_fields = (array) $data['additional_fields'];

		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( 'sanitized-value', $additional_fields[ $id ], print_r( $data, true ) );

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensures validate filters are being called.
	 */
	public function test_validate_filter() {
		$id = 'plugin-namespace/filter-validate';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'Filter Validate',
				'location' => 'contact',
				'type'     => 'text',
				'required' => true,
			)
		);

		add_action(
			'woocommerce_validate_additional_field',
			function ( \WP_Error $errors, $key, $value ) use ( $id ) {
				if ( $key === $id && 'invalid' === $value ) {
					$errors->add( 'my_invalid_value', 'Invalid value provided.' );
				}
			},
			10,
			3
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'my-gov-id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
					$id                             => 'invalid',
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 400, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( 'Invalid value provided.', $data['data']['params']['additional_fields'], print_r( $data, true ) );

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensures an error is returned when required fields in Address are missing.
	 */
	public function test_place_order_required_address_field() {
		$id    = 'plugin-namespace/my-required-field';
		$label = 'My Required Field';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => $label,
				'location' => 'address',
				'type'     => 'text',
				'required' => true,
			)
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'                         => 'test',
					'last_name'                          => 'test',
					'company'                            => '',
					'address_1'                          => 'test',
					'address_2'                          => '',
					'city'                               => 'test',
					'state'                              => '',
					'postcode'                           => 'cb241ab',
					'country'                            => 'GB',
					'phone'                              => '',
					'email'                              => 'testaccount@test.com',
					'plugin-namespace/gov-id'            => 'gov id',
					'plugin-namespace/my-required-field' => 'req. field',
				),
				'shipping_address'  => (object) array(
					'first_name'                         => 'test',
					'last_name'                          => 'test',
					'company'                            => '',
					'address_1'                          => 'test',
					'address_2'                          => '',
					'city'                               => 'test',
					'state'                              => '',
					'postcode'                           => 'cb241ab',
					'country'                            => 'GB',
					'phone'                              => '',
					'plugin-namespace/gov-id'            => 'gov id',
					'plugin-namespace/my-required-field' => 'req. field',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );

		WC()->cart->add_to_cart( $this->products[0]->get_id(), 2 );
		WC()->cart->add_to_cart( $this->products[1]->get_id(), 1 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'                         => 'test',
					'last_name'                          => 'test',
					'company'                            => '',
					'address_1'                          => 'test',
					'address_2'                          => '',
					'city'                               => 'test',
					'state'                              => '',
					'postcode'                           => 'cb241ab',
					'country'                            => 'GB',
					'phone'                              => '',
					'email'                              => 'testaccount@test.com',
					'plugin-namespace/gov-id'            => 'gov id',
					'plugin-namespace/my-required-field' => 'gov id',
				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'gov id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 400, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( \sprintf( 'There was a problem with the provided shipping address: %s is required', $label ), $data['data']['details']['shipping_address']['message'], print_r( $data, true ) );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'                         => 'test',
					'last_name'                          => 'test',
					'company'                            => '',
					'address_1'                          => 'test',
					'address_2'                          => '',
					'city'                               => 'test',
					'state'                              => '',
					'postcode'                           => 'cb241ab',
					'country'                            => 'GB',
					'phone'                              => '',
					'email'                              => 'testaccount@test.com',
					'plugin-namespace/gov-id'            => 'gov id',
					'plugin-namespace/my-required-field' => 'gov id',
				),
				'shipping_address'  => (object) array(
					'first_name'                         => 'test',
					'last_name'                          => 'test',
					'company'                            => '',
					'address_1'                          => 'test',
					'address_2'                          => '',
					'city'                               => 'test',
					'state'                              => '',
					'postcode'                           => 'cb241ab',
					'country'                            => 'GB',
					'phone'                              => '',
					'plugin-namespace/gov-id'            => 'gov id',
					'plugin-namespace/my-required-field' => 'gov id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => '',
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 400, $response->get_status(), print_r( $data, true ) );

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensures an order for a virtual product can be placed without a shipping address, but an order for a downloadable
	 * non-virtual cannot.
	 */
	public function test_place_virtual_downloadable_product_order() {
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->products[2]->get_id(), 2 );
		$id    = 'plugin-namespace/my-required-field';
		$label = 'My Required Field';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => $label,
				'location' => 'address',
				'type'     => 'text',
				'required' => true,
			)
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'                         => 'test',
					'last_name'                          => 'test',
					'company'                            => '',
					'address_1'                          => 'test',
					'address_2'                          => '',
					'city'                               => 'test',
					'state'                              => '',
					'postcode'                           => 'cb241ab',
					'country'                            => 'GB',
					'phone'                              => '',
					'email'                              => 'testaccount@test.com',
					'plugin-namespace/gov-id'            => 'gov id',
					'plugin-namespace/my-required-field' => 'req. field',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );

		// Test with downloadable, but not virtual product.
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->products[3]->get_id(), 2 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'                         => 'test',
					'last_name'                          => 'test',
					'company'                            => '',
					'address_1'                          => 'test',
					'address_2'                          => '',
					'city'                               => 'test',
					'state'                              => '',
					'postcode'                           => 'cb241ab',
					'country'                            => 'GB',
					'phone'                              => '',
					'email'                              => 'testaccount@test.com',
					'plugin-namespace/gov-id'            => 'gov id',
					'plugin-namespace/my-required-field' => 'req. field',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		// The product is downloadable, but not virtual, so should still require a shipping address.
		$this->assertEquals( 400, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( 'There was a problem with the provided shipping address: Government ID is required', $data['data']['details']['shipping_address']['message'], print_r( $data, true ) );
	}

	/**
	 * Ensures an error is returned when required fields in Contact are missing.
	 */
	public function test_place_order_required_contact_field() {
		$id = 'plugin-namespace/my-required-contact-field';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'My Required Field',
				'location' => 'contact',
				'type'     => 'text',
				'required' => true,
			)
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'gov id',
				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'gov id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 400, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( \sprintf( '%s is not of type string.', $id ), $data['data']['params']['additional_fields'], print_r( $data, true ) );

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );

		// Ensures the field isn't registered.
		$this->assertFalse( $this->controller->is_field( $id ), \sprintf( '%s is still registered', $id ) );
	}

	/**
	 * Ensures that placing an order with an invalid select value fails
	 */
	public function test_placing_order_with_invalid_select() {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'my-gov-id',

				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'my-gov-id',

				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'invalid-prop',
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'plugin-namespace/job-function is not one of director, engineering, customer-support, and other.', $data['data']['params']['additional_fields'], print_r( $data, true ) );
	}

	/**
	 * Ensures that saved values are returned in the cart response.
	 */
	public function test_previous_values_are_loaded_in_cart() {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'billing-saved-gov-id',
				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'shipping-saved-gov-id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function'   => 'engineering',
					'plugin-namespace/leave-on-porch' => true,
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );

		wc()->cart->add_to_cart( $this->products[0]->get_id(), 2 );
		wc()->cart->add_to_cart( $this->products[1]->get_id(), 1 );

		$request  = new \WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( 'billing-saved-gov-id', ( (array) $data['billing_address'] )['plugin-namespace/gov-id'], print_r( $data, true ) );
		$this->assertEquals( 'shipping-saved-gov-id', ( (array) $data['shipping_address'] )['plugin-namespace/gov-id'], print_r( $data, true ) );
	}

	/**
	 * Ensures that saved values are returned in the checkout response.
	 */
	public function test_previous_values_are_loaded_in_checkout() {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'billing-saved-gov-id',
				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'shipping-saved-gov-id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function'   => 'engineering',
					'plugin-namespace/leave-on-porch' => true,
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );

		wc()->cart->add_to_cart( $this->products[0]->get_id(), 2 );
		wc()->cart->add_to_cart( $this->products[1]->get_id(), 1 );

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );

		$response          = rest_get_server()->dispatch( $request );
		$data              = $response->get_data();
		$additional_fields = (array) $data['additional_fields'];

		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( 'billing-saved-gov-id', ( (array) $data['billing_address'] )['plugin-namespace/gov-id'], print_r( $data, true ) );
		$this->assertEquals( 'shipping-saved-gov-id', ( (array) $data['shipping_address'] )['plugin-namespace/gov-id'], print_r( $data, true ) );
		$this->assertEquals( 'engineering', $additional_fields['plugin-namespace/job-function'], print_r( $data, true ) );
		$this->assertArrayNotHasKey( 'plugin-namespace/leave-on-porch', $additional_fields, print_r( $data, true ) );
	}

	/**
	 * Ensures we can provide a default value if a field is not set.
	 */
	public function test_reading_values_externally() {
		$id = 'plugin-namespace/my-external-field';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'My Required Field',
				'location' => 'order',
				'type'     => 'text',
				'required' => true,
			)
		);

		add_filter(
			"woocommerce_get_default_value_for_{$id}",
			function () {
				return 'external-value';
			},
			10,
			2
		);

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( 'external-value', ( (array) $data['additional_fields'] )[ $id ], print_r( $data, true ) );

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );
	}

	/**
	 * Ensures that we cannot overwrite existing fields.
	 */
	public function test_not_overwriting_values() {
		$id = 'plugin-namespace/my-external-field';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'My Required Field',
				'location' => 'order',
				'type'     => 'text',
				'required' => true,
			)
		);

		add_filter(
			"woocommerce_get_default_value_for_{$id}",
			function () {
				return 'external-value';
			},
			10,
			2
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'email'                   => 'testaccount@test.com',
					'plugin-namespace/gov-id' => 'gov id',
				),
				'shipping_address'  => (object) array(
					'first_name'              => 'test',
					'last_name'               => 'test',
					'company'                 => '',
					'address_1'               => 'test',
					'address_2'               => '',
					'city'                    => 'test',
					'state'                   => '',
					'postcode'                => 'cb241ab',
					'country'                 => 'GB',
					'phone'                   => '',
					'plugin-namespace/gov-id' => 'gov id',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					'plugin-namespace/job-function' => 'engineering',
					$id                             => 'value',
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );
		$this->assertEquals( 'value', ( (array) $data['additional_fields'] )[ $id ], print_r( $data, true ) );

		\__internal_woocommerce_blocks_deregister_checkout_field( $id );
	}



	/**
	 * Ensures that we can react to saving a field.
	 */
	public function test_reacting_to_value_save() {
		$this->unregister_fields();
		$id = 'plugin-namespace/my-external-field';
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'My Required Field',
				'location' => 'order',
				'type'     => 'text',
				'required' => true,
			)
		);

		$set_value_mocker = \Mockery::mock( 'ActionCallback' );
		$set_value_mocker->shouldReceive( 'woocommerce_set_additional_field_value' )->withArgs(
			array(
				$id,
				'my-value',
				'other',
				\Mockery::type( 'WC_Order' ),
			)
		)->atLeast( 1 );

		add_action(
			'woocommerce_set_additional_field_value',
			array(
				$set_value_mocker,
				'woocommerce_set_additional_field_value',
			),
			10,
			4
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'   => (object) array(
					'first_name' => 'test',
					'last_name'  => 'test',
					'company'    => '',
					'address_1'  => 'test',
					'address_2'  => '',
					'city'       => 'test',
					'state'      => '',
					'postcode'   => 'cb241ab',
					'country'    => 'GB',
					'phone'      => '',
					'email'      => 'testaccount@test.com',
				),
				'shipping_address'  => (object) array(
					'first_name' => 'test',
					'last_name'  => 'test',
					'company'    => '',
					'address_1'  => 'test',
					'address_2'  => '',
					'city'       => 'test',
					'state'      => '',
					'postcode'   => 'cb241ab',
					'country'    => 'GB',
					'phone'      => '',
				),
				'payment_method'    => WC_Gateway_BACS::ID,
				'additional_fields' => array(
					$id => 'my-value',
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );
	}

	/**
	 * Mocks the doing_it_wrong function.
	 *
	 * @param string $error_id The ID of the field.
	 * @param string $message The message to mock.
	 * @return object The mocker.
	 */
	private function add_doing_it_wrong_error_mocker( $error_id, $message ) {
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->withArgs( array( $error_id, esc_html( $message ) ) )->once();
		add_action( 'doing_it_wrong_run', array( $doing_it_wrong_mocker, 'doing_it_wrong_run' ), 10, 2 );
		return $doing_it_wrong_mocker;
	}

	/**
	 * Test for errors when providing the wrong rules schema.
	 */
	public function test_invalid_rules_schema() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$doing_it_wrong_mocker = $this->add_doing_it_wrong_error_mocker( 'woocommerce_register_additional_checkout_field', 'Unable to register field with id: "namespace/test-id". validation: Rules must be defined as an array.' );
		\woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'namespace/test-id',
				'label'      => 'Test Field',
				'location'   => 'address',
				'required'   => true,
				'validation' => 'invalid-rules',
			)
		);
		remove_action( 'doing_it_wrong_run', array( $doing_it_wrong_mocker, 'doing_it_wrong_run' ), 10, 2 );

		// Ensures the field didn't register.
		$this->assertEquals( \count( $this->controller->get_additional_fields() ), count( $this->fields ), \sprintf( 'An unexpected field is registered' ) );
	}

	/**
	 * @testdox Invalid validation schemas report the keyword and its allowed values.
	 */
	public function test_invalid_validation_rules_schema() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$doing_it_wrong_mocker = $this->add_doing_it_wrong_error_mocker( 'woocommerce_register_additional_checkout_field', 'Unable to register field with id: "namespace/test-id". validation: At "/type": The value must be one of: "array", "boolean", "integer", "null", "number", "object", "string"; The data (string) must match the type: array.' );
		\woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'namespace/test-id',
				'label'      => 'Test Field',
				'location'   => 'address',
				'required'   => true,
				'validation' => array(
					'type'    => 'invalid-type',
					'pattern' => '^[A-Z]{2}[0-9A-Z]{2,12}$',
				),
			)
		);
		remove_action( 'doing_it_wrong_run', array( $doing_it_wrong_mocker, 'doing_it_wrong_run' ), 10, 2 );

		$doing_it_wrong_mocker = $this->add_doing_it_wrong_error_mocker( 'woocommerce_register_additional_checkout_field', 'Unable to register field with id: "namespace/test-id". validation: Rules must be defined as an array.' );
		\woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'namespace/test-id',
				'label'      => 'Test Field',
				'location'   => 'address',
				'required'   => true,
				'validation' => 'invalid-value',
			)
		);
		remove_action( 'doing_it_wrong_run', array( $doing_it_wrong_mocker, 'doing_it_wrong_run' ), 10, 2 );

		// Ensures the field didn't register.
		$this->assertEquals( \count( $this->controller->get_additional_fields() ), count( $this->fields ), \sprintf( 'An unexpected field is registered' ) );
	}

	/**
	 * Test registration is successful with valid validation rules schema.
	 */
	public function test_valid_validation_rules_schema() {
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->never();
		add_action( 'doing_it_wrong_run', array( $doing_it_wrong_mocker, 'doing_it_wrong_run' ), 10, 2 );
		\woocommerce_register_additional_checkout_field(
			array(
				'id'         => 'namespace/test-id',
				'label'      => 'Test Field',
				'location'   => 'address',
				'required'   => true,
				'validation' => array(
					'type'    => 'string',
					'pattern' => '^[A-Z]{2}[0-9A-Z]{2,12}$',
				),
			)
		);
		remove_action( 'doing_it_wrong_run', array( $doing_it_wrong_mocker, 'doing_it_wrong_run' ), 10, 2 );
		$this->assertNotEquals( \count( $this->controller->get_additional_fields() ), count( $this->fields ) );
	}

	/**
	 * Test for errors when providing the wrong required rules schema.
	 */
	public function test_invalid_required_rules_schema() {
		$this->setExpectedIncorrectUsage( 'woocommerce_register_additional_checkout_field' );
		$doing_it_wrong_mocker = $this->add_doing_it_wrong_error_mocker( 'woocommerce_register_additional_checkout_field', 'Unable to register field with id: "namespace/test-id". required: Rules must be defined as an array.' );
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'namespace/test-id',
				'label'    => 'Test Field',
				'location' => 'address',
				'required' => 'invalid-value',
			)
		);
		remove_action( 'doing_it_wrong_run', array( $doing_it_wrong_mocker, 'doing_it_wrong_run' ), 10, 2 );

		// Ensures the field didn't register.
		$this->assertEquals( \count( $this->controller->get_additional_fields() ), count( $this->fields ), \sprintf( 'An unexpected field is registered' ) );
	}

	/**
	 * Test for errors when providing the wrong required rules schema.
	 */
	public function test_valid_required_rules_schema() {
		$doing_it_wrong_mocker = \Mockery::mock( 'ActionCallback' );
		$doing_it_wrong_mocker->shouldReceive( 'doing_it_wrong_run' )->never();
		add_action( 'doing_it_wrong_run', array( $doing_it_wrong_mocker, 'doing_it_wrong_run' ), 10, 2 );
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'namespace/test-id',
				'label'    => 'Test Field',
				'location' => 'address',
				'required' => true,
				'required' => array(
					'customer' => array(
						'properties' => array(
							'billing_address' => array(
								'properties' => array(
									'country' => array(
										'type' => 'string',
										'enum' => array( 'GB' ),
									),
								),
							),
						),
					),
				),
			)
		);
		remove_action( 'doing_it_wrong_run', array( $doing_it_wrong_mocker, 'doing_it_wrong_run' ), 10, 2 );
		$this->assertNotEquals( \count( $this->controller->get_additional_fields() ), count( $this->fields ) );
	}

	/**
	 * Test registration and validation of a field with conditional hidden rules.
	 */
	public function test_conditional_hidden_rules() {
		// We first unregister existing fields.
		$this->unregister_fields();

		$id = 'plugin-namespace/conditional-hidden-field';

		// Register field with conditional hidden rule based on country.
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => $id,
				'label'    => 'VAT Number',
				'location' => 'address',
				'type'     => 'text',
				'required' => true,
				'hidden'   => array(
					'customer' => array(
						'properties' => array(
							'billing_address' => array(
								'properties' => array(
									'country' => array(
										'type' => 'string',
										'enum' => array( 'US' ), // Hidden for US.
									),
								),
							),
						),
					),
				),
			)
		);

		// Test 1: Field should be required and visible for GB address.
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'  => (object) array(
					'first_name' => 'test',
					'last_name'  => 'test',
					'address_1'  => 'test',
					'city'       => 'test',
					'postcode'   => 'cb241ab',
					'country'    => 'GB',
					'email'      => 'testaccount@test.com',
					// VAT number missing - should fail validation.
				),
				'shipping_address' => (object) array(
					'first_name' => 'test',
					'last_name'  => 'test',
					'address_1'  => 'test',
					'city'       => 'test',
					'postcode'   => 'cb241ab',
					'country'    => 'GB',
				),
				'payment_method'   => WC_Gateway_BACS::ID,
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		// Should fail because field is required and visible for GB.
		$this->assertEquals( 400, $response->get_status(), print_r( $data, true ) );
		$this->reset_session();

		// Test 2: Field should be accepted with valid value for GB address.
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'  => (object) array(
					'first_name' => 'test',
					'last_name'  => 'test',
					'address_1'  => 'test',
					'city'       => 'test',
					'postcode'   => 'cb241ab',
					'state'      => '',
					'country'    => 'GB',
					'email'      => 'testaccount@test.com',
					'plugin-namespace/conditional-hidden-field' => 'GB123456789',
				),
				'shipping_address' => (object) array(
					'first_name' => 'test',
					'last_name'  => 'test',
					'address_1'  => 'test',
					'city'       => 'test',
					'state'      => '',
					'postcode'   => 'cb241ab',
					'country'    => 'GB',
					'plugin-namespace/conditional-hidden-field' => 'GB123456789',
				),
				'payment_method'   => WC_Gateway_BACS::ID,
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		// Should succeed with valid value for GB.
		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );
		$this->reset_session();

		// Test 3: Field should be optional for US address (hidden rule applies).
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address'  => (object) array(
					'first_name' => 'test',
					'last_name'  => 'test',
					'address_1'  => 'test',
					'city'       => 'test',
					'state'      => 'AL',
					'postcode'   => '12345',
					'country'    => 'US',
					'email'      => 'testaccount@test.com',
					// VAT number missing - should still work for US.
				),
				'shipping_address' => (object) array(
					'first_name' => 'test',
					'last_name'  => 'test',
					'address_1'  => 'test',
					'city'       => 'test',
					'state'      => 'AL',
					'postcode'   => '12345',
					'country'    => 'US',
				),
				'payment_method'   => WC_Gateway_BACS::ID,
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		// Should succeed without value for US.
		$this->assertEquals( 200, $response->get_status(), print_r( $data, true ) );
		$this->reset_session();

		// Clean up.
		\__internal_woocommerce_blocks_deregister_checkout_field( $id );
		$this->assertFalse( $this->controller->is_field( $id ), sprintf( '%s is still registered', $id ) );
	}

	/**
	 * @testdox Fields hidden by a conditional rule are not saved to the order, whatever their location.
	 */
	public function test_hidden_fields_are_not_saved_to_order(): void {
		$this->unregister_fields();

		foreach ( array( 'address', 'contact', 'order' ) as $location ) {
			\woocommerce_register_additional_checkout_field(
				array(
					'id'       => "plugin-namespace/hidden-$location",
					'label'    => "Hidden $location field",
					'location' => $location,
					'type'     => 'checkbox',
					'hidden'   => $this->get_property_rule( 'cart', 'prefers_collection', array( 'const' => false ) ),
				)
			);
			\woocommerce_register_additional_checkout_field(
				array(
					'id'       => "plugin-namespace/visible-$location",
					'label'    => "Visible $location field",
					'location' => $location,
					'type'     => 'checkbox',
				)
			);
		}

		$order = $this->place_order(
			array(
				'plugin-namespace/hidden-address'  => false,
				'plugin-namespace/visible-address' => false,
			),
			array(
				'plugin-namespace/hidden-contact'  => false,
				'plugin-namespace/visible-contact' => false,
				'plugin-namespace/hidden-order'    => false,
				'plugin-namespace/visible-order'   => false,
			)
		);

		foreach ( array( '_wc_billing/%s-address', '_wc_shipping/%s-address', '_wc_other/%s-contact', '_wc_other/%s-order' ) as $meta_key ) {
			$this->assertFalse( $order->meta_exists( sprintf( $meta_key, 'plugin-namespace/hidden' ) ), "$meta_key should not be saved when hidden." );
			$this->assertSame( '0', $order->get_meta( sprintf( $meta_key, 'plugin-namespace/visible' ) ), "$meta_key should be saved when visible." );
		}
	}

	/**
	 * @testdox Fields that are visible because of a saved value stay on the order when the request omits additional fields, as express payments do.
	 */
	public function test_visible_fields_saved_in_session_are_kept_when_request_omits_them(): void {
		$this->unregister_fields();

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'plugin-namespace/gift',
				'label'    => 'Is this a gift?',
				'location' => 'order',
				'type'     => 'checkbox',
			)
		);
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'plugin-namespace/gift-message',
				'label'    => 'Gift message',
				'location' => 'order',
				'type'     => 'text',
				'hidden'   => $this->get_property_rule( 'checkout', 'additional_fields', $this->get_property_rule( 'plugin-namespace/gift', null, array( 'const' => false ) ) ),
			)
		);

		$request = new \WP_REST_Request( 'PUT', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'additional_fields' => array(
					'plugin-namespace/gift'         => true,
					'plugin-namespace/gift-message' => 'Happy birthday',
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status(), print_r( $response->get_data(), true ) );

		$order = $this->place_order();

		$this->assertSame( '1', $order->get_meta( '_wc_other/plugin-namespace/gift' ) );
		$this->assertSame( 'Happy birthday', $order->get_meta( '_wc_other/plugin-namespace/gift-message' ) );
	}

	/**
	 * @testdox A field that depends on another field's submitted value stays on the order when that other field is hidden.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $experimental_blocks Whether the experimental-blocks feature is enabled, which clears hidden fields earlier.
	 */
	public function test_visible_field_is_kept_when_the_field_it_depends_on_is_hidden( bool $experimental_blocks ): void {
		$this->unregister_fields();

		$set_feature = function ( $features ) use ( $experimental_blocks ) {
			$features = array_diff( $features, array( 'experimental-blocks' ) );
			return $experimental_blocks ? array_merge( $features, array( 'experimental-blocks' ) ) : $features;
		};
		add_filter( 'woocommerce_admin_features', $set_feature );

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'plugin-namespace/source',
				'label'    => 'Source',
				'location' => 'order',
				'type'     => 'text',
				'hidden'   => $this->get_property_rule( 'cart', 'prefers_collection', array( 'const' => false ) ),
			)
		);
		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'plugin-namespace/dependent',
				'label'    => 'Dependent',
				'location' => 'order',
				'type'     => 'text',
				'hidden'   => $this->get_property_rule( 'checkout', 'additional_fields', $this->get_property_rule( 'plugin-namespace/source', null, array( 'const' => '' ) ) ),
			)
		);

		$order = $this->place_order(
			array(),
			array(
				'plugin-namespace/source'    => 'old answer',
				'plugin-namespace/dependent' => 'keep me',
			)
		);
		remove_filter( 'woocommerce_admin_features', $set_feature );

		$this->assertFalse( $order->meta_exists( '_wc_other/plugin-namespace/source' ) );
		$this->assertSame( 'keep me', $order->get_meta( '_wc_other/plugin-namespace/dependent' ) );
	}

	/**
	 * @testdox Address rules use the billing address for shipping when the store only ships to the billing address.
	 */
	public function test_hidden_shipping_fields_follow_the_billing_address_when_shipping_to_billing_only(): void {
		$this->unregister_fields();
		update_option( 'woocommerce_ship_to_destination', 'billing_only' );

		foreach ( array( 'AE', 'GB' ) as $country ) {
			\woocommerce_register_additional_checkout_field(
				array(
					'id'       => 'plugin-namespace/hidden-in-' . strtolower( $country ),
					'label'    => "Hidden in $country",
					'location' => 'address',
					'type'     => 'checkbox',
					'hidden'   => $this->get_property_rule( 'customer', 'address', $this->get_property_rule( 'country', null, array( 'const' => $country ) ) ),
				)
			);
		}

		$order = $this->place_order(
			array(
				'plugin-namespace/hidden-in-ae' => true,
				'plugin-namespace/hidden-in-gb' => true,
			),
			null,
			'AE'
		);

		$this->assertSame( 'GB', $order->get_shipping_country() );
		foreach ( array( '_wc_billing/', '_wc_shipping/' ) as $prefix ) {
			$this->assertSame( '1', $order->get_meta( $prefix . 'plugin-namespace/hidden-in-ae' ) );
			$this->assertFalse( $order->meta_exists( $prefix . 'plugin-namespace/hidden-in-gb' ) );
		}
	}

	/**
	 * @testdox Address rules compare the saved value, not the value formatted for display.
	 */
	public function test_address_rules_use_unformatted_values(): void {
		$this->unregister_fields();

		$company_type = "Smith's \"shop\"";

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'plugin-namespace/company-type',
				'label'    => 'Company type',
				'location' => 'address',
				'type'     => 'text',
			)
		);
		foreach ( array(
			'hidden'  => array( 'const' => $company_type ),
			'visible' => array( 'not' => array( 'const' => $company_type ) ),
		) as $name => $rule ) {
			\woocommerce_register_additional_checkout_field(
				array(
					'id'       => "plugin-namespace/$name",
					'label'    => $name,
					'location' => 'address',
					'type'     => 'checkbox',
					'hidden'   => $this->get_property_rule( 'customer', 'address', $this->get_property_rule( 'plugin-namespace/company-type', null, $rule ) ),
				)
			);
		}

		$order = $this->place_order(
			array(
				'plugin-namespace/company-type' => $company_type,
				'plugin-namespace/hidden'       => true,
				'plugin-namespace/visible'      => true,
			)
		);

		foreach ( array( '_wc_billing/', '_wc_shipping/' ) as $prefix ) {
			$this->assertSame( $company_type, $order->get_meta( $prefix . 'plugin-namespace/company-type' ) );
			$this->assertFalse( $order->meta_exists( $prefix . 'plugin-namespace/hidden' ), "$prefix hidden field should not be saved." );
			$this->assertSame( '1', $order->get_meta( $prefix . 'plugin-namespace/visible' ), "$prefix visible field should be saved." );
		}
	}
	/**
	 * @testdox Plugins can filter the address an order returns, which must not affect the rules.
	 */
	public function test_address_rules_ignore_order_address_filters(): void {
		$this->unregister_fields();

		\woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'plugin-namespace/visible',
				'label'    => 'Visible',
				'location' => 'address',
				'type'     => 'checkbox',
				'hidden'   => $this->get_property_rule( 'customer', 'address', $this->get_property_rule( 'city', null, array( 'const' => 'Filtered' ) ) ),
			)
		);

		$filter_city    = fn() => 'Filtered';
		$filter_address = fn( $address ) => array_merge( $address, array( 'city' => 'Filtered' ) );
		add_filter( 'woocommerce_order_get_billing_city', $filter_city );
		add_filter( 'woocommerce_order_get_shipping_city', $filter_city );
		add_filter( 'woocommerce_get_order_address', $filter_address );

		$order = $this->place_order( array( 'plugin-namespace/visible' => true ) );

		remove_filter( 'woocommerce_order_get_billing_city', $filter_city );
		remove_filter( 'woocommerce_order_get_shipping_city', $filter_city );
		remove_filter( 'woocommerce_get_order_address', $filter_address );

		$this->assertSame( '1', $order->get_meta( '_wc_billing/plugin-namespace/visible' ) );
		$this->assertSame( '1', $order->get_meta( '_wc_shipping/plugin-namespace/visible' ) );
	}


	/**
	 * Get a JSON Schema rule for a property, optionally nested in a parent property.
	 *
	 * @param string      $parent_or_property Parent property, or the property itself when $property is null.
	 * @param string|null $property           Nested property.
	 * @param array       $rule               Rule the property has to match.
	 * @return array
	 */
	private function get_property_rule( string $parent_or_property, ?string $property, array $rule ): array {
		return array(
			'properties' => array(
				$parent_or_property => null === $property ? $rule : $this->get_property_rule( $property, null, $rule ),
			),
		);
	}

	/**
	 * Place an order through the checkout endpoint.
	 *
	 * @param array      $address_fields    Additional fields to send with both addresses.
	 * @param array|null $additional_fields Contact and order fields to send, or null to leave them out of the request.
	 * @param string     $shipping_country  Country of the shipping address.
	 * @return \WC_Order
	 */
	private function place_order( array $address_fields = array(), ?array $additional_fields = null, string $shipping_country = 'GB' ): \WC_Order {
		$address = array_merge(
			array(
				'first_name' => 'test',
				'last_name'  => 'test',
				'address_1'  => 'test',
				'city'       => 'test',
				'state'      => '',
				'postcode'   => 'cb241ab',
				'country'    => 'GB',
			),
			$address_fields
		);
		$params  = array(
			'billing_address'  => (object) array_merge( $address, array( 'email' => 'testaccount@test.com' ) ),
			'shipping_address' => (object) array_merge( $address, array( 'country' => $shipping_country ) ),
			'payment_method'   => WC_Gateway_BACS::ID,
		);
		if ( null !== $additional_fields ) {
			$params['additional_fields'] = $additional_fields;
		}

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params( $params );
		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status(), print_r( $response->get_data(), true ) );

		return wc_get_order( $response->get_data()['order_id'] );
	}
}
