<?php
namespace Automattic\WooCommerce\Internal\ComingSoon;

use Automattic\Jetpack\Constants;

/**
 * Handles the template_include hook to determine whether the current page needs
 * to be replaced with a coming soon screen.
 */
class ComingSoonRequestHandler {

	/**
	 * Coming soon helper.
	 *
	 * @var ComingSoonHelper
	 */
	private $coming_soon_helper = null;

	/**
	 * Priority of the classic-theme guard: just below WordPress's default, so lower-priority callbacks still run first.
	 */
	private const CLASSIC_GUARD_PRIORITY = 9;

	/**
	 * Whether the coming soon screen should be shown, cached once decided for the request. Null until then.
	 *
	 * @var bool|null
	 */
	private static $show_coming_soon = null;

	/**
	 * Whether the coming soon screen was selected for this request.
	 *
	 * @since 11.4.0
	 *
	 * @internal
	 * @return bool
	 */
	public static function is_showing_coming_soon(): bool {
		return true === self::$show_coming_soon;
	}

	/**
	 * Sets up the hook.
	 *
	 * @internal
	 *
	 * @param ComingSoonHelper $coming_soon_helper Dependency.
	 */
	final public function init( ComingSoonHelper $coming_soon_helper ) {
		$this->coming_soon_helper = $coming_soon_helper;
		// Hook into plugins_loaded to ensure features are initialized to determine coming soon status.
		add_action(
			'plugins_loaded',
			function () {
				// Skip if the site is live.
				if ( $this->coming_soon_helper->is_site_live() ) {
					return;
				}

				$this->register_navigation_filters();
				add_filter( 'template_include', array( $this, 'handle_template_include' ) );
				add_filter( 'template_include', array( $this, 'remove_other_template_include_callbacks' ), self::CLASSIC_GUARD_PRIORITY );
				add_filter( 'template_include', array( $this, 'handle_classic_template_include' ), PHP_INT_MAX );
				add_filter( 'wp_theme_json_data_theme', array( $this, 'experimental_filter_theme_json_theme' ) );
				add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );
			}
		);
	}

	/**
	 * Keep automatic store links out of public page lists and headers until launch.
	 *
	 * @internal
	 * @since 11.6.0
	 */
	public function register_navigation_filters(): void {
		if ( ! $this->coming_soon_helper->is_store_coming_soon() ) {
			return;
		}

		add_filter(
			'hooked_block_woocommerce/customer-account',
			function ( $block ) {
				return $this->is_guest_request() ? null : $block;
			},
			20
		);

		add_filter(
			'wp_list_pages_excludes',
			function ( $excluded ) {
				return is_array( $excluded ) && $this->is_guest_request() ? array_merge( $excluded, $this->get_store_page_ids() ) : $excluded;
			}
		);

		// The Page List block calls get_pages() directly, bypassing wp_list_pages_excludes.
		add_filter(
			'register_block_type_args',
			function ( $args, $name ) {
				if ( 'core/page-list' !== $name || ! is_callable( $args['render_callback'] ?? null ) ) {
					return $args;
				}

				$args['render_callback'] = $this->wrap_page_list_renderer( $args['render_callback'] );
				return $args;
			},
			10,
			2
		);
	}

	/**
	 * Limit the page exclusions to the Page List block's query.
	 *
	 * @param callable $render Original block renderer.
	 */
	private function wrap_page_list_renderer( callable $render ): callable {
		return function ( ...$params ) use ( $render ) {
			if ( ! $this->is_guest_request() ) {
				return $render( ...$params );
			}

			$exclude_store_pages = function ( $query ) {
				if ( is_array( $query ) ) {
					$query['post__not_in'] = array_merge( (array) ( $query['post__not_in'] ?? array() ), $this->get_store_page_ids() );
				}
				return $query;
			};

			add_filter( 'get_pages_query_args', $exclude_store_pages );
			try {
				return $render( ...$params );
			} finally {
				remove_filter( 'get_pages_query_args', $exclude_store_pages );
			}
		};
	}

	/**
	 * Keep editor previews and signed-in navigation unchanged.
	 */
	private function is_guest_request(): bool {
		return ! is_admin() && ! wp_is_serving_rest_request() && ! is_user_logged_in();
	}

	/**
	 * Return only configured store pages, ignoring missing page IDs.
	 *
	 * @return int[]
	 */
	private function get_store_page_ids(): array {
		return array_filter(
			array_map( 'wc_get_page_id', array( 'shop', 'cart', 'checkout', 'myaccount' ) ),
			static fn( $id ) => $id > 0
		);
	}

	/**
	 * Formerly initialized block templates so classic themes could show the block Coming Soon page.
	 *
	 * @deprecated 11.4.0 Classic themes now use PHP templates, and block themes initialize block templates in the Blocks bootstrap.
	 */
	public function possibly_init_block_templates() {
		wc_deprecated_function( __METHOD__, '11.4.0' );
	}

	/**
	 * Replaces the page template with a 'coming soon' when the site is in coming soon mode.
	 *
	 * @internal
	 *
	 * @param string $template The path to the previously determined template.
	 * @return string An empty string once the block 'coming soon' template is rendered, or the original path otherwise.
	 */
	public function handle_template_include( $template ) {
		if ( $this->should_use_classic_templates() || ! $this->should_show_coming_soon() ) {
			return $template;
		}

		// A coming soon page needs to be displayed. Set a short cache duration to prevents ddos attacks.
		header( 'Cache-Control: max-age=60' );

		add_theme_support( 'block-templates' );

		$coming_soon_template = get_query_template( 'coming-soon' );

		$this->add_coming_soon_meta();

		if ( ! empty( $coming_soon_template ) && file_exists( $coming_soon_template ) ) {
			include $coming_soon_template;
		}

		// Since we've already rendered a template, return empty string to ensure no other template is rendered.
		return '';
	}

	/**
	 * Unhooks every other template_include callback on classic Coming Soon requests, keeping only the PHP template selector.
	 * Callbacks from the default priority up can then neither print, exit, nor replace the page. Lower priorities have already run.
	 *
	 * @internal
	 *
	 * @param string $template The previously selected template path.
	 * @return string The unchanged template path.
	 */
	public function remove_other_template_include_callbacks( $template ) {
		global $wp_filter;

		$selector = array( $this, 'handle_classic_template_include' );

		// Without the selector, removing the other callbacks would leave WordPress's default template, showing the protected page.
		if ( false === has_filter( 'template_include', $selector ) || ! $this->should_use_classic_templates() || ! $this->should_show_coming_soon() ) {
			return $template;
		}

		foreach ( $wp_filter['template_include']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( $selector !== $callback['function'] ) {
					remove_filter( 'template_include', $callback['function'], $priority );
				}
			}
		}

		return $template;
	}

	/**
	 * Selects a PHP Coming Soon template, as the last template_include callback left on classic Coming Soon requests.
	 *
	 * @internal
	 *
	 * @param string $template The previously selected template path.
	 * @return string The Coming Soon PHP path, an empty path on lookup failure, or the original path on bypass requests.
	 */
	public function handle_classic_template_include( $template ) {
		if ( ! $this->should_use_classic_templates() || ! $this->should_show_coming_soon() ) {
			return $template;
		}

		if ( ! headers_sent() ) {
			header( 'Cache-Control: max-age=60' );
		}

		/*
		 * A theme's root coming-soon.php is deliberately not looked up: some classic themes ship a page template
		 * with that name that prints the current post, which would expose the protected page.
		 */
		$template_name = $this->coming_soon_helper->is_store_coming_soon() ? 'coming-soon-store-only.php' : 'coming-soon-entire-site.php';
		$selected      = wc_locate_template( 'coming-soon/' . $template_name );

		/*
		 * Fire core's coming-soon_template filter so callbacks can replace the page on either renderer.
		 * The candidate list is empty because WordPress's template hierarchy is not searched here.
		 */
		/** This filter is documented in wp-includes/template.php */
		$selected = apply_filters( 'coming-soon_template', $selected, 'coming-soon', array() ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WooCommerce.Commenting.CommentHooks.MissingSinceComment -- WordPress names and documents this hook.
		if ( ! is_string( $selected ) || ! is_file( $selected ) || ! is_readable( $selected ) ) {
			// Never fall back to protected content when a template override cannot be loaded.
			return '';
		}

		wp_enqueue_style(
			'woocommerce-coming-soon-classic',
			WC()->plugin_url() . '/assets/css/coming-soon-classic.css',
			array(),
			Constants::get_constant( 'WC_VERSION' )
		);
		wp_style_add_data( 'woocommerce-coming-soon-classic', 'rtl', 'replace' );
		$this->add_coming_soon_meta();

		// WordPress copies the product query var, a slug, into $product. Theme code expects a WC_Product or nothing.
		unset( $GLOBALS['product'] );

		return $selected;
	}

	/**
	 * Marks the page as Coming Soon for caches and other integrations.
	 */
	private function add_coming_soon_meta(): void {
		add_action(
			'wp_head',
			function () {
				echo "<meta name='woo-coming-soon-page' content='yes'>";
			}
		);
	}

	/**
	 * Uses the PHP templates on every classic theme, including those with block template part support.
	 * Only block themes let merchants edit the block Coming Soon template, so only they get the block page.
	 *
	 * @return bool Whether the PHP templates should be used.
	 */
	private function should_use_classic_templates() {
		return ! wp_is_block_theme();
	}

	/**
	 * Determines whether the coming soon screen should be shown.
	 *
	 * @return bool
	 */
	private function should_show_coming_soon() {
		// The guard and the selector both ask, so decide once per request: the exclusion filter fires and the share cookie is set only once.
		if ( null === self::$show_coming_soon ) {
			self::$show_coming_soon = $this->decide_show_coming_soon();
		}

		return self::$show_coming_soon;
	}

	/**
	 * Decides whether the coming soon screen should be shown for the current request.
	 *
	 * @return bool
	 */
	private function decide_show_coming_soon() {
		// Early exit if the user is logged in as administrator / shop manager.
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}

		// Do not show coming soon on 404 pages when applied to store pages only.
		if ( $this->coming_soon_helper->is_store_coming_soon() && is_404() ) {
			return false;
		}

		// Early exit if the current page doesn't need a coming soon screen.
		if ( ! $this->coming_soon_helper->is_current_page_coming_soon() ) {
			return false;
		}

		/**
		 * Check if there is an exclusion.
		 *
		 * @since 9.1.0
		 *
		 * @param bool $is_excluded If the request should be excluded from Coming soon mode. Defaults to false.
		 */
		if ( apply_filters( 'woocommerce_coming_soon_exclude', false ) ) {
			return false;
		}

		// Check if the private link option is enabled.
		if ( get_option( 'woocommerce_private_link' ) === 'yes' ) {
			// Exclude users with a private link.
			if ( isset( $_GET['woo-share'] ) && get_option( 'woocommerce_share_key' ) === $_GET['woo-share'] ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
				// Persist the share link with a cookie for 90 days.
				setcookie( 'woo-share', sanitize_text_field( wp_unslash( $_GET['woo-share'] ) ), time() + 60 * 60 * 24 * 90, '/' ); //phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return false;
			}
			if ( isset( $_COOKIE['woo-share'] ) && get_option( 'woocommerce_share_key' ) === $_COOKIE['woo-share'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Filters the theme.json data to add Coming Soon fonts.
	 * This runs after child theme merging to ensure parent theme fonts are included.
	 *
	 * @param WP_Theme_JSON_Data $theme_json The theme json data object.
	 * @return WP_Theme_JSON_Data The filtered theme json data.
	 */
	public function experimental_filter_theme_json_theme( $theme_json ) {
		$theme_data = $theme_json->get_data();
		$font_data  = $theme_data['settings']['typography']['fontFamilies']['theme'] ?? array();

		// Check if the current theme is a child theme. And if so, merge the parent theme fonts with the existing fonts.
		if ( wp_get_theme()->parent() ) {
			$parent_theme           = wp_get_theme()->parent();
			$parent_theme_json_file = $parent_theme->get_file_path( 'theme.json' );

			if ( is_readable( $parent_theme_json_file ) ) {
				$parent_theme_json_data = json_decode( file_get_contents( $parent_theme_json_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

				if ( isset( $parent_theme_json_data['settings']['typography']['fontFamilies'] ) ) {
					$parent_fonts = $parent_theme_json_data['settings']['typography']['fontFamilies'];

					// Merge parent theme fonts with existing fonts.
					foreach ( $parent_fonts as $parent_font ) {
						$found = false;
						foreach ( $font_data as $existing_font ) {
							if ( isset( $parent_font['name'] ) && isset( $existing_font['name'] ) &&
							$parent_font['name'] === $existing_font['name'] ) {
								$found = true;
								break;
							}
						}

						if ( ! $found ) {
							$font_data[] = $parent_font;
						}
					}
				}
			}
		}

		$fonts_to_add = array(
			array(
				'fontFamily' => '"Inter", sans-serif',
				'name'       => 'Inter',
				'slug'       => 'inter',
				'fontFace'   => array(
					array(
						'fontFamily'  => 'Inter',
						'fontStretch' => 'normal',
						'fontStyle'   => 'normal',
						'fontWeight'  => '300 900',
						'src'         => array( WC()->plugin_url() . '/assets/fonts/Inter-VariableFont_slnt,wght.woff2' ),
					),
				),
			),
			array(
				'fontFamily' => 'Cardo',
				'name'       => 'Cardo',
				'slug'       => 'cardo',
				'fontFace'   => array(
					array(
						'fontFamily' => 'Cardo',
						'fontStyle'  => 'normal',
						'fontWeight' => '400',
						'src'        => array( WC()->plugin_url() . '/assets/fonts/cardo_normal_400.woff2' ),
					),
				),
			),
		);

		// Add WooCommerce fonts if they don't already exist.
		foreach ( $fonts_to_add as $font_to_add ) {
			$found      = false;
			$slug_index = null;
			foreach ( $font_data as $index => $font ) {
				// Theme presets may omit the name or use another one, so also match the same primary font family and slug.
				// Coming Soon patterns and saved templates use the bundled slugs, and need the theme to load the font files.
				if (
					( isset( $font['name'] ) && $font['name'] === $font_to_add['name'] )
					|| (
						isset( $font['fontFamily'], $font['slug'] )
						&& is_string( $font['fontFamily'] )
						&& $this->is_same_font_family( $font['fontFamily'], $font_to_add['fontFamily'] )
						&& $font['slug'] === $font_to_add['slug']
						&& is_array( $font['fontFace'] ?? null )
						&& $this->declares_font_files( $font['fontFace'] )
					)
				) {
					$found = true;
					break;
				}

				if ( null === $slug_index && ( $font['slug'] ?? null ) === $font_to_add['slug'] ) {
					$slug_index = $index;
				}
			}

			if ( $found ) {
				continue;
			}

			if ( null === $slug_index ) {
				$font_data[] = $font_to_add;
				continue;
			}

			// The theme already owns this slug, and a second preset with it would override the theme's CSS variable.
			// Only add the bundled font files when the theme preset is the same font without font files.
			$font = $font_data[ $slug_index ];
			if ( isset( $font['fontFamily'] ) && is_string( $font['fontFamily'] ) && $this->is_same_font_family( $font['fontFamily'], $font_to_add['fontFamily'] ) ) {
				$font_faces                           = is_array( $font['fontFace'] ?? null ) ? $font['fontFace'] : array();
				$font_data[ $slug_index ]['fontFace'] = array_merge( $font_faces, $font_to_add['fontFace'] );
			}
		}

		$new_data = array(
			'version'  => 1,
			'settings' => array(
				'typography' => array(
					'fontFamilies' => array(
						'theme' => $font_data,
					),
				),
			),
		);
		$theme_json->update_with( $new_data );
		return $theme_json;
	}

	/**
	 * Checks whether two CSS font family lists start with the same font family.
	 *
	 * @param string $font_family       CSS font family list.
	 * @param string $other_font_family CSS font family list to compare with.
	 * @return bool Whether the primary font families match, ignoring case and quotes.
	 */
	private function is_same_font_family( string $font_family, string $other_font_family ): bool {
		return 0 === strcasecmp( $this->first_font_family( $font_family ), $this->first_font_family( $other_font_family ) );
	}

	/**
	 * Gets the primary font family without optional surrounding quotes.
	 *
	 * @param string $font_family CSS font family list.
	 * @return string Primary font family.
	 */
	private function first_font_family( string $font_family ): string {
		return trim( trim( explode( ',', $font_family, 2 )[0] ), '"\'' );
	}

	/**
	 * Checks whether any font face declares font files.
	 *
	 * This does not check that WordPress accepts the faces. WordPress reports invalid faces itself.
	 *
	 * @param array[] $font_faces Font face definitions.
	 * @return bool Whether at least one face has a non-empty `src`.
	 */
	private function declares_font_files( array $font_faces ): bool {
		foreach ( $font_faces as $font_face ) {
			if ( ! empty( $font_face['src'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Enqueues the coming soon banner styles.
	 */
	public function enqueue_styles() {
		// Early exit if the user is not logged in as administrator / shop manager.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( $this->coming_soon_helper->is_site_live() ) {
			return;
		}

		wp_enqueue_style(
			'woocommerce-coming-soon',
			WC()->plugin_url() . '/assets/css/coming-soon' . ( is_rtl() ? '-rtl' : '' ) . '.css',
			array(),
			Constants::get_constant( 'WC_VERSION' )
		);
	}
}
