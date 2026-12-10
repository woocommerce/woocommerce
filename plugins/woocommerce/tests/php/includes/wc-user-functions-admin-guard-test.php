<?php
declare( strict_types = 1 );

/**
 * Tests for the guard that stops non-administrators from managing administrators:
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
			'hr_manager',
			array(
				'read'          => true,
				'list_users'    => true,
				'edit_users'    => true,
				'delete_users'  => true,
				'remove_users'  => true,
				'promote_users' => true,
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
	 * @testdox A copy of the administrator role can manage administrators and assign their role.
	 */
	public function test_administrator_copy_can_manage_administrators(): void {
		$this->assertTrue( $this->actor_can( 'webmaster', 'administrator', 'edit_user' ), 'An administrator copy should edit administrators' );
		$this->assertTrue( $this->actor_can( 'webmaster', 'administrator', 'delete_user' ), 'An administrator copy should delete administrators' );
		$this->assertContains( 'administrator', $this->editable_role_slugs( 'webmaster' ), 'An administrator copy should assign the administrator role' );
	}

	/**
	 * @testdox A role that can promote users and activate plugins counts as an administrator even without the other administrator capabilities.
	 */
	public function test_role_with_both_capabilities_can_manage_administrators(): void {
		$this->add_test_role(
			'site_manager',
			array(
				'read'             => true,
				'list_users'       => true,
				'edit_users'       => true,
				'promote_users'    => true,
				'activate_plugins' => true,
			)
		);

		$this->assertTrue( $this->actor_can( 'site_manager', 'administrator', 'edit_user' ), 'The role should edit administrators' );
		$this->assertContains( 'administrator', $this->editable_role_slugs( 'site_manager' ), 'The role should assign the administrator role' );
	}

	/**
	 * @testdox A role with only one of the two capabilities cannot manage administrators or assign their role.
	 *
	 * @testWith ["promote_users"]
	 *           ["activate_plugins"]
	 *
	 * @param string $capability The one capability of the pair that the role has.
	 */
	public function test_role_with_one_capability_cannot_manage_administrators( string $capability ): void {
		$this->add_test_role(
			'partial_manager',
			array(
				'read'       => true,
				'list_users' => true,
				'edit_users' => true,
				$capability  => true,
			)
		);

		$this->assertFalse( $this->actor_can( 'partial_manager', 'administrator', 'edit_user' ), 'The role should not edit administrators' );
		$this->assertNotContains( 'administrator', $this->editable_role_slugs( 'partial_manager' ), 'The role should not assign the administrator role' );
		$this->assertTrue( $this->actor_can( 'partial_manager', 'editor', 'edit_user' ), 'The role should still edit other users' );
	}

	/**
	 * @testdox Users with an administrator-like role are protected like administrators.
	 */
	public function test_administrator_like_role_is_protected_like_administrators(): void {
		$assignable = $this->editable_role_slugs( 'hr_manager' );
		$this->assertNotContains( 'webmaster', $assignable, 'A user manager should not assign an administrator-like role' );
		$this->assertContains( 'editor', $assignable, 'A user manager should still assign other roles' );
		$this->assertContains( 'hr_manager', $assignable, 'A user manager should still assign a role that only promotes users' );

		$this->assertTrue( $this->actor_can( 'administrator', 'webmaster', 'edit_user' ), 'Administrators should edit users with an administrator-like role' );
		$this->assertTrue( $this->actor_can( 'webmaster', 'webmaster', 'edit_user' ), 'Users with an administrator-like role should edit each other' );
	}

	/**
	 * @testdox A user manager cannot edit, delete, remove or promote administrators or users with an administrator-like role.
	 *
	 * @testWith ["edit_user"]
	 *           ["delete_user"]
	 *           ["remove_user"]
	 *           ["promote_user"]
	 *
	 * @param string $cap The user meta capability to check.
	 */
	public function test_user_manager_cannot_manage_administrator_like_users( string $cap ): void {
		$this->assertTrue( $this->actor_can( 'hr_manager', 'editor', $cap ), 'A user manager should manage ordinary users' );
		$this->assertFalse( $this->actor_can( 'hr_manager', 'webmaster', $cap ), 'A user manager should not manage users with an administrator-like role' );
		$this->assertFalse( $this->actor_can( 'hr_manager', 'administrator', $cap ), 'A user manager should not manage administrators' );
	}

	/**
	 * @testdox Shop managers cannot manage users with an administrator-like role or assign it.
	 */
	public function test_shop_manager_cannot_manage_administrator_like_role(): void {
		add_filter( 'woocommerce_shop_manager_editable_roles', fn() => array( 'customer', 'webmaster' ) );

		$this->assertFalse( $this->actor_can( 'shop_manager', 'webmaster', 'edit_user' ), 'A shop manager should not edit users with an administrator-like role' );
		$this->assertNotContains( 'webmaster', $this->editable_role_slugs( 'shop_manager' ), 'A shop manager should not assign an administrator-like role' );
		$this->assertTrue( $this->actor_can( 'shop_manager', 'customer', 'edit_user' ), 'A shop manager should still edit customers' );
	}

	/**
	 * @testdox An administrator-like role with a numeric slug, which WordPress keeps as an integer, counts on both sides of the guard.
	 */
	public function test_numeric_role_slug_counts_on_both_sides(): void {
		$this->add_test_role( '123', get_role( 'administrator' )->capabilities );

		$this->assertTrue( $this->actor_can( '123', 'administrator', 'edit_user' ), 'A numeric administrator-like role should edit administrators' );
		$this->assertFalse( $this->actor_can( 'hr_manager', '123', 'edit_user' ), 'A user manager should not edit users with a numeric administrator-like role' );
		$this->assertNotContains( '123', $this->editable_role_slugs( 'hr_manager' ), 'A user manager should not assign a numeric administrator-like role' );
	}

	/**
	 * @testdox A role list that another plugin turned into something other than an array is passed through untouched.
	 */
	public function test_non_array_role_list_is_passed_through(): void {
		wp_set_current_user( $this->create_user( 'hr_manager' ) );

		$this->assertNull( wc_modify_editable_roles( null ) );
	}

	/**
	 * @testdox On multisite, an administrator-like role decides promotion and role assignment, which the guard still controls.
	 */
	public function test_multisite_administrator_like_role_controls_promotion_and_role_assignment(): void {
		$this->skipWithoutMultisite();

		$this->assertTrue( $this->actor_can( 'webmaster', 'administrator', 'promote_user' ), 'An administrator copy should promote administrators' );
		$this->assertTrue( $this->actor_can( 'administrator', 'webmaster', 'promote_user' ), 'Site administrators should promote users with an administrator-like role' );
		$this->assertFalse( $this->actor_can( 'hr_manager', 'webmaster', 'promote_user' ), 'A user manager should not promote users with an administrator-like role' );
		$this->assertFalse( $this->actor_can( 'hr_manager', 'administrator', 'promote_user' ), 'A user manager should not promote administrators' );
		$this->assertContains( 'administrator', $this->editable_role_slugs( 'webmaster' ), 'An administrator copy should be able to assign the administrator role' );
		$this->assertContains( 'administrator', $this->editable_role_slugs( 'administrator' ), 'Site administrators should be able to assign the administrator role' );
		$this->assertNotContains( 'webmaster', $this->editable_role_slugs( 'hr_manager' ), 'A user manager should not be able to assign an administrator-like role' );
	}
}
