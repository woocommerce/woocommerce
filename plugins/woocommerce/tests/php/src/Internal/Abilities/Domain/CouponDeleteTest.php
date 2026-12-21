<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Abilities\ValidationContext;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Unit_Test_Case;

/**
 * Tests for the coupon-delete ability.
 */
class CouponDeleteTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * An administrator, who may delete any coupon, that every test starts as.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Create the shared administrator.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Log in as the shared administrator with Core's resources registered.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->isolate_extensible_abilities();
		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * @testdox Should move a coupon to the trash by default, refuse to trash it again, and still delete it with force.
	 */
	public function test_trashes_a_coupon_by_default(): void {
		$coupon = $this->create_coupon( 'blackfriday' );

		$first   = $this->execute( array( 'id' => $coupon->get_id() ) );
		$trashed = get_post_status( $coupon->get_id() );
		$second  = wp_get_ability( 'woocommerce/coupon-delete' )->execute( array( 'id' => $coupon->get_id() ) );
		$deleted = $this->execute(
			array(
				'id'    => $coupon->get_id(),
				'force' => true,
			)
		);

		$this->assertArrayHasKey( 'id', $first );
		$this->assertSame( $coupon->get_id(), $first['id'] );
		$this->assertArrayHasKey( 'status', $first );
		$this->assertSame( 'trash', $first['status'] );
		$this->assertSame( 'trash', $trashed );
		$this->assertWPError( $second );
		$this->assertSame( 'woocommerce_ability_coupon_already_trashed', $second->get_error_code() );
		$this->assertSame( 409, $second->get_error_data()['status'] );
		$this->assertSame( 'deleted', $deleted['status'] );
		$this->assertNull( get_post( $coupon->get_id() ) );
	}

	/**
	 * @testdox Should delete a published coupon for good when force is true.
	 */
	public function test_force_deletes_a_coupon(): void {
		$coupon = $this->create_coupon( 'gone' );

		$result = $this->execute(
			array(
				'id'    => $coupon->get_id(),
				'force' => true,
			)
		);

		$this->assertSame( $coupon->get_id(), $result['id'] );
		$this->assertSame( 'deleted', $result['status'] );
		$this->assertNull( get_post( $coupon->get_id() ) );
	}

	/**
	 * @testdox Should refuse to trash a coupon when the trash is disabled, and still delete it with force.
	 */
	public function test_refuses_trash_when_trash_is_disabled(): void {
		$coupon = $this->create_coupon( 'notrash' );
		add_filter( 'woocommerce_coupon_object_trashable', '__return_false' );

		$refused = wp_get_ability( 'woocommerce/coupon-delete' )->execute( array( 'id' => $coupon->get_id() ) );
		$deleted = $this->execute(
			array(
				'id'    => $coupon->get_id(),
				'force' => true,
			)
		);

		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_ability_coupon_trash_not_supported', $refused->get_error_code() );
		$this->assertSame( 'deleted', $deleted['status'] );
	}

	/**
	 * @testdox Should refuse to trash a coupon when the trash filter returns something other than true.
	 */
	public function test_refuses_trash_when_the_trash_filter_returns_a_non_boolean(): void {
		$coupon = $this->create_coupon( 'filtererror' );
		add_filter( 'woocommerce_coupon_object_trashable', static fn() => new \WP_Error( 'nope' ) );

		$refused = wp_get_ability( 'woocommerce/coupon-delete' )->execute( array( 'id' => $coupon->get_id() ) );

		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_ability_coupon_trash_not_supported', $refused->get_error_code() );
		$this->assertSame( 'publish', get_post_status( $coupon->get_id() ) );
	}

	/**
	 * @testdox Should return a not-found error for an ID that is not a coupon.
	 */
	public function test_returns_not_found_for_an_unknown_id(): void {
		$product = \WC_Helper_Product::create_simple_product();

		$result = wp_get_ability( 'woocommerce/coupon-delete' )->execute( array( 'id' => $product->get_id() ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_coupon_not_found', $result->get_error_code() );
		$this->assertInstanceOf( \WC_Product::class, wc_get_product( $product->get_id() ), 'A non-coupon ID should be left alone.' );
	}

	/**
	 * @testdox Should trash a coupon that an order used, and leave the coupon line of that order unchanged.
	 */
	public function test_trashing_a_used_coupon_keeps_the_order_discount(): void {
		$coupon = $this->create_coupon( 'used' );
		$order  = \WC_Helper_Order::create_order();
		$order->apply_coupon( 'used' );
		$discount = $order->get_discount_total();

		$result = $this->execute( array( 'id' => $coupon->get_id() ) );
		$order  = wc_get_order( $order->get_id() );

		$this->assertSame( 'trash', $result['status'] );
		$this->assertSame( array( 'used' ), $order->get_coupon_codes() );
		$this->assertSame( $discount, $order->get_discount_total() );
	}

	/**
	 * @testdox Should let a shop manager delete a coupon and refuse a customer.
	 */
	public function test_checks_the_delete_capability(): void {
		$coupon  = $this->create_coupon( 'roles' );
		$ability = wp_get_ability( 'woocommerce/coupon-delete' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$refused = $ability->execute( array( 'id' => $coupon->get_id() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$trashed = $this->execute( array( 'id' => $coupon->get_id() ) );

		$this->assertWPError( $refused );
		$this->assertSame( 'ability_invalid_permissions', $refused->get_error_code() );
		$this->assertSame( 'trash', $trashed['status'] );
	}

	/**
	 * @testdox Should treat an unknown coupon ID like another user's coupon, so a user who may edit but not delete coupons gets no hint that the ID is free.
	 */
	public function test_checks_delete_access_for_an_unknown_coupon_id(): void {
		$coupon  = $this->create_coupon( 'probe' );
		$ability = wp_get_ability( 'woocommerce/coupon-delete' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		wp_get_current_user()->add_cap( 'edit_shop_coupons' );
		wp_get_current_user()->add_cap( 'edit_others_shop_coupons' );

		$existing = $ability->check_permissions( array( 'id' => $coupon->get_id() ) );
		$unknown  = $ability->check_permissions( array( 'id' => PHP_INT_MAX ) );
		wp_get_current_user()->add_cap( 'delete_others_shop_coupons' );
		$unknown_with_delete = $ability->check_permissions( array( 'id' => PHP_INT_MAX ) );

		$this->assertFalse( $existing );
		$this->assertFalse( $unknown, 'Edit access alone should not pass for an unknown ID.' );
		$this->assertTrue( $unknown_with_delete );
	}

	/**
	 * @testdox Should report a failure and keep the coupon when another plugin stops the delete.
	 */
	public function test_reports_a_delete_that_did_not_happen(): void {
		$coupon = $this->create_coupon( 'stuck' );
		add_filter( 'pre_trash_post', '__return_false' );

		$result = wp_get_ability( 'woocommerce/coupon-delete' )->execute( array( 'id' => $coupon->get_id() ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_coupon_delete_failed', $result->get_error_code() );
		$this->assertSame( 'publish', get_post_status( $coupon->get_id() ) );
	}

	/**
	 * @testdox Should let a validator refuse a delete, and then keep the coupon.
	 */
	public function test_a_validator_can_refuse_a_delete(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'coupon',
						'namespace' => 'test-ext',
						'callback'  => static fn( ValidationContext $context ) => $context->deleting() && 'keep' === $context->object()->get_code()
							? new \WP_Error( 'test_keep', 'Keep it.' )
							: null,
					)
				);
			}
		);
		$kept = $this->create_coupon( 'keep' );

		$result = wp_get_ability( 'woocommerce/coupon-delete' )->execute(
			array(
				'id'    => $kept->get_id(),
				'force' => true,
			)
		);

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_keep', $result->get_error_code() );
		$this->assertSame( 'publish', get_post_status( $kept->get_id() ) );
	}

	/**
	 * Create a published coupon.
	 *
	 * @param string $code Coupon code.
	 * @return \WC_Coupon
	 */
	private function create_coupon( string $code ): \WC_Coupon {
		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_amount( 10 );
		$coupon->save();

		return $coupon;
	}

	/**
	 * Execute the ability and check it succeeded.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	private function execute( array $input ): array {
		$result = wp_get_ability( 'woocommerce/coupon-delete' )->execute( $input );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}
}
