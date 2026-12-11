<?php
/**
 * SearchOptions class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchFilterLinks;
use Automattic\WooCommerce\Enums\SettingsSearchLayout;

defined( 'ABSPATH' ) || exit;

/**
 * The options of the settings search, and the section in Settings > Advanced where they are changed.
 */
class SearchOptions {

	/**
	 * Id of the section in the Advanced settings tab.
	 */
	public const SECTION_ID = 'settings_search';

	public const PREVIEW_OPTION         = 'woocommerce_settings_search_preview';
	public const PREVIEW_RESULTS_OPTION = 'woocommerce_settings_search_preview_results';
	public const PER_PAGE_OPTION        = 'woocommerce_settings_search_per_page';
	public const LAYOUT_OPTION          = 'woocommerce_settings_search_layout';
	public const FILTER_LINKS_OPTION    = 'woocommerce_settings_search_filter_links';
	public const HIGHLIGHT_OPTION       = 'woocommerce_settings_search_highlight';
	public const RESULT_MARKS_OPTION    = 'woocommerce_settings_search_result_marks';
	public const BADGES_OPTION          = 'woocommerce_settings_search_badges';
	public const SOURCE_BADGES_OPTION   = 'woocommerce_settings_search_source_badges';
	public const RECENT_SEARCHES_OPTION = 'woocommerce_settings_search_recent_searches';
	public const NETWORK_OPTION         = 'woocommerce_settings_search_network_requests';
	public const SHORTCUT_OPTION        = 'woocommerce_settings_search_shortcut';

	public const DEFAULT_PREVIEW_RESULTS = 6;
	public const MAX_PREVIEW_RESULTS     = 20;
	public const DEFAULT_PER_PAGE        = SettingsSearch::DEFAULT_PER_PAGE;
	public const MAX_PER_PAGE            = 100;
	public const DEFAULT_RECENT_SEARCHES = 5;
	public const MAX_RECENT_SEARCHES     = 20;

	/**
	 * Hook the section into the Advanced settings tab.
	 */
	public function __construct() {
		add_filter( 'woocommerce_get_sections_advanced', array( $this, 'handle_woocommerce_get_sections_advanced' ) );
		add_filter( 'woocommerce_get_settings_advanced', array( $this, 'handle_woocommerce_get_settings_advanced' ), 10, 2 );
	}

	/**
	 * Check if the search box shows results below it while the user types.
	 * When it doesn't, the results are only shown in the results screen.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function is_preview_enabled(): bool {
		return 'no' !== get_option( self::PREVIEW_OPTION, 'yes' );
	}

	/**
	 * Get how many results the search box shows below it while the user types.
	 *
	 * @since 11.6.0
	 *
	 * @return int
	 */
	public function get_preview_results(): int {
		return $this->get_number( self::PREVIEW_RESULTS_OPTION, self::DEFAULT_PREVIEW_RESULTS, self::MAX_PREVIEW_RESULTS );
	}

	/**
	 * Get how many results each page of the results screen shows.
	 *
	 * @since 11.6.0
	 *
	 * @return int
	 */
	public function get_per_page(): int {
		return $this->get_number( self::PER_PAGE_OPTION, self::DEFAULT_PER_PAGE, self::MAX_PER_PAGE );
	}

	/**
	 * Get how many of the user's recent searches to keep and to suggest when a search finds nothing. Zero turns them off.
	 *
	 * @since 11.6.0
	 *
	 * @return int
	 */
	public function get_recent_searches(): int {
		return $this->get_number( self::RECENT_SEARCHES_OPTION, self::DEFAULT_RECENT_SEARCHES, self::MAX_RECENT_SEARCHES, 0 );
	}

	/**
	 * Get how the results screen lays out the results.
	 *
	 * @since 11.6.0
	 *
	 * @return SettingsSearchLayout
	 */
	public function get_layout(): SettingsSearchLayout {
		$value = get_option( self::LAYOUT_OPTION );

		return ( is_string( $value ) ? SettingsSearchLayout::tryFrom( $value ) : null ) ?? SettingsSearchLayout::FLAT_LIST;
	}

	/**
	 * Get what the links that filter the results screen are for.
	 *
	 * @since 11.6.0
	 *
	 * @return SettingsSearchFilterLinks
	 */
	public function get_filter_links(): SettingsSearchFilterLinks {
		$value = get_option( self::FILTER_LINKS_OPTION );

		return ( is_string( $value ) ? SettingsSearchFilterLinks::tryFrom( $value ) : null ) ?? SettingsSearchFilterLinks::BY_TAB;
	}

	/**
	 * Check if a settings screen opened from a search result marks the searched text and outlines the result.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function is_highlight_enabled(): bool {
		return 'no' !== get_option( self::HIGHLIGHT_OPTION, 'yes' );
	}

	/**
	 * Check if the searched text is marked in the results, below the search box and in the results screen.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function are_result_marks_enabled(): bool {
		return 'no' !== get_option( self::RESULT_MARKS_OPTION, 'yes' );
	}

	/**
	 * Check if each result shows what it is: a tab, a section, a group, a setting or a suggestion.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function are_badges_enabled(): bool {
		return 'no' !== get_option( self::BADGES_OPTION, 'yes' );
	}

	/**
	 * Check if the results that come from a plugin show the name of the plugin.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function are_source_badges_enabled(): bool {
		return 'yes' === get_option( self::SOURCE_BADGES_OPTION, 'no' );
	}

	/**
	 * Check if pressing "/" moves the focus to the search box.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function is_shortcut_enabled(): bool {
		return 'no' !== get_option( self::SHORTCUT_OPTION, 'yes' );
	}

	/**
	 * Check if the search providers of WooCommerce can return results that need a network request to be found.
	 *
	 * Other search providers are asked to follow this too, but the settings screens of other plugins are
	 * read as they are, whatever they do.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function are_network_requests_allowed(): bool {
		return 'no' !== get_option( self::NETWORK_OPTION, 'yes' );
	}

	/**
	 * Handle the woocommerce_get_sections_advanced filter: add the section of the settings search.
	 *
	 * @internal
	 *
	 * @param mixed $sections Section labels keyed by section id.
	 * @return mixed
	 */
	public function handle_woocommerce_get_sections_advanced( $sections ) {
		if ( is_array( $sections ) && SettingsSearch::is_enabled() ) {
			$sections[ self::SECTION_ID ] = __( 'Settings search', 'woocommerce' );
		}

		return $sections;
	}

	/**
	 * Handle the woocommerce_get_settings_advanced filter: provide the settings of the section.
	 *
	 * @internal
	 *
	 * @param mixed $settings        The settings of the section.
	 * @param mixed $current_section The section id.
	 * @return mixed
	 */
	public function handle_woocommerce_get_settings_advanced( $settings, $current_section ) {
		if ( self::SECTION_ID !== $current_section || ! SettingsSearch::is_enabled() ) {
			return $settings;
		}

		return array(
			array(
				'title' => __( 'Settings search', 'woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Choose how the search box of the settings screens shows what it finds.', 'woocommerce' ),
				'id'    => 'settings_search_options',
			),
			array(
				'title'    => __( 'Live results', 'woocommerce' ),
				'desc'     => __( 'Show results below the search box as you type', 'woocommerce' ),
				'desc_tip' => __( 'When this is off, the results are shown in the results screen when you press Enter.', 'woocommerce' ),
				'id'       => self::PREVIEW_OPTION,
				'type'     => 'checkbox',
				'default'  => 'yes',
			),
			array(
				'title'             => __( 'Results while typing', 'woocommerce' ),
				'desc'              => __( 'How many results to show below the search box as you type, when live results are on.', 'woocommerce' ),
				'id'                => self::PREVIEW_RESULTS_OPTION,
				'type'              => 'number',
				'default'           => (string) self::DEFAULT_PREVIEW_RESULTS,
				'css'               => 'width: 80px;',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => (string) self::MAX_PREVIEW_RESULTS,
					'step' => '1',
				),
				'desc_tip'          => true,
			),
			array(
				'title'             => __( 'Results per page', 'woocommerce' ),
				'desc'              => __( 'How many results to show on each page of the search results screen.', 'woocommerce' ),
				'id'                => self::PER_PAGE_OPTION,
				'type'              => 'number',
				'default'           => (string) self::DEFAULT_PER_PAGE,
				'css'               => 'width: 80px;',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => (string) self::MAX_PER_PAGE,
					'step' => '1',
				),
				'desc_tip'          => true,
			),
			array(
				'title'             => __( 'Recent searches', 'woocommerce' ),
				'desc'              => __( 'How many of your recent searches to suggest when a search finds nothing. Only the searches that found something are kept, and each user has their own. Set it to 0 to keep none.', 'woocommerce' ),
				'id'                => self::RECENT_SEARCHES_OPTION,
				'type'              => 'number',
				'default'           => (string) self::DEFAULT_RECENT_SEARCHES,
				'css'               => 'width: 80px;',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => (string) self::MAX_RECENT_SEARCHES,
					'step' => '1',
				),
				'desc_tip'          => true,
			),
			array(
				'title'    => __( 'Results layout', 'woocommerce' ),
				'desc'     => __( 'Grouping puts together the results of each page that are in the same settings tab, under the name of the tab.', 'woocommerce' ),
				'id'       => self::LAYOUT_OPTION,
				'type'     => 'select',
				'default'  => SettingsSearchLayout::FLAT_LIST->value,
				'options'  => array(
					SettingsSearchLayout::FLAT_LIST->value => __( 'List', 'woocommerce' ),
					SettingsSearchLayout::GROUPED_BY_TAB->value => __( 'List grouped by settings tab', 'woocommerce' ),
				),
				'desc_tip' => true,
			),
			array(
				'title'    => __( 'Filter links', 'woocommerce' ),
				'desc'     => __( 'The links above the search results that narrow them down.', 'woocommerce' ),
				'id'       => self::FILTER_LINKS_OPTION,
				'type'     => 'select',
				'default'  => SettingsSearchFilterLinks::BY_TAB->value,
				'options'  => array(
					SettingsSearchFilterLinks::BY_TAB->value => __( 'By settings tab', 'woocommerce' ),
					SettingsSearchFilterLinks::BY_KIND->value => __( 'By type of result', 'woocommerce' ),
					SettingsSearchFilterLinks::NONE->value => __( 'None', 'woocommerce' ),
				),
				'desc_tip' => true,
			),
			array(
				'title'   => __( 'Result types', 'woocommerce' ),
				'desc'    => __( 'Show next to each result if it is a tab, a section, a group, a setting or a suggestion', 'woocommerce' ),
				'id'      => self::BADGES_OPTION,
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title'   => __( 'Plugin names', 'woocommerce' ),
				'desc'    => __( 'Show the name of the plugin that each result comes from, for the results that don\'t come from WooCommerce', 'woocommerce' ),
				'id'      => self::SOURCE_BADGES_OPTION,
				'type'    => 'checkbox',
				'default' => 'no',
			),
			array(
				'title'   => __( 'Highlighting in results', 'woocommerce' ),
				'desc'    => __( 'Mark the searched text in the results, below the search box and in the results screen', 'woocommerce' ),
				'id'      => self::RESULT_MARKS_OPTION,
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title'    => __( 'Highlighting in settings', 'woocommerce' ),
				'desc'     => __( 'Mark the searched text and outline the result in the settings screen that a result opens', 'woocommerce' ),
				'desc_tip' => __( 'When this is off the screen still scrolls to the result.', 'woocommerce' ),
				'id'       => self::HIGHLIGHT_OPTION,
				'type'     => 'checkbox',
				'default'  => 'yes',
			),
			array(
				'title'    => __( 'Keyboard shortcut', 'woocommerce' ),
				'desc'     => __( 'Move to the search box when the "/" key is pressed', 'woocommerce' ),
				'desc_tip' => __( 'The key does nothing while you are typing in a field.', 'woocommerce' ),
				'id'       => self::SHORTCUT_OPTION,
				'type'     => 'checkbox',
				'default'  => 'yes',
			),
			array(
				'title'    => __( 'Network requests', 'woocommerce' ),
				'desc'     => __( 'Include the results of WooCommerce that can need a request to another site to be found', 'woocommerce' ),
				'desc_tip' => __( 'When this is off there are fewer results: for example, the payment extensions that are suggested but not installed are not found. Other plugins decide what they do when their settings are read.', 'woocommerce' ),
				'id'       => self::NETWORK_OPTION,
				'type'     => 'checkbox',
				'default'  => 'yes',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'settings_search_options',
			),
		);
	}

	/**
	 * Get a whole number option, kept between a minimum and a maximum.
	 *
	 * @param string $option        The option name.
	 * @param int    $default_value The value when the option is not set or is not a number.
	 * @param int    $max           The highest accepted value.
	 * @param int    $min           The lowest accepted value.
	 * @return int
	 */
	private function get_number( string $option, int $default_value, int $max, int $min = 1 ): int {
		$value = get_option( $option, $default_value );

		return is_numeric( $value ) ? min( $max, max( $min, (int) $value ) ) : $default_value;
	}
}
