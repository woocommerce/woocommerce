<?php
/**
 * Integration tests for the plans REST controller.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Tests\Integration\Api\Rest;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Plans;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Rest\PlansController;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Plan;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\PlanStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\StatusRegistry;
use EngineIntegrationTestCase;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsEngine\Api\Rest\PlansController
 */
class PlansControllerTest extends EngineIntegrationTestCase {

	private const BASE = '/wc/v3/subscriptions-engine/plans';

	private const EXTENSION_SLUG = 'woocommerce-subscriptions-lite';

	/**
	 * Admin user id.
	 *
	 * @var int
	 */
	private $admin_id;

	public function setUp(): void {
		parent::setUp();

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertIsInt( $admin_id );

		$this->admin_id = $admin_id;
		rest_get_server();
	}

	public function tearDown(): void {
		remove_all_actions( 'woocommerce_subscriptions_engine_validate_plan' );
		StatusRegistry::reset();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_collection_requires_manage_woocommerce(): void {
		wp_set_current_user( 0 );

		$response = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_delete_requires_manage_woocommerce(): void {
		wp_set_current_user( $this->admin_id );
		$id = $this->create_plan( 'Guarded' );

		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$this->assertIsInt( $customer_id );
		wp_set_current_user( $customer_id );

		$response = $this->request( 'DELETE', self::BASE . '/' . $id, array(), $this->delete_query() );

		$this->assertSame( 403, $response->get_status() );
		$this->assertNotNull( Plans::get( $id ), 'A refused DELETE keeps the plan.' );
	}

	public function test_patch_replaces_a_policy_wholesale_and_keeps_omitted_policies(): void {
		wp_set_current_user( $this->admin_id );

		$billing = array(
			'period'         => 'month',
			'interval'       => 1,
			'max_cycles'     => 12,
			'trial_duration' => array(
				'length' => 7,
				'unit'   => 'day',
			),
		);

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Monthly',
				'billing_policy' => $billing,
				'pricing_policy' => array(
					'policies'      => array(
						array(
							'type'  => 'percentage',
							'value' => 10,
						),
					),
					'one_time_fees' => array(
						array(
							'kind'   => 'setup',
							'amount' => 5,
						),
					),
				),
			)
		);

		$this->assertSame( 201, $created->get_status() );
		$created_data = $this->response_data( $created );
		$this->assertSame( PlanStatus::ACTIVE, $created_data['status'] );
		$this->assertSame( self::EXTENSION_SLUG, $created_data['extension_slug'] );

		$id = $this->int_value( $created_data, 'id' );

		$patched = $this->request(
			'PATCH',
			self::BASE . '/' . $id,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Monthly plus',
				'pricing_policy' => array(
					'policies' => array( array( 'type' => 'bogo' ) ),
				),
			)
		);

		$this->assertSame( 200, $patched->get_status() );
		$patched_data = $this->response_data( $patched );
		$this->assertSame( 'Monthly plus', $patched_data['name'] );
		$this->assertSame( array( 'policies' => array( array( 'type' => 'bogo' ) ) ), $patched_data['pricing_policy'], 'A present policy replaces the stored payload; nothing is merged.' );
		$this->assertSame( $billing, $patched_data['billing_policy'], 'An omitted policy keeps its stored payload.' );

		$fetched = $this->response_data( $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) ) );
		$this->assertSame( array( 'policies' => array( array( 'type' => 'bogo' ) ) ), $fetched['pricing_policy'] );
		$this->assertSame( $billing, $fetched['billing_policy'] );

		$list = $this->request(
			'GET',
			self::BASE,
			array(),
			array(
				'search'         => 'plus',
				'extension_slug' => self::EXTENSION_SLUG,
			)
		);
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( '1', $list->get_headers()['X-WP-Total'] );
		$this->assertCount( 1, $this->response_data( $list ) );
	}

	public function test_billing_and_delivery_round_trip_opaquely(): void {
		wp_set_current_user( $this->admin_id );

		$billing  = array(
			'cadence' => 'every full moon',
			'nested'  => array( 'anything' => array( 1, 2 ) ),
		);
		$delivery = array(
			'anchor' => array( 'weekday' => 'tue' ),
			'note'   => 'opaque',
		);

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug'  => self::EXTENSION_SLUG,
				'name'            => 'Opaque',
				'billing_policy'  => $billing,
				'delivery_policy' => $delivery,
			)
		);

		$this->assertSame( 201, $created->get_status(), 'The engine does not validate cadence.' );
		$id = $this->int_value( $this->response_data( $created ), 'id' );

		$fetched = $this->response_data( $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) ) );
		$this->assertSame( $billing, $fetched['billing_policy'] );
		$this->assertSame( $delivery, $fetched['delivery_policy'] );
	}

	public function test_create_without_billing_policy_stores_null(): void {
		wp_set_current_user( $this->admin_id );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'No billing',
			)
		);

		$this->assertSame( 201, $created->get_status() );
		$data = $this->response_data( $created );
		$this->assertNull( $data['billing_policy'] );
		$this->assertNull( $data['pricing_policy'] );
		$this->assertNull( $data['delivery_policy'] );
	}

	public function test_response_has_exactly_the_record_fields(): void {
		wp_set_current_user( $this->admin_id );

		$id   = $this->create_plan( 'Fields' );
		$data = $this->response_data( $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) ) );

		$this->assertEqualsCanonicalizing(
			array( 'id', 'extension_slug', 'status', 'name', 'billing_policy', 'pricing_policy', 'delivery_policy', 'date_created_gmt', 'date_updated_gmt' ),
			array_keys( $data )
		);
		$this->assertIsString( $data['date_created_gmt'] );
		$this->assertIsString( $data['date_updated_gmt'] );
	}

	public function test_an_empty_policy_object_is_returned_as_a_json_object(): void {
		wp_set_current_user( $this->admin_id );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Empty pricing',
				'pricing_policy' => array(),
			)
		);

		$this->assertSame( 201, $created->get_status() );
		$this->assertSame( '{}', wp_json_encode( $this->response_data( $created )['pricing_policy'] ) );
	}

	public function test_create_round_trips_the_pricing_payload_opaquely(): void {
		wp_set_current_user( $this->admin_id );

		$pricing_policy = array(
			'policies'   => array(
				array(
					'type'            => 'tiered',
					'duration_cycles' => 1,
				),
				array( 'type' => 'bogo' ),
			),
			'custom_key' => array( 'nested' => 'kept' ),
		);

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Opaque monthly',
				'billing_policy' => array(
					'period'   => 'month',
					'interval' => 1,
				),
				'pricing_policy' => $pricing_policy,
			)
		);

		$this->assertSame( 201, $created->get_status() );
		$created_data = $this->response_data( $created );
		$this->assertSame( $pricing_policy, $created_data['pricing_policy'], 'Unknown types and keys come back unchanged; no value is added.' );

		// A fresh read round-trips the stored shape through the database.
		$id      = $this->int_value( $created_data, 'id' );
		$fetched = $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );
		$this->assertSame( 200, $fetched->get_status() );
		$this->assertSame( $pricing_policy, $this->response_data( $fetched )['pricing_policy'] );
	}

	public function test_arbitrary_payload_values_are_stored_as_given(): void {
		wp_set_current_user( $this->admin_id );

		$pricing_policy = array(
			'policies' => array(
				array(
					'type'  => 'bogo',
					'value' => 5,
				),
			),
		);

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Any payload',
				'billing_policy' => array(
					'period'   => 'month',
					'interval' => 1,
				),
				'pricing_policy' => $pricing_policy,
			)
		);

		$this->assertSame( 201, $created->get_status(), 'Payload semantics belong to the owning extension.' );
		$this->assertSame( $pricing_policy, $this->response_data( $created )['pricing_policy'] );
	}

	/**
	 * @dataProvider provide_non_object_pricing_policies
	 *
	 * @param mixed $invalid Non-object pricing payload.
	 */
	public function test_non_object_pricing_policy_is_rejected( $invalid ): void {
		wp_set_current_user( $this->admin_id );

		$id = $this->create_plan( 'Patch target' );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Bad payload',
				'billing_policy' => array(
					'period'   => 'month',
					'interval' => 1,
				),
				'pricing_policy' => $invalid,
			)
		);
		$this->assert_invalid_param( $created, 'pricing_policy', 'invalid_type' );

		$patched      = $this->request(
			'PATCH',
			self::BASE . '/' . $id,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'pricing_policy' => $invalid,
			)
		);
		$patched_data = $this->assert_invalid_param( $patched, 'pricing_policy', 'invalid_type' );
		$this->assertSame( 'pricing_policy: Must be of type object.', $this->nested( $patched_data, array( 'data', 'params', 'pricing_policy' ) ) );

		// The rejected writes left the plan untouched and created nothing.
		$fetched = $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );
		$this->assertSame( 200, $fetched->get_status() );
		$this->assertNull( $this->response_data( $fetched )['pricing_policy'] );

		$list = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );
		$this->assertSame( '1', $list->get_headers()['X-WP-Total'] );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public function provide_non_object_pricing_policies(): array {
		return array(
			'list'         => array( array( array( 'type' => 'bogo' ) ) ),
			'string'       => array( 'bogo' ),
			'empty string' => array( '' ),
		);
	}

	public function test_an_empty_name_is_reported_per_field_on_create_and_update(): void {
		wp_set_current_user( $this->admin_id );
		$id = $this->create_plan( 'Monthly' );

		$patched = $this->request(
			'PATCH',
			self::BASE . '/' . $id,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => '',
			)
		);
		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => '',
			)
		);

		foreach ( array( $patched, $created ) as $response ) {
			$data = $this->assert_invalid_param( $response, 'name', 'required' );
			$this->assertSame( 'Invalid parameter(s): name', $data['message'] );
			$this->assertSame( array( 'name' => 'name: This field is required.' ), $this->nested( $data, array( 'data', 'params' ) ) );
			$this->assertEquals(
				array(
					'name' => array(
						'code'    => 'required',
						'message' => 'name: This field is required.',
						'data'    => array(
							'field'  => 'name',
							'params' => (object) array(),
						),
					),
				),
				$this->nested( $data, array( 'data', 'details' ) )
			);
			$this->assertEquals(
				array(
					'name' => array(
						array(
							'code'    => 'required',
							'message' => 'This field is required.',
							'params'  => (object) array(),
						),
					),
				),
				$this->nested( $data, array( 'data', 'errors' ) )
			);
		}
	}

	public function test_an_over_long_name_is_reported_per_field_on_create_and_update(): void {
		wp_set_current_user( $this->admin_id );
		$id   = $this->create_plan( 'Monthly' );
		$body = array(
			'extension_slug' => self::EXTENSION_SLUG,
			'name'           => str_repeat( 'n', 256 ),
		);

		$responses = array(
			$this->request( 'PATCH', self::BASE . '/' . $id, $body ),
			$this->request( 'POST', self::BASE, $body ),
		);

		foreach ( $responses as $response ) {
			$data = $this->assert_invalid_param( $response, 'name', 'too_long' );
			$this->assertSame( array( 'name' => 'name: Must be at most 255 characters.' ), $this->nested( $data, array( 'data', 'params' ) ) );
			$this->assertSame( array( 'max' => 255 ), $this->nested( $data, array( 'data', 'details', 'name', 'data', 'params' ) ) );
		}
	}

	public function test_the_schema_publishes_the_name_length_limit(): void {
		$schema = ( new PlansController() )->get_public_item_schema();

		$this->assertSame( 255, $this->nested( $schema, array( 'properties', 'name', 'maxLength' ) ) );
	}

	public function test_empty_error_params_serialize_as_a_json_object(): void {
		wp_set_current_user( $this->admin_id );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => '',
			)
		);
		$json    = (string) wp_json_encode( rest_get_server()->response_to_data( $created, false ) );

		$this->assertStringContainsString( '"data":{"field":"name","params":{}}', $json );
		$this->assertStringContainsString( '"errors":{"name":[{"code":"required","message":"This field is required.","params":{}}]}', $json );
		$this->assertStringNotContainsString( '"params":[]', $json );
	}

	public function test_create_reports_an_unregistered_status_with_every_other_error(): void {
		wp_set_current_user( $this->admin_id );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => '',
				'status'         => 'never-registered',
			)
		);

		$data = $this->assert_invalid_param( $created, 'status', 'not_registered' );
		$this->assertSame( 'required', $this->nested( $data, array( 'data', 'details', 'name', 'code' ) ) );
		$this->assertSame(
			array(
				'name'   => 'name: This field is required.',
				'status' => 'status: "never-registered" is not registered.',
			),
			$this->nested( $data, array( 'data', 'params' ) )
		);
		$this->assertSame( array( 'name', 'status' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'errors' ) ) );
		$this->assertSame( 'required', $this->nested( $data, array( 'data', 'errors', 'name', 0, 'code' ) ) );
		$this->assertSame( 'not_registered', $this->nested( $data, array( 'data', 'errors', 'status', 0, 'code' ) ) );
	}

	public function test_create_reports_every_field_type_error_together(): void {
		wp_set_current_user( $this->admin_id );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 5,
				'status'         => 5,
				'billing_policy' => 'x',
			)
		);

		$data = $this->assert_invalid_param( $created, 'billing_policy', 'invalid_type' );
		foreach ( array( 'name', 'status', 'billing_policy' ) as $field ) {
			$this->assertIsString( $this->nested( $data, array( 'data', 'params', $field ) ) );
			$this->assertSame( 'invalid_type', $this->nested( $data, array( 'data', 'details', $field, 'code' ) ) );
			$this->assertSame( 'invalid_type', $this->nested( $data, array( 'data', 'errors', $field, 0, 'code' ) ) );
		}
		$this->assertEqualsCanonicalizing( array( 'name', 'status', 'billing_policy' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'errors' ) ) );
		$this->assertSame( '0', $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) )->get_headers()['X-WP-Total'] );
	}

	public function test_create_reports_every_field_invariant_error_together(): void {
		wp_set_current_user( $this->admin_id );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => '',
				'status'         => 'never-registered',
				'billing_policy' => array( 'x' ),
			)
		);

		// A list passes the argument type check; the plan refuses it as a non-object policy.
		$data = $this->assert_invalid_param( $created, 'billing_policy', 'invalid_type' );
		$this->assertEqualsCanonicalizing( array( 'name', 'status', 'billing_policy' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'params' ) ) );
		$this->assertSame( 'required', $this->nested( $data, array( 'data', 'details', 'name', 'code' ) ) );
		$this->assertSame( 'not_registered', $this->nested( $data, array( 'data', 'details', 'status', 'code' ) ) );
		$this->assertEqualsCanonicalizing( array( 'name', 'status', 'billing_policy' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'errors' ) ) );
	}

	public function test_a_non_string_extension_slug_is_reported_in_the_validation_shape(): void {
		wp_set_current_user( $this->admin_id );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => 5,
				'name'           => 'Typed slug',
			)
		);

		$data = $this->assert_invalid_param( $created, 'extension_slug', 'invalid_type' );
		$this->assertSame( array( 'type' => 'string' ), $this->nested( $data, array( 'data', 'errors', 'extension_slug', 0, 'params' ) ) );
	}

	public function test_create_reports_a_non_string_status_through_the_facade(): void {
		wp_set_current_user( $this->admin_id );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Typed',
				'status'         => 5,
			)
		);

		$data = $this->assert_invalid_param( $created, 'status', 'invalid_type' );
		$this->assertSame( array( 'type' => 'string' ), $this->nested( $data, array( 'data', 'errors', 'status', 0, 'params' ) ) );
	}

	public function test_the_per_field_message_is_translated(): void {
		wp_set_current_user( $this->admin_id );
		add_filter(
			'gettext',
			static function ( $translation, $text, $domain ) {
				return 'woocommerce' === $domain && 'This field is required.' === $text ? 'Ce champ est obligatoire.' : $translation;
			},
			10,
			3
		);

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => '',
			)
		);

		$data = $this->assert_invalid_param( $created, 'name', 'required' );
		$this->assertSame( 'name: Ce champ est obligatoire.', $this->nested( $data, array( 'data', 'params', 'name' ) ) );
	}

	public function test_a_callback_error_with_a_field_is_reported_under_its_top_level_arg(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add(
					'out_of_bounds',
					'Interval must be at least 1.',
					array(
						'field'  => 'billing_policy.interval',
						'params' => array( 'min' => 1 ),
					)
				);
			}
		);

		$data = $this->assert_invalid_param( $this->create_rejected_plan(), 'billing_policy', 'out_of_bounds' );

		$this->assertSame( 'Invalid parameter(s): billing_policy', $data['message'] );
		$this->assertSame( array( 'billing_policy' => 'billing_policy.interval: Interval must be at least 1.' ), $this->nested( $data, array( 'data', 'params' ) ) );
		$this->assertSame(
			array(
				'code'    => 'out_of_bounds',
				'message' => 'billing_policy.interval: Interval must be at least 1.',
				'data'    => array(
					'field'  => 'billing_policy.interval',
					'params' => array( 'min' => 1 ),
				),
			),
			$this->nested( $data, array( 'data', 'details', 'billing_policy' ) )
		);
	}

	public function test_two_same_code_callback_errors_on_different_fields_are_both_reported(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add( 'invalid_value', 'Bad interval.', array( 'field' => 'billing_policy.interval' ) );
				$errors->add( 'invalid_value', 'Bad amount.', array( 'field' => 'pricing_policy.one_time_fees.0.amount' ) );
			}
		);

		$data = $this->assert_invalid_param( $this->create_rejected_plan(), 'billing_policy', 'invalid_value' );

		$this->assertSame(
			array(
				'billing_policy' => 'billing_policy.interval: Bad interval.',
				'pricing_policy' => 'pricing_policy.one_time_fees.0.amount: Bad amount.',
			),
			$this->nested( $data, array( 'data', 'params' ) )
		);
		$this->assertSame( 'pricing_policy.one_time_fees.0.amount', $this->nested( $data, array( 'data', 'details', 'pricing_policy', 'data', 'field' ) ) );
	}

	public function test_fielded_and_fieldless_callback_errors_return_one_400_with_both(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add( 'acme_general', 'Something is off.' );
				$errors->add( 'invalid_value', 'Bad interval.', array( 'field' => 'billing_policy.interval' ) );
			}
		);

		$data = $this->assert_invalid_param( $this->create_rejected_plan(), 'billing_policy', 'invalid_value' );

		$this->assertSame( array( 'billing_policy' => 'billing_policy.interval: Bad interval.' ), $this->nested( $data, array( 'data', 'params' ) ) );
		$this->assertSame(
			array(
				array(
					'code'    => 'acme_general',
					'message' => 'Something is off.',
					'data'    => array( 'status' => 400 ),
				),
			),
			$data['additional_errors']
		);
	}

	public function test_errors_map_and_first_error_details_per_arg(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add(
					'out_of_bounds',
					'Must be less than or equal to 3.',
					array(
						'field'  => 'billing_policy.min_cycles',
						'params' => array( 'max' => 3 ),
					)
				);
				foreach ( array( 0, 1 ) as $index ) {
					$errors->add(
						'out_of_bounds',
						'Must not exceed 100 for a percentage policy.',
						array(
							'field'  => 'pricing_policy.policies.' . $index . '.value',
							'params' => array( 'max' => 100 ),
						)
					);
				}
			}
		);

		$data = $this->assert_invalid_param( $this->create_rejected_plan(), 'billing_policy', 'out_of_bounds' );

		$this->assertSame( 'Invalid parameter(s): billing_policy, pricing_policy', $data['message'] );
		$this->assertSame( 400, $this->nested( $data, array( 'data', 'status' ) ) );
		$this->assertSame(
			array(
				'billing_policy' => 'billing_policy.min_cycles: Must be less than or equal to 3.',
				'pricing_policy' => 'pricing_policy.policies.0.value: Must not exceed 100 for a percentage policy. pricing_policy.policies.1.value: Must not exceed 100 for a percentage policy.',
			),
			$this->nested( $data, array( 'data', 'params' ) )
		);
		$this->assertSame(
			array(
				'billing_policy' => array(
					'code'    => 'out_of_bounds',
					'message' => 'billing_policy.min_cycles: Must be less than or equal to 3.',
					'data'    => array(
						'field'  => 'billing_policy.min_cycles',
						'params' => array( 'max' => 3 ),
					),
				),
				'pricing_policy' => array(
					'code'    => 'out_of_bounds',
					'message' => 'pricing_policy.policies.0.value: Must not exceed 100 for a percentage policy.',
					'data'    => array(
						'field'  => 'pricing_policy.policies.0.value',
						'params' => array( 'max' => 100 ),
					),
				),
			),
			$this->nested( $data, array( 'data', 'details' ) )
		);
		$this->assertSame(
			array(
				'billing_policy.min_cycles'       => array(
					array(
						'code'    => 'out_of_bounds',
						'message' => 'Must be less than or equal to 3.',
						'params'  => array( 'max' => 3 ),
					),
				),
				'pricing_policy.policies.0.value' => array(
					array(
						'code'    => 'out_of_bounds',
						'message' => 'Must not exceed 100 for a percentage policy.',
						'params'  => array( 'max' => 100 ),
					),
				),
				'pricing_policy.policies.1.value' => array(
					array(
						'code'    => 'out_of_bounds',
						'message' => 'Must not exceed 100 for a percentage policy.',
						'params'  => array( 'max' => 100 ),
					),
				),
			),
			$this->nested( $data, array( 'data', 'errors' ) )
		);
	}

	public function test_details_carry_the_first_error_of_an_arg_with_its_own_data(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add( 'invalid_value', 'First.', array( 'field' => 'pricing_policy.policies.0.type' ) );
				$errors->add( 'invalid_value', 'Second.', array( 'field' => 'pricing_policy.policies.1.type' ) );
			}
		);

		$data = $this->assert_invalid_param( $this->create_rejected_plan(), 'pricing_policy', 'invalid_value' );

		$this->assertSame( 'pricing_policy.policies.0.type: First.', $this->nested( $data, array( 'data', 'details', 'pricing_policy', 'message' ) ) );
		$this->assertSame( array( 'field' => 'pricing_policy.policies.0.type' ), $this->nested( $data, array( 'data', 'details', 'pricing_policy', 'data' ) ) );
		$this->assertSame( array( 'pricing_policy.policies.0.type', 'pricing_policy.policies.1.type' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'errors' ) ) );
	}

	public function test_a_fieldless_rest_invalid_param_error_never_replaces_the_response_data(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add( 'rest_invalid_param', 'Something general.', array( 'params' => array( 'acme' => 'Hijack.' ) ) );
				$errors->add( 'invalid_value', 'Bad interval.', array( 'field' => 'billing_policy.interval' ) );
			}
		);

		$data = $this->assert_invalid_param( $this->create_rejected_plan(), 'billing_policy', 'invalid_value' );

		$this->assertSame( array( 'billing_policy' => 'billing_policy.interval: Bad interval.' ), $this->nested( $data, array( 'data', 'params' ) ) );
		$this->assertSame( array( 'billing_policy' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'details' ) ) );
		$this->assertSame( array( 'billing_policy.interval' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'errors' ) ) );

		$additional = $this->array_value( $data, 'additional_errors' );
		$this->assertCount( 1, $additional );
		$this->assertSame( 'rest_invalid_param', $this->nested( $additional, array( 0, 'code' ) ) );
		$this->assertSame( 'Something general.', $this->nested( $additional, array( 0, 'message' ) ) );
	}

	public function test_a_parent_and_a_child_field_are_separate_errors_under_one_arg(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add( 'out_of_bounds', 'Too high.', array( 'field' => 'pricing_policy.policies.0.value' ) );
			}
		);

		$response = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Parent and child',
				'pricing_policy' => array( array( 'type' => 'bogo' ) ),
			)
		);
		$data     = $this->assert_invalid_param( $response, 'pricing_policy', 'invalid_type' );

		$this->assertSame(
			'pricing_policy: Must be of type object. pricing_policy.policies.0.value: Too high.',
			$this->nested( $data, array( 'data', 'params', 'pricing_policy' ) )
		);
		$this->assertSame( array( 'pricing_policy', 'pricing_policy.policies.0.value' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'errors' ) ) );
	}

	public function test_engine_and_extension_errors_arrive_in_one_400(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add(
					'out_of_bounds',
					'Must not exceed 100 for a percentage policy.',
					array(
						'field'  => 'pricing_policy.policies.0.value',
						'params' => array( 'max' => 100 ),
					)
				);
			}
		);

		$response = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => '',
				'pricing_policy' => array( 'policies' => array( array( 'value' => 150 ) ) ),
			)
		);
		$data     = $this->assert_invalid_param( $response, 'name', 'required' );

		$this->assertSame( 'Invalid parameter(s): name, pricing_policy', $data['message'] );
		$this->assertSame(
			array(
				'name'           => 'name: This field is required.',
				'pricing_policy' => 'pricing_policy.policies.0.value: Must not exceed 100 for a percentage policy.',
			),
			$this->nested( $data, array( 'data', 'params' ) )
		);
		$this->assertSame( array( 'name', 'pricing_policy.policies.0.value' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'errors' ) ) );
	}

	public function test_an_extension_error_without_data_under_an_engine_code_keeps_the_engine_field(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add( 'required', 'Something is missing.' );
			}
		);

		$response = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => '',
			)
		);
		$data     = $this->assert_invalid_param( $response, 'name', 'required' );

		$this->assertSame( array( 'name' => 'name: This field is required.' ), $this->nested( $data, array( 'data', 'params' ) ) );
		$this->assertSame( array( 'name' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'errors' ) ) );
		$this->assertSame(
			array(
				array(
					'code'    => 'required',
					'message' => 'Something is missing.',
					'data'    => array( 'status' => 400 ),
				),
			),
			$data['additional_errors']
		);
	}

	public function test_a_data_less_extension_error_before_a_fielded_one_makes_its_code_fieldless(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add( 'acme_invalid', 'A general problem.' );
				$errors->add( 'acme_invalid', 'Bad interval.', array( 'field' => 'billing_policy.interval' ) );
			}
		);

		$response = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Ambiguous',
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$data = $this->response_data( $response );
		$this->assertSame( 'acme_invalid', $data['code'] );
		$this->assertSame( 'A general problem.', $data['message'] );
		$this->assertSame( array( 'status' => 400 ), $data['data'], 'The field is not put on the wrong message.' );
		$this->assertSame(
			array(
				array(
					'code'    => 'acme_invalid',
					'message' => 'Bad interval.',
					'data'    => array( 'status' => 400 ),
				),
			),
			$data['additional_errors']
		);
	}

	public function test_a_data_less_extension_error_before_a_fielded_one_under_an_engine_code_keeps_the_engine_field(): void {
		wp_set_current_user( $this->admin_id );
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add( 'required', 'Something is missing.' );
				$errors->add( 'required', 'The interval is missing.', array( 'field' => 'billing_policy.interval' ) );
			}
		);

		$response = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => '',
			)
		);
		$data     = $this->assert_invalid_param( $response, 'name', 'required' );

		$this->assertSame( array( 'name' => 'name: This field is required.' ), $this->nested( $data, array( 'data', 'params' ) ) );
		$this->assertSame( array( 'name' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'errors' ) ) );
		$this->assertSame(
			array(
				array(
					'code'    => 'required',
					'message' => 'Something is missing.',
					'data'    => array( 'status' => 400 ),
				),
				array(
					'code'    => 'required',
					'message' => 'The interval is missing.',
					'data'    => array( 'status' => 400 ),
				),
			),
			$data['additional_errors']
		);
	}

	public function test_validate_action_receives_errors_a_plan_view_and_slug(): void {
		wp_set_current_user( $this->admin_id );

		$calls = array();
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( $errors, $plan, $extension_slug ) use ( &$calls ): void {
				self::assertInstanceOf( WP_Error::class, $errors );
				self::assertFalse( $errors->has_errors() );
				self::assertInstanceOf( PlanView::class, $plan );
				$calls[] = array( $plan->get_id(), $plan->get_name(), $plan->get_pricing_policy(), $extension_slug );
			},
			10,
			3
		);

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Validated',
				'billing_policy' => array(
					'period'   => 'month',
					'interval' => 1,
				),
				'pricing_policy' => array(
					'policies'   => array( array( 'type' => 'bogo' ) ),
					'custom_key' => 'kept',
				),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$id = $this->int_value( $this->response_data( $created ), 'id' );

		$patched = $this->request(
			'PATCH',
			self::BASE . '/' . $id,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Validated again',
				'pricing_policy' => array( 'one_time_fees' => array( array( 'amount' => 5 ) ) ),
			)
		);
		$this->assertSame( 200, $patched->get_status() );

		$renamed = $this->request(
			'PATCH',
			self::BASE . '/' . $id,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Renamed only',
			)
		);
		$this->assertSame( 200, $renamed->get_status() );

		$replaced_pricing = array( 'one_time_fees' => array( array( 'amount' => 5 ) ) );

		$this->assertSame(
			array(
				array(
					0,
					'Validated',
					array(
						'policies'   => array( array( 'type' => 'bogo' ) ),
						'custom_key' => 'kept',
					),
					self::EXTENSION_SLUG,
				),
				array( $id, 'Validated again', $replaced_pricing, self::EXTENSION_SLUG ),
				array( $id, 'Renamed only', $replaced_pricing, self::EXTENSION_SLUG ),
			),
			$calls,
			'Create passes a view with id 0; updates pass the would-be state with the request applied.'
		);
	}

	/**
	 * @dataProvider provide_rejecting_errors
	 *
	 * @param array<string, mixed> $data            Error data the extension adds.
	 * @param int                  $expected_status Expected response status.
	 */
	public function test_validate_action_error_rejects_create_and_update( array $data, int $expected_status ): void {
		wp_set_current_user( $this->admin_id );
		$id = $this->create_plan( 'Untouched' );

		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ) use ( $data ): void {
				$errors->add( 'extension_rejected', 'No.', $data );
			}
		);

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Rejected',
				'billing_policy' => array(
					'period'   => 'month',
					'interval' => 1,
				),
				'pricing_policy' => array( 'policies' => array() ),
			)
		);
		$this->assertSame( $expected_status, $created->get_status() );
		$this->assertSame( 'extension_rejected', $this->response_data( $created )['code'] );

		$patched = $this->request(
			'PATCH',
			self::BASE . '/' . $id,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Changed',
				'pricing_policy' => array( 'policies' => array() ),
			)
		);
		$this->assertSame( $expected_status, $patched->get_status() );
		$this->assertSame( 'extension_rejected', $this->response_data( $patched )['code'] );

		remove_all_actions( 'woocommerce_subscriptions_engine_validate_plan' );

		$fetched = $this->response_data( $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) ) );
		$this->assertSame( 'Untouched', $fetched['name'] );
		$this->assertNull( $fetched['pricing_policy'] );

		$list = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );
		$this->assertSame( '1', $list->get_headers()['X-WP-Total'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: int}>
	 */
	public function provide_rejecting_errors(): array {
		return array(
			'without status' => array( array(), 400 ),
			'with status'    => array( array( 'status' => 422 ), 422 ),
		);
	}

	public function test_validate_action_errors_from_several_callbacks_accumulate(): void {
		wp_set_current_user( $this->admin_id );

		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add( 'first_rejection', 'First.' );
			}
		);
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors ): void {
				$errors->add( 'second_rejection', 'Second.', array( 'status' => 422 ) );
			},
			20
		);

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Rejected twice',
				'billing_policy' => array(
					'period'   => 'month',
					'interval' => 1,
				),
			)
		);

		$this->assertSame( 400, $created->get_status() );
		$data = $this->response_data( $created );
		$this->assertSame( 'first_rejection', $data['code'] );
		$this->assertSame(
			array(
				array(
					'code'    => 'second_rejection',
					'message' => 'Second.',
					'data'    => array( 'status' => 422 ),
				),
			),
			$data['additional_errors']
		);
	}

	public function test_validate_action_receives_a_read_only_view_not_the_entity(): void {
		wp_set_current_user( $this->admin_id );

		$views = array();
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function ( WP_Error $errors, $plan ) use ( &$views ): void {
				unset( $errors );
				$views[] = $plan;
			},
			10,
			2
		);

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'As sent',
				'pricing_policy' => array( 'policies' => array( array( 'type' => 'raw' ) ) ),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$this->assertSame( 'As sent', $this->response_data( $created )['name'] );

		$this->assertCount( 1, $views );
		$this->assertNotInstanceOf( Plan::class, $views[0], 'Callbacks never receive the mutable Core entity.' );
		$this->assertInstanceOf( PlanView::class, $views[0] );
		$this->assertSame( 'As sent', $views[0]->get_name() );
	}

	public function test_throwing_validate_callback_fails_the_write_without_storing(): void {
		wp_set_current_user( $this->admin_id );
		$id = $this->create_plan( 'Untouched' );

		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			static function (): void {
				throw new RuntimeException( 'Internal detail.' );
			}
		);

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Thrown',
				'billing_policy' => array(
					'period'   => 'month',
					'interval' => 1,
				),
			)
		);
		$this->assertSame( 500, $created->get_status() );
		$created_data = $this->response_data( $created );
		$this->assertSame( 'woocommerce_subscriptions_engine_plan_validation_failed', $created_data['code'] );
		$this->assertIsString( $created_data['message'] );
		$this->assertStringNotContainsString( 'Internal detail.', $created_data['message'] );

		$patched = $this->request(
			'PATCH',
			self::BASE . '/' . $id,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Changed',
			)
		);
		$this->assertSame( 500, $patched->get_status() );
		$this->assertSame( 'woocommerce_subscriptions_engine_plan_validation_failed', $this->response_data( $patched )['code'] );

		remove_all_actions( 'woocommerce_subscriptions_engine_validate_plan' );

		$fetched = $this->response_data( $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) ) );
		$this->assertSame( 'Untouched', $fetched['name'] );

		$list = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );
		$this->assertSame( '1', $list->get_headers()['X-WP-Total'] );
	}

	public function test_reorder_route_is_not_registered(): void {
		wp_set_current_user( $this->admin_id );
		$id = $this->create_plan( 'First' );

		$this->assertArrayNotHasKey( self::BASE . '/reorder', rest_get_server()->get_routes() );

		$response = $this->request(
			'POST',
			self::BASE . '/reorder',
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'ids'            => array( $id ),
			)
		);
		$this->assertSame( 404, $response->get_status() );
	}

	public function test_patch_with_null_pricing_policy_clears_the_payload(): void {
		wp_set_current_user( $this->admin_id );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Priced',
				'billing_policy' => array(
					'period'   => 'month',
					'interval' => 1,
				),
				'pricing_policy' => array( 'policies' => array( array( 'type' => 'raw' ) ) ),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$id = $this->int_value( $this->response_data( $created ), 'id' );

		$patched = $this->request(
			'PATCH',
			self::BASE . '/' . $id,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'pricing_policy' => null,
			)
		);
		$this->assertSame( 200, $patched->get_status() );
		$this->assertNull( $this->response_data( $patched )['pricing_policy'] );

		$fetched = $this->response_data( $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) ) );
		$this->assertNull( $fetched['pricing_policy'] );
	}

	public function test_list_with_multiple_extension_slugs_returns_all_plans(): void {
		wp_set_current_user( $this->admin_id );

		$first_id  = $this->create_plan( 'First', self::EXTENSION_SLUG );
		$second_id = $this->create_plan( 'Second', 'woocommerce-subscriptions-test' );

		$list = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => implode( ',', array( self::EXTENSION_SLUG, 'woocommerce-subscriptions-test' ) ) ) );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( '2', $list->get_headers()['X-WP-Total'] );
		$response_data = $this->response_data( $list );
		$this->assertIsArray( $response_data );
		$first_data  = $this->array_value( $response_data, 0 );
		$second_data = $this->array_value( $response_data, 1 );
		$this->assertCount( 2, $response_data );
		$this->assertSame( $first_id, $this->int_value( $first_data, 'id' ) );
		$this->assertSame( self::EXTENSION_SLUG, $first_data['extension_slug'] );
		$this->assertSame( $second_id, $this->int_value( $second_data, 'id' ) );
		$this->assertSame( 'woocommerce-subscriptions-test', $second_data['extension_slug'] );
	}

	public function test_list_trims_and_deduplicates_extension_slugs(): void {
		wp_set_current_user( $this->admin_id );

		$first_id  = $this->create_plan( 'First', self::EXTENSION_SLUG );
		$second_id = $this->create_plan( 'Second', 'woocommerce-subscriptions-test' );

		$list = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => self::EXTENSION_SLUG . ', ' . self::EXTENSION_SLUG . ',woocommerce-subscriptions-test' ) );

		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( '2', $list->get_headers()['X-WP-Total'] );
		$response_data = $this->response_data( $list );
		$this->assertCount( 2, $response_data );
		$this->assertSame(
			array( $first_id, $second_id ),
			array_map(
				function ( $row ): int {
					$this->assertIsArray( $row );
					return $this->int_value( $row, 'id' );
				},
				$response_data
			)
		);
	}

	public function test_list_rejects_invalid_extension_slug_lists(): void {
		wp_set_current_user( $this->admin_id );

		foreach ( array( 'any,' . self::EXTENSION_SLUG, self::EXTENSION_SLUG . ',', ',' . self::EXTENSION_SLUG, 'lite,,test' ) as $extension_slug ) {
			$list = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => $extension_slug ) );

			$this->assert_invalid_param( $list, 'extension_slug', 'invalid_value', sprintf( 'extension_slug "%s"', $extension_slug ) );
		}

		$empty = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => '' ) );
		$this->assert_invalid_param( $empty, 'extension_slug', 'required' );

		$blank = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => ' ' ) );
		$this->assert_invalid_param( $blank, 'extension_slug', 'invalid_pattern', 'Whitespace is refused, not trimmed away.' );
	}

	public function test_list_with_any_extension_slug_returns_all_plans(): void {
		wp_set_current_user( $this->admin_id );

		$first_id  = $this->create_plan( 'First', self::EXTENSION_SLUG );
		$second_id = $this->create_plan( 'Second', 'woocommerce-subscriptions-test' );

		$list = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => 'any' ) );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( '2', $list->get_headers()['X-WP-Total'] );
		$response_data = $this->response_data( $list );
		$this->assertIsArray( $response_data );
		$first_data  = $this->array_value( $response_data, 0 );
		$second_data = $this->array_value( $response_data, 1 );
		$this->assertCount( 2, $response_data );
		$this->assertSame( $first_id, $this->int_value( $first_data, 'id' ) );
		$this->assertSame( self::EXTENSION_SLUG, $first_data['extension_slug'] );
		$this->assertSame( $second_id, $this->int_value( $second_data, 'id' ) );
		$this->assertSame( 'woocommerce-subscriptions-test', $second_data['extension_slug'] );
	}

	public function test_list_defaults_to_id_order_and_rejects_retired_orderby_values(): void {
		wp_set_current_user( $this->admin_id );

		$charlie = $this->create_plan( 'Charlie' );
		$alpha   = $this->create_plan( 'Alpha' );

		$list = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );
		$this->assertSame( array( $charlie, $alpha ), $this->response_ids( $list ) );

		$by_name = $this->request(
			'GET',
			self::BASE,
			array(),
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'orderby'        => 'name',
			)
		);
		$this->assertSame( array( $alpha, $charlie ), $this->response_ids( $by_name ) );

		foreach ( array( 'status', 'sort_order' ) as $orderby ) {
			$rejected = $this->request(
				'GET',
				self::BASE,
				array(),
				array(
					'extension_slug' => self::EXTENSION_SLUG,
					'orderby'        => $orderby,
				)
			);
			$this->assertSame( 400, $rejected->get_status(), "orderby={$orderby} must be rejected." );
		}
	}

	public function test_status_filter_accepts_a_registered_extension_status_and_rejects_others(): void {
		wp_set_current_user( $this->admin_id );
		StatusRegistry::register( StatusRegistry::KIND_PLAN, 'seasonal' );

		$this->create_plan( 'Active' );
		$seasonal = $this->create_plan( 'Seasonal' );
		$patched  = $this->request(
			'PATCH',
			self::BASE . '/' . $seasonal,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'status'         => 'seasonal',
			)
		);
		$this->assertSame( 'seasonal', $this->response_data( $patched )['status'] );

		$list = $this->request(
			'GET',
			self::BASE,
			array(),
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'status'         => 'seasonal',
			)
		);
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( array( $seasonal ), $this->response_ids( $list ) );

		$unknown = $this->request(
			'GET',
			self::BASE,
			array(),
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'status'         => 'never-registered',
			)
		);
		$data    = $this->assert_invalid_param( $unknown, 'status', 'not_registered' );
		$this->assertSame( 'status: "never-registered" is not registered.', $this->nested( $data, array( 'data', 'params', 'status' ) ) );
		$this->assertSame(
			array(
				'status' => array(
					array(
						'code'    => 'not_registered',
						'message' => '"never-registered" is not registered.',
						'params'  => array( 'value' => 'never-registered' ),
					),
				),
			),
			$this->nested( $data, array( 'data', 'errors' ) )
		);

		$not_a_string = $this->request(
			'GET',
			self::BASE,
			array(),
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'status'         => array( 'seasonal' ),
			)
		);
		$data         = $this->assert_invalid_param( $not_a_string, 'status', 'invalid_type' );
		$this->assertSame( array( 'status' ), array_keys( $this->array_value( $this->array_value( $data, 'data' ), 'errors' ) ) );

		$bad_patch = $this->request(
			'PATCH',
			self::BASE . '/' . $seasonal,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'status'         => 'never-registered',
			)
		);
		$data      = $this->assert_invalid_param( $bad_patch, 'status', 'not_registered' );
		$this->assertSame( 'not_registered', $this->nested( $data, array( 'data', 'errors', 'status', 0, 'code' ) ) );
		$this->assertSame( array( 'value' => 'never-registered' ), $this->nested( $data, array( 'data', 'errors', 'status', 0, 'params' ) ) );
	}

	public function test_single_plan_routes_reject_wildcard_and_list_extension_slugs(): void {
		wp_set_current_user( $this->admin_id );

		$id = $this->create_plan( 'Scoped' );

		foreach ( array( 'any', self::EXTENSION_SLUG . ',woocommerce-subscriptions-test' ) as $extension_slug ) {
			$this->assertSame( 400, $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => $extension_slug ) )->get_status() );
			$this->assertSame(
				400,
				$this->request(
					'PATCH',
					self::BASE . '/' . $id,
					array(
						'extension_slug' => $extension_slug,
						'name'           => 'Invalid scope',
					)
				)->get_status()
			);
			$this->assertSame( 400, $this->request( 'DELETE', self::BASE . '/' . $id, array(), $this->delete_query( $extension_slug ) )->get_status() );
		}

		$this->assertNotNull( Plans::get( $id ), 'A refused DELETE keeps the plan.' );
	}

	public function test_extension_slugs_outside_the_slug_format_are_refused_with_invalid_pattern(): void {
		wp_set_current_user( $this->admin_id );

		$id = $this->create_plan( 'Scoped' );

		foreach ( array( 'LITE', 'li te', ' ' . self::EXTENSION_SLUG . ' ', str_repeat( 'a', 65 ) ) as $extension_slug ) {
			$this->assert_invalid_param( $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => $extension_slug ) ), 'extension_slug', 'invalid_pattern', sprintf( 'GET item, "%s"', $extension_slug ) );
			$this->assert_invalid_param( $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => $extension_slug ) ), 'extension_slug', 'invalid_pattern', sprintf( 'GET list, "%s"', $extension_slug ) );
			// Inside a comma list, spaces next to a comma are list formatting, so only unpadded slugs are refused there.
			if ( trim( $extension_slug ) === $extension_slug ) {
				$this->assert_invalid_param( $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => self::EXTENSION_SLUG . ',' . $extension_slug . ',woocommerce-subscriptions-test' ) ), 'extension_slug', 'invalid_pattern', sprintf( 'GET list item, "%s"', $extension_slug ) );
			}
			$this->assert_invalid_param(
				$this->request(
					'POST',
					self::BASE,
					array(
						'extension_slug' => $extension_slug,
						'name'           => 'Invalid owner',
					)
				),
				'extension_slug',
				'invalid_pattern',
				sprintf( 'POST, "%s"', $extension_slug )
			);
			$this->assert_invalid_param(
				$this->request(
					'PATCH',
					self::BASE . '/' . $id,
					array(
						'extension_slug' => $extension_slug,
						'name'           => 'Invalid owner',
					)
				),
				'extension_slug',
				'invalid_pattern',
				sprintf( 'PATCH, "%s"', $extension_slug )
			);
			$this->assert_invalid_param( $this->request( 'DELETE', self::BASE . '/' . $id, array(), $this->delete_query( $extension_slug ) ), 'extension_slug', 'invalid_pattern', sprintf( 'DELETE, "%s"', $extension_slug ) );
		}

		$stored = Plans::get( $id );
		$this->assertNotNull( $stored );
		$this->assertSame( 'Scoped', $stored->get_name(), 'A refused PATCH or DELETE writes nothing.' );
	}

	public function test_get_item_answers_a_failed_plan_read_with_a_500(): void {
		wp_set_current_user( $this->admin_id );

		$id = $this->create_plan( 'Stored' );
		$this->fail_next_query( '/^\s*SELECT \* FROM \S*selling_plans WHERE id/' );

		$response = $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'woocommerce_subscriptions_engine_plan_read_failed', $this->response_data( $response )['code'] );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', (string) wp_json_encode( $response->get_data() ), 'Database details stay out of the response.' );
	}

	/**
	 * @dataProvider provide_failing_list_reads
	 *
	 * @param string $pattern Regex of the read to break.
	 */
	public function test_get_items_answers_a_failed_read_with_a_logged_500( string $pattern ): void {
		wp_set_current_user( $this->admin_id );
		$this->create_plan( 'Stored' );

		$errors  = array();
		$capture = static function ( $message, $level, $context ) use ( &$errors ) {
			if ( 'error' === $level && is_string( $message ) && is_array( $context ) && 'woocommerce-subscriptions-engine' === ( $context['source'] ?? null ) ) {
				$errors[] = $message;
			}
			return $message;
		};
		add_filter( 'woocommerce_logger_log_message', $capture, 10, 3 );
		$this->fail_next_query( $pattern );

		try {
			$response = $this->request( 'GET', self::BASE, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $capture, 10 );
		}

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'woocommerce_subscriptions_engine_plan_read_failed', $this->response_data( $response )['code'] );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', (string) wp_json_encode( $response->get_data() ), 'Database details stay out of the response.' );
		$this->assertNotEmpty( $errors, 'A failed read is logged.' );
		$this->assertStringContainsString( 'table_that_does_not_exist', $errors[0], 'The log carries the database error.' );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_failing_list_reads(): array {
		return array(
			'list'  => array( '/^\s*SELECT \* FROM \S*selling_plans\b.* LIMIT /s' ),
			'count' => array( '/^\s*SELECT COUNT\(\*\) FROM \S*selling_plans\b/' ),
		);
	}

	public function test_single_plan_routes_404_a_plan_of_another_extension_slug_or_an_unknown_id(): void {
		wp_set_current_user( $this->admin_id );

		$foreign_id = $this->create_plan( 'Foreign', 'woocommerce-subscriptions-test' );
		$unknown_id = $foreign_id + 1000;

		foreach ( array( $foreign_id, $unknown_id ) as $id ) {
			$get = $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );
			$this->assertSame( 404, $get->get_status() );
			$this->assertSame( 'woocommerce_subscriptions_engine_plan_not_found', $this->response_data( $get )['code'] );

			$patch = $this->request(
				'PATCH',
				self::BASE . '/' . $id,
				array(
					'extension_slug' => self::EXTENSION_SLUG,
					'name'           => 'Hijacked',
				)
			);
			$this->assertSame( 404, $patch->get_status() );
			$this->assertSame( 'woocommerce_subscriptions_engine_plan_not_found', $this->response_data( $patch )['code'] );

			$delete = $this->request( 'DELETE', self::BASE . '/' . $id, array(), $this->delete_query() );
			$this->assertSame( 404, $delete->get_status() );
			$this->assertSame( 'woocommerce_subscriptions_engine_plan_not_found', $this->response_data( $delete )['code'] );
		}

		$foreign = Plans::get( $foreign_id );
		$this->assertNotNull( $foreign );
		$this->assertSame( 'Foreign', $foreign->get_name(), 'A PATCH or DELETE under another slug writes nothing.' );

		$own = $this->request( 'GET', self::BASE . '/' . $foreign_id, array(), array( 'extension_slug' => 'woocommerce-subscriptions-test' ) );
		$this->assertSame( 200, $own->get_status(), 'The plan resolves under its own slug.' );
	}

	public function test_create_rejects_wildcard_and_list_extension_slugs(): void {
		wp_set_current_user( $this->admin_id );

		foreach ( array( 'any', self::EXTENSION_SLUG . ',woocommerce-subscriptions-test' ) as $extension_slug ) {
			$response = $this->request(
				'POST',
				self::BASE,
				array(
					'name'           => 'Invalid scope',
					'billing_policy' => array(
						'period'   => 'month',
						'interval' => 1,
					),
					'extension_slug' => $extension_slug,
				)
			);

			$this->assert_invalid_param( $response, 'extension_slug', 'invalid_value' );
		}

		$missing = $this->request( 'POST', self::BASE, array( 'name' => 'No scope' ) );
		$data    = $this->assert_invalid_param( $missing, 'extension_slug', 'required' );
		$this->assertSame( 'extension_slug: This field is required.', $this->nested( $data, array( 'data', 'params', 'extension_slug' ) ) );
	}

	public function test_create_validates_the_status_and_keeps_the_callback_out_of_the_schema(): void {
		wp_set_current_user( $this->admin_id );

		$created = $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Unregistered',
				'status'         => 'never-registered',
			)
		);
		$data    = $this->assert_invalid_param( $created, 'status', 'not_registered' );
		$this->assertSame( 'status: "never-registered" is not registered.', $this->nested( $data, array( 'data', 'params', 'status' ) ) );

		$schema = ( new PlansController() )->get_public_item_schema();
		$this->assertIsArray( $schema['properties']['status'] );
		$this->assertArrayNotHasKey( 'validate_callback', $schema['properties']['status'] );
		$this->assertArrayNotHasKey( 'arg_options', $schema['properties']['status'] );
	}

	public function test_create_surfaces_a_failed_insert_as_a_logged_create_error(): void {
		global $wpdb;

		wp_set_current_user( $this->admin_id );

		$break_plan_inserts = static function ( $query ) {
			if ( is_string( $query ) && 0 === stripos( ltrim( $query ), 'INSERT' ) && false !== strpos( $query, 'wc_selling_plans' ) ) {
				return 'INSERT INTO nonexistent_table_for_this_test (id) VALUES (1)';
			}

			return $query;
		};
		$errors             = array();
		$capture            = static function ( $message, $level, $context ) use ( &$errors ) {
			if ( 'error' === $level && is_string( $message ) && is_array( $context ) && 'woocommerce-subscriptions-engine' === ( $context['source'] ?? null ) ) {
				$errors[] = $message;
			}
			return $message;
		};
		add_filter( 'query', $break_plan_inserts );
		add_filter( 'woocommerce_logger_log_message', $capture, 10, 3 );
		$suppressed = $wpdb->suppress_errors( true );

		try {
			$response = $this->request(
				'POST',
				self::BASE,
				array(
					'extension_slug' => self::EXTENSION_SLUG,
					'name'           => 'Doomed insert',
				)
			);
		} finally {
			$wpdb->suppress_errors( $suppressed );
			remove_filter( 'query', $break_plan_inserts );
			remove_filter( 'woocommerce_logger_log_message', $capture, 10 );
		}

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'woocommerce_subscriptions_engine_plan_create_failed', $this->response_data( $response )['code'] );
		$this->assertStringNotContainsString( 'nonexistent_table_for_this_test', (string) wp_json_encode( $response->get_data() ), 'The database error never reaches the client.' );
		$this->assertNotEmpty( $errors, 'A failed write is logged.' );
		$this->assertStringContainsString( 'nonexistent_table_for_this_test', $errors[0], 'The log carries the database error.' );
	}

	public function test_update_surfaces_a_failed_write_as_an_error(): void {
		global $wpdb;

		wp_set_current_user( $this->admin_id );
		$id = $this->create_plan( 'Doomed to fail' );

		// Break UPDATEs against the plans table for this request so the write
		// errors at the database and the repository reports failure.
		$break_plan_updates = static function ( $query ) {
			if ( is_string( $query ) && 0 === stripos( ltrim( $query ), 'UPDATE' ) && false !== strpos( $query, 'wc_selling_plans' ) ) {
				return 'UPDATE nonexistent_table_for_this_test SET id = id';
			}

			return $query;
		};
		add_filter( 'query', $break_plan_updates );
		$suppressed = $wpdb->suppress_errors( true );

		try {
			$response = $this->request(
				'PATCH',
				self::BASE . '/' . $id,
				array(
					'extension_slug' => self::EXTENSION_SLUG,
					'name'           => 'New name',
				)
			);
		} finally {
			$wpdb->suppress_errors( $suppressed );
			remove_filter( 'query', $break_plan_updates );
		}

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'woocommerce_subscriptions_engine_plan_update_failed', $this->response_data( $response )['code'] );
		$this->assertStringNotContainsString( 'nonexistent_table_for_this_test', (string) wp_json_encode( $response->get_data() ), 'The database error never reaches the client.' );
	}

	public function test_archive_and_restore(): void {
		wp_set_current_user( $this->admin_id );

		$first = $this->create_plan( 'First' );

		$archived = $this->request(
			'PATCH',
			self::BASE . '/' . $first,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'status'         => PlanStatus::ARCHIVED,
			)
		);
		$this->assertSame( PlanStatus::ARCHIVED, $this->response_data( $archived )['status'] );

		$restored = $this->request(
			'PATCH',
			self::BASE . '/' . $first,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'status'         => PlanStatus::ACTIVE,
			)
		);
		$this->assertSame( PlanStatus::ACTIVE, $this->response_data( $restored )['status'] );
	}

	public function test_delete_without_force_answers_501_and_keeps_the_plan(): void {
		wp_set_current_user( $this->admin_id );
		$id = $this->create_plan( 'Kept' );

		$response = $this->request( 'DELETE', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );

		$this->assertSame( 501, $response->get_status() );
		$this->assertSame( 'rest_trash_not_supported', $this->response_data( $response )['code'] );
		$this->assertNotNull( Plans::get( $id ), 'DELETE without force keeps the plan.' );
	}

	public function test_delete_with_force_removes_the_plan_and_returns_it_as_previous(): void {
		wp_set_current_user( $this->admin_id );
		$id = $this->create_plan( 'Doomed' );
		Plans::add_meta( $id, self::EXTENSION_SLUG, 'note', 'one' );

		$before = $this->request( 'GET', self::BASE . '/' . $id, array(), array( 'extension_slug' => self::EXTENSION_SLUG ) );
		$this->assertSame( 200, $before->get_status() );

		$response = $this->request( 'DELETE', self::BASE . '/' . $id, array(), $this->delete_query() );

		$this->assertSame( 200, $response->get_status() );
		$data = $this->response_data( $response );
		$this->assertTrue( $data['deleted'] );
		$this->assertEquals( $this->response_data( $before ), $data['previous'], 'previous is the plan as GET returned it.' );
		$this->assertNull( Plans::get( $id ) );
		$this->assertSame( array(), Plans::get_meta( $id ) );

		$again = $this->request( 'DELETE', self::BASE . '/' . $id, array(), $this->delete_query() );
		$this->assertSame( 404, $again->get_status(), 'A deleted plan reads as missing.' );
	}

	public function test_delete_answers_a_failed_delete_with_a_logged_500(): void {
		wp_set_current_user( $this->admin_id );
		$id = $this->create_plan( 'Doomed to fail' );

		$errors  = array();
		$capture = static function ( $message, $level, $context ) use ( &$errors ) {
			if ( 'error' === $level && is_string( $message ) && is_array( $context ) && 'woocommerce-subscriptions-engine' === ( $context['source'] ?? null ) ) {
				$errors[] = $message;
			}
			return $message;
		};
		add_filter( 'woocommerce_logger_log_message', $capture, 10, 3 );
		$this->fail_next_query( '/^\s*DELETE p, m FROM \S*selling_plans\b/' );

		try {
			$response = $this->request( 'DELETE', self::BASE . '/' . $id, array(), $this->delete_query() );
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $capture, 10 );
		}

		$this->assertSame( 500, $response->get_status() );
		$data = $this->response_data( $response );
		$this->assertSame( 'woocommerce_subscriptions_engine_plan_delete_failed', $data['code'] );
		$this->assertSame( 'The plan could not be deleted.', $data['message'] );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', (string) wp_json_encode( $response->get_data() ), 'Database details stay out of the response.' );
		$this->assertNotEmpty( $errors, 'A failed delete is logged.' );
		$this->assertStringContainsString( 'table_that_does_not_exist', $errors[0], 'The log carries the database error.' );
		$this->assertNotNull( Plans::get( $id ), 'A failed delete keeps the plan.' );
	}

	public function test_delete_answers_a_failed_plan_read_with_a_500(): void {
		wp_set_current_user( $this->admin_id );
		$id = $this->create_plan( 'Stored' );
		$this->fail_next_query( '/^\s*SELECT \* FROM \S*selling_plans WHERE id/' );

		$response = $this->request( 'DELETE', self::BASE . '/' . $id, array(), $this->delete_query() );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'woocommerce_subscriptions_engine_plan_read_failed', $this->response_data( $response )['code'] );
		$this->assertNotNull( Plans::get( $id ), 'A failed read deletes nothing.' );
	}

	/**
	 * Query params of a forced DELETE.
	 *
	 * @param string $extension_slug Extension slug.
	 * @return array<string, string>
	 */
	private function delete_query( string $extension_slug = self::EXTENSION_SLUG ): array {
		return array(
			'extension_slug' => $extension_slug,
			'force'          => 'true',
		);
	}

	/**
	 * Assert a WordPress-shaped invalid param error: 400 `rest_invalid_param` with a
	 * message under `params[ $arg ]` and the error code under `details[ $arg ]`.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param string           $arg      Top-level arg.
	 * @param string           $code     Expected detail error code.
	 * @param string           $message  Failure message naming the case.
	 * @return array<array-key, mixed> The response data.
	 */
	private function assert_invalid_param( WP_REST_Response $response, string $arg, string $code, string $message = '' ): array {
		$this->assertSame( 400, $response->get_status(), $message );
		$data = $this->response_data( $response );
		$this->assertSame( 'rest_invalid_param', $data['code'] );
		$this->assertIsString( $this->nested( $data, array( 'data', 'params', $arg ) ) );
		$this->assertNotSame( '', $this->nested( $data, array( 'data', 'params', $arg ) ) );
		$this->assertSame( $code, $this->nested( $data, array( 'data', 'details', $arg, 'code' ) ), $message );

		return $data;
	}

	/**
	 * POST a valid plan that a validate_plan callback is expected to refuse.
	 */
	private function create_rejected_plan(): WP_REST_Response {
		return $this->request(
			'POST',
			self::BASE,
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'name'           => 'Rejected',
				'billing_policy' => array(
					'period'   => 'month',
					'interval' => 1,
				),
			)
		);
	}

	/**
	 * Create a basic plan and return its id.
	 *
	 * @param string $name           Plan name.
	 * @param string $extension_slug Extension slug.
	 * @return int Plan id.
	 */
	private function create_plan( string $name, string $extension_slug = self::EXTENSION_SLUG ): int {
		$response = $this->request(
			'POST',
			self::BASE,
			array(
				'name'           => $name,
				'billing_policy' => array(
					'period'   => 'month',
					'interval' => 1,
				),
				'extension_slug' => $extension_slug,
			)
		);

		$this->assertSame( 201, $response->get_status() );

		return $this->int_value( $this->response_data( $response ), 'id' );
	}

	/**
	 * Make a REST request with JSON-like params.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Route path.
	 * @param array<string, mixed> $body   Body params.
	 * @param array<string, mixed> $query  Query params.
	 */
	private function request( string $method, string $path, array $body = array(), array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $path );
		if ( ! empty( $body ) ) {
			$request->set_body_params( $body );
		}
		if ( ! empty( $query ) ) {
			$request->set_query_params( $query );
		}

		return rest_do_request( $request );
	}

	/**
	 * Get response data as an array.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<array-key, mixed>
	 */
	private function response_data( WP_REST_Response $response ): array {
		$data = $response->get_data();
		$this->assertIsArray( $data );

		return $data;
	}

	/**
	 * Get response item ids.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<int, int>
	 */
	private function response_ids( WP_REST_Response $response ): array {
		$ids = array();
		foreach ( $this->response_data( $response ) as $row ) {
			$this->assertIsArray( $row );
			$ids[] = $this->int_value( $row, 'id' );
		}

		return $ids;
	}

	/**
	 * Get a value at a key path, asserting each level is an array that has the key.
	 *
	 * @param array<array-key, mixed> $data Data.
	 * @param array<int, array-key>   $path Keys, outermost first.
	 * @return mixed
	 */
	private function nested( array $data, array $path ) {
		$value = $data;
		foreach ( $path as $key ) {
			$this->assertIsArray( $value );
			$this->assertArrayHasKey( $key, $value );
			$value = $value[ $key ];
		}

		return $value;
	}

	/**
	 * Get a nested array value.
	 *
	 * @param array<array-key, mixed> $data Data.
	 * @param array-key               $key  Key.
	 * @return array<array-key, mixed>
	 */
	private function array_value( array $data, $key ): array {
		$this->assertArrayHasKey( $key, $data );
		$value = $data[ $key ];
		$this->assertIsArray( $value );

		return $value;
	}

	/**
	 * Get an integer value.
	 *
	 * @param array<array-key, mixed> $data Data.
	 * @param array-key               $key  Key.
	 */
	private function int_value( array $data, $key ): int {
		$this->assertArrayHasKey( $key, $data );
		$value = $data[ $key ];
		if ( ! is_numeric( $value ) ) {
			$this->fail( 'Expected a numeric value.' );
		}

		return (int) $value;
	}
}
