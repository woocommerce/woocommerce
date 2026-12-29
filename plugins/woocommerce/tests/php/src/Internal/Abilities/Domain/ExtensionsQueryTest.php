<?php
/**
 * ExtensionsQueryTest class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\Ability;
use Automattic\WooCommerce\Internal\Abilities\Domain\ExtensionsQuery;
use WC_Helper;
use WC_Helper_API_Backoff;

/**
 * Tests for the extensions-query ability, with WooCommerce.com stubbed.
 */
class ExtensionsQueryTest extends \WC_Unit_Test_Case {

	/**
	 * Shop manager used as the current user.
	 *
	 * @var int
	 */
	private static $shop_manager_id;

	/**
	 * The System Under Test.
	 *
	 * @var Ability
	 */
	private $sut;

	/**
	 * Search URLs requested from WooCommerce.com, in order.
	 *
	 * @var string[]
	 */
	private $requests = array();

	/**
	 * Response bodies by search term; a missing term gets the default body.
	 *
	 * @var array<string, array>
	 */
	private $bodies = array();

	/**
	 * Create the shop manager once for the class.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$shop_manager_id = $factory->user->create( array( 'role' => 'shop_manager' ) );
	}

	/**
	 * Build the ability without the registry and answer every WooCommerce.com request from $bodies.
	 */
	public function setUp(): void {
		parent::setUp();
		require_once WC_ABSPATH . 'includes/admin/helper/class-wc-helper.php';
		$this->sut = new Ability( ExtensionsQuery::get_name(), ExtensionsQuery::get_registration_args() );
		wp_set_current_user( self::$shop_manager_id );
		$this->set_installed_plugins( array() );
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
	}

	/**
	 * Drop the installed plugins the tests made up, which WC_Helper keeps in a static cache.
	 */
	public function tearDown(): void {
		try {
			WC_Helper_API_Backoff::clear( WC_Helper_API_Backoff::REQUEST_TYPE_MARKETPLACE_SEARCH );
			wp_cache_delete( 'plugins', 'plugins' );
			WC_Helper::flush_local_woo_products_cache();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Stand in for WooCommerce.com.
	 *
	 * @param false|array|\WP_Error $preempt Response so far.
	 * @param array                 $args    Request arguments.
	 * @param string                $url     Request URL.
	 * @return false|array|\WP_Error
	 */
	public function answer_request( $preempt, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://woocommerce.com/wp-json/wccom-extensions/1.0/search' ) ) {
			return $preempt;
		}

		$this->requests[] = $url;
		$query            = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$body = $this->bodies[ $query['term'] ?? '' ] ?? $this->bodies['*'] ?? null;

		if ( $body instanceof \WP_Error ) {
			return $body;
		}

		if ( 429 === $body ) {
			return array(
				'headers'  => array( 'retry-after' => '3' ),
				'body'     => '',
				'response' => array(
					'code'    => 429,
					'message' => 'Too Many Requests',
				),
				'cookies'  => array(),
			);
		}

		return array(
			'headers'  => array(),
			'body'     => null === $body ? '' : wp_json_encode( $body ),
			'response' => array(
				'code'    => null === $body ? 500 : 200,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * @testdox Should map Marketplace products to plain text, a numeric price and a product URL without tracking.
	 */
	public function test_maps_marketplace_products(): void {
		$this->bodies['bundles'] = $this->search_body(
			array(
				$this->product(
					array(
						'title'          => 'Bundles &amp; <b>more</b>',
						'excerpt'        => '<p>Sell &#8220;kits&#8221;.</p>',
						'vendor_name'    => 'Woo',
						'raw_price'      => 79,
						'price'          => '&#36;79',
						'billing_period' => 'year',
						'rating'         => 4.5,
						'reviews_count'  => 12,
					)
				),
			)
		);

		$result = $this->sut->execute( array( 'term' => 'bundles' ) );

		$this->assertNotWPError( $result );
		$expected = array(
			'id'             => 18716,
			'slug'           => 'woocommerce-product-bundles',
			'name'           => 'Bundles & more',
			'type'           => 'extension',
			'description'    => 'Sell “kits”.',
			'vendor'         => 'Woo',
			'price'          => 79.0,
			'currency'       => 'USD',
			'is_free'        => false,
			'url'            => 'https://woocommerce.com/products/product-bundles/?keep=1',
			'installed'      => false,
			'active'         => false,
			'billing_period' => 'year',
			'rating'         => 4.5,
			'reviews_count'  => 12,
		);
		$this->assertSame( $expected, array_intersect_key( $result['extensions'][0], $expected ) );
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 1, $result['total_pages'] );
	}

	/**
	 * @testdox Should mark free products and omit the billing period, rating and review count when the Marketplace has none.
	 */
	public function test_omits_unavailable_fields_of_free_products(): void {
		$this->bodies['*'] = $this->search_body(
			array(
				$this->product(
					array(
						'raw_price'      => 0,
						'billing_period' => '',
						'rating'         => null,
					)
				),
			)
		);

		$extension = $this->sut->execute( array() )['extensions'][0];

		$this->assertTrue( $extension['is_free'] );
		$this->assertSame( 0.0, $extension['price'] );
		$this->assertArrayNotHasKey( 'billing_period', $extension );
		$this->assertArrayNotHasKey( 'rating', $extension );
		$this->assertArrayNotHasKey( 'reviews_count', $extension );
	}

	/**
	 * @testdox Should read an empty billing period of a paid product as yearly, as WooCommerce > Extensions does.
	 */
	public function test_reads_an_empty_billing_period_as_yearly(): void {
		$this->bodies['*'] = $this->search_body(
			array(
				$this->product( array( 'billing_period_interval' => '' ) ),
				$this->product(
					array(
						'slug'                    => 'quarterly',
						'billing_period'          => 'month',
						'billing_period_interval' => 3,
					)
				),
			)
		);

		$extensions = $this->sut->execute( array() )['extensions'];

		$this->assertSame( 'year', $extensions[0]['billing_period'] );
		$this->assertArrayNotHasKey( 'billing_period_interval', $extensions[0] );
		$this->assertSame( 'month', $extensions[1]['billing_period'] );
		$this->assertSame( 3, $extensions[1]['billing_period_interval'] );
	}

	/**
	 * @testdox Should flag paid products that also have a free plan.
	 */
	public function test_flags_a_free_plan(): void {
		$this->bodies['*'] = $this->search_body(
			array(
				$this->product( array( 'freemium_type' => 'primary' ) ),
				$this->product( array( 'freemium_type' => 'unset' ) ),
			)
		);

		$extensions = $this->sut->execute( array() )['extensions'];

		$this->assertTrue( $extensions[0]['has_free_plan'] );
		$this->assertArrayNotHasKey( 'has_free_plan', $extensions[1] );
	}

	/**
	 * @testdox Should leave out a product whose price is $situation rather than call it free.
	 *
	 * @testWith ["missing", null]
	 *           ["not a number", "unknown"]
	 *
	 * @param string      $situation What is wrong with the price.
	 * @param string|null $price     Price the Marketplace sends.
	 */
	public function test_leaves_out_products_without_a_price( string $situation, ?string $price ): void {
		$this->bodies['*'] = $this->search_body(
			array(
				$this->free_product( array( 'raw_price' => $price ) ),
				$this->product(),
			)
		);

		$extensions = $this->sut->execute( array() )['extensions'];

		$this->assertSame( array( 'woocommerce-product-bundles' ), array_column( $extensions, 'slug' ) );
	}

	/**
	 * @testdox Should pass the term, category and page to the Marketplace search.
	 */
	public function test_passes_search_parameters(): void {
		$this->bodies['*'] = $this->search_body( array() );

		$this->sut->execute(
			array(
				'term'     => 'product bundles',
				'category' => 'themes',
				'page'     => 2,
			)
		);

		$query = array();
		wp_parse_str( (string) wp_parse_url( $this->requests[0], PHP_URL_QUERY ), $query );
		$this->assertSame( 'product bundles', $query['term'] );
		$this->assertSame( 'themes', $query['category'] );
		$this->assertSame( '2', $query['page'] );
	}

	/**
	 * @testdox Should pass a search term of "0" to the Marketplace.
	 */
	public function test_passes_a_zero_term(): void {
		$this->bodies['*'] = $this->search_body( array() );

		$this->sut->execute( array( 'term' => '0' ) );

		$query = array();
		wp_parse_str( (string) wp_parse_url( $this->requests[0], PHP_URL_QUERY ), $query );
		$this->assertSame( '0', $query['term'] ?? null );
	}

	/**
	 * @testdox Should return no results when the Marketplace finds no match but still sends promoted products.
	 */
	public function test_drops_promoted_products_without_a_match(): void {
		$body                   = $this->search_body( array( $this->product( array( 'slug' => 'reddit-for-woocommerce' ) ) ) );
		$body['total_products'] = 0;
		$body['total_pages']    = 0;
		$this->bodies['*']      = $body;

		$result = $this->sut->execute( array( 'term' => 'nothing like this' ) );

		$this->assertSame(
			array(
				'extensions'  => array(),
				'total'       => 0,
				'total_pages' => 0,
			),
			$result
		);
	}

	/**
	 * @testdox Should flag promoted products, which WooCommerce.com sends with a label, and keep them among the results.
	 */
	public function test_flags_promoted_products(): void {
		$body                   = $this->search_body(
			array(
				$this->product(),
				$this->free_product( array( 'label' => null ) ),
			)
		);
		$body['total_products'] = 1;
		$this->bodies['*']      = $body;

		$result = $this->sut->execute( array( 'term' => 'bundles' ) );

		$this->assertSame( array( 'woocommerce-product-bundles', 'google-listings-and-ads' ), array_column( $result['extensions'], 'slug' ) );
		$this->assertArrayNotHasKey( 'promoted', $result['extensions'][0] );
		$this->assertTrue( $result['extensions'][1]['promoted'] );
	}

	/**
	 * @testdox Should answer a repeated search from the cache without asking WooCommerce.com again.
	 */
	public function test_caches_searches(): void {
		$this->bodies['*'] = $this->search_body( array( $this->product() ) );

		$this->sut->execute( array( 'term' => 'bundles' ) );
		$result = $this->sut->execute( array( 'term' => 'bundles' ) );

		$this->assertCount( 1, $this->requests, 'The second search should come from the cache.' );
		$this->assertSame( 1, $result['total'] );
	}

	/**
	 * @testdox Should report the Marketplace as unavailable when WooCommerce.com $situation.
	 *
	 * @testWith ["fails", "error"]
	 *           ["answers with an error status", "status"]
	 *           ["answers without products", "no-products"]
	 *
	 * @param string $situation Description of the failure.
	 * @param string $failure   Failure to simulate.
	 */
	public function test_reports_marketplace_unavailable( string $situation, string $failure ): void {
		$bodies            = array(
			'error'       => new \WP_Error( 'http_request_failed', 'Timed out.' ),
			'status'      => null,
			'no-products' => array( 'total_products' => 3 ),
		);
		$this->bodies['*'] = $bodies[ $failure ];

		$result = $this->sut->execute( array( 'term' => 'bundles' ) );

		$this->assertWPError( $result, "A Marketplace that {$situation} should be reported." );
		$this->assertSame( 'woocommerce_marketplace_unavailable', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );

		$this->bodies['*'] = $this->search_body( array( $this->product() ) );

		$this->assertNotWPError( $this->sut->execute( array( 'term' => 'bundles' ) ), 'A failure should not be cached.' );
		$this->assertCount( 2, $this->requests );
	}

	/**
	 * @testdox Should tell the agent how long to wait when WooCommerce.com limits the requests.
	 */
	public function test_reports_rate_limiting(): void {
		$this->bodies['*'] = 429;

		$result = $this->sut->execute( array( 'term' => 'bundles' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_marketplace_rate_limited', $result->get_error_code() );
		$this->assertStringContainsString( '3 seconds', $result->get_error_message() );
		$this->assertSame( 429, $result->get_error_data()['status'] );

		$this->bodies['*'] = $this->search_body( array( $this->product() ) );

		$this->assertSame( 'woocommerce_marketplace_rate_limited', $this->sut->execute( array( 'term' => 'other' ) )->get_error_code() );
		$this->assertCount( 1, $this->requests, 'No request should go out until the wait has passed.' );
	}

	/**
	 * @testdox Should cache only the product fields the ability reads.
	 */
	public function test_caches_only_the_fields_it_reads(): void {
		$this->bodies['*'] = $this->search_body( array( $this->product( array( 'hash' => 'abc' ) ) ) );

		$cached = array();
		add_action(
			'set_transient',
			static function ( $transient, $value ) use ( &$cached ): void {
				if ( 0 === strpos( (string) $transient, 'wc_ability_extensions_' ) ) {
					$cached[] = $value;
				}
			},
			10,
			2
		);

		$this->sut->execute( array( 'term' => 'bundles' ) );

		$this->assertCount( 1, $cached );
		$this->assertArrayNotHasKey( 'hash', $cached[0]['products'][0] );
		$this->assertArrayNotHasKey( 'is_installable', $cached[0]['products'][0] );
		$this->assertSame( 'woocommerce-product-bundles', $cached[0]['products'][0]['slug'] );
	}

	/**
	 * @testdox Should refuse an empty include without asking WooCommerce.com.
	 */
	public function test_refuses_an_empty_include(): void {
		$result = $this->sut->execute( array( 'include' => array() ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * @testdox Should look up each included slug by exact match and list the slugs the Marketplace cannot find.
	 */
	public function test_include_looks_up_slugs(): void {
		$this->bodies['woocommerce-product-bundles'] = $this->search_body(
			array(
				$this->product( array( 'slug' => 'woocommerce-product-bundles-addon' ) ),
				$this->product(),
			)
		);
		$this->bodies['missing-extension']           = $this->search_body( array( $this->product( array( 'slug' => 'something-else' ) ) ) );

		$result = $this->sut->execute( array( 'include' => array( 'woocommerce-product-bundles', 'missing-extension', 'woocommerce-product-bundles' ) ) );

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'woocommerce-product-bundles' ), array_column( $result['extensions'], 'slug' ) );
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( array( 'missing-extension' ), $result['not_found'] );
		$this->assertCount( 2, $this->requests, 'A repeated slug should be looked up once.' );
	}

	/**
	 * @testdox Should look up included slugs within the given category, as themes are found only there.
	 */
	public function test_include_looks_up_slugs_within_a_category(): void {
		$this->bodies['tsubaki'] = $this->search_body(
			array(
				$this->product(
					array(
						'slug' => 'tsubaki',
						'type' => 'theme',
					)
				),
			)
		);

		$result = $this->sut->execute(
			array(
				'include'  => array( 'tsubaki' ),
				'category' => 'themes',
			)
		);

		$this->assertSame( array( 'tsubaki' ), array_column( $result['extensions'], 'slug' ) );
		$this->assertArrayNotHasKey( 'not_found', $result );
		$query = array();
		wp_parse_str( (string) wp_parse_url( $this->requests[0], PHP_URL_QUERY ), $query );
		$this->assertSame( 'themes', $query['category'] ?? null );
	}

	/**
	 * @testdox Should refuse include combined with a search $field.
	 *
	 * @testWith ["term", "bundles"]
	 *           ["page", 2]
	 *
	 * @param string     $field Search field sent with include.
	 * @param string|int $value Its value.
	 */
	public function test_refuses_include_with_search_fields( string $field, $value ): void {
		$result = $this->sut->execute(
			array(
				'include' => array( 'woocommerce-product-bundles' ),
				$field    => $value,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_include_with_search', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * @testdox Should report products installed on the store by WooCommerce.com product ID or by plugin folder, and whether they are active.
	 */
	public function test_reports_installed_and_active_products(): void {
		$this->set_installed_plugins(
			array(
				'product-bundles-renamed/bundles.php' => array(
					'Name' => 'Product Bundles',
					'Woo'  => '18716:abc123',
				),
				'google-listings-and-ads/google-listings-and-ads.php' => array(
					'Name' => 'Google for WooCommerce',
					'Woo'  => '',
				),
			)
		);
		update_option( 'active_plugins', array( 'google-listings-and-ads/google-listings-and-ads.php' ) );
		$this->bodies['*'] = $this->search_body(
			array(
				$this->product(),
				$this->product(
					array(
						'id'   => 18734002765012,
						'slug' => 'google-listings-and-ads',
					)
				),
				$this->product(
					array(
						'id'   => 99,
						'slug' => 'not-installed',
					)
				),
			)
		);

		$extensions = $this->sut->execute( array() )['extensions'];

		$this->assertSame(
			array(
				'woocommerce-product-bundles' => array( true, false ),
				'google-listings-and-ads'     => array( true, true ),
				'not-installed'               => array( false, false ),
			),
			array_combine(
				array_column( $extensions, 'slug' ),
				array_map( static fn( array $extension ): array => array( $extension['installed'], $extension['active'] ), $extensions )
			)
		);
	}

	/**
	 * @testdox Should report a product as active when any plugin file in its folder is active.
	 */
	public function test_reports_active_when_any_file_in_the_folder_is_active(): void {
		$this->set_installed_plugins(
			array(
				'google-listings-and-ads/a.php' => array(
					'Name' => 'Google for WooCommerce',
					'Woo'  => '',
				),
				'google-listings-and-ads/z.php' => array(
					'Name' => 'Google for WooCommerce add-on',
					'Woo'  => '',
				),
			)
		);
		update_option( 'active_plugins', array( 'google-listings-and-ads/a.php' ) );
		$this->bodies['*'] = $this->search_body( array( $this->free_product() ) );

		$extension = $this->sut->execute( array() )['extensions'][0];

		$this->assertTrue( $extension['installed'] );
		$this->assertTrue( $extension['active'] );
	}

	/**
	 * @testdox Should report a product as active when any plugin file with its product ID is active.
	 */
	public function test_reports_active_when_any_file_with_the_product_id_is_active(): void {
		$this->set_installed_plugins(
			array(
				'bundles-current/bundles.php'  => array(
					'Name' => 'Product Bundles',
					'Woo'  => '18716:abc123',
				),
				'bundles-old-copy/bundles.php' => array(
					'Name' => 'Product Bundles',
					'Woo'  => '18716:abc123',
				),
			)
		);
		update_option( 'active_plugins', array( 'bundles-current/bundles.php' ) );
		$this->bodies['*'] = $this->search_body( array( $this->product() ) );

		$extension = $this->sut->execute( array() )['extensions'][0];

		$this->assertTrue( $extension['installed'] );
		$this->assertTrue( $extension['active'] );
	}

	/**
	 * @testdox Should report installed themes by folder name, and whether they are the active theme.
	 */
	public function test_reports_installed_and_active_themes(): void {
		$this->bodies['*'] = $this->search_body(
			array(
				$this->product(
					array(
						'type' => 'theme',
						'slug' => get_stylesheet(),
					)
				),
				$this->product(
					array(
						'type' => 'theme',
						'slug' => 'not-installed-theme',
					)
				),
			)
		);

		$extensions = $this->sut->execute( array() )['extensions'];

		$this->assertTrue( $extensions[0]['installed'] );
		$this->assertTrue( $extensions[0]['active'] );
		$this->assertFalse( $extensions[1]['installed'] );
		$this->assertFalse( $extensions[1]['active'] );
	}

	/**
	 * @testdox Should report a theme as active when any installed copy with its product ID is the active theme.
	 */
	public function test_reports_theme_active_when_any_copy_with_the_product_id_is_active(): void {
		$copies = new \ReflectionProperty( WC_Helper::class, 'local_woo_themes_cache' );
		$copies->setAccessible( true );
		$copies->setValue(
			null,
			array(
				get_stylesheet() . '/style.css' => array(
					'_stylesheet' => get_stylesheet(),
					'_product_id' => 18716,
				),
				'tsubaki-backup/style.css'      => array(
					'_stylesheet' => 'tsubaki-backup',
					'_product_id' => 18716,
				),
			)
		);
		$this->bodies['*'] = $this->search_body(
			array(
				$this->product(
					array(
						'type' => 'theme',
						'slug' => 'tsubaki',
					)
				),
			)
		);

		$extension = $this->sut->execute( array() )['extensions'][0];

		$this->assertTrue( $extension['installed'] );
		$this->assertTrue( $extension['active'] );
	}

	/**
	 * @testdox Should report a theme as active when the active copy matches only by folder name and another copy has its product ID.
	 */
	public function test_reports_theme_active_when_only_the_folder_name_matches_the_active_copy(): void {
		$copies = new \ReflectionProperty( WC_Helper::class, 'local_woo_themes_cache' );
		$copies->setAccessible( true );
		$copies->setValue(
			null,
			array(
				'tsubaki-backup/style.css' => array(
					'_stylesheet' => 'tsubaki-backup',
					'_product_id' => 18716,
				),
			)
		);
		$this->bodies['*'] = $this->search_body(
			array(
				$this->product(
					array(
						'type' => 'theme',
						'slug' => get_stylesheet(),
					)
				),
			)
		);

		$extension = $this->sut->execute( array() )['extensions'][0];

		$this->assertTrue( $extension['installed'] );
		$this->assertTrue( $extension['active'] );
	}

	/**
	 * @testdox Should report a plugin as active when the active copy matches only by folder name and another copy has its product ID.
	 */
	public function test_reports_plugin_active_when_only_the_folder_name_matches_the_active_copy(): void {
		$this->set_installed_plugins(
			array(
				'woocommerce-product-bundles/woocommerce-product-bundles.php' => array(
					'Name' => 'Product Bundles',
					'Woo'  => '',
				),
				'bundles-old-copy/bundles.php' => array(
					'Name' => 'Product Bundles',
					'Woo'  => '18716:abc123',
				),
			)
		);
		update_option( 'active_plugins', array( 'woocommerce-product-bundles/woocommerce-product-bundles.php' ) );
		$this->bodies['*'] = $this->search_body( array( $this->product() ) );

		$extension = $this->sut->execute( array() )['extensions'][0];

		$this->assertTrue( $extension['installed'] );
		$this->assertTrue( $extension['active'] );
	}

	/**
	 * @testdox Should not link an installed paid product to the cart.
	 */
	public function test_offers_no_purchase_link_when_installed(): void {
		$this->set_installed_plugins(
			array(
				'woocommerce-product-bundles/woocommerce-product-bundles.php' => array(
					'Name' => 'Product Bundles',
					'Woo'  => '',
				),
			)
		);
		$this->bodies['*'] = $this->search_body( array( $this->product() ) );

		$extension = $this->sut->execute( array() )['extensions'][0];

		$this->assertTrue( $extension['installed'] );
		$this->assertArrayNotHasKey( 'purchase_url', $extension );
	}

	/**
	 * @testdox Should link paid products to a WooCommerce.com cart with the product in it, and not to the install dialog.
	 */
	public function test_links_paid_products_to_the_cart(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->bodies['*'] = $this->search_body( array( $this->product() ) );

		$extension = $this->sut->execute( array() )['extensions'][0];

		$this->assertSame( 'https://woocommerce.com/cart/?add-to-cart=18716', $extension['purchase_url'] );
		$this->assertArrayNotHasKey( 'install_url', $extension );
	}

	/**
	 * @testdox Should link a free extension that is not installed to the "Add to store" dialog of WooCommerce > Extensions.
	 */
	public function test_links_free_extensions_to_the_install_dialog(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->bodies['*'] = $this->search_body( array( $this->free_product( array( 'title' => 'Google for WooCommerce & Ads' ) ) ) );

		$extension = $this->sut->execute( array() )['extensions'][0];

		$this->assertArrayNotHasKey( 'purchase_url', $extension );
		$this->assertStringStartsWith( admin_url( 'admin.php?' ), $extension['install_url'] );
		$query = array();
		wp_parse_str( (string) wp_parse_url( $extension['install_url'], PHP_URL_QUERY ), $query );
		$this->assertSame(
			array(
				'page'           => 'wc-admin',
				'path'           => '/extensions',
				'tab'            => 'extensions',
				'term'           => 'Google for WooCommerce & Ads',
				'installProduct' => '18734002765012',
			),
			$query
		);
	}

	/**
	 * @testdox Should not offer the install dialog for a free product when $situation.
	 *
	 * @testWith ["the user cannot install plugins", "shop_manager", false, "extension"]
	 *           ["it is already installed", "administrator", true, "extension"]
	 *           ["it is a theme", "administrator", false, "theme"]
	 *
	 * @param string $situation Why there is no link.
	 * @param string $role      Role of the current user.
	 * @param bool   $installed Whether the product is installed.
	 * @param string $type      Marketplace product type.
	 */
	public function test_offers_no_install_link( string $situation, string $role, bool $installed, string $type ): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => $role ) ) );
		if ( $installed ) {
			$this->set_installed_plugins(
				array(
					'google-listings-and-ads/google-listings-and-ads.php' => array(
						'Name' => 'Google for WooCommerce',
						'Woo'  => '',
					),
				)
			);
		}
		$this->bodies['*'] = $this->search_body( array( $this->free_product( array( 'type' => $type ) ) ) );

		$extension = $this->sut->execute( array() )['extensions'][0];

		$this->assertArrayNotHasKey( 'install_url', $extension, "No install link when {$situation}." );
		$this->assertArrayNotHasKey( 'purchase_url', $extension, 'A free product has nothing to buy.' );
	}

	/**
	 * @testdox Should let only users who can manage WooCommerce search, as WooCommerce > Extensions does.
	 */
	public function test_permission_follows_manage_woocommerce(): void {
		$this->assertTrue( $this->sut->check_permissions( array() ), 'A shop manager should be allowed.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );

		$this->assertFalse( $this->sut->check_permissions( array() ), 'A customer should be refused.' );
	}

	/**
	 * Make get_plugins() and WC_Helper see these plugins as installed.
	 *
	 * @param array<string, array<string, string>> $plugins Plugin headers by plugin file.
	 */
	private function set_installed_plugins( array $plugins ): void {
		wp_cache_set( 'plugins', array( '' => $plugins ), 'plugins' );
		WC_Helper::flush_local_woo_products_cache();
	}

	/**
	 * Build a search response.
	 *
	 * @param array $products Products to return.
	 * @return array
	 */
	private function search_body( array $products ): array {
		return array(
			'products'       => $products,
			'total_products' => count( $products ),
			'total_pages'    => array() === $products ? 0 : 1,
		);
	}

	/**
	 * Build the free Google for WooCommerce extension as the search returns it.
	 *
	 * @param array $overrides Fields to change.
	 * @return array
	 */
	private function free_product( array $overrides = array() ): array {
		return $this->product(
			array_merge(
				array(
					'id'        => 18734002765012,
					'slug'      => 'google-listings-and-ads',
					'title'     => 'Google for WooCommerce',
					'raw_price' => 0,
					'price'     => '&#36;0',
				),
				$overrides
			)
		);
	}

	/**
	 * Build a Marketplace product as the search returns it.
	 *
	 * @param array $overrides Fields to change.
	 * @return array
	 */
	private function product( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'             => 18716,
				'slug'           => 'woocommerce-product-bundles',
				'title'          => 'Product Bundles',
				'type'           => 'extension',
				'excerpt'        => 'Offer bundles.',
				'vendor_name'    => 'Woo',
				'raw_price'      => 79,
				'price'          => '&#36;79',
				'currency'       => 'USD',
				'billing_period' => '',
				'rating'         => null,
				'link'           => 'https://woocommerce.com/products/product-bundles/?utm_source=extensionsscreen&keep=1&utm_medium=product',
				'is_installable' => false,
			),
			$overrides
		);
	}
}
