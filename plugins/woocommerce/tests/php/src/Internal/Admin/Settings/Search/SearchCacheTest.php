<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Admin\Settings\Search\SearchProviderRegistry;
use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchCache;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchOptions;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchProviderEntries;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsApiCrawler;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsPagesCrawler;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearch;
use WC_Unit_Test_Case;

/**
 * Tests for the cache of the settings search, through the search service: each SettingsSearch instance
 * plays the part of a new request.
 */
class SearchCacheTest extends WC_Unit_Test_Case {

	/**
	 * How many times each provider was called, by provider id.
	 *
	 * @var array<string, int>
	 */
	private array $calls = array();

	/**
	 * How many times the settings pages were crawled.
	 *
	 * @var int
	 */
	private int $crawls = 0;

	/**
	 * The cache key that the "keyed" provider gives.
	 *
	 * @var string
	 */
	private string $cache_key = 'v1';

	/**
	 * The title of the row that the "plain" provider gives directly.
	 *
	 * @var string
	 */
	private string $plain_title = 'Mr. Fusion';

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		// The payment extensions suggested in the Payments screen come with promotions that are fetched from WooCommerce.com.
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				return false === strpos( (string) $url, '/wcpay/incentives' ) ? $response : new \WP_Error( 'no_network', 'No network in tests.' );
			},
			10,
			3
		);

		update_option( 'woocommerce_feature_settings_search_enabled', 'yes' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		add_action(
			'woocommerce_settings_search_register_providers',
			function ( $registry ) {
				$registry->register( 'keyed', $this->get_provider( 'keyed', 'Flux capacitor' ), array( 'cache_key' => $this->cache_key ) );
				$registry->register( 'keyless', $this->get_provider( 'keyless', 'Hoverboard' ) );
				$registry->register(
					'plain',
					array(
						array(
							'id'    => 'mr_fusion',
							'tab'   => 'advanced',
							'title' => $this->plain_title,
						),
					)
				);
				$registry->register(
					'failing',
					function () {
						$this->calls['failing'] = ( $this->calls['failing'] ?? 0 ) + 1;
						throw new \RuntimeException( 'Out of plutonium.' );
					}
				);
			}
		);
	}

	/**
	 * Get a provider callback that counts its calls and returns one row.
	 *
	 * @param string $id    The provider id.
	 * @param string $title The title of the row.
	 * @return callable
	 */
	private function get_provider( string $id, string $title ): callable {
		return function () use ( $id, $title ): array {
			$this->calls[ $id ] = ( $this->calls[ $id ] ?? 0 ) + 1;
			return array(
				array(
					'id'    => $id . '_row',
					'tab'   => 'advanced',
					'title' => $title,
				),
			);
		};
	}

	/**
	 * Create a search service, as a new request would.
	 *
	 * @return SettingsSearch
	 */
	private function create_search(): SettingsSearch {
		$crawls = &$this->crawls;
		$pages  = new class( $crawls ) extends SettingsPagesCrawler {
			/**
			 * Where to count the crawls.
			 *
			 * @var int
			 */
			private int $crawls;

			/**
			 * Keep where to count the crawls.
			 *
			 * @param int $crawls Where to count the crawls.
			 */
			public function __construct( int &$crawls ) {
				$this->crawls = &$crawls;
			}

			/**
			 * Count and crawl.
			 *
			 * @param array $tabs Tabs of the settings screen.
			 * @return array[]
			 */
			public function crawl( array $tabs ): array {
				++$this->crawls;
				return parent::crawl( $tabs );
			}
		};

		$cache    = new SearchCache();
		$registry = new SearchProviderRegistry();
		$registry->init( new SearchOptions() );
		$providers = new SearchProviderEntries();
		$providers->init( $cache, $registry );
		$search = new SettingsSearch();
		$search->init( $pages, new SettingsApiCrawler(), $providers, $cache );

		return $search;
	}

	/**
	 * Get the titles of the entries of a search service.
	 *
	 * @param SettingsSearch $search The search service.
	 * @return string[]
	 */
	private function get_titles( SettingsSearch $search ): array {
		return array_column( $search->get_entries(), 'title' );
	}

	/**
	 * @testdox Should reuse the collected settings screens and provider rows in later requests.
	 */
	public function test_reuses_what_was_collected(): void {
		$first  = $this->get_titles( $this->create_search() );
		$second = $this->get_titles( $this->create_search() );

		$this->assertSame( $first, $second );
		$this->assertContains( 'Flux capacitor', $second );
		$this->assertContains( 'Hoverboard', $second );
		$this->assertContains( 'Lost password', $second );
		$this->assertSame( 1, $this->crawls );
		$this->assertSame( 1, $this->calls['keyed'] );
		$this->assertSame( 1, $this->calls['keyless'] );
	}

	/**
	 * @testdox Should store the items compressed, and read them back as they were.
	 */
	public function test_compressed_items(): void {
		if ( ! function_exists( 'gzcompress' ) ) {
			$this->markTestSkipped( 'zlib is not available, and items are then stored uncompressed.' );
		}

		$cache = new SearchCache();
		$data  = array(
			'entries' => array_fill(
				0,
				200,
				array(
					'title'    => 'Flux capacitor',
					'keywords' => array( 'DeLorean', 'ñandú' ),
				)
			),
		);

		$cache->set( 'test', 'v1', $data, HOUR_IN_SECONDS );

		$stored = array_values(
			array_filter(
				$this->get_stored_transients(),
				fn( $item ) => is_array( $item ) && isset( $item['compressed'] )
			)
		);
		$this->assertCount( 1, $stored );
		$this->assertArrayNotHasKey( 'data', $stored[0] );
		$this->assertLessThan( strlen( serialize( $data ) ) / 4, strlen( $stored[0]['compressed'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$this->assertSame( $data, $cache->get( 'test', 'v1' ) );
		$this->assertNull( $cache->get( 'test', 'v2' ) );
	}

	/**
	 * Get the values of the transients of the settings search.
	 *
	 * @return array
	 */
	private function get_stored_transients(): array {
		global $wpdb;
		$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_wc\\_settings\\_search\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$transients = array();
		foreach ( $names as $name ) {
			$transient                = substr( $name, strlen( '_transient_' ) );
			$transients[ $transient ] = get_transient( $transient );
		}

		return $transients;
	}

	/**
	 * @testdox Should treat a stored item that can't be uncompressed, or that holds an object, as not stored.
	 * @testWith ["not base64 !"]
	 *           ["bm90IGNvbXByZXNzZWQ="]
	 *           ["object"]
	 *
	 * @param string $compressed What to store instead of the compressed data; "object" stores a compressed object.
	 */
	public function test_unusable_items( string $compressed ): void {
		$cache = new SearchCache();
		$cache->set( 'test', 'v1', array( 'title' => 'Flux capacitor' ), HOUR_IN_SECONDS );
		$name = (string) array_key_first( $this->get_stored_transients() );
		if ( 'object' === $compressed ) {
			if ( ! function_exists( 'gzcompress' ) ) {
				$this->markTestSkipped( 'zlib is not available, so a compressed object can\'t be stored.' );
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$compressed = base64_encode( (string) gzcompress( serialize( new \stdClass() ) ) );
		}

		set_transient(
			$name,
			array(
				'key'        => 'v1',
				'compressed' => $compressed,
			)
		);

		$this->assertNull( $cache->get( 'test', 'v1' ) );
	}

	/**
	 * @testdox Should say that an item is stored only while the item itself is there with the same key.
	 */
	public function test_has(): void {
		$cache = new SearchCache();
		$cache->set( 'test', 'v1', array( 'title' => 'Flux capacitor' ), HOUR_IN_SECONDS );

		$this->assertTrue( $cache->has( 'test', 'v1' ) );
		$this->assertFalse( $cache->has( 'test', 'v2' ) );

		delete_transient( (string) array_key_first( $this->get_stored_transients() ) );
		$this->assertFalse( $cache->has( 'test', 'v1' ) );
	}

	/**
	 * @testdox Should let only one request take a lock until it's released or it expires.
	 */
	public function test_lock(): void {
		$cache = new SearchCache();

		$this->assertTrue( $cache->lock( 'test', MINUTE_IN_SECONDS ) );
		$this->assertFalse( $cache->lock( 'test', MINUTE_IN_SECONDS ) );
		$cache->unlock( 'test' );
		$this->assertTrue( $cache->lock( 'test', -1 ) );
		$this->assertTrue( $cache->lock( 'test', MINUTE_IN_SECONDS ), 'An expired lock can be taken' );
	}

	/**
	 * @testdox Should use the rows given directly to register() in every request.
	 */
	public function test_rows_given_directly(): void {
		$this->assertContains( 'Mr. Fusion', $this->get_titles( $this->create_search() ) );

		$this->plain_title = 'Mr. Fusion II';
		$titles            = $this->get_titles( $this->create_search() );

		$this->assertContains( 'Mr. Fusion II', $titles );
		$this->assertNotContains( 'Mr. Fusion', $titles );
	}

	/**
	 * @testdox Should call a provider again when its cache key changes, and only that provider.
	 */
	public function test_cache_key_change(): void {
		$this->create_search()->get_entries();

		$this->cache_key = 'v2';
		$this->create_search()->get_entries();

		$this->assertSame( 2, $this->calls['keyed'] );
		$this->assertSame( 1, $this->calls['keyless'] );
		$this->assertSame( 1, $this->crawls );
	}

	/**
	 * @testdox Should collect everything again after the settings are saved, and the providers with it.
	 */
	public function test_settings_saved(): void {
		$this->create_search()->get_entries();

		do_action( 'woocommerce_settings_saved' );
		$this->create_search()->get_entries();

		$this->assertSame( 2, $this->crawls );
		$this->assertSame( 2, $this->calls['keyed'] );
		$this->assertSame( 2, $this->calls['keyless'] );
	}

	/**
	 * @testdox Should collect everything again when taxes or shipping are turned on or off without saving a settings screen.
	 */
	public function test_tab_options_changed_elsewhere(): void {
		update_option( 'woocommerce_calc_taxes', 'no' );
		$this->create_search()->get_entries();

		update_option( 'woocommerce_calc_taxes', 'yes' );
		$titles = $this->get_titles( $this->create_search() );
		update_option( 'woocommerce_ship_to_countries', 'disabled' );
		$this->create_search()->get_entries();

		$this->assertContains( 'Tax', $titles );
		$this->assertSame( 3, $this->crawls );
	}

	/**
	 * @testdox Should collect everything again when a feature is switched on or off, however that's done.
	 */
	public function test_feature_switched(): void {
		$this->create_search()->get_entries();

		update_option( 'woocommerce_feature_point_of_sale_enabled', 'yes' === get_option( 'woocommerce_feature_point_of_sale_enabled' ) ? 'no' : 'yes' );
		$this->create_search()->get_entries();

		$this->assertSame( 2, $this->crawls );
	}

	/**
	 * @testdox Should make the stored settings out of date when the search is switched on for the first time.
	 */
	public function test_search_switched_on_for_the_first_time(): void {
		delete_option( 'woocommerce_feature_settings_search_enabled' );
		$generation = get_option( SearchCache::GENERATION_OPTION );

		add_option( 'woocommerce_feature_settings_search_enabled', 'yes' );

		$this->assertNotSame( $generation, get_option( SearchCache::GENERATION_OPTION ) );
	}

	/**
	 * @testdox Should keep separate collected settings for each language, and use each one again.
	 */
	public function test_other_languages(): void {
		$this->create_search()->get_entries();

		$locale = 'fr_FR';
		add_filter(
			'determine_locale',
			function ( $current ) use ( &$locale ) {
				return is_locale_switched() ? $current : $locale;
			},
			5
		);
		$this->create_search()->get_entries();
		$french = $this->crawls;
		$locale = 'en_US';
		$this->create_search()->get_entries();

		// The collection in French also goes through the settings in English, for the English keywords.
		$this->assertSame( 3, $french );
		$this->assertSame( 3, $this->crawls );
	}

	/**
	 * @testdox Should collect everything again when the WooCommerce version, the active plugins or the theme change, or after an update.
	 * @testWith ["version"]
	 *           ["plugins"]
	 *           ["theme"]
	 *           ["update"]
	 *
	 * @param string $change What changes.
	 */
	public function test_store_changes( string $change ): void {
		$this->create_search()->get_entries();

		try {
			switch ( $change ) {
				case 'version':
					Constants::set_constant( 'WC_VERSION', '99.0.0' );
					break;
				case 'plugins':
					update_option( 'active_plugins', array_merge( (array) get_option( 'active_plugins', array() ), array( 'flux-capacitor/flux-capacitor.php' ) ) );
					break;
				case 'theme':
					add_filter(
						'stylesheet',
						function () {
							return 'delorean';
						}
					);
					break;
				case 'update':
					// Fired for real, it would also run the callbacks of others, which expect a real upgrader.
					$cache = new SearchCache();
					$this->assertNotFalse( has_action( 'upgrader_process_complete', array( $cache, 'handle_upgrader_process_complete' ) ) );
					$cache->handle_upgrader_process_complete();
					break;
			}
			$this->create_search()->get_entries();
		} finally {
			Constants::clear_single_constant( 'WC_VERSION' );
		}

		$this->assertSame( 2, $this->crawls );
	}

	/**
	 * @testdox Should collect everything again when a tax class is added without saving a settings screen.
	 */
	public function test_tax_class_added(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->create_search()->get_entries();

		\WC_Tax::create_tax_class( 'Flux capacitors' );
		$titles = $this->get_titles( $this->create_search() );

		$this->assertSame( 2, $this->crawls );
		$this->assertContains( 'Flux capacitors rates', $titles );
	}

	/**
	 * @testdox Should keep separate collected settings for users with a capability of their own.
	 */
	public function test_individual_capabilities(): void {
		$this->create_search()->get_entries();

		$user = $this->factory->user->create_and_get( array( 'role' => 'administrator' ) );
		$user->add_cap( 'pilot_time_machines' );
		wp_set_current_user( $user->ID );
		$this->create_search()->get_entries();

		$this->assertSame( 2, $this->crawls );
	}

	/**
	 * @testdox Should keep the rows of each cache key of a provider, so that users who need different keys don't replace each other's.
	 */
	public function test_rows_kept_per_cache_key(): void {
		foreach ( array( 'ES', 'FR', 'ES', 'FR' ) as $country ) {
			$this->cache_key = $country;
			$this->create_search()->get_entries();
		}

		$this->assertSame( 2, $this->calls['keyed'] );
	}

	/**
	 * @testdox Should not collect for other requests while another request is collecting.
	 */
	public function test_collection_lock(): void {
		set_current_screen( 'woocommerce_page_wc-settings' );
		try {
			( new SearchCache() )->lock( 'settings-admin', MINUTE_IN_SECONDS );
			$locked = $this->create_search()->collect_for_other_requests();
			( new SearchCache() )->unlock( 'settings-admin' );
			$unlocked = $this->create_search()->collect_for_other_requests();
		} finally {
			set_current_screen( 'front' );
		}

		$this->assertFalse( $locked );
		$this->assertTrue( $unlocked );
		$this->assertSame( 1, $this->crawls );
		$this->assertSame( 1, $this->calls['keyed'], 'The rows of the providers are collected too' );
	}

	/**
	 * @testdox Should keep separate collected settings for users with other roles.
	 */
	public function test_other_roles(): void {
		$this->create_search()->get_entries();

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->create_search()->get_entries();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->create_search()->get_entries();

		$this->assertSame( 2, $this->crawls );
	}

	/**
	 * Add a section to the Advanced tab only in admin screens, as some plugins do.
	 */
	private function add_admin_only_section(): void {
		add_filter(
			'woocommerce_get_sections_advanced',
			function ( $sections ) {
				if ( is_admin() ) {
					$sections['time_circuits'] = 'Time circuits';
				}
				return $sections;
			}
		);
	}

	/**
	 * Run code as in an admin screen.
	 *
	 * @param callable $callback The code.
	 */
	private function in_admin_screen( callable $callback ): void {
		set_current_screen( 'woocommerce_page_wc-settings' );
		try {
			$callback();
		} finally {
			set_current_screen( 'front' );
		}
	}

	/**
	 * @testdox Should use in other requests what an admin screen collected, which can include more.
	 */
	public function test_other_requests_use_the_admin_collection(): void {
		$this->add_admin_only_section();

		$before = $this->get_titles( $this->create_search() );
		$this->in_admin_screen(
			function () {
				$this->create_search()->get_entries();
			}
		);
		$after = $this->get_titles( $this->create_search() );

		$this->assertNotContains( 'Time circuits', $before );
		$this->assertContains( 'Time circuits', $after );
		$this->assertSame( 2, $this->crawls );
	}

	/**
	 * @testdox Should collect the settings for other requests in an admin screen only when they are not stored yet.
	 */
	public function test_collect_for_other_requests(): void {
		$this->add_admin_only_section();

		$this->in_admin_screen(
			function () {
				$this->create_search()->collect_for_other_requests();
				$this->create_search()->collect_for_other_requests();
			}
		);
		$this->create_search()->collect_for_other_requests();
		$titles = $this->get_titles( $this->create_search() );

		$this->assertSame( 1, $this->crawls );
		$this->assertContains( 'Time circuits', $titles );
	}

	/**
	 * @testdox Should not let other requests replace what an admin screen collected.
	 */
	public function test_admin_screens_ignore_other_collections(): void {
		$this->add_admin_only_section();

		$this->create_search()->get_entries();
		$titles = array();
		$this->in_admin_screen(
			function () use ( &$titles ) {
				$titles = $this->get_titles( $this->create_search() );
			}
		);

		$this->assertContains( 'Time circuits', $titles );
		$this->assertSame( 2, $this->crawls );
	}

	/**
	 * @testdox Should log a provider that fails and not call it again for a while.
	 */
	public function test_failing_provider(): void {
		$logged = array();
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message ) use ( &$logged ) {
				$logged[] = $message;
				return null;
			}
		);

		$titles = $this->get_titles( $this->create_search() );
		$this->create_search()->get_entries();

		$this->assertContains( 'Flux capacitor', $titles );
		$this->assertSame( 1, $this->calls['failing'] );
		// The message goes through the filter once for each log handler.
		$about_provider = array_values(
			array_unique(
				array_filter(
					$logged,
					function ( $message ) {
						return str_contains( (string) $message, '"failing"' );
					}
				)
			)
		);
		$this->assertCount( 1, $about_provider );
		$this->assertStringContainsString( 'RuntimeException: Out of plutonium.', $about_provider[0] );
	}

	/**
	 * @testdox Should not make the collected settings out of date when the settings are saved while the search is disabled.
	 */
	public function test_settings_saved_while_disabled(): void {
		$generation = get_option( SearchCache::GENERATION_OPTION );
		update_option( 'woocommerce_feature_settings_search_enabled', 'no' );
		$after_disabling = get_option( SearchCache::GENERATION_OPTION );

		do_action( 'woocommerce_settings_saved' );

		$this->assertNotSame( $generation, $after_disabling, 'Changing the feature makes them out of date' );
		$this->assertSame( $after_disabling, get_option( SearchCache::GENERATION_OPTION ) );
	}
}
