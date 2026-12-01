<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\AgentReadiness;

use Automattic\WooCommerce\Internal\AgentReadiness\AgentReadiness;
use Automattic\WooCommerce\Internal\AgentReadiness\AiAssistantExperiments;
use Automattic\WooCommerce\Internal\AgentReadiness\ReadinessCheckPage;
use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Proxies\LegacyProxy;
use Automattic\WooCommerce\Utilities\PluginUtil;
use WC_Unit_Test_Case;

/**
 * Tests for the Features for AI assistants feature, its Features page row and checkboxes, and its AI shopping health notice.
 */
class AiAssistantExperimentsTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var FeaturesController
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$plugin_util = $this->getMockBuilder( PluginUtil::class )->disableOriginalConstructor()->getMock();
		$plugin_util->method( 'get_woocommerce_aware_plugins' )->willReturn( array() );

		$this->sut = new FeaturesController();
		$this->sut->init( wc_get_container()->get( LegacyProxy::class ), $plugin_util );
	}

	/**
	 * @testdox The feature is experimental, off by default, and skips plugin compatibility checks.
	 */
	public function test_feature_definition(): void {
		$definition = $this->sut->get_feature_definition( AiAssistantExperiments::FEATURE_NAME );

		$this->assertNotNull( $definition, 'The feature should be registered.' );
		$this->assertSame( 'Features for AI assistants', $definition['name'] );
		$this->assertFalse( $definition['enabled_by_default'], 'The feature should be off by default.' );
		$this->assertTrue( $definition['is_experimental'], 'The feature should be experimental.' );
		$this->assertTrue( $this->sut->should_skip_compatibility_checks( AiAssistantExperiments::FEATURE_NAME ), 'Plugin compatibility checks should be skipped.' );
		$this->assertFalse( $this->sut->feature_is_enabled( AiAssistantExperiments::FEATURE_NAME ), 'The feature should start off.' );
	}

	/**
	 * @testdox The Features page shows the row only when agent readiness is on, with a short description.
	 *
	 * @testWith ["yes", 1]
	 *           ["no", 0]
	 *
	 * @param string $agent_readiness Value of the agent readiness option.
	 * @param int    $expected_rows   Expected number of rows for the feature.
	 */
	public function test_row_is_shown_only_when_agent_readiness_is_on( string $agent_readiness, int $expected_rows ): void {
		update_option( 'woocommerce_feature_agent_readiness_enabled', $agent_readiness );

		$rows = $this->rows();

		$this->assertCount( $expected_rows, array_filter( $rows, static fn( $row ) => 'woocommerce_feature_ai_assistant_experiments_enabled' === $row['id'] ) );
		if ( $expected_rows ) {
			$this->assertSame( 'Features for AI assistants', $rows[0]['title'] );
			$this->assertSame( 'checkbox', $rows[0]['type'] );
			$this->assertSame( 'no', $rows[0]['default'], 'The row should default to off.' );
			$this->assertSame( 'Turn on newer ways for AI assistants to read your store.', $rows[0]['desc'] );
		}
	}

	/**
	 * @testdox Under the row, one checkbox per experiment shows while the switch is on, all ticked by default, with hints for the heavy ones.
	 */
	public function test_experiment_checkboxes(): void {
		update_option( 'woocommerce_feature_agent_readiness_enabled', 'yes' );
		delete_option( AgentReadiness::REPORT_OPTION );

		$rows = $this->rows();

		$this->assertSame( 'start', $rows[0]['checkboxgroup'] );
		$this->assertSame( 'option', $rows[0]['show_if_checked'] );
		$this->assertSame(
			array(
				array( 'woocommerce_feature_ai_assistant_experiments_webmcp', 'WebMCP on store forms', '', '' ),
				array( 'woocommerce_feature_ai_assistant_experiments_markdown_pages', 'Markdown versions of pages', 'Can add server load on busy stores.', '' ),
				array( 'woocommerce_feature_ai_assistant_experiments_llms_full_txt', 'Full-content llms.txt', 'Can be slow to build for large catalogs.', '' ),
				array( 'woocommerce_feature_ai_assistant_experiments_markdown_sitemap', 'Markdown sitemap and AI catalog', '', '' ),
				array( 'woocommerce_feature_ai_assistant_experiments_ai_training_notices', 'AI training notices', 'Uses your <a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=site-visibility' ) ) . '">AI training choice</a>.', 'end' ),
			),
			array_map( static fn( $row ) => array( $row['id'], $row['desc'], $row['desc_tip'], $row['checkboxgroup'] ), array_slice( $rows, 1 ) )
		);
		foreach ( array_slice( $rows, 1 ) as $row ) {
			$this->assertSame( 'yes', $row['default'] );
			$this->assertSame( 'yes', $row['show_if_checked'] );
			$this->assertFalse( $row['disabled'] );
			$this->assertTrue( $row['is_option'] );
			$this->assertNull( $row['fixed_value'] );
		}
	}

	/**
	 * @testdox An experiment another plugin already provides is greyed out, unticked and says so, from the last check.
	 */
	public function test_experiment_provided_elsewhere_is_disabled(): void {
		update_option( 'woocommerce_feature_agent_readiness_enabled', 'yes' );
		$this->store_found(
			array(
				'llms-full'  => true,
				'tdmrep'     => true,
				'sitemap-md' => false,
				'agents-md'  => true,
			)
		);

		$this->assertSame( array( 'llms_full_txt', 'ai_training_notices' ), AiAssistantExperiments::get_provided_elsewhere() );

		$rows = array_column( array_slice( $this->rows(), 1 ), null, 'id' );
		$llms = $rows['woocommerce_feature_ai_assistant_experiments_llms_full_txt'];
		$this->assertTrue( $llms['disabled'] );
		$this->assertSame( 'no', $llms['fixed_value'] );
		$this->assertFalse( $llms['is_option'], 'A greyed-out checkbox is not saved, so the stored choice survives.' );
		$this->assertSame( 'Another plugin already provides this.', $llms['desc_tip'] );
		$this->assertTrue( $rows['woocommerce_feature_ai_assistant_experiments_ai_training_notices']['disabled'] );
		$this->assertFalse( $rows['woocommerce_feature_ai_assistant_experiments_markdown_sitemap']['disabled'] );
	}

	/**
	 * @testdox Nothing is greyed out when the files aren't found, the check couldn't read them, or there's no check yet.
	 */
	public function test_nothing_provided_elsewhere_without_found_files(): void {
		$this->store_found(
			array(
				'llms-full' => false,
				'ai-txt'    => null,
				'agents-md' => true,
			)
		);
		$this->assertSame( array(), AiAssistantExperiments::get_provided_elsewhere() );

		delete_option( AgentReadiness::REPORT_OPTION );
		$this->assertSame( array(), AiAssistantExperiments::get_provided_elsewhere() );
	}

	/**
	 * @testdox Saving the Features page keeps the stored choice of a greyed-out experiment and saves the others.
	 */
	public function test_saving_keeps_greyed_out_choice(): void {
		update_option( 'woocommerce_feature_agent_readiness_enabled', 'yes' );
		update_option( 'woocommerce_feature_ai_assistant_experiments_llms_full_txt', 'yes' );
		update_option( 'woocommerce_feature_ai_assistant_experiments_markdown_pages', 'yes' );
		$this->store_found( array( 'llms-full' => true ) );

		// The browser posts nothing for a disabled checkbox, and an unticked one isn't posted either.
		\WC_Admin_Settings::save_fields(
			$this->sut->add_feature_settings( array(), 'features' ),
			array( 'woocommerce_feature_ai_assistant_experiments_enabled' => '1' )
		);

		$this->assertSame( 'yes', get_option( 'woocommerce_feature_ai_assistant_experiments_llms_full_txt' ) );
		$this->assertSame( 'no', get_option( 'woocommerce_feature_ai_assistant_experiments_markdown_pages' ) );
	}

	/**
	 * @testdox While the feature is off, AI shopping health suggests it and links to its row on the Features page.
	 */
	public function test_health_notice_copy(): void {
		update_option( 'woocommerce_feature_ai_assistant_experiments_enabled', 'no' );

		$this->assertSame(
			array(
				'text' => 'Try newer standards for AI assistants, such as WebMCP and Markdown versions of your pages.',
				'link' => array(
					'href' => admin_url( 'admin.php?page=wc-settings&tab=advanced&section=features#woocommerce_feature_ai_assistant_experiments_enabled' ),
					'text' => 'Turn on in Features',
				),
			),
			$this->view_with_report()['experiments']
		);
	}

	/**
	 * @testdox The notice goes away once the feature is on.
	 */
	public function test_health_notice_hidden_when_on(): void {
		update_option( 'woocommerce_feature_ai_assistant_experiments_enabled', 'yes' );

		$this->assertNull( $this->view_with_report()['experiments'] );
	}

	/**
	 * @testdox The notice stays away for a user who dismissed it.
	 */
	public function test_health_notice_hidden_once_dismissed(): void {
		update_option( 'woocommerce_feature_ai_assistant_experiments_enabled', 'no' );
		update_user_meta( get_current_user_id(), AiAssistantExperiments::NOTICE_DISMISSED_META, '1' );

		$this->assertNull( $this->view_with_report()['experiments'] );
	}

	/**
	 * @testdox A user who can't manage WooCommerce gets no notice.
	 */
	public function test_health_notice_hidden_without_manage_woocommerce(): void {
		update_option( 'woocommerce_feature_ai_assistant_experiments_enabled', 'no' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );

		$this->assertNull( $this->view_with_report()['experiments'] );
	}

	/**
	 * @testdox Before the first check there's no Extra details card, so there's no notice above it either.
	 */
	public function test_health_notice_needs_a_report(): void {
		StoreOutputChecksTest::block_requests();
		update_option( 'woocommerce_feature_agent_readiness_enabled', 'yes' );
		update_option( 'woocommerce_feature_ai_assistant_experiments_enabled', 'no' );
		delete_option( AgentReadiness::REPORT_OPTION );

		$this->assertNull( wc_get_container()->get( ReadinessCheckPage::class )->view()['experiments'] );
	}

	/**
	 * @testdox The Extra details card and the AI tools Overview don't mention the experiments.
	 */
	public function test_no_experiments_in_extra_details_or_overview(): void {
		update_option( 'woocommerce_feature_ai_assistant_experiments_enabled', 'no' );

		$view = $this->view_with_report();

		$this->assertArrayNotHasKey( 'experiments', $view['declared'] );
		$this->assertArrayNotHasKey( 'experiments', $view['overview'] );
	}

	/**
	 * The Features page rows for the feature: the switch, then its experiment checkboxes.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function rows(): array {
		return array_values(
			array_filter(
				$this->sut->add_feature_settings( array(), 'features' ),
				static fn( $setting ) => 0 === strpos( (string) ( $setting['id'] ?? '' ), 'woocommerce_feature_ai_assistant_experiments' )
			)
		);
	}

	/**
	 * Store a check report whose Extra details items have these results.
	 *
	 * @param array<string, bool|null> $found Whether each item, by id, was found.
	 */
	private function store_found( array $found ): void {
		$items = array();
		foreach ( $found as $id => $value ) {
			$items[] = array(
				'id'    => $id,
				'name'  => $id,
				'found' => $value,
			);
		}
		update_option(
			AgentReadiness::REPORT_OPTION,
			array(
				'generated_at' => gmdate( 'c' ),
				'store_checks' => array(),
				'declared'     => $items,
			)
		);
	}

	/**
	 * The AI shopping health view, after a check that found one item missing.
	 *
	 * @return array<string, mixed>
	 */
	private function view_with_report(): array {
		StoreOutputChecksTest::block_requests();
		update_option( 'woocommerce_feature_agent_readiness_enabled', 'yes' );
		update_option(
			AgentReadiness::REPORT_OPTION,
			array(
				'generated_at' => gmdate( 'c' ),
				'store_checks' => array(),
				'declared'     => array(
					array(
						'id'    => 'ai-txt',
						'name'  => 'ai.txt usage file',
						'found' => false,
					),
				),
			)
		);
		return wc_get_container()->get( ReadinessCheckPage::class )->view();
	}
}
