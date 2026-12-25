<?php
/**
 * Settings section registry tests.
 *
 * @package WooCommerce\Tests\Admin\Settings
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Admin\Settings;

use Automattic\WooCommerce\Admin\Settings\SettingsSection;
use Automattic\WooCommerce\Admin\Settings\SettingsSectionInterface;
use Automattic\WooCommerce\Admin\Settings\SettingsSectionRegistry;
use WC_Unit_Test_Case;

/**
 * Tests for the deprecated settings section registry, which still adds sections to the classic settings pages.
 */
class SettingsSectionRegistryTest extends WC_Unit_Test_Case {

	/**
	 * Load the settings page class and reset the registry.
	 */
	public function setUp(): void {
		parent::setUp();
		include_once WC_ABSPATH . 'includes/admin/settings/class-wc-settings-page.php';
		SettingsSectionRegistry::get_instance()->unregister_all();
	}

	/**
	 * Reset the registry.
	 */
	public function tearDown(): void {
		SettingsSectionRegistry::get_instance()->unregister_all();
		parent::tearDown();
	}

	/**
	 * @testdox Sections registered through the deprecated action still appear on their parent page.
	 */
	public function test_registers_sections_through_registration_action(): void {
		$this->setExpectedDeprecated( 'woocommerce_settings_sections_registration' );
		$this->setExpectedDeprecated( SettingsSectionRegistry::class . '::register' );

		$page    = $this->get_parent_page();
		$section = $this->get_registered_section();
		$action  = static function ( SettingsSectionRegistry $registry ) use ( $section ): void {
			$registry->register( $section );
		};

		add_action( 'woocommerce_settings_sections_registration', $action );

		try {
			$sections = $page->get_sections();
		} finally {
			remove_action( 'woocommerce_settings_sections_registration', $action );
		}

		$this->assertArrayHasKey( 'acme_payments', $sections, 'Registered section should be exposed by its parent page.' );
		$this->assertSame( 'Acme Payments', $sections['acme_payments'] );
	}

	/**
	 * @testdox A registered section still provides its settings to the parent page.
	 */
	public function test_provides_registered_section_legacy_settings(): void {
		$this->setExpectedDeprecated( SettingsSectionRegistry::class . '::register' );

		$page = $this->get_parent_page();
		$this->assertTrue( SettingsSectionRegistry::get_instance()->register( $this->get_registered_section() ) );

		$settings = $page->get_settings_for_section( 'acme_payments' );

		$this->assertSame( 'registered_acme_payments_setting', $settings[0]['id'] );
	}

	/**
	 * @testdox Should contain registration action failures.
	 */
	public function test_registration_action_failures_are_contained(): void {
		$this->setExpectedDeprecated( 'woocommerce_settings_sections_registration' );

		$calls  = 0;
		$action = static function () use ( &$calls ): void {
			++$calls;
			throw new \Error( 'Broken settings section registration.' );
		};
		add_action( 'woocommerce_settings_sections_registration', $action );

		try {
			$sections      = SettingsSectionRegistry::get_instance()->get_sections_for_page( 'checkout' );
			$second_lookup = SettingsSectionRegistry::get_instance()->get_sections_for_page( 'checkout' );
		} finally {
			remove_action( 'woocommerce_settings_sections_registration', $action );
		}

		$this->assertSame( array(), $sections );
		$this->assertSame( array(), $second_lookup );
		$this->assertSame( 1, $calls, 'The registration action should not be retried after a failure.' );
	}

	/**
	 * @testdox Should reject checkout sections that collide with payment gateway ids.
	 */
	public function test_rejects_checkout_sections_that_collide_with_payment_gateway_ids(): void {
		$this->setExpectedDeprecated( SettingsSectionRegistry::class . '::register' );
		$this->setExpectedIncorrectUsage( SettingsSectionRegistry::class . '::register' );

		$result = SettingsSectionRegistry::get_instance()->register( $this->get_registered_section( 'bacs' ) );

		$this->assertFalse( $result );
		$this->assertNull( SettingsSectionRegistry::get_instance()->get_registered( 'checkout', 'bacs' ) );
	}

	/**
	 * @testdox Should not translate the payment gateway collision notice.
	 */
	public function test_gateway_collision_notice_is_not_translated(): void {
		$this->setExpectedDeprecated( SettingsSectionRegistry::class . '::register' );
		$this->setExpectedIncorrectUsage( SettingsSectionRegistry::class . '::register' );
		$gettext_filter = static function ( $translation, $text, $domain ) {
			return 'woocommerce' === $domain ? 'Übersetzt: ' . $text : $translation;
		};
		$messages       = array();
		$notice_action  = static function ( $function_name, $message ) use ( &$messages ): void {
			$messages[ $function_name ] = $message;
		};

		add_filter( 'gettext', $gettext_filter, 10, 3 );
		add_action( 'doing_it_wrong_run', $notice_action, 10, 2 );

		try {
			SettingsSectionRegistry::get_instance()->register( $this->get_registered_section( 'bacs' ) );
		} finally {
			remove_filter( 'gettext', $gettext_filter, 10 );
			remove_action( 'doing_it_wrong_run', $notice_action, 10 );
		}

		$this->assertArrayHasKey( SettingsSectionRegistry::class . '::register', $messages, 'The collision should raise a notice.' );
		$this->assertStringStartsWith(
			'The settings section &quot;checkout/bacs&quot; conflicts with an existing payment gateway section.',
			$messages[ SettingsSectionRegistry::class . '::register' ],
			'The notice should be the escaped English message.'
		);
	}

	/**
	 * Build a parent settings page.
	 *
	 * @return \WC_Settings_Page
	 */
	private function get_parent_page(): \WC_Settings_Page {
		return new class() extends \WC_Settings_Page {
			/**
			 * Constructor.
			 */
			public function __construct() {
				$this->id    = 'checkout';
				$this->label = 'Payments';
			}
		};
	}

	/**
	 * Build a registered test section.
	 *
	 * @param string $section_id Section id.
	 * @return SettingsSectionInterface
	 */
	private function get_registered_section( string $section_id = 'acme_payments' ): SettingsSectionInterface {
		return new class( $section_id ) extends SettingsSection {
			/**
			 * Section id.
			 *
			 * @var string
			 */
			private string $section_id;

			/**
			 * Constructor.
			 *
			 * @param string $section_id Section id.
			 */
			public function __construct( string $section_id ) {
				$this->section_id = $section_id;
			}

			/**
			 * Get the parent page id.
			 *
			 * @return string
			 */
			public function get_parent_page_id(): string {
				return 'checkout';
			}

			/**
			 * Get the section id.
			 *
			 * @return string
			 */
			public function get_id(): string {
				return $this->section_id;
			}

			/**
			 * Get the section label.
			 *
			 * @return string
			 */
			public function get_label(): string {
				return 'Acme Payments';
			}

			/**
			 * Get legacy settings.
			 *
			 * @param \WC_Settings_Page $parent_page Parent settings page.
			 * @return array
			 */
			public function get_settings( \WC_Settings_Page $parent_page ): array {
				return array(
					array(
						'id'    => 'registered_' . $this->section_id . '_setting',
						'type'  => 'text',
						'title' => 'Registered Acme Payments setting',
					),
				);
			}
		};
	}
}
