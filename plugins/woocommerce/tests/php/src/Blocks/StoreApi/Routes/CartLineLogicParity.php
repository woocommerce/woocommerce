<?php
/**
 * Parity tests for the client cart line logic.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\StoreApi\Predictability\Model;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;

/**
 * Drives the parity cases of the client cart line logic through the Store API cart routes, alone or in batches, and
 * compares what the routes return, and the server model's formulas table, with the committed recording that the
 * logic's Jest tests run on. With the WC_CART_LINE_PARITY_RECORD environment variable set, it rewrites the recording
 * instead.
 */
class CartLineLogicParity extends ControllerTestCase {
	/**
	 * The folder of the parity files, relative to the plugin.
	 */
	private const PARITY_FOLDER = 'client/blocks/assets/js/base/stores/woocommerce/cart/line-logic/test/';

	/**
	 * The fields of a Store API product the recording keeps. A list holds one entry: the fields of its items.
	 */
	private const PRODUCT_FIELDS = array(
		'id',
		'parent',
		'type',
		'is_purchasable',
		'is_in_stock',
		'sold_individually',
		'is_password_protected',
		'add_to_cart' => array( 'minimum', 'maximum', 'multiple_of' ),
		'attributes'  => array(
			array(
				'name',
				'taxonomy',
				'has_variations',
				'terms' => array( array( 'name', 'slug' ) ),
			),
		),
		'variations'  => array(
			array(
				'id',
				'attributes' => array( array( 'name', 'value' ) ),
			),
		),
	);

	/**
	 * The fields of a Store API cart the recording keeps. A list holds one entry: the fields of its items.
	 */
	private const CART_FIELDS = array(
		'items_count',
		'items' => array(
			array(
				'key',
				'parent_item_key',
				'id',
				'type',
				'quantity',
				'quantity_limits' => array( 'minimum', 'maximum', 'multiple_of', 'editable' ),
				'sold_individually',
				'variation'       => array( array( 'attribute', 'value' ) ),
			),
		),
	);

	/**
	 * The Store API cart route each kind of change posts to.
	 */
	private const ROUTES = array(
		'add'    => '/wc/store/v1/cart/add-item',
		'update' => '/wc/store/v1/cart/update-item',
		'remove' => '/wc/store/v1/cart/remove-item',
	);

	/**
	 * Attribute taxonomy IDs owned by the class.
	 *
	 * @var int[]
	 */
	private static $attribute_ids = array();

	/**
	 * Whether an attribute deletion rewrite flush was already scheduled.
	 *
	 * @var bool
	 */
	private static $had_scheduled_rewrite_flush;

	/**
	 * Case-local IDs, by real product ID.
	 *
	 * @var int[]
	 */
	private $local_ids = array();

	/**
	 * Real product IDs, by product reference.
	 *
	 * @var int[]
	 */
	private $product_ids = array();

	/**
	 * Real line keys, by line reference.
	 *
	 * @var string[]
	 */
	private $line_keys = array();

	/**
	 * Case-local line keys, by real key.
	 *
	 * @var string[]
	 */
	private $local_keys = array();

	/**
	 * Create the attribute taxonomies the cases use, with term slugs equal to their sanitized names.
	 */
	public static function wpSetUpBeforeClass(): void {
		$existing_attribute_ids            = wp_list_pluck( wc_get_attribute_taxonomies(), 'attribute_id' );
		self::$had_scheduled_rewrite_flush = false !== wp_next_scheduled( 'woocommerce_flush_rewrite_rules' );

		self::with_direct_product_attribute_lookup_updates(
			static function () {
				$attributes = array(
					FixtureData::get_product_attribute( 'Tone', array( 'Red', 'Blue', 'Green' ) ),
					FixtureData::get_product_attribute( 'Fit', array( 'Small', 'Medium', 'Large' ) ),
				);
				foreach ( $attributes as $attribute ) {
					foreach ( $attribute['term_ids'] as $term_id ) {
						$term = get_term( $term_id, $attribute['attribute_taxonomy'] );
						wp_update_term( $term_id, $attribute['attribute_taxonomy'], array( 'slug' => sanitize_title( $term->name ) ) );
					}
				}
			}
		);

		self::$attribute_ids = array_values( array_diff( wp_list_pluck( wc_get_attribute_taxonomies(), 'attribute_id' ), $existing_attribute_ids ) );
	}

	/**
	 * Delete the class-owned attribute taxonomies.
	 */
	public static function wpTearDownAfterClass(): void {
		global $wc_product_attributes;

		foreach ( self::$attribute_ids as $attribute_id ) {
			$attribute = wc_get_attribute( $attribute_id );
			$taxonomy  = $attribute ? $attribute->slug : '';

			wc_delete_attribute( $attribute_id );

			if ( $taxonomy && taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
			unset( $wc_product_attributes[ $taxonomy ] );
		}

		if ( ! self::$had_scheduled_rewrite_flush ) {
			wp_clear_scheduled_hook( 'woocommerce_flush_rewrite_rules' );
		}
	}

	/**
	 * Forget the shopper's entered passwords.
	 */
	protected function tearDown(): void {
		try {
			unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox The Store API cart routes answer each parity case as the recording says.
	 * @dataProvider provide_parity_cases
	 *
	 * @param array $parity_case The case, as the case file holds it.
	 */
	public function test_routes_answer_as_recorded( array $parity_case ): void {
		$answers = self::encode( $this->run_case( $parity_case ) );

		if ( getenv( 'WC_CART_LINE_PARITY_RECORD' ) ) {
			self::record( $parity_case['id'], $answers );
			$this->addToAssertionCount( 1 );
			return;
		}

		$recording = self::read_json( 'parity-recording.json' );
		$this->assertSame(
			self::encode( $recording->cases->{$parity_case['id']} ?? null ),
			$answers,
			"The Store API's answers to the parity case \"{$parity_case['id']}\" differ from the recording. If the change is intended, rewrite the recording as test/README.md describes, and change the client cart line logic until its tests pass."
		);
	}

	/**
	 * @testdox The recording holds each parity case once, in the order of the case file.
	 */
	public function test_recording_holds_every_case(): void {
		$this->assertSame(
			array_column( self::read_json( 'parity-cases.json', true )['cases'], 'id' ),
			array_keys( (array) ( self::read_json( 'parity-recording.json' )->cases ?? array() ) )
		);
	}

	/**
	 * @testdox The recording holds the server model's formulas table, which the client cart line logic's tests compare with what it computes.
	 */
	public function test_recording_holds_the_model_formulas(): void {
		$formulas = self::encode( ( new Model() )->get()['formulas'] );

		if ( getenv( 'WC_CART_LINE_PARITY_RECORD' ) ) {
			self::record( null, $formulas );
			$this->addToAssertionCount( 1 );
			return;
		}

		$this->assertSame(
			self::encode( self::read_json( 'parity-recording.json' )->formulas ?? null ),
			$formulas,
			"The server model's formulas table differs from the recording. If the change is intended, rewrite the recording as test/README.md describes, and change the client cart line logic until its tests pass."
		);
	}

	/**
	 * The parity cases, by ID.
	 *
	 * @return array<string, array{array}>
	 */
	public function provide_parity_cases(): array {
		$cases = array();
		foreach ( self::read_json( 'parity-cases.json', true )['cases'] as $parity_case ) {
			$cases[ $parity_case['id'] ] = array( $parity_case );
		}
		return $cases;
	}

	/**
	 * Builds a case's store and cart, drives its changes through the cart routes, and returns what the routes
	 * answered, with case-local IDs and keys.
	 *
	 * @param array $parity_case The case.
	 * @return array The answers.
	 */
	private function run_case( array $parity_case ): array {
		$setup = $parity_case['setup'];
		wc_empty_cart();

		self::with_direct_product_attribute_lookup_updates(
			function () use ( $setup ) {
				foreach ( $setup['products'] as $ref => $spec ) {
					$this->create_product( $ref, $spec );
				}
			}
		);

		if ( array_filter( array_column( $setup['cart'] ?? array(), 'parent' ) ) ) {
			add_filter(
				'woocommerce_store_api_cart_item_parent_item_key',
				static function ( $parent_item_key, $cart_item ) {
					return $cart_item['_parity_parent'] ?? $parent_item_key;
				},
				10,
				2
			);
		}

		foreach ( $setup['cart'] ?? array() as $line ) {
			$this->add_setup_line( $line, $setup['products'] );
		}

		require_once ABSPATH . WPINC . '/class-phpass.php';
		foreach ( $setup['passwordEntered'] ?? array() as $ref ) {
			$hasher                                 = new \PasswordHash( 8, true );
			$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( $setup['products'][ $ref ]['password'] );
		}

		$answers                  = array(
			'refs'     => array(
				'products' => array_map( array( $this, 'get_local_id' ), $this->product_ids ),
				'lines'    => array(),
			),
			'products' => $this->get_product_data( array_diff_key( $this->product_ids, array_flip( $setup['withoutProductData'] ?? array() ) ) ),
			'cart'     => $this->get_cart(),
			'changes'  => array(),
		);
		$answers['refs']['lines'] = array_map( array( $this, 'get_local_key' ), $this->line_keys );

		foreach ( self::group_batches( $parity_case['changes'] ) as $changes ) {
			$answered = isset( $changes[0]['batch'] ) ? $this->post_batch( $changes ) : array( $this->get_answer( $this->dispatch_change( $changes[0] ) ) );
			foreach ( $changes as $index => $change ) {
				$answers['changes'][] = array(
					'change' => array(
						'kind'  => $change['kind'],
						'input' => $this->resolve_input( $change['input'], true ),
					),
				) + $answered[ $index ];
			}
		}

		return $answers;
	}

	/**
	 * Groups a case's changes as they are posted: consecutive changes with the same "batch" form one Store API batch,
	 * and any other change is posted alone.
	 *
	 * @param array $changes The changes, as the case describes them.
	 * @return array[] The groups, in order.
	 */
	private static function group_batches( array $changes ): array {
		$groups = array();
		$batch  = null;
		foreach ( $changes as $change ) {
			if ( isset( $change['batch'] ) && $change['batch'] === $batch ) {
				$groups[ count( $groups ) - 1 ][] = $change;
			} else {
				$groups[] = array( $change );
			}
			$batch = $change['batch'] ?? null;
		}
		return $groups;
	}

	/**
	 * Posts a change to its cart route.
	 *
	 * @param array $change The change, as the case describes it.
	 * @return \WP_REST_Response The route's response.
	 */
	private function dispatch_change( array $change ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', self::ROUTES[ $change['kind'] ] );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params( $this->resolve_input( $change['input'], false ) );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Posts changes as the parts of one Store API batch, as the store sends them, and returns the batch response's
	 * answer to each part, in the response's order. A rejected part's answer holds no cart, so the cart after it is
	 * the one the cart route gives right after that part is served, inside the batch.
	 *
	 * @param array $changes The changes, as the case describes them.
	 * @return array[] The answers, in order.
	 */
	private function post_batch( array $changes ): array {
		// Each part's answer when it is served, which also maps its cart's keys while its lines are in the cart.
		$served  = array();
		$capture = function ( $response, $server, $request ) use ( &$served ) {
			unset( $server ); // Avoid parameter not used PHPCS errors.
			if ( $response instanceof \WP_REST_Response && $request instanceof \WP_REST_Request && in_array( $request->get_route(), self::ROUTES, true ) ) {
				$served[] = $this->get_answer( $response );
			}
			return $response;
		};

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/batch' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'requests' => array_map(
					function ( $change ) {
						return array(
							'method'  => 'POST',
							'path'    => self::ROUTES[ $change['kind'] ],
							'body'    => $this->resolve_input( $change['input'], false ),
							'headers' => array( 'Nonce' => wp_create_nonce( 'wc_store_api' ) ),
						);
					},
					$changes
				),
			)
		);

		add_filter( 'rest_post_dispatch', $capture, 10, 3 );
		try {
			$response = rest_get_server()->dispatch( $request );
		} finally {
			remove_filter( 'rest_post_dispatch', $capture, 10 );
		}

		$parts = json_decode( wp_json_encode( $response->get_data()['responses'] ?? array() ), true );
		$this->assertSame( 207, $response->get_status(), 'The batch route served the batch.' );
		$this->assertCount( count( $changes ), $parts, 'The batch response answers each part.' );
		$this->assertCount( count( $changes ), $served, 'The batch route served each part.' );

		$answers = array();
		foreach ( $parts as $index => $part ) {
			$answers[] = array(
				'status' => $part['status'],
				'cart'   => $part['status'] >= 400 ? $served[ $index ]['cart'] : $this->get_cart( $part['body'] ),
			);
		}
		return $answers;
	}

	/**
	 * A route's answer to a change, with the cart after it: a route answers a change it applies with the cart, and a
	 * rejected one with an error, after which the cart route gives the cart.
	 *
	 * @param \WP_REST_Response $response The route's response.
	 * @return array The status and the cart.
	 */
	private function get_answer( \WP_REST_Response $response ): array {
		return array(
			'status' => $response->get_status(),
			'cart'   => $this->get_cart( $response->is_error() ? null : json_decode( wp_json_encode( $response->get_data() ), true ) ),
		);
	}

	/**
	 * Creates a product of a case, and its variations, and gives each the next case-local ID.
	 *
	 * @param string $ref  The product's reference.
	 * @param array  $spec The product, as the case describes it.
	 */
	private function create_product( string $ref, array $spec ): void {
		$is_variable = isset( $spec['attributes'] );
		$product     = $is_variable ? new \WC_Product_Variable() : new \WC_Product_Simple();
		$product->set_props(
			array_merge(
				array(
					'name'              => ucfirst( str_replace( '-', ' ', $ref ) ),
					'regular_price'     => $spec['price'] ?? '10',
					'sold_individually' => $spec['soldIndividually'] ?? false,
					'stock_status'      => empty( $spec['outOfStock'] ) ? ProductStockStatus::IN_STOCK : ProductStockStatus::OUT_OF_STOCK,
					'post_password'     => $spec['password'] ?? '',
				),
				self::get_stock_props( $spec )
			)
		);

		if ( $is_variable ) {
			$attributes = array();
			foreach ( $spec['attributes'] as $name => $options ) {
				$attribute = new \WC_Product_Attribute();
				if ( taxonomy_is_product_attribute( $name ) ) {
					$attribute->set_id( wc_attribute_taxonomy_id_by_name( $name ) );
					$options = array_map(
						static function ( $slug ) use ( $name ) {
							return get_term_by( 'slug', $slug, $name )->term_id;
						},
						$options
					);
				}
				$attribute->set_name( $name );
				$attribute->set_options( $options );
				$attribute->set_position( count( $attributes ) );
				$attribute->set_visible( true );
				$attribute->set_variation( true );
				$attributes[] = $attribute;
			}
			$product->set_attributes( $attributes );
		}

		$product->save();
		$this->product_ids[ $ref ]             = $product->get_id();
		$this->local_ids[ $product->get_id() ] = count( $this->local_ids ) + 1;

		foreach ( $spec['variations'] ?? array() as $variation_ref => $variation_spec ) {
			$variation = new \WC_Product_Variation();
			$variation->set_props(
				array_merge(
					array(
						'parent_id'     => $product->get_id(),
						'regular_price' => $variation_spec['price'] ?? '10',
					),
					self::get_stock_props( $variation_spec )
				)
			);
			if ( ! empty( $variation_spec['disabled'] ) ) {
				$variation->set_status( ProductStatus::PRIVATE );
			}
			$variation->set_attributes( self::get_variation_attributes( $variation_spec['attributes'], '' ) );
			$variation->save();
			$this->product_ids[ $variation_ref ]     = $variation->get_id();
			$this->local_ids[ $variation->get_id() ] = count( $this->local_ids ) + 1;
		}

		if ( $is_variable ) {
			\WC_Product_Variable::sync( $product->get_id() );
		}
	}

	/**
	 * The stock props of a product or variation that manages a stock without backorders.
	 *
	 * @param array $spec The product, as the case describes it.
	 * @return array The props.
	 */
	private static function get_stock_props( array $spec ): array {
		return isset( $spec['stock'] )
			? array(
				'manage_stock'   => true,
				'stock_quantity' => $spec['stock'],
				'backorders'     => 'no',
			)
			: array();
	}

	/**
	 * Variation attributes keyed by sanitized attribute name, with a prefix.
	 *
	 * @param array  $attributes The attributes, keyed by attribute name.
	 * @param string $prefix     The prefix of each key.
	 * @return array The attributes.
	 */
	private static function get_variation_attributes( array $attributes, string $prefix ): array {
		$keyed = array();
		foreach ( $attributes as $name => $value ) {
			$keyed[ $prefix . sanitize_title( $name ) ] = $value;
		}
		ksort( $keyed );
		return $keyed;
	}

	/**
	 * Adds a line of the starting cart, as an earlier request did.
	 *
	 * @param array $line     The line, as the case describes it.
	 * @param array $products The case's products.
	 */
	private function add_setup_line( array $line, array $products ): void {
		$product_id = $this->product_ids[ $line['product'] ];
		$product    = wc_get_product( $product_id );
		$variation  = array();

		if ( $product->is_type( ProductType::VARIATION ) ) {
			foreach ( $products as $spec ) {
				if ( isset( $spec['variations'][ $line['product'] ] ) ) {
					$variation = self::get_variation_attributes(
						array_merge(
							array_filter( $spec['variations'][ $line['product'] ]['attributes'] ),
							$line['attributes'] ?? array()
						),
						'attribute_'
					);
				}
			}
		}

		$item_data = array_filter(
			array(
				'_parity_item_data' => $line['itemData'] ?? null,
				'_parity_parent'    => isset( $line['parent'] ) ? $this->line_keys[ $line['parent'] ] : null,
			)
		);

		$key = WC()->cart->add_to_cart(
			$product->get_parent_id() ? $product->get_parent_id() : $product_id,
			$line['quantity'],
			$product->get_parent_id() ? $product_id : 0,
			$variation,
			$item_data
		);
		$this->assertIsString( $key, "The starting cart line \"{$line['ref']}\" could not be added." );
		$this->line_keys[ $line['ref'] ] = $key;
	}

	/**
	 * A change's input with references resolved: to real IDs and keys for the request, or to case-local ones for
	 * the recording.
	 *
	 * @param array $input The input, as the case describes it.
	 * @param bool  $local Whether to resolve to case-local IDs and keys.
	 * @return array The input.
	 */
	private function resolve_input( array $input, bool $local ): array {
		if ( isset( $input['id'] ) && is_string( $input['id'] ) ) {
			$id          = $this->product_ids[ substr( $input['id'], 1 ) ];
			$input['id'] = $local ? $this->get_local_id( $id ) : $id;
		}
		if ( isset( $input['key'] ) && 0 === strpos( $input['key'], '@' ) ) {
			$key          = $this->line_keys[ substr( $input['key'], 1 ) ];
			$input['key'] = $local ? $this->get_local_key( $key ) : $key;
		}
		return $input;
	}

	/**
	 * The Store API product data of the case's products, with the recorded fields and case-local IDs, keyed as the
	 * `woocommerce` store keys it.
	 *
	 * @param int[] $product_ids The real IDs of the products.
	 * @return array The product data.
	 */
	private function get_product_data( array $product_ids ): array {
		$data = array(
			'products'          => array(),
			'productVariations' => array(),
		);
		foreach ( $product_ids as $product_id ) {
			$product = self::pick( $this->get_response_data( "/wc/store/v1/products/{$product_id}" ), self::PRODUCT_FIELDS );

			$product['id']         = $this->get_local_id( $product['id'] );
			$product['parent']     = $this->get_local_id( $product['parent'] );
			$product['variations'] = array_map(
				function ( $variation ) {
					$variation['id'] = $this->get_local_id( $variation['id'] );
					return $variation;
				},
				$product['variations']
			);

			$data[ 'variation' === $product['type'] ? 'productVariations' : 'products' ][ $product['id'] ] = $product;
		}
		return array_map(
			static function ( $products ) {
				return (object) $products;
			},
			$data
		);
	}

	/**
	 * A Store API cart, with the recorded fields and case-local IDs and keys.
	 *
	 * @param array|null $data A cart a route answered with, or null to get the cart.
	 * @return array The cart.
	 */
	private function get_cart( ?array $data = null ): array {
		$cart          = self::pick( $data ?? $this->get_response_data( '/wc/store/v1/cart' ), self::CART_FIELDS );
		$cart['items'] = array_map(
			function ( $item ) {
				$item['key']             = $this->get_local_key( $item['key'] );
				$item['parent_item_key'] = null === $item['parent_item_key'] ? null : $this->get_local_key( $item['parent_item_key'] );
				$item['id']              = $this->get_local_id( $item['id'] );
				return $item;
			},
			$cart['items']
		);
		return $cart;
	}

	/**
	 * The data of a Store API GET response, as plain arrays.
	 *
	 * @param string $route The route.
	 * @return array The data.
	 */
	private function get_response_data( string $route ): array {
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', $route ) );
		$this->assertSame( 200, $response->get_status(), "GET {$route} failed." );
		return json_decode( wp_json_encode( $response->get_data() ), true );
	}

	/**
	 * Keeps the declared fields of Store API data.
	 *
	 * @param array $data   The data.
	 * @param array $fields The fields: names, and nested fields keyed by name.
	 * @return array The fields' data.
	 */
	private static function pick( array $data, array $fields ): array {
		if ( array( 0 ) === array_keys( $fields ) && is_array( $fields[0] ) ) {
			return array_map(
				static function ( $item ) use ( $fields ) {
					return self::pick( $item, $fields[0] );
				},
				$data
			);
		}
		$picked = array();
		foreach ( $fields as $name => $field ) {
			if ( is_int( $name ) ) {
				$picked[ $field ] = $data[ $field ] ?? null;
			} else {
				$picked[ $name ] = self::pick( $data[ $name ], $field );
			}
		}
		return $picked;
	}

	/**
	 * A product's case-local ID, or 0 for none.
	 *
	 * @param int $product_id The real ID.
	 * @return int The case-local ID.
	 */
	private function get_local_id( int $product_id ): int {
		return $product_id ? $this->local_ids[ $product_id ] : 0;
	}

	/**
	 * A line's key rebuilt with case-local IDs, as the server builds keys. Item data that names another line names
	 * its case-local key. A line keeps its key once removed.
	 *
	 * @param string $key The real key.
	 * @return string The case-local key, or the key itself when no line ever had it.
	 */
	private function get_local_key( string $key ): string {
		$item = WC()->cart->get_cart_item( $key );
		if ( isset( $this->local_keys[ $key ] ) || ! $item ) {
			return $this->local_keys[ $key ] ?? $key;
		}

		$item_data = array();
		foreach ( $item as $name => $value ) {
			if ( 0 === strpos( $name, '_parity_' ) ) {
				$item_data[ $name ] = '_parity_parent' === $name ? $this->get_local_key( $value ) : $value;
			}
		}

		$this->local_keys[ $key ] = WC()->cart->generate_cart_id(
			$this->get_local_id( $item['product_id'] ),
			$this->get_local_id( $item['variation_id'] ),
			$item['variation'],
			$item_data
		);
		return $this->local_keys[ $key ];
	}

	/**
	 * Encodes data as the recording holds it.
	 *
	 * @param mixed $data The data.
	 * @return string The JSON.
	 */
	private static function encode( $data ): string {
		return wp_json_encode( json_decode( wp_json_encode( $data ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Reads a parity file.
	 *
	 * @param string $file  The file name.
	 * @param bool   $assoc Whether to read objects as arrays.
	 * @return mixed The data.
	 */
	private static function read_json( string $file, bool $assoc = false ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture.
		return json_decode( (string) file_get_contents( WC_ABSPATH . self::PARITY_FOLDER . $file ), $assoc, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * Writes the formulas table or a case's answers to the recording, which keeps the order of the case file and only
	 * its cases.
	 *
	 * @param string|null $id   The case ID, or null for the formulas table.
	 * @param string      $data The table or the answers, encoded.
	 */
	private static function record( ?string $id, string $data ): void {
		$path      = WC_ABSPATH . self::PARITY_FOLDER . 'parity-recording.json';
		$recording = file_exists( $path ) ? self::read_json( 'parity-recording.json' ) : new \stdClass();
		$formulas  = null === $id ? json_decode( $data ) : ( $recording->formulas ?? null );
		$cases     = $recording->cases ?? new \stdClass();
		if ( null !== $id ) {
			$cases->{$id} = json_decode( $data );
		}

		$ordered = new \stdClass();
		foreach ( self::read_json( 'parity-cases.json', true )['cases'] as $parity_case ) {
			if ( isset( $cases->{$parity_case['id']} ) ) {
				$ordered->{$parity_case['id']} = $cases->{$parity_case['id']};
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local test fixture.
		file_put_contents(
			$path,
			self::encode(
				array(
					'formulas' => $formulas,
					'cases'    => $ordered,
				)
			) . "\n"
		);
	}
}
