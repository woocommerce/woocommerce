<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchEntries;
use WC_Unit_Test_Case;

/**
 * Tests for the SearchEntries class.
 */
class SearchEntriesTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Should say which plugin, theme or must-use plugin a file belongs to, and treat WooCommerce and WordPress as core.
	 */
	public function test_get_source_of_file(): void {
		$this->assertSame( 'flux-capacitor', SearchEntries::get_source_of_file( WP_PLUGIN_DIR . '/flux-capacitor/src/Settings.php' ) );
		$this->assertSame( 'core', SearchEntries::get_source_of_file( WC_ABSPATH . 'includes/admin/settings/class-wc-settings-general.php' ) );
		$this->assertSame( 'theme:storefront', SearchEntries::get_source_of_file( get_theme_root() . '/storefront/functions.php' ) );
		$this->assertSame( 'mu-plugin:time-machine.php', SearchEntries::get_source_of_file( WPMU_PLUGIN_DIR . '/time-machine.php' ) );
		$this->assertSame( 'core', SearchEntries::get_source_of_file( ABSPATH . 'wp-includes/functions.php' ) );
		$this->assertSame( 'core', SearchEntries::get_source_of_file( '' ) );
	}

	/**
	 * @testdox Should give the name of the plugin or theme that entries come from, or its directory when it can't be found.
	 */
	public function test_source_name(): void {
		$plugins = get_plugins();
		$file    = (string) array_key_first( array_filter( $plugins, fn( $file ) => '.' !== dirname( $file ), ARRAY_FILTER_USE_KEY ) );
		$theme   = wp_get_theme();

		$this->assertSame( '', SearchEntries::get_source_name( 'core' ) );
		$this->assertSame( 'no-such-plugin', SearchEntries::get_source_name( 'no-such-plugin' ) );
		$this->assertSame( $plugins[ $file ]['Name'], SearchEntries::get_source_name( dirname( $file ) ) );
		$this->assertSame( $theme->get( 'Name' ), SearchEntries::get_source_name( 'theme:' . $theme->get_stylesheet() ) );
		$this->assertSame( 'time-machine.php', SearchEntries::get_source_name( 'mu-plugin:time-machine.php' ) );
		$this->assertArrayNotHasKey( 'source_name', SearchEntries::create( array() ), 'The name is only looked up for results' );
	}
}
