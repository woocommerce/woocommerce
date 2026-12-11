<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Admin\Settings\Search\SearchProviderRegistry;
use Automattic\WooCommerce\Enums\SettingsSearchHighlights;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchCache;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchOptions;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchProviderEntries;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsApiCrawler;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsPagesCrawler;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearch;
use WC_Unit_Test_Case;

/**
 * Tests for the SettingsSearch class, run against the real settings pages.
 */
class SettingsSearchTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var SettingsSearch
	 */
	private $sut;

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

		$this->sut = $this->create_sut();
	}

	/**
	 * Create a search service that doesn't share collected entries with other tests.
	 *
	 * @return SettingsSearch
	 */
	private function create_sut(): SettingsSearch {
		$registry = new SearchProviderRegistry();
		$cache    = new SearchCache();
		$registry->init( new SearchOptions() );
		$providers = new SearchProviderEntries();
		$providers->init( $cache, $registry );

		$sut = new SettingsSearch();
		$sut->init( new SettingsPagesCrawler(), new SettingsApiCrawler(), $providers, $cache );
		return $sut;
	}

	/**
	 * Get the breadcrumbs of some results, each as a string.
	 *
	 * @param array $results Results as returned by SettingsSearch::search().
	 * @return string[]
	 */
	private function get_paths( array $results ): array {
		return array_map(
			function ( array $result ): string {
				return implode( ' > ', array_column( $result['breadcrumb'], 'label' ) );
			},
			$results
		);
	}

	/**
	 * @testdox Should find a setting with its full path and a link that points to it.
	 */
	public function test_finds_a_setting_with_its_path(): void {
		$found = $this->sut->search( 'lost password', array( 'highlights' => SettingsSearchHighlights::UTF16_CODE_UNITS ) );

		// Found by its path and not by position: other settings can come to mention the same words.
		$paths = $this->get_paths( $found['results'] );
		$this->assertContains( 'Advanced > Page setup > Account endpoints > Lost password', $paths );
		$result = $found['results'][ array_search( 'Advanced > Page setup > Account endpoints > Lost password', $paths, true ) ];
		$this->assertSame( 'setting', $result['kind'] );
		$this->assertStringContainsString( 'page=wc-settings&tab=advanced&wc_settings_highlight=woocommerce_myaccount_lost_password_endpoint', $result['url'] );
		$this->assertSame( array( array( 0, 4 ), array( 5, 8 ) ), $result['highlights']['title'] );
		$this->assertSame( 'advanced', $result['settings_group'] );
		$this->assertSame( 'woocommerce_myaccount_lost_password_endpoint', $result['setting_id'] );
		$this->assertArrayNotHasKey( 'capability', $result );
	}

	/**
	 * @testdox Should return the highlights only when asked for, as a value of the enum or as its string.
	 */
	public function test_highlights_are_optional(): void {
		$find = function ( array $args ): array {
			$found = $this->sut->search( 'lost password', $args );
			$paths = $this->get_paths( $found['results'] );
			return $found['results'][ array_search( 'Advanced > Page setup > Account endpoints > Lost password', $paths, true ) ];
		};

		$this->assertArrayNotHasKey( 'highlights', $find( array() ), 'Not returned by default' );
		$this->assertArrayNotHasKey( 'highlights', $find( array( 'highlights' => SettingsSearchHighlights::NONE ) ) );
		$this->assertArrayNotHasKey( 'highlights', $find( array( 'highlights' => 'nonsense' ) ), 'Unknown values are the default' );
		$this->assertContains( 'title', $find( array() )['matched'], 'The matched fields are always returned' );
		$this->assertSame( array( array( 0, 4 ), array( 5, 8 ) ), $find( array( 'highlights' => SettingsSearchHighlights::CHARACTERS ) )['highlights']['title'] );
		$this->assertSame( array( array( 0, 4 ), array( 5, 8 ) ), $find( array( 'highlights' => 'utf16-code-units' ) )['highlights']['title'] );
	}

	/**
	 * @testdox Should name checkboxes without a title by their text, under the title of their group of checkboxes.
	 */
	public function test_checkbox_groups(): void {
		$found = $this->sut->search( 'backorder notifications' );

		$this->assertContains( 'Products > Inventory > Inventory > Notifications > Enable backorder notifications', $this->get_paths( $found['results'] ) );
	}

	/**
	 * @testdox Should return the tab and the section named like the query, and not what is inside them.
	 */
	public function test_tab_name_search(): void {
		$found = $this->sut->search( 'advanced' );

		$this->assertSame( 'Advanced', $this->get_paths( $found['results'] )[0] );
		$this->assertSame( 'tab', $found['results'][0]['kind'] );
		$this->assertContains( 'Products > Advanced', $this->get_paths( $found['results'] ) );
		foreach ( $found['results'] as $result ) {
			$this->assertStringContainsStringIgnoringCase( 'advanced', $result['title'] . ' ' . $result['description'] . ' ' . $result['tip'], 'Being under the Advanced tab is not enough to be a result' );
		}
	}

	/**
	 * @testdox Should find the settings of payment gateways and emails, which are not in the settings arrays.
	 */
	public function test_finds_form_fields_objects(): void {
		$gateway_paths = $this->get_paths( $this->sut->search( 'bank', array( 'per_page' => 100 ) )['results'] );
		$email_paths   = $this->get_paths( $this->sut->search( 'email subject', array( 'per_page' => 100 ) )['results'] );

		$this->assertContains( 'Payments > Direct bank transfer', $gateway_paths );
		$this->assertContains( 'Emails > New order > Subject', $email_paths );
	}

	/**
	 * @testdox Should find a setting by its search keywords.
	 */
	public function test_keywords(): void {
		$found = $this->sut->search( 'vat' );

		$paths = $this->get_paths( $found['results'] );
		$this->assertContains( 'General > Taxes and coupons > Enable taxes', $paths );
		$this->assertSame( array( 'keywords' ), $found['results'][ array_search( 'General > Taxes and coupons > Enable taxes', $paths, true ) ]['matched'] );
	}

	/**
	 * @testdox Should page the results, count them by tab and filter them by tab.
	 */
	public function test_paging_and_tab_filter(): void {
		$all      = $this->sut->search( 'stock', array( 'per_page' => 3 ) );
		$page_two = $this->sut->search(
			'stock',
			array(
				'per_page' => 3,
				'page'     => 2,
			)
		);
		$filtered = $this->sut->search( 'stock', array( 'tab' => 'email' ) );

		$this->assertCount( 3, $all['results'] );
		$this->assertSame( (int) ceil( $all['total'] / 3 ), $all['total_pages'] );
		$this->assertSame( $all['total'], array_sum( array_column( $all['tabs'], 'count' ) ) );
		$this->assertContains( 'products', array_column( $all['tabs'], 'id' ) );
		$this->assertEmpty( array_intersect( array_column( $all['results'], 'id' ), array_column( $page_two['results'], 'id' ) ), 'Pages should not overlap' );
		$this->assertSame( array( 'email' ), array_values( array_unique( array_column( $filtered['results'], 'tab' ) ) ) );
		$this->assertSame( $all['tabs'], $filtered['tabs'], 'The counts by tab ignore the tab filter' );
		$this->assertLessThan( $all['total'], $filtered['total'] );
	}

	/**
	 * @testdox Should fall back to words with a typo only when nothing matches, and only if allowed.
	 */
	public function test_fuzzy_fallback(): void {
		$fuzzy  = $this->sut->search( 'curency' );
		$strict = $this->sut->search( 'curency', array( 'fuzzy' => false ) );
		$exact  = $this->sut->search( 'currency' );

		$this->assertTrue( $fuzzy['fuzzy'] );
		$this->assertContains( 'General > Currency options > Currency', $this->get_paths( $fuzzy['results'] ) );
		$this->assertSame( 0, $strict['total'] );
		$this->assertFalse( $exact['fuzzy'] );
	}

	/**
	 * @testdox Should include the entries of registered providers and drop their invalid rows.
	 */
	public function test_providers(): void {
		add_action(
			'woocommerce_settings_search_register_providers',
			function ( $registry ) {
				$registry->register(
					'my-plugin',
					function () {
						return array(
							array(
								'id'          => 'flux_capacitor',
								'tab'         => 'advanced',
								'group'       => 'Time travel',
								'title'       => '<b>Flux capacitor</b>',
								'description' => 'Needs 1.21 gigawatts &amp; a DeLorean',
								'url'         => admin_url( 'admin.php?page=wc-settings&tab=advanced&path=/flux' ),
							),
							array(
								'id'    => 'no_such_tab',
								'tab'   => 'nonexistent',
								'title' => 'Flux in a missing tab',
							),
							'flux as a string',
						);
					}
				);
				$registry->register(
					'broken-plugin',
					function () {
						throw new \RuntimeException( 'Flux failure' );
					}
				);
			}
		);

		$found = $this->create_sut()->search( 'flux' );

		$this->assertSame( array( 'Advanced > Time travel > Flux capacitor' ), $this->get_paths( $found['results'] ) );
		$this->assertSame( 'Needs 1.21 gigawatts & a DeLorean', $found['results'][0]['description'] );
		// The results of a provider come from the plugin that registers it: here, a test of WooCommerce itself.
		$this->assertSame( 'core', $found['results'][0]['source'] );
		$this->assertSame( '', $found['results'][0]['source_name'] );
		$this->assertSame( 'item', $found['results'][0]['kind'] );
		$this->assertStringEndsWith( 'path=/flux', $found['results'][0]['url'] );
	}

	/**
	 * @testdox Should include the core providers for the Payments and Site visibility screens.
	 */
	public function test_core_providers(): void {
		$this->assertContains( 'Site visibility > Coming soon', $this->get_paths( $this->sut->search( 'coming soon' )['results'] ) );
		$this->assertContains( 'Payments > Take offline payments', $this->get_paths( $this->sut->search( 'offline payments' )['results'] ) );
	}

	/**
	 * @testdox Should link the offline payments screens by their route in the Payments screen, not by section.
	 */
	public function test_offline_payments_urls(): void {
		$urls = array_column( $this->sut->search( 'offline payments bank', array( 'per_page' => 100 ) )['results'], 'url', 'title' );
		$urls = $urls + array_column( $this->sut->search( 'offline payments', array( 'per_page' => 100 ) )['results'], 'url', 'title' );

		$this->assertStringContainsString( 'page=wc-settings&tab=checkout&path=%2Foffline&', $urls['Take offline payments'] );
		$this->assertStringContainsString( 'tab=checkout&path=%2Foffline%2Fbacs', $this->sut->search( 'direct bank transfer' )['results'][0]['url'] );
	}

	/**
	 * @testdox Should find the payment extensions that the Payments screen suggests, only for users who can install plugins.
	 */
	public function test_payment_suggestions(): void {
		update_option( 'woocommerce_default_country', 'US:CA' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$as_admin = $this->sut->search( 'stripe' )['results'];
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'shop_manager' ) ) );
		$as_shop_manager = $this->sut->search( 'stripe' )['results'];

		$this->assertContains( 'Payments > More payment options > Stripe', $this->get_paths( $as_admin ) );
		$stripe = array_column( $as_admin, null, 'id' )['_wc_pes_stripe'];
		$this->assertStringContainsString( 'tab=checkout&wc_settings_highlight=_wc_pes_stripe', $stripe['url'] );
		$this->assertArrayNotHasKey( 'selector', $stripe );
		$this->assertNotContains( 'Payments > More payment options > Stripe', $this->get_paths( $as_shop_manager ) );
	}

	/**
	 * @testdox Should not look for suggested payment extensions when network requests are turned off.
	 */
	public function test_payment_suggestions_without_network(): void {
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( SearchOptions::NETWORK_OPTION, 'no' );
		$requests = 0;
		add_filter(
			'pre_http_request',
			function ( $response ) use ( &$requests ) {
				++$requests;
				return $response;
			},
			5
		);
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$found = $this->sut->search( 'stripe' );

		$this->assertSame( 0, $found['total'] );
		$this->assertSame( 0, $requests );
	}

	/**
	 * @testdox Should find every group of a section when the groups have no id, each with a link that locates it.
	 */
	public function test_groups_without_id(): void {
		$lookup   = $this->sut->search( 'lookup table', array( 'kind' => 'group' ) )['results'];
		$matching = $this->sut->search( 'image matching', array( 'kind' => 'group' ) )['results'];

		$this->assertContains( 'Product attributes lookup table', array_column( $lookup, 'title' ) );
		$this->assertContains( 'Product image matching by SKU', array_column( $matching, 'title' ) );
		$this->assertStringContainsString( 'section=advanced&wc_settings_highlight=product-attributes-lookup-table', array_column( $lookup, 'url', 'title' )['Product attributes lookup table'] );
	}

	/**
	 * @testdox Should count the results by kind and filter them by kind, counting generic provider items as settings.
	 */
	public function test_kind_filter(): void {
		$all      = $this->sut->search( 'payments', array( 'per_page' => 100 ) );
		$counts   = array_column( $all['kinds'], 'count', 'id' );
		$settings = $this->sut->search(
			'payments',
			array(
				'per_page' => 100,
				'kind'     => 'setting',
			)
		);
		$tabs     = $this->sut->search( 'payments', array( 'kind' => 'tab' ) );

		$this->assertSame( $all['total'], array_sum( $counts ) );
		$this->assertSame( array( 'Payments' ), array_column( $tabs['results'], 'title' ) );
		$this->assertSame( $counts['setting'], $settings['total'] );
		$this->assertSame( $all['kinds'], $settings['kinds'] );
		$this->assertContains( 'Take offline payments', array_column( $settings['results'], 'title' ) );
		$this->assertSame( array(), array_diff( array_unique( array_column( $settings['results'], 'kind' ) ), array( 'setting', 'item' ) ) );
	}

	/**
	 * @testdox Should hide the entries that need a capability from users who don't have it.
	 */
	public function test_capability_filter(): void {
		add_action(
			'woocommerce_settings_search_register_providers',
			function ( $registry ) {
				$registry->register(
					'my-plugin',
					function () {
						return array(
							array(
								'id'         => 'flux_capacitor',
								'tab'        => 'advanced',
								'title'      => 'Flux capacitor',
								'capability' => 'manage_options',
							),
						);
					}
				);
			}
		);
		$sut = $this->create_sut();

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'shop_manager' ) ) );
		$as_shop_manager = $sut->search( 'flux' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$as_admin = $sut->search( 'flux' );

		$this->assertSame( 0, $as_shop_manager['total'] );
		$this->assertSame( 1, $as_admin['total'] );
	}

	/**
	 * @testdox Should find settings by their English title in a store in another language.
	 */
	public function test_english_titles_in_another_language(): void {
		$this->use_fake_spanish();

		$found = $this->create_sut()->search( 'enable taxes' );

		$by_title = array_column( $found['results'], null, 'title' );
		$this->assertArrayHasKey( 'Habilitar impuestos', $by_title );
		$this->assertContains( 'Enable taxes', $by_title['Habilitar impuestos']['keywords'] );
		$this->assertContains( 'keywords', $by_title['Habilitar impuestos']['matched'] );
		$this->assertSame( 'es_ES', determine_locale(), 'The language is restored after collecting in English' );
	}

	/**
	 * Make the site Spanish, with a stand-in for the translation of a few texts, which the test environment doesn't have.
	 */
	private function use_fake_spanish(): void {
		// Before the filter of the locale switcher, which overrides it while collecting in English.
		add_filter(
			'determine_locale',
			function () {
				return 'es_ES';
			},
			5
		);
		add_filter(
			'gettext',
			function ( $translation, $text, $domain ) {
				$spanish = array(
					'Enable taxes'                  => 'Habilitar impuestos',
					'Product image matching by SKU' => 'Asociación de imágenes de productos por SKU',
				);
				return 'woocommerce' === $domain && 'es_ES' === determine_locale() && isset( $spanish[ $text ] ) ? $spanish[ $text ] : $translation;
			},
			10,
			3
		);
	}

	/**
	 * @testdox Should add the English title also to the groups whose id is made from their title, which changes with the language.
	 */
	public function test_english_titles_of_groups_without_id(): void {
		$this->use_fake_spanish();

		$groups = $this->create_sut()->search( 'image matching', array( 'kind' => 'group' ) )['results'];

		$by_title = array_column( $groups, null, 'title' );
		$this->assertArrayHasKey( 'Asociación de imágenes de productos por SKU', $by_title );
		$this->assertContains( 'Product image matching by SKU', $by_title['Asociación de imágenes de productos por SKU']['keywords'] );
	}

	/**
	 * @testdox Should restore the language and keep the collected settings when collecting them in English fails.
	 */
	public function test_english_collection_fails(): void {
		$this->use_fake_spanish();
		$pages    = new class() extends SettingsPagesCrawler {
			/**
			 * Fail when collecting in English.
			 *
			 * @param array $tabs Tabs of the settings screen.
			 * @return array[]
			 * @throws \RuntimeException When collecting in English.
			 */
			public function crawl( array $tabs ): array {
				if ( 'en_US' === determine_locale() ) {
					throw new \RuntimeException( 'No English today.' );
				}
				return parent::crawl( $tabs );
			}
		};
		$cache    = new SearchCache();
		$registry = new SearchProviderRegistry();
		$registry->init( new SearchOptions() );
		$providers = new SearchProviderEntries();
		$providers->init( $cache, $registry );
		$sut = new SettingsSearch();
		$sut->init( $pages, new SettingsApiCrawler(), $providers, $cache );

		$titles = array_column( $sut->search( 'habilitar impuestos' )['results'], 'title' );

		$this->assertContains( 'Habilitar impuestos', $titles );
		$this->assertSame( 'es_ES', determine_locale() );
	}

	/**
	 * @testdox Should not change the global current tab and section, nor print anything, while collecting.
	 */
	public function test_collecting_has_no_side_effects(): void {
		global $current_tab, $current_section;
		$previous_tab     = $current_tab;
		$previous_section = $current_section;
		$current_tab      = 'my-tab'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		$current_section  = 'my-section'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.

		ob_start();
		try {
			$this->sut->get_entries();
			$output        = ob_get_contents();
			$tab_after     = $current_tab;
			$section_after = $current_section;
		} finally {
			ob_end_clean();
			$current_tab     = $previous_tab; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring.
			$current_section = $previous_section; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring.
		}

		$this->assertSame( '', $output );
		$this->assertSame( 'my-tab', $tab_after );
		$this->assertSame( 'my-section', $section_after );
	}

	/**
	 * @testdox Should return no results, and not fail, for a page far past the last one.
	 */
	public function test_page_past_the_last_one(): void {
		$found = $this->sut->search( 'stock', array( 'page' => PHP_INT_MAX ) );

		$this->assertSame( array(), $found['results'] );
		$this->assertGreaterThan( 0, $found['total'] );
		$this->assertSame( PHP_INT_MAX, $found['page'] );
	}

	/**
	 * @testdox Should collect the settings again in the same request after they are made out of date.
	 */
	public function test_invalidated_in_the_same_request(): void {
		$sut = $this->create_sut();
		$this->assertSame( 0, $sut->search( 'flux capacitor' )['total'] );

		add_filter(
			'woocommerce_get_settings_general',
			function ( $settings ) {
				$settings[] = array(
					'id'    => 'woocommerce_flux_capacitor',
					'title' => 'Flux capacitor',
					'type'  => 'text',
				);
				return $settings;
			}
		);
		$this->assertSame( 0, $sut->search( 'flux capacitor' )['total'], 'What was collected is kept during the request' );
		( new SearchCache() )->invalidate();

		$this->assertSame( 1, $sut->search( 'flux capacitor' )['total'] );
	}

	/**
	 * @testdox Should keep the other shipping methods, leave no output buffer open and try again sooner when a shipping method fails.
	 */
	public function test_broken_shipping_method(): void {
		$broken   = new class() extends \WC_Shipping_Method {
			/**
			 * Set the id and the title.
			 */
			public function __construct() {
				parent::__construct();
				$this->id           = 'broken_drone';
				$this->method_title = 'Broken drone';
			}

			/**
			 * Fail, leaving an output buffer open.
			 *
			 * @throws \RuntimeException Always.
			 */
			public function has_settings() {
				ob_start();
				throw new \RuntimeException( 'The drone crashed.' );
			}
		};
		$healthy  = new class() extends \WC_Shipping_Method {
			/**
			 * Set the id, the title and one setting.
			 */
			public function __construct() {
				parent::__construct();
				$this->id           = 'hoverboard_delivery';
				$this->method_title = 'Hoverboard delivery';
				$this->form_fields  = array(
					'speed' => array(
						'title' => 'Hoverboard speed',
						'type'  => 'text',
					),
				);
			}

			/**
			 * Say that the method has global settings.
			 *
			 * @return bool
			 */
			public function has_settings() {
				return true;
			}
		};
		$cache    = new class() extends SearchCache {
			/**
			 * The expiration of each stored item, by name.
			 *
			 * @var array<string, int>
			 */
			public array $expirations = array();

			/**
			 * Keep the expiration and store the item.
			 *
			 * @param string $name       The name of the item.
			 * @param string $key        The key of the item.
			 * @param array  $data       The data to store.
			 * @param int    $expiration Seconds until the item expires.
			 */
			public function set( string $name, string $key, array $data, int $expiration ): void {
				$this->expirations[ $name ] = $expiration;
				parent::set( $name, $key, $data, $expiration );
			}
		};
		$registry = new SearchProviderRegistry();
		$registry->init( new SearchOptions() );
		$providers = new SearchProviderEntries();
		$providers->init( $cache, $registry );
		$sut = new SettingsSearch();
		$sut->init( new SettingsPagesCrawler(), new SettingsApiCrawler(), $providers, $cache );
		WC()->shipping()->get_shipping_methods();
		WC()->shipping()->register_shipping_method( $broken );
		WC()->shipping()->register_shipping_method( $healthy );
		$buffers = ob_get_level();

		try {
			$titles        = array_column( $sut->search( 'hoverboard speed' )['results'], 'title' );
			$buffers_after = ob_get_level();
		} finally {
			while ( ob_get_level() > $buffers ) {
				ob_end_clean();
			}
			WC()->shipping()->unregister_shipping_methods();
		}

		$this->assertContains( 'Hoverboard speed', $titles );
		$this->assertSame( $buffers, $buffers_after );
		$this->assertSame( HOUR_IN_SECONDS, $cache->expirations['settings-other'] );
	}
}
