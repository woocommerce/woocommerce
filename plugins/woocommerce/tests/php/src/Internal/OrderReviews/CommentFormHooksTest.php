<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\OrderReviews;

use Automattic\WooCommerce\Internal\OrderReviews\CommentFormHooks;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the product review form's hooks on the Review Order page.
 */
class CommentFormHooksTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Plugins add their fields once to the Review Order form: $_dataName.
	 *
	 * @testWith [true, "comment_form_after_fields", "comment_form_logged_in_after"]
	 *           [false, "comment_form_logged_in_after", "comment_form_after_fields"]
	 *
	 * @param bool   $as_guest Whether a guest opens the page.
	 * @param string $runs     Hook that runs for this visitor.
	 * @param string $skipped  Hook that is only for the other kind of visitor.
	 */
	public function test_product_form_hooks_run_once_around_the_submit_button( bool $as_guest, string $runs, string $skipped ): void {
		$product = WC_Helper_Product::create_simple_product();
		$user_id = $as_guest ? 0 : self::factory()->user->create();
		$order   = OrderHelper::create_order( $user_id, $product );
		$order->add_product( WC_Helper_Product::create_simple_product(), 1 );
		$order->save();
		wp_set_current_user( $user_id );
		$page_id         = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$GLOBALS['post'] = get_post( $page_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the page being viewed.
		$types           = array();
		foreach ( array( 'comment_form_top', $runs, $skipped, 'comment_form' ) as $hook ) {
			add_action(
				$hook,
				function () use ( $hook, &$types ) {
					$types[] = get_post_type();
					echo '[' . esc_html( $hook ) . ']';
				}
			);
		}
		foreach ( array( 'comment_form_field_comment', 'comment_form_submit_button', 'comment_form_submit_field' ) as $hook ) {
			add_filter(
				$hook,
				function ( $markup ) use ( $hook ) {
					return $markup . "[$hook]";
				}
			);
		}

		$html = wc_get_template_html( 'order/customer-review-order.php', array( 'order' => $order ) );

		preg_match_all( '/\[(comment_form\w*)\]|(<button name="submit_reviews")/', $html, $found );
		$this->assertSame(
			array( '[comment_form_top]', "[$runs]", '[comment_form_field_comment]', '<button name="submit_reviews"', '[comment_form_submit_button]', '[comment_form_submit_field]', '[comment_form]' ),
			$found[0]
		);
		$this->assertSame( array( 'product' ), array_unique( $types ) );
		$this->assertSame( $page_id, get_the_ID() );
	}

	/**
	 * @testdox Someone signed in who reviews a guest order gets a guest's fields, also after a plugin fails.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $fails Whether a plugin throws while it prints its field.
	 */
	public function test_guest_order_shows_a_guests_fields( bool $fails ): void {
		$order   = OrderHelper::create_order( 0 );
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$page_id         = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$GLOBALS['post'] = get_post( $page_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the page being viewed.
		$seen            = null;
		add_action(
			'comment_form_after_fields',
			function () use ( &$seen, $fails ) {
				$seen = get_current_user_id();
				if ( $fails ) {
					throw new \RuntimeException( 'Plugin failed.' );
				}
			}
		);

		wc_get_template_html( 'order/customer-review-order.php', array( 'order' => $order ) );

		$this->assertSame( 0, $seen );
		$this->assertSame( $user_id, get_current_user_id() );
		$this->assertSame( $page_id, get_the_ID() );
	}

	/**
	 * @testdox What a plugin adds to the comment field is printed, but not a whole comment field.
	 *
	 * @testWith ["", ""]
	 *           ["<label for=\"comment\">Text <b>*</b></label><textarea id='c' name='comment' rows=\"2\">\nx</textarea>", ""]
	 *           ["<textarea name=comment></textarea>", ""]
	 *           ["<textarea name=\"comment_token\"></textarea>", "<textarea name=\"comment_token\"></textarea>"]
	 *
	 * @param string $field   What the plugin returns before its CAPTCHA.
	 * @param string $printed What is left of that.
	 */
	public function test_comment_field_of_a_plugin_is_left_out( string $field, string $printed ): void {
		add_filter(
			'comment_form_field_comment',
			function () use ( $field ) {
				return $field . '<i>CAPTCHA</i>';
			}
		);

		ob_start();
		CommentFormHooks::render_submit( 'button', 'Submit', WC_Helper_Product::create_simple_product()->get_id(), true );
		$html = (string) ob_get_clean();

		$this->assertStringStartsWith( $printed . '<i>CAPTCHA</i><button', $html );
	}

	/**
	 * @testdox A plugin that fails on $hook leaves the submit button and the fields added on other hooks.
	 *
	 * @testWith ["comment_form_top"]
	 *           ["comment_form_before_fields"]
	 *           ["comment_form_after_fields"]
	 *           ["comment_form_logged_in_after"]
	 *           ["comment_form_field_comment"]
	 *           ["comment_form_submit_button"]
	 *           ["comment_form_submit_field"]
	 *           ["comment_form"]
	 *
	 * @param string $hook Hook the plugin fails on.
	 */
	public function test_failing_plugin_leaves_the_rest_of_the_form( string $hook ): void {
		$post_id = WC_Helper_Product::create_simple_product()->get_id();
		$level   = ob_get_level();
		add_filter(
			$hook,
			function () {
				ob_start();
				throw new \RuntimeException( 'Internal detail.' );
			}
		);
		$other = 'comment_form' === $hook ? 'comment_form_top' : 'comment_form';
		add_action(
			$other,
			function () {
				echo '[CAPTCHA]';
			}
		);

		ob_start();
		CommentFormHooks::render_submit( 'button', 'Submit', $post_id, 'comment_form_logged_in_after' !== $hook );
		$html = (string) ob_get_clean();

		$this->assertSame( $level, ob_get_level() );
		$this->assertStringContainsString( '[CAPTCHA]', $html );
		$this->assertStringContainsString( '<button name="submit_reviews"', $html );
		$this->assertStringNotContainsString( 'Internal detail.', $html );
	}

	/**
	 * @testdox The submit button stays when a plugin's filter returns nothing usable.
	 */
	public function test_submit_button_survives_a_broken_filter(): void {
		$order = OrderHelper::create_order( 0 );
		wp_set_current_user( 0 );
		add_filter( 'comment_form_submit_button', '__return_null' );
		add_filter( 'comment_form_submit_field', '__return_null' );
		add_filter( 'comment_form_field_comment', '__return_null' );

		$html = wc_get_template_html( 'order/customer-review-order.php', array( 'order' => $order ) );

		$this->assertStringContainsString( 'woocommerce-review-order__submit button', $html );
	}
}
