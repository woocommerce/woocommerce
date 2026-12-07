<?php
namespace Automattic\WooCommerce\StoreApi\Schemas\V1;

use Automattic\WooCommerce\Blocks\Utils\ProductDescriptionUtils;
use Automattic\WooCommerce\StoreApi\Utilities\ProductItemTrait;
use Automattic\WooCommerce\StoreApi\Utilities\QuantityLimits;

/**
 * CartItemSchema class.
 */
class CartItemSchema extends ItemSchema {
	use ProductItemTrait;

	/**
	 * The schema item name.
	 *
	 * @var string
	 */
	protected $title = 'cart_item';

	/**
	 * The schema item identifier.
	 *
	 * @var string
	 */
	const IDENTIFIER = 'cart-item';

	/**
	 * Get the cart item schema properties.
	 *
	 * @since 11.3.0
	 *
	 * @return array
	 */
	public function get_properties() {
		$properties                    = parent::get_properties();
		$properties['parent_item_key'] = [
			'description' => __( 'Key of the parent cart item, or null if this item is standalone.', 'woocommerce' ),
			'type'        => [ 'string', 'null' ],
			'context'     => [ 'view', 'edit' ],
			'readonly'    => true,
			'default'     => null,
		];

		return $properties;
	}

	/**
	 * Convert a WooCommerce cart item to a response object with its declared parent item key.
	 *
	 * @param array $cart_item Cart item array.
	 * @return array
	 */
	public function get_item_response( $cart_item ) {
		$product = $cart_item['data'] ?? false;

		if ( ! $product instanceof \WC_Product ) {
			return [];
		}

		/**
		 * Filter the product permalink.
		 *
		 * This is a hook taken from the legacy cart/mini-cart templates that allows the permalink to be changed for a
		 * product. This is specific to the cart endpoint.
		 *
		 * @since 9.9.0
		 *
		 * @param string $product_permalink Product permalink.
		 * @param array  $cart_item         Cart item array.
		 * @param string $cart_item_key     Cart item key.
		 */
		$product_permalink = apply_filters( 'woocommerce_cart_item_permalink', $product->get_permalink(), $cart_item, $cart_item['key'] );
		$price_decimals    = wc_get_price_decimals();

		return [
			'key'                  => $cart_item['key'],
			'parent_item_key'      => $this->get_parent_item_key( $cart_item ),
			'id'                   => $product->get_id(),
			'type'                 => $product->get_type(),
			'quantity'             => wc_stock_amount( $cart_item['quantity'] ),
			'quantity_limits'      => (object) ( new QuantityLimits() )->get_cart_item_quantity_limits( $cart_item ),
			'name'                 => $this->prepare_html_response( $product->get_title() ),
			'short_description'    => $this->prepare_html_response(
				ProductDescriptionUtils::guarded_format(
					$product,
					function () use ( $product ) {
						return wc_format_content( wp_kses_post( $product->get_short_description() ) );
					}
				)
			),
			'description'          => $this->prepare_html_response(
				ProductDescriptionUtils::guarded_format(
					$product,
					function () use ( $product ) {
						return wc_format_content( wp_kses_post( $product->get_description() ) );
					}
				)
			),
			'sku'                  => $this->prepare_html_response( $product->get_sku() ),
			'low_stock_remaining'  => $this->get_low_stock_remaining( $product ),
			'backorders_allowed'   => (bool) $product->backorders_allowed(),
			'show_backorder_badge' => (bool) $product->backorders_require_notification() && $product->is_on_backorder( $cart_item['quantity'] ),
			'sold_individually'    => $product->is_sold_individually(),
			'permalink'            => $product_permalink,
			'images'               => $this->get_cart_images( $product, $cart_item, $cart_item['key'] ),
			'variation'            => $this->format_variation_data( $cart_item['variation'], $product ),
			'item_data'            => $this->get_item_data( $cart_item ),
			'prices'               => (object) $this->prepare_product_price_response( $product, get_option( 'woocommerce_tax_display_cart' ) ),
			'totals'               => (object) $this->prepare_currency_response(
				[
					'line_subtotal'     => $this->prepare_money_response( $cart_item['line_subtotal'], $price_decimals ),
					'line_subtotal_tax' => $this->prepare_line_tax_response( $cart_item['line_subtotal'], $cart_item['line_subtotal_tax'], $price_decimals ),
					'line_total'        => $this->prepare_money_response( $cart_item['line_total'], $price_decimals ),
					'line_total_tax'    => $this->prepare_line_tax_response( $cart_item['line_total'], $cart_item['line_tax'], $price_decimals ),
				]
			),
			'catalog_visibility'   => $product->get_catalog_visibility(),
			self::EXTENDING_KEY    => $this->get_extended_data( self::IDENTIFIER, $cart_item ),
		];
	}

	/**
	 * Get a line's tax so that the line's amount before tax plus its tax make the line total with tax, rounded once.
	 * Rounded separately, the two can add a penny when tax is rounded at subtotal level and lands on a half penny:
	 * £0.875 + £0.175 shows as £0.88 + £0.18 = £1.06, while the cart charges £1.05.
	 *
	 * @param float|string $amount   Line amount before tax.
	 * @param float|string $tax      Line tax.
	 * @param int          $decimals Price decimals.
	 * @return string Tax in the currency's minor unit.
	 */
	private function prepare_line_tax_response( $amount, $tax, int $decimals ): string {
		$total = (int) $this->prepare_money_response( (float) $amount + (float) $tax, $decimals );

		return (string) ( $total - (int) $this->prepare_money_response( $amount, $decimals ) );
	}

	/**
	 * Get a cart line's declared parent key.
	 *
	 * @since 11.3.0
	 *
	 * @param array $cart_item Cart item array.
	 * @return string|null Parent cart item key, or null when no parent is declared or it is not in the cart.
	 */
	protected function get_parent_item_key( $cart_item ) {
		/**
		 * Filter to declare the parent cart item of a cart line.
		 *
		 * Only a non-empty string is kept; empty strings and other values become null. A key that names no line in the
		 * current cart, or the line's own key, also becomes null. A line with no declared parent counts as a standalone
		 * line. Callbacks that declare no parent for a line should return the value unchanged.
		 *
		 * @since 11.3.0
		 * @see https://github.com/woocommerce/woocommerce/blob/trunk/docs/apis/store-api/extending-store-api/extend-store-api-parent-item.md
		 *
		 * @param string|null $parent_item_key Initially null; may be a value returned by an earlier callback.
		 * @param array       $cart_item       The raw cart item.
		 * @param string      $cart_item_key   The cart item key.
		 * @return string|null The parent item key, or null when no parent is declared or it is not in the cart.
		 */
		$parent_item_key = apply_filters( 'woocommerce_store_api_cart_item_parent_item_key', null, $cart_item, $cart_item['key'] );

		if ( ! is_string( $parent_item_key ) || '' === $parent_item_key || $cart_item['key'] === $parent_item_key ) {
			return null;
		}

		$cart = wc()->cart;

		if ( ! ( $cart instanceof \WC_Cart ) || empty( $cart->get_cart_item( $parent_item_key ) ) ) {
			return null;
		}

		return $parent_item_key;
	}

	/**
	 * Get list of product images for the cart item.
	 *
	 * @param \WC_Product $product       Product instance.
	 * @param array       $cart_item     Cart item array.
	 * @param string      $cart_item_key Cart item key.
	 * @return array
	 */
	protected function get_cart_images( \WC_Product $product, array $cart_item, string $cart_item_key ) {
		$product_images = $this->get_images( $product );

		/**
		 * Filter the cart product images.
		 *
		 * This hook allows the cart item images to be changed. This is specific to the cart endpoint.
		 *
		 * @param array  $product_images  Array of image objects, as defined in ImageAttachmentSchema.
		 * @param array  $cart_item      Cart item array.
		 * @param string $cart_item_key  Cart item key.
		 * @since 9.6.0
		 */
		$filtered_images = apply_filters( 'woocommerce_store_api_cart_item_images', $product_images, $cart_item, $cart_item_key );

		if ( ! is_array( $filtered_images ) || count( $filtered_images ) === 0 ) {
			return $product_images;
		}

		// Return the original images if the filtered image has no ID, or an invalid thumbnail or source URL.
		$valid_images = array();
		$logger       = wc_get_logger();

		foreach ( $filtered_images as $image ) {
			// If id is not set then something is wrong with the image, and further logging would break (it uses the ID).
			if ( ! isset( $image->id ) ) {
				$logger->warning( 'After passing through woocommerce_cart_item_images filter, one of the images did not have an id property.' );
				continue;
			}

			// Check if thumbnail is a valid url.
			if ( empty( $image->thumbnail ) || ! wp_parse_url( $image->thumbnail, PHP_URL_HOST ) ) {
				$logger->warning( sprintf( 'After passing through woocommerce_cart_item_images filter, image with id %s did not have a valid thumbnail property.', $image->id ) );
				continue;
			}

			// Check if src is a valid url.
			if ( empty( $image->src ) || ! wp_parse_url( $image->src, PHP_URL_HOST ) ) {
				$logger->warning( sprintf( 'After passing through woocommerce_cart_item_images filter, image with id %s did not have a valid src property.', $image->id ) );
				continue;
			}

			// Image is valid, add to resulting array.
			$valid_images[] = $image;
		}

		// If there are no valid images remaining, return original array.
		if ( count( $valid_images ) === 0 ) {
			return $product_images;
		}

		// Return the filtered images.
		return $valid_images;
	}

	/**
	 * Format cart item data removing any HTML tag.
	 *
	 * @param array $cart_item Cart item array.
	 * @return array
	 */
	protected function get_item_data( $cart_item ) {
		/**
		 * Filters cart item data.
		 *
		 * Allows extensions to attach their own name/value pairs to a cart item, which the Store
		 * API returns in the item's `item_data` field.
		 *
		 * Set `raw_key` so clients can find your entry without matching a translated label.
		 * Data you do not intend to display belongs in your `extensions` namespace.
		 *
		 * @since 4.3.0
		 *
		 * @internal Matches filter name in WooCommerce core.
		 *
		 * @param array $item_data Cart item data. Empty by default.
		 * @param array $cart_item Cart item array.
		 * @return array
		 */
		$item_data       = apply_filters( 'woocommerce_get_item_data', array(), $cart_item );
		$clean_item_data = [];
		foreach ( $item_data as $data ) {
			// A non-scalar value would fatal in wp_strip_all_tags, so drop the whole entry.
			foreach ( $data as $data_value ) {
				if ( ! is_scalar( $data_value ) ) {
					continue 2;
				}
			}
			$clean_item_data[] = $this->format_item_data_element( $data );
		}
		return $clean_item_data;
	}

	/**
	 * Remove HTML tags from cart item data and set the `hidden` property to `__experimental_woocommerce_blocks_hidden`.
	 *
	 * @param array $item_data_element Individual element of a cart item data.
	 * @return array
	 */
	protected function format_item_data_element( $item_data_element ) {
		if ( array_key_exists( '__experimental_woocommerce_blocks_hidden', $item_data_element ) ) {
			$item_data_element['hidden'] = $item_data_element['__experimental_woocommerce_blocks_hidden'];
		}
		return array_map( 'wp_kses_post', $item_data_element );
	}
}
