<?php
/**
 * FeatureAbilitiesTest class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\Ability;
use Automattic\WooCommerce\Internal\Abilities\Domain\FeaturesQuery;
use Automattic\WooCommerce\Internal\Abilities\Domain\FeatureUpdate;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Proxies\LegacyProxy;
use Automattic\WooCommerce\Utilities\PluginUtil;

/**
 * Tests for the features-query and feature-update abilities.
 */
class FeatureAbilitiesTest extends \WC_Unit_Test_Case {

	/**
	 * Administrator used as the current user.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Lists the features.
	 *
	 * @var Ability
	 */
	private $query;

	/**
	 * Turns a feature on or off.
	 *
	 * @var Ability
	 */
	private $update;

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
		$this->query  = new Ability( FeaturesQuery::get_name(), FeaturesQuery::get_registration_args() );
		$this->update = new Ability( FeatureUpdate::get_name(), FeatureUpdate::get_registration_args() );
		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * Put back the features controller, which the container keeps between tests.
	 */
	public function tearDown(): void {
		try {
			$this->reset_container_replacements();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should list the state of each feature with the total, without retired features.
	 */
	public function test_query_lists_features(): void {
		update_option( 'woocommerce_feature_order_attribution_enabled', 'no' );
		update_option( 'woocommerce_feature_rate_limit_checkout_enabled', 'yes' );

		$result   = $this->query->execute();
		$features = array_column( $result['features'], null, 'id' );

		$this->assertSame( count( $result['features'] ), $result['total'] );
		$this->assertFalse( $features['order_attribution']['enabled'] );
		$this->assertTrue( $features['rate_limit_checkout']['enabled'] );
		$this->assertArrayHasKey( 'custom_order_tables', $features );
		$this->assertArrayNotHasKey( 'marketplace', $features, 'The state of a retired feature is fixed.' );
	}

	/**
	 * @testdox Should return only the included features, and none for an unknown ID.
	 */
	public function test_query_filters_by_include(): void {
		$result = $this->query->execute( array( 'include' => array( 'order_attribution', 'no_such_feature' ) ) );

		$this->assertSame( array( 'order_attribution' ), array_column( $result['features'], 'id' ) );
		$this->assertSame( 1, $result['total'] );
	}

	/**
	 * @testdox Should return the description without the links of the Features screen.
	 */
	public function test_query_returns_plain_text(): void {
		$feature = $this->query_feature( 'rate_limit_checkout' );

		$this->assertStringContainsString( 'rate limiting documentation', $feature['description'] );
		$this->assertStringNotContainsString( '<', $feature['description'] );
	}

	/**
	 * @testdox Should resolve a description that is a callback, but not call a name that matches a PHP function.
	 */
	public function test_query_resolves_description_callback(): void {
		$controller = new FeaturesController();
		$controller->init( wc_get_container()->get( LegacyProxy::class ), wc_get_container()->get( PluginUtil::class ) );
		$controller->add_feature_definition(
			'callback_feature',
			'Date',
			array(
				'description'                  => static fn() => 'Built <b>later</b>.',
				'default_plugin_compatibility' => 'compatible',
			)
		);
		wc_get_container()->replace( FeaturesController::class, $controller );

		$feature = $this->query_feature( 'callback_feature' );

		$this->assertSame( 'Built later.', $feature['description'] );
		$this->assertSame( 'Date', $feature['name'] );
	}

	/**
	 * @testdox Should report remote logging as on only when usage tracking is on too.
	 *
	 * @testWith ["yes", true]
	 *           ["no", false]
	 *
	 * @param string $tracking Stored usage tracking setting.
	 * @param bool   $expected Expected state of remote logging.
	 */
	public function test_query_reports_remote_logging_by_usage_tracking( string $tracking, bool $expected ): void {
		update_option( 'woocommerce_allow_tracking', $tracking );
		update_option( 'woocommerce_feature_remote_logging_enabled', 'yes' );

		// The controller reads the tracking setting only once, when it builds the definitions.
		$controller = new FeaturesController();
		$controller->init( wc_get_container()->get( LegacyProxy::class ), wc_get_container()->get( PluginUtil::class ) );
		wc_get_container()->replace( FeaturesController::class, $controller );

		$this->assertSame( $expected, $this->query_feature( 'remote_logging' )['enabled'] );
	}

	/**
	 * @testdox Should name the active incompatible plugins and leave out the inactive ones.
	 */
	public function test_query_returns_active_incompatible_plugins(): void {
		$this->declare_incompatible_plugins( array( 'active/active.php', 'inactive/inactive.php' ) );

		$this->assertSame( array( 'Plugin active/active.php' ), $this->query_feature( 'custom_order_tables' )['incompatible_plugins'] );
	}

	/**
	 * @testdox Should count plugins without a declaration as incompatible only when the feature defaults to incompatible.
	 */
	public function test_query_resolves_undeclared_plugins_by_feature_default(): void {
		$this->declare_incompatible_plugins( array(), array( 'active/active.php' ) );

		$this->assertSame( array( 'Plugin active/active.php' ), $this->query_feature( 'custom_order_tables' )['incompatible_plugins'] );
		$this->assertSame( array(), $this->query_feature( 'cost_of_goods_sold' )['incompatible_plugins'] );
	}

	/**
	 * @testdox Should omit the incompatible plugins of a feature that skips the compatibility checks.
	 */
	public function test_query_omits_plugins_when_checks_are_skipped(): void {
		$this->assertArrayNotHasKey( 'incompatible_plugins', $this->query_feature( 'order_attribution' ) );
	}

	/**
	 * @testdox Should not report a state for $id, which only collects plugin compatibility.
	 * @testWith ["cart_checkout_blocks"]
	 *           ["extension_feature"]
	 *
	 * @param string $id Feature ID.
	 */
	public function test_query_omits_state_without_switch( string $id ): void {
		$this->register_extension_feature( array( 'compatibility_only' => true ) );

		$feature = $this->query_feature( $id );

		$this->assertArrayNotHasKey( 'enabled', $feature );
		$this->assertArrayHasKey( 'incompatible_plugins', $feature );
	}

	/**
	 * @testdox Should mark only the reviewed Core features as updatable.
	 */
	public function test_query_marks_updatable_features(): void {
		$updatable = array_filter( $this->query->execute()['features'], static fn( $feature ) => $feature['updatable'] );

		$this->assertEqualsCanonicalizing( array( 'blueprint', 'cost_of_goods_sold', 'order_attribution', 'ucp' ), array_column( $updatable, 'id' ) );
	}

	/**
	 * @testdox Should return what is lost while a feature is off, and omit it when nothing is.
	 */
	public function test_query_returns_what_is_lost_while_off(): void {
		$this->assertStringContainsString( 'Orders placed and customers registered', $this->query_feature( 'order_attribution' )['lost_while_off'] );
		$this->assertStringContainsString( 'cost of goods', $this->query_feature( 'cost_of_goods_sold' )['lost_while_off'] );
		$this->assertArrayNotHasKey( 'lost_while_off', $this->query_feature( 'blueprint' ) );
	}

	/**
	 * @testdox Should let an agent change a registered feature only when its opt-in is exactly true and the stored state decides.
	 *
	 * @dataProvider provider_opt_ins
	 *
	 * @param array $args     Part of the feature definition that decides.
	 * @param bool  $expected Whether the feature can be changed.
	 */
	public function test_update_requires_opt_in( array $args, bool $expected ): void {
		$this->register_extension_feature( $args );

		$this->assertSame( $expected, $this->query_feature( 'extension_feature' )['updatable'] );

		$result = $this->update_feature( 'extension_feature', true );

		if ( $expected ) {
			$this->assertNotWPError( $result );
			$this->assertTrue( $result['feature']['enabled'] );
		} else {
			$this->assertWPError( $result );
			$this->assertSame( 'woocommerce_feature_not_allowed', $result->get_error_code() );
		}
	}

	/**
	 * Opt-ins as an extension could register them.
	 *
	 * @return array
	 */
	public function provider_opt_ins(): array {
		return array(
			'true'               => array( array( 'abilities' => array( 'write' => true ) ), true ),
			'missing'            => array( array(), false ),
			'string'             => array( array( 'abilities' => array( 'write' => 'yes' ) ), false ),
			'not an array'       => array( array( 'abilities' => true ), false ),
			'object'             => array( array( 'abilities' => (object) array( 'write' => true ) ), false ),
			'supplied value'     => array(
				array(
					'abilities' => array( 'write' => true ),
					'setting'   => array( 'value' => 'no' ),
				),
				false,
			),
			'supplied callback'  => array(
				array(
					'abilities' => array( 'write' => true ),
					'setting'   => array( 'value' => static fn() => 'yes' ),
				),
				false,
			),
			'other setting part' => array(
				array(
					'abilities' => array( 'write' => true ),
					'setting'   => array( 'desc_tip' => static fn() => 'Tip' ),
				),
				true,
			),
			'compatibility only' => array(
				array(
					'abilities'          => array( 'write' => true ),
					'compatibility_only' => true,
				),
				false,
			),
		);
	}

	/**
	 * @testdox Should turn a feature on and off, and fire the feature change action each time.
	 */
	public function test_update_changes_feature(): void {
		update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'no' );
		$changes = array();
		add_action(
			FeaturesController::FEATURE_ENABLED_CHANGED_ACTION,
			static function ( $id, $enabled ) use ( &$changes ) {
				$changes[] = array( $id, $enabled );
			},
			10,
			2
		);

		$on  = $this->update_feature( 'cost_of_goods_sold', true );
		$off = $this->update_feature( 'cost_of_goods_sold', false );

		$this->assertTrue( $on['feature']['enabled'] );
		$this->assertFalse( $off['feature']['enabled'] );
		$this->assertSame( 'no', get_option( 'woocommerce_feature_cost_of_goods_sold_enabled' ) );
		// In the test suite a second controller instance also listens, so each change can be reported twice.
		$changes = array_values( array_unique( $changes, SORT_REGULAR ) );
		$this->assertSame( array( array( 'cost_of_goods_sold', true ), array( 'cost_of_goods_sold', false ) ), $changes );
	}

	/**
	 * @testdox Should succeed without a write when the feature already has the requested state.
	 */
	public function test_update_accepts_unchanged_state(): void {
		delete_option( 'woocommerce_feature_order_attribution_enabled' );

		$result = $this->update_feature( 'order_attribution', true );

		$this->assertNotWPError( $result );
		$this->assertTrue( $result['feature']['enabled'] );
		$this->assertFalse( get_option( 'woocommerce_feature_order_attribution_enabled' ), 'The default state should not be stored.' );
	}

	/**
	 * @testdox Should refuse to change the order storage and point to the Features screen.
	 */
	public function test_update_refuses_order_storage(): void {
		$before = get_option( 'woocommerce_custom_orders_table_enabled' );

		$result = $this->update_feature( 'custom_order_tables', 'yes' !== $before );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_feature_not_allowed', $result->get_error_code() );
		$this->assertStringContainsString( 'section=features', $result->get_error_message() );
		$this->assertSame( $before, get_option( 'woocommerce_custom_orders_table_enabled' ) );
	}

	/**
	 * @testdox Should refuse to change order withdrawal, which opens a public form and emails customers.
	 */
	public function test_update_refuses_order_withdrawal(): void {
		update_option( 'woocommerce_feature_order_withdrawal_enabled', 'no' );

		$result = $this->update_feature( 'order_withdrawal', true );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_feature_not_allowed', $result->get_error_code() );
		$this->assertSame( 'no', get_option( 'woocommerce_feature_order_withdrawal_enabled' ) );
	}

	/**
	 * @testdox Should not point to the Features screen for a feature that the screen hides.
	 */
	public function test_update_refuses_hidden_feature_without_screen_hint(): void {
		$result = $this->update_feature( 'fulfillments', true );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_feature_not_allowed', $result->get_error_code() );
		$this->assertStringNotContainsString( 'section=features', $result->get_error_message() );
	}

	/**
	 * @testdox Should report the unknown or retired feature $id as not found.
	 * @testWith ["no_such_feature"]
	 *           ["marketplace"]
	 *
	 * @param string $id Feature ID.
	 */
	public function test_update_reports_missing_feature( string $id ): void {
		$result = $this->update_feature( $id, true );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_feature_not_found', $result->get_error_code() );
	}

	/**
	 * @testdox Should refuse to turn on a feature with an active incompatible plugin, but let it be turned off.
	 */
	public function test_update_checks_incompatible_plugins_when_turning_on(): void {
		$this->declare_incompatible_plugins( array( 'active/active.php' ) );
		update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'no' );

		$refused = $this->update_feature( 'cost_of_goods_sold', true );

		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_feature_incompatible_plugins', $refused->get_error_code() );
		$this->assertStringContainsString( 'Plugin active/active.php', $refused->get_error_message() );
		$this->assertSame( 'no', get_option( 'woocommerce_feature_cost_of_goods_sold_enabled' ) );

		update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'yes' );
		$off = $this->update_feature( 'cost_of_goods_sold', false );

		$this->assertNotWPError( $off );
		$this->assertFalse( $off['feature']['enabled'] );
	}

	/**
	 * @testdox Should return the stored state when another plugin prevents the change.
	 */
	public function test_update_returns_stored_state(): void {
		update_option( 'woocommerce_feature_blueprint_enabled', 'no' );
		add_filter( 'pre_update_option_woocommerce_feature_blueprint_enabled', static fn() => 'no' );

		$result = $this->update_feature( 'blueprint', true );

		$this->assertNotWPError( $result );
		$this->assertFalse( $result['feature']['enabled'] );
	}

	/**
	 * Run the update ability.
	 *
	 * @param string $id      Feature ID.
	 * @param bool   $enabled Requested state.
	 * @return array|\WP_Error
	 */
	private function update_feature( string $id, bool $enabled ) {
		return $this->update->execute(
			array(
				'id'      => $id,
				'enabled' => $enabled,
			)
		);
	}

	/**
	 * Query one feature.
	 *
	 * @param string $id Feature ID.
	 * @return array
	 */
	private function query_feature( string $id ): array {
		return $this->query->execute( array( 'include' => array( $id ) ) )['features'][0];
	}

	/**
	 * Register extension_feature in a new features controller, as an extension would.
	 *
	 * @param array $args Feature definition.
	 */
	private function register_extension_feature( array $args ): void {
		$controller = new FeaturesController();
		$controller->init( wc_get_container()->get( LegacyProxy::class ), wc_get_container()->get( PluginUtil::class ) );
		$controller->add_feature_definition( 'extension_feature', 'Extension feature', $args + array( 'default_plugin_compatibility' => 'compatible' ) );
		wc_get_container()->replace( FeaturesController::class, $controller );
	}

	/**
	 * Report these plugins for every feature. Only active/active.php is active.
	 *
	 * @param string[] $incompatible Plugins that declare incompatibility.
	 * @param string[] $uncertain    Plugins without a declaration.
	 */
	private function declare_incompatible_plugins( array $incompatible, array $uncertain = array() ): void {
		$this->register_legacy_proxy_function_mocks(
			array(
				'is_plugin_active' => static fn( $plugin ) => 'active/active.php' === $plugin,
				'get_plugin_data'  => static fn( $path ) => array( 'Name' => 'Plugin ' . plugin_basename( $path ) ),
			)
		);

		$controller = $this->getMockBuilder( FeaturesController::class )
			->onlyMethods( array( 'get_compatible_plugins_for_feature' ) )
			->getMock();
		$controller->method( 'get_compatible_plugins_for_feature' )->willReturn(
			array(
				'compatible'   => array(),
				'incompatible' => $incompatible,
				'uncertain'    => $uncertain,
			)
		);
		$controller->init( wc_get_container()->get( LegacyProxy::class ), wc_get_container()->get( PluginUtil::class ) );
		wc_get_container()->replace( FeaturesController::class, $controller );
	}
}
