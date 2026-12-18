<?php
declare( strict_types = 1 );

/**
 * Tests for the guard that stops users without `promote_users` from managing users who have it:
 * wc_modify_map_meta_cap() and wc_modify_editable_roles().
 */
class WC_User_Functions_Admin_Guard_Test extends WC_Unit_Test_Case {

	/**
	 * Custom roles added by the tests, removed again in tearDown.
	 *
	 * @var string[]
	 */
	private $added_roles = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		require_once ABSPATH . 'wp-admin/includes/user.php';

		if ( is_multisite() && 0 !== strpos( $this->getName( false ), 'test_multisite_' ) ) {
			$this->markTestSkipped( 'On multisite, core only lets network admins edit or delete other users; the test_multisite_ tests cover what the guard still decides.' );
		}

		$this->add_test_role( 'webmaster', get_role( 'administrator' )->capabilities );
		$this->add_test_role(
			'user_manager',
			array(
				'read'         => true,
				'list_users'   => true,
				'create_users' => true,
				'edit_users'   => true,
				'delete_users' => true,
				'remove_users' => true,
			)
		);
	}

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
	 * Register a role for the duration of the test.
	 *
	 * @param string             $role         Role slug.
	 * @param array<string,bool> $capabilities Role capabilities.
	 */
	private function add_test_role( string $role, array $capabilities ): void {
		add_role( $role, ucfirst( $role ), $capabilities );
		$this->added_roles[] = $role;
	}

	/**
	 * Create a user with the given role.
	 *
	 * @param string $role Role slug.
	 * @return int User ID.
	 */
	private function create_user( string $role ): int {
		return self::factory()->user->create( array( 'role' => $role ) );
	}

	/**
	 * Whether the current user can run a user meta capability against a target, as the user screens check it.
	 *
	 * @param string $actor_role  Role of the acting user.
	 * @param string $target_role Role of the target user.
	 * @param string $cap         One of edit_user, delete_user, promote_user, remove_user.
	 * @return bool
	 */
	private function actor_can( string $actor_role, string $target_role, string $cap ): bool {
		$target = $this->create_user( $target_role );
		wp_set_current_user( $this->create_user( $actor_role ) );

		return current_user_can( $cap, $target );
	}

	/**
	 * Role slugs the given role can assign, as shown in the user screens.
	 *
	 * @param string $actor_role Role of the acting user.
	 * @return string[]
	 */
	private function editable_role_slugs( string $actor_role ): array {
		wp_set_current_user( $this->create_user( $actor_role ) );

		return array_map( 'strval', array_keys( get_editable_roles() ) );
	}

	/**
	 * @testdox A copy of the administrator role can manage administrators and assign their role, and administrators can still manage the copy.
	 */
	public function test_administrator_copy_can_manage_administrators(): void {
		$this->assertTrue( $this->actor_can( 'webmaster', 'administrator', 'edit_user' ), 'An administrator copy should edit administrators' );
		$this->assertContains( 'administrator', $this->editable_role_slugs( 'webmaster' ), 'An administrator copy should assign the administrator role' );
		$this->assertTrue( $this->actor_can( 'administrator', 'webmaster', 'edit_user' ), 'Administrators should edit users with an administrator copy role' );
	}

	/**
	 * @testdox The guard judges the user a check asks about, not the logged-in user.
	 */
	public function test_guard_judges_the_checked_user_not_the_logged_in_user(): void {
		$administrator_id = $this->create_user( 'administrator' );
		$user_manager_id  = $this->create_user( 'user_manager' );
		$webmaster_id     = $this->create_user( 'webmaster' );

		wp_set_current_user( $webmaster_id );
		$this->assertFalse( user_can( $user_manager_id, 'edit_user', $administrator_id ), 'A user manager should not edit administrators, whoever is logged in' );

		wp_set_current_user( $user_manager_id );
		$this->assertTrue( user_can( $webmaster_id, 'edit_user', $administrator_id ), 'An administrator copy should edit administrators, whoever is logged in' );
	}

	/**
	 * @testdox A user manager cannot edit, delete or remove administrators or users with an administrator-like role.
	 *
	 * @testWith ["edit_user"]
	 *           ["delete_user"]
	 *           ["remove_user"]
	 *
	 * @param string $cap The user meta capability to check.
	 */
	public function test_user_manager_cannot_manage_administrator_like_users( string $cap ): void {
		$this->assertTrue( $this->actor_can( 'user_manager', 'editor', $cap ), 'A user manager should manage ordinary users' );
		$this->assertFalse( $this->actor_can( 'user_manager', 'webmaster', $cap ), 'A user manager should not manage users with an administrator-like role' );
		$this->assertFalse( $this->actor_can( 'user_manager', 'administrator', $cap ), 'A user manager should not manage administrators' );
	}

	/**
	 * @testdox A user who can create users but not promote them cannot create a user with an administrator-like role through the REST API.
	 */
	public function test_user_manager_cannot_create_administrator_like_user_over_rest(): void {
		wp_set_current_user( $this->create_user( 'user_manager' ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/users' );
		$request->set_body_params(
			array(
				'username' => 'restcreated',
				'email'    => 'restcreated@example.com',
				'password' => 'password',
				'roles'    => array( 'webmaster' ),
			)
		);
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 403, $response->get_status(), 'Creating a user with an administrator-like role should be refused' );
		$this->assertFalse( get_user_by( 'login', 'restcreated' ), 'No user should have been created' );
	}

	/**
	 * @testdox Shop managers stay limited to the roles WooCommerce lets them manage, even when they are given `promote_users`.
	 */
	public function test_shop_manager_with_promote_users_stays_limited(): void {
		get_role( 'shop_manager' )->add_cap( 'promote_users' );

		try {
			$this->assertFalse( $this->actor_can( 'shop_manager', 'administrator', 'edit_user' ), 'A shop manager should not edit administrators' );
			$this->assertFalse( $this->actor_can( 'shop_manager', 'administrator', 'promote_user' ), 'A shop manager should not promote administrators' );
			$this->assertFalse( $this->actor_can( 'shop_manager', 'editor', 'edit_user' ), 'A shop manager should not edit editors' );
			$this->assertTrue( $this->actor_can( 'shop_manager', 'customer', 'promote_user' ), 'A shop manager should still manage customers' );
			$this->assertSame( array( 'customer' ), $this->editable_role_slugs( 'shop_manager' ), 'A shop manager should only assign the customer role' );
		} finally {
			// The role registry lives in memory as well as in the rolled-back option.
			get_role( 'shop_manager' )->remove_cap( 'promote_users' );
		}
	}

	/**
	 * @testdox Shop managers cannot manage users with an administrator-like role or assign it, even when a filter lists the role for them.
	 */
	public function test_shop_manager_cannot_manage_administrator_like_role(): void {
		add_filter( 'woocommerce_shop_manager_editable_roles', fn() => array( 'customer', 'webmaster' ) );

		$this->assertFalse( $this->actor_can( 'shop_manager', 'webmaster', 'edit_user' ), 'A shop manager should not edit users with an administrator-like role' );
		$this->assertNotContains( 'webmaster', $this->editable_role_slugs( 'shop_manager' ), 'A shop manager should not assign an administrator-like role' );
		$this->assertTrue( $this->actor_can( 'shop_manager', 'customer', 'edit_user' ), 'A shop manager should still edit customers' );
	}

	/**
	 * @testdox Shop managers can manage nobody and assign no role when the editable roles filter returns something that is not a list.
	 */
	public function test_shop_manager_manages_nobody_when_editable_roles_filter_returns_no_list(): void {
		add_filter( 'woocommerce_shop_manager_editable_roles', '__return_null' );

		$this->assertFalse( $this->actor_can( 'shop_manager', 'customer', 'edit_user' ), 'A shop manager should not edit customers without a valid list of editable roles' );
		$this->assertSame( array(), $this->editable_role_slugs( 'shop_manager' ), 'A shop manager should assign no role without a valid list of editable roles' );
	}

	/**
	 * @testdox The administrator role keeps its protection and its access on a site that removed `promote_users` from it.
	 */
	public function test_administrator_role_still_counts_without_promote_users(): void {
		$administrator_role = get_role( 'administrator' );
		$administrator_role->remove_cap( 'promote_users' );

		try {
			$this->assertFalse( $this->actor_can( 'user_manager', 'administrator', 'edit_user' ), 'A user manager should not edit administrators' );
			$this->assertFalse( $this->actor_can( 'user_manager', 'administrator', 'delete_user' ), 'A user manager should not delete administrators' );
			$this->assertNotContains( 'administrator', $this->editable_role_slugs( 'user_manager' ), 'A user manager should not assign the administrator role' );
			$this->assertTrue( $this->actor_can( 'administrator', 'administrator', 'edit_user' ), 'Administrators should still edit other administrators' );
			$this->assertContains( 'administrator', $this->editable_role_slugs( 'administrator' ), 'Administrators should still assign the administrator role' );
		} finally {
			// The role registry lives in memory as well as in the rolled-back option.
			$administrator_role->add_cap( 'promote_users' );
		}
	}

	/**
	 * @testdox A list of assignable roles that is not an array is returned untouched.
	 */
	public function test_assignable_roles_that_are_not_an_array_are_returned_untouched(): void {
		$this->assertNull( wc_modify_editable_roles( null ), 'A list that is not an array should be returned untouched' );
	}

	/**
	 * @testdox On multisite, `promote_users` decides removal and role assignment, which the guard still controls.
	 */
	public function test_multisite_promote_users_controls_removal_and_role_assignment(): void {
		$this->skipWithoutMultisite();

		$this->assertTrue( $this->actor_can( 'webmaster', 'administrator', 'promote_user' ), 'An administrator copy should promote administrators' );
		$this->assertTrue( $this->actor_can( 'user_manager', 'editor', 'remove_user' ), 'A user manager should remove ordinary users' );
		$this->assertFalse( $this->actor_can( 'user_manager', 'webmaster', 'remove_user' ), 'A user manager should not remove users with an administrator-like role' );
		$this->assertContains( 'administrator', $this->editable_role_slugs( 'webmaster' ), 'An administrator copy should be able to assign the administrator role' );
		$this->assertNotContains( 'webmaster', $this->editable_role_slugs( 'user_manager' ), 'A user manager should not be able to assign an administrator-like role' );
	}
}
