<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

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
		foreach ( array( 'js', 'jsx', 'ts', 'tsx' ) as $extension ) {
			$files = array_merge( $files, (array) glob( self::CLIENT_DIR . $folder . '/*.' . $extension ) );
		}
		if ( empty( $files ) ) {
			$this->markTestSkipped( 'The source code of the admin client is not available.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local files.
		return implode( "\n", array_map( 'file_get_contents', $files ) );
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
			$this->assertStringContainsString( $class_name, $sources );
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
			$this->assertStringContainsString( $class_name, $sources );
		}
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
}
