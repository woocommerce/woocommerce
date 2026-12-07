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
	 * @testdox Should say which plugin a file belongs to, and treat WooCommerce and anything that is not a plugin as core.
	 */
	public function test_get_source_of_file(): void {
		$this->assertSame( 'flux-capacitor', SearchEntries::get_source_of_file( WP_PLUGIN_DIR . '/flux-capacitor/src/Settings.php' ) );
		$this->assertSame( 'core', SearchEntries::get_source_of_file( WC_ABSPATH . 'includes/admin/settings/class-wc-settings-general.php' ) );
		$this->assertSame( 'core', SearchEntries::get_source_of_file( get_theme_root() . '/storefront/functions.php' ) );
		$this->assertSame( 'core', SearchEntries::get_source_of_file( '' ) );
	}

	/**
	 * @testdox Should give each entry the name of its plugin, or its directory when the plugin can't be found.
	 */
	public function test_source_name(): void {
		$plugins = get_plugins();
		$file    = (string) array_key_first( array_filter( $plugins, fn( $file ) => '.' !== dirname( $file ), ARRAY_FILTER_USE_KEY ) );

		$this->assertSame( '', SearchEntries::create( array() )['source_name'] );
		$this->assertSame( 'no-such-plugin', SearchEntries::create( array( 'source' => 'no-such-plugin' ) )['source_name'] );
		$this->assertSame( $plugins[ $file ]['Name'], SearchEntries::create( array( 'source' => dirname( $file ) ) )['source_name'] );
	}
}
