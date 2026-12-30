<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\OrderWithdrawal;

use Automattic\WooCommerce\Internal\OrderWithdrawal\OrderWithdrawalController;
use Automattic\WooCommerce\Internal\OrderWithdrawal\OrderWithdrawalEndpoint;
use WC_Unit_Test_Case;

/**
 * Tests for endpoint request validation through WordPress routing.
 */
class OrderWithdrawalRoutingTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var OrderWithdrawalController
	 */
	private $sut;

	/**
	 * Rewrite configuration to restore after each test.
	 *
	 * @var \WP_Rewrite
	 */
	private $original_rewrite;

	/**
	 * Last HTTP response status.
	 *
	 * @var int
	 */
	private $status_code = 0;

	/**
	 * Register a test endpoint on the existing My Account page.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->original_rewrite = clone $GLOBALS['wp_rewrite'];
		$this->sut              = wc_get_container()->get( OrderWithdrawalController::class );

		update_option( 'woocommerce_feature_order_withdrawal_enabled', 'yes' );
		update_option( OrderWithdrawalEndpoint::ENDPOINT_OPTION, 'test-route' );
		$this->sut->register_feature_hooks();
		$this->refresh_endpoint_rewrites();

		add_filter(
			'status_header',
			function ( $header, $code ) {
				$this->status_code = $code;
				return $header;
			},
			10,
			2
		);
	}

	/**
	 * Restore the in-memory rewrite configuration, which database rollback does not reset.
	 */
	public function tearDown(): void {
		$GLOBALS['wp_rewrite'] = $this->original_rewrite; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the rewrite object changed by these tests.
		parent::tearDown();
	}

	/**
	 * @testdox Withdrawal routing accepts bare endpoints and rejects trailing paths despite query-string overrides.
	 *
	 * @testWith ["/my-account/test-route/", false]
	 *           ["/my-account/test-route/invalid/", true]
	 *           ["/my-account/test-route/0/", true]
	 *           ["/my-account/test-route/invalid/?test-route=&orders=1", true]
	 *           ["/my-account/test-route/invalid/?order-withdrawal=", true]
	 *           ["/my-account/test-route/?test-route[]=invalid", true]
	 *           ["/my-account/", false]
	 *
	 * @param string $path      Request path and optional query string.
	 * @param bool   $not_found Whether the URL must return 404.
	 */
	public function test_endpoint_validation( string $path, bool $not_found ): void {
		$url = home_url( $path );
		$this->go_to( $url );

		$this->assertSame( $not_found ? 404 : 200, $this->status_code, 'The response status should match the endpoint path validity.' );
		$this->assertSame( $not_found, is_404(), 'The main query should use the 404 template only for rejected paths.' );

		if ( $not_found ) {
			$this->assertSame( '', WC()->query->get_current_endpoint(), 'Rejected requests must not dispatch any endpoint action.' );
			$this->assertFalse( apply_filters( 'do_redirect_guess_404_permalink', true ), 'Rejected paths must not trigger permalink guessing.' );
			$this->assertNull( redirect_canonical( $url, false ), 'Rejected paths must not redirect to a successful page.' );
		}
	}

	/**
	 * @testdox Withdrawal validation also applies to plain permalinks.
	 *
	 * @testWith ["", false]
	 *           ["invalid", true]
	 *           ["0", true]
	 *
	 * @param string $value     Endpoint query-string value.
	 * @param bool   $not_found Whether the URL must return 404.
	 */
	public function test_plain_permalink_values( string $value, bool $not_found ): void {
		$this->refresh_endpoint_rewrites( '' );
		$url = home_url( '/?page_id=' . wc_get_page_id( 'myaccount' ) . '&test-route=' . $value );

		$this->go_to( $url );

		$this->assertSame( $not_found ? 404 : 200, $this->status_code, 'Plain permalinks should follow the same endpoint value rules.' );
		$this->assertSame( $not_found, is_404(), 'Invalid query-string values should produce a real 404.' );
		if ( $not_found ) {
			$this->assertNull( redirect_canonical( $url, false ), 'A page_id parameter must not redirect a rejected request to My Account.' );
		}
	}

	/**
	 * @testdox Other endpoints retain their existing parameter handling.
	 *
	 * @testWith ["orders/2/"]
	 *           ["view-order/123/"]
	 *
	 * @param string $path Endpoint path relative to My Account.
	 */
	public function test_other_endpoints_are_unchanged( string $path ): void {
		$this->go_to( home_url( '/my-account/' . $path ) );

		$this->assertSame( 200, $this->status_code, 'Other endpoints must retain their existing behavior.' );
		$this->assertFalse( is_404(), 'Unvalidated endpoints must not become 404s.' );
	}

	/**
	 * @testdox An extension short-circuiting status handling cannot bypass withdrawal path validation.
	 */
	public function test_validation_precedes_status_handling(): void {
		add_filter( 'pre_handle_404', '__return_true' );

		$this->go_to( home_url( '/my-account/test-route/invalid/' ) );

		$this->assertTrue( is_404(), 'The query should already be a 404 before status handling can be short-circuited.' );
		$this->assertSame( '', WC()->query->get_current_endpoint(), 'Rejected requests must not dispatch an endpoint.' );
	}

	/**
	 * @testdox POST parameters cannot hide an invalid withdrawal path or supply an invalid endpoint value.
	 *
	 * @testWith ["/my-account/test-route/invalid/", ""]
	 *           ["/my-account/test-route/", "invalid"]
	 *
	 * @param string $path  Request path.
	 * @param string $value POST endpoint value.
	 */
	public function test_post_override_cannot_hide_trailing_path( string $path, string $value ): void {
		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$set_post      = static function ( $do_parse_request ) use ( $value ) {
			$_POST['test-route'] = $value;
			return $do_parse_request;
		};
		add_filter( 'do_parse_request', $set_post );

		try {
			$this->go_to( home_url( $path ) );

			$this->assertSame( $value, $_POST['test-route'] ?? null, 'The POST endpoint value should be present during request parsing.' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Assert the raw test input is preserved.
			$this->assertTrue( is_404(), 'An invalid withdrawal path or POST endpoint value must produce a 404.' );
		} finally {
			remove_filter( 'do_parse_request', $set_post );
			$_POST = $original_post;
		}
	}

	/**
	 * @testdox A withdrawal slug matching a WordPress query variable must not prevent posts from loading.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $pretty_permalink Whether to use the post's pretty permalink.
	 */
	public function test_public_query_var_slug_preserves_post_requests( bool $pretty_permalink ): void {
		update_option( OrderWithdrawalEndpoint::ENDPOINT_OPTION, 'name' );
		$this->refresh_endpoint_rewrites();
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => 'existing-post',
			)
		);

		$this->go_to( $pretty_permalink ? get_permalink( $post_id ) : home_url( '/?name=existing-post' ) );

		$this->assertSame( 200, $this->status_code, 'A post request must not be rejected as a withdrawal request.' );
		$this->assertFalse( is_404(), 'The post should not use the 404 template.' );
		$this->assertSame( $post_id, get_queried_object_id(), 'The requested post should be returned.' );
	}

	/**
	 * @testdox A withdrawal slug matching a WordPress query variable still validates My Account endpoints.
	 *
	 * @testWith ["", false, false]
	 *           ["invalid", true, false]
	 *           ["0", true, false]
	 *           ["invalid/?name=", true, false]
	 *           ["", false, true]
	 *           ["invalid", true, true]
	 *
	 * @param string $value     Endpoint value.
	 * @param bool   $not_found Whether the URL must return 404.
	 * @param bool   $plain     Whether to use plain permalinks.
	 */
	public function test_public_query_var_slug_validates_withdrawal_requests( string $value, bool $not_found, bool $plain ): void {
		update_option( OrderWithdrawalEndpoint::ENDPOINT_OPTION, 'name' );
		$this->refresh_endpoint_rewrites( $plain ? '' : '/%postname%/' );
		$url = $plain
			? home_url( '/?page_id=' . wc_get_page_id( 'myaccount' ) . '&name=' . $value )
			: trailingslashit( wc_get_page_permalink( 'myaccount' ) ) . 'name/' . $value;

		$this->go_to( $url );

		$this->assertSame( $not_found ? 404 : 200, $this->status_code, 'Withdrawal validation should still apply when the slug matches a WordPress query variable.' );
		$this->assertSame( $not_found, is_404(), 'Only non-empty withdrawal values should produce a 404.' );
	}

	/**
	 * Regenerate endpoint rewrites after changing permalink or endpoint settings.
	 *
	 * @param string $structure Permalink structure.
	 */
	private function refresh_endpoint_rewrites( string $structure = '/%postname%/' ): void {
		global $wp_rewrite;

		$wp_rewrite->init();
		$wp_rewrite->set_permalink_structure( $structure );
		WC()->query->add_endpoints();
		update_option( 'rewrite_rules', $wp_rewrite->rewrite_rules() );
	}
}
