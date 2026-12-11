<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Admin\Settings\Search\SearchProviderRegistry;
use Automattic\WooCommerce\Internal\Admin\Settings\Payments;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\CoreSearchProviders;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchEntries;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchOptions;
use WC_Unit_Test_Case;

/**
 * Tests for the CoreSearchProviders class.
 *
 * The providers describe screens that are drawn by scripts, with copies of class names and routes
 * from those scripts. These tests fail when a script stops having one of them.
 */
class CoreSearchProvidersTest extends WC_Unit_Test_Case {

	private const CLIENT_DIR = WC_ABSPATH . 'client/admin/client/';

	/**
	 * The System Under Test.
	 *
	 * @var CoreSearchProviders
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		// The suggested payment extensions are data, not copies of what the scripts have.
		update_option( SearchOptions::NETWORK_OPTION, 'no' );

		$this->sut = new CoreSearchProviders();
		$this->sut->init( new SearchOptions() );
	}

	/**
	 * Get the source code of the scripts in a folder of the admin client, as one string.
	 *
	 * @param string $folder The folder, relative to the admin client.
	 * @return string
	 */
	private function get_sources( string $folder ): string {
		$files = array();
		if ( is_dir( self::CLIENT_DIR . $folder ) ) {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::CLIENT_DIR . $folder, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				$path = wp_normalize_path( $file->getPathname() );
				if ( preg_match( '/\.(js|jsx|ts|tsx)$/', $path ) && ! preg_match( '#/(test|__tests__)/|\.test\.#', $path ) ) {
					$files[] = $path;
				}
			}
		}
		if ( empty( $files ) ) {
			$this->markTestSkipped( 'The source code of the admin client is not available.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local files.
		return implode( "\n", array_map( 'file_get_contents', $files ) );
	}

	/**
	 * Descriptions written for the search, which the screens don't show: they say what is in a part of a screen.
	 */
	private const DESCRIPTIONS_FOR_SEARCH = array(
		'Enable, set up and reorder the payment methods that customers can use at checkout.',
		'Direct bank transfer, check payments and cash on delivery.',
		'Other payment extensions that are available for your business location.',
	);

	/**
	 * Assert that the texts of some provider rows are in the scripts of their screen, as whole strings.
	 *
	 * @param array[] $rows    The rows.
	 * @param string  $sources The source code of the scripts.
	 */
	private function assert_texts_exist( array $rows, string $sources ): void {
		$texts = array();
		foreach ( $rows as $row ) {
			foreach ( array( 'title', 'group', 'section_label', 'description' ) as $field ) {
				$text = $row[ $field ] ?? '';
				if ( '' !== $text && ! in_array( $text, self::DESCRIPTIONS_FOR_SEARCH, true ) ) {
					$texts[] = $text;
				}
			}
		}

		$this->assertNotEmpty( $texts );
		foreach ( array_unique( $texts ) as $text ) {
			$this->assertTrue(
				str_contains( $sources, "'" . str_replace( "'", "\\'", $text ) . "'" ) || str_contains( $sources, '"' . $text . '"' ),
				sprintf( 'The text "%s" is not in the scripts of its screen: update CoreSearchProviders, or DESCRIPTIONS_FOR_SEARCH if it is written for the search.', $text )
			);
		}
	}

	/**
	 * Get the class names used in the selectors of some provider rows, without the ones of WordPress components.
	 *
	 * @param array[] $rows The rows.
	 * @return string[]
	 */
	private function get_class_names( array $rows ): array {
		preg_match_all( '/\.([a-z][a-z0-9_-]*)/', implode( ' ', array_column( $rows, 'selector' ) ), $matches );

		return array_values(
			array_filter(
				array_unique( $matches[1] ),
				function ( string $name ): bool {
					return 0 !== strpos( $name, 'components-' );
				}
			)
		);
	}

	/**
	 * @testdox Should point to class names that the script of the Payments screen has.
	 */
	public function test_payments_selectors_exist(): void {
		$sources     = $this->get_sources( 'settings-payments' );
		$class_names = $this->get_class_names( $this->sut->get_payments_rows() );

		$this->assertNotEmpty( $class_names );
		foreach ( $class_names as $class_name ) {
			$this->assertMatchesRegularExpression( '/(?<![\\w-])' . preg_quote( $class_name, '/' ) . '(?![\\w-])/', $sources, "The class name $class_name is not in the scripts of its screen." );
		}
	}

	/**
	 * @testdox Should point to class names that the script of the Site visibility screen has.
	 */
	public function test_site_visibility_selectors_exist(): void {
		$sources     = $this->get_sources( 'launch-your-store/settings' );
		$class_names = $this->get_class_names( $this->sut->get_site_visibility_rows() );

		$this->assertNotEmpty( $class_names );
		foreach ( $class_names as $class_name ) {
			$this->assertMatchesRegularExpression( '/(?<![\\w-])' . preg_quote( $class_name, '/' ) . '(?![\\w-])/', $sources, "The class name $class_name is not in the scripts of its screen." );
		}
	}

	/**
	 * @testdox Should use the texts that the script of the Payments screen shows.
	 */
	public function test_payments_texts_exist(): void {
		$this->assert_texts_exist( $this->sut->get_payments_rows(), $this->get_sources( 'settings-payments' ) );
	}

	/**
	 * @testdox Should use the texts that the script of the Site visibility screen shows.
	 */
	public function test_site_visibility_texts_exist(): void {
		$this->assert_texts_exist( $this->sut->get_site_visibility_rows(), $this->get_sources( 'launch-your-store/settings' ) );
	}

	/**
	 * @testdox Should link the offline payment screens by routes that the script of the Payments screen has.
	 */
	public function test_payments_routes_exist(): void {
		$sources = $this->get_sources( 'settings-payments' );

		foreach ( array( 'offline', 'bacs', 'cheque', 'cod' ) as $section ) {
			parse_str( (string) wp_parse_url( SearchEntries::get_url( 'checkout', $section ), PHP_URL_QUERY ), $args );

			$this->assertArrayHasKey( 'path', $args );
			$this->assertStringContainsString( 'path="' . $args['path'] . '"', $sources );
		}
	}

	/**
	 * @testdox Should give the Payments provider another cache key when the user hides a suggested payment extension.
	 */
	public function test_payments_cache_key_follows_hidden_suggestions(): void {
		update_option( SearchOptions::NETWORK_OPTION, 'yes' );
		$user = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$get_key = function (): string {
			$registry = new SearchProviderRegistry();
			$registry->init( new SearchOptions() );
			$this->sut->handle_woocommerce_settings_search_register_providers( $registry );
			return (string) $registry->get_providers()['woocommerce-payments-settings']['cache_key'];
		};

		$before = $get_key();
		$this->assertSame( $before, $get_key(), 'The key is the same while nothing changes' );
		update_user_meta( $user, Payments::PAYMENTS_NOX_PROFILE_KEY, array( 'hidden_suggestions' => array( array( 'id' => 'paypal_full_stack' ) ) ) );
		$after = $get_key();

		$this->assertNotSame( $before, $after );
	}
}
