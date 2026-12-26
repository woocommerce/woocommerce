<?php
/**
 * TaxClassAbilitiesTest class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\AbilitiesLoader;

/**
 * Tests for the tax-classes-query, tax-class-create and tax-class-delete abilities.
 */
class TaxClassAbilitiesTest extends \WC_Unit_Test_Case {

	/**
	 * Administrator used as the current user.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Init action count restored in tearDown.
	 *
	 * @var int|null
	 */
	private $original_init_count;

	/**
	 * Create the administrator once for the class.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Start each test from an empty abilities registry and only the Reduced rate class.
	 */
	public function setUp(): void {
		global $wp_actions, $wpdb;

		if ( ! function_exists( 'wp_register_ability' ) ) {
			require_once WC_ABSPATH . 'vendor/wordpress/abilities-api/includes/bootstrap.php';
		}

		// The Abilities API registry refuses to initialize before `init` has fired.
		$this->original_init_count = $wp_actions['init'] ?? null;
		$wp_actions['init']        = max( 1, (int) ( $wp_actions['init'] ?? 0 ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		parent::setUp();
		$wpdb->query( "DELETE FROM {$wpdb->wc_tax_rate_classes}" );
		wp_cache_delete( 'tax-rate-classes', 'taxes' );
		\WC_Tax::create_tax_class( 'Reduced rate' );

		wc_get_container()->get( AbilitiesLoader::class )->init();
		self::reset_registries();
		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * Leave the registries and the init count as the next test expects them.
	 */
	public function tearDown(): void {
		global $wp_actions;

		try {
			self::reset_registries();
		} finally {
			parent::tearDown();
		}

		if ( null !== $this->original_init_count ) {
			$wp_actions['init'] = $this->original_init_count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		} else {
			unset( $wp_actions['init'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * Run an ability as the current user, with its permission check.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Ability input.
	 * @return mixed|\WP_Error
	 */
	private function run_ability( string $name, array $input = array() ) {
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, "Ability {$name} should be registered." );

		return $ability->execute( $input );
	}

	/**
	 * Drop every registered ability, so the next read registers them again.
	 */
	private static function reset_registries(): void {
		global $wp_actions;

		foreach ( array( 'WP_Abilities_Registry', 'WP_Ability_Categories_Registry' ) as $registry ) {
			if ( class_exists( $registry ) ) {
				$instance = new \ReflectionProperty( $registry, 'instance' );
				$instance->setAccessible( true );
				$instance->setValue( null, null );
			}
		}
		unset( $wp_actions['wp_abilities_api_init'], $wp_actions['wp_abilities_api_categories_init'] );
	}

	/**
	 * @testdox Should list the standard class first, then the classes of the store.
	 */
	public function test_query_lists_standard_and_store_classes(): void {
		$result = $this->run_ability( 'woocommerce/tax-classes-query' );

		$this->assertSame(
			array(
				'classes' => array(
					array(
						'slug' => 'standard',
						'name' => 'Standard rate',
					),
					array(
						'slug' => 'reduced-rate',
						'name' => 'Reduced rate',
					),
				),
				'total'   => 2,
			),
			$result
		);
	}

	/**
	 * @testdox Should return only the included slugs, and every class for an empty include.
	 *
	 * @testWith [["reduced-rate", "missing"], ["reduced-rate"]]
	 *           [["standard"], ["standard"]]
	 *           [["missing"], []]
	 *           [[], ["standard", "reduced-rate"]]
	 *
	 * @param string[] $slugs    Slugs to include.
	 * @param string[] $expected Returned slugs.
	 */
	public function test_query_include( array $slugs, array $expected ): void {
		$result = $this->run_ability( 'woocommerce/tax-classes-query', array( 'include' => $slugs ) );

		$this->assertSame( $expected, wp_list_pluck( $result['classes'], 'slug' ) );
		$this->assertSame( count( $expected ), $result['total'] );
	}

	/**
	 * @testdox Should find a non-Latin class by its encoded slug, decoded slug or name, and a stored slug as it is.
	 */
	public function test_query_include_resolves_slugs(): void {
		\WC_Tax::create_tax_class( 'Книги' );
		\WC_Tax::create_tax_class( 'Custom', 'Mixed.Slug' );
		$encoded  = sanitize_title( 'Книги' );
		$expected = array(
			$encoded                 => $encoded,
			rawurldecode( $encoded ) => $encoded,
			'Книги'                  => $encoded,
			'Mixed.Slug'             => 'Mixed.Slug',
		);

		foreach ( $expected as $include => $slug ) {
			$result = $this->run_ability( 'woocommerce/tax-classes-query', array( 'include' => array( $include ) ) );

			$this->assertSame( array( $slug ), wp_list_pluck( $result['classes'], 'slug' ), "Include {$include}" );
		}
	}

	/**
	 * @testdox Should create a class that tax-rate-create accepts.
	 */
	public function test_create_class_then_rate(): void {
		$result = $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => ' Books & media ' ) );

		$this->assertSame(
			array(
				'class' => array(
					'slug' => 'books-media',
					'name' => 'Books & media',
				),
			),
			$result
		);

		$rate = $this->run_ability(
			'woocommerce/tax-rate-create',
			array(
				'rate'    => '7',
				'country' => 'DE',
				'class'   => $result['class']['slug'],
			)
		);
		$this->assertNotWPError( $rate );
		$this->assertSame( 'books-media', $rate['rate']['class'] );
	}

	/**
	 * @testdox Should refuse a name the store cannot take and leave the classes unchanged.
	 *
	 * @testWith ["Reduced rate", "woocommerce_tax_class_exists"]
	 *           ["reduced RATE", "woocommerce_tax_class_exists"]
	 *           ["!!!", "woocommerce_tax_class_name_invalid"]
	 *           ["<b></b>", "woocommerce_tax_class_name_invalid"]
	 *           ["Standard", "woocommerce_tax_class_name_reserved"]
	 *           ["STANDARD rate", "woocommerce_tax_class_name_reserved"]
	 *           [" parent ", "woocommerce_tax_class_name_reserved"]
	 *           ["Inherit", "woocommerce_tax_class_name_reserved"]
	 *
	 * @param string $name Class name.
	 * @param string $code Expected error code.
	 */
	public function test_create_refuses_name( string $name, string $code ): void {
		$result = $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => $name ) );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
		$this->assertSame( array( 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
	}

	/**
	 * @testdox Should refuse the name that the list gives the standard class in the language of the store.
	 */
	public function test_create_refuses_translated_standard_name(): void {
		add_filter( 'gettext_woocommerce', static fn ( $translation, $text ) => 'Standard rate' === $text ? 'Standardsatz' : $translation, 10, 2 );

		$result = $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => 'standardsatz' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_tax_class_name_reserved', $result->get_error_code() );
		$this->assertSame( array( 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
	}

	/**
	 * @testdox Should refuse a blank or too long name by the input schema.
	 */
	public function test_create_refuses_invalid_input(): void {
		foreach ( array( '', '   ', str_repeat( 'a', 201 ) ) as $name ) {
			$result = $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => $name ) );

			$this->assertWPError( $result );
			$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		}
	}

	/**
	 * @testdox Should return a 500 when the class is not stored.
	 */
	public function test_create_reports_failed_insert(): void {
		global $wpdb;

		add_filter(
			'query',
			static fn ( $query ) => 0 === strpos( $query, "INSERT INTO `{$wpdb->wc_tax_rate_classes}`" ) ? '' : $query
		);

		$result = $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => 'Books' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_tax_class_create_failed', $result->get_error_code() );
		$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
	}

	/**
	 * @testdox Should return the created class, not one whose slug is the same number.
	 *
	 * @testWith ["07", "7"]
	 *           ["10", "1e1"]
	 *
	 * @param string $existing Name of the class the store has.
	 * @param string $name     Name of the class to create.
	 */
	public function test_create_tells_numeric_slugs_apart( string $existing, string $name ): void {
		\WC_Tax::create_tax_class( $existing );

		$result = $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => $name ) );

		$this->assertSame(
			array(
				'class' => array(
					'slug' => $name,
					'name' => $name,
				),
			),
			$result
		);
	}

	/**
	 * @testdox Should return a 500 for a class that is not stored when another slug is the same number.
	 */
	public function test_create_reports_failed_insert_with_numeric_slug(): void {
		global $wpdb;

		\WC_Tax::create_tax_class( '07' );
		add_filter(
			'query',
			static fn ( $query ) => 0 === strpos( $query, "INSERT INTO `{$wpdb->wc_tax_rate_classes}`" ) ? '' : $query
		);

		$result = $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => '7' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_tax_class_create_failed', $result->get_error_code() );
	}

	/**
	 * Add a tax rate for Germany.
	 *
	 * @param string $slug Tax class slug; empty for the standard rates.
	 * @param string $rate Percentage.
	 */
	private function add_rate( string $slug, string $rate ): void {
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'DE',
				'tax_rate'         => $rate,
				'tax_rate_name'    => 'VAT',
				'tax_rate_class'   => $slug,
			)
		);
	}

	/**
	 * Get the percentages of the stored rates of a class.
	 *
	 * @param string $slug Tax class slug; empty for the standard rates.
	 * @return float[]
	 */
	private function get_stored_rates( string $slug ): array {
		global $wpdb;

		return array_map( 'floatval', $wpdb->get_col( $wpdb->prepare( "SELECT tax_rate FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_class = %s", $slug ) ) );
	}

	/**
	 * @testdox Should delete a class in use only when confirmed, with its rates only, and count the rates and the products.
	 */
	public function test_delete_class(): void {
		\WC_Tax::create_tax_class( 'Books' );
		$this->add_rate( '', '19' );
		$this->add_rate( 'reduced-rate', '5' );
		$this->add_rate( 'books', '7' );
		$this->add_rate( 'books', '8' );
		$product = \WC_Helper_Product::create_simple_product( true, array( 'tax_class' => 'books' ) );
		\WC_Helper_Product::create_simple_product( true, array( 'tax_class' => 'reduced-rate' ) );
		$trashed = \WC_Helper_Product::create_simple_product( true, array( 'tax_class' => 'books' ) );
		$trashed->delete();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_tax_class( 'books' );
		$variation->save();

		$refused = $this->run_ability( 'woocommerce/tax-class-delete', array( 'slug' => 'books' ) );

		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_tax_class_in_use', $refused->get_error_code() );
		$this->assertSame(
			array(
				'status'        => 409,
				'product_count' => 2,
				'rate_count'    => 2,
			),
			$refused->get_error_data()
		);
		$this->assertSame( array( 'books', 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
		$this->assertSame( array( 7.0, 8.0 ), $this->get_stored_rates( 'books' ) );

		$result = $this->run_ability(
			'woocommerce/tax-class-delete',
			array(
				'slug'           => 'books',
				'confirm_in_use' => true,
			)
		);

		$this->assertSame(
			array(
				'class'         => array(
					'slug' => 'books',
					'name' => 'Books',
				),
				'deleted_rates' => 2,
				'product_count' => 2,
			),
			$result
		);
		$this->assertSame( array( 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
		$this->assertSame( array(), $this->get_stored_rates( 'books' ) );
		$this->assertSame( array( 5.0 ), $this->get_stored_rates( 'reduced-rate' ) );
		$this->assertSame( array( 19.0 ), $this->get_stored_rates( '' ) );
		$this->assertSame( '', wc_get_product( $product->get_id() )->get_tax_class(), 'The product falls back to the standard rates.' );
	}

	/**
	 * @testdox Should delete only the rates of the class sent when another slug is the same number.
	 */
	public function test_delete_tells_numeric_slugs_apart(): void {
		\WC_Tax::create_tax_class( '07' );
		\WC_Tax::create_tax_class( '7' );
		$this->add_rate( '07', '1' );
		$this->add_rate( '7', '2' );

		$result = $this->run_ability( 'woocommerce/tax-class-delete', array( 'slug' => '7' ) );

		$this->assertNotWPError( $result );
		$this->assertSame( '7', $result['class']['slug'] );
		$this->assertSame( array( '07', 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
		$this->assertSame( array( 1.0 ), $this->get_stored_rates( '07' ) );
		$this->assertSame( array(), $this->get_stored_rates( '7' ) );
	}

	/**
	 * @testdox Should refuse the standard class, an unknown class and the shipping tax class, and delete nothing.
	 *
	 * @testWith ["standard", "woocommerce_tax_class_standard", 409]
	 *           ["missing", "woocommerce_tax_class_not_found", 404]
	 *           ["reduced-rate", "woocommerce_tax_class_used_for_shipping", 409]
	 *
	 * @param string $slug   Class slug.
	 * @param string $code   Expected error code.
	 * @param int    $status Expected status.
	 */
	public function test_delete_refuses_class( string $slug, string $code, int $status ): void {
		update_option( 'woocommerce_shipping_tax_class', 'reduced-rate' );
		$this->add_rate( '', '19' );
		$this->add_rate( 'reduced-rate', '5' );

		$result = $this->run_ability( 'woocommerce/tax-class-delete', array( 'slug' => $slug ) );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data() );
		$this->assertSame( array( 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
		$this->assertSame( array( 19.0 ), $this->get_stored_rates( '' ) );
		$this->assertSame( array( 5.0 ), $this->get_stored_rates( 'reduced-rate' ) );
	}

	/**
	 * @testdox Should return a 500 and keep the class when its row or its rates are not deleted.
	 *
	 * @testWith ["DELETE FROM `{classes}`"]
	 *           ["DELETE FROM {rates}"]
	 *
	 * @param string $blocked Start of the query that fails.
	 */
	public function test_delete_reports_failure( string $blocked ): void {
		global $wpdb;

		$this->add_rate( 'reduced-rate', '5' );
		$blocked = strtr(
			$blocked,
			array(
				'{classes}' => $wpdb->wc_tax_rate_classes,
				'{rates}'   => $wpdb->prefix . 'woocommerce_tax_rates',
			)
		);
		add_filter( 'query', static fn ( $query ) => 0 === strpos( $query, $blocked ) ? '' : $query );

		$result = $this->run_ability( 'woocommerce/tax-class-delete', array( 'slug' => 'reduced-rate' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_tax_class_delete_failed', $result->get_error_code() );
		$this->assertSame( array( 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
		$this->assertSame( array( 5.0 ), $this->get_stored_rates( 'reduced-rate' ) );
	}

	/**
	 * @testdox Should return a 500 and keep the class when a count fails, even with confirm_in_use.
	 *
	 * @testWith ["SELECT COUNT( DISTINCT posts.ID )", 1, "woocommerce_tax_class_usage_failed"]
	 *           ["SELECT COUNT(*) FROM {rates}", 1, "woocommerce_tax_class_usage_failed"]
	 *           ["SELECT COUNT(*) FROM {rates}", 2, "woocommerce_tax_class_delete_failed"]
	 *
	 * @param string $failing Start of the query that fails.
	 * @param int    $nth     Which run of the query fails. The second count of the rates follows the delete.
	 * @param string $code    Expected error code.
	 */
	public function test_delete_reports_failed_count( string $failing, int $nth, string $code ): void {
		global $wpdb;

		\WC_Helper_Product::create_simple_product( true, array( 'tax_class' => 'reduced-rate' ) );
		$this->add_rate( 'reduced-rate', '5' );
		$failing = str_replace( '{rates}', $wpdb->prefix . 'woocommerce_tax_rates', $failing );
		$runs    = 0;
		$fail    = static function ( $query ) use ( $failing, $nth, &$runs ) {
			return 0 === strpos( $query, $failing ) && ++$runs === $nth ? 'SELECT missing_column' : $query;
		};
		add_filter( 'query', $fail );
		$suppress = $wpdb->suppress_errors();

		$result = $this->run_ability(
			'woocommerce/tax-class-delete',
			array(
				'slug'           => 'reduced-rate',
				'confirm_in_use' => true,
			)
		);

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $fail );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
		$this->assertSame( array( 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
		$this->assertSame( array( 5.0 ), $this->get_stored_rates( 'reduced-rate' ) );
	}

	/**
	 * @testdox Should refresh the saved shipping rates when it is unknown whether the delete was stored.
	 */
	public function test_delete_refreshes_shipping_rates_after_lost_write(): void {
		global $wpdb;

		set_transient( 'shipping-transient-version', 'before' );
		$delete_rates = "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates ";
		$lose_write   = static function ( $query ) use ( $wpdb, $delete_rates ) {
			if ( 0 === strpos( $query, $delete_rates ) ) {
				$wpdb->last_error = 'Lock wait timeout exceeded; try restarting transaction';
			}
			return $query;
		};
		add_filter( 'query', $lose_write );

		$result = $this->run_ability( 'woocommerce/tax-class-delete', array( 'slug' => 'reduced-rate' ) );

		remove_filter( 'query', $lose_write );
		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_transaction_rolled_back', $result->get_error_code() );
		$this->assertNotSame( 'before', \WC_Cache_Helper::get_transient_version( 'shipping' ) );
	}

	/**
	 * @testdox Should not list a deleted class that another request cached before the delete was committed.
	 */
	public function test_delete_clears_cache_after_commit(): void {
		$classes = \WC_Tax::get_tax_rate_classes();
		$cached  = false;
		$recache = static function ( $query ) use ( $classes, &$cached ) {
			if ( 0 === strpos( $query, 'RELEASE SAVEPOINT' ) ) {
				$cached = wp_cache_set( 'tax-rate-classes', $classes, 'taxes' );
			}
			return $query;
		};
		add_filter( 'query', $recache );

		$result = $this->run_ability( 'woocommerce/tax-class-delete', array( 'slug' => 'reduced-rate' ) );

		remove_filter( 'query', $recache );
		$this->assertNotWPError( $result );
		$this->assertTrue( $cached );
		$this->assertSame( array(), \WC_Tax::get_tax_class_slugs() );
	}

	/**
	 * @testdox Should let a shop manager list, create and delete classes, and refuse a customer.
	 */
	public function test_permissions(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertNotWPError( $this->run_ability( 'woocommerce/tax-classes-query' ) );
		$this->assertNotWPError( $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => 'Books' ) ) );
		$this->assertNotWPError( $this->run_ability( 'woocommerce/tax-class-delete', array( 'slug' => 'books' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$results = array(
			$this->run_ability( 'woocommerce/tax-classes-query' ),
			$this->run_ability( 'woocommerce/tax-class-create', array( 'name' => 'Food' ) ),
			$this->run_ability( 'woocommerce/tax-class-delete', array( 'slug' => 'reduced-rate' ) ),
		);
		foreach ( $results as $result ) {
			$this->assertWPError( $result );
			$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		}
		$this->assertSame( array( 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
	}
}
