<?php
/**
 * Unit tests for the user functions.
 *
 * @package WooCommerce\Tests\Util
 * @since 3.4.6
 */

/**
 * Core function unit tests.
 */
class WC_Tests_User_Functions extends WC_Unit_Test_Case {

	/**
	 * Test the logic of wc_modify_editable_roles.
	 *
	 * @since 3.4.6
	 */
	public function test_wc_modify_editable_roles() {
		$password = wp_generate_password();

		$admin_id = wp_insert_user(
			array(
				'user_login' => 'test_admin',
				'user_pass'  => $password,
				'user_email' => 'admin@example.com',
				'role'       => 'administrator',
			)
		);

		$editor_id = wp_insert_user(
			array(
				'user_login' => 'test_editor',
				'user_pass'  => $password,
				'user_email' => 'editor@example.com',
				'role'       => 'editor',
			)
		);

		$manager_id = wp_insert_user(
			array(
				'user_login' => 'test_manager',
				'user_pass'  => $password,
				'user_email' => 'manager@example.com',
				'role'       => 'shop_manager',
			)
		);

		// Admins should be able to edit anyone.
		wp_set_current_user( $admin_id );
		$admin_editable_roles = array_keys( get_editable_roles() );
		$this->assertContains( 'administrator', $admin_editable_roles );
		$this->assertContains( 'editor', $admin_editable_roles );
		$this->assertContains( 'shop_manager', $admin_editable_roles );
		$this->assertContains( 'customer', $admin_editable_roles );

		// Editors should be able to edit non-admins.
		wp_set_current_user( $editor_id );
		$editor_editable_roles = array_keys( get_editable_roles() );
		$this->assertNotContains( 'administrator', $editor_editable_roles );
		$this->assertContains( 'editor', $editor_editable_roles );
		$this->assertContains( 'shop_manager', $editor_editable_roles );
		$this->assertContains( 'customer', $editor_editable_roles );

		// Shop manager should only be able to edit customers.
		wp_set_current_user( $manager_id );
		$manager_editable_roles = array_keys( get_editable_roles() );
		$this->assertEquals( array( 'customer' ), $manager_editable_roles );
	}

	/**
	 * Test the logic of wc_modify_map_meta_cap.
	 *
	 * @since 3.4.6
	 */
	public function test_wc_modify_map_meta_cap() {
		$password = wp_generate_password();

		$admin_id = wp_insert_user(
			array(
				'user_login' => 'test_admin',
				'user_pass'  => $password,
				'user_email' => 'admin@example.com',
				'role'       => 'administrator',
			)
		);

		$editor_id = wp_insert_user(
			array(
				'user_login' => 'test_editor',
				'user_pass'  => $password,
				'user_email' => 'editor@example.com',
				'role'       => 'editor',
			)
		);

		$manager_id = wp_insert_user(
			array(
				'user_login' => 'test_manager',
				'user_pass'  => $password,
				'user_email' => 'manager@example.com',
				'role'       => 'shop_manager',
			)
		);

		$customer_id = wp_insert_user(
			array(
				'user_login' => 'test_customer',
				'user_pass'  => $password,
				'user_email' => 'customer@example.com',
				'role'       => 'customer',
			)
		);

		// Admins should be able to edit or promote anyone.
		wp_set_current_user( $admin_id );
		$caps = map_meta_cap( 'edit_user', $admin_id, $editor_id );
		$this->assertEquals( array( 'edit_users' ), $caps );
		$caps = map_meta_cap( 'promote_user', $admin_id, $manager_id );
		$this->assertEquals( array( 'promote_users' ), $caps );

		// Shop managers should only be able to edit themselves or customers.
		wp_set_current_user( $manager_id );
		$caps = map_meta_cap( 'edit_user', $manager_id, $admin_id );
		$this->assertContains( 'do_not_allow', $caps );
		$caps = map_meta_cap( 'edit_user', $manager_id, $editor_id );
		$this->assertContains( 'do_not_allow', $caps );
		$caps = map_meta_cap( 'edit_user', $manager_id, $customer_id );
		$this->assertEquals( array( 'edit_users' ), $caps );
	}

	/**
	 * @testdox A shop manager cannot edit a customer who also has a custom role.
	 */
	public function test_shop_manager_cannot_edit_customer_with_extra_custom_role() {
		$options_role = 'test_manage_options_role';
		add_role(
			$options_role,
			'Test manage options role',
			array(
				'manage_options' => true,
			)
		);

		try {
			$manager_id       = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
			$customer_id      = self::factory()->user->create( array( 'role' => 'customer' ) );
			$customer_only_id = self::factory()->user->create( array( 'role' => 'customer' ) );
			$customer         = new WP_User( $customer_id );
			$customer->add_role( $options_role );
			wp_set_current_user( $manager_id );

			$this->assertTrue( current_user_can( 'edit_user', $customer_only_id ), 'A shop manager can edit a customer-only user.' );
			$this->assertFalse( current_user_can( 'edit_user', $customer_id ), 'A shop manager cannot edit a customer with a custom role.' );
		} finally {
			remove_role( $options_role );
		}
	}

	/**
	 * @testdox The capability guard judges the user a check is for, not the logged-in user.
	 */
	public function test_wc_modify_map_meta_cap_judges_the_checked_user(): void {
		$admin_id       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other_admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$manager_id     = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$editor_id      = self::factory()->user->create( array( 'role' => 'editor' ) );

		wp_set_current_user( $admin_id );
		$this->assertFalse( user_can( $manager_id, 'edit_user', $other_admin_id ), 'A shop manager should not edit administrators, whoever is logged in' );
		$this->assertFalse( user_can( $manager_id, 'edit_user', $editor_id ), 'A shop manager should only edit customers, whoever is logged in' );

		wp_set_current_user( $manager_id );
		$this->assertTrue( user_can( $admin_id, 'edit_user', $other_admin_id ), 'An administrator should edit other administrators, whoever is logged in' );
	}

	/**
	 * @testdox A shop manager can manage nobody and assign no role when the editable roles filter returns something that is not a list.
	 */
	public function test_shop_manager_manages_nobody_when_editable_roles_filter_returns_no_list(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		add_filter( 'woocommerce_shop_manager_editable_roles', '__return_null' );

		$this->assertFalse( current_user_can( 'edit_user', $customer_id ), 'A shop manager should not edit customers without a valid list of editable roles' );
		$this->assertSame( array(), get_editable_roles(), 'A shop manager should assign no role without a valid list of editable roles' );
	}

	/**
	 * Data provider for test_wc_modify_map_meta_cap_invalid_user_id.
	 *
	 * @return array[]
	 */
	public function invalid_user_id_provider() {
		return array(
			'zero id'        => array( 0 ),
			'stale non-zero' => array( 999999 ),
		);
	}

	/**
	 * Test that wc_modify_map_meta_cap does not fatal when $args[0] is not a valid user ID.
	 *
	 * On PHP 8+, property_exists() throws a TypeError when passed false (the return value
	 * of get_userdata() for a missing user). This test ensures no fatal occurs and that
	 * $caps is returned unchanged when the target user ID is invalid (e.g. 0 or a stale id).
	 *
	 * @dataProvider invalid_user_id_provider
	 * @see https://github.com/woocommerce/woocommerce/issues/65171
	 *
	 * @param int $invalid_id A user ID that does not correspond to an existing user.
	 */
	public function test_wc_modify_map_meta_cap_invalid_user_id( $invalid_id ) {
		$password = wp_generate_password();

		$manager_id = wp_insert_user(
			array(
				'user_login' => 'test_manager_invalid',
				'user_pass'  => $password,
				'user_email' => 'manager_invalid@example.com',
				'role'       => 'shop_manager',
			)
		);

		wp_set_current_user( $manager_id );

		// Passing an invalid user ID should not throw a TypeError on PHP 8+.
		// The caps array must be returned unchanged — exactly the WordPress default.
		$caps = map_meta_cap( 'edit_user', $manager_id, $invalid_id );
		$this->assertEquals( array( 'edit_users' ), $caps );
	}

	/**
	 * Test wc_shop_manager_has_capability function.
	 *
	 * @since 3.5.4
	 */
	public function test_wc_shop_manager_has_capability() {
		$password = wp_generate_password();

		$manager_id = wp_insert_user(
			array(
				'user_login' => 'test_manager',
				'user_pass'  => $password,
				'user_email' => 'manager@example.com',
				'role'       => 'shop_manager',
			)
		);
		$manager    = new WP_User( $manager_id );

		$editor_id = wp_insert_user(
			array(
				'user_login' => 'test_editor',
				'user_pass'  => $password,
				'user_email' => 'editor@example.com',
				'role'       => 'editor',
			)
		);
		$editor    = new WP_User( $editor_id );

		// Test capabilities translation is working correctly and only gives shop managers capabilities.
		$this->assertTrue( $manager->has_cap( 'edit_users' ) );
		$this->assertFalse( $editor->has_cap( 'edit_users' ) );

		// Unhook the capability translation function to simulate WooCommerce getting deactivated.
		remove_filter( 'user_has_cap', 'wc_shop_manager_has_capability' );

		$this->assertFalse( $manager->has_cap( 'edit_users' ) );

		// Rehook function.
		add_filter( 'user_has_cap', 'wc_shop_manager_has_capability', 10, 4 );
	}
}
