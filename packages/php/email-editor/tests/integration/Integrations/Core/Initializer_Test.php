<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare( strict_types = 1 );
namespace Automattic\WooCommerce\EmailEditor\Tests\Integration\Integrations\Core;

use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Initializer;

/**
 * Integration test for Initializer class
 */
class Initializer_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Initializer instance
	 *
	 * @var Initializer
	 */
	private Initializer $initializer;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->initializer = new Initializer();
	}

	/**
	 * Clean up after each test.
	 */
	public function tearDown(): void {
		remove_filter( 'woocommerce_email_editor_theme_json', array( $this->initializer, 'add_block_settings' ), 0 );
		remove_filter( 'woocommerce_email_editor_theme_json', array( $this->initializer, 'adjust_theme_json' ) );
		remove_filter( 'safe_style_css', array( $this->initializer, 'allow_styles' ) );
		remove_action( 'woocommerce_email_editor_render_start', array( $this->initializer, 'reset_renderers' ) );
		remove_action( 'woocommerce_email_editor_render_start', array( $this->initializer, 'disable_web_image_attributes' ) );
		remove_action( 'woocommerce_email_editor_render_end', array( $this->initializer, 'restore_web_image_attributes' ) );
		parent::tearDown();
	}

	/**
	 * Test that initialize registers hooks.
	 */
	public function testInitializeRegistersHooks(): void {
		$this->initializer->initialize();

		$this->assertSame( 0, has_filter( 'woocommerce_email_editor_theme_json', array( $this->initializer, 'add_block_settings' ) ) );
		$this->assertSame( 10, has_filter( 'woocommerce_email_editor_theme_json', array( $this->initializer, 'adjust_theme_json' ) ) );
		$this->assertNotFalse( has_filter( 'safe_style_css', array( $this->initializer, 'allow_styles' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_email_editor_render_start', array( $this->initializer, 'reset_renderers' ) ) );
	}

	/**
	 * Test that background images are allowed only on the blocks whose renderer supports them.
	 */
	public function testItAllowsBackgroundImagesOnlyOnSupportedBlocks(): void {
		$settings = $this->get_adjusted_theme_settings();

		$blocks_with_background_image = array_keys(
			array_filter(
				$settings['blocks'],
				function ( array $block_settings ): bool {
					return $block_settings['background']['backgroundImage'] ?? false;
				}
			)
		);

		$this->assertFalse( $settings['background']['backgroundImage'] );
		$this->assertEqualsCanonicalizing(
			array( 'core/button', 'core/column', 'core/columns', 'core/group', 'core/heading', 'core/list', 'core/paragraph', 'core/quote' ),
			$blocks_with_background_image
		);
	}

	/**
	 * Test that the settings override the options WordPress turns on by default.
	 */
	public function testItTurnsOffUnsupportedOptionsThatCoreTurnsOn(): void {
		$core_settings = \WP_Theme_JSON_Resolver::get_core_data()->get_settings();
		$settings      = $this->get_adjusted_theme_settings();

		$this->assertTrue( $core_settings['blocks']['core/image']['lightbox']['allowEditing'] );
		$this->assertFalse( $settings['blocks']['core/image']['lightbox']['allowEditing'] );

		$this->assertTrue( $core_settings['shadow']['defaultPresets'] );
		$this->assertFalse( $settings['shadow']['defaultPresets'] );
	}

	/**
	 * Test that the Button width control is on, with the presets that WordPress core saves.
	 *
	 * Core turns them on too, but the email theme can miss core's block settings, so the test checks only the integration's settings.
	 */
	public function testItTurnsOnButtonWidthWithCorePresets(): void {
		$settings = $this->initializer->add_block_settings( new \WP_Theme_JSON() )->get_settings();

		$this->assertTrue( $settings['blocks']['core/button']['dimensions']['width'] );
		$this->assertSame(
			array( '25', '50', '75', '100' ),
			array_column( $settings['blocks']['core/button']['dimensions']['dimensionSizes']['default'], 'slug' )
		);
	}

	/**
	 * Test that the button color is off in container blocks and stays on for the Styles sidebar.
	 */
	public function testItTurnsOffButtonColorOnlyInContainerBlocks(): void {
		$settings = $this->get_adjusted_theme_settings();

		$this->assertFalse( $settings['blocks']['core/group']['color']['button'] );
		$this->assertTrue( $settings['color']['button'] );
	}

	/**
	 * Test that callbacks of the theme filter can change the block settings, also with a priority lower than the default.
	 */
	public function testFilterCallbacksCanChangeBlockSettings(): void {
		$this->initializer->initialize();
		$change_settings = function ( \WP_Theme_JSON $theme ): \WP_Theme_JSON {
			$blocks = array(
				'core/group' => array(
					'background' => array( 'backgroundImage' => false ),
					'color'      => array( 'button' => true ),
				),
				'core/image' => array(
					'lightbox' => array( 'allowEditing' => true ),
				),
			);
			$theme->merge(
				new \WP_Theme_JSON(
					array(
						'version'  => 3,
						'settings' => array( 'blocks' => $blocks ),
					),
					'default'
				)
			);
			return $theme;
		};
		add_filter( 'woocommerce_email_editor_theme_json', $change_settings, 5 );

		try {
			$settings = $this->di_container->get( Theme_Controller::class )->get_base_theme()->get_settings();
		} finally {
			remove_filter( 'woocommerce_email_editor_theme_json', $change_settings, 5 );
		}

		$this->assertFalse( $settings['blocks']['core/group']['background']['backgroundImage'] );
		$this->assertTrue( $settings['blocks']['core/group']['color']['button'] );
		$this->assertTrue( $settings['blocks']['core/image']['lightbox']['allowEditing'] );
	}

	/**
	 * Get the email theme settings that the editor gets, with the core integration initialized.
	 *
	 * @return array
	 */
	private function get_adjusted_theme_settings(): array {
		$this->initializer->initialize();
		return $this->di_container->get( Theme_Controller::class )->get_settings();
	}

	/**
	 * Test that reset_renderers fires exactly once per render_start action even after multiple initializations.
	 */
	public function testResetRenderersFiresOncePerRenderStart(): void {
		$spy = new Initializer_Spy();
		$spy->initialize();
		$spy->initialize();
		$spy->initialize();

		try {
			// Simulate multiple renders.
			do_action( 'woocommerce_email_editor_render_start' );
			do_action( 'woocommerce_email_editor_render_start' );

			$this->assertSame( 2, $spy->reset_renderers_call_count );
		} finally {
			remove_filter( 'woocommerce_email_editor_theme_json', array( $spy, 'add_block_settings' ), 0 );
			remove_filter( 'woocommerce_email_editor_theme_json', array( $spy, 'adjust_theme_json' ) );
			remove_filter( 'safe_style_css', array( $spy, 'allow_styles' ) );
			remove_action( 'woocommerce_email_editor_render_start', array( $spy, 'reset_renderers' ) );
		}
	}
}

/**
 * Test spy that counts reset_renderers() calls.
 */
class Initializer_Spy extends Initializer { // phpcs:ignore -- Multiple classes needed for test spy.
	/**
	 * Number of times reset_renderers() was called.
	 *
	 * @var int
	 */
	public int $reset_renderers_call_count = 0;

	/**
	 * Override to count calls.
	 */
	public function reset_renderers(): void {
		++$this->reset_renderers_call_count;
		parent::reset_renderers();
	}
}
