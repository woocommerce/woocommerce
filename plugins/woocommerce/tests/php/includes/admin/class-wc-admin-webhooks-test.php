<?php
/**
 * Tests for the webhook settings form.
 *
 * @package WooCommerce\Tests\Admin
 */

declare( strict_types = 1 );

/**
 * Tests for WC_Admin_Webhooks.
 */
class WC_Admin_Webhooks_Test extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var WC_Admin_Webhooks
	 */
	private $sut;

	/**
	 * Set up the webhook editor and sign in as a store administrator.
	 */
	public function setUp(): void {
		parent::setUp();
		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-webhooks.php';
		$this->sut = new WC_Admin_Webhooks();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * @testdox An invalid topic prevents creation, and an active webhook requires a topic.
	 * @testWith ["active", "action", "invalid_action"]
	 *           ["active", "", ""]
	 *           ["disabled", "order", ""]
	 * @param string $status Status selected in the form.
	 * @param string $topic Topic selected in the form.
	 * @param string $action_event Custom action entered in the form.
	 */
	public function test_webhook_creation_rejects_invalid_topic( string $status, string $topic, string $action_event ): void {
		$data_store = WC_Data_Store::load( 'webhook' );
		$before     = $data_store->get_webhooks_ids();

		$query = $this->submit_form(
			array(
				'webhook_status'       => $status,
				'webhook_topic'        => $topic,
				'webhook_action_event' => $action_event,
			)
		);

		$this->assertArrayHasKey( 'error', $query, 'The editor should show a validation error.' );
		$this->assertSame( 'Webhook topic unknown. Please select a valid topic.', $query['error'] );
		$this->assertSame( '0', $query['edit-webhook'], 'The editor should return to the new webhook form.' );
		$this->assertSame( $before, $data_store->get_webhooks_ids(), 'The invalid submission should create no webhook.' );
	}

	/**
	 * @testdox A rejected topic leaves the saved webhook settings intact.
	 */
	public function test_invalid_topic_does_not_update_webhook(): void {
		$webhook = new WC_Webhook();
		$webhook->set_name( 'Original webhook' );
		$webhook->set_status( 'disabled' );
		$webhook->set_topic( 'order.created' );
		$webhook->set_delivery_url( 'https://example.com/original' );
		$webhook->save();
		$save_actions = did_action( 'woocommerce_webhook_options_save' );

		$query = $this->submit_form(
			array(
				'webhook_id'           => $webhook->get_id(),
				'webhook_name'         => 'Changed webhook',
				'webhook_status'       => 'active',
				'webhook_topic'        => 'order.unknown',
				'webhook_delivery_url' => 'https://example.com/changed',
			)
		);

		$saved = new WC_Webhook( $webhook->get_id() );
		$this->assertArrayHasKey( 'error', $query, 'The editor should show a validation error.' );
		$this->assertSame( (string) $webhook->get_id(), $query['edit-webhook'] );
		$this->assertSame( $webhook->get_name(), $saved->get_name() );
		$this->assertSame( $webhook->get_status(), $saved->get_status() );
		$this->assertSame( $webhook->get_topic(), $saved->get_topic() );
		$this->assertSame( $webhook->get_delivery_url(), $saved->get_delivery_url() );
		$this->assertSame( $save_actions, did_action( 'woocommerce_webhook_options_save' ) );
	}

	/**
	 * @testdox An inactive webhook can still be saved with a valid topic or no topic.
	 * @testWith ["", "", ""]
	 *           ["order.created", "", "order.created"]
	 *           ["action", "woocommerce_test_event", "action.woocommerce_test_event"]
	 * @param string $topic Topic selected in the form.
	 * @param string $action_event Custom action entered in the form.
	 * @param string $saved_topic Expected stored topic.
	 */
	public function test_valid_disabled_webhook_can_be_saved( string $topic, string $action_event, string $saved_topic ): void {
		$query = $this->submit_form(
			array(
				'webhook_status'       => 'disabled',
				'webhook_topic'        => $topic,
				'webhook_action_event' => $action_event,
			)
		);

		$this->assertSame( '1', $query['updated'] );
		$this->assertGreaterThan( 0, (int) $query['edit-webhook'] );
		$saved = new WC_Webhook( (int) $query['edit-webhook'] );
		$this->assertSame( 'disabled', $saved->get_status() );
		$this->assertSame( $saved_topic, $saved->get_topic() );
	}

	/**
	 * @testdox Valid extension topics remain selected in the editor and can be saved.
	 * @testWith ["order.status_changed"]
	 *           ["subscription.created"]
	 * @param string $topic Extension topic.
	 */
	public function test_extension_topic_can_be_edited( string $topic ): void {
		add_filter(
			'woocommerce_valid_webhook_events',
			static function ( $events ) {
				$events[] = 'status_changed';
				return $events;
			}
		);
		add_filter(
			'woocommerce_valid_webhook_resources',
			static function ( $resources ) {
				$resources[] = 'subscription';
				return $resources;
			}
		);
		$webhook = new WC_Webhook();
		$webhook->set_topic( $topic );
		$webhook->set_status( 'paused' );
		$webhook->save();

		ob_start();
		include WC_ABSPATH . 'includes/admin/settings/views/html-webhooks-edit.php';
		$html = ob_get_clean();
		$this->assertStringContainsString( '<option value="' . $topic . '"  selected=\'selected\'>' . $topic . '</option>', $html, 'The saved extension topic should remain selected and use its ID as its label.' );

		$query = $this->submit_form(
			array(
				'webhook_id'     => $webhook->get_id(),
				'webhook_topic'  => $topic,
				'webhook_status' => 'paused',
				'webhook_name'   => 'Updated extension webhook',
			)
		);
		$this->assertSame( '1', $query['updated'] );
		$saved = new WC_Webhook( $webhook->get_id() );
		$this->assertSame( $topic, $saved->get_topic() );
		$this->assertSame( 'Updated extension webhook', $saved->get_name() );
	}

	/**
	 * @testdox The editor preserves supplied labels and excludes invalid or unsaved topics.
	 * @testWith ["order.created", true, "order.created", "Custom label"]
	 *           ["order.unknown", true, "order.unknown", null]
	 *           ["order.created", false, "order.created", null]
	 *           ["action.woocommerce_test_event", true, "action", "Action"]
	 * @param string      $topic Stored topic.
	 * @param bool        $saved Whether the webhook has been saved.
	 * @param string      $option Option to inspect.
	 * @param string|null $label Expected label, or null when the option should be absent.
	 */
	public function test_topic_dropdown_preserves_existing_options( string $topic, bool $saved, string $option, ?string $label ): void {
		add_filter(
			'woocommerce_webhook_topics',
			static function ( $topics ) {
				unset( $topics['order.created'] );
				return $topics;
			}
		);
		if ( null !== $label && 'order.created' === $topic ) {
			add_filter(
				'woocommerce_webhook_topics',
				static function ( $topics ) {
					$topics['order.created'] = 'Custom label';
					return $topics;
				}
			);
		}
		$webhook = new WC_Webhook();
		$webhook->set_topic( $topic );
		if ( $saved ) {
			$webhook->save();
		}
		ob_start();
		include WC_ABSPATH . 'includes/admin/settings/views/html-webhooks-edit.php';
		$html = ob_get_clean();
		if ( null === $label ) {
			$this->assertStringNotContainsString( '<option value="' . $option . '"', $html );
		} else {
			$this->assertStringContainsString( '<option value="' . $option . '"  selected=\'selected\'>' . $label . '</option>', $html );
		}
	}

	/**
	 * Submit the settings form and read the query parameters from its redirect.
	 *
	 * @param array $fields Submitted form fields.
	 * @return array Query parameters from the redirect.
	 */
	private function submit_form( array $fields ): array {
		// phpcs:disable WordPress.Security.NonceVerification -- Set up and restore a simulated form request.
		$original_get     = $_GET;
		$original_post    = $_POST;
		$original_request = $_REQUEST;
		$original_screen  = get_current_screen();
		$redirect_url     = null;
		$capture_redirect = static function ( $url ) use ( &$redirect_url ) {
			$redirect_url = $url;
			throw new RuntimeException( 'Intercepted webhook editor redirect.' );
		};

		set_current_screen( 'woocommerce_page_wc-settings' );
		$_GET     = array(
			'page'    => 'wc-settings',
			'tab'     => 'advanced',
			'section' => 'webhooks',
		);
		$_POST    = $fields + array(
			'save'       => '',
			'webhook_id' => 0,
			'_wpnonce'   => wp_create_nonce( 'woocommerce-settings' ),
		);
		$_REQUEST = $_POST + $_GET;
		add_filter( 'wp_redirect', $capture_redirect );

		try {
			$this->sut->actions();
		} catch ( RuntimeException $e ) {
			if ( null === $redirect_url ) {
				throw $e;
			}
		} finally {
			remove_filter( 'wp_redirect', $capture_redirect );
			$_GET     = $original_get;
			$_POST    = $original_post;
			$_REQUEST = $original_request;
			set_current_screen( $original_screen ?? 'front' );
		}
		// phpcs:enable WordPress.Security.NonceVerification

		$this->assertNotNull( $redirect_url, 'The editor should redirect after submission.' );
		parse_str( wp_parse_url( $redirect_url, PHP_URL_QUERY ), $query );
		return $query;
	}
	/**
	 * Clear the submitted form after each test.
	 */
	public function tearDown(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	/**
	 * @testdox Bulk actions save each supported webhook status.
	 * @testWith ["disabled", "active"]
	 *           ["active", "disabled"]
	 *           ["active", "paused"]
	 *
	 * @param string $initial_status Initial webhook status.
	 * @param string $new_status     Status selected in the bulk action.
	 */
	public function test_bulk_update_status( string $initial_status, string $new_status ): void {
		$webhook = $this->create_webhook( $initial_status );

		$updated = WC_Admin_Webhooks::bulk_update_status( array( $webhook->get_id() ), $new_status );

		$this->assertSame( 1, $updated, 'One webhook should be updated.' );
		$this->assertSame( $new_status, wc_get_webhook( $webhook->get_id() )->get_status(), 'The selected status should be saved.' );
	}

	/**
	 * @testdox Bulk status changes skip duplicate, missing, and already updated webhooks.
	 */
	public function test_bulk_update_status_only_counts_changed_webhooks(): void {
		$webhook   = $this->create_webhook( 'disabled' );
		$unchanged = $this->create_webhook( 'paused' );

		$updated = WC_Admin_Webhooks::bulk_update_status( array( $webhook->get_id(), $webhook->get_id(), 0, 99999999, $unchanged->get_id() ), 'paused' );

		$this->assertSame( 1, $updated, 'Only the webhook with a changed status should be counted.' );
		$this->assertSame( 'paused', wc_get_webhook( $webhook->get_id() )->get_status(), 'The changed webhook should be paused.' );
	}

	/**
	 * @testdox Bulk status changes reject unsupported statuses without changing webhooks.
	 */
	public function test_bulk_update_status_rejects_unknown_status(): void {
		$webhook = $this->create_webhook( 'active' );

		$updated = WC_Admin_Webhooks::bulk_update_status( array( $webhook->get_id() ), 'unknown' );

		$this->assertSame( 0, $updated, 'No webhook should be updated for an unsupported status.' );
		$this->assertSame( 'active', wc_get_webhook( $webhook->get_id() )->get_status(), 'The webhook should retain its status.' );
	}

	/**
	 * @testdox Bulk activation preserves the normal ping verification lifecycle.
	 * @testWith [200, false]
	 *           [500, true]
	 *           [0, true]
	 *
	 * @param int  $response_code    Ping response code, or zero for a connection error.
	 * @param bool $pending_delivery Expected pending delivery state.
	 */
	public function test_bulk_activate_preserves_ping_verification( int $response_code, bool $pending_delivery ): void {
		$pending       = $this->create_webhook( 'disabled', true );
		$verified      = $this->create_webhook( 'paused' );
		$captured_args = array();

		add_filter(
			'pre_http_request',
			static function ( $response, $parsed_args ) use ( &$captured_args, $response_code ) {
				$captured_args[] = $parsed_args;

				return $response_code ? array(
					'response' => array( 'code' => $response_code ),
					'body'     => '',
				) : new WP_Error( 'http_request_failed', 'Connection refused.' );
			},
			10,
			2
		);

		$updated = WC_Admin_Webhooks::bulk_update_status( array( $pending->get_id(), $verified->get_id() ), 'active' );

		$this->assertSame( 2, $updated, 'Both webhook statuses should be updated.' );
		$this->assertSame( 'active', wc_get_webhook( $pending->get_id() )->get_status(), 'The pending webhook should be active.' );
		$this->assertSame( 'active', wc_get_webhook( $verified->get_id() )->get_status(), 'The verified webhook should be active.' );
		$this->assertSame(
			$pending_delivery,
			wc_get_webhook( $pending->get_id() )->get_pending_delivery(),
			'Only a successful ping should clear pending delivery.'
		);
		$this->assertFalse( wc_get_webhook( $verified->get_id() )->get_pending_delivery(), 'The verified webhook should remain verified.' );
		$this->assertCount( 1, $captured_args, 'Only the pending webhook should be pinged.' );
		$this->assertTrue( $captured_args[0]['blocking'], 'Bulk activation should preserve the default HTTP arguments.' );
	}

	/**
	 * @testdox Bulk update notices only report changed webhooks.
	 * @testWith [0, []]
	 *           [1, ["1 webhook updated."]]
	 *           [2, ["2 webhooks updated."]]
	 *
	 * @param int   $updated  Number of changed webhooks.
	 * @param array $expected Expected notices.
	 */
	public function test_bulk_update_notices( int $updated, array $expected ): void {
		$messages = new ReflectionProperty( WC_Admin_Settings::class, 'messages' );
		$messages->setAccessible( true );
		$original_messages = $messages->getValue();
		$messages->setValue( null, array() );
		$_GET = array( 'bulk_updated' => $updated );

		try {
			WC_Admin_Webhooks::notices();

			$this->assertSame( $expected, $messages->getValue(), 'Only positive update counts should produce a success notice.' );
		} finally {
			$messages->setValue( null, $original_messages );
		}
	}

	/**
	 * @testdox Bulk actions preserve the status filter when redirecting.
	 * @testWith ["activate", "disabled", "active", "bulk_updated"]
	 *           ["disable", "active", "disabled", "bulk_updated"]
	 *           ["pause", "active", "paused", "bulk_updated"]
	 *           ["delete", "paused", "", "deleted"]
	 *
	 * @param string $action         Selected action.
	 * @param string $initial_status Initial webhook status.
	 * @param string $new_status     Expected status, or empty for deletion.
	 * @param string $count_key      Redirect count parameter.
	 */
	public function test_process_bulk_action( string $action, string $initial_status, string $new_status, string $count_key ): void {
		$webhook = $this->create_webhook( $initial_status );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$_GET     = array( 'status' => $initial_status );
		$_REQUEST = array(
			'action'   => $action,
			'webhook'  => array( $webhook->get_id() ),
			'_wpnonce' => wp_create_nonce( 'woocommerce-settings' ),
		);
		$sut      = new WC_Admin_Webhooks_Table_List();
		$redirect = $this->capture_redirect(
			static function () use ( $sut ) {
				$sut->process_bulk_action();
			}
		);

		$this->assertSame( wp_parse_url( admin_url( 'admin.php' ), PHP_URL_PATH ), wp_parse_url( $redirect, PHP_URL_PATH ), 'The redirect should use the admin path.' );
		parse_str( wp_parse_url( $redirect, PHP_URL_QUERY ), $query );
		$this->assertSame(
			array(
				'page'     => 'wc-settings',
				'tab'      => 'advanced',
				'section'  => 'webhooks',
				'status'   => $initial_status,
				$count_key => '1',
			),
			$query,
			'The redirect should preserve the status filter and report the changed count.'
		);

		if ( $new_status ) {
			$this->assertSame( $new_status, wc_get_webhook( $webhook->get_id() )->get_status(), 'The requested status should be saved.' );
		} else {
			$this->assertNull( wc_get_webhook( $webhook->get_id() ), 'The selected webhook should be deleted.' );
		}
	}

	/**
	 * @testdox Bulk status changes drop the status filter and the count when neither applies.
	 */
	public function test_process_bulk_action_without_filter_or_changes(): void {
		$webhook = $this->create_webhook( 'paused' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$_GET     = array();
		$_REQUEST = array(
			'action'   => 'pause',
			'webhook'  => array( $webhook->get_id() ),
			'_wpnonce' => wp_create_nonce( 'woocommerce-settings' ),
		);

		$sut      = new WC_Admin_Webhooks_Table_List();
		$redirect = $this->capture_redirect(
			static function () use ( $sut ) {
				$sut->process_bulk_action();
			}
		);

		parse_str( wp_parse_url( $redirect, PHP_URL_QUERY ), $query );
		$this->assertSame(
			array(
				'page'    => 'wc-settings',
				'tab'     => 'advanced',
				'section' => 'webhooks',
			),
			$query,
			'A bulk action that changes nothing should add neither a status filter nor a count.'
		);
	}

	/**
	 * @testdox Deleting webhooks without a status filter omits the status parameter.
	 */
	public function test_bulk_delete_without_status_filter(): void {
		$webhook = $this->create_webhook( 'paused' );
		$_GET    = array();

		$redirect = $this->capture_redirect(
			static function () use ( $webhook ) {
				WC_Admin_Webhooks::bulk_delete( array( $webhook->get_id() ) );
			}
		);

		parse_str( wp_parse_url( $redirect, PHP_URL_QUERY ), $query );
		$this->assertSame(
			array(
				'page'    => 'wc-settings',
				'tab'     => 'advanced',
				'section' => 'webhooks',
				'deleted' => '1',
			),
			$query,
			'An unfiltered delete should not add an empty status filter.'
		);
	}

	/**
	 * @testdox Saving the webhook form untouched keeps the author and the delivery URL, however the stored URL is spelled.
	 *
	 * @testWith ["https://example.com/hook?a=1&b=2"]
	 *           ["https://example.com/hook?a=1&amp;b=2"]
	 *           ["https://example.com/hook?a=1&amp;amp;b=2"]
	 *           ["https://example.com/hook?a=1&quot;b=2"]
	 *           ["https://example.com/hook?a=1&#32;b=2"]
	 *
	 * @param string $stored_url The delivery URL stored for the webhook.
	 */
	public function test_untouched_form_save_keeps_author_and_delivery_url( string $stored_url ): void {
		$shop_manager_id = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$webhook_id      = $this->create_webhook_owned_by( $shop_manager_id, $stored_url );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->submit_webhook_form( $webhook_id, $this->get_displayed_delivery_url( $webhook_id ) );

		$webhook = wc_get_webhook( $webhook_id );
		$this->assertSame( $shop_manager_id, $webhook->get_user_id(), 'An untouched save should keep the author.' );
		$this->assertSame( $stored_url, $webhook->get_delivery_url(), 'An untouched save should keep the stored delivery URL.' );
	}

	/**
	 * @testdox Saving the webhook form with a different delivery URL makes the editor the author.
	 *
	 * @testWith ["https://example.com/other-hook"]
	 *           ["https://example.com/hook?a=1&b=2"]
	 *
	 * @param string $submitted_url The delivery URL the form submits.
	 */
	public function test_form_save_with_a_new_delivery_url_makes_the_editor_the_author( string $submitted_url ): void {
		$shop_manager_id = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$admin_id        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$webhook_id      = $this->create_webhook_owned_by( $shop_manager_id, 'https://example.com/hook?a=1&amp;b=2' );

		wp_set_current_user( $admin_id );
		$this->submit_webhook_form( $webhook_id, $submitted_url );

		$webhook = wc_get_webhook( $webhook_id );
		$this->assertSame( $admin_id, $webhook->get_user_id(), 'The user who changed the delivery URL should become the author.' );
		$this->assertSame( $submitted_url, $webhook->get_delivery_url(), 'The submitted delivery URL should be stored.' );
	}

	/**
	 * @testdox Saving the webhook form untouched keeps the author when a filter changes the displayed delivery URL.
	 */
	public function test_untouched_form_save_keeps_author_when_delivery_url_is_filtered(): void {
		$shop_manager_id = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$webhook_id      = $this->create_webhook_owned_by( $shop_manager_id, 'https://example.com/hook' );

		add_filter(
			'woocommerce_webhook_delivery_url',
			static function ( $delivery_url ) {
				return $delivery_url . '?site=1';
			}
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->submit_webhook_form( $webhook_id, $this->get_displayed_delivery_url( $webhook_id ) );

		$this->assertSame( $shop_manager_id, wc_get_webhook( $webhook_id )->get_user_id(), 'An untouched save should keep the author.' );
	}

	/**
	 * Run a callback that redirects and return the location it redirected to.
	 *
	 * @param callable $callback Callback expected to redirect.
	 * @return string
	 */
	private function capture_redirect( callable $callback ): string {
		$redirect = '';

		add_filter(
			'wp_redirect',
			static function ( $location ) use ( &$redirect ) {
				$redirect = $location;
				throw new RuntimeException( 'Redirect intercepted.' );
			}
		);

		try {
			$callback();
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Redirect intercepted.', $exception->getMessage(), 'The action should reach its redirect.' );
		}

		$this->assertNotEmpty( $redirect, 'The action should redirect to the webhook list.' );

		return $redirect;
	}

	/**
	 * Create a webhook, optionally one that still needs a delivery ping.
	 *
	 * @param string $status           Initial status.
	 * @param bool   $pending_delivery Whether the webhook still needs its first ping.
	 * @return WC_Webhook
	 */
	private function create_webhook( string $status, bool $pending_delivery = false ): WC_Webhook {
		$webhook = new WC_Webhook();
		$webhook->set_name( 'Bulk status test' );
		$webhook->set_topic( 'order.created' );
		$webhook->set_delivery_url( 'https://example.com/webhook' );
		$webhook->set_status( $status );
		$webhook->save();

		if ( ! $pending_delivery ) {
			$webhook->set_pending_delivery( false );
			$webhook->save();
		}

		return $webhook;
	}

	/**
	 * Create a paused webhook that belongs to a user.
	 *
	 * @param int    $user_id      Webhook author.
	 * @param string $delivery_url Delivery URL to store.
	 * @return int Webhook ID.
	 */
	private function create_webhook_owned_by( int $user_id, string $delivery_url ): int {
		$webhook = new WC_Webhook();
		$webhook->set_user_id( $user_id );
		$webhook->set_status( 'paused' );
		$webhook->set_topic( 'customer.created' );
		$webhook->set_delivery_url( $delivery_url );
		$webhook->save();

		return $webhook->get_id();
	}

	/**
	 * Render the webhook edit form and read the delivery URL field the way a browser does.
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return string The value a browser would send back for an untouched field.
	 */
	private function get_displayed_delivery_url( int $webhook_id ): string {
		$_GET['edit-webhook'] = $webhook_id;

		ob_start();
		try {
			WC_Admin_Webhooks::page_output();
		} finally {
			$processor = new WP_HTML_Tag_Processor( (string) ob_get_clean() );
			unset( $GLOBALS['hide_save_button'] );
		}

		$displayed_url = null;
		while ( $processor->next_tag( 'input' ) ) {
			if ( 'webhook_delivery_url' === $processor->get_attribute( 'name' ) ) {
				$displayed_url = $processor->get_attribute( 'value' );
				break;
			}
		}

		$this->assertIsString( $displayed_url, 'The edit form should have a delivery URL field.' );

		return $displayed_url;
	}

	/**
	 * Submit the webhook edit form for a webhook, stopping at the redirect that ends the save.
	 *
	 * @param int    $webhook_id   Webhook ID.
	 * @param string $delivery_url Delivery URL to submit.
	 */
	private function submit_webhook_form( int $webhook_id, string $delivery_url ): void {
		$nonce = wp_create_nonce( 'woocommerce-settings' );

		$query = array(
			'page'    => 'wc-settings',
			'tab'     => 'advanced',
			'section' => 'webhooks',
		);

		$form = array(
			'save'                 => 'Save webhook',
			'_wpnonce'             => $nonce,
			'webhook_id'           => $webhook_id,
			'webhook_name'         => 'Webhook',
			'webhook_status'       => 'paused',
			'webhook_delivery_url' => $delivery_url,
			'webhook_topic'        => 'customer.created',
		);

		$_GET     = $query;
		$_POST    = $form;
		$_REQUEST = array_merge( $query, $form );
		set_current_screen( 'woocommerce_page_wc-settings' );

		add_filter(
			'wp_redirect',
			function () {
				throw new RuntimeException( 'wp_redirect intercepted.' );
			}
		);

		try {
			( new WC_Admin_Webhooks() )->actions();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'wp_redirect intercepted.', $e->getMessage() );
			return;
		}

		$this->fail( 'The webhook form save did not redirect.' );
	}
}
