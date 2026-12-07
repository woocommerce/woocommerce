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

		return array_keys( get_editable_roles() );
	}

	/**
	 * List the webmaster role as a user-management administrator role.
	 */
	private function opt_in_webmaster(): void {
		add_filter(
			'woocommerce_user_management_administrator_roles',
			function ( $roles ) {
				$roles[] = 'webmaster';
				return $roles;
			}
		);
	}

	/**
	 * @testdox A copy of the administrator role can manage administrators and assign their role only once it is listed.
	 */
	public function test_listed_role_can_manage_administrators(): void {
		$this->assertFalse( $this->actor_can( 'webmaster', 'administrator', 'edit_user' ), 'An unlisted administrator clone should not edit administrators' );
		$this->assertNotContains( 'administrator', $this->editable_role_slugs( 'webmaster' ), 'An unlisted administrator clone should not assign the administrator role' );

		$this->opt_in_webmaster();

		$this->assertTrue( $this->actor_can( 'webmaster', 'administrator', 'edit_user' ), 'A listed role should edit administrators' );
		$this->assertContains( 'administrator', $this->editable_role_slugs( 'webmaster' ), 'A listed role should assign the administrator role' );
	}

	/**
	 * @testdox Once a role is listed, only users with a user-management administrator role can manage its users or assign it.
	 */
	public function test_listed_role_is_protected_like_administrators(): void {
		$this->assertTrue( $this->actor_can( 'hr_manager', 'webmaster', 'edit_user' ), 'A user manager should edit users with an unlisted role' );
		$this->assertContains( 'webmaster', $this->editable_role_slugs( 'hr_manager' ), 'A user manager should assign an unlisted role' );

		$this->opt_in_webmaster();

		$this->assertFalse( $this->actor_can( 'hr_manager', 'webmaster', 'edit_user' ), 'A user manager should not edit users with a listed role' );
		$this->assertNotContains( 'webmaster', $this->editable_role_slugs( 'hr_manager' ), 'A user manager should not assign a listed role' );
		$this->assertContains( 'editor', $this->editable_role_slugs( 'hr_manager' ), 'A user manager should still assign unlisted roles' );
		$this->assertTrue( $this->actor_can( 'administrator', 'webmaster', 'edit_user' ), 'Administrators should still edit users with a listed role' );
	}

	/**
	 * @testdox A listed role with a numeric slug, which WordPress keeps as an integer in a user's roles, counts on both sides of the guard.
	 */
	public function test_listed_numeric_role_slug_counts_on_both_sides(): void {
		$this->add_test_role( '123', get_role( 'administrator' )->capabilities );
		add_filter( 'woocommerce_user_management_administrator_roles', fn( $roles ) => array_merge( $roles, array( '123' ) ) );

		$this->assertTrue( $this->actor_can( '123', 'administrator', 'edit_user' ), 'A listed numeric role should edit administrators' );
		$this->assertFalse( $this->actor_can( 'hr_manager', '123', 'edit_user' ), 'A user manager should not edit users with a listed numeric role' );
	}

	/**
	 * @testdox On multisite, a listed role decides promotion and role assignment, which the guard still controls.
	 */
	public function test_multisite_listed_role_controls_promotion_and_role_assignment(): void {
		$this->skipWithoutMultisite();

		$this->assertFalse( $this->actor_can( 'webmaster', 'administrator', 'promote_user' ), 'An unlisted administrator clone should not promote administrators' );
		$this->assertTrue( $this->actor_can( 'hr_manager', 'webmaster', 'promote_user' ), 'A user manager should promote unlisted roles' );

		$this->opt_in_webmaster();

		$this->assertTrue( $this->actor_can( 'webmaster', 'administrator', 'promote_user' ), 'A listed role should promote administrators' );
		$this->assertFalse( $this->actor_can( 'hr_manager', 'webmaster', 'promote_user' ), 'A user manager should not promote users with a listed role' );
		$this->assertContains( 'administrator', $this->editable_role_slugs( 'webmaster' ), 'A listed role should be able to assign the administrator role' );
		$this->assertNotContains( 'webmaster', $this->editable_role_slugs( 'hr_manager' ), 'A user manager should not be able to assign a listed role' );
	}
}
