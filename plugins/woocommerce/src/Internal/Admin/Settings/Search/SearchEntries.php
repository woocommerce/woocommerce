<?php
/**
 * SearchEntries class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Admin\Settings\Search\SettingsSearch;
use Automattic\WooCommerce\Enums\SettingsSearchResultKind;

defined( 'ABSPATH' ) || exit;

/**
 * Helpers to build the entries that the settings search works on.
 *
 * An entry is a plain array describing one thing that can be found: a tab, a section,
 * a group of settings, a setting, or an item registered by a search provider.
 */
class SearchEntries {

	/**
	 * Query argument with the id of the setting to locate when a settings screen opens.
	 */
	public const HIGHLIGHT_ARG = SettingsSearch::HIGHLIGHT_ARG;

	/**
	 * Query argument with the searched text, used for the results screen and to mark the terms on arrival.
	 */
	public const SEARCH_ARG = SettingsSearch::SEARCH_ARG;

	/**
	 * Sections of the Payments tab that are screens of the Payments app, with their route in it.
	 *
	 * Opened by section these screens are drawn alone and their back button doesn't work,
	 * so they are linked by route, as the Payments screen itself does.
	 */
	private const PAYMENTS_ROUTES = array(
		'offline' => '/offline',
		'bacs'    => '/offline/bacs',
		'cheque'  => '/offline/cheque',
		'cod'     => '/offline/cod',
	);

	/**
	 * Names of the plugins, keyed by plugin directory or by file for single file plugins, null until they are needed.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $plugin_names = null;

	/**
	 * Build an entry, filling the defaults.
	 *
	 * 'source' says where the entry comes from: see get_source_of_file().
	 *
	 * @since 11.6.0
	 *
	 * @param array $args Entry data. 'kind', 'tab', 'title', 'url' and 'breadcrumb' are expected.
	 * @return array
	 */
	public static function create( array $args ): array {
		return array_merge(
			array(
				'kind'        => SettingsSearchResultKind::ITEM->value,
				'id'          => '',
				'tab'         => '',
				'section'     => '',
				'breadcrumb'  => array(),
				'title'       => '',
				'description' => '',
				'tip'         => '',
				'parent'      => '',
				'keywords'    => array(),
				'url'         => '',
				'source'      => 'core',
				'capability'  => '',
				'selector'    => '',
			),
			$args
		);
	}

	/**
	 * Get where a PHP file comes from: 'core' for WooCommerce and WordPress, the directory of a plugin,
	 * 'theme:' and the directory of a theme, or 'mu-plugin:' and the file or directory of a must-use plugin.
	 *
	 * Symbolic links are resolved, since PHP reports the real path of the files it runs.
	 *
	 * @since 11.6.0
	 *
	 * @param string $file The path of the file.
	 * @return string
	 */
	public static function get_source_of_file( string $file ): string {
		$real = '' === $file ? false : realpath( $file );
		$file = wp_normalize_path( false === $real ? $file : $real );
		if ( '' === $file ) {
			return 'core';
		}

		// WooCommerce goes first, since it's inside the plugins directory.
		$places = array(
			''           => WC_ABSPATH,
			'plugin'     => WP_PLUGIN_DIR,
			'mu-plugin:' => WPMU_PLUGIN_DIR,
			'theme:'     => get_theme_root(),
		);
		foreach ( $places as $prefix => $directory ) {
			$real_directory = realpath( $directory );
			$directory      = trailingslashit( wp_normalize_path( false === $real_directory ? $directory : $real_directory ) );
			if ( ! str_starts_with( $file, $directory ) ) {
				continue;
			}

			$name = strtok( substr( $file, strlen( $directory ) ), '/' );
			if ( '' === $prefix || ! is_string( $name ) ) {
				return 'core';
			}

			return 'plugin' === $prefix ? $name : $prefix . $name;
		}

		return 'core';
	}

	/**
	 * Get the name of what entries come from, to show it.
	 *
	 * @since 11.6.0
	 *
	 * @param string $source A source as returned by get_source_of_file().
	 * @return string Empty for core. The directory or file when the name can't be found.
	 */
	public static function get_source_name( string $source ): string {
		if ( 'core' === $source || '' === $source ) {
			return '';
		}

		if ( str_starts_with( $source, 'theme:' ) ) {
			$theme = wp_get_theme( substr( $source, strlen( 'theme:' ) ) );
			return $theme->exists() ? (string) $theme->get( 'Name' ) : substr( $source, strlen( 'theme:' ) );
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( str_starts_with( $source, 'mu-plugin:' ) ) {
			$file = substr( $source, strlen( 'mu-plugin:' ) );
			$name = get_mu_plugins()[ $file ]['Name'] ?? '';
			return is_string( $name ) && '' !== $name ? $name : $file;
		}

		if ( is_null( self::$plugin_names ) ) {
			self::$plugin_names = array();
			foreach ( get_plugins() as $file => $data ) {
				if ( is_string( $data['Name'] ?? null ) ) {
					// A plugin that is a single file in the plugins directory has its file as source.
					$directory                            = dirname( $file );
					$plugin_source                        = '.' === $directory ? $file : $directory;
					self::$plugin_names[ $plugin_source ] = $data['Name'];
				}
			}
		}

		return self::$plugin_names[ $source ] ?? $source;
	}

	/**
	 * Get the key that identifies an entry, used to avoid duplicates.
	 *
	 * @since 11.6.0
	 *
	 * @param array $entry The entry.
	 * @return string
	 */
	public static function get_key( array $entry ): string {
		return implode( '|', array( $entry['kind'], $entry['tab'], $entry['section'], $entry['id'] ) );
	}

	/**
	 * Turn a label or description, which can contain HTML, into plain text.
	 *
	 * @since 11.6.0
	 *
	 * @param mixed $text The text. Anything that is not a string or a number gives an empty string.
	 * @return string
	 */
	public static function clean_text( mixed $text ): string {
		if ( ! is_string( $text ) && ! is_numeric( $text ) ) {
			return '';
		}

		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Turn a list of keywords into a clean list of plain text strings.
	 *
	 * @since 11.6.0
	 *
	 * @param mixed $keywords The keywords, normally an array of strings.
	 * @return string[]
	 */
	public static function clean_keywords( mixed $keywords ): array {
		$keywords = is_array( $keywords ) ? array_map( array( self::class, 'clean_text' ), $keywords ) : array();

		return array_values(
			array_filter(
				$keywords,
				function ( string $keyword ): bool {
					return '' !== $keyword;
				}
			)
		);
	}

	/**
	 * Get the URL of a settings screen, optionally pointing to one of its settings.
	 *
	 * @since 11.6.0
	 *
	 * @param string $tab       The tab id.
	 * @param string $section   The section id, empty for the default section.
	 * @param string $highlight The id of the setting or group to locate on arrival, if any.
	 * @return string
	 */
	public static function get_url( string $tab, string $section = '', string $highlight = '' ): string {
		$args = array(
			'page' => 'wc-settings',
			'tab'  => $tab,
		);
		if ( 'checkout' === $tab && isset( self::PAYMENTS_ROUTES[ $section ] ) ) {
			$args['path'] = self::PAYMENTS_ROUTES[ $section ];
		} elseif ( '' !== $section ) {
			$args['section'] = $section;
		}
		if ( '' !== $highlight ) {
			$args[ self::HIGHLIGHT_ARG ] = $highlight;
		}

		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Get the section that a request for a settings screen shows, from the arguments that get_url() gives to it.
	 *
	 * @since 11.6.0
	 *
	 * @param string $tab     The 'tab' argument.
	 * @param string $section The 'section' argument.
	 * @param string $path    The 'path' argument.
	 * @return string The section id, empty for the default section.
	 */
	public static function get_section_of_request( string $tab, string $section, string $path ): string {
		$route_section = 'checkout' === $tab ? array_search( $path, self::PAYMENTS_ROUTES, true ) : false;

		return false === $route_section ? $section : $route_section;
	}
}
