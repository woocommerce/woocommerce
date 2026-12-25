<?php
/**
 * This file is part of the MailPoet plugin
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);

use Automattic\WooCommerce\EmailEditor\Container;
use Automattic\WooCommerce\EmailEditor\Email_Css_Inliner;
use Automattic\WooCommerce\EmailEditor\Engine\Assets_Manager;
use Automattic\WooCommerce\EmailEditor\Engine\Dependency_Check;
use Automattic\WooCommerce\EmailEditor\Engine\Email_Api_Controller;
use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;
use Automattic\WooCommerce\EmailEditor\Engine\Logger\Email_Editor_Logger;
use Automattic\WooCommerce\EmailEditor\Engine\Patterns\Patterns;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tags_Registry;
use Automattic\WooCommerce\EmailEditor\Engine\Personalizer;
use Automattic\WooCommerce\EmailEditor\Engine\Post_Lock;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Content_Renderer;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Highlighting_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Variables_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Opaque_Color_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors\Border_Style_Postprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Blocks_Width_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Cleanup_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Quote_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Spacing_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preprocessors\Typography_Preprocessor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Process_Manager;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\Renderer;
use Automattic\WooCommerce\EmailEditor\Engine\Send_Preview_Email;
use Automattic\WooCommerce\EmailEditor\Engine\Settings_Controller;
use Automattic\WooCommerce\EmailEditor\Engine\Templates\Templates;
use Automattic\WooCommerce\EmailEditor\Engine\Templates\Templates_Registry;
use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;
use Automattic\WooCommerce\EmailEditor\Engine\User_Theme;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Initializer;
use Automattic\WooCommerce\EmailEditor\Engine\Site_Style_Sync_Controller;

/**
 * Base class for MailPoet tests.
 *
 * @property IntegrationTester $tester
 */
abstract class Email_Editor_Integration_Test_Case extends \WP_UnitTestCase {
	/**
	 * The DI container.
	 *
	 * @var Container
	 */
	public Container $di_container;

	/**
	 * Registries replaced by swapEnqueueRegistries(), until restored.
	 *
	 * @var array{styles: mixed, scripts: mixed}|null
	 */
	private $original_enqueue_registries;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		$this->initContainer();
		parent::setUp();
	}

	/**
	 * Check if the HTML is valid.
	 *
	 * @param string $html The HTML to check.
	 */
	protected function checkValidHTML( string $html ): void {
		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( $html );

		// Check for errors during parsing.
		$errors = libxml_get_errors();
		libxml_clear_errors();

		$this->assertEmpty( $errors, 'HTML is not valid: ' . $html );
	}

	/**
	 * Get a service from the DI container.
	 *
	 * @template T of object
	 * @param string $id The service ID.
	 * @param array  $overrides The properties to override.
	 * @return T
	 * @phpstan-param class-string<T> $id The service ID.
	 */
	public function getServiceWithOverrides( string $id, array $overrides ): object {
		$instance = $this->di_container->get( $id );

		foreach ( $overrides as $property => $value ) {
			$reflection = new ReflectionClass( $instance );
			if ( $reflection->hasProperty( $property ) ) {
				$prop = $reflection->getProperty( $property );
				$prop->setAccessible( true );
				$prop->setValue( $instance, $value );
			}
		}

		return $instance;
	}

	/**
	 * Initialize the DI container.
	 */
	protected function initContainer(): void {
		$container = new Container();
		$container->set(
			Email_Css_Inliner::class,
			function () {
				return new Email_Css_Inliner();
			}
		);
		$container->set(
			Email_Editor_Logger::class,
			function () {
				return new Email_Editor_Logger();
			}
		);
		$container->set(
			Initializer::class,
			function () {
				return new Initializer();
			}
		);
		$container->set(
			Theme_Controller::class,
			function () {
				return new Theme_Controller();
			}
		);
		$container->set(
			User_Theme::class,
			function () {
				return new User_Theme();
			}
		);
		$container->set(
			Settings_Controller::class,
			function ( $container ) {
				return new Settings_Controller( $container->get( Theme_Controller::class ) );
			}
		);
		$container->set(
			Settings_Controller::class,
			function ( $container ) {
				return new Settings_Controller( $container->get( Theme_Controller::class ) );
			}
		);
		$container->set(
			Templates_Registry::class,
			function () {
				return new Templates_Registry();
			}
		);
		$container->set(
			Templates::class,
			function ( $container ) {
				return new Templates( $container->get( Templates_Registry::class ) );
			}
		);
		$container->set(
			Patterns::class,
			function () {
				return new Patterns();
			}
		);
		$container->set(
			Cleanup_Preprocessor::class,
			function () {
				return new Cleanup_Preprocessor();
			}
		);
		$container->set(
			Blocks_Width_Preprocessor::class,
			function () {
				return new Blocks_Width_Preprocessor();
			}
		);
		$container->set(
			Typography_Preprocessor::class,
			function ( $container ) {
				return new Typography_Preprocessor( $container->get( Settings_Controller::class ) );
			}
		);
		$container->set(
			Spacing_Preprocessor::class,
			function () {
				return new Spacing_Preprocessor();
			}
		);
		$container->set(
			Quote_Preprocessor::class,
			function () {
				return new Quote_Preprocessor();
			}
		);
		$container->set(
			Highlighting_Postprocessor::class,
			function () {
				return new Highlighting_Postprocessor();
			}
		);
		$container->set(
			Variables_Postprocessor::class,
			function ( $container ) {
				return new Variables_Postprocessor( $container->get( Theme_Controller::class ) );
			}
		);
		$container->set(
			Border_Style_Postprocessor::class,
			function () {
				return new Border_Style_Postprocessor();
			}
		);
		$container->set(
			Opaque_Color_Postprocessor::class,
			function ( $container ) {
				return new Opaque_Color_Postprocessor( $container->get( Theme_Controller::class ) );
			}
		);
		$container->set(
			Post_Lock::class,
			function () {
				return new Post_Lock();
			}
		);
		$container->set(
			Assets_Manager::class,
			function ( $container ) {
				return new Assets_Manager(
					$container->get( Settings_Controller::class ),
					$container->get( Theme_Controller::class ),
					$container->get( User_Theme::class ),
					$container->get( Email_Editor_Logger::class )
				);
			}
		);
		$container->set(
			Process_Manager::class,
			function ( $container ) {
				return new Process_Manager(
					$container->get( Cleanup_Preprocessor::class ),
					$container->get( Blocks_Width_Preprocessor::class ),
					$container->get( Typography_Preprocessor::class ),
					$container->get( Spacing_Preprocessor::class ),
					$container->get( Quote_Preprocessor::class ),
					$container->get( Highlighting_Postprocessor::class ),
					$container->get( Variables_Postprocessor::class ),
					$container->get( Border_Style_Postprocessor::class ),
					$container->get( Opaque_Color_Postprocessor::class )
				);
			}
		);
		$container->set(
			Content_Renderer::class,
			function ( $container ) {
				return new Content_Renderer(
					$container->get( Process_Manager::class ),
					$container->get( Email_Css_Inliner::class ),
					$container->get( Theme_Controller::class ),
					$container->get( Email_Editor_Logger::class ),
				);
			}
		);
		$container->set(
			Renderer::class,
			function ( $container ) {
				return new Renderer(
					$container->get( Content_Renderer::class ),
					$container->get( Templates::class ),
					$container->get( Email_Css_Inliner::class ),
					$container->get( Theme_Controller::class ),
					$container->get( Personalization_Tags_Registry::class ),
					$container->get( Process_Manager::class ),
				);
			}
		);
		$container->set(
			Personalization_Tags_Registry::class,
			function ( $container ) {
				return new Personalization_Tags_Registry(
					$container->get( Email_Editor_Logger::class )
				);
			}
		);
		$container->set(
			Personalizer::class,
			function ( $container ) {
				return new Personalizer(
					$container->get( Personalization_Tags_Registry::class ),
				);
			}
		);
		$container->set(
			Send_Preview_Email::class,
			function ( $container ) {
				return new Send_Preview_Email(
					$container->get( Renderer::class ),
					$container->get( Personalizer::class ),
				);
			}
		);
		$container->set(
			Email_Api_Controller::class,
			function ( $container ) {
				return new Email_Api_Controller(
					$container->get( Personalization_Tags_Registry::class ),
				);
			}
		);
		$container->set(
			Site_Style_Sync_Controller::class,
			function () {
				return new Site_Style_Sync_Controller();
			}
		);
		$container->set(
			Dependency_Check::class,
			function () {
				return new Dependency_Check();
			}
		);
		$container->set(
			Email_Editor::class,
			function ( $container ) {
				return new Email_Editor(
					$container->get( Email_Api_Controller::class ),
					$container->get( Templates::class ),
					$container->get( Patterns::class ),
					$container->get( Send_Preview_Email::class ),
					$container->get( Personalization_Tags_Registry::class ),
					$container->get( Email_Editor_Logger::class ),
					$container->get( Assets_Manager::class )
				);
			}
		);
		$this->di_container = $container;
	}

	/**
	 * Replace the global styles and scripts registries with fresh ones.
	 *
	 * Enqueue state is global and WP_UnitTestCase does not reset it. Call from setUp()
	 * in tests that enqueue assets, and restoreEnqueueRegistries() from tearDown().
	 */
	protected function swapEnqueueRegistries(): void {
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate enqueue state per test, as core's own script and style tests do.
		$this->original_enqueue_registries = array(
			'styles'  => $GLOBALS['wp_styles'] ?? null,
			'scripts' => $GLOBALS['wp_scripts'] ?? null,
		);

		$GLOBALS['wp_styles']  = new \WP_Styles();
		$GLOBALS['wp_scripts'] = new \WP_Scripts();
		// phpcs:enable
	}

	/**
	 * Restore the registries replaced by swapEnqueueRegistries().
	 */
	protected function restoreEnqueueRegistries(): void {
		if ( null === $this->original_enqueue_registries ) {
			return;
		}
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the registries swapped in swapEnqueueRegistries().
		$GLOBALS['wp_styles']  = $this->original_enqueue_registries['styles'];
		$GLOBALS['wp_scripts'] = $this->original_enqueue_registries['scripts'];
		// phpcs:enable
		$this->original_enqueue_registries = null;
	}

	/**
	 * Create a site on the network.
	 *
	 * @return int Site ID.
	 */
	protected function createSite(): int {
		$site_id = self::factory()->blog->create();
		$this->assertIsInt( $site_id );
		return $site_id;
	}

	/**
	 * Fill core's cache of the current site's global styles, as rendering a page or an email does.
	 *
	 * After core clears its cache, its first read doesn't record the registered blocks, so the next read rebuilds once. After two reads the cache stays.
	 */
	protected function fillCoreUserDataCache(): void {
		WP_Theme_JSON_Resolver::get_user_data();
		WP_Theme_JSON_Resolver::get_user_data();
	}

	/**
	 * Save the email styles (the email editor's Styles panel) on the current site.
	 *
	 * @param array $styles Theme.json styles.
	 */
	protected function saveEmailStyles( array $styles ): void {
		$this->insertGlobalStylesPost( 'wp-global-styles-woocommerce-email', $styles );
	}

	/**
	 * Save the active theme's global styles (the Site Editor's Styles panel) on the current site.
	 *
	 * @param array $styles Theme.json styles.
	 */
	protected function saveSiteStyles( array $styles ): void {
		$post_id = $this->insertGlobalStylesPost( 'wp-global-styles-' . rawurlencode( get_stylesheet() ), $styles );
		// Core looks the post up by this term, and wp_insert_post() only sets it for users who can assign terms.
		wp_set_object_terms( $post_id, get_stylesheet(), 'wp_theme' );
	}

	/**
	 * Insert a global styles post on the current site.
	 *
	 * @param string $post_name Post name.
	 * @param array  $styles Theme.json styles.
	 * @return int Post ID.
	 */
	private function insertGlobalStylesPost( string $post_name, array $styles ): int {
		$post_id = wp_insert_post(
			array(
				'post_name'    => $post_name,
				'post_type'    => 'wp_global_styles',
				'post_status'  => 'publish',
				'post_content' => (string) wp_json_encode(
					array(
						'version'                     => 3,
						'isGlobalStylesUserThemeJSON' => true,
						'styles'                      => $styles,
					)
				),
			)
		);
		$this->assertIsInt( $post_id );
		return $post_id;
	}
}
