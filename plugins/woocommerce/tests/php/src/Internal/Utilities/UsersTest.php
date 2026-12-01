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
	 * @testdox Only the administrator role is a user-management administrator role by default.
	 */
	public function test_get_user_management_administrator_roles_defaults_to_administrator(): void {
		$this->assertSame( array( 'administrator' ), Users::get_user_management_administrator_roles() );
	}

	/**
	 * @testdox The user-management administrator roles filter adds roles, ignores invalid entries and always keeps administrator.
	 */
	public function test_get_user_management_administrator_roles_cleans_filtered_list(): void {
		add_filter(
			'woocommerce_user_management_administrator_roles',
			fn() => array( 'editor', 'editor', 42, null, array( 'author' ), '' )
		);

		$this->assertSame( array( 'administrator', 'editor' ), Users::get_user_management_administrator_roles(), 'Duplicates, non-strings and empty strings should be dropped, and administrator kept' );
	}

	/**
	 * @testdox A filter that returns something other than an array leaves only administrator.
	 */
	public function test_get_user_management_administrator_roles_ignores_invalid_filter_result(): void {
		add_filter( 'woocommerce_user_management_administrator_roles', fn() => 'editor' );

		$this->assertSame( array( 'administrator' ), Users::get_user_management_administrator_roles() );
	}

	/**
	 * @testdox A filter callback that checks the user-management administrator roles again gets the default list instead of recursing.
	 */
	public function test_get_user_management_administrator_roles_does_not_recurse(): void {
		$depth       = 0;
		$nested_seen = null;
		add_filter(
			'woocommerce_user_management_administrator_roles',
			function ( $roles ) use ( &$depth, &$nested_seen ) {
				++$depth;
				if ( $depth > 3 ) {
					return $roles;
				}
				$nested_seen = Users::get_user_management_administrator_roles();
				$roles[]     = 'editor';
				return $roles;
			}
		);

		$outer = Users::get_user_management_administrator_roles();

		$this->assertSame( 1, $depth, 'The filter should run once, not again from inside its own callback' );
		$this->assertSame( array( 'administrator' ), $nested_seen, 'The nested call should get the default list' );
		$this->assertSame( array( 'administrator', 'editor' ), $outer, 'The outer call should get the filtered list' );

		$depth = 0;
		Users::get_user_management_administrator_roles();
		$this->assertSame( 1, $depth, 'The filter should run again on the next call, so the guard was released' );
	}

	/**
	 * @testdox User-management administrator role checks follow the filtered role list.
	 */
	public function test_has_user_management_administrator_role(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		$this->assertTrue( Users::has_user_management_administrator_role( $admin ), 'Administrator' );
		$this->assertFalse( Users::has_user_management_administrator_role( $editor ), 'Unlisted role' );

		add_filter( 'woocommerce_user_management_administrator_roles', fn( $roles ) => array_merge( $roles, array( 'editor' ) ) );

		$this->assertTrue( Users::has_user_management_administrator_role( $editor ), 'Listed role' );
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
