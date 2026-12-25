<?php
/**
 * Runs the product review form's hooks on the Review Order page.
 *
 * @package WooCommerce\Classes
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\OrderReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Lets plugins that add fields to the product review form, such as CAPTCHA plugins, add them to the Review Order form too.
 *
 * @since 11.5.0
 * @internal
 */
final class CommentFormHooks {

	/**
	 * Print the submit button with the hooks `comment_form()` runs around it.
	 *
	 * They run once for the whole form, because plugins print fixed field names and IDs.
	 *
	 * @since 11.5.0
	 *
	 * @param string $button_class Classes of the submit button.
	 * @param string $label        Text of the submit button.
	 * @param int    $post_id      A product on the form, for plugins that only act on products.
	 * @param bool   $as_guest     Whether the order is reviewed as a guest.
	 */
	public static function render_submit( string $button_class, string $label, int $post_id, bool $as_guest ): void {
		$args = array(
			'id_form'       => 'commentform',
			'class_form'    => 'comment-form',
			// Not `submit`, which would hide the script's own form.submit().
			'id_submit'     => 'woocommerce-review-order-submit',
			'class_submit'  => $button_class,
			'name_submit'   => 'submit_reviews',
			'label_submit'  => $label,
			'submit_button' => '<button name="%1$s" type="submit" id="%2$s" class="%3$s">%4$s</button>',
			'submit_field'  => '%1$s %2$s',
			'format'        => 'html5',
		);

		$button = sprintf(
			$args['submit_button'],
			esc_attr( $args['name_submit'] ),
			esc_attr( $args['id_submit'] ),
			esc_attr( $args['class_submit'] ),
			esc_html( $args['label_submit'] )
		);

		$visitor_id      = get_current_user_id();
		$switch_user     = $as_guest && $visitor_id;
		$original_post   = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- plugins' own form fields, printed as comment_form() does.
		try {
			if ( $switch_user ) {
				// Guest reviews are checked as a guest's, so plugins have to print a guest's fields.
				wp_set_current_user( 0 );
			}

			self::run_hook(
				function () {
					/**
					 * Fires at the top of the comment form, inside the form tag.
					 *
					 * @since 3.0.0
					 */
					do_action( 'comment_form_top' );
				}
			);

			if ( $as_guest ) {
				self::run_hook(
					function () {
						/**
						 * Fires before the comment fields in the comment form.
						 *
						 * @since 3.0.0
						 */
						do_action( 'comment_form_before_fields' );
					}
				);
				self::run_hook(
					function () {
						/**
						 * Fires after the comment fields in the comment form.
						 *
						 * @since 3.0.0
						 */
						do_action( 'comment_form_after_fields' );
					}
				);
			} else {
				self::run_hook(
					function () {
						/**
						 * Fires in the comment form of a signed-in visitor.
						 *
						 * @since 3.0.0
						 *
						 * @param array  $commenter     The visitor's comment cookie details.
						 * @param string $user_identity The visitor's display name.
						 */
						do_action( 'comment_form_logged_in_after', wp_get_current_commenter(), wp_get_current_user()->display_name );
					}
				);
			}

			$added = self::run_hook(
				function () {
					/**
					 * Filters the comment field. Each product has its own here, so only what plugins add is printed.
					 *
					 * @since 3.0.0
					 *
					 * @param string $field Field markup.
					 */
					return apply_filters( 'comment_form_field_comment', '' );
				}
			);
			// Leave out a text field for the comment, which nothing here would read.
			echo is_string( $added ) ? preg_replace( '#<(textarea|label)\b[^>]*\s(?:name|for)=(["\']?)comment\2(?=[\s>])[^>]*>.*?</\1>#is', '', $added ) : '';

			$filtered = self::run_hook(
				function () use ( $button, $args ) {
					/**
					 * Filters the submit button of the comment form.
					 *
					 * @since 4.2.0
					 *
					 * @param string $button Button markup.
					 * @param array  $args   Comment form arguments.
					 */
					return apply_filters( 'comment_form_submit_button', $button, $args );
				}
			);
			$button   = is_string( $filtered ) ? $filtered : $button;

			$filtered = self::run_hook(
				function () use ( $button, $args ) {
					/**
					 * Filters the submit button of the comment form with what surrounds it.
					 *
					 * @since 4.2.0
					 *
					 * @param string $button Field markup.
					 * @param array  $args   Comment form arguments.
					 */
					return apply_filters( 'comment_form_submit_field', $button, $args );
				}
			);
			echo is_string( $filtered ) ? $filtered : $button;

			self::run_hook(
				function () use ( $post_id ) {
					/**
					 * Fires at the bottom of the comment form, inside the form tag.
					 *
					 * @since 1.5.0
					 *
					 * @param int $post_id The product ID.
					 */
					do_action( 'comment_form', $post_id );
				}
			);
		} finally {
			$GLOBALS['post'] = $original_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- puts back what was there.
			if ( $switch_user ) {
				wp_set_current_user( $visitor_id );
			}
		}
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Run one hook, so a plugin made for the product page cannot take down this one. `wp_die()` still ends the page.
	 *
	 * @param callable $hook Runs the hook.
	 * @return mixed What the hook returned, or null when a plugin failed.
	 */
	private static function run_hook( callable $hook ) {
		$buffer_level = ob_get_level();
		try {
			return $hook();
		} catch ( \Throwable $e ) {
			$opened_buffers = ob_get_level() - $buffer_level;
			for ( $i = 0; $i < $opened_buffers; $i++ ) {
				ob_end_clean();
			}
			wc_get_logger()->error(
				sprintf( 'Error while adding plugin fields to the Review Order page: %1$s in %2$s:%3$d', $e->getMessage(), $e->getFile(), $e->getLine() ),
				array( 'source' => 'order-reviews' )
			);
			return null;
		}
	}
}
