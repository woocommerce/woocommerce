<?php
declare( strict_types = 1 );

// phpcs:disable Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps -- legacy conventions.
/**
 * Tests relating to WC_REST_Customers_Controller.
 */
class WC_REST_Customers_Controller_Test extends WC_Unit_Test_Case {

	/**
	 * @var WC_REST_Customers_Controller System under test.
	 */
	private $sut;

	/**
	 * @var int Admin user id.
	 */
	private $admin_id;

	/**
	 * @var int Customer user ID.
	 */
	private $customer_id;

	/**
	 * Test setup.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut             = new WC_REST_Customers_Controller();
		$this->admin_id        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->shop_manager_id = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$this->editor_id       = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->customer_id     = self::factory()->user->create( array( 'role' => 'customer' ) );
	}

	/**
	 * @testDox Test creating customers.
	 */
	public function test_customer_create_permissions(): void {
		$api_request = new WP_REST_Request( 'POST', '/wc/v3/customers' );
		$api_request->set_body_params(
			array(
				'email' => 'test_customer@example.com',
			)
		);

		wp_set_current_user( $this->shop_manager_id );
		$this->assertTrue(
			$this->sut->create_item_permissions_check( $api_request ),
			'A shop manager user can create a customer.'
		);

		wp_set_current_user( $this->editor_id );
		$this->assertWPError(
			$this->sut->create_item_permissions_check( $api_request ),
			'An editor user cannot create a customer.'
		);

		wp_set_current_user( $this->admin_id );
		$this->assertTrue(
			$this->sut->create_item_permissions_check( $api_request ),
			'An admin user can create a customer.'
		);

		$api_request->set_body_params(
			array(
				'role'  => 'administrator',
				'roles' => 'administrator',
				'email' => 'test_admin@example.com',
			)
		);
		$response = $this->sut->create_item( $api_request );
		$data     = $response->get_data();
		$this->assertEquals( 'customer', $data['role'], 'A created customer will always have a role of customer.' );
		$customer = new WC_Customer( $data['id'] );
		$this->assertEquals( 'customer', $customer->get_role() );
	}

	/**
	 * @testDox Test updating customers.
	 */
	public function test_customer_update_permissions(): void {
		$api_request = new WP_REST_Request( 'PUT', '/wc/v3/customers/' );
		$api_request->set_param( 'id', $this->customer_id );

		wp_set_current_user( $this->shop_manager_id );
		$this->assertTrue(
			$this->sut->update_item_permissions_check( $api_request ),
			'A shop manager user can update a customer.'
		);

		wp_set_current_user( $this->editor_id );
		$this->assertWPError(
			$this->sut->update_item_permissions_check( $api_request ),
			'An editor user cannot update a customer.'
		);

		wp_set_current_user( $this->admin_id );
		$this->assertTrue(
			$this->sut->update_item_permissions_check( $api_request ),
			'An admin user can update a customer.'
		);

		$api_request = new WP_REST_Request( 'PUT', '/wc/v3/customers/' );
		$api_request->set_param( 'id', $this->customer_id );
		$api_request->set_param( 'first_name', 'Test name' );
		$this->assertTrue(
			$this->sut->update_item_permissions_check( $api_request ),
			'Non sensitive fields are allowed to be updated.'
		);

		$api_request = new WP_REST_Request( 'PUT', '/wc/v3/customers/' );
		$api_request->set_param( 'id', $this->admin_id );
		$api_request->set_param( 'role', 'customer' );
		$api_request->set_param( 'password', 'test password' );
		$api_request->set_param( 'username', 'admin2' );
		$api_request->set_param( 'email', 'admin2example.com' );
		$this->assertEquals(
			'woocommerce_rest_cannot_edit',
			$this->sut->update_item_permissions_check( $api_request )->get_error_code(),
			'Sensitive fields cannot be updated via the customers api.'
		);

		$api_request->set_body_params(
			array(
				'id'    => $this->customer_id,
				'role'  => 'administrator',
				'roles' => 'administrator',
			)
		);
		$response = $this->sut->update_item( $api_request );
		$this->assertEquals( 'customer', $response->get_data()['role'] );
		$customer = new WC_Customer( $this->customer_id );
		$this->assertEquals( 'customer', $customer->get_role() );
	}

	/**
	 * @testdox A shop manager cannot update a customer who also has a role outside the editable roles.
	 */
	public function test_shop_manager_cannot_update_user_with_extra_role(): void {
		$customer = new WP_User( $this->customer_id );
		$customer->add_role( 'administrator' );

		$api_request = new WP_REST_Request( 'PUT', '/wc/v3/customers/' );
		$api_request->set_param( 'id', $this->customer_id );
		$api_request->set_param( 'first_name', 'Test' );
		wp_set_current_user( $this->shop_manager_id );

		$result = $this->sut->update_item_permissions_check( $api_request );

		$this->assertWPError( $result, 'A shop manager cannot update a mixed-role administrator.' );
		$this->assertSame( 'woocommerce_rest_cannot_edit', $result->get_error_code() );
	}

	/**
	 * @testdox A non-administrator with the edit_users capability cannot update an administrator.
	 */
	public function test_non_administrator_with_edit_users_cannot_update_administrator(): void {
		$support_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$support    = new WP_User( $support_id );
		$support->add_cap( 'edit_users' );
		wp_set_current_user( $support_id );

		$api_request = new WP_REST_Request( 'PUT', '/wc/v3/customers/' );
		$api_request->set_param( 'id', $this->admin_id );
		$api_request->set_param( 'first_name', 'Test' );

		$result = $this->sut->update_item_permissions_check( $api_request );

		$this->assertWPError( $result, 'A non-administrator cannot update an administrator.' );
		$this->assertSame( 'woocommerce_rest_cannot_edit', $result->get_error_code() );
		$this->assertFalse( wc_rest_check_user_permissions( 'edit', $this->admin_id ) );

		$api_request->set_param( 'id', $this->customer_id );
		$this->assertTrue(
			$this->sut->update_item_permissions_check( $api_request ),
			'A non-administrator with edit_users can still update a customer.'
		);

		$api_request->set_param( 'id', $support_id );
		$this->assertTrue(
			$this->sut->update_item_permissions_check( $api_request ),
			'A non-administrator with edit_users can still update their own account.'
		);

		wp_set_current_user( $this->customer_id );
		$api_request->set_param( 'id', $this->customer_id );
		$this->assertWPError(
			$this->sut->update_item_permissions_check( $api_request ),
			'A user without edit_users still cannot update their own account.'
		);
	}

	/**
	 * @testdox A non-administrator with the delete_users capability cannot delete a customer who is also an administrator.
	 */
	public function test_non_administrator_with_delete_users_cannot_delete_administrator(): void {
		$support_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$support    = new WP_User( $support_id );
		$support->add_cap( 'delete_users' );
		wp_set_current_user( $support_id );

		$mixed_role_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$mixed_role    = new WP_User( $mixed_role_id );
		$mixed_role->add_role( 'administrator' );

		$api_request = new WP_REST_Request( 'DELETE', '/wc/v3/customers' );
		$api_request->set_param( 'id', $mixed_role_id );

		$result = $this->sut->delete_item_permissions_check( $api_request );

		$this->assertWPError( $result, 'A non-administrator cannot delete a mixed-role administrator.' );
		$this->assertSame( 'woocommerce_rest_cannot_delete', $result->get_error_code() );
		$this->assertFalse( wc_rest_check_user_permissions( 'delete', $mixed_role_id ) );

		$api_request->set_param( 'id', $this->customer_id );
		$this->assertTrue(
			$this->sut->delete_item_permissions_check( $api_request ),
			'A non-administrator with delete_users can still delete a customer.'
		);
	}

	/**
	 * @testDox Test deleting customers.
	 */
	public function test_customer_delete_permission(): void {
		$api_request = new WP_REST_Request( 'DELETE', '/wc/v3/customers' );
		$api_request->set_param( 'id', $this->customer_id );

		wp_set_current_user( $this->shop_manager_id );
		$this->assertWPError(
			$this->sut->delete_item_permissions_check( $api_request ),
			'A shop manager user cannot delete a customer.'
		);

		wp_set_current_user( $this->editor_id );
		$this->assertWPError(
			$this->sut->delete_item_permissions_check( $api_request ),
			'An editor user cannot delete a customer.'
		);

		wp_set_current_user( $this->admin_id );
		$this->assertTrue(
			$this->sut->delete_item_permissions_check( $api_request ),
			'An admin user can delete a customer.'
		);

		$api_request->set_param( 'id', $this->admin_id );
		$this->assertEquals(
			'woocommerce_rest_cannot_delete',
			$this->sut->delete_item_permissions_check( $api_request )->get_error_code(),
			'An admin user cannot delete any admin user from customer API.'
		);
	}

	/**
	 * @testDox Test viewing customer data.
	 */
	public function test_customer_view_permission(): void {
		$api_request = new WP_REST_Request( 'GET', '/wc/v3/customers/' );
		$api_request->set_param( 'id', $this->customer_id );

		wp_set_current_user( $this->shop_manager_id );
		$this->assertTrue(
			$this->sut->get_item_permissions_check( $api_request ),
			'A shop manager user can view a customer.'
		);

		wp_set_current_user( $this->editor_id );
		$this->assertWPError(
			$this->sut->get_item_permissions_check( $api_request ),
			'An editor user cannot view a customer.'
		);

		wp_set_current_user( $this->admin_id );
		$this->assertTrue(
			$this->sut->get_item_permissions_check( $api_request ),
			'An admin user can view a customer.'
		);

		$api_request->set_param( 'id', $this->admin_id );
		$this->assertTrue(
			$this->sut->get_item_permissions_check( $api_request ),
			'An admin user can view any user, including admins.'
		);
	}


	/** @testDox Test metadata can be set as expected. */
	public function test_customer_update_metadata(): void {
		$api_request = new WP_REST_Request( 'PUT', '/wc/v3/customers/' );
		$api_request->set_body_params(
			array(
				'id'        => $this->admin_id,
				'meta_data' => array(
					array(
						'key'   => 'test_key',
						'value' => 'test_value',
					),
					array(
						'key'   => '_internal_test_key',
						'value' => '_internal_test_value',
					),
				),
			)
		);
		wp_set_current_user( $this->admin_id );

		$response = $this->sut->update_item( $api_request );
		$this->assertEquals( 200, $response->get_status() );
		$customer = new WC_Customer( $this->admin_id );
		$this->assertEquals( 'test_value', $customer->get_meta( 'test_key' ) );
		$this->assertEmpty( $customer->get_meta( '_internal_test_key' ) );
	}

	/**
	 * @testdox A password meta entry does not change an administrator's password, even after the customer is saved again.
	 */
	public function test_password_meta_does_not_change_administrator_password(): void {
		$other_admin_id = self::factory()->user->create(
			array(
				'role'      => 'administrator',
				'user_pass' => 'original-password',
			)
		);
		wp_set_current_user( $this->admin_id );

		$api_request = new WP_REST_Request( 'PUT', '/wc/v3/customers/' );
		$api_request->set_body_params(
			array(
				'id'        => $other_admin_id,
				'meta_data' => array(
					array(
						'key'   => 'password',
						'value' => 'planted-password',
					),
				),
			)
		);
		$this->assertSame( 200, $this->sut->update_item( $api_request )->get_status() );

		// The planted value used to become the real password on the next save.
		$api_request = new WP_REST_Request( 'PUT', '/wc/v3/customers/' );
		$api_request->set_body_params( array( 'id' => $other_admin_id ) );
		$this->assertSame( 200, $this->sut->update_item( $api_request )->get_status() );

		$user_pass = get_userdata( $other_admin_id )->user_pass;
		$this->assertFalse( wp_check_password( 'planted-password', $user_pass, $other_admin_id ), 'The planted password does not work.' );
		$this->assertTrue( wp_check_password( 'original-password', $user_pass, $other_admin_id ), 'The original password still works.' );
	}

	/** @testDox Test metadata can be set as expected in a create request. */
	public function test_customer_create_metadata(): void {
		$api_request = new WP_REST_Request( 'POST', '/wc/v3/customers/' );
		$api_request->set_body_params(
			array(
				'email'     => 'test_customer_create_metadata@example.com',
				'meta_data' => array(
					array(
						'key'   => 'test_key',
						'value' => 'test_value',
					),
					array(
						'key'   => '_internal_test_key',
						'value' => '_internal_test_value',
					),
				),
			)
		);

		wp_set_current_user( $this->admin_id );
		$response = $this->sut->create_item( $api_request );
		$this->assertEquals( 201, $response->get_status() );
		$customer = new WC_Customer( $response->get_data()['id'] );
		$this->assertEquals( 'test_value', $customer->get_meta( 'test_key' ) );
		$this->assertEmpty( $customer->get_meta( '_internal_test_key' ) );
	}

	/**
	 * @testdox Creating a customer, and updating billing_state through meta_data, stores address fields with HTML removed.
	 */
	public function test_billing_address_html_is_stripped_on_create_and_meta_update(): void {
		$payload = '<img src=x onerror=alert(1)>';
		$this->setExpectedIncorrectUsage( 'is_internal_meta_key' );
		wp_set_current_user( $this->shop_manager_id );

		$create = new WP_REST_Request( 'POST', '/wc/v3/customers' );
		$create->set_body_params(
			array(
				'email'    => 'xss-customer@example.test',
				'billing'  => array(
					'state'   => $payload,
					'country' => 'US',
				),
				'shipping' => array(
					'city' => 'Town <b>name</b>',
				),
			)
		);

		$created = $this->sut->create_item( $create );

		$this->assertNotWPError( $created );
		$customer_id = $created->get_data()['id'];
		$this->assertSame( '', get_user_meta( $customer_id, 'billing_state', true ), 'POST billing.state must be stored cleaned.' );
		$this->assertSame( 'Town name', get_user_meta( $customer_id, 'shipping_city', true ), 'POST shipping.city must be stored cleaned.' );
		$this->assertSame( 'US', get_user_meta( $customer_id, 'billing_country', true ) );

		$update = new WP_REST_Request( 'PUT', '/wc/v3/customers/' . $customer_id );
		$update->set_body_params(
			array(
				'meta_data' => array(
					array(
						'key'   => 'billing_state',
						'value' => 'Town <b>x</b>',
					),
				),
			)
		);
		$update->set_param( 'id', $customer_id );

		$updated = $this->sut->update_item( $update );

		$this->assertNotWPError( $updated );
		$this->assertSame( 'Town x', get_user_meta( $customer_id, 'billing_state', true ), 'meta_data billing_state must be stored cleaned.' );
	}

	/**
	 * @testdox First and last name sent through meta_data are stored with HTML removed.
	 */
	public function test_name_html_is_stripped_on_meta_update(): void {
		$this->setExpectedIncorrectUsage( 'is_internal_meta_key' );
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $this->shop_manager_id );

		$update = new WP_REST_Request( 'PUT', '/wc/v3/customers/' . $customer_id );
		$update->set_body_params(
			array(
				'meta_data' => array(
					array(
						'key'   => 'first_name',
						'value' => 'Ada <b>x</b>',
					),
					array(
						'key'   => 'last_name',
						'value' => 'Lovelace <i>y</i>',
					),
				),
			)
		);
		$update->set_param( 'id', $customer_id );

		$updated = $this->sut->update_item( $update );

		$this->assertNotWPError( $updated );
		$this->assertSame( 'Ada x', get_user_meta( $customer_id, 'first_name', true ), 'meta_data first_name must be stored cleaned.' );
		$this->assertSame( 'Lovelace y', get_user_meta( $customer_id, 'last_name', true ), 'meta_data last_name must be stored cleaned.' );
	}

	/**
	 * @testdox Billing email keeps a percent-encoded octet when it is sent in billing or in meta_data.
	 */
	public function test_billing_email_keeps_percent_encoded_octet(): void {
		$this->setExpectedIncorrectUsage( 'is_internal_meta_key' );
		wp_set_current_user( $this->shop_manager_id );

		$create = new WP_REST_Request( 'POST', '/wc/v3/customers' );
		$create->set_body_params(
			array(
				'email'   => 'percent-customer@example.test',
				'billing' => array(
					'email' => 'buyer%ab@example.com',
				),
			)
		);

		$created = $this->sut->create_item( $create );

		$this->assertNotWPError( $created );
		$customer_id = $created->get_data()['id'];
		$this->assertSame( 'buyer%ab@example.com', get_user_meta( $customer_id, 'billing_email', true ), 'POST billing.email must keep the octet.' );

		$update = new WP_REST_Request( 'PUT', '/wc/v3/customers/' . $customer_id );
		$update->set_body_params(
			array(
				'meta_data' => array(
					array(
						'key'   => 'billing_email',
						'value' => 'other%cd@example.com',
					),
				),
			)
		);
		$update->set_param( 'id', $customer_id );

		$updated = $this->sut->update_item( $update );

		$this->assertNotWPError( $updated );
		$this->assertSame( 'other%cd@example.com', get_user_meta( $customer_id, 'billing_email', true ), 'meta_data billing_email must keep the octet.' );
	}

	/**
	 * @testdox Updating a customer keeps the stored text of the address fields that are not in the request.
	 */
	public function test_update_keeps_stored_address_text_not_in_request(): void {
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$stored_line = "Floor 2\nUnit 3";
		update_user_meta( $customer_id, 'billing_address_1', $stored_line );
		update_user_meta( $customer_id, 'billing_city', 'Gate < 3 & Co' );
		wp_set_current_user( $this->shop_manager_id );

		$update = new WP_REST_Request( 'PUT', '/wc/v3/customers/' . $customer_id );
		$update->set_body_params(
			array(
				'billing' => array(
					'postcode' => '90210',
				),
			)
		);
		$update->set_param( 'id', $customer_id );

		$updated = $this->sut->update_item( $update );

		$this->assertNotWPError( $updated );
		$this->assertSame( '90210', get_user_meta( $customer_id, 'billing_postcode', true ) );
		$this->assertSame( $stored_line, get_user_meta( $customer_id, 'billing_address_1', true ) );
		$this->assertSame( 'Gate < 3 & Co', get_user_meta( $customer_id, 'billing_city', true ) );
	}
}
