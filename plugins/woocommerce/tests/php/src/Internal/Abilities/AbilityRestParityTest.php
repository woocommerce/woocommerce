<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities;

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Enums\ProductType;
use WC_REST_Unit_Test_Case;

/**
 * Applies the same change once through the wc/v3 REST API and once through the matching Core ability, each to its
 * own copy of the starting object, and compares what was stored and which WooCommerce actions fired.
 */
class AbilityRestParityTest extends WC_REST_Unit_Test_Case {

	/**
	 * Differences between REST and the ability that the cases show today: the differing snapshot keys and why they differ.
	 * A listed key that stops differing fails the test, so the list cannot outlive its entries.
	 */
	private const EXCEPTIONS = array(
		'product: local attribute'                       => array(
			'reason' => 'gap: the ability takes attributes only on variable products and refuses the call; REST and wp-admin take them on any product.',
			'keys'   => array(
				'action.woocommerce_after_product_object_save',
				'action.woocommerce_before_product_object_save',
				'action.woocommerce_delete_product_transients',
				'action.woocommerce_product_attributes_updated',
				'action.woocommerce_product_object_updated_props',
				'action.woocommerce_product_read',
				'action.woocommerce_update_product',
				'meta._product_attributes',
				'result.error',
			),
		),
		'product: local attribute on a variable product' => array(
			'reason' => 'deliberate: the ability schema documents visible and variation as defaulting to true; REST defaults both to false.',
			'keys'   => array( 'meta._product_attributes' ),
		),
	);

	/**
	 * A fresh server for each test registers the settings groups again, after the previous test restored the hooks.
	 *
	 * @var bool
	 */
	protected static $reuse_rest_server = false;

	/**
	 * Actions that only one of the two channels has by design, such as the REST insert hooks.
	 */
	private const CHANNEL_ACTION_PREFIXES = array( 'woocommerce_rest_', 'woocommerce_ability_', 'woocommerce_abilities_' );

	/**
	 * Meta that records who edited when, not what the change stored.
	 */
	private const IGNORED_META = array( '_edit_lock', '_edit_last' );

	/**
	 * An administrator, who may use both channels.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Create the administrator.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Log in as the administrator, and register the routes before any call is recorded.
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$administrator_id );
		$this->server->get_routes();
	}

	/**
	 * Each row: the resource, its starting state, the REST call and the ability call that make the same change.
	 *
	 * @return array<string, array{0: string, 1: array, 2: array{0: string, 1: string, 2: array}, 3: array{0: string, 1: array}}>
	 */
	public function provider_cases(): array {
		return array(
			'product: simple to external'       => array(
				'product',
				array(
					'regular_price'  => '10',
					'manage_stock'   => true,
					'stock_quantity' => 0,
					'stock_status'   => ProductStockStatus::OUT_OF_STOCK,
				),
				array( 'PUT', '/wc/v3/products/%d', array( 'type' => ProductType::EXTERNAL ) ),
				array( 'woocommerce/product-update', array( 'type' => ProductType::EXTERNAL ) ),
			),
			'product: sale price with dates'    => array(
				'product',
				array( 'regular_price' => '10' ),
				array(
					'PUT',
					'/wc/v3/products/%d',
					array(
						'sale_price'        => '8',
						'date_on_sale_from' => '2030-01-01T00:00:00',
						'date_on_sale_to'   => '2030-01-31T23:59:59',
					),
				),
				array(
					'woocommerce/product-update',
					array(
						'sale_price'        => '8',
						'date_on_sale_from' => '2030-01-01T00:00:00',
						'date_on_sale_to'   => '2030-01-31T23:59:59',
					),
				),
			),
			'product: manage stock'             => array(
				'product',
				array( 'regular_price' => '10' ),
				array(
					'PUT',
					'/wc/v3/products/%d',
					array(
						'manage_stock'   => true,
						'stock_quantity' => 5,
					),
				),
				array(
					'woocommerce/product-update',
					array(
						'manage_stock'   => true,
						'stock_quantity' => 5,
					),
				),
			),
			'product: local attribute'          => array(
				'product',
				array( 'regular_price' => '10' ),
				array(
					'PUT',
					'/wc/v3/products/%d',
					array(
						'attributes' => array(
							array(
								'name'    => 'Color',
								'options' => array( 'Red', 'Blue' ),
							),
						),
					),
				),
				array(
					'woocommerce/product-update',
					array(
						'attributes' => array(
							array(
								'name'    => 'Color',
								'options' => array( 'Red', 'Blue' ),
							),
						),
					),
				),
			),
			'product: local attribute on a variable product' => array(
				'product',
				array( 'type' => ProductType::VARIABLE ),
				array(
					'PUT',
					'/wc/v3/products/%d',
					array(
						'attributes' => array(
							array(
								'name'    => 'Color',
								'options' => array( 'Red', 'Blue' ),
							),
						),
					),
				),
				array(
					'woocommerce/product-update',
					array(
						'attributes' => array(
							array(
								'name'    => 'Color',
								'options' => array( 'Red', 'Blue' ),
							),
						),
					),
				),
			),
			'product: draft to publish'         => array(
				'product',
				array(
					'regular_price' => '10',
					'status'        => ProductStatus::DRAFT,
				),
				array( 'PUT', '/wc/v3/products/%d', array( 'status' => ProductStatus::PUBLISH ) ),
				array( 'woocommerce/product-update', array( 'status' => ProductStatus::PUBLISH ) ),
			),
			'settings: decimal equals thousand' => array(
				'settings',
				array(
					'woocommerce_price_thousand_sep' => ',',
					'woocommerce_price_decimal_sep'  => '.',
				),
				array( 'PUT', '/wc/v3/settings/general/woocommerce_price_decimal_sep', array( 'value' => ',' ) ),
				array(
					'woocommerce/settings-update',
					array(
						'group'    => 'general',
						'settings' => array(
							array(
								'id'    => 'woocommerce_price_decimal_sep',
								'value' => ',',
							),
						),
					),
				),
			),
		);
	}

	/**
	 * @testdox Should list exceptions only for cases that exist.
	 */
	public function test_exceptions_name_existing_cases(): void {
		$this->assertSame( array(), array_diff( array_keys( self::EXCEPTIONS ), array_keys( $this->provider_cases() ) ), 'Remove the exceptions of cases that no longer exist.' );
	}

	/**
	 * @testdox Should store the same data and fire the same actions through REST and the ability.
	 * @dataProvider provider_cases
	 *
	 * @param string $kind     Resource the case changes.
	 * @param array  $start    Starting state.
	 * @param array  $rest     REST method, route with a %d for the object ID, and parameters.
	 * @param array  $ability  Ability name and input without the object ID.
	 */
	public function test_ability_matches_rest( string $kind, array $start, array $rest, array $ability ): void {
		$case = $this->dataName();

		$object_id = $this->arrange( $kind, $start );
		$request   = new \WP_REST_Request( $rest[0], sprintf( $rest[1], $object_id ) );
		$request->set_body_params( $rest[2] );
		$rest_state = $this->record(
			$kind,
			$object_id,
			static fn() => rest_do_request( $request )->as_error()
		);

		$object_id     = $this->arrange( $kind, $start );
		$input         = 'product' === $kind ? array( 'id' => $object_id ) + $ability[1] : $ability[1];
		$ability_state = $this->record(
			$kind,
			$object_id,
			static function () use ( $ability, $input ) {
				$registered = wp_get_ability( $ability[0] );
				$result     = $registered ? $registered->execute( $input ) : new \WP_Error( 'ability_not_registered', $ability[0] );
				return is_wp_error( $result ) ? $result : null;
			}
		);

		$differences = array();
		foreach ( array_unique( array_merge( array_keys( $rest_state ), array_keys( $ability_state ) ) ) as $key ) {
			if ( ( $rest_state[ $key ] ?? null ) !== ( $ability_state[ $key ] ?? null ) ) {
				$differences[ $key ] = array(
					'rest'    => $rest_state[ $key ] ?? null,
					'ability' => $ability_state[ $key ] ?? null,
				);
			}
		}
		ksort( $differences );

		$expected = self::EXCEPTIONS[ $case ]['keys'] ?? array();
		sort( $expected );
		$this->assertSame(
			$expected,
			array_keys( $differences ),
			"The ability and REST differ in other keys than the listed exceptions of {$case}. Fix the ability, or add a key that differs on purpose to EXCEPTIONS with the reason; remove a listed key that no longer differs.\n" . var_export( $differences, true ) // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		);
	}

	/**
	 * Create the starting object, or set the starting options. Returns the object ID, 0 for settings.
	 *
	 * @param string $kind     Resource the case changes.
	 * @param array  $start    Starting state.
	 * @return int
	 */
	private function arrange( string $kind, array $start ): int {
		if ( 'settings' === $kind ) {
			foreach ( $start as $option => $value ) {
				update_option( $option, $value );
			}
			return 0;
		}

		$product = ProductType::VARIABLE === ( $start['type'] ?? '' ) ? new \WC_Product_Variable() : new \WC_Product_Simple();
		unset( $start['type'] );
		$product->set_props( array( 'name' => 'Parity product' ) + $start );
		return $product->save();
	}

	/**
	 * Run a call and flatten what it stored and the WooCommerce actions it fired into comparable keys.
	 *
	 * @param string   $kind      Resource the case changes.
	 * @param int      $object_id Object the call changes.
	 * @param callable $call      Returns the error of the call, or null.
	 * @return array<string, mixed>
	 */
	private function record( string $kind, int $object_id, callable $call ): array {
		global $wp_actions;
		$before = $wp_actions;

		$error = $call();
		$state = array( 'result.error' => $error instanceof \WP_Error ? $error->get_error_code() . ': ' . $error->get_error_message() : null );

		foreach ( $wp_actions as $action => $count ) {
			if ( $count > ( $before[ $action ] ?? 0 ) && 0 === strpos( $action, 'woocommerce_' ) && ! $this->is_channel_action( $action ) ) {
				$state[ "action.{$action}" ] = true;
			}
		}

		wp_cache_flush();

		return $state + ( 'settings' === $kind ? $this->snapshot_settings() : $this->snapshot_product( $object_id ) );
	}

	/**
	 * Whether an action belongs to only one of the two channels.
	 *
	 * @param string $action Action name.
	 * @return bool
	 */
	private function is_channel_action( string $action ): bool {
		foreach ( self::CHANNEL_ACTION_PREFIXES as $prefix ) {
			if ( 0 === strpos( $action, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The price separator options.
	 *
	 * @return array<string, mixed>
	 */
	private function snapshot_settings(): array {
		return array(
			'option.woocommerce_price_thousand_sep' => get_option( 'woocommerce_price_thousand_sep' ),
			'option.woocommerce_price_decimal_sep'  => get_option( 'woocommerce_price_decimal_sep' ),
		);
	}

	/**
	 * The post fields, terms, meta and lookup row of a product, read from the database. IDs are left out, since the
	 * twins differ in them.
	 *
	 * @param int $product_id Product ID.
	 * @return array<string, mixed>
	 */
	private function snapshot_product( int $product_id ): array {
		global $wpdb;

		$post  = get_post( $product_id, ARRAY_A ) ?? array();
		$state = array();
		foreach ( array( 'post_status', 'post_type', 'post_title', 'post_content', 'post_excerpt', 'post_parent', 'menu_order', 'comment_status', 'post_password' ) as $field ) {
			$state[ "post.{$field}" ] = $post[ $field ] ?? null;
		}

		foreach ( get_object_taxonomies( 'product' ) as $taxonomy ) {
			$slugs = wp_get_object_terms( $product_id, $taxonomy, array( 'fields' => 'slugs' ) );
			if ( is_array( $slugs ) && $slugs ) {
				sort( $slugs );
				$state[ "term.{$taxonomy}" ] = $slugs;
			}
		}

		$meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $product_id ), ARRAY_A );
		foreach ( $meta as $row ) {
			if ( ! in_array( $row['meta_key'], self::IGNORED_META, true ) ) {
				$state[ "meta.{$row['meta_key']}" ][] = $row['meta_value'];
			}
		}

		$lookup = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $product_id ), ARRAY_A );
		foreach ( (array) $lookup as $column => $value ) {
			if ( 'product_id' !== $column ) {
				$state[ "lookup.{$column}" ] = $value;
			}
		}

		return $state;
	}
}
