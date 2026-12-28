<?php
/**
 * SystemStatusToolsAbilitiesTest class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\Ability;
use Automattic\WooCommerce\Internal\Abilities\Domain\SystemStatusToolRun;
use Automattic\WooCommerce\Internal\Abilities\Domain\SystemStatusToolsQuery;

/**
 * Tests for the system-status-tools-query and system-status-tool-run abilities.
 */
class SystemStatusToolsAbilitiesTest extends \WC_Unit_Test_Case {

	/**
	 * Core tools that opt in, in screen order. Adding one is a decision, so the list is written out.
	 */
	private const RUNNABLE_TOOLS = array(
		'clear_transients',
		'clear_expired_transients',
		'regenerate_product_lookup_tables',
		'repair_coupons_lookup_table',
		'clear_template_cache',
		'clear_system_status_theme_info_cache',
	);

	/**
	 * Administrator used as the current user.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Lists the tools.
	 *
	 * @var Ability
	 */
	private $query;

	/**
	 * Runs a tool that opts in.
	 *
	 * @var Ability
	 */
	private $run;

	/**
	 * Create the administrator once for the class.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Build both abilities without the registry, acting as the administrator.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->query = new Ability( SystemStatusToolsQuery::get_name(), SystemStatusToolsQuery::get_registration_args() );
		$this->run   = new Ability( SystemStatusToolRun::get_name(), SystemStatusToolRun::get_registration_args() );
		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * @testdox Should list every tool in screen order and mark only the six that opt in runnable.
	 */
	public function test_tools_are_listed_with_runnable_flag(): void {
		$result = $this->query->execute();

		$this->assertNotWPError( $result );
		$expected_ids = array_map( 'strval', array_keys( ( new \WC_REST_System_Status_Tools_Controller() )->get_tools() ) );
		$this->assertSame( $expected_ids, array_column( $result['tools'], 'id' ) );
		$this->assertSame( count( $expected_ids ), $result['total'] );

		$runnable = array_column( $result['tools'], 'runnable', 'id' );
		$this->assertSame( self::RUNNABLE_TOOLS, array_keys( array_filter( $runnable ) ) );
		$this->assertSame( array( 'id', 'name', 'description', 'runnable' ), array_keys( $result['tools'][0] ) );
	}

	/**
	 * @testdox Should strip the markup from tool descriptions.
	 */
	public function test_tool_descriptions_are_plain_text(): void {
		$result = $this->query->execute( array( 'include' => array( 'delete_taxes' ) ) );

		$this->assertCount( 1, $result['tools'] );
		$this->assertSame( 1, $result['total'] );
		$this->assertStringNotContainsString( '<', $result['tools'][0]['description'] );
		$this->assertStringContainsString( 'tax rates', $result['tools'][0]['description'] );
	}

	/**
	 * @testdox Should list an extension tool without the opt-in as not runnable, without its callback.
	 */
	public function test_extension_tool_is_listed_as_not_runnable(): void {
		$this->add_extension_tool( static fn() => 'ran' );

		$result = $this->query->execute( array( 'include' => array( 'extension_tool' ) ) );

		$tool = $result['tools'][0];
		$this->assertSame( 'extension_tool', $tool['id'] );
		$this->assertSame( 'Extension tool', $tool['name'] );
		$this->assertSame( 'Added by an extension.', $tool['description'] );
		$this->assertFalse( $tool['runnable'] );
		$this->assertArrayNotHasKey( 'callback', $tool );
	}

	/**
	 * @testdox Should run every Core tool that opts in.
	 */
	public function test_every_runnable_tool_runs(): void {
		foreach ( self::RUNNABLE_TOOLS as $id ) {
			$result = $this->run->execute( array( 'id' => $id ) );

			$this->assertNotWPError( $result, "{$id} should run." );
			$this->assertSame( $id, $result['id'] );
			$this->assertNotSame( '', $result['message'], "{$id} should report what it did." );
		}
	}

	/**
	 * @testdox Should fire the tool executed action with the tool and its result.
	 */
	public function test_run_fires_tool_executed_action(): void {
		$executed = array();
		add_action(
			'woocommerce_system_status_tool_executed',
			static function ( $tool ) use ( &$executed ): void {
				$executed[] = $tool;
			}
		);

		$this->run->execute( array( 'id' => 'clear_transients' ) );

		$this->assertCount( 1, $executed );
		$this->assertSame( 'clear_transients', $executed[0]['id'] );
		$this->assertTrue( $executed[0]['success'] );
	}

	/**
	 * @testdox Should report a failure when the coupons lookup table to repair is missing.
	 */
	public function test_coupon_repair_without_lookup_table_fails(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'wc_order_coupon_lookup';
		// Pretends the table is missing without DDL, which would commit the test transaction.
		add_filter(
			'query',
			static fn( string $query ): string => str_replace( "SHOW TABLES LIKE '{$table}'", "SHOW TABLES LIKE '{$table}_missing'", $query )
		);
		$executed = array();
		add_action(
			'woocommerce_system_status_tool_executed',
			static function ( $tool ) use ( &$executed ): void {
				$executed[] = $tool;
			}
		);

		$result = $this->run->execute( array( 'id' => 'repair_coupons_lookup_table' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_system_status_tool_failed', $result->get_error_code() );
		$this->assertSame( 'Coupons lookup table does not exist.', $result->get_error_message() );
		$this->assertFalse( $executed[0]['success'] );
	}

	/**
	 * @testdox Should refuse a destructive tool and leave the store data in place.
	 */
	public function test_destructive_tool_is_refused(): void {
		$rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'PT',
				'tax_rate'         => '23.0000',
				'tax_rate_name'    => 'IVA',
			)
		);

		$result = $this->run->execute( array( 'id' => 'delete_taxes' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_system_status_tool_not_allowed', $result->get_error_code() );
		$this->assertNotEmpty( \WC_Tax::_get_tax_rate( $rate_id ), 'The tax rate should still exist.' );
	}

	/**
	 * @testdox Should list and run an extension tool that opts in, also when it is added after the ability registered.
	 */
	public function test_extension_tool_with_opt_in_runs(): void {
		$calls = 0;
		$this->add_extension_tool(
			static function () use ( &$calls ): string {
				++$calls;
				return 'Cleared the <b>extension</b> cache.';
			},
			array( 'abilities' => array( 'run' => true ) )
		);

		$listed = $this->query->execute( array( 'include' => array( 'extension_tool' ) ) );
		$this->assertSame( 0, $calls, 'Listing should not run the tool.' );
		$result = $this->run->execute( array( 'id' => 'extension_tool' ) );

		$this->assertTrue( $listed['tools'][0]['runnable'] );
		$this->assertSame(
			array(
				'id'      => 'extension_tool',
				'message' => 'Cleared the extension cache.',
			),
			$result
		);
		$this->assertSame( 1, $calls );
	}

	/**
	 * @testdox Should refuse an extension tool without calling its callback when the opt-in is not exactly true.
	 * @dataProvider provider_missing_opt_ins
	 *
	 * @param array $definition Keys to add to the tool.
	 */
	public function test_extension_tool_without_opt_in_is_refused( array $definition ): void {
		$called = false;
		$this->add_extension_tool(
			static function () use ( &$called ): string {
				$called = true;
				return 'ran';
			},
			$definition
		);

		$listed = $this->query->execute( array( 'include' => array( 'extension_tool' ) ) );
		$result = $this->run->execute( array( 'id' => 'extension_tool' ) );

		$this->assertFalse( $listed['tools'][0]['runnable'] );
		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_system_status_tool_not_allowed', $result->get_error_code() );
		$this->assertFalse( $called, 'The extension callback should not run.' );
	}

	/**
	 * Definitions that do not opt in.
	 *
	 * @return array<string, array{0: array}>
	 */
	public function provider_missing_opt_ins(): array {
		return array(
			'no key'       => array( array() ),
			'empty'        => array( array( 'abilities' => array() ) ),
			'false'        => array( array( 'abilities' => array( 'run' => false ) ) ),
			'string'       => array( array( 'abilities' => array( 'run' => 'yes' ) ) ),
			'integer'      => array( array( 'abilities' => array( 'run' => 1 ) ) ),
			'not an array' => array( array( 'abilities' => true ) ),
			'object'       => array( array( 'abilities' => (object) array( 'run' => true ) ) ),
		);
	}

	/**
	 * @testdox Should answer an unknown tool ID with not found.
	 */
	public function test_unknown_tool_is_not_found(): void {
		$result = $this->run->execute( array( 'id' => 'no_such_tool' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_system_status_tool_not_found', $result->get_error_code() );
	}

	/**
	 * @testdox Should keep the opt-in out of the REST response.
	 */
	public function test_rest_response_has_no_opt_in(): void {
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/wc/v3/system_status/tools/clear_transients' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'id', 'name', 'action', 'description' ), array_keys( $response->get_data() ) );
	}

	/**
	 * @testdox Should refuse to recount terms.
	 */
	public function test_recount_terms_is_refused(): void {
		$result = $this->run->execute( array( 'id' => 'recount_terms' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_system_status_tool_not_allowed', $result->get_error_code() );
	}

	/**
	 * @testdox Should refuse a runnable tool that a filter removed from the Tools screen.
	 */
	public function test_tool_removed_by_filter_is_not_found(): void {
		add_filter(
			'woocommerce_debug_tools',
			static function ( array $tools ): array {
				unset( $tools['clear_transients'] );
				return $tools;
			}
		);

		$result = $this->run->execute( array( 'id' => 'clear_transients' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_system_status_tool_not_found', $result->get_error_code() );
	}

	/**
	 * @testdox Should refuse to list or run tools for a user who cannot manage WooCommerce.
	 */
	public function test_customer_cannot_list_or_run_tools(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );

		$query = $this->query->execute();
		$run   = $this->run->execute( array( 'id' => 'clear_transients' ) );

		$this->assertSame( 'ability_invalid_permissions', $query->get_error_code() );
		$this->assertSame( 'ability_invalid_permissions', $run->get_error_code() );
	}

	/**
	 * Add a tool through the filter extensions use.
	 *
	 * @param callable $callback   Tool callback.
	 * @param array    $definition More keys of the tool.
	 */
	private function add_extension_tool( callable $callback, array $definition = array() ): void {
		add_filter(
			'woocommerce_debug_tools',
			static function ( array $tools ) use ( $callback, $definition ): array {
				$tools['extension_tool'] = array(
					'name'     => 'Extension tool',
					'button'   => 'Run',
					'desc'     => '<em>Added by an extension.</em>',
					'callback' => $callback,
				) + $definition;
				return $tools;
			}
		);
	}
}
