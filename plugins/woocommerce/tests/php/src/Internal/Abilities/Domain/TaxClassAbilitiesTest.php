<?php
/**
 * TaxClassAbilitiesTest class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\AbilitiesLoader;

/**
 * Tests for the tax-classes-query and tax-class-create abilities.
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
	 * @testWith ["Reduced rate", "woocommerce_ability_tax_class_exists"]
	 *           ["reduced RATE", "woocommerce_ability_tax_class_exists"]
	 *           ["!!!", "woocommerce_ability_tax_class_invalid_name"]
	 *           ["<b></b>", "woocommerce_ability_tax_class_invalid_name"]
	 *           ["Standard", "woocommerce_ability_tax_class_reserved_name"]
	 *           [" parent ", "woocommerce_ability_tax_class_reserved_name"]
	 *           ["Inherit", "woocommerce_ability_tax_class_reserved_name"]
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
		$this->assertSame( 'woocommerce_ability_tax_class_create_failed', $result->get_error_code() );
		$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
	}

	/**
	 * @testdox Should let a shop manager list and create classes, and refuse a customer.
	 */
	public function test_permissions(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertNotWPError( $this->run_ability( 'woocommerce/tax-classes-query' ) );
		$this->assertNotWPError( $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => 'Books' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$results = array(
			$this->run_ability( 'woocommerce/tax-classes-query' ),
			$this->run_ability( 'woocommerce/tax-class-create', array( 'name' => 'Food' ) ),
		);
		foreach ( $results as $result ) {
			$this->assertWPError( $result );
			$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		}
		$this->assertNotContains( 'food', \WC_Tax::get_tax_class_slugs() );
	}
}
