<?php

namespace Automattic\WooCommerce\Tests\Internal\Utilities;

use ActionScheduler_Logger;
use ActionScheduler_Store;
use Automattic\WooCommerce\Internal\Utilities\Users;
use WC_Helper_Customer;
use WC_Install;
use WC_Unit_Test_Case;

class UsersTest extends WC_Unit_Test_Case {
	/**
	 * Custom roles added by the tests, removed again in tearDown.
	 *
	 * @var string[]
	 */
	private $added_roles = array();

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			// The role registry lives in memory as well as in the rolled-back option, so drop the test roles explicitly.
			foreach ( $this->added_roles as $role ) {
				remove_role( $role );
			}
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Within a multisite network, the same order IDs can be re-used across multiple blogs. This test describes our
	 * management of this problem, in relation to our caching of the last order placed by each user.
	 *
	 * To test this, we contrive a situation where two separate users place orders on different blogs within the same
	 * network, and where those orders have the same ID. Then, ensure we don't expose information about one customer's
	 * order to the other customer.
	 */
	public function test_get_last_customer_order() {
		$this->skipWithoutMultisite();

		$customer = WC_Helper_Customer::create_customer( 'test1', 'pass1', 'test1@example.com' )->get_id();
		$subsite  = $this->make_network_site( '/site-1/' );

		// Create some network-wide user meta data, and repeat using the equivalent network-aware functionality from
		// the Users utility.
		update_user_meta( $customer, 'test_data', 'foo' );
		Users::update_site_user_meta( $customer, 'test_data', 'bar' );

		// Switch to our subsite, and ensure meta data is appropriately isolated.
		switch_to_blog( $subsite );

		$this->assertEquals(
			'foo',
			get_user_meta( $customer, 'test_data', true ),
			'It remains possible to fetch the network-wide user meta using standard WP functions.'
		);

		$this->assertNotEquals(
			'bar',
			Users::get_site_user_meta( $customer, 'test_data', true ),
			'Site-specific user meta set at network level is unavailable in the context of a subsite.'
		);

		Users::update_site_user_meta( $customer, 'test_data', 'baz' );

		$this->assertEquals(
			'baz',
			Users::get_site_user_meta( $customer, 'test_data', true ),
			'Once site-specific user meta is set, it will successfully be fetched.'
		);

		$this->assertEquals(
			'foo',
			get_user_meta( $customer, 'test_data', true ),
			'Network-wide user meta remains isolated from site-specific user meta (unless a prefix collision occurs.'
		);

		$this->assertFalse(
			Users::delete_site_user_meta( $customer, 'test_data', 'bad' ),
			'Deletion of site-specific user meta follows the same rules as delete_user_meta when a previous value is provided.'
		);

		$this->assertTrue(
			Users::delete_site_user_meta( $customer, 'test_data', 'baz' ),
			'Deletion of site-specific user meta follows the same rules as delete_user_meta when a previous value is provided.'
		);

		wp_delete_site( $subsite );
		restore_current_blog();
	}

	/**
	 * @testDox Test that we can retrieve a user in the current site.
	 */
	public function test_get_user_in_current_site() {
		$this->skipWithoutMultisite();
		$this->register_legacy_proxy_function_mocks(
			array(
				'user_can' => function ( $user, $capability ) use ( &$manage_network_users ) {
					return 'manage_network_users' === $capability ? $manage_network_users : user_can( $user, $capability );
				},
			)
		);

		// We start with a customer and we make the active user a regular (non super-)admin within the same site.
		$customer             = WC_Helper_Customer::create_customer( 'users_test1', 'pass1', 'users_test1@example.com' );
		$active_user          = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$manage_network_users = false;

		wp_set_current_user( $active_user );
		$this->assertEquals(
			$customer->get_id(),
			Users::get_user_in_current_site( $customer->get_id() )->ID,
			'The active user can see customers who belong to the same site.'
		);

		// We create and switch to a new site within the network. Initially, neither test user is added to this site.
		$subsite = $this->make_network_site( '/independently-operated-site-within-network/' );
		switch_to_blog( $subsite );

		$this->assertWPError(
			Users::get_user_in_current_site( $customer->get_id() ),
			'The active user cannot see the customer, as neither are part of the same site.'
		);

		add_user_to_blog( $subsite, $active_user, 'administrator' );
		$this->assertWPError(
			Users::get_user_in_current_site( $customer->get_id() ),
			'The active user cannot see a customer who is not part of the same site.'
		);

		$manage_network_users = true;
		$this->assertEquals(
			$customer->get_id(),
			Users::get_user_in_current_site( $customer->get_id() )->ID,
			'An active user with manage_network_users capabilities can see customers even if they do not belong to the current site.'
		);

		$manage_network_users = false;
		update_site_option( 'woocommerce_network_wide_customers', 'yes' );
		$this->assertEquals(
			$customer->get_id(),
			Users::get_user_in_current_site( $customer->get_id() )->ID,
			'An active user can see customers who do not belong to the current site if the legacy woocommerce_network_wide_customers mode is enabled.'
		);

		wp_delete_site( $subsite );
		restore_current_blog();
	}

	/**
	 * @testdox A user is a user-management administrator with the administrator role, or with both the promote_users and activate_plugins capabilities.
	 *
	 * @testWith ["administrator", true]
	 *           ["both_capabilities", true]
	 *           ["only_promote_users", false]
	 *           ["only_activate_plugins", false]
	 *           ["denied_activate_plugins", false]
	 *           ["shop_manager", false]
	 *
	 * @param string $role     Role of the user.
	 * @param bool   $expected Whether the user should count.
	 */
	public function test_is_user_management_administrator_follows_role_capabilities( string $role, bool $expected ): void {
		$this->add_user_management_test_roles();
		$user_id = self::factory()->user->create( array( 'role' => $role ) );

		$this->assertSame( $expected, Users::is_user_management_administrator( $user_id ), 'Checked by user ID' );
		$this->assertSame( $expected, Users::is_user_management_administrator( get_userdata( $user_id ) ), 'Checked by user object' );
	}

	/**
	 * @testdox A capability granted to a single user counts the same as one that comes from a role.
	 */
	public function test_is_user_management_administrator_counts_user_capabilities(): void {
		$this->add_user_management_test_roles();
		$user = self::factory()->user->create_and_get( array( 'role' => 'only_promote_users' ) );

		$user->add_cap( 'activate_plugins' );

		$this->assertTrue( Users::is_user_management_administrator( $user->ID ) );
	}

	/**
	 * @testdox A user that does not exist is not a user-management administrator.
	 *
	 * @testWith [0]
	 *           [999999999]
	 *
	 * @param int $user_id ID that matches no user.
	 */
	public function test_is_user_management_administrator_is_false_for_missing_user( int $user_id ): void {
		$this->assertFalse( Users::is_user_management_administrator( $user_id ) );
	}

	/**
	 * @testdox The administrator role always counts, even on a site where it has lost one of the two capabilities.
	 */
	public function test_administrator_role_counts_without_both_capabilities(): void {
		$administrator_role = get_role( 'administrator' );
		$administrator_role->remove_cap( 'activate_plugins' );

		try {
			$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

			$this->assertTrue( Users::is_user_management_administrator( $admin_id ), 'A user with the administrator role should count' );
			$this->assertTrue( Users::is_user_management_administrator_role( 'administrator' ), 'The administrator role should count' );
		} finally {
			// The role registry lives in memory as well as in the rolled-back option.
			$administrator_role->add_cap( 'activate_plugins' );
		}
	}

	/**
	 * @testdox A role is a user-management administrator role when it is the administrator role or has both capabilities.
	 *
	 * @testWith ["administrator", true]
	 *           ["both_capabilities", true]
	 *           ["only_promote_users", false]
	 *           ["only_activate_plugins", false]
	 *           ["denied_activate_plugins", false]
	 *           ["role_that_does_not_exist", false]
	 *
	 * @param string $role     Role slug.
	 * @param bool   $expected Whether the role should count.
	 */
	public function test_is_user_management_administrator_role( string $role, bool $expected ): void {
		$this->add_user_management_test_roles();

		$this->assertSame( $expected, Users::is_user_management_administrator_role( $role ) );
	}

	/**
	 * Register roles that hold both, one or neither of the user-management administrator capabilities.
	 */
	private function add_user_management_test_roles(): void {
		$roles = array(
			'both_capabilities'       => array(
				'promote_users'    => true,
				'activate_plugins' => true,
			),
			'only_promote_users'      => array( 'promote_users' => true ),
			'only_activate_plugins'   => array( 'activate_plugins' => true ),
			'denied_activate_plugins' => array(
				'promote_users'    => true,
				'activate_plugins' => false,
			),
		);

		foreach ( $roles as $role => $capabilities ) {
			add_role( $role, $role, array_merge( array( 'read' => true ), $capabilities ) );
			$this->added_roles[] = $role;
		}
	}

	/**
	 * Creates a new subsite on the network.
	 *
	 * This work is expensive, so should probably be moved to the bootstrap phase (if we detect the tests are running in
	 * a multisite environment) and we can re-use the schema instead of recreating them. Currently, though, this is one
	 * of the only areas where we require this.
	 *
	 * @param string $path Subsite blog path.
	 *
	 * @return int
	 */
	private function make_network_site( string $path ): int {
		$blog_id = $this->factory->blog->create(
			array(
				'path' => $path,
			)
		);

		switch_to_blog( $blog_id );
		WC_Install::install();
		ActionScheduler_Store::instance()->init();
		ActionScheduler_Logger::instance()->init();
		restore_current_blog();

		return $blog_id;
	}
}
