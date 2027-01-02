<?php
/**
 * Tests for the WC_Admin_Post_Types class.
 *
 * @package WooCommerce\Tests\Admin
 */

declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Class WC_Admin_Post_Types_Test.
 */
class WC_Admin_Post_Types_Test extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var WC_Admin_Post_Types
	 */
	private $sut;

	/**
	 * The original request data.
	 *
	 * @var array
	 */
	private $original_request;

	/**
	 * The original current user ID.
	 *
	 * @var int
	 */
	private $original_user_id;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-post-types.php';

		$reflection             = new ReflectionClass( WC_Admin_Post_Types::class );
		$this->sut              = $reflection->newInstanceWithoutConstructor();
		$this->original_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->original_user_id = get_current_user_id();
		$administrator_user_id  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $administrator_user_id );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		$_REQUEST = $this->original_request;
		wp_set_current_user( $this->original_user_id );

		parent::tearDown();
	}

	/**
	 * @testdox The selected return-policy page has a Pages-list label, even while it is a draft.
	 */
	public function test_return_policy_page_display_state(): void {
		$page_id  = $this->factory->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$other_id = $this->factory->post->create( array( 'post_type' => 'page' ) );
		update_option( 'woocommerce_refund_returns_page_id', $page_id );

		$this->assertSame(
			array(
				'draft'                      => 'Draft',
				'wc_page_for_refund_returns' => 'Refund and Returns Policy Page',
			),
			$this->sut->add_display_post_states( array( 'draft' => 'Draft' ), get_post( $page_id ) ),
			'The selected draft should retain its status and show the return-policy page label.'
		);
		$this->assertSame( array(), $this->sut->add_display_post_states( array(), get_post( $other_id ) ), 'Unrelated pages should not receive the return-policy label.' );
	}

	/**
	 * @testdox The CPT Add Order screen leaves insertion to WordPress without redirecting or eagerly saving order metadata.
	 */
	public function test_new_order_screen_leaves_creation_to_wordpress(): void {
		global $wp_filter;

		$previous_hpos_state = OrderUtil::custom_orders_table_usage_is_enabled();
		$previous_get        = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$redirected_to       = '';
		$order_id            = 0;
		$hooked_admin        = new WC_Admin_Post_Types();
		$intercept_redirect  = static function ( string $location ) use ( &$redirected_to, &$order_id ) {
			$redirected_to = $location;
			parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query_args );
			$order_id = absint( $query_args['post'] ?? 0 );
			throw new RuntimeException( 'Order redirect intercepted.' );
		};
		$draft_query         = array(
			'post_type'   => 'shop_order',
			'post_status' => 'auto-draft',
			'fields'      => 'ids',
			'numberposts' => -1,
		);

		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		add_filter( 'wp_redirect', $intercept_redirect );
		OrderHelper::toggle_cot_feature_and_usage( false );

		try {
			$_GET            = array( 'post_type' => 'shop_order' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$existing_drafts = get_posts( $draft_query );

			try {
				do_action( 'load-post-new.php' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment, WordPress.NamingConventions.ValidHookName.UseUnderscores -- Simulate the existing WordPress page-load hook.
			} catch ( RuntimeException $error ) {
				$this->assertSame( 'Order redirect intercepted.', $error->getMessage() );
			}

			$this->assertSame( '', $redirected_to, 'WooCommerce must let WordPress continue handling the Add Order request.' );
			$this->assertSame( $existing_drafts, get_posts( $draft_query ), 'Loading the screen must not pre-create an order.' );

			$post     = get_default_post_to_edit( 'shop_order', true );
			$order_id = $post->ID;

			$this->assertSame( 'auto-draft', $post->post_status );
			$this->assertFalse( metadata_exists( 'post', $order_id, '_prices_include_tax' ), 'The native draft should not have tax metadata until a CRUD save.' );
			$this->assertFalse( metadata_exists( 'post', $order_id, '_order_currency' ), 'The native draft should not have currency metadata until a CRUD save.' );
		} finally {
			if ( $order_id ) {
				wp_delete_post( $order_id, true );
			}
			$_GET = $previous_get; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			OrderHelper::toggle_cot_feature_and_usage( $previous_hpos_state );
			remove_filter( 'wp_redirect', $intercept_redirect );
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			foreach ( $wp_filter as $hook_name => $hook ) {
				foreach ( $hook->callbacks ?? array() as $priority => $callbacks ) {
					foreach ( $callbacks as $callback ) {
						if ( is_array( $callback['function'] ) && $hooked_admin === $callback['function'][0] ) {
							remove_filter( $hook_name, $callback['function'], $priority );
						}
					}
				}
			}
		}
	}

	/**
	 * @testdox Quick Edit explicitly saves active, future, expired, and empty sale schedules for supported product types.
	 * @dataProvider explicit_schedule_provider
	 *
	 * @param string      $product_type Product type.
	 * @param string|null $initial_from Initial sale start date.
	 * @param string|null $initial_to Initial sale end date.
	 * @param string      $submitted_from Submitted sale start date.
	 * @param string      $submitted_to Submitted sale end date.
	 * @param string|null $expected_from Expected sale start date.
	 * @param string|null $expected_to Expected sale end date.
	 */
	public function test_quick_edit_saves_explicit_sale_schedule(
		string $product_type,
		?string $initial_from,
		?string $initial_to,
		string $submitted_from,
		string $submitted_to,
		?string $expected_from,
		?string $expected_to
	): void {
		$product = $this->create_product( $product_type );
		$product->set_regular_price( '100' );
		$product->set_sale_price( '80' );
		$product->set_date_on_sale_from( $initial_from );
		$product->set_date_on_sale_to( $initial_to );
		$product->save();

		$this->quick_edit(
			$product,
			array(
				'_regular_price'         => '100',
				'_sale_price'            => '70',
				'_sale_price_dates_from' => $submitted_from,
				'_sale_price_dates_to'   => $submitted_to,
			)
		);

		$updated_product = wc_get_product( $product->get_id() );

		$this->assertSame( '70', $updated_product->get_sale_price( 'edit' ), 'Quick Edit should persist the submitted sale price.' );
		$this->assert_date( $expected_from, $updated_product->get_date_on_sale_from( 'edit' ), 'start' );
		$this->assert_date( $expected_to, $updated_product->get_date_on_sale_to( 'edit' ), 'end' );
	}

	/**
	 * Provides sale schedule states and supported product types.
	 *
	 * @return array<string, array{string, ?string, ?string, string, string, ?string, ?string}>
	 */
	public static function explicit_schedule_provider(): array {
		return array(
			'active simple schedule'   => array( ProductType::SIMPLE, '2000-01-01 00:00:00', '2099-12-31 23:59:59', '2000-01-01', '2099-12-31', '2000-01-01 00:00:00', '2099-12-31 23:59:59' ),
			'future external schedule' => array( ProductType::EXTERNAL, '2098-01-01 00:00:00', '2098-12-31 23:59:59', '2098-02-01', '2098-11-30', '2098-02-01 00:00:00', '2098-11-30 23:59:59' ),
			'expired simple schedule'  => array( ProductType::SIMPLE, '2000-01-01 00:00:00', '2001-01-01 23:59:59', '2000-01-01', '2001-01-01', '2000-01-01 00:00:00', '2001-01-01 23:59:59' ),
			'valid leap day schedule'  => array( ProductType::SIMPLE, null, null, '2024-02-29', '2024-02-29', '2024-02-29 00:00:00', '2024-02-29 23:59:59' ),
			'empty external schedule'  => array( ProductType::EXTERNAL, null, null, '', '', null, null ),
		);
	}

	/**
	 * @testdox Quick Edit preserves explicit sale dates when only prices are submitted.
	 */
	public function test_quick_edit_price_only_request_preserves_sale_dates(): void {
		$product = $this->create_product( ProductType::SIMPLE );
		$product->set_regular_price( '100' );
		$product->set_sale_price( '80' );
		$product->set_date_on_sale_from( '2000-01-01 00:00:00' );
		$product->set_date_on_sale_to( '2001-01-01 23:59:59' );
		$product->save();

		$this->quick_edit(
			$product,
			array(
				'_regular_price' => '90',
				'_sale_price'    => '70',
			)
		);

		$updated_product = wc_get_product( $product->get_id() );

		$this->assertSame( '90', $updated_product->get_regular_price( 'edit' ), 'Quick Edit should persist the regular price.' );
		$this->assertSame( '70', $updated_product->get_sale_price( 'edit' ), 'Quick Edit should persist the sale price.' );
		$this->assert_date( '2000-01-01 00:00:00', $updated_product->get_date_on_sale_from( 'edit' ), 'start' );
		$this->assert_date( '2001-01-01 23:59:59', $updated_product->get_date_on_sale_to( 'edit' ), 'end' );
	}

	/**
	 * @testdox Quick Edit updates sale dates without requiring price fields.
	 */
	public function test_quick_edit_date_only_request_updates_sale_dates(): void {
		$product = $this->create_product( ProductType::SIMPLE );
		$product->set_regular_price( '100' );
		$product->set_sale_price( '80' );
		$product->save();

		$this->quick_edit(
			$product,
			array(
				'_sale_price_dates_from' => '2098-03-04',
				'_sale_price_dates_to'   => '2098-04-05',
			)
		);

		$updated_product = wc_get_product( $product->get_id() );

		$this->assertSame( '100', $updated_product->get_regular_price( 'edit' ), 'Quick Edit should preserve the regular price.' );
		$this->assertSame( '80', $updated_product->get_sale_price( 'edit' ), 'Quick Edit should preserve the sale price.' );
		$this->assert_date( '2098-03-04 00:00:00', $updated_product->get_date_on_sale_from( 'edit' ), 'start' );
		$this->assert_date( '2098-04-05 23:59:59', $updated_product->get_date_on_sale_to( 'edit' ), 'end' );
	}

	/**
	 * @testdox Quick Edit intentionally clears submitted empty sale dates.
	 */
	public function test_quick_edit_clears_sale_dates(): void {
		$product = $this->create_product( ProductType::SIMPLE );
		$product->set_date_on_sale_from( '2000-01-01 00:00:00' );
		$product->set_date_on_sale_to( '2099-12-31 23:59:59' );
		$product->save();

		$this->quick_edit(
			$product,
			array(
				'_sale_price_dates_from' => '',
				'_sale_price_dates_to'   => '',
			)
		);

		$updated_product = wc_get_product( $product->get_id() );

		$this->assertNull( $updated_product->get_date_on_sale_from( 'edit' ), 'Quick Edit should clear the sale start date.' );
		$this->assertNull( $updated_product->get_date_on_sale_to( 'edit' ), 'Quick Edit should clear the sale end date.' );
	}

	/**
	 * @testdox Quick Edit preserves sale dates when submitted values are invalid.
	 * @dataProvider invalid_sale_date_provider
	 *
	 * @param mixed $submitted_date Submitted sale date.
	 */
	public function test_quick_edit_preserves_sale_dates_for_invalid_values( $submitted_date ): void {
		$product = $this->create_product( ProductType::SIMPLE );
		$product->set_date_on_sale_from( '2098-01-01 00:00:00' );
		$product->set_date_on_sale_to( '2098-12-31 23:59:59' );
		$product->save();

		$this->quick_edit(
			$product,
			array(
				'_sale_price_dates_from' => $submitted_date,
				'_sale_price_dates_to'   => $submitted_date,
			)
		);

		$updated_product = wc_get_product( $product->get_id() );

		$this->assert_date( '2098-01-01 00:00:00', $updated_product->get_date_on_sale_from( 'edit' ), 'start' );
		$this->assert_date( '2098-12-31 23:59:59', $updated_product->get_date_on_sale_to( 'edit' ), 'end' );
	}

	/**
	 * Provides invalid sale dates.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function invalid_sale_date_provider(): array {
		return array(
			'unparseable string' => array( 'tomorow' ),
			'non-string value'   => array( array( '2025-02-28' ) ),
			'invalid leap day'   => array( '2025-02-29' ),
			'invalid June day'   => array( '2025-06-31' ),
			'zero month'         => array( '2025-00-30' ),
			'month without zero' => array( '2025-2-03' ),
			'time suffix'        => array( '2025-02-03 00:00:00' ),
			'whitespace only'    => array( ' ' ),
			'padded date'        => array( ' 2025-02-03 ' ),
		);
	}

	/**
	 * @testdox Quick Edit and Bulk Edit save the selected shipping class when its slug contains encoded characters.
	 *
	 * @testWith ["quick", "速達"]
	 *           ["bulk", "速達"]
	 *           ["quick", "air速達"]
	 *           ["bulk", "air速達"]
	 * @param string $mode Edit mode.
	 * @param string $name Shipping class name.
	 */
	public function test_edit_saves_encoded_shipping_class( string $mode, string $name ): void {
		// Stripping the encoded characters from air速達 would select this other class.
		$this->factory->term->create(
			array(
				'taxonomy' => 'product_shipping_class',
				'name'     => 'air',
			)
		);
		$selected = $this->factory->term->create_and_get(
			array(
				'taxonomy' => 'product_shipping_class',
				'name'     => $name,
			)
		);
		$product  = WC_Helper_Product::create_simple_product();
		$request  = array( '_shipping_class' => $selected->slug );

		if ( 'quick' === $mode ) {
			$this->quick_edit( $product, $request );
		} else {
			$this->bulk_edit( array( $product ), $request );
		}

		$this->assertSame(
			array( $selected->term_id ),
			wp_get_object_terms( $product->get_id(), 'product_shipping_class', array( 'fields' => 'ids' ) ),
			'The product should have the exact shipping class selected in the editor.'
		);
	}

	/**
	 * @testdox Bulk Edit updates categories and brands, preserving mixed and omitted terms.
	 *
	 * @testWith ["product_cat", "category_ids"]
	 *           ["product_brand", "brand_ids"]
	 * @param string $taxonomy Product taxonomy.
	 * @param string $property Product property.
	 */
	public function test_bulk_edit_taxonomy_scope( string $taxonomy, string $property ): void {
		$terms = array();
		foreach ( array( 'Removed', 'Mixed', 'Omitted', 'Added' ) as $name ) {
			$terms[] = $this->factory->term->create(
				array(
					'taxonomy' => $taxonomy,
					'name'     => $name,
				)
			);
		}
		$product = WC_Helper_Product::create_simple_product();
		$product->{"set_$property"}( array( $terms[0], $terms[1], $terms[2] ) );
		$product->save();

		$this->bulk_edit(
			array( $product ),
			array(
				'wc_bulk_edit_taxonomies'    => array( $taxonomy => implode( ',', array( $terms[0], $terms[1], $terms[3] ) ) ),
				'wc_bulk_edit_indeterminate' => array( $taxonomy => array( $terms[1] ) ),
				'tax_input'                  => array( $taxonomy => array( $terms[3] ) ),
			)
		);

		$this->assertEqualsCanonicalizing(
			array( $terms[1], $terms[2], $terms[3] ),
			wp_get_object_terms( $product->get_id(), $taxonomy, array( 'fields' => 'ids' ) ),
			'Category and brand assignments should change, with mixed and omitted terms preserved.'
		);
	}

	/**
	 * @testdox Bulk Edit applies percentage price and stock changes to each edited product.
	 *
	 * Deliberately not a "leaves unselected products alone" test. Selection happens in
	 * core's bulk-edit loop over $_REQUEST['post'], which calls the WooCommerce handler
	 * once per selected post; this test drives that handler directly, so an untouched
	 * third product would only ever read back the values the test itself wrote.
	 */
	public function test_bulk_edit_applies_percentage_price_and_stock_changes(): void {
		$first_product  = WC_Helper_Product::create_simple_product();
		$second_product = WC_Helper_Product::create_simple_product();

		$first_product->set_regular_price( '100' );
		$first_product->set_sale_price( '80' );
		$first_product->set_manage_stock( true );
		$first_product->set_stock_quantity( 10 );
		$first_product->save();

		$second_product->set_regular_price( '12.34' );
		$second_product->set_sale_price( '10' );
		$second_product->set_manage_stock( true );
		$second_product->set_stock_quantity( 4 );
		$second_product->save();

		update_option( 'woocommerce_manage_stock', 'yes' );

		$this->bulk_edit(
			array( $first_product, $second_product ),
			array(
				'change_regular_price' => '2',
				'_regular_price'       => '10%',
				'change_sale_price'    => '4',
				'_sale_price'          => '10%',
				'_manage_stock'        => 'yes',
				'change_stock'         => '2',
				'_stock'               => '10',
			)
		);

		$this->assert_product_prices_and_stock( $first_product->get_id(), '110', '99', 20 );
		$this->assert_product_prices_and_stock( $second_product->get_id(), '13.57', '12.21', 14 );
	}

	/**
	 * @testdox Bulk Edit persists sale-price edge cases.
	 * @dataProvider bulk_edit_sale_price_edge_case_provider
	 *
	 * @param string              $initial_regular_price Initial regular price.
	 * @param string              $initial_sale_price Initial sale price.
	 * @param array<string,mixed> $request_data Bulk Edit request fields.
	 * @param string              $expected_regular_price Expected regular price.
	 * @param string              $expected_sale_price Expected sale price.
	 */
	public function test_bulk_edit_sale_price_edge_cases(
		string $initial_regular_price,
		string $initial_sale_price,
		array $request_data,
		string $expected_regular_price,
		string $expected_sale_price
	): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( $initial_regular_price );
		$product->set_sale_price( $initial_sale_price );
		$product->save();

		$this->bulk_edit( array( $product ), $request_data );

		/** @var WC_Product $updated_product */
		$updated_product = wc_get_product( $product->get_id() );
		$this->assertSame( $expected_regular_price, $updated_product->get_regular_price( 'edit' ), 'Bulk Edit should persist the expected regular price.' );
		$this->assertSame( $expected_sale_price, $updated_product->get_sale_price( 'edit' ), 'Bulk Edit should persist the expected sale price.' );
	}

	/**
	 * Provides Bulk Edit price operations and expected persisted values.
	 *
	 * @return array<string, array{string, string, array<string, string>, string, string}>
	 */
	public static function bulk_edit_sale_price_edge_case_provider(): array {
		return array(
			'fixed regular increase'             => array(
				'100',
				'80',
				array(
					'change_regular_price' => '2',
					'_regular_price'       => '10',
				),
				'110',
				'80',
			),
			'percentage regular increase'        => array(
				'100',
				'80',
				array(
					'change_regular_price' => '2',
					'_regular_price'       => '10%',
				),
				'110',
				'80',
			),
			'fixed sale decrease'                => array(
				'100',
				'80',
				array(
					'change_sale_price' => '3',
					'_sale_price'       => '5',
				),
				'100',
				'75',
			),
			'percentage sale decrease'           => array(
				'100',
				'80',
				array(
					'change_sale_price' => '3',
					'_sale_price'       => '10%',
				),
				'100',
				'72',
			),
			'regular basis percentage'           => array(
				'100',
				'80',
				array(
					'change_sale_price' => '4',
					'_sale_price'       => '10%',
				),
				'100',
				'90',
			),
			'absent sale percentage decrease'    => array(
				'100',
				'',
				array(
					'change_sale_price' => '3',
					'_sale_price'       => '10%',
				),
				'100',
				'90',
			),
			'literal zero sale increase'         => array(
				'100',
				'0',
				array(
					'change_sale_price' => '2',
					'_sale_price'       => '10%',
				),
				'100',
				'0',
			),
			'empty change-to clearing'           => array(
				'100',
				'80',
				array(
					'change_sale_price' => '1',
					'_sale_price'       => '',
				),
				'100',
				'',
			),
			'two-decimal regular-basis rounding' => array(
				'12.34',
				'',
				array(
					'change_sale_price' => '4',
					'_sale_price'       => '10%',
				),
				'12.34',
				'11.11',
			),
		);
	}

	/**
	 * @testdox Quick Edit stores sale boundaries in the site timezone.
	 */
	public function test_quick_edit_uses_site_timezone_for_sale_dates(): void {
		$original_timezone = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'America/New_York' );

		try {
			$product = $this->create_product( ProductType::EXTERNAL );
			$this->quick_edit(
				$product,
				array(
					'_sale_price_dates_from' => '2098-06-01',
					'_sale_price_dates_to'   => '2098-06-30',
				)
			);

			$updated_product = wc_get_product( $product->get_id() );
			$start_date      = $updated_product->get_date_on_sale_from( 'edit' );
			$end_date        = $updated_product->get_date_on_sale_to( 'edit' );
		} finally {
			update_option( 'timezone_string', $original_timezone );
		}

		$this->assertInstanceOf( WC_DateTime::class, $start_date, 'Quick Edit should set the sale start date.' );
		$this->assertInstanceOf( WC_DateTime::class, $end_date, 'Quick Edit should set the sale end date.' );
		$this->assertSame( '2098-06-01 00:00:00', $start_date->date( 'Y-m-d H:i:s' ), 'The sale should start at the beginning of the local day.' );
		$this->assertSame( '2098-06-30 23:59:59', $end_date->date( 'Y-m-d H:i:s' ), 'The sale should end at the end of the local day.' );
		$this->assertSame( 'America/New_York', $start_date->getTimezone()->getName(), 'The start date should use the site timezone.' );
		$this->assertSame( 'America/New_York', $end_date->getTimezone()->getName(), 'The end date should use the site timezone.' );
	}

	/**
	 * Create a supported product type.
	 *
	 * @param string $product_type Product type.
	 * @return WC_Product
	 */
	private function create_product( string $product_type ): WC_Product {
		return ProductType::EXTERNAL === $product_type ? WC_Helper_Product::create_external_product() : WC_Helper_Product::create_simple_product();
	}

	/**
	 * Submit a Quick Edit request.
	 *
	 * @param WC_Product          $product Product to edit.
	 * @param array<string,mixed> $request_data Request fields.
	 */
	private function quick_edit( WC_Product $product, array $request_data ): void {
		$_REQUEST = array_merge(
			array(
				'woocommerce_quick_edit'       => '1',
				'woocommerce_quick_edit_nonce' => wp_create_nonce( 'woocommerce_quick_edit_nonce' ),
				'_stock_status'                => 'instock',
			),
			$request_data
		);

		$this->sut->bulk_and_quick_edit_save_post( $product->get_id(), get_post( $product->get_id() ) );
	}

	/**
	 * Submit a Bulk Edit request for selected products.
	 *
	 * @param WC_Product[]        $products Products to edit.
	 * @param array<string,mixed> $request_data Request fields.
	 */
	private function bulk_edit( array $products, array $request_data ): void {
		$_REQUEST = array_merge(
			array(
				'woocommerce_bulk_edit'        => '1',
				'woocommerce_quick_edit_nonce' => wp_create_nonce( 'woocommerce_quick_edit_nonce' ),
				'change_regular_price'         => '',
				'_regular_price'               => '',
				'change_sale_price'            => '',
				'_sale_price'                  => '',
				'change_weight'                => '',
				'_weight'                      => '',
				'change_dimensions'            => '',
				'_length'                      => '',
				'_width'                       => '',
				'_height'                      => '',
				'_tax_status'                  => '',
				'_tax_class'                   => '',
				'_shipping_class'              => '',
				'_visibility'                  => '',
				'_featured'                    => '',
				'_sold_individually'           => '',
				'_manage_stock'                => '',
				'_backorders'                  => '',
				'change_stock'                 => '',
				'_stock'                       => '',
				'_stock_status'                => '',
				'change_cogs_value'            => '',
				'_cogs_value'                  => '',
			),
			$request_data
		);

		foreach ( $products as $product ) {
			/** @var WP_Post $post */
			$post = get_post( $product->get_id() );
			$this->sut->bulk_and_quick_edit_save_post( $product->get_id(), $post );
		}
	}

	/**
	 * Assert freshly reloaded product prices and stock.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $regular_price Expected regular price.
	 * @param string $sale_price Expected sale price.
	 * @param int    $stock_quantity Expected stock quantity.
	 */
	private function assert_product_prices_and_stock( int $product_id, string $regular_price, string $sale_price, int $stock_quantity ): void {
		/** @var WC_Product $product */
		$product = wc_get_product( $product_id );

		$this->assertSame( $regular_price, $product->get_regular_price( 'edit' ), 'Bulk Edit should persist the expected regular price.' );
		$this->assertSame( $sale_price, $product->get_sale_price( 'edit' ), 'Bulk Edit should persist the expected sale price.' );
		$this->assertSame( $stock_quantity, $product->get_stock_quantity( 'edit' ), 'Bulk Edit should persist the expected stock quantity.' );
	}

	/**
	 * Assert a stored sale date.
	 *
	 * @param string|null      $expected Expected local date, or null.
	 * @param WC_DateTime|null $actual Stored date.
	 * @param string           $boundary Boundary name for assertion messages.
	 */
	private function assert_date( ?string $expected, ?WC_DateTime $actual, string $boundary ): void {
		if ( null === $expected ) {
			$this->assertNull( $actual, "Quick Edit should leave the sale {$boundary} date empty." );
			return;
		}

		$this->assertInstanceOf( WC_DateTime::class, $actual, "Quick Edit should set the sale {$boundary} date." );
		$this->assertSame( $expected, $actual->date( 'Y-m-d H:i:s' ), "Quick Edit should set the expected sale {$boundary} boundary." );
	}
}
