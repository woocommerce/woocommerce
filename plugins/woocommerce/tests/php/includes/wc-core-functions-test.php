<?php // phpcs:ignore Generic.PHP.RequireStrictTypes.MissingDeclaration
/**
 * Core functions tests
 *
 * @package WooCommerce\Tests\Functions.
 */

/**
 * Class WC_Core_Functions_Test
 */
class WC_Core_Functions_Test extends \WC_Unit_Test_Case {

	/**
	 * Registered permalink settings changed by a test, keyed by post type or taxonomy name.
	 *
	 * @var array
	 */
	private $original_rewrites = array();

	/**
	 * Taxonomies registered by a test.
	 *
	 * @var string[]
	 */
	private $added_taxonomies = array();

	/**
	 * Restore the registered permalink bases.
	 */
	public function tearDown(): void {
		foreach ( $this->original_rewrites as $name => $rewrite ) {
			$registered          = 'product' === $name ? get_post_type_object( $name ) : get_taxonomy( $name );
			$registered->rewrite = $rewrite;
		}
		array_map( 'unregister_taxonomy', $this->added_taxonomies );
		parent::tearDown();
	}

	/**
	 * @testdox Missing permalink bases use the site locale without importing the request's MO catalog.
	 */
	public function test_wc_get_permalink_structure_uses_site_locale_for_missing_defaults(): void {
		global $l10n, $wp_textdomain_registry;

		$site_locale           = 'wc_TEST';
		$fixtures_dir          = WC_ABSPATH . 'tests/php/src/Internal/Utilities/fixtures/';
		$controller            = WP_Translation_Controller::get_instance();
		$original_locale       = $controller->get_locale();
		$original_path         = $wp_textdomain_registry->get( 'woocommerce', $site_locale );
		$original_translations = $l10n['woocommerce'] ?? null;
		$request_file          = trailingslashit( get_temp_dir() ) . wp_unique_filename( get_temp_dir(), 'woocommerce-request-translations.mo' );

		delete_option( 'woocommerce_permalinks' );
		add_filter( 'pre_option_WPLANG', static fn() => $site_locale );
		add_filter( 'pre_determine_locale', static fn() => 'en_US' );
		add_filter( 'lang_dir_for_domain', static fn( $path, $domain, $locale ) => 'woocommerce' === $domain && $site_locale === $locale ? $fixtures_dir : $path, 10, 3 );
		add_filter( 'load_translation_file', static fn( $file, $domain, $locale ) => 'woocommerce' === $domain && $site_locale === $locale ? $fixtures_dir . 'permalink-translations.php' : $file, 10, 3 );

		try {
			$request_translations = new MO();
			$request_translations->add_entry(
				array(
					'singular'     => 'product-tag',
					'context'      => 'slug',
					'translations' => array( 'request-product-tag' ),
				)
			);
			$this->assertTrue( $request_translations->export_to_file( $request_file ) );
			$this->assertTrue( $request_translations->import_from_file( $request_file ) );
			$l10n['woocommerce'] = $request_translations; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate a request-locale catalog with a file core could reload.

			$permalinks = wc_get_permalink_structure();
			$persisted  = get_option( 'woocommerce_permalinks' );
			$expected   = array(
				'product_base'  => 'site-product',
				'category_base' => 'site-product-category',
				'tag_base'      => 'product-tag',
			);
			foreach ( $expected as $key => $slug ) {
				$this->assertSame( $slug, $permalinks[ $key ] );
				$this->assertSame( $slug, $persisted[ $key ] );
			}
			$this->assertSame( $request_translations, $l10n['woocommerce'] );
			$this->assertSame( $original_locale, $controller->get_locale() );
			$this->assertSame( 'en_US', determine_locale() );
		} finally {
			$controller->unload_textdomain( 'woocommerce', $site_locale );
			$controller->set_locale( $original_locale );
			$wp_textdomain_registry->set( 'woocommerce', $site_locale, $original_path );
			wp_delete_file( $request_file );
			if ( null === $original_translations ) {
				unset( $l10n['woocommerce'] );
			} else {
				$l10n['woocommerce'] = $original_translations; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the test's original translations.
			}
		}
	}

	/**
	 * @testdox Existing permalink bases are preserved without translating defaults.
	 */
	public function test_wc_get_permalink_structure_preserves_existing_bases(): void {
		update_option(
			'woocommerce_permalinks',
			array(
				'product_base'  => 'custom-product',
				'category_base' => 'custom-product-category',
				'tag_base'      => 'custom-product-tag',
			)
		);
		$permalinks = wc_get_permalink_structure();

		$this->assertSame( 'custom-product', $permalinks['product_base'] );
		$this->assertSame( 'custom-product-category', $permalinks['category_base'] );
		$this->assertSame( 'custom-product-tag', $permalinks['tag_base'] );
	}

	/**
	 * @testdox Missing permalink bases honor catalogs supplied by translation loaders.
	 * @testWith ["pre_load_textdomain"]
	 *           ["override_load_textdomain"]
	 *
	 * @param string $hook Translation loading filter.
	 */
	public function test_permalink_defaults_honor_translation_loaders( string $hook ): void {
		global $l10n, $l10n_unloaded, $wp_textdomain_registry;

		$locale                = 'wc_LOADER';
		$previous_path         = $wp_textdomain_registry->get( 'woocommerce', $locale );
		$previous_translations = $l10n['woocommerce'] ?? null;
		$previous_unloaded     = $l10n_unloaded['woocommerce'] ?? null;
		$previous_locale       = WP_Translation_Controller::get_instance()->get_locale();
		$wp_textdomain_registry->set( 'woocommerce', $locale, WC_ABSPATH . 'tests/php/src/Internal/Utilities/fixtures/' );
		add_filter( 'pre_option_WPLANG', static fn() => $locale );
		add_filter( 'pre_determine_locale', static fn() => 'en_US' );
		add_filter(
			$hook,
			static function ( $override, $domain ) use ( $locale ) {
				if ( 'woocommerce' === $domain ) {
					$catalog = new \MO();
					$catalog->add_entry(
						array(
							'singular'     => 'product',
							'context'      => 'slug',
							'translations' => array( determine_locale() === $locale ? 'loader-product' : 'request-product' ),
						)
					);
					$GLOBALS['l10n'][ $domain ] = $catalog; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate an external translation loader.
					return true;
				}
				return $override;
			},
			10,
			2
		);
		delete_option( 'woocommerce_permalinks' );
		$l10n_unloaded['woocommerce'] = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Model a request that disabled just-in-time loading.

		try {
			wc_get_permalink_structure();
			$this->assertSame( 'loader-product', get_option( 'woocommerce_permalinks' )['product_base'] );
			$this->assertSame( $previous_translations, $l10n['woocommerce'] ?? null, 'Restore the request catalog.' );
			$this->assertSame( $previous_locale, WP_Translation_Controller::get_instance()->get_locale() );
			$this->assertTrue( $l10n_unloaded['woocommerce'] ?? false, 'Preserve the request decision to disable just-in-time loading.' );
		} finally {
			$wp_textdomain_registry->set( 'woocommerce', $locale, $previous_path );
			if ( null === $previous_unloaded ) {
				unset( $l10n_unloaded['woocommerce'] );
			} else {
				$l10n_unloaded['woocommerce'] = $previous_unloaded; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the test's original marker.
			}
		}
	}

	/**
	 * @testdox Missing permalink bases keep slugs customized through gettext filters.
	 * @testWith ["en_US"]
	 *           ["fr_FR"]
	 *
	 * @param string $request_locale Locale of the request that fills in the missing bases.
	 */
	public function test_missing_permalink_bases_keep_gettext_filtered_slugs( string $request_locale ): void {
		$slugs = array(
			'product-category' => 'waren-kategorie',
			'product-tag'      => 'waren-schlagwort',
		);
		add_filter( 'pre_determine_locale', static fn() => $request_locale );
		add_filter(
			'gettext_with_context',
			static fn( $translation, $text, $context, $domain ) => 'woocommerce' === $domain && 'slug' === $context ? ( $slugs[ $text ] ?? $translation ) : $translation,
			10,
			4
		);
		update_option(
			'woocommerce_permalinks',
			array(
				'product_base'  => 'waren',
				'category_base' => '',
				'tag_base'      => '',
			)
		);

		wc_get_permalink_structure();
		$permalinks = get_option( 'woocommerce_permalinks' );

		$this->assertSame( 'waren', $permalinks['product_base'], 'A stored base should be left alone.' );
		$this->assertSame( 'waren-kategorie', $permalinks['category_base'], 'The filtered category slug should be stored.' );
		$this->assertSame( 'waren-schlagwort', $permalinks['tag_base'], 'The filtered tag slug should be stored.' );
	}

	/**
	 * @testdox A translation loader that reads the permalink settings does not re-enter the slug lookup.
	 */
	public function test_translate_slug_does_not_re_enter_from_a_translation_loader(): void {
		global $wp_textdomain_registry;

		$loader_calls  = 0;
		$previous_path = $wp_textdomain_registry->get( 'woocommerce', 'wc_LOADER' );
		$wp_textdomain_registry->set( 'woocommerce', 'wc_LOADER', WC_ABSPATH . 'tests/php/src/Internal/Utilities/fixtures/' );
		add_filter( 'pre_option_WPLANG', static fn() => 'wc_LOADER' );
		add_filter( 'pre_determine_locale', static fn() => 'en_US' );
		add_filter(
			'pre_load_textdomain',
			static function ( $override, $domain ) use ( &$loader_calls ) {
				if ( 'woocommerce' === $domain ) {
					++$loader_calls;
					if ( $loader_calls > 10 ) {
						throw new \RuntimeException( 'The translation loader re-entered the slug lookup.' );
					}
					wc_get_permalink_structure();
				}
				return $override;
			},
			10,
			2
		);
		delete_option( 'woocommerce_permalinks' );

		try {
			$permalinks = wc_get_permalink_structure();
		} finally {
			$wp_textdomain_registry->set( 'woocommerce', 'wc_LOADER', $previous_path );
		}

		$this->assertSame( 'product', $permalinks['product_base'], 'The lookup should finish with the untranslated slug.' );
		$this->assertLessThanOrEqual( 3, $loader_calls, 'Each missing base should reach the loader once at most.' );
	}

	/**
	 * Create a Shop page with one child.
	 *
	 * @param int    $parent_id Shop page parent ID.
	 * @param string $shop_slug Shop page slug.
	 * @return int Shop page ID.
	 */
	private function create_shop_page_tree( int $parent_id = 0, string $shop_slug = 'shop' ): int {
		$shop_page_id = self::factory()->post->create(
			array(
				'post_parent' => $parent_id,
				'post_type'   => 'page',
				'post_name'   => $shop_slug,
				'post_status' => 'publish',
			)
		);
		self::factory()->post->create(
			array(
				'post_parent' => $shop_page_id,
				'post_type'   => 'page',
				'post_name'   => 'sale',
				'post_status' => 'publish',
			)
		);

		update_option( 'woocommerce_shop_page_id', $shop_page_id );

		return $shop_page_id;
	}

	/**
	 * Set the registered permalink base of the product post type or a product taxonomy, registering the taxonomy if needed.
	 *
	 * @param string $name Post type or taxonomy name.
	 * @param string $base Permalink base.
	 */
	private function set_registered_base( string $name, string $base ): void {
		if ( 'product' !== $name && ! taxonomy_exists( $name ) ) {
			register_taxonomy( $name, 'product', array( 'rewrite' => array( 'slug' => $base ) ) );
			$this->added_taxonomies[] = $name;
			return;
		}

		$registered                       = 'product' === $name ? get_post_type_object( $name ) : get_taxonomy( $name );
		$this->original_rewrites[ $name ] = $registered->rewrite;
		$registered->rewrite              = array( 'slug' => $base );
	}

	/**
	 * @testdox Shop subpage rules should follow the registered bases instead of the stored derived flag.
	 *
	 * @testWith ["product", "/shop", true]
	 *           ["product", "/shop/%product_cat%", true]
	 *           ["product", "/webshop", false]
	 *           ["product", "/shopper", false]
	 *           ["product", "/catalog/shop", false]
	 *           ["product_cat", "shop", true]
	 *           ["product_cat", "shop/category", true]
	 *           ["product_cat", "shopper", false]
	 *           ["product_tag", "shop", true]
	 *           ["product_brand", "shop", true]
	 *           ["pa_color", "shop/color", true]
	 *           ["pa_color", "color", false]
	 *
	 * @param string $name     Post type or taxonomy whose base is set.
	 * @param string $base     Registered permalink base.
	 * @param bool   $expected Whether the Shop child rule should be added.
	 */
	public function test_wc_fix_rewrite_rules_derives_shop_subpage_rules_from_paths( string $name, string $base, bool $expected ): void {
		$this->create_shop_page_tree();
		$this->set_registered_base( $name, $base );
		update_option(
			'woocommerce_permalinks',
			array(
				'product_base'           => '/product',
				'use_verbose_page_rules' => ! $expected,
			)
		);

		$original_rules = array( 'fallback/?$' => 'index.php?fallback=1' );
		$rules          = wc_fix_rewrite_rules( $original_rules );

		if ( $expected ) {
			$this->assertSame( 'shop/sale/?$', array_key_first( $rules ), 'The Shop child rule should take priority over product rules.' );
			$this->assertSame( 'index.php?pagename=shop/sale', $rules['shop/sale/?$'] );
		} else {
			$this->assertSame( $original_rules, $rules, 'Unrelated permalink bases should not add Shop child rules.' );
		}
	}

	/**
	 * @testdox Shop subpage rules should follow bases that an extension registers, whatever the saved settings say.
	 *
	 * @testWith ["extension_vendor", "shop", true]
	 *           ["extension_vendor", "shop/vendor", true]
	 *           ["extension_vendor", "vendor", false]
	 *           ["product_cat", "shop", true]
	 *
	 * @param string $taxonomy Taxonomy the extension adds or changes.
	 * @param string $base     Base the extension registers.
	 * @param bool   $expected Whether the Shop child rule should be added.
	 */
	public function test_wc_fix_rewrite_rules_follows_bases_registered_by_extensions( string $taxonomy, string $base, bool $expected ): void {
		$this->create_shop_page_tree();
		update_option(
			'woocommerce_permalinks',
			array(
				'product_base'  => '/product',
				'category_base' => 'product-category',
				'tag_base'      => 'product-tag',
			)
		);
		$this->set_registered_base( $taxonomy, $base );

		$extension_rules = array( $base . '/(.+?)/?$' => 'index.php?' . $taxonomy . '=$matches[1]' );
		$rules           = wc_fix_rewrite_rules( $extension_rules );

		if ( $expected ) {
			$this->assertSame( 'shop/sale/?$', array_key_first( $rules ), 'The Shop child rule should take priority over the extension rule.' );
			$this->assertSame( 'index.php?pagename=shop/sale', $rules['shop/sale/?$'] );
		} else {
			$this->assertSame( $extension_rules, $rules, 'An extension base outside the Shop path should not add Shop child rules.' );
		}
	}

	/**
	 * @testdox Shop subpage rules should match a non-Latin Shop path in either encoded or decoded form.
	 *
	 * @testWith ["encoded"]
	 *           ["decoded"]
	 *
	 * @param string $product_base_form Form the product base is registered in.
	 */
	public function test_wc_fix_rewrite_rules_matches_a_non_latin_shop_path( string $product_base_form ): void {
		// WordPress stores a non-Latin page slug percent-encoded, while the product base is registered
		// as the merchant typed it, so the two only line up once both have been decoded.
		$shop_page_id = $this->create_shop_page_tree( 0, 'магазин' );
		$shop_uri     = (string) get_page_uri( $shop_page_id );
		$this->assertStringContainsString( '%d0%', $shop_uri, 'WordPress should store the non-Latin Shop slug percent-encoded.' );

		$product_base = 'encoded' === $product_base_form ? $shop_uri : rawurldecode( $shop_uri );
		$this->set_registered_base( 'product', '/' . $product_base . '/%product_cat%' );

		$rules = wc_fix_rewrite_rules( array( 'fallback/?$' => 'index.php?fallback=1' ) );

		// Only the presence of the rule is asserted. WP_Rewrite::generate_rewrite_rules() reads the
		// `%d0%` byte pairs of a percent-encoded slug as rewrite tags, so the target it builds for
		// one is malformed. That predates deriving the match from the current paths.
		$this->assertArrayHasKey(
			$shop_uri . '/sale/?$',
			$rules,
			'A non-Latin Shop path should still add the Shop child rule.'
		);
	}

	/**
	 * @testdox Shop subpage rules should follow a changed Shop page path.
	 */
	public function test_wc_fix_rewrite_rules_follows_shop_page_reparenting(): void {
		$catalog_page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'catalog',
				'post_status' => 'publish',
			)
		);
		$shop_page_id    = $this->create_shop_page_tree();
		$this->set_registered_base( 'product', '/catalog/shop' );

		$original_rules = array( 'fallback/?$' => 'index.php?fallback=1' );
		$this->assertSame( $original_rules, wc_fix_rewrite_rules( $original_rules ) );

		wp_update_post(
			array(
				'ID'          => $shop_page_id,
				'post_parent' => $catalog_page_id,
			)
		);

		$rules = wc_fix_rewrite_rules( $original_rules );

		$this->assertSame( 'catalog/shop/sale/?$', array_key_first( $rules ), 'The new Shop child path should take priority over product rules.' );
		$this->assertSame( 'index.php?pagename=catalog/shop/sale', $rules['catalog/shop/sale/?$'] );
	}

	/**
	 * @testdox Shop subpage rules should keep using a filtered Shop page after matching the configured Shop path.
	 */
	public function test_wc_fix_rewrite_rules_preserves_filtered_shop_page_rules(): void {
		$configured_shop_page_id = $this->create_shop_page_tree();
		$filtered_shop_page_id   = $this->create_shop_page_tree( 0, 'boutique' );
		update_option( 'woocommerce_shop_page_id', $configured_shop_page_id );
		$this->set_registered_base( 'product', '/shop/%product_cat%' );

		$filter_shop_page_id = static function () use ( $filtered_shop_page_id ) {
			return $filtered_shop_page_id;
		};
		add_filter( 'woocommerce_get_shop_page_id', $filter_shop_page_id );

		try {
			$rules = wc_fix_rewrite_rules( array() );
		} finally {
			remove_filter( 'woocommerce_get_shop_page_id', $filter_shop_page_id );
		}

		$this->assertSame( 'index.php?pagename=boutique/sale', $rules['boutique/sale/?$'] );
	}

	/**
	 * @testdox Shop subpage rules follow the registered base despite language filters.
	 * @testWith ["", "shop", false]
	 *           ["woocommerce_get_shop_page_id", "shop", true]
	 *           ["option_woocommerce_shop_page_id", "shop", true]
	 *           ["woocommerce_get_shop_page_id", "boutique", false]
	 *           ["option_woocommerce_shop_page_id", "boutique", false]
	 *
	 * @param string $shop_filter       Filter translating the Shop page ID.
	 * @param string $base              Registered product base.
	 * @param bool   $expect_other_root Whether the other Shop tree should receive rules.
	 */
	public function test_wc_fix_rewrite_rules_ignores_request_language( string $shop_filter, string $base, bool $expect_other_root ): void {
		$shop_ids = array(
			'shop'     => $this->create_shop_page_tree(),
			'boutique' => $this->create_shop_page_tree( 0, 'boutique' ),
		);
		$this->create_shop_page_tree( $shop_ids[ $base ], 'collection' );
		update_option( 'woocommerce_shop_page_id', $shop_ids['shop'] );
		$this->set_registered_base( 'product', '/' . $base . '/%product_cat%' );

		if ( '' !== $shop_filter ) {
			add_filter( $shop_filter, static fn() => $shop_ids['boutique'] );
		}
		add_action(
			'parse_query',
			static function ( $query ) {
				if ( 'page' === $query->get( 'post_type' ) ) {
					$query->set( 'post__in', array( 0 ) );
				}
			}
		);

		$this->assertSame( array(), wc_get_page_children( $shop_ids[ $base ] ), 'The language filter should hide pages from the public page helper.' );
		$rules = wc_fix_rewrite_rules( array() );
		$this->assertSame( 'index.php?pagename=' . $base . '/sale', $rules[ $base . '/sale/?$' ] ?? null );
		$this->assertSame( 'index.php?pagename=' . $base . '/collection/sale', $rules[ $base . '/collection/sale/?$' ] ?? null, 'Nested descendants need rules too.' );
		$other_base = 'shop' === $base ? 'boutique' : 'shop';
		$this->assertSame( $expect_other_root, isset( $rules[ $other_base . '/sale/?$' ] ), 'Keep filtered Shop rules without adding an unrelated stored Shop path.' );
	}

	/**
	 * @testdox Shop subpage rules include the stored Shop when its translation shares the same slug.
	 */
	public function test_wc_fix_rewrite_rules_includes_shop_roots_with_the_same_slug(): void {
		$this->create_shop_page_tree();
		add_filter( 'pre_wp_unique_post_slug', static fn( $override, $slug ) => $slug, 10, 2 );
		$translated_shop_page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'shop',
				'post_status' => 'publish',
			)
		);
		$this->set_registered_base( 'product', '/shop/%product_cat%' );
		add_filter( 'option_woocommerce_shop_page_id', static fn() => $translated_shop_page_id );

		$this->assertSame( 'shop', get_page_uri( $translated_shop_page_id ), 'The translated Shop should share the stored Shop slug.' );
		$rules = wc_fix_rewrite_rules( array() );
		$this->assertSame( 'index.php?pagename=shop/sale', $rules['shop/sale/?$'] ?? null );
	}

	/**
	 * @testdox Shop subpage rules exclude hidden statuses and unrelated pages.
	 */
	public function test_wc_fix_rewrite_rules_skips_excluded_statuses_and_unrelated_pages(): void {
		register_post_status( 'wc_hidden', array( 'exclude_from_search' => true ) );
		$this->create_shop_page_tree( 0, 'unrelated' );
		$shop_page_id = $this->create_shop_page_tree();
		self::factory()->post->create(
			array(
				'post_parent' => $shop_page_id,
				'post_type'   => 'page',
				'post_name'   => 'members',
				'post_status' => 'wc_hidden',
			)
		);
		$this->set_registered_base( 'product', '/shop' );

		try {
			$rules = wc_fix_rewrite_rules( array() );
		} finally {
			unset( $GLOBALS['wp_post_statuses']['wc_hidden'] );
		}

		$this->assertArrayHasKey( 'shop/sale/?$', $rules, 'Searchable Shop children should keep their rules.' );
		$this->assertArrayNotHasKey( 'shop/members/?$', $rules, 'A status excluded from search should not receive a rule.' );
		$this->assertArrayNotHasKey( 'unrelated/?$', $rules, 'An unrelated page should not receive a rule.' );
		$this->assertArrayNotHasKey( 'unrelated/sale/?$', $rules, 'Unrelated descendants should not receive rules.' );
	}

	/**
	 * @testdox Editing a child of the stored Shop page flushes rewrite rules even when the Shop page is filtered.
	 * @testWith ["woocommerce_get_shop_page_id"]
	 *           ["option_woocommerce_shop_page_id"]
	 *
	 * @param string $shop_filter Filter translating the Shop page ID.
	 */
	public function test_flush_rewrite_rules_on_shop_page_save_uses_the_stored_shop_page( string $shop_filter ): void {
		$boutique_page_id = $this->create_shop_page_tree( 0, 'boutique' );
		$shop_page_id     = $this->create_shop_page_tree();
		$child_id         = self::factory()->post->create(
			array(
				'post_parent' => $shop_page_id,
				'post_type'   => 'page',
			)
		);
		$grandchild_id    = self::factory()->post->create(
			array(
				'post_parent' => $child_id,
				'post_type'   => 'page',
			)
		);
		$unrelated_id     = self::factory()->post->create( array( 'post_type' => 'page' ) );
		add_filter( $shop_filter, static fn() => $boutique_page_id );
		remove_all_actions( 'woocommerce_flush_rewrite_rules' );
		$flushes_before = did_action( 'woocommerce_flush_rewrite_rules' );
		set_current_screen( 'page' );
		$_GET['action'] = 'edit';

		$_GET['post'] = $unrelated_id;
		flush_rewrite_rules_on_shop_page_save();
		$this->assertSame( $flushes_before, did_action( 'woocommerce_flush_rewrite_rules' ), 'An unrelated page should not flush rewrite rules.' );

		$_GET['post'] = $grandchild_id;
		flush_rewrite_rules_on_shop_page_save();
		$this->assertSame( $flushes_before + 1, did_action( 'woocommerce_flush_rewrite_rules' ), 'A descendant of the stored Shop page should flush rewrite rules.' );
	}

	/**
	 * Test wc_ascii_uasort_comparison() function.
	 */
	public function test_wc_ascii_uasort_comparison() {
		$unsorted_values = array(
			'ET' => 'Éthiopie',
			'ES' => 'Espagne',
			'AF' => 'Afghanistan',
			'AX' => 'Åland Islands',
		);

		$sorted_values = $unsorted_values;
		uasort( $sorted_values, 'wc_ascii_uasort_comparison' );

		$this->assertSame( array( 'Afghanistan', 'Åland Islands', 'Espagne', 'Éthiopie' ), array_values( $sorted_values ) );
	}

	/**
	 * Test wc_asort_by_locale() function.
	 */
	public function test_wc_asort_by_locale() {
		$unsorted_values = array(
			'ET' => 'Éthiopie',
			'ES' => 'Espagne',
			'AF' => 'Afghanistan',
			'AX' => 'Åland Islands',
		);

		$sorted_values = $unsorted_values;
		wc_asort_by_locale( $sorted_values );

		$this->assertSame( array( 'Afghanistan', 'Åland Islands', 'Espagne', 'Éthiopie' ), array_values( $sorted_values ) );
	}

	/**
	 * @testdox wc_postcode_location_matcher matches a ZIP+4 code against rules written for its 5-digit ZIP code.
	 *
	 * @testWith ["96801-1234", "US", "96701...96898", true]
	 *           ["968011234", "US", "96701...96898", true]
	 *           ["96801-1234", "US", "96801", true]
	 *           ["00901-1234", "PR", "00901...00999", true]
	 *           ["00901-1234", "PR", "901...999", true]
	 *           ["00901-1234", "PR", "9010000...9019999", true]
	 *           ["96801-1234", "US", "96801*", true]
	 *           ["96801-1234", "US", "967010000...968989999", true]
	 *           ["96801-1234", "US", "96801-1234", true]
	 *           ["96900-1234", "US", "96701...96898", false]
	 *           ["96801-1234", "US", "96802", false]
	 *           ["96801-1234", "US", "96801-5678", false]
	 *           ["96801", "US", "967010000...968989999", false]
	 *           ["00901-1234", "PR", "9020000...9029999", false]
	 *           ["968011234", "DE", "96701...96898", false]
	 *           ["968011234", "DE", "96801", false]
	 *
	 * @param string $postcode Postcode entered by the shopper.
	 * @param string $country  Country of the address.
	 * @param string $rule     Postcode rule as stored for a zone or tax rate.
	 * @param bool   $expected Whether the rule should match.
	 */
	public function test_wc_postcode_location_matcher_matches_zip_plus_four( string $postcode, string $country, string $rule, bool $expected ): void {
		$rules = array(
			(object) array(
				'id'   => 1,
				'code' => $rule,
			),
		);

		$matches = wc_postcode_location_matcher( $postcode, $rules, 'id', 'code', $country );

		$this->assertSame( $expected, isset( $matches[1] ), sprintf( '%s (%s) against rule %s', $postcode, $country, $rule ) );
	}

	/**
	 * @testdox wc_get_wildcard_postcodes adds the 5-digit ZIP code for a ZIP+4 code, and only for ZIP+4 countries.
	 */
	public function test_wc_get_wildcard_postcodes_adds_zip_code_for_zip_plus_four(): void {
		$this->assertContains( '96801', wc_get_wildcard_postcodes( '968011234', 'US' ), 'A normalized ZIP+4 code should include its ZIP code.' );
		$this->assertContains( '96801', wc_get_wildcard_postcodes( '96801-1234', 'US' ), 'A hyphenated ZIP+4 code should include its ZIP code.' );
		$this->assertNotContains( '96801', wc_get_wildcard_postcodes( '968011234', 'DE' ), 'A 9-digit postcode outside ZIP+4 countries should not.' );
		$this->assertSame(
			array( '96801', '96801', '96801*', '9680*', '968*', '96*', '9*', '*' ),
			wc_get_wildcard_postcodes( '96801', 'US' ),
			'A 5-digit ZIP code should be unchanged.'
		);
	}

	/**
	 * @testdDox wc_get_rounding_precision returns the value of wc_get_price_decimals()+2, but with a minimum of WC_ROUNDING_PRECISION (6)
	 *
	 * @testWith [0, 6]
	 *           [2, 6]
	 *           [4, 6]
	 *           [5, 7]
	 *           [6, 8]
	 *           [7, 9]
	 *
	 * @param int $decimals Value returned by wc_get_price_decimals().
	 * @param int $expected Expected value returned by the function.
	 */
	public function test_wc_get_rounding_precision( $decimals, $expected ) {
		add_filter(
			'wc_get_price_decimals',
			function () use ( $decimals ) {
				return $decimals;
			}
		);

		$actual = wc_get_rounding_precision();
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testDox wc_add_number_precision moves the decimal point to the right as many places as wc_get_price_decimals() says, and (optionally) properly rounds the result.
	 *
	 * @testWith [2, 1.23456789, false, 123.456789]
	 *           [2, 1.23456789, true, 123.4568]
	 *           [2, 1.235, false, 123.5]
	 *           [2, 1.235, true, 123.5]
	 *           [4, 1.23456789, false, 12345.6789]
	 *           [4, 1.23456789, true, 12345.68]
	 *           [5, 1.23456789, false, 123456.789]
	 *           [5, 1.23456789, true, 123456.79]
	 *           [2, null, false, 0]
	 *           [2, null, true, 0]
	 *
	 * @param int   $decimals Value returned by wc_get_price_decimals().
	 * @param mixed $value Value to pass to the function.
	 * @param bool  $round Whether to round the result or not.
	 * @param float $expected Expected value returned by the function.
	 */
	public function test_wc_add_number_precision( $decimals, $value, $round, $expected ) {
		add_filter(
			'wc_get_price_decimals',
			function () use ( $decimals ) {
				return $decimals;
			}
		);

		$actual = wc_add_number_precision( $value, $round );
		$this->assertFloatEquals( $expected, $actual );
	}

	/**
	 * @testWith [2, 123.4567, 1.234567]
	 *           [2, 123.5, 1.235]
	 *           [5, 123.4567, 0.001234567]
	 *           [2, null, 0]
	 *
	 * @param int   $decimals Value returned by wc_get_price_decimals().
	 * @param mixed $value Value to pass to the function.
	 * @param float $expected Expected value returned by the function.
	 */
	public function test_wc_remove_number_precision( $decimals, $value, $expected ) {
		add_filter(
			'wc_get_price_decimals',
			function () use ( $decimals ) {
				return $decimals;
			}
		);

		$actual = wc_remove_number_precision( $value );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * Test wc_help_tip() function.
	 */
	public function test_wc_help_tip_strips_html() {
		$expected = '<span class="woocommerce-help-tip" tabindex="0" aria-label="Strong text regular text" data-tip="&lt;strong&gt;Strong text&lt;/strong&gt; regular text"></span>';
		$this->assertEquals( $expected, wc_help_tip( '<strong>Strong text</strong> regular text', false ) );
		$this->assertEquals( $expected, wc_help_tip( '<strong>Strong text</strong> regular text', true ) );
	}

	/**
	 * Test wc_get_customer_default_location() function.
	 */
	public function test_wc_get_customer_default_location() {
		/**
		 * Test with none of the options set. In this case the location should be empty.
		 *
		 * woocommerce_default_country is set to 'US:CA' by default unless it was defined during setup.
		 */
		delete_option( 'woocommerce_default_customer_address' );
		delete_option( 'woocommerce_default_country' );
		delete_option( 'woocommerce_allowed_countries' );
		delete_option( 'woocommerce_specific_allowed_countries' );
		$result = wc_get_customer_default_location();
		$this->assertEquals( 'US', $result['country'] );
		$this->assertEquals( 'CA', $result['state'] );

		// Test with a default address defined during setup. This country has states.
		update_option( 'woocommerce_default_customer_address', 'base' );
		update_option( 'woocommerce_default_country', 'DE:LS' );
		$result = wc_get_customer_default_location();
		$this->assertEquals( 'DE', $result['country'] );
		$this->assertEquals( 'LS', $result['state'] );

		// Test with a default address defined during setup. This country has no states.
		update_option( 'woocommerce_default_customer_address', 'base' );
		update_option( 'woocommerce_default_country', 'GB' );
		$result = wc_get_customer_default_location();
		$this->assertEquals( 'GB', $result['country'] );
		$this->assertEquals( '', $result['state'] );

		// Test with default address, but specific countries set. Address is allowed.
		update_option( 'woocommerce_default_customer_address', 'base' );
		update_option( 'woocommerce_default_country', 'DE:LS' );
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'DE', 'AT', 'CH' ) );
		$result = wc_get_customer_default_location();
		$this->assertEquals( 'DE', $result['country'] );
		$this->assertEquals( 'LS', $result['state'] );

		// Test with default address, but specific countries set. Address is not allowed.
		update_option( 'woocommerce_default_customer_address', 'base' );
		update_option( 'woocommerce_default_country', 'DE:LS' );
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'GB' ) );
		$result = wc_get_customer_default_location();
		$this->assertEquals( '', $result['country'] );
		$this->assertEquals( '', $result['state'] );

		// Test with no default address.
		update_option( 'woocommerce_default_customer_address', '' );
		update_option( 'woocommerce_default_country', 'GB' );
		$result = wc_get_customer_default_location();
		$this->assertEquals( '', $result['country'] );
		$this->assertEquals( '', $result['state'] );

		// Test with geolocation.
		update_option( 'woocommerce_default_customer_address', 'geolocation' );
		update_option( 'woocommerce_default_country', 'GB' );
		delete_option( 'woocommerce_allowed_countries' );
		delete_option( 'woocommerce_specific_allowed_countries' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'FR';
			},
			10
		);
		$result = wc_get_customer_default_location();
		$this->assertEquals( 'FR', $result['country'] );
		$this->assertEquals( '', $result['state'] );
		remove_all_filters( 'woocommerce_geolocate_ip' );

		// Test with geolocation but geolocated country is not allowed.
		update_option( 'woocommerce_default_customer_address', 'geolocation' );
		update_option( 'woocommerce_default_country', 'GB' );
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'GB' ) );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'FR';
			},
			10
		);
		$result = wc_get_customer_default_location();
		$this->assertEquals( 'GB', $result['country'] );
		$this->assertEquals( '', $result['state'] );
	}

	/**
	 * Test wc_delete_transients() function.
	 */
	public function test_wc_delete_transients() {
		// Set up test transients.
		$transient_name1 = 'wc_test_transient_1';
		$transient_name2 = 'wc_test_transient_2';

		set_transient( $transient_name1, 'test_value_1', HOUR_IN_SECONDS );
		set_transient( $transient_name2, 'test_value_2', HOUR_IN_SECONDS );

		// Verify transients exist before deletion.
		$this->assertEquals( 'test_value_1', get_transient( $transient_name1 ) );
		$this->assertEquals( 'test_value_2', get_transient( $transient_name2 ) );

		// Delete the transients.
		_wc_delete_transients( array( $transient_name1, $transient_name2 ) );

		// Verify transients are deleted.
		$this->assertFalse( get_transient( $transient_name1 ) );
		$this->assertFalse( get_transient( $transient_name2 ) );

		// Test with a single transient name (string instead of array).
		$transient_name3 = 'wc_test_transient_3';
		set_transient( $transient_name3, 'test_value_3', HOUR_IN_SECONDS );
		$this->assertEquals( 'test_value_3', get_transient( $transient_name3 ) );

		// Pass the transient name as an array element
		_wc_delete_transients( array( $transient_name3 ) );

		$this->assertFalse( get_transient( $transient_name3 ) );

		// Test with a transient that does not exist.
		$wc_test_transient_not_existing = 'wc_test_transient_not_existing';
		$this->assertTrue( _wc_delete_transients( array( $wc_test_transient_not_existing ) ) );

		// Test with empty input.
		$this->assertFalse( _wc_delete_transients( array() ) );
		$this->assertFalse( _wc_delete_transients( '' ) );

		// Test with other non-array arguments.
		$this->assertFalse( _wc_delete_transients( 'test' ) );
		$this->assertFalse( _wc_delete_transients( null ) );
		$this->assertFalse( _wc_delete_transients( 123 ) );
		$this->assertFalse( _wc_delete_transients( true ) );
		$this->assertFalse( _wc_delete_transients( new stdClass() ) );
	}

	/**
	 * @testdox _wc_delete_transients() removes the deleted transients from the options object cache.
	 */
	public function test_wc_delete_transients_clears_object_cache(): void {
		set_transient( 'wc_test_cached_transient', 'cached_value', HOUR_IN_SECONDS );
		get_transient( 'wc_test_cached_transient' );
		$this->assertSame( 'cached_value', wp_cache_get( '_transient_wc_test_cached_transient', 'options' ), 'The transient should be in the object cache before deletion' );

		_wc_delete_transients( array( 'wc_test_cached_transient' ) );

		$this->assertFalse( wp_cache_get( '_transient_wc_test_cached_transient', 'options' ), 'The transient value should be removed from the object cache' );
		$this->assertFalse( wp_cache_get( '_transient_timeout_wc_test_cached_transient', 'options' ), 'The transient timeout should be removed from the object cache' );
	}

	/**
	 * @testdox wc_cache_get_multiple() returns values keyed by cache key, with false for missing keys.
	 */
	public function test_wc_cache_get_multiple(): void {
		wp_cache_set( 'wc_test_key_1', 'value_1', 'wc_test_group' );
		wp_cache_set( 'wc_test_key_2', 'value_2', 'wc_test_group' );

		$result = wc_cache_get_multiple( array( 'wc_test_key_1', 'wc_test_key_2', 'wc_test_missing' ), 'wc_test_group' );

		$this->assertSame(
			array(
				'wc_test_key_1'   => 'value_1',
				'wc_test_key_2'   => 'value_2',
				'wc_test_missing' => false,
			),
			$result
		);
	}
}
