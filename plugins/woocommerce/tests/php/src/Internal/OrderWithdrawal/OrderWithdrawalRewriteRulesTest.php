<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\OrderWithdrawal;

use Automattic\WooCommerce\Internal\OrderWithdrawal\OrderWithdrawalController;
use Automattic\WooCommerce\Internal\OrderWithdrawal\OrderWithdrawalEndpoint;
use WC_Unit_Test_Case;

/**
 * Tests for order withdrawal endpoint rewrite rules.
 */
class OrderWithdrawalRewriteRulesTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var OrderWithdrawalController
	 */
	private $sut;

	/**
	 * Original rewrite state.
	 *
	 * @var \WP_Rewrite
	 */
	private $original_rewrite;

	/**
	 * Prepare the controller and isolate rewrite state.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->original_rewrite = clone $GLOBALS['wp_rewrite'];
		$this->sut              = wc_get_container()->get( OrderWithdrawalController::class );
	}

	/**
	 * Restore rewrite state.
	 */
	public function tearDown(): void {
		$GLOBALS['wp_rewrite'] = $this->original_rewrite; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the rewrite state changed by these tests.
		parent::tearDown();
	}

	/**
	 * @testdox Only bare withdrawal URLs resolve, while other endpoints retain their trailing values.
	 * @dataProvider provide_endpoint_requests
	 *
	 * @param string $slug      Configured withdrawal slug.
	 * @param string $path      Requested path relative to the account page.
	 * @param bool   $is_404    Whether the request should be a 404.
	 * @param bool   $on_front Whether My Account is the front page.
	 */
	public function test_endpoint_requests( string $slug, string $path, bool $is_404, bool $on_front = false ): void {
		global $wp_rewrite, $wp;

		update_option( 'woocommerce_feature_order_withdrawal_enabled', 'yes' );
		update_option( OrderWithdrawalEndpoint::ENDPOINT_OPTION, $slug );
		$this->sut->register_feature_hooks();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( 0 );

		$account_page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'my-account',
				'post_title'  => 'My Account',
			)
		);
		update_option( 'woocommerce_myaccount_page_id', $account_page_id );
		if ( $on_front ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $account_page_id );
		}

		WC()->query->add_endpoints();
		$wp_rewrite->flush_rules( false );
		$url = home_url( ( $on_front ? '/' : '/my-account/' ) . $path );

		$this->go_to( $url );

		$this->assertSame( $is_404, is_404(), 'Unexpected 404 status for ' . $url );
		if ( $is_404 ) {
			$this->assertStringNotContainsString( '&' . $slug . '=', $wp->matched_query, 'Invalid paths should not match a withdrawal rewrite rule.' );
			$this->assertEmpty( redirect_canonical( $url, false ), 'Invalid paths should not redirect to a valid endpoint.' );
		} elseif ( 0 === strpos( $path, 'orders/' ) ) {
			$this->assertSame( '2', $wp->query_vars['orders'], 'Other endpoints should still accept trailing values.' );
		} else {
			$this->assertArrayHasKey( OrderWithdrawalEndpoint::ENDPOINT_KEY, $wp->query_vars, 'The bare withdrawal endpoint should resolve for guests.' );
			$this->assertSame( '', $wp->query_vars[ OrderWithdrawalEndpoint::ENDPOINT_KEY ], 'Withdrawal URLs should have an empty endpoint value.' );
		}
	}

	/**
	 * Requests for default and customized endpoint slugs.
	 *
	 * @return array<string,array>
	 */
	public function provide_endpoint_requests(): array {
		$requests = array();
		foreach ( array( 'withdraw-order', 'custom-withdrawal' ) as $slug ) {
			foreach ( array( false, true ) as $on_front ) {
				$prefix = $slug . ( $on_front ? ' front page ' : ' account page ' );
				foreach ( array( '', '/', '/extra/', '/0/', '/extra/nested/', '/extra/?withdraw-order=' ) as $suffix ) {
					$requests[ $prefix . $suffix ] = array( $slug, $slug . $suffix, ! in_array( $suffix, array( '', '/' ), true ), $on_front );
				}
				$requests[ $prefix . 'other endpoint' ] = array( $slug, 'orders/2/', false, $on_front );
			}
		}
		return $requests;
	}

	/**
	 * @testdox The rewrite filter is not registered when order withdrawal is disabled.
	 */
	public function test_disabled_feature_does_not_register_rewrite_filter(): void {
		update_option( 'woocommerce_feature_order_withdrawal_enabled', 'no' );

		$this->sut->register_feature_hooks();

		$this->assertFalse( has_filter( 'rewrite_rules_array', array( $this->sut, 'handle_rewrite_rules_array' ) ), 'Disabled order withdrawal should not change rewrite rules.' );
	}
}
