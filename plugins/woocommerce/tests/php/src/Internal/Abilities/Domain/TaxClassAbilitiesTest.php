<?php
/**
 * TaxClassAbilitiesTest class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Abilities\ValidationContext;
use Automattic\WooCommerce\Internal\Abilities\AbilitiesLoader;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;

/**
 * Tests for the tax-classes-query and tax-class-create abilities.
 */
class TaxClassAbilitiesTest extends \WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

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
		$this->isolate_extensible_abilities();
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
		$this->assertSame( 'woocommerce_ability_tax_class_create_failed', $result->get_error_code() );
	}

	/**
	 * @testdox Should write an extension field on a created class and list it on stored classes only, primed once.
	 */
	public function test_extension_fields(): void {
		$primed = array();
		$this->enable_extensible_abilities(
			static function () use ( &$primed ): void {
				ExtensibleAbilities::register_field(
					array(
						'resource'            => 'tax_class',
						'namespace'           => 'test-ext',
						'field'               => 'tax_code',
						'input_schema'        => array( 'type' => 'string' ),
						'output_schema'       => array( 'type' => 'string' ),
						'after_save_callback' => static function ( \stdClass $tax_class, $value ) {
							update_option( 'test_tax_code_' . $tax_class->tax_rate_class_id, $value );
							return null;
						},
						'get_callback'        => static fn( \stdClass $tax_class ) => get_option( 'test_tax_code_' . $tax_class->tax_rate_class_id, 'none' ),
					)
				);
				ExtensibleAbilities::register_prime(
					array(
						'resource'  => 'tax_class',
						'namespace' => 'test-ext',
						'callback'  => static function ( array $tax_classes ) use ( &$primed ): array {
							$primed[] = wp_list_pluck( $tax_classes, 'slug' );
							return array();
						},
					)
				);
			}
		);

		$created = $this->run_ability(
			'woocommerce/tax-class-create',
			array(
				'name'       => 'Books',
				'extensions' => array( 'test-ext' => array( 'tax_code' => 'B100' ) ),
			)
		);
		$listed  = $this->run_ability( 'woocommerce/tax-classes-query' );

		$this->assertNotWPError( $created );
		$this->assertSame( 'B100', $created['class']['extensions']['test-ext']['tax_code'] );
		$this->assertNotWPError( $listed );
		$this->assertSame( array( 'standard', 'books', 'reduced-rate' ), wp_list_pluck( $listed['classes'], 'slug' ) );
		$this->assertArrayNotHasKey( 'extensions', $listed['classes'][0], 'The standard class is not stored.' );
		$this->assertSame( 'B100', $listed['classes'][1]['extensions']['test-ext']['tax_code'] );
		$this->assertSame( 'none', $listed['classes'][2]['extensions']['test-ext']['tax_code'] );
		$this->assertSame( array( array( 'books', 'reduced-rate' ) ), $primed );
	}

	/**
	 * @testdox Should let a tax class validator refuse a create, and create nothing.
	 */
	public function test_a_validator_can_refuse_a_create(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'tax_class',
						'namespace' => 'test-ext',
						'callback'  => static fn( ValidationContext $context ) => 'books' === $context->object()->slug
							? new \WP_Error( 'test_taken', 'The extension uses this slug.' )
							: null,
					)
				);
			}
		);

		$result = $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => 'Books' ) );

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_taken', $result->get_error_code() );
		$this->assertSame( array( 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
	}

	/**
	 * @testdox Should remove the class when an after-save callback refuses the create.
	 */
	public function test_a_refused_after_save_rolls_the_create_back(): void {
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'tax_class',
						'namespace' => 'test-ext',
						'callback'  => static fn() => new \WP_Error( 'test_refused', 'Refused.' ),
					)
				);
			}
		);

		$result = $this->run_ability( 'woocommerce/tax-class-create', array( 'name' => 'Books' ) );

		$this->assertWPError( $result );
		$this->assertStringEndsWith( 'test_refused', $result->get_error_code() );
		$this->assertSame( array( 'reduced-rate' ), \WC_Tax::get_tax_class_slugs() );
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
