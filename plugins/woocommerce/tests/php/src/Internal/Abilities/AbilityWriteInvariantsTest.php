<?php
/**
 * Tests that the annotations of the Core abilities match the writes a call causes.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities;

/**
 * Watches database writes while abilities run.
 * A write counts only when it changed a row and is not one of the BENIGN_WRITES.
 */
class AbilityWriteInvariantsTest extends \WC_Unit_Test_Case {

	/**
	 * Writes that do not change store data, matched against the statement, with the reason.
	 */
	private const BENIGN_WRITES = array(
		'/^\s*(INSERT INTO `\w*options` \(`option_name`,[^)]*\) VALUES \(|(UPDATE|DELETE FROM) `\w*options` .*WHERE `option_name` = )\'(_site)?_transient_/is' => 'Transients are caches.',
		'/^\s*(INSERT|DELETE)\b.*(`option_name` = |VALUES \()\'[a-z_]+_children\'/is' => 'WordPress rebuilds its cached term hierarchy whenever a term is saved.',
		'/^\s*(INSERT INTO `\w*options` \(`option_name`,[^)]*\) VALUES \(|UPDATE `\w*options` .*WHERE `option_name` = )\'woocommerce_custom_orders_table_created\'/is' => 'The first read caches whether the order tables exist.',
		'/^\s*(INSERT( IGNORE)? INTO|UPDATE|DELETE FROM)\s+`?\w*actionscheduler_\w+`?\s/i' => 'Scheduled background jobs, which make their own writes when they run.',
	);

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private static $user_id;

	/**
	 * Write statements recorded while watching, each with the rows it changed once known.
	 *
	 * @var array<int, array{query: string, rows: int|null}>
	 */
	private $writes = array();

	/**
	 * Create the administrator.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$user_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Log in as the administrator.
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$user_id );
	}

	/**
	 * Record a write statement, and the rows the previous one changed: wpdb resets rows_affected only after this filter.
	 *
	 * @param string $query SQL statement about to run.
	 * @return string
	 */
	public function record_query( $query ) {
		global $wpdb;

		$last = count( $this->writes ) - 1;
		if ( $last >= 0 && null === $this->writes[ $last ]['rows'] ) {
			$this->writes[ $last ]['rows'] = (int) $wpdb->rows_affected;
		}
		if ( is_string( $query ) && preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query ) ) {
			$this->writes[] = array(
				'query' => $query,
				'rows'  => null,
			);
		}
		return $query;
	}

	/**
	 * Run the ability and return the statements that changed store data.
	 *
	 * @param \WP_Ability $ability Ability to run.
	 * @param mixed       $input   Ability input.
	 * @return array{result: mixed, writes: string[]}
	 */
	private function run_watching_writes( \WP_Ability $ability, $input ): array {
		add_filter( 'query', array( $this, 'record_query' ), PHP_INT_MAX );
		$result = $ability->execute( $input );
		remove_filter( 'query', array( $this, 'record_query' ), PHP_INT_MAX );
		$this->record_query( '' );
		$recorded     = $this->writes;
		$this->writes = array();

		$writes = array();
		foreach ( $recorded as $write ) {
			if ( $write['rows'] > 0 && ! self::is_benign_write( $write['query'] ) ) {
				$writes[] = preg_replace( '/\s+/', ' ', trim( $write['query'] ) );
			}
		}
		return array(
			'result' => $result,
			'writes' => $writes,
		);
	}

	/**
	 * Whether the statement matches one of the BENIGN_WRITES.
	 *
	 * @param string $query SQL statement.
	 * @return bool
	 */
	private static function is_benign_write( string $query ): bool {
		foreach ( array_keys( self::BENIGN_WRITES ) as $pattern ) {
			if ( preg_match( $pattern, $query ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Read-only WooCommerce abilities without required input, so they run with their default input.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provider_readonly_abilities(): array {
		$rows = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( 0 === strpos( $name, 'woocommerce/' ) && true === ( $ability->get_meta()['annotations']['readonly'] ?? null ) && empty( $ability->get_input_schema()['required'] ) ) {
				$rows[ $name ] = array( $name );
			}
		}
		return $rows;
	}

	/**
	 * Write WooCommerce abilities, keyed by name.
	 *
	 * @return array<string, \WP_Ability>
	 */
	private static function write_abilities(): array {
		$abilities = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( 0 === strpos( $name, 'woocommerce/' ) && true !== ( $ability->get_meta()['annotations']['readonly'] ?? null ) ) {
				$abilities[ $name ] = $ability;
			}
		}
		return $abilities;
	}

	/**
	 * Destructive write abilities that are not deletes, which the Abilities API run endpoint would expect over DELETE if idempotent.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provider_destructive_non_delete_abilities(): array {
		$rows = array();
		foreach ( self::write_abilities() as $name => $ability ) {
			if ( self::is_destructive( $ability ) && ! self::is_delete( $name ) ) {
				$rows[ $name ] = array( $name );
			}
		}
		return $rows;
	}

	/**
	 * Every delete and every idempotent non-destructive write, which need a repeat_*() arrangement, and the other non-destructive writes that have one; a delete that offers force also with it.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function provider_repeatable_abilities(): array {
		$rows = array();
		foreach ( self::write_abilities() as $name => $ability ) {
			if ( ! self::is_delete( $name ) && ( self::is_destructive( $ability ) || ( ! self::is_idempotent( $ability ) && ! method_exists( $this, self::arrangement( $name ) ) ) ) ) {
				continue;
			}
			$rows[ $name ] = array( $name, false );
			if ( isset( $ability->get_input_schema()['properties']['force'] ) ) {
				$rows[ "{$name} with force" ] = array( $name, true );
			}
		}
		return $rows;
	}

	/**
	 * Whether the ability deletes, judged by its name.
	 *
	 * @param string $ability_name Ability name.
	 * @return bool
	 */
	private static function is_delete( string $ability_name ): bool {
		return '-delete' === substr( $ability_name, -strlen( '-delete' ) );
	}

	/**
	 * Whether the ability is annotated destructive, which the MCP default assumes when the annotation is missing.
	 *
	 * @param \WP_Ability $ability Ability.
	 * @return bool
	 */
	private static function is_destructive( \WP_Ability $ability ): bool {
		return false !== ( $ability->get_meta()['annotations']['destructive'] ?? null );
	}

	/**
	 * Whether the ability is annotated idempotent; a missing annotation means it is not.
	 *
	 * @param \WP_Ability $ability Ability.
	 * @return bool
	 */
	private static function is_idempotent( \WP_Ability $ability ): bool {
		return true === ( $ability->get_meta()['annotations']['idempotent'] ?? null );
	}

	/**
	 * Name of the method that returns the input for a repeated call of the ability.
	 *
	 * @param string $ability_name Ability name.
	 * @return string
	 */
	private static function arrangement( string $ability_name ): string {
		return 'repeat_' . str_replace( '-', '_', substr( $ability_name, strlen( 'woocommerce/' ) ) );
	}

	/**
	 * @testdox Should write nothing when the read-only $ability_name runs with its default input.
	 * @dataProvider provider_readonly_abilities
	 *
	 * @param string $ability_name Ability to run.
	 */
	public function test_readonly_ability_writes_nothing( string $ability_name ): void {
		$ability = wp_get_ability( $ability_name );
		$schema  = $ability->get_input_schema();
		$input   = empty( $schema ) || array_key_exists( 'default', $schema ) ? null : array();

		$run = $this->run_watching_writes( $ability, $input );
		$this->assertNotWPError( $run['result'], "{$ability_name} failed, so it ran no further than its input checks." );
		$this->assertSame( array(), $run['writes'], "{$ability_name} is read-only but changed rows." );
	}

	/**
	 * @testdox Should not mark $ability_name idempotent, as it is destructive and not a delete.
	 * @dataProvider provider_destructive_non_delete_abilities
	 *
	 * @param string $ability_name Ability to check.
	 */
	public function test_destructive_non_delete_ability_is_not_idempotent( string $ability_name ): void {
		$this->assertFalse(
			wp_get_ability( $ability_name )->get_meta()['annotations']['idempotent'] ?? false,
			"{$ability_name} must not be idempotent: the Abilities API run endpoint demands DELETE for destructive idempotent abilities."
		);
	}

	/**
	 * @testdox Should mark $ability_name idempotent exactly when its repeated call changes nothing.
	 * @dataProvider provider_repeatable_abilities
	 *
	 * @param string $ability_name Ability to run twice.
	 * @param bool   $force        Whether to pass force: true.
	 */
	public function test_idempotent_annotation_matches_repeated_call( string $ability_name, bool $force ): void {
		$arrangement = self::arrangement( $ability_name );
		$this->assertTrue( method_exists( $this, $arrangement ), "Add {$arrangement}() for {$ability_name}." );

		$input = $this->{$arrangement}();
		if ( $force ) {
			$input['force'] = true;
		}
		$ability    = wp_get_ability( $ability_name );
		$idempotent = self::is_idempotent( $ability );

		$first = $this->run_watching_writes( $ability, $input );
		$this->assertNotWPError( $first['result'], "The first call of {$ability_name} failed." );
		$this->assertNotEmpty( $first['writes'], "The first call of {$ability_name} changed no rows, so the repeated call proves nothing." );

		$second = $this->run_watching_writes( $ability, $input );
		$writes = $second['writes'];

		$annotation = $idempotent ? 'idempotent' : 'not idempotent';
		$evidence   = 'The repeated call ' . ( $writes ? "changed rows:\n" . implode( "\n", $writes ) : 'changed nothing' ) . ( is_wp_error( $second['result'] ) ? ' and returned ' . $second['result']->get_error_code() : '' ) . '.';
		$this->assertSame( ! $idempotent, (bool) $writes, "{$ability_name} is {$annotation}. {$evidence}" );
	}

	/**
	 * Input for tax-rate-create.
	 *
	 * @return array
	 */
	private function repeat_tax_rate_create(): array {
		return array(
			'rate' => '5',
			'name' => 'New',
		);
	}

	/**
	 * Input for system-status-tool-run, with a tool whose first call flags the lookup tables as regenerating.
	 *
	 * @return array
	 */
	private function repeat_system_status_tool_run(): array {
		delete_option( 'woocommerce_product_lookup_table_is_generating' );

		return array( 'id' => 'regenerate_product_lookup_tables' );
	}

	/**
	 * Input for tax-rate-delete.
	 *
	 * @return array
	 */
	private function repeat_tax_rate_delete(): array {
		return array(
			'id' => \WC_Tax::_insert_tax_rate(
				array(
					'tax_rate'      => '5',
					'tax_rate_name' => 'Old',
				)
			),
		);
	}

	/**
	 * Input for shipping-zone-method-delete.
	 *
	 * @return array
	 */
	private function repeat_shipping_zone_method_delete(): array {
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'Zone' );
		$zone->save();

		return array( 'instance_id' => $zone->add_shipping_method( 'flat_rate' ) );
	}

	/**
	 * Input for product-delete.
	 *
	 * @return array
	 */
	private function repeat_product_delete(): array {
		return array( 'id' => \WC_Helper_Product::create_simple_product()->get_id() );
	}

	/**
	 * Input for order-delete.
	 *
	 * @return array
	 */
	private function repeat_order_delete(): array {
		return array( 'id' => wc_create_order()->get_id() );
	}

	/**
	 * Input for coupon-delete.
	 *
	 * @return array
	 */
	private function repeat_coupon_delete(): array {
		return array( 'id' => \WC_Helper_Coupon::create_coupon( 'repeat' )->get_id() );
	}

	/**
	 * Input for product-term-delete.
	 *
	 * @return array
	 */
	private function repeat_product_term_delete(): array {
		return array(
			'taxonomy' => 'product_cat',
			'id'       => self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) ),
		);
	}
}
