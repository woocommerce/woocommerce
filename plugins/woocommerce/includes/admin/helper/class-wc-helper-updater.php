<?php
/**
 * The update helper for WooCommerce.com plugins.
 *
 * @class WC_Helper_Updater
 * @package WooCommerce\Admin\Helper
 */

use Automattic\WooCommerce\Admin\PluginsHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_Helper_Updater Class
 *
 * Contains the logic to fetch available updates and hook into Core's update
 * routines to serve WooCommerce.com-provided packages.
 */
class WC_Helper_Updater {

	/**
	 * Prefix for the utm_campaign value of links in the message appended to Core's update row.
	 */
	private const CAMPAIGN_UPDATE_ROW = 'pu_plugin_screen';

	/**
	 * Prefix for the utm_campaign value of links in the notice row under an up-to-date plugin.
	 */
	private const CAMPAIGN_PLUGIN_ROW = 'pu_plugin_row';

	/**
	 * Loads the class, runs on init.
	 */
	public static function load() {
		add_action( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'transient_update_plugins' ), 21, 1 );
		add_action( 'pre_set_site_transient_update_themes', array( __CLASS__, 'transient_update_themes' ), 21, 1 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'upgrader_process_complete' ) );
		add_action( 'upgrader_pre_download', array( __CLASS__, 'block_expired_updates' ), 10, 2 );
		// Runs first, so a callback that serves the package can't install the update before this check.
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'block_update_needing_newer_wp' ), 1, 4 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'block_update_needing_newer_wc' ), 1, 4 );
		add_action( 'admin_init', array( __CLASS__, 'add_hook_for_modifying_update_notices' ) );
		// Late, so another callback can't switch the update back on.
		add_filter( 'auto_update_plugin', array( __CLASS__, 'skip_auto_update_needing_newer_wp' ), PHP_INT_MAX, 2 );
		add_filter( 'auto_update_theme', array( __CLASS__, 'skip_auto_update_needing_newer_wp' ), PHP_INT_MAX, 2 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'skip_auto_update_needing_newer_wc' ), PHP_INT_MAX, 2 );
		add_filter( 'auto_update_theme', array( __CLASS__, 'skip_auto_update_needing_newer_wc' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_prepare_themes_for_js', array( __CLASS__, 'add_theme_notice_for_update_needing_newer_wc' ) );
		add_filter( 'theme_auto_update_setting_template', array( __CLASS__, 'print_auto_update_on_hold_text_in_theme_template' ) );
		add_filter( 'plugin_auto_update_setting_html', array( __CLASS__, 'show_plugin_auto_update_on_hold' ), 10, 3 );
		add_filter( 'theme_auto_update_setting_html', array( __CLASS__, 'show_theme_auto_update_on_hold' ), 10, 2 );
	}

	/**
	 * Add the hook for modifying default WPCore update notices on the plugins management page.
	 */
	public static function add_hook_for_modifying_update_notices() {
		if ( ! WC_Woo_Update_Manager_Plugin::is_plugin_active() || ! WC_Helper::is_site_connected() ) {
			add_action( 'load-plugins.php', array( __CLASS__, 'setup_update_plugins_messages' ), 11 );
		}
		add_action( 'load-plugins.php', array( __CLASS__, 'setup_message_for_updates_needing_newer_wp' ), 11 );
		add_action( 'load-plugins.php', array( __CLASS__, 'setup_message_for_updates_needing_newer_wc' ), 11 );
		add_action( 'load-themes.php', array( __CLASS__, 'setup_theme_message_for_updates_needing_newer_wc' ), 11 );
		if ( WC_Helper::is_site_connected() ) {
			add_action( 'load-plugins.php', array( __CLASS__, 'setup_message_for_expired_and_expiring_subscriptions' ), 11 );
			add_action( 'load-plugins.php', array( __CLASS__, 'setup_message_for_plugins_without_subscription' ), 11 );
			add_action( 'after_plugin_row', array( __CLASS__, 'display_subscription_notice_for_woo_plugins' ), 10, 2 );
		} else {
			add_action( 'after_plugin_row', array( __CLASS__, 'display_connect_notice_for_woo_plugins' ), 10, 2 );
		}
	}

	/**
	 * Add the hook for modifying default WPCore update notices on the plugins management page.
	 * This is for plugins with expired or expiring subscriptions.
	 */
	public static function setup_message_for_expired_and_expiring_subscriptions() {
		foreach ( WC_Helper::get_local_woo_plugins() as $plugin ) {
			add_action( 'in_plugin_update_message-' . $plugin['_filename'], array( __CLASS__, 'display_notice_for_expired_and_expiring_subscriptions' ), 10, 2 );
		}
	}

	/**
	 * Add the hook for modifying default WPCore update notices on the plugins management page.
	 * This is for updates that need a newer WordPress than the site runs.
	 *
	 * @since 11.4.0
	 */
	public static function setup_message_for_updates_needing_newer_wp(): void {
		self::add_update_row_message( array( __CLASS__, 'display_notice_for_update_needing_newer_wp' ) );
	}

	/**
	 * Add the hook for modifying default WPCore update notices on the plugins management page.
	 * This is for updates that need a newer WooCommerce than the store runs.
	 *
	 * @since 11.5.0
	 */
	public static function setup_message_for_updates_needing_newer_wc(): void {
		self::add_update_row_message( array( __CLASS__, 'display_notice_for_update_needing_newer_wc' ) );
	}

	/**
	 * Runs on load-themes.php, adds the WooCommerce requirement message to the update rows of the network Themes screen.
	 *
	 * WordPress only prints these rows on multisite. The single-site Themes screen is covered by
	 * add_theme_notice_for_update_needing_newer_wc().
	 *
	 * @since 11.5.0
	 */
	public static function setup_theme_message_for_updates_needing_newer_wc(): void {
		foreach ( WC_Helper::get_local_woo_themes() as $theme ) {
			add_action( 'in_theme_update_message-' . $theme['_stylesheet'], array( __CLASS__, 'display_notice_for_update_needing_newer_wc' ), 10, 2 );
		}
	}

	/**
	 * Runs on wp_prepare_themes_for_js, explains on the Themes screen that a theme update needs a newer WooCommerce.
	 *
	 * The package is withheld for these updates, so WordPress only says the update is unavailable. Also adds the text
	 * print_auto_update_on_hold_text_in_theme_template() shows, for updates that need a newer WordPress or WooCommerce.
	 *
	 * @since 11.5.0
	 * @param mixed $prepared_themes Theme data for the Themes screen, keyed by stylesheet.
	 * @return mixed The theme data, with the texts added to each held-back theme.
	 */
	public static function add_theme_notice_for_update_needing_newer_wc( $prepared_themes ) {
		if ( ! is_array( $prepared_themes ) ) {
			return $prepared_themes;
		}

		$transient = get_site_transient( 'update_themes' );
		$offers    = is_object( $transient ) && isset( $transient->response ) && is_array( $transient->response ) ? $transient->response : array();

		foreach ( $offers as $stylesheet => $offer ) {
			$stylesheet   = (string) $stylesheet;
			$on_hold_text = self::get_auto_update_on_hold_text( $offer );
			if ( '' === $on_hold_text || ! is_array( $prepared_themes[ $stylesheet ] ?? null ) ) {
				continue;
			}

			if ( ! self::is_woo_update_offer( (object) array( 'theme' => $stylesheet ) ) ) {
				continue;
			}

			$prepared_themes[ $stylesheet ]['wcAutoUpdateOnHold'] = $on_hold_text;

			$requires = self::get_unmet_wc_requirement( $offer );
			if ( '' !== $requires && is_string( $prepared_themes[ $stylesheet ]['update'] ?? null ) ) {
				$prepared_themes[ $stylesheet ]['update'] .= '<p>' . self::kses_notice( self::get_wc_requirement_notice( $requires ) ) . '</p>';
			}
		}

		return $prepared_themes;
	}

	/**
	 * Hooks a callback into the update row of every local WooCommerce.com plugin.
	 *
	 * @since 11.5.0
	 * @param callable $callback The callback that prints the message.
	 */
	private static function add_update_row_message( callable $callback ): void {
		foreach ( WC_Helper::get_local_woo_plugins() as $plugin ) {
			add_action( 'in_plugin_update_message-' . $plugin['_filename'], $callback, 10, 2 );
		}
	}

	/**
	 * Add the hook for modifying default WPCore update notices on the plugins management page.
	 * This is for plugins without a subscription.
	 */
	public static function setup_message_for_plugins_without_subscription() {
		foreach ( WC_Helper::get_local_woo_plugins() as $plugin ) {
			add_action( 'in_plugin_update_message-' . $plugin['_filename'], array( __CLASS__, 'display_notice_for_plugins_without_subscription' ), 10, 2 );
		}
	}

	/**
	 * Runs in a cron thread, or in a visitor thread if triggered
	 * by _maybe_update_plugins(), or in an auto-update thread.
	 *
	 * @param object $transient The update_plugins transient object.
	 *
	 * @return object The same or a modified version of the transient.
	 */
	public static function transient_update_plugins( $transient ) {
		$update_data = self::get_update_data();

		foreach ( WC_Helper::get_local_woo_plugins() as $plugin ) {
			if ( empty( $update_data[ $plugin['_product_id'] ] ) ) {
				continue;
			}

			$data     = $update_data[ $plugin['_product_id'] ];
			$filename = $plugin['_filename'];

			$item = array(
				'id'             => 'woocommerce-com-' . $plugin['_product_id'],
				'slug'           => 'woocommerce-com-' . $data['slug'],
				'plugin'         => $filename,
				'new_version'    => $data['version'],
				'url'            => $data['url'],
				'package'        => '',
				'upgrade_notice' => $data['upgrade_notice'],
			);

			/**
			 * Filters the Woo plugin data before saving it in transient used for updates.
			 *
			 * @since 8.7.0
			 *
			 * @param array $item Plugin item to modify.
			 * @param array $data Subscription data fetched from Helper API for the plugin.
			 * @param int   $product_id Woo product id assigned to the plugin.
			 */
			$item = apply_filters( 'update_woo_com_subscription_details', $item, $data, $plugin['_product_id'] );
			$item = self::withhold_package_needing_newer_wc( $item, $data );

			if ( self::is_autoupdate_forced( $data, $item ) ) {
				$item['autoupdate'] = true;
			}

			if ( isset( $data['requires_php'] ) ) {
				$item['requires_php'] = $data['requires_php'];
			}

			$requires = self::get_required_wp_version( $data );
			if ( '' !== $requires ) {
				$item['requires'] = $requires;
			}

			if ( isset( $data['tested'] ) ) {
				$item['tested'] = $data['tested'];
			}

			if ( isset( $data['icons'] ) ) {
				$item['icons'] = $data['icons'];
			}

			if ( $transient instanceof stdClass ) {
				if ( version_compare( $plugin['Version'], $data['version'], '<' ) ) {
					$transient->response[ $filename ] = (object) $item;
					unset( $transient->no_update[ $filename ] );
				} else {
					$transient->no_update[ $filename ] = (object) $item;
					unset( $transient->response[ $filename ] );
				}
			}
		}

		if ( $transient instanceof stdClass ) {
			$translations            = self::get_translations_update_data();
			$transient->translations = array_merge( isset( $transient->translations ) ? $transient->translations : array(), $translations );
		}

		return $transient;
	}

	/**
	 * Runs on pre_set_site_transient_update_themes, provides custom
	 * packages for WooCommerce.com-hosted extensions.
	 *
	 * @param object $transient The update_themes transient object.
	 *
	 * @return object The same or a modified version of the transient.
	 */
	public static function transient_update_themes( $transient ) {
		$update_data = self::get_update_data();

		foreach ( WC_Helper::get_local_woo_themes() as $theme ) {
			if ( empty( $update_data[ $theme['_product_id'] ] ) ) {
				continue;
			}

			$data = $update_data[ $theme['_product_id'] ];
			$slug = $theme['_stylesheet'];

			$item = array(
				'theme'       => $slug,
				'new_version' => $data['version'],
				'url'         => $data['url'],
				'package'     => '',
			);

			/**
			 * Filters the Woo plugin data before saving it in transient used for updates.
			 *
			 * @since 8.7.0
			 *
			 * @param array $item Plugin item to modify.
			 * @param array $data Subscription data fetched from Helper API for the plugin.
			 * @param int   $product_id Woo product id assigned to the plugin.
			 */
			$item = apply_filters( 'update_woo_com_subscription_details', $item, $data, $theme['_product_id'] );
			$item = self::withhold_package_needing_newer_wc( $item, $data );

			if ( isset( $data['requires_php'] ) ) {
				$item['requires_php'] = $data['requires_php'];
			}

			// Core's theme update row and Updates screen read this and withhold the update.
			$requires = self::get_required_wp_version( $data );
			if ( '' !== $requires ) {
				$item['requires'] = $requires;
			}

			if ( self::is_autoupdate_forced( $data, $item ) ) {
				$item['autoupdate'] = true;
			}

			if ( version_compare( $theme['Version'], $data['version'], '<' ) ) {
				$transient->response[ $slug ] = $item;
			} else {
				unset( $transient->response[ $slug ] );
				$transient->checked[ $slug ] = $data['version'];
			}
		}

		return $transient;
	}

	/**
	 * Checks whether WooCommerce.com flagged this update to be installed automatically.
	 *
	 * Uses core's own `autoupdate` flag, the same one api.wordpress.org sets on WordPress.org
	 * plugins, so these updates follow the same path through WP_Automatic_Updater::should_update().
	 * The flag overrides the per-item setting and the site-wide plugins_auto_update_enabled and
	 * themes_auto_update_enabled switches. AUTOMATIC_UPDATER_DISABLED, disable_autoupdate and the
	 * auto_update_plugin and auto_update_theme filters still apply.
	 *
	 * The package checks are required: forcing an update that cannot be installed, either
	 * because no package was supplied or because the subscription expired, only produces a
	 * failed update email to every admin on the site.
	 *
	 * @since 11.2.0
	 * @param array $data Product data returned by the Helper API update check.
	 * @param array $item Update item built for the update transient.
	 * @return bool
	 */
	private static function is_autoupdate_forced( $data, $item ) {
		// The flag arrives from a remote response, so only a value that reads as boolean true
		// counts. A truthy string such as "false", or an array, must not trigger an install.
		if ( true !== filter_var( $data['autoupdate'] ?? null, FILTER_VALIDATE_BOOLEAN ) ) {
			return false;
		}

		if ( empty( $item['package'] ) || ! is_string( $item['package'] ) ) {
			return false;
		}

		return 0 !== strpos( $item['package'], 'woocommerce-com-expired-' );
	}

	/**
	 * Gets the minimum WordPress version an update needs, from an update-check product or an update offer.
	 *
	 * The value arrives from a remote response or from a filtered update offer, so anything that
	 * isn't a version number, optionally with a pre-release suffix such as -RC1, is treated as no requirement.
	 *
	 * @since 11.4.0
	 * @param array $data Update-check product data, or an update offer cast to an array.
	 * @return string The version, or an empty string when there is none.
	 */
	private static function get_required_wp_version( $data ): string {
		return self::sanitize_required_version( is_array( $data ) ? ( $data['requires'] ?? null ) : null );
	}

	/**
	 * Gets the minimum WooCommerce version an update needs, from an update-check product or an update offer.
	 *
	 * @since 11.5.0
	 * @param array $data Update-check product data, or an update offer cast to an array.
	 * @return string The version, or an empty string when there is none.
	 */
	private static function get_required_wc_version( $data ): string {
		return self::sanitize_required_version( is_array( $data ) ? ( $data['requires_wc'] ?? null ) : null );
	}

	/**
	 * Returns a required version from a remote response or a filtered update offer, if it is a version number.
	 *
	 * Anything else, including a version with text around it, is treated as no requirement.
	 *
	 * @since 11.5.0
	 * @param mixed $requires The value to check.
	 * @return string The version, optionally with a pre-release suffix such as -RC1, or an empty string.
	 */
	private static function sanitize_required_version( $requires ): string {
		if ( ! is_string( $requires ) && ! is_int( $requires ) && ! is_float( $requires ) ) {
			return '';
		}

		$requires = trim( (string) $requires );

		return 1 === preg_match( '/^\d+(\.\d+){0,3}(-[0-9A-Za-z.]+)?$/', $requires ) ? $requires : '';
	}

	/**
	 * Gets the WooCommerce version an update needs, when the store runs an older one.
	 *
	 * A pre-release of the required version meets it, so a store on 10.3.0-beta.1 can install an
	 * update that needs 10.3.
	 *
	 * @internal For use by WooCommerce.com integration code only.
	 * @since 11.5.0
	 * @param mixed $offer Update-check product data, or an update offer: an object for plugins, an array for themes.
	 * @return string The version the store doesn't meet, or an empty string when it meets the requirement or there is none.
	 */
	public static function get_unmet_wc_requirement( $offer ): string {
		$requires = self::get_required_wc_version( is_object( $offer ) ? get_object_vars( $offer ) : $offer );
		if ( '' === $requires ) {
			return '';
		}

		$version = explode( '-', (string) WC()->version, 2 )[0];

		return version_compare( $version, $requires, '>=' ) ? '' : $requires;
	}

	/**
	 * Copies the WooCommerce requirement into an update item, and removes its package when the store doesn't meet it.
	 *
	 * WordPress doesn't know this requirement. Without a package, its update rows show no "update now"
	 * link, and an update started another way stops in block_update_needing_newer_wc().
	 *
	 * @since 11.5.0
	 * @param array $item Update item built for the update transient.
	 * @param array $data Product data returned by the Helper API update check.
	 * @return array The item.
	 */
	private static function withhold_package_needing_newer_wc( $item, $data ): array {
		$item = is_array( $item ) ? $item : array();

		$requires_wc = self::get_required_wc_version( $data );
		if ( '' === $requires_wc ) {
			return $item;
		}

		$item['requires_wc'] = $requires_wc;
		if ( '' !== self::get_unmet_wc_requirement( $item ) ) {
			$item['package'] = '';
			// WC_Install::clear_update_offers() looks for this after a WooCommerce update.
			$item['requires_wc_unmet'] = true;
		}

		return $item;
	}

	/**
	 * Gets the WordPress version an update offer needs, when the site runs an older one.
	 *
	 * @since 11.4.0
	 * @param mixed $offer The update offer: an object for plugins, an array for themes.
	 * @return string The version the site doesn't meet, or an empty string when it meets the requirement or there is none.
	 */
	private static function get_unmet_wp_requirement( $offer ): string {
		$requires = self::get_required_wp_version( is_object( $offer ) ? get_object_vars( $offer ) : $offer );

		return is_wp_version_compatible( $requires ) ? '' : $requires;
	}

	/**
	 * Skips an automatic update to a WooCommerce.com extension version that needs a newer WordPress.
	 *
	 * Core's auto-updater checks only the PHP requirement, and the single-item upgrade it runs skips
	 * the requirement check a manual update gets. Without this, an auto-update or a forced update
	 * installs a version the site can't run, and leaves it active.
	 *
	 * @since 11.4.0
	 * @param bool|null $update Whether to update the item.
	 * @param mixed     $item   The update offer.
	 * @return bool|null False when the update needs a newer WordPress, otherwise $update unchanged.
	 */
	public static function skip_auto_update_needing_newer_wp( $update, $item ) {
		return self::skip_auto_update_with_unmet_requirement( $update, $item, self::get_unmet_wp_requirement( $item ) );
	}

	/**
	 * Skips an automatic update to a WooCommerce.com extension version that needs a newer WooCommerce.
	 *
	 * The package is already withheld for these updates. Skipping them too avoids a failed update
	 * email to every admin, and covers an offer whose package another plugin filled in later.
	 *
	 * @since 11.5.0
	 * @param bool|null $update Whether to update the item.
	 * @param mixed     $item   The update offer.
	 * @return bool|null False when the update needs a newer WooCommerce, otherwise $update unchanged.
	 */
	public static function skip_auto_update_needing_newer_wc( $update, $item ) {
		return self::skip_auto_update_with_unmet_requirement( $update, $item, self::get_unmet_wc_requirement( $item ) );
	}

	/**
	 * Turns an automatic update off when it is for a WooCommerce.com extension and has a requirement the site doesn't meet.
	 *
	 * It only turns an update off, so a null "not decided" stays null for core's settings screens.
	 *
	 * @since 11.5.0
	 * @param bool|null $update   Whether to update the item.
	 * @param mixed     $item     The update offer.
	 * @param string    $requires The version the site doesn't meet, or an empty string.
	 * @return bool|null False when the update is turned off, otherwise $update unchanged.
	 */
	private static function skip_auto_update_with_unmet_requirement( $update, $item, string $requires ) {
		if ( ! $update || '' === $requires || ! is_object( $item ) ) {
			return $update;
		}

		return self::is_woo_update_offer( $item ) ? false : $update;
	}

	/**
	 * Checks whether an update offer is for a locally installed WooCommerce.com extension.
	 *
	 * @since 11.4.0
	 * @param object $item The update offer.
	 * @return bool
	 */
	private static function is_woo_update_offer( $item ): bool {
		if ( isset( $item->plugin ) && is_string( $item->plugin ) ) {
			return array_key_exists( $item->plugin, WC_Helper::get_local_woo_plugins() );
		}

		if ( isset( $item->theme ) && is_string( $item->theme ) ) {
			return in_array( $item->theme, wp_list_pluck( WC_Helper::get_local_woo_themes(), '_stylesheet' ), true );
		}

		return false;
	}

	/**
	 * Runs on plugin_auto_update_setting_html, says on the Plugins screen when a WooCommerce.com update is on hold.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param mixed $html        HTML of the plugin's auto-updates cell.
	 * @param mixed $plugin_file Path to the plugin file, relative to the plugins directory.
	 * @param mixed $plugin_data Plugin data, merged with its update offer.
	 * @return mixed The HTML, with the update time replaced when the update is on hold.
	 */
	public static function show_plugin_auto_update_on_hold( $html, $plugin_file = '', $plugin_data = array() ) {
		$text = self::get_auto_update_on_hold_text( $plugin_data );
		if ( '' === $text || ! self::is_woo_update_offer( (object) array( 'plugin' => $plugin_file ) ) ) {
			return $html;
		}

		return self::does_wp_say_auto_updates_cannot_run( WP_PLUGIN_DIR ) ? $html : self::replace_auto_update_time( $html, $text );
	}

	/**
	 * Runs on theme_auto_update_setting_html, says on the network Themes screen when a WooCommerce.com update is on hold.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param mixed $html       HTML of the theme's auto-updates cell.
	 * @param mixed $stylesheet Directory name of the theme.
	 * @return mixed The HTML, with the update time replaced when the update is on hold.
	 */
	public static function show_theme_auto_update_on_hold( $html, $stylesheet = '' ) {
		$text = self::get_auto_update_on_hold_text( self::get_woo_update_offer( array( 'theme' => $stylesheet ) ) );
		if ( '' === $text || self::does_wp_say_auto_updates_cannot_run( get_theme_root() ) ) {
			return $html;
		}

		return self::replace_auto_update_time( $html, $text );
	}

	/**
	 * Runs on theme_auto_update_setting_template, prints a theme's on-hold text instead of the update time when it has one.
	 *
	 * @internal
	 * @since 11.6.0
	 * @param mixed $template JavaScript template the single-site Themes screen uses for every theme.
	 * @return mixed The template, unchanged when its markup isn't the expected one or automatic updates can't run.
	 */
	public static function print_auto_update_on_hold_text_in_theme_template( $template ) {
		if ( ! is_string( $template ) || self::does_wp_say_auto_updates_cannot_run( get_theme_root() ) ) {
			return $template;
		}

		return preg_replace(
			'~(<span class="auto-update-time hidden">\s*<# } #>\s*<br />\s*)([^<\s][^<]*)(</span>)~',
			'$1<# if ( data.wcAutoUpdateOnHold ) { #>{{ data.wcAutoUpdateOnHold }}<# } else { #>$2<# } #>$3',
			$template,
			1
		) ?? $template;
	}

	/**
	 * Gets the text saying what an automatic update waits for.
	 *
	 * @since 11.6.0
	 * @param mixed $offer The update offer.
	 * @return string The text, or an empty string when the site meets the update's requirements.
	 */
	private static function get_auto_update_on_hold_text( $offer ): string {
		$needs_wp = '' !== self::get_unmet_wp_requirement( $offer );
		$needs_wc = '' !== self::get_unmet_wc_requirement( $offer );

		if ( $needs_wp && $needs_wc ) {
			return __( 'Automatic update on hold until WordPress and WooCommerce are updated.', 'woocommerce' );
		}

		if ( $needs_wp ) {
			return __( 'Automatic update on hold until WordPress is updated.', 'woocommerce' );
		}

		if ( $needs_wc ) {
			return __( 'Automatic update on hold until WooCommerce is updated.', 'woocommerce' );
		}

		return '';
	}

	/**
	 * Checks whether WordPress shows that automatic updates can't run on this site, which matters more than the on-hold text.
	 *
	 * Makes the same checks as wp_get_auto_update_message(), which only has these messages since WordPress 7.2.
	 *
	 * @since 11.6.0
	 * @param string $context Directory the update would be installed in.
	 * @return bool
	 */
	private static function does_wp_say_auto_updates_cannot_run( string $context ): bool {
		if ( version_compare( get_bloginfo( 'version' ), '7.2', '<' ) ) {
			return false;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		return ! ( new Automatic_Upgrader_Skin() )->request_filesystem_credentials( false, $context )
			|| ( new WP_Automatic_Updater() )->is_vcs_checkout( $context );
	}

	/**
	 * Replaces the update time in an auto-updates cell, keeping its element because WordPress shows and hides it with the toggle.
	 *
	 * @since 11.6.0
	 * @param mixed  $html HTML of the cell.
	 * @param string $text The text to show instead.
	 * @return mixed The HTML, unchanged when the element isn't there or has more than text in it.
	 */
	private static function replace_auto_update_time( $html, string $text ) {
		if ( ! is_string( $html ) ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		if ( ! $processor->next_tag( array( 'class_name' => 'auto-update-time' ) ) || ! $processor->next_token() || '#text' !== $processor->get_token_type() ) {
			return $html;
		}

		$processor->set_modifiable_text( $text );
		$processor->next_token();

		// Text followed by another element is another plugin's markup.
		return $processor->is_tag_closer() ? $processor->get_updated_html() : $html;
	}

	/**
	 * Runs on in_plugin_update_message-{file-name}, explains that an update needs a newer WordPress.
	 *
	 * Core's plugin update row only reads the PHP requirement, so it offers "update now" for a
	 * version that will fail to install.
	 *
	 * @since 11.4.0
	 * @param array  $plugin_data An array of plugin metadata.
	 * @param object $response    An object of metadata about the available plugin update.
	 * @return void
	 */
	public static function display_notice_for_update_needing_newer_wp( $plugin_data, $response ) {
		$requires = self::get_unmet_wp_requirement( $response );
		if ( '' === $requires ) {
			return;
		}

		self::print_update_row_message( self::get_wp_requirement_notice( $requires ) );
	}

	/**
	 * Message saying an update needs a newer WordPress, telling users who can update it to do so first.
	 *
	 * The HTML version links to the WordPress Updates screen. The plain-text version is for errors,
	 * which callers may show as text.
	 *
	 * @since 11.4.0
	 * @param string $requires The minimum WordPress version the update needs.
	 * @param bool   $as_html  Whether to return HTML with a link, or plain text.
	 * @return string
	 */
	private static function get_wp_requirement_notice( string $requires, bool $as_html = true ): string {
		$notice = sprintf(
			/* translators: 1: WordPress version the update needs, 2: WordPress version the site runs. */
			__( 'This update needs WordPress %1$s or later, and this site runs WordPress %2$s.', 'woocommerce' ),
			$as_html ? esc_html( $requires ) : $requires,
			$as_html ? esc_html( wp_get_wp_version() ) : wp_get_wp_version()
		);

		if ( ! current_user_can( 'update_core' ) ) {
			return $notice;
		}

		if ( ! $as_html ) {
			return $notice . ' ' . __( 'Update WordPress first.', 'woocommerce' );
		}

		return $notice . ' ' . sprintf(
			/* translators: %s: URL of the WordPress Updates screen. */
			__( '<a href="%s">Update WordPress</a> first.', 'woocommerce' ),
			esc_url( self_admin_url( 'update-core.php' ) )
		);
	}

	/**
	 * Runs on in_plugin_update_message-{file-name}, explains that an update needs a newer WooCommerce.
	 *
	 * @since 11.5.0
	 * @param array  $plugin_data An array of plugin metadata.
	 * @param object $response    An object of metadata about the available plugin update.
	 * @return void
	 */
	public static function display_notice_for_update_needing_newer_wc( $plugin_data, $response ) {
		unset( $plugin_data ); // Avoid parameter not used PHPCS errors.

		$requires = self::get_unmet_wc_requirement( $response );
		if ( '' === $requires ) {
			return;
		}

		self::print_update_row_message( self::get_wc_requirement_notice( $requires ) );
	}

	/**
	 * Message saying an update needs a newer WooCommerce, telling users who can update it to do so first.
	 *
	 * The HTML version links to the WordPress Updates screen. The plain-text version is for errors,
	 * which callers may show as text.
	 *
	 * @since 11.5.0
	 * @param string $requires The minimum WooCommerce version the update needs.
	 * @param bool   $as_html  Whether to return HTML with a link, or plain text.
	 * @return string
	 */
	private static function get_wc_requirement_notice( string $requires, bool $as_html = true ): string {
		$version = (string) WC()->version;
		$notice  = sprintf(
			/* translators: 1: WooCommerce version the update needs, 2: WooCommerce version the store runs. */
			__( 'This update needs WooCommerce %1$s or later, and this store runs WooCommerce %2$s.', 'woocommerce' ),
			$as_html ? esc_html( $requires ) : $requires,
			$as_html ? esc_html( $version ) : $version
		);

		if ( ! current_user_can( 'update_plugins' ) ) {
			return $notice;
		}

		if ( ! $as_html ) {
			return $notice . ' ' . __( 'Update WooCommerce first.', 'woocommerce' );
		}

		return $notice . ' ' . sprintf(
			/* translators: %s: URL of the WordPress Updates screen. */
			__( '<a href="%s">Update WooCommerce</a> first.', 'woocommerce' ),
			esc_url( self_admin_url( 'update-core.php' ) )
		);
	}

	/**
	 * Runs on load-plugins.php, adds a hook to show a custom plugin update message for WooCommerce.com hosted plugins.
	 *
	 * @return void.
	 */
	public static function setup_update_plugins_messages() {
		$is_site_connected = WC_Helper::is_site_connected();
		foreach ( WC_Helper::get_local_woo_plugins() as $plugin ) {
			$filename = $plugin['_filename'];
			if ( $is_site_connected ) {
				add_action( 'in_plugin_update_message-' . $filename, array( __CLASS__, 'add_install_marketplace_plugin_message' ), 10, 2 );
			} else {
				add_action( 'in_plugin_update_message-' . $filename, array( __CLASS__, 'add_connect_woocom_plugin_message' ) );
			}
		}
	}

	/**
	 * Runs on in_plugin_update_message-{file-name}, show a message to connect to woocommerce.com for unconnected stores
	 *
	 * @return void.
	 */
	public static function add_connect_woocom_plugin_message() {
		self::print_update_row_message( self::get_connect_notice( self::CAMPAIGN_UPDATE_ROW ) );
	}

	/**
	 * Append a message to the update row Core renders for a plugin.
	 *
	 * Core has already printed its own sentence, so the message is preceded by a space.
	 *
	 * @since 11.2.0
	 *
	 * @param string $notice The notice text, which may contain a single link.
	 *
	 * @return void
	 */
	private static function print_update_row_message( string $notice ): void {
		if ( '' === $notice ) {
			return;
		}

		echo ' ' . self::kses_notice( $notice ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kses_notice() escapes.
	}

	/**
	 * Strip a notice down to text and a link with a class.
	 *
	 * @since 11.2.0
	 *
	 * @param string $notice The notice HTML.
	 *
	 * @return string
	 */
	private static function kses_notice( string $notice ): string {
		return wp_kses(
			$notice,
			array(
				'a' => array(
					'href'  => array(),
					'class' => array(),
				),
			)
		);
	}

	/**
	 * Message asking an unconnected store to connect to WooCommerce.com.
	 *
	 * @since 11.2.0
	 *
	 * @param string $campaign_prefix Prefix for the link's utm_campaign value.
	 *
	 * @return string
	 */
	private static function get_connect_notice( string $campaign_prefix ): string {
		$connect_page_url = add_query_arg(
			array(
				'page'         => 'wc-admin',
				'tab'          => 'my-subscriptions',
				'path'         => rawurlencode( '/extensions' ),
				'utm_source'   => 'pu',
				'utm_campaign' => $campaign_prefix . '_connect',
			),
			admin_url( 'admin.php' )
		);

		return sprintf(
			/* translators: 1: URL of the WooCommerce.com connect page */
			__( 'Extension distributed via WooCommerce.com. <a href="%1$s" class="woocommerce-connect-your-store">Connect your store</a> for security updates, product improvements, and support.', 'woocommerce' ),
			esc_url( $connect_page_url )
		);
	}

	/**
	 * Product ID of the WooCommerce.com plugin a row notice applies to.
	 *
	 * Returns 0 when the row should get no notice: the plugin isn't WooCommerce.com hosted, the
	 * screen is one Core renders no update rows on, or Core already renders an update row for it,
	 * which the in_plugin_update_message-{file-name} handlers append their own message to.
	 *
	 * @since 11.2.0
	 *
	 * @param string $plugin_file Path to the plugin file relative to the plugins directory.
	 * @param array  $plugin_data An array of plugin metadata.
	 *
	 * @return int
	 */
	private static function get_product_id_for_plugin_row_notice( $plugin_file, $plugin_data ): int {
		global $wp_list_table;

		// Core skips its own update rows for these users, so there is nothing to act on here either.
		if ( is_null( $wp_list_table ) || ! current_user_can( 'update_plugins' ) ) {
			return 0;
		}

		// On multisite, plugins are managed from the network admin, and Core renders no update rows on a sub-site's screen.
		if ( is_multisite() && ! is_network_admin() ) {
			return 0;
		}

		if ( empty( $plugin_data['Woo'] ) ) {
			return 0;
		}

		// The Update Manager is what delivers the updates these notices are about, so prompting on its own row reads as circular.
		if ( WC_Woo_Update_Manager_Plugin::WOO_UPDATE_MANAGER_PLUGIN_MAIN_FILE === $plugin_file ) {
			return 0;
		}

		$woo_plugins = WC_Helper::get_local_woo_plugins();
		if ( ! isset( $woo_plugins[ $plugin_file ] ) ) {
			return 0;
		}

		$updates = get_site_transient( 'update_plugins' );
		if ( isset( $updates->response[ $plugin_file ] ) ) {
			return 0;
		}

		return (int) $woo_plugins[ $plugin_file ]['_product_id'];
	}

	/**
	 * Print a notice row underneath a plugin row, styled like the update rows Core renders.
	 *
	 * @since 11.2.0
	 *
	 * @param string $plugin_file Path to the plugin file relative to the plugins directory.
	 * @param string $row_type    Value for the data-plugin-row-type attribute.
	 * @param string $notice      The notice text, which may contain a single link.
	 *
	 * @return void
	 */
	private static function print_plugin_row_notice( $plugin_file, $row_type, $notice ): void {
		global $wp_list_table;

		printf(
			'<tr class="plugin-update-tr %1$s" data-plugin="%2$s" data-plugin-row-type="%3$s"><td colspan="%4$s" class="plugin-update colspanchange"><div class="update-message notice inline notice-warning notice-alt"><p>%5$s</p></div></td></tr>',
			esc_attr( ( is_network_admin() ? is_plugin_active_for_network( $plugin_file ) : is_plugin_active( $plugin_file ) ) ? 'active' : 'inactive' ),
			esc_attr( $plugin_file ),
			esc_attr( $row_type ),
			esc_attr( (string) $wp_list_table->get_column_count() ),
			self::kses_notice( $notice ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kses_notice() escapes.
		);
	}

	/**
	 * Runs on after_plugin_row, show a connect message on WooCommerce.com plugin rows that Core
	 * renders no update notice for.
	 *
	 * Core only renders its update row -- and with it the message appended by
	 * add_connect_woocom_plugin_message() -- when an update is pending, so an up-to-date plugin
	 * gives an unconnected store no indication that it won't receive updates.
	 *
	 * @since 11.2.0
	 *
	 * @param string $plugin_file Path to the plugin file relative to the plugins directory.
	 * @param array  $plugin_data An array of plugin metadata.
	 *
	 * @return void
	 */
	public static function display_connect_notice_for_woo_plugins( $plugin_file, $plugin_data ): void {
		if ( 0 === self::get_product_id_for_plugin_row_notice( $plugin_file, $plugin_data ) ) {
			return;
		}

		self::print_plugin_row_notice( $plugin_file, 'woo-connect-notice', self::get_connect_notice( self::CAMPAIGN_PLUGIN_ROW ) );
	}

	/**
	 * Runs on after_plugin_row, show a subscription message on WooCommerce.com plugin rows that
	 * Core renders no update notice for.
	 *
	 * Rows that do have an update are covered by the in_plugin_update_message-{file-name} handlers.
	 * Without one, a plugin whose subscription is missing, expired, or lapsing says nothing at all.
	 *
	 * @since 11.2.0
	 *
	 * @param string $plugin_file Path to the plugin file relative to the plugins directory.
	 * @param array  $plugin_data An array of plugin metadata.
	 *
	 * @return void
	 */
	public static function display_subscription_notice_for_woo_plugins( $plugin_file, $plugin_data ): void {
		$product_id = self::get_product_id_for_plugin_row_notice( $plugin_file, $plugin_data );
		if ( 0 === $product_id ) {
			return;
		}

		$notice = self::get_subscription_notice( $product_id, self::get_product_page_url( $plugin_file ), self::CAMPAIGN_PLUGIN_ROW );
		if ( '' === $notice ) {
			return;
		}

		self::print_plugin_row_notice( $plugin_file, 'woo-subscription-notice', $notice );
	}

	/**
	 * Message for a product's subscription state, or an empty string when there is nothing to say.
	 *
	 * Resolves the product's subscriptions once and hands them to whichever message needs them,
	 * so a screen full of WooCommerce.com plugins doesn't filter the whole list twice per row.
	 *
	 * @since 11.2.0
	 *
	 * @param int    $product_id       WooCommerce.com product ID.
	 * @param string $product_page_url WooCommerce.com product page URL, or an empty string.
	 * @param string $campaign_prefix  Prefix for the link's utm_campaign value.
	 *
	 * @return string
	 */
	private static function get_subscription_notice( int $product_id, string $product_page_url, string $campaign_prefix ): string {
		// While the last subscriptions fetch is still failing, the list is stale or empty, so a
		// missing subscription would be a guess rather than a fact.
		if ( null !== WC_Helper::get_api_error() ) {
			return '';
		}

		$subscriptions = self::get_subscriptions_for_product( $product_id );
		if ( empty( $subscriptions ) ) {
			return self::get_purchase_notice( $product_id, $product_page_url, $campaign_prefix );
		}

		return self::get_renewal_notice( $subscriptions, $campaign_prefix );
	}

	/**
	 * Every subscription the account holds for a product.
	 *
	 * Read straight from get_subscriptions() so the per-request static caches in
	 * get_installed_subscriptions() and get_unconnected_subscriptions() don't pin the first
	 * result for the rest of the request.
	 *
	 * @since 11.2.0
	 *
	 * @param int $product_id WooCommerce.com product ID.
	 *
	 * @return array
	 */
	private static function get_subscriptions_for_product( int $product_id ): array {
		return wp_list_filter( WC_Helper::get_subscriptions(), array( 'product_id' => $product_id ) );
	}

	/**
	 * Active WooCommerce.com plugins that have no subscription on this store.
	 *
	 * A connected store uses the same check as the Plugins screen "Subscribe" notice. A store that
	 * isn't connected has no subscription for any of them. Returns null when an active plugin needs
	 * checking but the subscription list is unknown: the last fetch failed (for example, rate limited),
	 * or it isn't cached and $fetch is false.
	 *
	 * @since 11.3.0
	 *
	 * @param bool $fetch Whether to fetch the subscription list from WooCommerce.com when it isn't cached.
	 *                    False keeps this call local; a page that can't afford to block passes it.
	 * @return array|null Plugin data from WC_Helper::get_local_woo_plugins(), keyed by plugin file.
	 */
	public static function get_plugins_without_subscription( bool $fetch = true ): ?array {
		$plugins = array_filter(
			WC_Helper::get_local_woo_plugins(),
			static function ( $plugin_file ) {
				return WC_Woo_Update_Manager_Plugin::WOO_UPDATE_MANAGER_PLUGIN_MAIN_FILE !== $plugin_file
					&& is_plugin_active( $plugin_file );
			},
			ARRAY_FILTER_USE_KEY
		);

		if ( empty( $plugins ) || ! WC_Helper::is_site_connected() ) {
			return $plugins;
		}

		if ( ! $fetch && ! WC_Helper::has_cached_subscriptions() ) {
			return null;
		}

		$plugins = array_filter(
			$plugins,
			static function ( $plugin ) {
				return empty( self::get_subscriptions_for_product( $plugin['_product_id'] ) );
			}
		);

		// Read after the subscriptions fetch above, so a failure from it is already recorded.
		if ( null !== WC_Helper::get_api_error() ) {
			return null;
		}

		return $plugins;
	}

	/**
	 * WooCommerce.com product page URL for a plugin, from the update data Core already holds.
	 *
	 * @since 11.2.0
	 *
	 * @param string $plugin_file Path to the plugin file relative to the plugins directory.
	 *
	 * @return string The product page URL, or an empty string when the update data carries none.
	 */
	private static function get_product_page_url( $plugin_file ): string {
		$updates = get_site_transient( 'update_plugins' );

		return self::get_product_page_url_from_update_response( $updates->no_update[ $plugin_file ] ?? $updates->response[ $plugin_file ] ?? null );
	}

	/**
	 * WooCommerce.com product page URL carried by an update response, or an empty string.
	 *
	 * @since 11.2.0
	 *
	 * @param mixed $response Update response from the update_plugins transient.
	 *
	 * @return string
	 */
	private static function get_product_page_url_from_update_response( $response ): string {
		return is_object( $response ) && ! empty( $response->url ) ? (string) $response->url : '';
	}

	/**
	 * Message for a plugin whose product the connected account holds no subscription for.
	 *
	 * Links to the product page so the reader can see what a subscription covers before buying.
	 * Falls back to the cart when the update data carries no product URL.
	 *
	 * @since 11.2.0
	 *
	 * @param int    $product_id       WooCommerce.com product ID.
	 * @param string $product_page_url WooCommerce.com product page URL, or an empty string.
	 * @param string $campaign_prefix  Prefix for the link's utm_campaign value.
	 *
	 * @return string
	 */
	private static function get_purchase_notice( int $product_id, string $product_page_url, string $campaign_prefix ): string {
		$purchase_link = '' !== $product_page_url
			? add_query_arg(
				array(
					'utm_source'   => 'pu',
					'utm_campaign' => $campaign_prefix . '_purchase',
				),
				$product_page_url
			)
			: add_query_arg(
				array(
					'add-to-cart'  => $product_id,
					'utm_source'   => 'pu',
					'utm_campaign' => $campaign_prefix . '_purchase',
				),
				PluginsHelper::WOO_CART_PAGE_URL
			);

		return sprintf(
			/* translators: 1: URL of the WooCommerce.com product page */
			__( 'You don\'t have an active subscription for this product. <a href="%1$s" class="woocommerce-purchase-subscription">Subscribe</a> now for security updates, product improvements, and support.', 'woocommerce' ),
			esc_url( $purchase_link )
		);
	}

	/**
	 * Message for a plugin whose subscription has expired or is lapsing.
	 *
	 * Returns an empty string for a subscription that needs no action.
	 *
	 * @since 11.2.0
	 *
	 * @param array  $subscriptions   Every subscription the account holds for the product.
	 * @param string $campaign_prefix Prefix for the link's utm_campaign value.
	 *
	 * @return string
	 */
	private static function get_renewal_notice( array $subscriptions, string $campaign_prefix ): string {
		list( $expired_subscription, $expiring_subscription ) = self::get_renewable_subscriptions( $subscriptions );

		if ( ! empty( $expired_subscription ) ) {
			return sprintf(
				/* translators: 1: URL of the WooCommerce.com cart set up to renew the subscription */
				__( 'Your subscription for this extension has expired. <a href="%1$s" class="woocommerce-renew-subscription">Renew your subscription</a> for security updates, product improvements, and support.', 'woocommerce' ),
				esc_url( self::get_renew_link( $expired_subscription, $campaign_prefix . '_renew' ) )
			);
		}

		if ( ! empty( $expiring_subscription ) ) {
			$autorenew_link = add_query_arg(
				array(
					'utm_source'   => 'pu',
					'utm_campaign' => $campaign_prefix . '_enable_autorenew',
				),
				PluginsHelper::WOO_SUBSCRIPTION_PAGE_URL
			);

			// Auto-renew still needs turning on when the record carries no usable expiry; only
			// the date is unknown, so name everything except the day.
			if ( ! is_numeric( $expiring_subscription['expires'] ?? null ) ) {
				return sprintf(
					/* translators: 1: URL of the My Subscriptions page */
					__( 'Your subscription for this extension expires soon. <a href="%1$s" class="woocommerce-enable-autorenew">Enable auto-renew</a> to keep getting updates and support.', 'woocommerce' ),
					esc_url( $autorenew_link )
				);
			}

			return sprintf(
				/* translators: 1: Expiry date, 2: URL of the My Subscriptions page */
				__( 'Your subscription for this extension expires on %1$s. <a href="%2$s" class="woocommerce-enable-autorenew">Enable auto-renew</a> to keep getting updates and support.', 'woocommerce' ),
				wp_date( get_option( 'date_format' ), (int) $expiring_subscription['expires'] ),
				esc_url( $autorenew_link )
			);
		}

		return '';
	}

	/**
	 * Product ID carried by an update response WooCommerce wrote, or 0 for anything else.
	 *
	 * The updater sets the ID to "woocommerce-com-<product ID>". A filter can replace the
	 * response, so anything that does not match exactly is treated as not ours rather than
	 * having its digits scraped out.
	 *
	 * @since 11.2.0
	 *
	 * @param mixed $response Update response from the update_plugins transient.
	 *
	 * @return int
	 */
	private static function get_product_id_from_update_response( $response ): int {
		if ( ! is_object( $response ) || ! isset( $response->id ) || ! is_string( $response->id ) ) {
			return 0;
		}

		$prefix = 'woocommerce-com-';
		if ( 0 !== strpos( $response->id, $prefix ) ) {
			return 0;
		}

		$product_id = substr( $response->id, strlen( $prefix ) );

		return ctype_digit( $product_id ) ? (int) $product_id : 0;
	}

	/**
	 * Cart link that renews one specific subscription.
	 *
	 * A plain add-to-cart link would buy a new subscription instead. This is the same link the
	 * My Subscriptions screen and the product usage notice use. Renewing needs the product key
	 * and the order ID; a record missing either gets the add-to-cart link, which still works.
	 *
	 * @since 11.2.0
	 *
	 * @param array  $subscription Subscription record from the WooCommerce.com API.
	 * @param string $campaign     utm_campaign value for the link.
	 *
	 * @return string
	 */
	private static function get_renew_link( array $subscription, string $campaign ): string {
		$product_id  = $subscription['product_id'];
		$product_key = $subscription['product_key'] ?? '';
		$order_id    = $subscription['order_id'] ?? '';

		// The same shape check filter_valid_subscriptions() applies to the product ID.
		$has_order_id = ( is_int( $order_id ) || ( is_string( $order_id ) && ctype_digit( $order_id ) ) ) && 0 < (int) $order_id;

		if ( ! is_string( $product_key ) || '' === $product_key || ! $has_order_id ) {
			return add_query_arg(
				array(
					'add-to-cart'  => $product_id,
					'utm_source'   => 'pu',
					'utm_campaign' => $campaign,
				),
				PluginsHelper::WOO_CART_PAGE_URL
			);
		}

		return add_query_arg(
			array(
				'renew_product' => $product_id,
				'product_key'   => $product_key,
				'order_id'      => $order_id,
				'utm_source'    => 'pu',
				'utm_campaign'  => $campaign,
			),
			PluginsHelper::WOO_CART_PAGE_URL
		);
	}

	/**
	 * Runs on in_plugin_update_message-{file-name}, show a message to install the Woo Marketplace plugin, on plugin update notification,
	 * if the Woo Marketplace plugin isn't already installed.
	 *
	 * @param object $plugin_data TAn array of plugin metadata.
	 * @param object $response  An object of metadata about the available plugin update.
	 *
	 * @return void.
	 */
	public static function add_install_marketplace_plugin_message( $plugin_data, $response ) {
		if ( ! empty( $response->package ) || WC_Woo_Update_Manager_Plugin::is_plugin_active() ) {
			return;
		}

		// The Update Manager wouldn't make this update available, so only the WooCommerce requirement is shown.
		if ( '' !== self::get_unmet_wc_requirement( $response ) ) {
			return;
		}

		if ( ! WC_Woo_Update_Manager_Plugin::is_plugin_installed() ) {
			if ( WC_Woo_Update_Manager_Plugin::needs_manual_install() ) {
				/* translators: 1: Woo Update Manager plugin download URL */
				$message = __( ' <a href="%1$s">Download the WooCommerce.com Update Manager</a> and upload it to update.', 'woocommerce' );
				$url     = WC_Woo_Update_Manager_Plugin::WOO_UPDATE_MANAGER_DOWNLOAD_URL;
			} else {
				/* translators: 1: Woo Update Manager plugin install URL */
				$message = __( ' <a href="%1$s">Install WooCommerce.com Update Manager</a> to update.', 'woocommerce' );
				$url     = WC_Woo_Update_Manager_Plugin::generate_install_url();
			}

			printf(
				wp_kses(
					$message,
					array(
						'a' => array(
							'href' => array(),
						),
					)
				),
				esc_url( $url ),
			);
			return;
		}

		if ( ! WC_Woo_Update_Manager_Plugin::is_plugin_active() ) {
			esc_html_e( ' Activate WooCommerce.com Update Manager to update.', 'woocommerce' );
		}
	}

	/**
	 * Expired and lapsing subscriptions for a product that the merchant should act on.
	 *
	 * Every subscription the account holds for the product counts, wherever it is connected,
	 * because renewing and buying can be done from any store. Nothing is returned while another
	 * subscription still covers the product, so a store that keeps its updates stays quiet.
	 *
	 * @since 11.2.0
	 *
	 * @param array $subscriptions Every subscription the account holds for the product.
	 *
	 * @return array A pair of subscriptions, each an array or false: the expired one, then the
	 *               lapsing one without auto-renew.
	 */
	private static function get_renewable_subscriptions( array $subscriptions ): array {
		if ( empty( $subscriptions ) ) {
			return array( false, false );
		}

		// A lifetime subscription never lapses, so an expired flag on one is nothing to act on.
		$active = array_filter(
			$subscriptions,
			function ( $subscription ) {
				return empty( $subscription['expired'] ) || ! empty( $subscription['lifetime'] );
			}
		);

		// Nothing covers the product any more, so renewing is what restores updates.
		if ( empty( $active ) ) {
			return array( current( $subscriptions ), false );
		}

		$lapsing = array_filter(
			$active,
			function ( $subscription ) {
				return ! empty( $subscription['expiring'] ) && empty( $subscription['autorenew'] );
			}
		);

		// One subscription that outlives the others keeps the product covered.
		if ( count( $lapsing ) !== count( $active ) ) {
			return array( false, false );
		}

		return array( false, current( $lapsing ) );
	}

	/**
	 * Runs on in_plugin_update_message-{file-name}, show a message if plugins subscription expired or expiring soon.
	 *
	 * @param object $plugin_data An array of plugin metadata.
	 * @param object $response  An object of metadata about the available plugin update.
	 *
	 * @return void.
	 */
	public static function display_notice_for_expired_and_expiring_subscriptions( $plugin_data, $response ) {
		$product_id = self::get_product_id_from_update_response( $response );
		if ( 0 === $product_id || null !== WC_Helper::get_api_error() ) {
			return;
		}

		self::print_update_row_message( self::get_renewal_notice( self::get_subscriptions_for_product( $product_id ), self::CAMPAIGN_UPDATE_ROW ) );
	}

	/**
	 * Runs on in_plugin_update_message-{file-name}, show a message if plugin is without a subscription.
	 * Only Woo local plugins are passed to this function.
	 *
	 * @see setup_message_for_plugins_without_subscription
	 * @param object $plugin_data An array of plugin metadata.
	 * @param object $response  An object of metadata about the available plugin update.
	 *
	 * @return void.
	 */
	public static function display_notice_for_plugins_without_subscription( $plugin_data, $response ) {
		$product_id = self::get_product_id_from_update_response( $response );
		if ( 0 === $product_id || null !== WC_Helper::get_api_error() ) {
			return;
		}

		// An empty list after a failed fetch would be a guess, which the guard above rules out.
		if ( ! empty( self::get_subscriptions_for_product( $product_id ) ) ) {
			return;
		}

		self::print_update_row_message(
			self::get_purchase_notice( $product_id, self::get_product_page_url_from_update_response( $response ), self::CAMPAIGN_UPDATE_ROW )
		);
	}

	/**
	 * Get update data for all extensions, for the WP-CLI extension command.
	 *
	 * Sends the same payload as get_update_data(), so both share one cached response and
	 * report the same installed versions.
	 *
	 * @return array Update data {product_id => data}
	 * @see get_update_data
	 */
	public static function get_available_extensions_downloads_data() {
		return self::_update_check( self::get_update_check_payload() );
	}

	/**
	 * Get update data for all extensions.
	 *
	 * Scans through all subscriptions for the connected user, as well
	 * as all Woo extensions without a subscription, and obtains update
	 * data for each product.
	 *
	 * @return array Update data {product_id => data}
	 */
	public static function get_update_data() {
		return self::_update_check( self::get_update_check_payload() );
	}

	/**
	 * The products to ask WooCommerce.com about, with the file ID and installed version of each.
	 *
	 * Covers every subscription plus every installed plugin and theme carrying a Woo header,
	 * whether or not it has a subscription. Every caller has to send the same payload: the
	 * server decides the autoupdate flag from the installed version, and the response is
	 * cached under a hash of the payload.
	 *
	 * @since 11.2.0
	 *
	 * @return array Payload keyed by product ID.
	 */
	private static function get_update_check_payload(): array {
		$payload = array();

		foreach ( WC_Helper::get_subscriptions() as $subscription ) {
			$product_id = (int) $subscription['product_id'];

			$payload[ $product_id ] = array(
				'product_id' => $product_id,
				'file_id'    => '',
				'version'    => '',
			);
		}

		$installed = array_merge( WC_Helper::get_local_woo_plugins(), WC_Helper::get_local_woo_themes() );

		foreach ( $installed as $data ) {
			if ( ! isset( $payload[ $data['_product_id'] ] ) ) {
				$payload[ $data['_product_id'] ] = array(
					'product_id' => $data['_product_id'],
				);
			}

			$payload[ $data['_product_id'] ]['file_id'] = $data['_file_id'];
			$payload[ $data['_product_id'] ]['version'] = (string) ( $data['Version'] ?? '' );
		}

		return $payload;
	}

	/**
	 * Get translations updates information.
	 *
	 * Scans through all subscriptions for the connected user, as well
	 * as all Woo extensions without a subscription, and obtains update
	 * data for each product.
	 *
	 * @return array Update data {product_id => data}
	 */
	public static function get_translations_update_data() {
		$payload = array();

		$installed_translations = wp_get_installed_translations( 'plugins' );

		$locales = array_values( get_available_languages() );
		/**
		 * Filters the locales requested for plugin translations.
		 *
		 * @since 3.7.0
		 * @since 4.5.0 The default value of the `$locales` parameter changed to include all locales.
		 *
		 * @param array $locales Plugin locales. Default is all available locales of the site.
		 */
		$locales = apply_filters( 'plugins_update_check_locales', $locales );
		$locales = array_unique( $locales );

		// No locales, the response will be empty, we can return now.
		if ( empty( $locales ) ) {
			return array();
		}

		// Scan local plugins which may or may not have a subscription.
		$plugins            = WC_Helper::get_local_woo_plugins();
		$active_woo_plugins = array_intersect( array_keys( $plugins ), get_option( 'active_plugins', array() ) );

		/*
		* Use only plugins that are subscribed to the automatic translations updates.
		*/
		$active_for_translations = array_filter(
			$active_woo_plugins,
			function ( $plugin ) use ( $plugins ) {
				/**
				 * Filters the plugins that are subscribed to the automatic translations updates.
				 *
				 * @since 3.7.0
				 */
				return apply_filters( 'woocommerce_translations_updates_for_' . $plugins[ $plugin ]['slug'], false );
			}
		);

		// Nothing to check for, exit.
		if ( empty( $active_for_translations ) ) {
			return array();
		}

		if ( wp_doing_cron() ) {
			$timeout = 30;
		} else {
			// Three seconds, plus one extra second for every 10 plugins.
			$timeout = 3 + (int) ( count( $active_for_translations ) / 10 );
		}

		$request_body = array(
			'locales' => $locales,
			'plugins' => array(),
		);

		foreach ( $active_for_translations as $active_plugin ) {
			$plugin                                     = $plugins[ $active_plugin ];
			$request_body['plugins'][ $plugin['slug'] ] = array( 'version' => $plugin['Version'] );
		}

		$raw_response = wp_remote_post(
			'https://translate.wordpress.com/api/translations-updates/woocommerce',
			array(
				'body'    => wp_json_encode( $request_body ),
				'headers' => array( 'Content-Type: application/json' ),
				'timeout' => $timeout,
			)
		);

		// Something wrong happened on the translate server side.
		$response_code = wp_remote_retrieve_response_code( $raw_response );
		if ( 200 !== $response_code ) {
			return array();
		}

		$response = json_decode( wp_remote_retrieve_body( $raw_response ), true );

		// API error, api returned but something was wrong.
		if ( array_key_exists( 'success', $response ) && false === $response['success'] ) {
			return array();
		}

		$translations = array();

		foreach ( $response['data'] as $plugin_name => $language_packs ) {
			foreach ( $language_packs as $language_pack ) {
				// Maybe we have this language pack already installed so lets check revision date.
				if ( isset( $installed_translations[ $plugin_name ][ $language_pack['wp_locale'] ] ) ) {
					$remote_revision = $language_pack['last_modified'] ?? '';
					if ( ! is_string( $remote_revision ) || '' === trim( $remote_revision ) ) {
						continue;
					}
					$new_translation_revision_time = date_create( $remote_revision );
					if ( false === $new_translation_revision_time ) {
						continue;
					}

					// Intended: an empty or invalid installed date lets a valid pack replace it.
					$installed_revision = $installed_translations[ $plugin_name ][ $language_pack['wp_locale'] ]['PO-Revision-Date'] ?? '';
					if ( is_string( $installed_revision ) && '' !== trim( $installed_revision ) ) {
						$installed_translation_revision_time = date_create( $installed_revision );
						if ( false !== $installed_translation_revision_time && $new_translation_revision_time <= $installed_translation_revision_time ) {
							continue;
						}
					}
				}
				$translations[] = array(
					'type'       => 'plugin',
					'slug'       => $plugin_name,
					'language'   => $language_pack['wp_locale'],
					'version'    => $language_pack['version'],
					'updated'    => $language_pack['last_modified'],
					'package'    => $language_pack['package'],
					'autoupdate' => true,
				);
			}
		}

		return $translations;
	}

	/**
	 * Validates cached update data and checks if it matches the expected hash.
	 *
	 * Ensures the cached data is properly structured, corresponds to the current
	 * payload, and was not expired by a refresh, to avoid fatal errors and stale cache returns.
	 *
	 * @since 10.3.6
	 *
	 * @param mixed  $data The data retrieved from the transient.
	 * @param string $hash The expected hash to compare against.
	 * @return bool True if the data is valid and hash matches, false otherwise.
	 */
	private static function should_use_cached_update_data( $data, $hash ) {
		if ( ! is_array( $data ) || ! empty( $data['expired'] ) || ! self::is_fresh_update_data( $data ) ) {
			return false;
		}

		if ( ! isset( $data['hash'], $data['products'] ) ) {
			return false;
		}

		if ( ! is_string( $data['hash'] ) || ! is_array( $data['products'] ) ) {
			return false;
		}

		return hash_equals( $hash, $data['hash'] );
	}

	/**
	 * Whether cached update data is recent enough to use without a new check. The cache is kept
	 * for a week so a failed check has something to fall back on, but it's only fresh for 11 hours.
	 *
	 * The package URLs in the response are presigned links that WooCommerce.com sets to expire
	 * 12 hours after the check, so the cache has to stop being fresh before they do. Otherwise
	 * a twice-daily update run, which starts about 12 hours after the last check, could be handed
	 * links that have just expired.
	 *
	 * @param array $data The cached update data.
	 * @return bool
	 */
	private static function is_fresh_update_data( array $data ): bool {
		return isset( $data['updated'] ) && is_numeric( $data['updated'] ) && (int) $data['updated'] > time() - 11 * HOUR_IN_SECONDS;
	}

	/**
	 * Extract the products from a cached update-check payload.
	 *
	 * Used while backing off and when the update check fails. The server-side `autoupdate`
	 * decisions are kept only when the cache is fresh and was made for the current payload.
	 *
	 * @param mixed  $data The data retrieved from the transient, of any shape.
	 * @param string $hash The hash of the current payload.
	 * @return array The cached products, or an empty array when there are none.
	 */
	private static function get_cached_products( $data, string $hash ) {
		if ( ! is_array( $data ) || ! isset( $data['products'] ) || ! is_array( $data['products'] ) ) {
			return array();
		}

		$products = $data['products'];
		if ( isset( $data['hash'] ) && is_string( $data['hash'] ) && hash_equals( $hash, $data['hash'] ) && self::is_fresh_update_data( $data ) ) {
			return $products;
		}

		foreach ( $products as $product_id => $product ) {
			if ( is_array( $product ) ) {
				unset( $products[ $product_id ]['autoupdate'] );
			}
		}

		return $products;
	}

	/**
	 * Whether a failed update check may succeed if retried. Only a rejected connection is not:
	 * a 401 or 403, or a WP_Error for missing local credentials.
	 *
	 * @param array|WP_Error $request       The update-check response.
	 * @param int            $response_code The HTTP status code, 0 when there is none.
	 * @return bool
	 */
	private static function is_temporary_failure( $request, int $response_code ): bool {
		if ( is_wp_error( $request ) ) {
			return 'authentication' !== $request->get_error_code();
		}

		return ! in_array( $response_code, array( 401, 403 ), true );
	}

	/**
	 * Run an update check API call.
	 *
	 * The call is cached based on the payload (product ids, file ids, installed versions).
	 * If the payload changes, the cache is going to miss. The installed version has to be
	 * part of the key: the server decides the autoupdate flag from it, so a response cached
	 * under another version, after an update or a rollback, would carry a decision made for
	 * a build that is no longer installed.
	 *
	 * @param array $payload Information about the plugin to update.
	 * @return array Update data for each requested product.
	 */
	private static function _update_check( $payload ) {
		if ( empty( $payload ) ) {
			return array();
		}
		ksort( $payload );

		// The WooCommerce version is part of the key, so the first check after a WooCommerce update asks the server again:
		// before 11.5, WooCommerce.com left out the updates that needed a newer WooCommerce than the store ran.
		$hash = md5( wp_json_encode( array( $payload, WC()->version ) ) );

		$cache_key = '_woocommerce_helper_updates';
		$data      = get_transient( $cache_key );

		if ( self::should_use_cached_update_data( $data, $hash ) ) {
			return $data['products'];
		}

		/*
		 * After a failed or rate-limited update-check, skip the remote call until the
		 * backoff window passes. This check ignores the payload hash, so a changed
		 * payload or flushed cache can't slip past it, but the Marketplace "Refresh"
		 * button clears it. Return the last cached products, if any.
		 */
		if ( WC_Helper_API_Backoff::is_rate_limited( WC_Helper_API_Backoff::REQUEST_TYPE_UPDATE_CHECK ) ) {
			return self::get_cached_products( $data, $hash );
		}

		$cached_data = $data;

		$data = array(
			'hash'     => $hash,
			'updated'  => time(),
			'products' => array(),
			'errors'   => array(),
		);

		// Detect if this is a manual refresh button click.
		$source = WC_Helper_API_Backoff::is_refresh_request() ? 'refresh-button' : '';

		$request_body = array( 'products' => $payload );
		if ( ! empty( $source ) ) {
			$request_body['source'] = $source;
		}

		if ( WC_Helper::is_site_connected() ) {
			$request = WC_Helper_API::post(
				'update-check',
				array(
					'body'          => wp_json_encode( $request_body ),
					'authenticated' => true,
				)
			);
		} else {
			$request = WC_Helper_API::post(
				'update-check-public',
				array(
					'body' => wp_json_encode( $request_body ),
				)
			);
		}

		$response_code = (int) wp_remote_retrieve_response_code( $request );
		$products      = 200 === $response_code ? json_decode( wp_remote_retrieve_body( $request ), true ) : null;
		if ( ! is_array( $products ) ) {
			$data['errors'][] = 'http-error';

			// On an outage (including a 200 that isn't JSON), leave the cache untouched and back off, so a failed check doesn't hide extension updates for 12 hours.
			if ( self::is_temporary_failure( $request, $response_code ) ) {
				if ( 429 === $response_code && is_array( $request ) ) {
					WC_Helper_API_Backoff::record_from_response( WC_Helper_API_Backoff::REQUEST_TYPE_UPDATE_CHECK, $request );
				} else {
					WC_Helper_API_Backoff::record( WC_Helper_API_Backoff::REQUEST_TYPE_UPDATE_CHECK, 15 * MINUTE_IN_SECONDS );
				}

				return self::get_cached_products( $cached_data, $hash );
			}
		} else {
			$data['products'] = $products;
		}

		set_transient( $cache_key, $data, WEEK_IN_SECONDS );
		delete_transient( '_woocommerce_helper_updates_count' );
		return $data['products'];
	}

	/**
	 * Get the number of products that have updates.
	 *
	 * @return int The number of products with updates.
	 */
	public static function get_updates_count() {
		$cache_key = '_woocommerce_helper_updates_count';
		$count     = get_transient( $cache_key );
		if ( false !== $count ) {
			return $count;
		}

		// This runs on every admin page, so it counts from the cached update data, even when stale, and never runs an update check.
		if ( ! get_transient( '_woocommerce_helper_subscriptions' ) ) {
			return 0;
		}

		$count       = 0;
		$update_data = self::get_cached_products( get_transient( '_woocommerce_helper_updates' ), '' );

		if ( empty( $update_data ) ) {
			set_transient( $cache_key, $count, 12 * HOUR_IN_SECONDS );
			return $count;
		}

		// Scan local plugins.
		foreach ( WC_Helper::get_local_woo_plugins() as $plugin ) {
			if ( ! isset( $update_data[ $plugin['_product_id'] ]['version'] ) ) {
				continue;
			}

			if ( ! is_plugin_active( $plugin['_filename'] ) ) {
				continue;
			}

			if ( version_compare( $plugin['Version'], $update_data[ $plugin['_product_id'] ]['version'], '<' ) ) {
				++$count;
			}
		}

		// Scan local themes.
		foreach ( WC_Helper::get_local_woo_themes() as $theme ) {
			if ( ! isset( $update_data[ $theme['_product_id'] ]['version'] ) ) {
				continue;
			}

			if ( get_stylesheet() !== $theme['_stylesheet'] ) {
				continue;
			}

			if ( version_compare( $theme['Version'], $update_data[ $theme['_product_id'] ]['version'], '<' ) ) {
				++$count;
			}
		}

		set_transient( $cache_key, $count, 12 * HOUR_IN_SECONDS );

		return $count;
	}

	/**
	 * Get the update count to based on the status of the site.
	 *
	 * @return int
	 */
	public static function get_updates_count_based_on_site_status() {
		if ( ! WC_Helper::is_site_connected() ) {
			return 0;
		}

		$count = self::get_updates_count() ?? 0;
		if ( ! WC_Woo_Update_Manager_Plugin::is_plugin_installed() || ! WC_Woo_Update_Manager_Plugin::is_plugin_active() ) {
			++$count;
		}

		return $count;
	}

	/**
	 * Get the type of woo connect notice to be shown in the WC Settings and Marketplace pages.
	 * - If a store is connected to woocommerce.com or has no installed woo plugins, return 'none'.
	 * - If a store has installed woo plugins but no updates, return 'short'.
	 * - If a store has an installed woo plugin with update, return 'long'.
	 *
	 * @return string The notice type, 'none', 'short', or 'long'.
	 */
	public static function get_woo_connect_notice_type() {
		if ( WC_Helper::is_site_connected() ) {
			return 'none';
		}

		$woo_plugins = WC_Helper::get_local_woo_plugins();

		if ( empty( $woo_plugins ) ) {
			return 'none';
		}

		$update_data = self::get_update_data();

		if ( empty( $update_data ) ) {
			return 'short';
		}

		// Scan local plugins.
		foreach ( $woo_plugins as $plugin ) {
			if ( empty( $update_data[ $plugin['_product_id'] ] ) ) {
				continue;
			}

			if ( version_compare( $plugin['Version'], $update_data[ $plugin['_product_id'] ]['version'], '<' ) ) {
				return 'long';
			}
		}

		return 'short';
	}

	/**
	 * Return the updates count markup.
	 *
	 * @return string Updates count markup, empty string if no updates avairable.
	 */
	public static function get_updates_count_html() {
		$count      = self::get_updates_count_based_on_site_status();
		$count_html = sprintf( ' <span class="update-plugins count-%d"><span class="update-count">%d</span></span>', $count, number_format_i18n( $count ) );

		return $count_html;
	}

	/**
	 * Flushes cached update data.
	 */
	public static function flush_updates_cache() {
		delete_transient( '_woocommerce_helper_updates' );
		self::expire_updates_cache();
	}

	/**
	 * Forces a fresh update check while keeping the cached products, so they are still served if that check fails.
	 *
	 * @since 11.3.0
	 */
	public static function expire_updates_cache(): void {
		$data = get_transient( '_woocommerce_helper_updates' );
		if ( is_array( $data ) && isset( $data['hash'] ) ) {
			$data['expired'] = true;
			set_transient( '_woocommerce_helper_updates', $data, WEEK_IN_SECONDS );
		}

		delete_transient( '_woocommerce_helper_updates_count' );
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
	}

	/**
	 * Fires when a user successfully updated a theme or a plugin.
	 */
	public static function upgrader_process_complete() {
		delete_transient( '_woocommerce_helper_updates_count' );
		WC_Helper::flush_local_woo_products_cache();
	}

	/**
	 * Hooked into the upgrader_pre_download filter in order to better handle error messaging around expired
	 * plugin updates. Initially we were using an empty string, but the error message that no_package
	 * results in does not fit the cause.
	 *
	 * @since 4.1.0
	 * @param bool   $reply Holds the current filtered response.
	 * @param string $package The path to the package file for the update.
	 * @return false|WP_Error False to proceed with the update as normal, anything else to be returned instead of updating.
	 */
	public static function block_expired_updates( $reply, $package ) {
		// Don't override a reply that was set already.
		if ( false !== $reply ) {
			return $reply;
		}

		// Only for packages with expired subscriptions.
		if ( 0 !== strpos( $package, 'woocommerce-com-expired-' ) ) {
			return false;
		}

		return new WP_Error(
			'woocommerce_subscription_expired',
			sprintf(
				// translators: %s: URL of WooCommerce.com subscriptions tab.
				__( 'Please visit the <a href="%s" target="_blank">subscriptions page</a> and renew to continue receiving updates.', 'woocommerce' ),
				esc_url( admin_url( 'admin.php?page=wc-admin&tab=my-subscriptions&path=%2Fextensions' ) )
			)
		);
	}

	/**
	 * Runs on upgrader_pre_download, stops an update to a WooCommerce.com extension version that needs a newer WordPress.
	 *
	 * Core checks the requirement only in bulk updates. The single-item upgrade behind the "update now"
	 * link's URL skips it, and would install a version WordPress then refuses to activate.
	 *
	 * @since 11.4.0
	 * @param bool|WP_Error $reply      Whether to bail without returning the package, or an error already set.
	 * @param string        $package    The package file name or URL.
	 * @param WP_Upgrader   $upgrader   The upgrader instance.
	 * @param array         $hook_extra Extra arguments, naming the plugin or theme being updated.
	 * @return bool|WP_Error An error when the update needs a newer WordPress, otherwise $reply unchanged.
	 */
	public static function block_update_needing_newer_wp( $reply, $package = '', $upgrader = null, $hook_extra = array() ) {
		unset( $package, $upgrader ); // Avoid parameter not used PHPCS errors.

		if ( false !== $reply ) {
			return $reply;
		}

		$requires = self::get_unmet_wp_requirement( self::get_woo_update_offer( $hook_extra ) );
		if ( '' === $requires ) {
			return $reply;
		}

		return new WP_Error( 'woocommerce_update_needs_newer_wp', self::get_wp_requirement_notice( $requires, false ) );
	}

	/**
	 * Gets the stored update offer for a WooCommerce.com plugin or theme.
	 *
	 * @since 11.5.0
	 * @param mixed $hook_extra The plugin or theme, named the way an upgrader's extra arguments do.
	 * @return mixed The offer, an object for plugins and an array for themes, or null when there is none or it isn't for a WooCommerce.com extension.
	 */
	private static function get_woo_update_offer( $hook_extra ) {
		if ( ! is_array( $hook_extra ) ) {
			return null;
		}

		foreach ( array( 'plugin', 'theme' ) as $type ) {
			if ( ! isset( $hook_extra[ $type ] ) || ! is_string( $hook_extra[ $type ] ) ) {
				continue;
			}

			$transient = get_site_transient( 'update_' . $type . 's' );
			$offer     = is_object( $transient ) ? ( $transient->response[ $hook_extra[ $type ] ] ?? null ) : null;
			if ( null === $offer || ! self::is_woo_update_offer( (object) array( $type => $hook_extra[ $type ] ) ) ) {
				return null;
			}

			return $offer;
		}

		return null;
	}

	/**
	 * Runs on upgrader_pre_download, stops an update to a WooCommerce.com extension version that needs a newer WooCommerce.
	 *
	 * WordPress never checks `WC requires at least`. The package is withheld for these updates, but a
	 * bulk update, the Updates screen or My Subscriptions can still start one, and would fail with a
	 * "Package not available." error that doesn't say why.
	 *
	 * @since 11.5.0
	 * @param bool|WP_Error $reply      Whether to bail without returning the package, or an error already set.
	 * @param string        $package    The package file name or URL.
	 * @param WP_Upgrader   $upgrader   The upgrader instance.
	 * @param array         $hook_extra Extra arguments, naming the plugin or theme being updated.
	 * @return bool|WP_Error An error when the update needs a newer WooCommerce, otherwise $reply unchanged.
	 */
	public static function block_update_needing_newer_wc( $reply, $package = '', $upgrader = null, $hook_extra = array() ) {
		unset( $package, $upgrader ); // Avoid parameter not used PHPCS errors.

		if ( false !== $reply ) {
			return $reply;
		}

		$requires = self::get_unmet_wc_requirement( self::get_woo_update_offer( $hook_extra ) );
		if ( '' === $requires ) {
			return $reply;
		}

		return new WP_Error( 'incompatible_wc_required_version', self::get_wc_requirement_notice( $requires, false ) );
	}
}

WC_Helper_Updater::load();
