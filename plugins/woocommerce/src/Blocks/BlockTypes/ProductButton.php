<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;
use Automattic\WooCommerce\Blocks\Utils\StyleAttributesUtils;
use Automattic\WooCommerce\Blocks\BlockTypes\AddToCartWithOptions\Utils;
use Automattic\WooCommerce\Blocks\Utils\BlocksSharedState;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\Utilities\InCartQuantity;
use Automattic\WooCommerce\Internal\Utilities\ProductUtil;
use Automattic\WooCommerce\Proxies\LegacyProxy;

/**
 * ProductButton class.
 */
class ProductButton extends AbstractBlock {
	use EnableBlockJsonAssetsTrait;

	/**
	 * Block name.
	 *
	 * @var string
	 */
	protected $block_name = 'product-button';

	/**
	 * Register the context.
	 */
	protected function get_block_type_uses_context() {
		return array( 'query', 'queryId', 'postId' );
	}

	/**
	 * Enqueue frontend assets for this block, just in time for rendering.
	 *
	 * @param array    $attributes  Any attributes that currently are available from the block.
	 * @param string   $content    The block content.
	 * @param WP_Block $block    The block object.
	 */
	protected function enqueue_assets( array $attributes, $content, $block ) {
		parent::enqueue_assets( $attributes, $content, $block );

		if ( wp_is_block_theme() ) {
			add_action(
				'wp_enqueue_scripts',
				array( $this, 'dequeue_add_to_cart_scripts' )
			);
		}
	}

	/**
	 * Dequeue the add-to-cart script.
	 * The block uses Interactivity API, it isn't necessary enqueue the add-to-cart script.
	 */
	public function dequeue_add_to_cart_scripts() {
		wp_dequeue_script( 'wc-add-to-cart' );
	}

	/**
	 * Include and render the block.
	 *
	 * @param array     $attributes Block attributes. Default empty array.
	 * @param string    $content    Block content. Default empty string.
	 * @param \WP_Block $block      Block instance.
	 * @return string Rendered block type output.
	 */
	protected function render( $attributes, $content, $block ) {
		// This is work-around so the Product Button block inherits the styles
		// of the core Button block. We render it with the same classes and
		// enqueue its stylesheet.
		wp_enqueue_style( 'wp-block-button' );

		global $product;
		$previous_product = $product;

		// Try to load the product from the block context, if not available,
		// use the global $product.
		$post_id = isset( $block->context['postId'] ) ? $block->context['postId'] : '';
		$post    = $post_id ? wc_get_product( $post_id ) : null;
		if ( $post instanceof \WC_Product ) {
			$product = $post;
		} elseif ( ! $product instanceof \WC_Product ) {
			return '';
		}

		$is_descendant_of_add_to_cart_form = isset( $block->context['woocommerce/isDescendantOfAddToCartWithOptions'] ) ? $block->context['woocommerce/isDescendantOfAddToCartWithOptions'] : false;

		if ( $is_descendant_of_add_to_cart_form && Utils::is_not_purchasable_product( $product ) ) {
			$product = $previous_product;

			return '';
		}

		BlocksSharedState::load_cart_state( 'I acknowledge that using private APIs means my theme or plugin will inevitably break in the next version of WooCommerce' );

		$number_of_items_in_cart  = InCartQuantity::for_product( $product->get_id() );
		$is_product_purchasable   = $this->is_product_purchasable( $product );
		$is_cart_or_checkout_page = $this->is_cart_or_checkout_page();
		$cart_redirect_after_add  = get_option( 'woocommerce_cart_redirect_after_add' ) === 'yes' && ! $is_cart_or_checkout_page;
		$ajax_add_to_cart_enabled = get_option( 'woocommerce_enable_ajax_add_to_cart' ) === 'yes';
		$is_ajax_button           = ( ( $ajax_add_to_cart_enabled && $product->supports( 'ajax_add_to_cart' ) ) || $is_descendant_of_add_to_cart_form ) && $is_product_purchasable && ! $cart_redirect_after_add;
		$html_element             = $is_ajax_button || ( $is_descendant_of_add_to_cart_form && ! $product->is_type( ProductType::EXTERNAL ) ) ? 'button' : 'a';
		$styles_and_classes       = StyleAttributesUtils::get_manual_serialization_styles( $attributes, $block->block_type );
		$classname                = $attributes['className'] ?? '';
		$custom_width_classes     = isset( $attributes['width'] ) ? 'has-custom-width wp-block-button__width-' . $attributes['width'] : '';
		$custom_align_classes     = isset( $attributes['textAlign'] ) ? 'align-' . $attributes['textAlign'] : '';
		$html_classes             = implode(
			' ',
			array_filter(
				array(
					'wp-block-button__link',
					'wp-element-button',
					'wc-block-components-product-button__button',
					$product->is_purchasable() && $product->is_in_stock() ? 'add_to_cart_button' : '',
					$is_ajax_button ? 'ajax_add_to_cart' : '',
					'product_type_' . $product->get_type(),
					esc_attr( $styles_and_classes['classes'] ),
				)
			)
		);

		$add_to_cart_text = null !== $product->add_to_cart_text() ? $product->add_to_cart_text() : __( 'Add to cart', 'woocommerce' );

		if ( $is_descendant_of_add_to_cart_form && null !== $product->single_add_to_cart_text() ) {
			$add_to_cart_text = $product->single_add_to_cart_text();
		}

		$attributes = array(
			'type' => $is_descendant_of_add_to_cart_form ? 'submit' : 'button',
		);

		if ( 'a' === $html_element ) {
			$add_to_cart_url = $product->add_to_cart_url();
			$attributes      = array(
				'href' => esc_url( $add_to_cart_url ),
				'rel'  => '',
			);

			if ( $product->get_permalink() !== $add_to_cart_url ) {
				$attributes['rel'] = 'nofollow';
			}

			if ( $product->is_type( ProductType::EXTERNAL ) ) {
				$attributes['target'] = '_blank';
				$attributes['rel']    = 'nofollow noopener noreferrer';
			}
		}

		$initial_quantity = $is_descendant_of_add_to_cart_form ? 1 : wc_get_container()->get( ProductUtil::class )->get_catalog_add_to_cart_quantity( $product );

		/**
		 * This filter is documented in includes/wc-template-functions.php.
		 *
		 * @since 2.4.11
		 */
		$args = apply_filters(
			'woocommerce_loop_add_to_cart_args',
			array(
				'quantity'   => $initial_quantity,
				'class'      => $html_classes,
				'attributes' => array_merge(
					$attributes,
					array(
						'data-product_id'  => $product->get_id(),
						'data-product_sku' => $product->get_sku(),
						'aria-label'       => ! $is_descendant_of_add_to_cart_form || 'simple' === $product->get_type() ? $product->add_to_cart_description() : null,
					),
				),
			),
			$product
		);

		// Single-product forms take their quantity from the quantity input.
		$default_quantity = 1;
		if ( ! $is_descendant_of_add_to_cart_form && isset( $args['quantity'] ) && is_numeric( $args['quantity'] ) ) {
			$default_quantity = wc_stock_amount( (float) $args['quantity'] );
		}

		if ( ! $is_descendant_of_add_to_cart_form ) {
			$button_data      = wc_get_container()->get( ProductUtil::class )->get_catalog_add_to_cart_button_data( $product, $default_quantity );
			$add_to_cart_text = $button_data['text'] ?? $add_to_cart_text;
			if ( isset( $add_to_cart_url, $args['attributes']['href'] ) && esc_url( $add_to_cart_url ) === $args['attributes']['href'] ) {
				$args['attributes']['href'] = esc_url( $button_data['url'] );
			}
			if ( ( $args['attributes']['aria-label'] ?? null ) === $button_data['original_description'] ) {
				$args['attributes']['aria-label'] = $button_data['description'];
			}
		}

		$context = array(
			'quantityToAdd'    => $default_quantity,
			'addToCartText'    => $add_to_cart_text,
			'tempQuantity'     => $number_of_items_in_cart,
			'animationStatus'  => 'IDLE',
			'inTheCartText'    => $this->get_in_the_cart_text( $product ),
			'noticeId'         => '',
			'hasPressedButton' => false,
		);

		if ( $product->is_type( ProductType::GROUPED ) ) {
			$context['groupedProductIds'] = $product->get_children();
		}

		wp_interactivity_config(
			'woocommerce',
			array(
				'messages' => array(
					'addedToCartText' => __( 'Added to cart', 'woocommerce' ),
				),
			)
		);

		$get_add_to_cart_text = function () {
			$context          = wp_interactivity_get_context();
			$quantity         = $context['tempQuantity'];
			$add_to_cart_text = $context['addToCartText'];

			return $quantity > 0 ? sprintf(
				/* translators: %s: product number. */
				__( '%s in cart', 'woocommerce' ),
				$quantity
			) : $add_to_cart_text;
		};

		wp_interactivity_state(
			'woocommerce/product-button',
			array(
				'addToCartText'      => $get_add_to_cart_text,
				'addToCartAriaLabel' => function () use ( $get_add_to_cart_text ) {
					$context = wp_interactivity_get_context();
					$text    = $get_add_to_cart_text();

					if ( $text === $context['addToCartText'] ) {
						return $context['addToCartAriaLabel'];
					}

					$pos = strpos( $context['inTheCartAriaLabel'], '###' );

					return false !== $pos
						? substr_replace( $context['inTheCartAriaLabel'], $text, $pos, 3 )
						: $context['inTheCartAriaLabel'];
				},
			)
		);

		// The accessible name must keep containing the visible text once it changes to "N in cart" (WCAG 2.5.3).
		if ( isset( $args['attributes']['aria-label'] ) ) {
			$args['attributes']['aria-label'] = wp_strip_all_tags( $args['attributes']['aria-label'] );

			if ( empty( $args['attributes']['aria-label'] ) ) {
				unset( $args['attributes']['aria-label'] );
			} else {
				// Decode so the browser doesn't read entities such as &ldquo; as literal text when it sets the label.
				$context['addToCartAriaLabel'] = html_entity_decode( $args['attributes']['aria-label'], ENT_QUOTES, get_bloginfo( 'charset' ) );
				$context['inTheCartAriaLabel'] = sprintf(
					/* translators: 1: Button text, such as "2 in cart". 2: Button description, such as "Add to cart: “Beanie”". */
					_x( '%1$s, %2$s', 'Product button screen reader label: 1: button text, 2: product description', 'woocommerce' ),
					'###',
					$context['addToCartAriaLabel']
				);
			}
		}

		$div_directives = '
			data-wp-interactive="woocommerce/product-button"
		';

		$context_directives = wp_interactivity_data_wp_context( $context );

		$button_directives = $is_descendant_of_add_to_cart_form ?
			'data-wp-class--disabled="woocommerce/add-to-cart-with-options::!state.isFormValid"
			data-wp-bind--aria-disabled="woocommerce/add-to-cart-with-options::!state.isFormValid"
			data-wp-bind--hidden="woocommerce/add-to-cart-with-options::!state.allowsAddingToCart"
			data-wp-on--click="actions.handlePressedState"' :
			'data-wp-on--click="actions.addCartItem"';
		$anchor_directive  = $is_descendant_of_add_to_cart_form ? '' : 'data-wp-on--click="woocommerce/product-collection::actions.viewProduct"';

		if ( isset( $context['addToCartAriaLabel'] ) ) {
			$button_directives .= ' data-wp-bind--aria-label="state.addToCartAriaLabel"';
		}

		$span_button_directives = '
			data-wp-text="state.addToCartText"
			data-wp-class--wc-block-slide-in="state.slideInAnimation"
			data-wp-class--wc-block-slide-out="state.slideOutAnimation"
			data-wp-on--animationend="actions.handleAnimationEnd"
			data-wp-watch="callbacks.startAnimation"
			data-wp-run="callbacks.syncTempQuantityOnLoad"
		';

		$wrapper_attributes = get_block_wrapper_attributes(
			array(
				'class' => implode(
					' ',
					array_filter(
						array(
							'wp-block-button wc-block-components-product-button',
							esc_attr( $classname . ' ' . $custom_width_classes . ' ' . $custom_align_classes ),
						)
					)
				),
			)
		);

		$button_classes = isset( $args['class'] ) ? esc_attr( $args['class'] . ' wc-interactive' ) : 'wc-interactive';
		if ( $is_descendant_of_add_to_cart_form ) {
			$button_classes             .= ' single_add_to_cart_button';
			$args['attributes']['value'] = $product->get_id();
		}

		$html = strtr(
			'<div {wrapper_attributes}
					{div_directives}
					{context_directives}
				>
					<{html_element}
						class="{button_classes}"
						style="{button_styles}"
						{attributes}
						{button_directives}
					>
					<span {span_button_directives}>{add_to_cart_text}</span>
					</{html_element}>
					{view_cart_html}
				</div>',
			array(
				'{wrapper_attributes}'     => $wrapper_attributes,
				'{html_element}'           => $html_element,
				'{button_classes}'         => $button_classes,
				'{context_directives}'     => $context_directives,
				'{button_styles}'          => esc_attr( $styles_and_classes['styles'] ),
				'{attributes}'             => isset( $args['attributes'] ) ? wc_implode_html_attributes( $args['attributes'] ) : '',
				'{add_to_cart_text}'       => $is_ajax_button ? '' : esc_html( $add_to_cart_text ),
				'{div_directives}'         => $is_ajax_button ? $div_directives : '',
				'{button_directives}'      => $is_ajax_button ? $button_directives : $anchor_directive,
				'{span_button_directives}' => $is_ajax_button ? $span_button_directives : '',
				'{view_cart_html}'         => $is_ajax_button && CartCheckoutUtils::has_cart_page() && ! $is_descendant_of_add_to_cart_form && ! $is_cart_or_checkout_page ? $this->get_view_cart_html() : '',
			)
		);

		if ( ! $is_descendant_of_add_to_cart_form ) {
			/**
			 * Filters the add to cart button HTML.
			 *
			 * @since 8.7.0
			 *
			 * @param string      $html    The add to cart button HTML.
			 * @param \WC_Product $product The product object.
			 * @param array       $args    Arguments used to build the button.
			 */
			$html = apply_filters(
				'woocommerce_loop_add_to_cart_link',
				$html,
				$product,
				$args
			);
		}

		$product = $previous_product;

		return $html;
	}

	/**
	 * Check whether the current page is the cart or checkout page.
	 *
	 * Goes through LegacyProxy so tests can mock the result: once WOOCOMMERCE_CART or WOOCOMMERCE_CHECKOUT
	 * is defined, is_cart() or is_checkout() returns true for the rest of the request.
	 *
	 * @return bool
	 */
	private function is_cart_or_checkout_page(): bool {
		$legacy_proxy = wc_get_container()->get( LegacyProxy::class );

		return (bool) $legacy_proxy->call_function( 'is_cart' ) || (bool) $legacy_proxy->call_function( 'is_checkout' );
	}

	/**
	 * Check if a product is purchasable.
	 *
	 * @param \WC_Product $product The product.
	 * @return boolean The product is purchasable.
	 */
	private function is_product_purchasable( $product ) {
		if ( $product->is_type( ProductType::GROUPED ) ) {
			$grouped_product_ids = $product->get_children();
			if ( ! empty( $grouped_product_ids ) ) {
				_prime_post_caches( $grouped_product_ids );
			}
			foreach ( $grouped_product_ids as $child ) {
				$child_product = wc_get_product( $child );
				if ( ! $child_product instanceof \WC_Product ) {
					continue;
				}
				if ( $child_product->is_purchasable() && $child_product->is_in_stock() ) {
					return true;
				}
			}

			return false;
		}

		return $product->is_purchasable() && $product->is_in_stock();
	}

	/**
	 * Get the inTheCartText text for a given product.
	 *
	 * @param \WC_Product $product The product.
	 * @return string The inTheCartText string.
	 */
	private function get_in_the_cart_text( $product ) {
		if ( $product->is_type( ProductType::GROUPED ) ) {
			return __( 'Added to cart', 'woocommerce' );
		}

		return sprintf(
			/* translators: %s: product number. */
			__( '%s in cart', 'woocommerce' ),
			'###'
		);
	}

	/**
	 * Get the view cart link html.
	 *
	 * @return string The view cart html.
	 */
	private function get_view_cart_html() {
		return sprintf(
			'<span
				hidden
				data-wp-bind--hidden="!state.displayViewCart"
			>
				<a
					href="%1$s"
					class="added_to_cart wc_forward"
					title="%2$s"
				>
					%3$s
				</a>
			</span>',
			esc_url( wc_get_cart_url() ),
			esc_attr__( 'View cart', 'woocommerce' ),
			esc_html__( 'View cart', 'woocommerce' )
		);
	}
}
