<?php
/**
 * SearchEntries class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

defined( 'ABSPATH' ) || exit;

/**
 * Helpers to build the entries that the settings search works on.
 *
 * An entry is a plain array describing one thing that can be found: a tab, a section,
 * a group of settings, a setting, or an item registered by a search provider.
 */
class SearchEntries {

	public const KIND_TAB     = 'tab';
	public const KIND_SECTION = 'section';
	public const KIND_GROUP   = 'group';
	public const KIND_SETTING = 'setting';
	public const KIND_ITEM    = 'item';

	/**
	 * Something that the screen offers to install, like a payment extension.
	 */
	public const KIND_SUGGESTION = 'suggestion';

	/**
	 * Query argument with the id of the setting to locate when a settings screen opens.
	 */
	public const HIGHLIGHT_ARG = 'wc_settings_highlight';

	/**
	 * Query argument with the searched text, used for the results screen and to mark the terms on arrival.
	 */
	public const SEARCH_ARG = 'wc_settings_search';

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
	 * Build an entry, filling the defaults.
	 *
	 * @since 11.5.0
	 *
	 * @param array $args Entry data. 'kind', 'tab', 'title', 'url' and 'breadcrumb' are expected.
	 * @return array
	 */
	public static function create( array $args ): array {
		return array_merge(
			array(
				'kind'        => self::KIND_ITEM,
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
	 * Get the key that identifies an entry, used to avoid duplicates.
	 *
	 * @since 11.5.0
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
	 * @since 11.5.0
	 *
	 * @param mixed $text The text. Anything that is not a string or a number gives an empty string.
	 * @return string
	 */
	public static function clean_text( $text ): string {
		if ( ! is_string( $text ) && ! is_numeric( $text ) ) {
			return '';
		}

		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Turn a list of keywords into a clean list of plain text strings.
	 *
	 * @since 11.5.0
	 *
	 * @param mixed $keywords The keywords, normally an array of strings.
	 * @return string[]
	 */
	public static function clean_keywords( $keywords ): array {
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
	 * @since 11.5.0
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
}
