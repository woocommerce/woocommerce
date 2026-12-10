<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;

/**
 * The store and the carts the checks trace: every Store API cart route, each kind of change alone and in batches,
 * over carts with simple and variable products, managed stock, products sold individually, taxes off and on, a
 * coupon, calculated shipping, failing requests, a logged-in customer, and a line the server drops when the cart
 * loads. The checkout page holds the checkout block, which makes WooCommerce offer local pickup, and the tax rate
 * has no label, so tax totals fall back to "Tax" or "VAT". The cart with a coupon and shipping runs on a block theme,
 * where WooCommerce looks for the checkout block in the theme's templates. Bank transfer, check and cash on delivery
 * are enabled, so each response works out the payment methods available.
 */
class TracedCarts {

	/**
	 * Products by role: simple, simple_b, variable, any_size (one variation for any size, with a stock of 10 of its own
	 * under a parent with a stock of 1, after a disabled one with a stock of 1), any_colour (one variation for any value
	 * of a custom attribute whose options WordPress shows texturized and URL-decoded), managed, sold_individually, unpublished.
	 *
	 * @var \WC_Product[]
	 */
	public $products = array();

	/**
	 * Variation attribute values of the variable products, keyed by variation role: posted by the attribute's taxonomy;
	 * for "small_by_label", "large_by_label", "mens_by_label" and "navy_by_label", by the attribute's label, as the variation
	 * selector block posts them; and for "small_raw" and "large_raw", by the prefixed name, as the wishlist and
	 * saved-for-later blocks post them with the variation's own ID.
	 *
	 * @var array
	 */
	public $variations = array();

	/**
	 * The coupon code.
	 *
	 * @var string
	 */
	public $coupon = 'tracedcoupon';

	/**
	 * The customer's user ID.
	 *
	 * @var int
	 */
	public $customer_id = 0;

	/**
	 * Every exchange served: cart, label, kind, request, response and the cart before it.
	 *
	 * @var array
	 */
	public $exchanges = array();

	/**
	 * Called at the end of each request, before it ends.
	 *
	 * @var callable|null
	 */
	private $after = null;

	/**
	 * The last cart a response held, per client.
	 *
	 * @var array|null
	 */
	private $cart = null;

	/**
	 * Keys of the lines traced requests added, by the name their "creates" option gives.
	 *
	 * @var array<string, string>
	 */
	private $lines = array();

	/**
	 * Creates the store: products, a coupon, flat-rate shipping, a tax rate and a customer.
	 */
	public function create_store(): void {
		$fixtures    = new FixtureData();
		$attribute   = FixtureData::get_product_attribute( 'Size', array( 'small', 'large' ) );
		$category    = $fixtures->get_product_category( array( 'name' => 'Traced category' ) );
		$tag         = $fixtures->get_product_tag( array( 'name' => 'Traced tag' ) );
		$brand       = $fixtures->get_product_brand( array( 'name' => 'Traced brand' ) );
		$description = "<!-- wp:paragraph --><p>A <strong>traced</strong> product.</p><!-- /wp:paragraph -->\n<p>Written in the classic editor.</p>";
		$common      = array(
			'description'       => $description,
			'short_description' => $description,
			'category_ids'      => array( $category['term_id'] ),
			'tag_ids'           => array( $tag['term_id'] ),
			'brand_ids'         => array( $brand['term_id'] ),
			'weight'            => 1,
			'length'            => 2,
			'width'             => 3,
			'height'            => 4,
		);

		$this->products   = \WC_Unit_Test_Case::with_direct_product_attribute_lookup_updates(
			static function () use ( $fixtures, $attribute, $common ) {
				$products             = array(
					'simple'            => $fixtures->get_simple_product(
						$common + array(
							'name'          => 'Traced simple',
							'regular_price' => 10,
							'stock_status'  => ProductStockStatus::IN_STOCK,
						)
					),
					'simple_b'          => $fixtures->get_simple_product(
						$common + array(
							'name'          => 'Traced simple B',
							'regular_price' => 5,
							'sale_price'    => 4,
							'featured'      => true,
							'stock_status'  => ProductStockStatus::IN_STOCK,
						)
					),
					'managed'           => $fixtures->get_simple_product(
						$common + array(
							'name'           => 'Traced managed stock',
							'regular_price'  => 20,
							'manage_stock'   => true,
							'stock_quantity' => 5,
						)
					),
					'sold_individually' => $fixtures->get_simple_product(
						$common + array(
							'name'              => 'Traced sold individually',
							'regular_price'     => 30,
							'sold_individually' => true,
						)
					),
					'unpublished'       => $fixtures->get_simple_product(
						$common + array(
							'name'          => 'Traced unpublished later',
							'regular_price' => 15,
						)
					),
				);
				$products['variable'] = $fixtures->get_variable_product(
					array(
						'name'              => 'Traced variable',
						'description'       => $common['description'],
						'short_description' => $common['short_description'],
						'category_ids'      => $common['category_ids'],
					),
					array( $attribute )
				);
				foreach ( array( 'small', 'large' ) as $index => $size ) {
					$fixtures->get_variation_product(
						$products['variable']->get_id(),
						array( $attribute['attribute_taxonomy'] => $size . '-slug' ),
						array( 'regular_price' => 12 + $index )
					);
				}
				$products['any_size'] = $fixtures->get_variable_product(
					array(
						'name'           => 'Traced variable of any size',
						'manage_stock'   => true,
						'stock_quantity' => 1,
					),
					array( $attribute )
				);
				foreach ( array(
					ProductStatus::PRIVATE => 1,
					ProductStatus::PUBLISH => 10,
				) as $status => $stock ) {
					$fixtures->get_variation_product(
						$products['any_size']->get_id(),
						array( $attribute['attribute_taxonomy'] => '' ),
						array(
							'status'         => $status,
							'regular_price'  => 14,
							'manage_stock'   => true,
							'stock_quantity' => $stock,
						)
					);
				}
				$colour = new \WC_Product_Attribute();
				$colour->set_name( 'Colour' );
				$colour->set_options( array( "Men's", 'Navy%20Blue' ) );
				$colour->set_visible( true );
				$colour->set_variation( true );
				$products['any_colour'] = $fixtures->get_variable_product( array( 'name' => 'Traced variable of any colour' ) );
				$products['any_colour']->set_attributes( array( $colour ) );
				$products['any_colour']->save();
				$fixtures->get_variation_product( $products['any_colour']->get_id(), array( 'colour' => '' ), array( 'regular_price' => 9 ) );
				foreach ( $products as $product ) {
					$image = $fixtures->create_image_attachment( $product->get_id() );
					wp_update_attachment_metadata(
						$image,
						array(
							'width'  => 800,
							'height' => 600,
							'file'   => 'traced.png',
							'sizes'  => array(
								'thumbnail'             => array(
									'file'      => 'traced-150x150.png',
									'width'     => 150,
									'height'    => 150,
									'mime-type' => 'image/png',
								),
								'woocommerce_thumbnail' => array(
									'file'      => 'traced-300x300.png',
									'width'     => 300,
									'height'    => 300,
									'mime-type' => 'image/png',
								),
							),
						)
					);
					$product->set_image_id( $image );
					$product->save();
				}
				$products['simple']->set_cross_sell_ids( array( $products['variable']->get_id(), $products['simple_b']->get_id() ) );
				$products['simple']->save();
				return array_map( 'wc_get_product', array_map( fn( $product ) => $product->get_id(), $products ) );
			}
		);
		$this->variations = array(
			'small' => array(
				array(
					'attribute' => $attribute['attribute_taxonomy'],
					'value'     => 'small-slug',
				),
			),
			'large' => array(
				array(
					'attribute' => $attribute['attribute_taxonomy'],
					'value'     => 'large-slug',
				),
			),
		);
		foreach ( array( 'small', 'large' ) as $size ) {
			$this->variations[ $size . '_by_label' ] = array(
				array(
					'attribute' => wc_attribute_label( $attribute['attribute_taxonomy'] ),
					'value'     => $size . '-slug',
				),
			);
			$this->variations[ $size . '_raw' ]      = array(
				array(
					'attribute' => 'attribute_' . $attribute['attribute_taxonomy'],
					'value'     => $size . '-slug',
				),
			);
		}
		foreach ( array(
			'mens' => "Men's",
			'navy' => 'Navy%20Blue',
		) as $role => $option ) {
			$this->variations[ $role . '_by_label' ] = array(
				array(
					'attribute' => 'Colour',
					'value'     => $option,
				),
			);
		}

		$fixtures->get_coupon(
			array(
				'code'          => $this->coupon,
				'discount_type' => 'percent',
				'amount'        => 10,
			)
		);
		$fixtures->get_coupon(
			array(
				'code'          => $this->coupon . 'fixed',
				'discount_type' => 'fixed_cart',
				'amount'        => 1,
			)
		);
		foreach ( array( 'bacs', 'cheque', 'cod' ) as $gateway ) {
			update_option( 'woocommerce_' . $gateway . '_settings', array( 'enabled' => 'yes' ) );
		}
		$fixtures->shipping_add_flat_rate();
		$fixtures->shipping_add_flat_rate_instance();
		$default_zone = \WC_Shipping_Zones::get_zone( 0 );
		$default_zone->add_shipping_method( 'free_shipping' );
		$default_zone->save();
		$tax_rate = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);
		// WooCommerce names a rate saved without a name, but imported rates can have none.
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->prefix . 'woocommerce_tax_rates', array( 'tax_rate_name' => '' ), array( 'tax_rate_id' => $tax_rate ) );
		\WC_Cache_Helper::invalidate_cache_group( 'taxes' );
		$checkout = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Traced checkout',
				'post_content' => '<!-- wp:woocommerce/checkout /-->',
			)
		);
		update_option( 'woocommerce_checkout_page_id', $checkout );
		update_option( 'permalink_structure', '/%postname%/' );
		$GLOBALS['wp_rewrite']->init();
		$this->customer_id = wp_insert_user(
			array(
				'user_login' => 'traced_customer',
				'user_pass'  => 'password',
				'user_email' => 'traced_customer@example.com',
				'role'       => 'customer',
			)
		);
	}

	/**
	 * Serves the traced carts through a harness, each on its theme, and switches back to the site's theme.
	 *
	 * @param RequestHarness $harness Harness.
	 * @param callable|null  $after   Called at the end of each request, before it ends, with its cart and label.
	 * @param string[]|null  $names   The names of the carts to serve; all of them by default.
	 */
	public function run( RequestHarness $harness, ?callable $after = null, ?array $names = null ): void {
		$this->after = $after;
		$site_theme  = get_stylesheet();
		foreach ( $this->carts() as $name => $cart ) {
			if ( null !== $names && ! in_array( $name, $names, true ) ) {
				continue;
			}
			update_option( 'woocommerce_calc_taxes', $cart['taxes'] ? 'yes' : 'no' );
			update_option( 'woocommerce_tax_display_cart', $cart['taxes'] ? 'incl' : 'excl' );
			update_option( 'woocommerce_tax_total_display', $cart['taxes'] ? 'itemized' : 'single' );
			if ( get_stylesheet() !== ( $cart['theme'] ?? $site_theme ) ) {
				switch_theme( $cart['theme'] ?? $site_theme );
			}
			$harness->new_client( $cart['client'], $cart['user'] ? $this->customer_id : 0, $name );
			$this->cart = null;
			foreach ( $cart['requests'] as $request ) {
				$this->serve( $harness, $name, $request );
			}
		}
		if ( get_stylesheet() !== $site_theme ) {
			switch_theme( $site_theme );
		}
	}

	/**
	 * The traced carts, each with its client, whether its user is logged in, whether taxes are on, the theme it runs on
	 * when not the site's, and its requests.
	 *
	 * Each request is a list: label, method, path, body (an array, or a callable that receives the last cart and
	 * returns the body), and options: "kind", "parts" (the kind of each batch part), "between" (code run before the
	 * request, outside it), "fails" (the request is meant to fail; every other change of a kind must succeed),
	 * "creates" (a name for the line the request adds) and "grows" (the name of the line an add grows, needed where the
	 * cart holds several lines of the posted product).
	 *
	 * @return array
	 */
	public function carts(): array {
		$simple     = $this->products['simple']->get_id();
		$simple_b   = $this->products['simple_b']->get_id();
		$managed    = $this->products['managed']->get_id();
		$single     = $this->products['sold_individually']->get_id();
		$variable   = $this->products['variable']->get_id();
		$any_size   = $this->products['any_size']->get_id();
		$any_one    = (int) current( $this->products['any_size']->get_visible_children() );
		$any_colour = $this->products['any_colour']->get_id();
		$dropped    = $this->products['unpublished']->get_id();
		$key        = function ( int $product_id ) {
			return function ( array $cart ) use ( $product_id ) {
				return $this->key_of( $cart, $product_id );
			};
		};
		$update     = function ( int $product_id, int $quantity ) use ( $key ) {
			return function ( array $cart ) use ( $key, $product_id, $quantity ) {
				return array(
					'key'      => $key( $product_id )( $cart ),
					'quantity' => $quantity,
				);
			};
		};
		$remove     = function ( int $product_id ) use ( $key ) {
			return function ( array $cart ) use ( $key, $product_id ) {
				return array( 'key' => $key( $product_id )( $cart ) );
			};
		};
		$address    = array(
			'first_name' => 'A',
			'last_name'  => 'B',
			'address_1'  => '1 Main St',
			'city'       => 'San Francisco',
			'state'      => 'CA',
			'postcode'   => '94107',
			'country'    => 'US',
		);

		return array(
			'guest, taxes off'                           => array(
				'client'   => 'cookie',
				'user'     => false,
				'taxes'    => false,
				'requests' => array(
					array( 'read the empty cart', 'GET', '/cart', null ),
					array(
						'add a new simple line',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $simple,
							'quantity' => 1,
						),
						array( 'kind' => 'add_new' ),
					),
					array(
						'add to the simple line',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $simple,
							'quantity' => 1,
						),
						array( 'kind' => 'add_existing' ),
					),
					array( 'update the simple line', 'POST', '/cart/update-item', $update( $simple, 3 ), array( 'kind' => 'update' ) ),
					array(
						'add a new variation line',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $variable,
							'quantity'  => 1,
							'variation' => $this->variations['small'],
						),
						array( 'kind' => 'add_new' ),
					),
					array(
						'add a second variation of the same product',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $variable,
							'quantity'  => 2,
							'variation' => $this->variations['large'],
						),
						array( 'kind' => 'add_new' ),
					),
					array(
						'add to the first variation line',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $variable,
							'quantity'  => 1,
							'variation' => $this->variations['small'],
						),
						array( 'kind' => 'add_existing' ),
					),
					array(
						'add 3 of a variation for any size, as small, by the attribute label',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $any_size,
							'quantity'  => 3,
							'variation' => $this->variations['small_by_label'],
						),
						array(
							'kind'    => 'add_new',
							'creates' => 'small',
						),
					),
					array(
						'add the same variation as large, by its own ID and the prefixed name, a second line',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $any_one,
							'quantity'  => 1,
							'variation' => $this->variations['large_raw'],
						),
						array(
							'kind'    => 'add_new',
							'creates' => 'large',
						),
					),
					array(
						'add to the large line of that variation, by the attribute label',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $any_size,
							'quantity'  => 1,
							'variation' => $this->variations['large_by_label'],
						),
						array(
							'kind'  => 'add_existing',
							'grows' => 'large',
						),
					),
					array(
						'add to the small line of that variation, by its own ID and the prefixed name',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $any_one,
							'quantity'  => 1,
							'variation' => $this->variations['small_raw'],
						),
						array(
							'kind'  => 'add_existing',
							'grows' => 'small',
						),
					),
					array(
						'add a variation for any colour, as "Men\'s", which WordPress shows texturized',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $any_colour,
							'quantity'  => 1,
							'variation' => $this->variations['mens_by_label'],
						),
						array(
							'kind'    => 'add_new',
							'creates' => 'mens',
						),
					),
					array(
						'add the same variation as "Navy%20Blue", which WordPress shows URL-decoded, a second line',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $any_colour,
							'quantity'  => 1,
							'variation' => $this->variations['navy_by_label'],
						),
						array(
							'kind'    => 'add_new',
							'creates' => 'navy',
						),
					),
					array(
						'add to the "Men\'s" line',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $any_colour,
							'quantity'  => 1,
							'variation' => $this->variations['mens_by_label'],
						),
						array(
							'kind'  => 'add_existing',
							'grows' => 'mens',
						),
					),
					array(
						'add to the "Navy%20Blue" line',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $any_colour,
							'quantity'  => 1,
							'variation' => $this->variations['navy_by_label'],
						),
						array(
							'kind'  => 'add_existing',
							'grows' => 'navy',
						),
					),
					array(
						'add a new managed-stock line',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $managed,
							'quantity' => 2,
						),
						array( 'kind' => 'add_new' ),
					),
					array(
						'add 3 of a product sold individually',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $single,
							'quantity' => 3,
						),
						array( 'kind' => 'add_new' ),
					),
					array(
						'add another of a product sold individually (fails)',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $single,
							'quantity' => 1,
						),
						array(
							'kind'  => 'add_existing',
							'fails' => true,
						),
					),
					array(
						'add more than the stock (fails)',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $managed,
							'quantity' => 10,
						),
						array(
							'kind'  => 'add_existing',
							'fails' => true,
						),
					),
					array(
						'add a product that does not exist (fails)',
						'POST',
						'/cart/add-item',
						array(
							'id'       => 999999,
							'quantity' => 1,
						),
						array(
							'kind'  => 'add_new',
							'fails' => true,
						),
					),
					array(
						'update the managed-stock line above the stock (fails)',
						'POST',
						'/cart/update-item',
						$update( $managed, 9 ),
						array(
							'kind'  => 'update',
							'fails' => true,
						),
					),
					array(
						'update a line to 0 (fails)',
						'POST',
						'/cart/update-item',
						$update( $simple, 0 ),
						array(
							'kind'  => 'update',
							'fails' => true,
						),
					),
					array(
						'update a line the cart does not hold (fails)',
						'POST',
						'/cart/update-item',
						array(
							'key'      => 'nope',
							'quantity' => 2,
						),
						array(
							'kind'  => 'update',
							'fails' => true,
						),
					),
					array(
						'remove a line the cart does not hold (fails)',
						'POST',
						'/cart/remove-item',
						array( 'key' => 'nope' ),
						array(
							'kind'  => 'remove',
							'fails' => true,
						),
					),
					array( 'remove the simple line', 'POST', '/cart/remove-item', $remove( $simple ), array( 'kind' => 'remove' ) ),
					array(
						'batch: add a new line, then add to it',
						'POST',
						'/batch',
						array(
							'requests' => array(
								array(
									'method' => 'POST',
									'path'   => '/wc/store/v1/cart/add-item',
									'body'   => array(
										'id'       => $simple_b,
										'quantity' => 1,
									),
								),
								array(
									'method' => 'POST',
									'path'   => '/wc/store/v1/cart/add-item',
									'body'   => array(
										'id'       => $simple_b,
										'quantity' => 1,
									),
								),
							),
						),
						array( 'parts' => array( 'add_new', 'add_existing' ) ),
					),
					array(
						'batch: update a line, then remove it',
						'POST',
						'/batch',
						function ( array $cart ) use ( $key, $simple_b ) {
							$line = $key( $simple_b )( $cart );
							return array(
								'requests' => array(
									array(
										'method' => 'POST',
										'path'   => '/wc/store/v1/cart/update-item',
										'body'   => array(
											'key'      => $line,
											'quantity' => 3,
										),
									),
									array(
										'method' => 'POST',
										'path'   => '/wc/store/v1/cart/remove-item',
										'body'   => array( 'key' => $line ),
									),
								),
							);
						},
						array( 'parts' => array( 'update', 'remove' ) ),
					),
					array( 'read the cart', 'GET', '/cart', null ),
				),
			),
			'guest with a cart token, taxes on, coupon, shipping' => array(
				'client'   => 'token',
				'user'     => false,
				'taxes'    => true,
				'theme'    => 'twentytwentytwo',
				'requests' => array(
					array( 'read the empty cart', 'GET', '/cart', null ),
					array(
						'add a new simple line',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $simple,
							'quantity' => 2,
						),
						array( 'kind' => 'add_new' ),
					),
					array(
						'add a new variation line',
						'POST',
						'/cart/add-item',
						array(
							'id'        => $variable,
							'quantity'  => 1,
							'variation' => $this->variations['large'],
						),
						array( 'kind' => 'add_new' ),
					),
					array( 'apply a coupon', 'POST', '/cart/apply-coupon', array( 'code' => $this->coupon ) ),
					array( 'apply a fixed cart coupon', 'POST', '/cart/apply-coupon', array( 'code' => $this->coupon . 'fixed' ) ),
					array( 'update with a coupon', 'POST', '/cart/update-item', $update( $simple, 3 ), array( 'kind' => 'update' ) ),
					array(
						'send an address',
						'POST',
						'/cart/update-customer',
						array(
							'shipping_address' => $address,
							'billing_address'  => $address + array( 'email' => 'a@example.com' ),
						),
					),
					array(
						'select a shipping rate',
						'POST',
						'/cart/select-shipping-rate',
						function ( array $cart ) {
							$rate = $cart['shipping_rates'][0]['shipping_rates'][0]['rate_id'] ?? 'flat_rate:1';
							return array(
								'package_id' => 0,
								'rate_id'    => $rate,
							);
						},
					),
					array(
						'add to a line with shipping calculated',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $simple,
							'quantity' => 1,
						),
						array( 'kind' => 'add_existing' ),
					),
					array(
						'add a new managed-stock line with shipping calculated',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $managed,
							'quantity' => 1,
						),
						array( 'kind' => 'add_new' ),
					),
					array( 'remove a line with a coupon and shipping', 'POST', '/cart/remove-item', $remove( $managed ), array( 'kind' => 'remove' ) ),
					array( 'remove the coupon', 'POST', '/cart/remove-coupon', array( 'code' => $this->coupon ) ),
					array( 'apply a coupon that does not exist (fails)', 'POST', '/cart/apply-coupon', array( 'code' => 'nope' ) ),
					array( 'list the coupons', 'GET', '/cart/coupons', null ),
					array( 'add a coupon', 'POST', '/cart/coupons', array( 'code' => $this->coupon ) ),
					array( 'read a coupon', 'GET', '/cart/coupons/' . $this->coupon, null ),
					array( 'delete a coupon', 'DELETE', '/cart/coupons/' . $this->coupon, null ),
					array( 'add a coupon again', 'POST', '/cart/coupons', array( 'code' => $this->coupon ) ),
					array( 'delete all coupons', 'DELETE', '/cart/coupons', null ),
					array( 'list the items', 'GET', '/cart/items', null ),
					array(
						'create an item',
						'POST',
						'/cart/items',
						array(
							'id'       => $simple_b,
							'quantity' => 1,
						),
					),
					array( 'read the cart', 'GET', '/cart', null ),
					array(
						'read an item',
						'GET',
						function ( array $cart ) use ( $key, $simple_b ) {
							return '/cart/items/' . $key( $simple_b )( $cart );
						},
						null,
					),
					array(
						'edit an item',
						'PUT',
						function ( array $cart ) use ( $key, $simple_b ) {
							return '/cart/items/' . $key( $simple_b )( $cart );
						},
						array( 'quantity' => 2 ),
					),
					array(
						'delete an item',
						'DELETE',
						function ( array $cart ) use ( $key, $simple_b ) {
							return '/cart/items/' . $key( $simple_b )( $cart );
						},
						null,
					),
					array(
						'update extension data (fails)',
						'POST',
						'/cart/extensions',
						array(
							'namespace' => 'nope',
							'data'      => array(),
						),
					),
					array( 'read the cart', 'GET', '/cart', null ),
					array(
						'batch: one change of each kind',
						'POST',
						'/batch',
						function ( array $cart ) use ( $key, $simple, $variable, $simple_b ) {
							return array(
								'requests' => array(
									array(
										'method' => 'POST',
										'path'   => '/wc/store/v1/cart/add-item',
										'body'   => array(
											'id'       => $simple_b,
											'quantity' => 1,
										),
									),
									array(
										'method' => 'POST',
										'path'   => '/wc/store/v1/cart/add-item',
										'body'   => array(
											'id'       => $simple,
											'quantity' => 1,
										),
									),
									array(
										'method' => 'POST',
										'path'   => '/wc/store/v1/cart/update-item',
										'body'   => array(
											'key'      => $key( $simple )( $cart ),
											'quantity' => 2,
										),
									),
									array(
										'method' => 'POST',
										'path'   => '/wc/store/v1/cart/remove-item',
										'body'   => array( 'key' => $this->key_of( $cart, $variable ) ),
									),
								),
							);
						},
						array( 'parts' => array( 'add_new', 'add_existing', 'update', 'remove' ) ),
					),
					array( 'delete every item', 'DELETE', '/cart/items', null ),
					array( 'read the cart', 'GET', '/cart', null ),
				),
			),
			'logged-in customer'                         => array(
				'client'   => 'cookie',
				'user'     => true,
				'taxes'    => false,
				'requests' => array(
					array( 'read the cart', 'GET', '/cart', null ),
					array(
						'add a new simple line',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $simple,
							'quantity' => 1,
						),
						array( 'kind' => 'add_new' ),
					),
					array(
						'add to the simple line',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $simple,
							'quantity' => 1,
						),
						array( 'kind' => 'add_existing' ),
					),
					array( 'update the simple line', 'POST', '/cart/update-item', $update( $simple, 3 ), array( 'kind' => 'update' ) ),
					array( 'remove the simple line', 'POST', '/cart/remove-item', $remove( $simple ), array( 'kind' => 'remove' ) ),
					array(
						'add 10,000 of a product that does not manage stock, above its maximum',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $simple_b,
							'quantity' => 10000,
						),
						array( 'kind' => 'add_new' ),
					),
				),
			),
			'guest, a line whose product is unpublished' => array(
				'client'   => 'cookie',
				'user'     => false,
				'taxes'    => false,
				'requests' => array(
					array( 'read the empty cart', 'GET', '/cart', null ),
					array(
						'add a new simple line',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $simple,
							'quantity' => 1,
						),
						array( 'kind' => 'add_new' ),
					),
					array(
						'add a new line of a product unpublished next',
						'POST',
						'/cart/add-item',
						array(
							'id'       => $dropped,
							'quantity' => 1,
						),
						array( 'kind' => 'add_new' ),
					),
					array(
						'update another line after the product is unpublished',
						'POST',
						'/cart/update-item',
						$update( $simple, 2 ),
						array(
							'kind'    => 'update',
							'between' => function () use ( $dropped ) {
								wp_update_post(
									array(
										'ID'          => $dropped,
										'post_status' => 'draft',
									)
								);
							},
						),
					),
					array( 'read the cart', 'GET', '/cart', null ),
				),
			),
		);
	}

	/**
	 * The key of the first line of a product, or of a variation of it, in a cart, or "missing".
	 *
	 * @param array $cart       Cart from a response.
	 * @param int   $product_id Product or parent product ID.
	 * @return string
	 */
	public function key_of( array $cart, int $product_id ): string {
		foreach ( $cart['items'] ?? array() as $item ) {
			if ( (int) $item['id'] === $product_id || wp_get_post_parent_id( (int) $item['id'] ) === $product_id ) {
				return (string) $item['key'];
			}
		}
		return 'missing';
	}

	/**
	 * Serves one request of a cart and records the exchange.
	 *
	 * @param RequestHarness $harness Harness.
	 * @param string         $name    Cart name.
	 * @param array          $request Request as carts() lists it.
	 */
	private function serve( RequestHarness $harness, string $name, array $request ): void {
		list( $label, $method, $path, $body ) = $request;
		$options                              = $request[4] ?? array();
		$before                               = $this->cart ?? array();
		if ( isset( $options['between'] ) ) {
			( $options['between'] )();
		}
		$path     = is_callable( $path ) ? $path( $before ) : $path;
		$body     = is_callable( $body ) ? $body( $before ) : $body;
		$response = $harness->request(
			$method,
			$path,
			$body,
			array(
				'label' => $label,
				'kind'  => $options['kind'] ?? null,
				'parts' => $options['parts'] ?? array(),
				'after' => $this->after ? function () use ( $name, $label ) {
					( $this->after )( $name, $label );
				} : null,
			)
		);

		$this->exchanges[] = array(
			'cart'     => $name,
			'label'    => $label,
			'method'   => $method,
			'path'     => $path,
			'kind'     => $options['kind'] ?? null,
			'parts'    => $options['parts'] ?? array(),
			'body'     => $body,
			'between'  => isset( $options['between'] ),
			'fails'    => ! empty( $options['fails'] ),
			'grows'    => isset( $options['grows'] ) ? ( $this->lines[ $options['grows'] ] ?? 'missing' ) : null,
			'before'   => $before,
			'response' => $response,
		);

		$this->cart = $this->cart_of( $response ) ?? $this->cart;
		if ( isset( $options['creates'] ) ) {
			$added                              = array_diff( array_column( $this->cart['items'] ?? array(), 'key' ), array_column( $before['items'] ?? array(), 'key' ) );
			$this->lines[ $options['creates'] ] = 1 === count( $added ) ? (string) current( $added ) : 'missing';
		}
	}

	/**
	 * The cart a response holds: its body, a 409 error's cart, or a batch's last cart.
	 *
	 * @param array $response Response.
	 * @return array|null
	 */
	private function cart_of( array $response ): ?array {
		$body = $response['body'];
		if ( ! is_array( $body ) ) {
			return null;
		}
		if ( isset( $body['items'] ) ) {
			return $body;
		}
		if ( isset( $body['data']['cart']['items'] ) ) {
			return $body['data']['cart'];
		}
		if ( isset( $body['responses'] ) ) {
			$cart = null;
			foreach ( $body['responses'] as $part ) {
				$cart = isset( $part['body']['items'] ) ? $part['body'] : ( $part['body']['data']['cart'] ?? $cart );
			}
			return $cart;
		}
		return null;
	}
}
