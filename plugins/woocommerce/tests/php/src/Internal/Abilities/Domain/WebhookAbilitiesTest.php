<?php
/**
 * Webhook abilities tests.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AfterSaveContext;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Unit_Test_Case;

/**
 * Tests the webhook query, create, update and delete abilities through the registered abilities.
 */
class WebhookAbilitiesTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	private const URL = 'https://fulfil.example.com/hook';

	/**
	 * An administrator that every test acts as.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * URLs that got a request during the test.
	 *
	 * @var string[]
	 */
	private array $requests = array();

	/**
	 * Response code of the delivery URL.
	 *
	 * @var int
	 */
	private int $response_code = 200;

	/**
	 * Create the fixtures that no test changes beyond its own transaction.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Act as an administrator, and answer and record every HTTP request.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->isolate_extensible_abilities();
		wp_set_current_user( self::$administrator_id );

		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				unset( $response, $args );
				$this->requests[] = $url;
				return array( 'response' => array( 'code' => $this->response_code ) );
			},
			10,
			3
		);
	}

	/**
	 * @testdox Should create one active webhook with the topic and URL, and ping the URL once.
	 */
	public function test_creates_confirmed_webhook(): void {
		$result = $this->create( array( 'topic' => 'Order.Created' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'order.created', $result['webhook']['topic'] );
		$this->assertSame( self::URL, $result['webhook']['delivery_url'] );
		$this->assertSame( 'active', $result['webhook']['status'] );
		$this->assertArrayNotHasKey( 'ping_error', $result );
		$this->assertSame( array( self::URL ), $this->requests );

		$webhook = wc_get_webhook( $result['webhook']['id'] );
		$this->assertSame( self::$administrator_id, $webhook->get_user_id() );
		$this->assertSame( 'wp_api_v3', $webhook->get_api_version() );
		$this->assertSame( 50, strlen( $webhook->get_secret() ) );
		$this->assertFalse( $webhook->get_pending_delivery() );
		$this->assertContains( $webhook->get_id(), \WC_Data_Store::load( 'webhook' )->get_webhooks_ids( 'active' ) );
	}

	/**
	 * @testdox Should save nothing and name the topic and full URL until the create is confirmed.
	 */
	public function test_create_needs_confirmation(): void {
		$url    = self::URL . '?key=a%20b&x=1';
		$result = $this->create(
			array(
				'delivery_url'     => $url,
				'confirm_delivery' => false,
			)
		);

		$this->assert_error( 'woocommerce_ability_confirmation_required', 409, $result );
		$this->assertStringContainsString( $url, $result->get_error_message() );
		$this->assertStringContainsString( 'order.created', $result->get_error_message() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 0, $this->query()['total'] );
	}

	/**
	 * @testdox Should refuse $input on create with $code.
	 * @dataProvider provider_refused_values
	 *
	 * @param array  $input Input that is refused.
	 * @param string $code  Expected error code.
	 */
	public function test_create_refuses_value( array $input, string $code ): void {
		$this->assert_error( $code, 400, $this->create( $input ) );
		$this->assertSame( 0, $this->query()['total'] );
	}

	/**
	 * @testdox Should refuse $input on update with $code, and keep the webhook.
	 * @dataProvider provider_refused_values
	 *
	 * @param array  $input Input that is refused.
	 * @param string $code  Expected error code.
	 */
	public function test_update_refuses_value( array $input, string $code ): void {
		$webhook = $this->store_webhook();

		$this->assert_error( $code, 400, $this->update( $webhook, $input + array( 'confirm_delivery' => true ) ) );

		$stored = wc_get_webhook( $webhook->get_id() );
		$this->assertSame( $webhook->get_topic(), $stored->get_topic() );
		$this->assertSame( $webhook->get_delivery_url(), $stored->get_delivery_url() );
		$this->assertSame( $webhook->get_name(), $stored->get_name() );
	}

	/**
	 * Values that both write abilities refuse.
	 *
	 * @return array<string, array{0: array, 1: string}>
	 */
	public function provider_refused_values(): array {
		return array(
			'plain HTTP'          => array( array( 'delivery_url' => 'http://example.com/new' ), 'woocommerce_webhook_invalid_delivery_url' ),
			'another scheme'      => array( array( 'delivery_url' => 'ftp://example.com/new' ), 'woocommerce_webhook_invalid_delivery_url' ),
			'no URL'              => array( array( 'delivery_url' => 'example' ), 'woocommerce_webhook_invalid_delivery_url' ),
			'action topic'        => array( array( 'topic' => 'action.woocommerce_add_to_cart' ), 'woocommerce_webhook_topic_not_supported' ),
			'uppercase action'    => array( array( 'topic' => 'ACTION.woocommerce_add_to_cart' ), 'woocommerce_webhook_topic_not_supported' ),
			'topic without hooks' => array( array( 'topic' => 'order.published' ), 'woocommerce_webhook_invalid_topic' ),
			'name of only tags'   => array( array( 'name' => '<b></b>' ), 'woocommerce_webhook_invalid_name' ),
		);
	}

	/**
	 * @testdox Should save the webhook and report the reason when the ping fails.
	 */
	public function test_reports_failed_ping(): void {
		$this->response_code = 500;

		$result = $this->create();

		$this->assertStringContainsString( '500', $result['ping_error'] );
		$this->assertSame( 1, $this->query()['total'] );
	}

	/**
	 * @testdox Should ping only after the save is final, and never when the save is rolled back.
	 */
	public function test_pings_after_commit_only(): void {
		$requests_during_save = null;
		$refuse               = false;
		$this->enable_extensible_abilities(
			function () use ( &$requests_during_save, &$refuse ): void {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'webhook',
						'namespace' => 'webhook-test',
						'callback'  => function ( AfterSaveContext $context ) use ( &$requests_during_save, &$refuse ) {
							unset( $context );
							$requests_during_save = count( $this->requests );
							return $refuse ? new \WP_Error( 'refused', 'Refused.' ) : null;
						},
					)
				);
			}
		);
		$webhook = $this->store_webhook();
		$input   = array(
			'delivery_url'     => 'https://example.com/new',
			'confirm_delivery' => true,
		);

		$refuse = true;
		$this->assertWPError( $this->update( $webhook, $input ) );
		$this->assertSame( array(), $this->requests, 'A rolled-back URL gets no request.' );
		$this->assertSame( self::URL, wc_get_webhook( $webhook->get_id() )->get_delivery_url() );
		$this->assertWPError( $this->create() );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array( $webhook->get_id() ), \WC_Data_Store::load( 'webhook' )->get_webhooks_ids() );

		$refuse = false;
		$this->assertIsArray( $this->update( $webhook, $input ) );
		$this->assertSame( 0, $requests_during_save );
		$this->assertSame( array( 'https://example.com/new' ), $this->requests );
	}

	/**
	 * @testdox Should pause a webhook without confirmation or ping, and return the status it had.
	 */
	public function test_pauses_webhook(): void {
		$webhook = $this->store_webhook();

		$result = $this->update( $webhook, array( 'status' => 'paused' ) );

		$this->assertSame( 'paused', $result['webhook']['status'] );
		$this->assertSame( array( 'status' => 'active' ), (array) $result['previous'] );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * @testdox Should reactivate a disabled webhook with a new URL and keep its failure count until a delivery succeeds.
	 */
	public function test_repaired_webhook_keeps_failure_count(): void {
		$webhook = $this->store_webhook(
			array(
				'status'        => 'disabled',
				'failure_count' => 6,
			)
		);

		$result = $this->update(
			$webhook,
			array(
				'delivery_url'     => 'https://example.com/repaired',
				'status'           => 'active',
				'confirm_delivery' => true,
			)
		);

		$this->assertSame( 'active', $result['webhook']['status'] );
		$this->assertArrayNotHasKey( 'ping_error', $result );
		$this->assertSame( 6, $result['webhook']['failure_count'] );
	}

	/**
	 * @testdox Should not mix up a search text that ends in an ID with the IDs to include.
	 */
	public function test_search_with_comma_keeps_own_results(): void {
		$first  = $this->store_webhook()->get_id();
		$second = $this->store_webhook()->get_id();

		$no_match = $this->query(
			array(
				'search'  => 'Fulfilment,' . $first,
				'include' => array( $second ),
			)
		);
		$matches  = $this->query(
			array(
				'search'  => 'Fulfilment',
				'include' => array( $first, $second ),
			)
		);

		$this->assertSame( 0, $no_match['total'] );
		$this->assertSame( 2, $matches['total'] );
	}

	/**
	 * @testdox Should ask for confirmation when the $field changes, and change nothing until then.
	 * @testWith ["topic", "product.updated"]
	 *           ["delivery_url", "https://example.com/new"]
	 *
	 * @param string $field Changed field.
	 * @param string $value New value.
	 */
	public function test_update_needs_confirmation( string $field, string $value ): void {
		$webhook = $this->store_webhook();

		$result = $this->update( $webhook, array( $field => $value ) );

		$this->assert_error( 'woocommerce_ability_confirmation_required', 409, $result );
		$expected = array(
			'topic'        => 'order.created',
			'delivery_url' => self::URL,
		);

		$expected[ $field ] = $value;
		$this->assertSame( $expected, array_intersect_key( $result->get_error_data(), $expected ) );
		$this->assertSame( self::URL, wc_get_webhook( $webhook->get_id() )->get_delivery_url() );
		$this->assertSame( 'order.created', wc_get_webhook( $webhook->get_id() )->get_topic() );
	}

	/**
	 * @testdox Should restore the webhook when previous is sent back.
	 */
	public function test_previous_restores_webhook(): void {
		$webhook = $this->store_webhook();

		$result = $this->update(
			$webhook,
			array(
				'name'             => 'New',
				'topic'            => 'product.updated',
				'delivery_url'     => 'https://example.com/new',
				'status'           => 'paused',
				'confirm_delivery' => true,
			)
		);
		$this->assertSame( 'https://example.com/new', $result['webhook']['delivery_url'] );
		$undone = $this->update( $webhook, (array) $result['previous'] + array( 'confirm_delivery' => true ) );

		$this->assertSame( 'Fulfilment', $undone['webhook']['name'] );
		$this->assertSame( 'order.created', $undone['webhook']['topic'] );
		$this->assertSame( self::URL, $undone['webhook']['delivery_url'] );
		$this->assertSame( 'active', $undone['webhook']['status'] );
	}

	/**
	 * @testdox Should accept a stored HTTP URL and action topic unchanged, but leave them out of previous when they are replaced.
	 */
	public function test_values_only_the_settings_accept(): void {
		$stored  = array(
			'topic'        => 'action.woocommerce_add_to_cart',
			'delivery_url' => 'http://example.com/old',
		);
		$webhook = $this->store_webhook( $stored );

		$result = $this->update( $webhook, $stored + array( 'name' => 'New' ) );
		$this->assertSame( 'New', $result['webhook']['name'] );
		$this->assertSame( $stored['topic'], $result['webhook']['topic'] );
		$this->assertSame( $stored['delivery_url'], $result['webhook']['delivery_url'] );

		$result = $this->update(
			$webhook,
			array(
				'topic'            => 'order.created',
				'delivery_url'     => self::URL,
				'confirm_delivery' => true,
			)
		);
		$this->assertSame( array(), (array) $result['previous'] );
	}

	/**
	 * @testdox Should make the caller the author only when the delivery URL changes.
	 */
	public function test_url_change_changes_author(): void {
		$author  = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$webhook = $this->store_webhook( array( 'user_id' => $author ) );

		$this->update( $webhook, array( 'name' => 'New' ) );
		$this->assertSame( $author, wc_get_webhook( $webhook->get_id() )->get_user_id() );

		$this->update(
			$webhook,
			array(
				'delivery_url'     => 'https://example.com/new',
				'confirm_delivery' => true,
			)
		);
		$this->assertSame( self::$administrator_id, wc_get_webhook( $webhook->get_id() )->get_user_id() );
	}

	/**
	 * @testdox Should refuse an update without a field to change.
	 */
	public function test_update_needs_a_field(): void {
		$this->assert_error( 'woocommerce_ability_no_fields', 400, $this->update( $this->store_webhook(), array( 'confirm_delivery' => true ) ) );
	}

	/**
	 * @testdox Should never return the secret.
	 */
	public function test_never_returns_secret(): void {
		$secret  = 'top-secret-value';
		$created = $this->create( array( 'secret' => $secret ) );
		$id      = $created['webhook']['id'];
		$this->assertSame( $secret, wc_get_webhook( $id )->get_secret() );

		$updated = $this->execute(
			'webhook-update',
			array(
				'id'     => $id,
				'secret' => 'top-secret-value-2',
			)
		);
		$this->assertSame( 'top-secret-value-2', wc_get_webhook( $id )->get_secret() );
		$queried = $this->query();
		$deleted = $this->execute( 'webhook-delete', array( 'id' => $id ) );

		$this->assertStringNotContainsString( $secret, (string) wp_json_encode( array( $created, $updated, $queried, $deleted ) ) );
	}

	/**
	 * @testdox Should list webhooks newest first, with paging, a total and the failure count.
	 */
	public function test_lists_webhooks(): void {
		$old = $this->store_webhook( array( 'failure_count' => 3 ) );
		$new = $this->store_webhook( array( 'status' => 'disabled' ) );

		$first  = $this->query( array( 'per_page' => 1 ) );
		$second = $this->query(
			array(
				'per_page' => 1,
				'page'     => 2,
			)
		);

		$this->assertSame( array( $new->get_id() ), wp_list_pluck( $first['webhooks'], 'id' ) );
		$this->assertSame( 2, $first['total'] );
		$this->assertSame( 2, $first['total_pages'] );
		$this->assertSame( array( $old->get_id() ), wp_list_pluck( $second['webhooks'], 'id' ) );
		$this->assertSame( 3, $second['webhooks'][0]['failure_count'] );
	}

	/**
	 * @testdox Should filter by ID, status and name, and keep a status apart from a search for the same word.
	 */
	public function test_filters_webhooks(): void {
		$paused = $this->store_webhook( array( 'status' => 'paused' ) );
		$named  = $this->store_webhook( array( 'name' => 'Not paused' ) );

		$ids = fn( array $input ): array => wp_list_pluck( $this->query( $input )['webhooks'], 'id' );

		$this->assertSame( array( $paused->get_id() ), $ids( array( 'status' => 'paused' ) ) );
		$this->assertSame( array( $named->get_id() ), $ids( array( 'search' => 'paused' ) ) );
		$this->assertSame( array( $paused->get_id() ), $ids( array( 'include' => array( $paused->get_id() ) ) ) );
		$this->assertCount( 2, $ids( array( 'include' => array() ) ) );
	}

	/**
	 * @testdox Should delete a webhook for good, return it, and report not found on a repeat.
	 */
	public function test_deletes_webhook(): void {
		$webhook = $this->store_webhook();
		$input   = array( 'id' => $webhook->get_id() );

		$result = $this->execute( 'webhook-delete', $input );

		$this->assertSame( $webhook->get_id(), $result['webhook']['id'] );
		$this->assertSame( self::URL, $result['webhook']['delivery_url'] );
		$this->assertNull( wc_get_webhook( $webhook->get_id() ) );
		$this->assertSame( array(), \WC_Data_Store::load( 'webhook' )->get_webhooks_ids() );
		$this->assert_error( 'woocommerce_webhook_not_found', 404, $this->execute( 'webhook-delete', $input ) );
	}

	/**
	 * @testdox Should report a failed delete when the webhook is still stored.
	 */
	public function test_reports_failed_delete(): void {
		$webhook = $this->store_webhook();
		add_filter(
			'query',
			static function ( $query ) {
				return 0 === strpos( $query, 'DELETE' ) && false !== strpos( $query, 'wc_webhooks' ) ? 'SELECT 1' : $query;
			}
		);

		$this->assert_error( 'woocommerce_webhook_delete_failed', 500, $this->execute( 'webhook-delete', array( 'id' => $webhook->get_id() ) ) );
		$this->assertNotNull( wc_get_webhook( $webhook->get_id() ) );
	}

	/**
	 * @testdox Should allow a shop manager and refuse a customer.
	 */
	public function test_permissions(): void {
		$id     = $this->store_webhook()->get_id();
		$inputs = array(
			'webhooks-query' => array(),
			'webhook-create' => array(
				'topic'        => 'order.created',
				'delivery_url' => self::URL,
			),
			'webhook-update' => array(
				'id'     => $id,
				'status' => 'paused',
			),
			'webhook-delete' => array( 'id' => $id ),
		);

		foreach ( array(
			'shop_manager' => true,
			'customer'     => false,
		) as $role => $allowed ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			foreach ( $inputs as $name => $input ) {
				$this->assertSame( $allowed, wp_get_ability( 'woocommerce/' . $name )->check_permissions( $input ), "{$role} on {$name}" );
			}
		}
	}

	/**
	 * Run an ability.
	 *
	 * @param string $name  Ability name without its namespace.
	 * @param array  $input Ability input.
	 * @return array|\WP_Error
	 */
	private function execute( string $name, array $input ) {
		return wp_get_ability( 'woocommerce/' . $name )->execute( $input );
	}

	/**
	 * Create a webhook through the ability, confirmed unless the input says otherwise.
	 *
	 * @param array $input Input that replaces the defaults.
	 * @return array|\WP_Error
	 */
	private function create( array $input = array() ) {
		$defaults = array(
			'topic'            => 'order.created',
			'delivery_url'     => self::URL,
			'confirm_delivery' => true,
		);
		return $this->execute( 'webhook-create', array_merge( $defaults, $input ) );
	}

	/**
	 * Change a webhook through the ability.
	 *
	 * @param \WC_Webhook $webhook Webhook to change.
	 * @param array       $input   Fields to send.
	 * @return array|\WP_Error
	 */
	private function update( \WC_Webhook $webhook, array $input ) {
		return $this->execute( 'webhook-update', array( 'id' => $webhook->get_id() ) + $input );
	}

	/**
	 * List webhooks through the ability.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	private function query( array $input = array() ): array {
		return $this->execute( 'webhooks-query', $input );
	}

	/**
	 * Store a webhook that already got its ping.
	 *
	 * @param array $props Props that replace the defaults.
	 * @return \WC_Webhook
	 */
	private function store_webhook( array $props = array() ): \WC_Webhook {
		$webhook = new \WC_Webhook();
		$webhook->set_props(
			array_merge(
				array(
					'name'             => 'Fulfilment',
					'status'           => 'active',
					'topic'            => 'order.created',
					'delivery_url'     => self::URL,
					'user_id'          => self::$administrator_id,
					'pending_delivery' => false,
				),
				$props
			)
		);
		$webhook->save();
		return $webhook;
	}

	/**
	 * Assert that an ability returned an error.
	 *
	 * @param string $code   Expected error code.
	 * @param int    $status Expected HTTP status.
	 * @param mixed  $result Ability result.
	 */
	private function assert_error( string $code, int $status, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
	}
}
