<?php
/**
 * SettingsSearchUI class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchScope;
use Automattic\WooCommerce\Enums\SettingsSearchHighlights;
use Automattic\WooCommerce\Enums\SettingsSearchFilterLinks;
use Automattic\WooCommerce\Enums\SettingsSearchLayout;
use Automattic\WooCommerce\Enums\SettingsSearchResultKind;
use Automattic\WooCommerce\Admin\PageController;
use Automattic\WooCommerce\Internal\Admin\WCAdminAssets;

defined( 'ABSPATH' ) || exit;

/**
 * The settings search in the WooCommerce settings screens: loads the script that adds the search box
 * to the header and locates the settings on arrival, and renders the screen with the search results.
 */
class SettingsSearchUI {

	/**
	 * Query argument with the search scope selected in the results screen.
	 */
	private const SCOPE_ARG = 'wc_settings_search_scope';

	/**
	 * Query argument with the tab filter selected in the results screen.
	 */
	private const TAB_ARG = 'wc_settings_search_tab';

	/**
	 * Query argument with the result type filter selected in the results screen.
	 */
	private const KIND_ARG = 'wc_settings_search_kind';

	/**
	 * Action of the form that clears the recent searches of the current user, and of its nonce.
	 */
	public const CLEAR_RECENT_ACTION = 'wc_settings_search_clear_recent';

	/**
	 * Action of the request that collects the settings screens after a settings screen loads, and of its nonce.
	 */
	public const COLLECT_ACTION = 'wc_settings_search_collect';

	/**
	 * The settings search service.
	 *
	 * @var SettingsSearch
	 */
	private SettingsSearch $settings_search;

	/**
	 * The options of the settings search.
	 *
	 * @var SearchOptions
	 */
	private SearchOptions $options;

	/**
	 * The recent searches of the current user.
	 *
	 * @var RecentSearches
	 */
	private RecentSearches $recent_searches;

	/**
	 * Names of the kinds of results, null until they are needed.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $kind_labels = null;

	/**
	 * Hook the loading of the scripts.
	 */
	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'handle_admin_enqueue_scripts' ), 20 );
		add_action( 'admin_post_' . self::CLEAR_RECENT_ACTION, array( $this, 'handle_admin_post_clear_recent' ) );
		add_action( 'wp_ajax_' . self::COLLECT_ACTION, array( $this, 'handle_wp_ajax_collect' ) );
	}

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param SettingsSearch $settings_search The settings search service.
	 * @param SearchOptions  $options         The options of the settings search.
	 * @param RecentSearches $recent_searches The recent searches of the current user.
	 */
	final public function init( SettingsSearch $settings_search, SearchOptions $options, RecentSearches $recent_searches ): void {
		$this->settings_search = $settings_search;
		$this->options         = $options;
		$this->recent_searches = $recent_searches;
	}

	/**
	 * Handle the admin_post_wc_settings_search_clear_recent hook: clear the recent searches of the current user and
	 * go back to where the form was.
	 *
	 * @internal
	 */
	public function handle_admin_post_clear_recent(): void {
		if ( ! $this->is_available() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'woocommerce' ), 403 );
		}
		check_admin_referer( self::CLEAR_RECENT_ACTION );

		$this->recent_searches->clear();

		$back = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : '';
		wp_safe_redirect( '' === $back ? admin_url( 'admin.php?page=wc-settings' ) : $back );
		exit;
	}

	/**
	 * Handle the wp_ajax_wc_settings_search_collect hook: collect the settings screens for the requests that are not
	 * for admin screens, as asked by the script of a settings screen.
	 *
	 * @internal
	 */
	public function handle_wp_ajax_collect(): void {
		if ( ! $this->is_available() ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::COLLECT_ACTION );

		try {
			$collected = $this->settings_search->collect_for_other_requests();
		} catch ( \Throwable $e ) {
			wc_get_logger()->warning(
				sprintf( 'The settings search could not collect the settings screens: %1$s: %2$s', get_class( $e ), $e->getMessage() ),
				array( 'source' => 'settings-search' )
			);
			wp_send_json_error( null, 500 );
		}

		wp_send_json_success( array( 'collected' => $collected ) );
	}

	/**
	 * Check if the settings screens should be collected for the requests that are not for admin screens.
	 *
	 * @return bool
	 */
	private function needs_collection(): bool {
		try {
			return $this->settings_search->needs_collection();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Keep a search in the recent searches of the user, if it finds something.
	 *
	 * @param string   $query The searched text.
	 * @param int|null $total How many results it found, null if not known: the search is then run to know it, so
	 *                        that a link with any text in it can't add that text to the recent searches.
	 */
	private function remember_search( string $query, ?int $total = null ): void {
		try {
			$total ??= $this->settings_search->search( $query, array( 'per_page' => 1 ) )['total'];
			if ( $total > 0 ) {
				$this->recent_searches->add( $query );
			}
		} catch ( \Throwable $e ) {
			wc_get_logger()->warning(
				sprintf( 'The settings search could not keep a recent search: %1$s: %2$s', get_class( $e ), $e->getMessage() ),
				array( 'source' => 'settings-search' )
			);
		}
	}

	/**
	 * Check if the current request is for the search results screen: the settings page with a search and without a tab.
	 *
	 * @since 11.6.0
	 *
	 * @return bool
	 */
	public function is_results_request(): bool {
		return $this->is_available() && PageController::is_settings_page() && '' !== $this->get_query_arg( SearchEntries::SEARCH_ARG ) && '' === $this->get_query_arg( 'tab' );
	}

	/**
	 * Handle the admin_enqueue_scripts hook.
	 *
	 * @internal
	 */
	public function handle_admin_enqueue_scripts(): void {
		if ( ! PageController::is_settings_page() || ! $this->is_available() ) {
			return;
		}

		// A settings screen with the searched text in its address was opened from a result. Results screens keep
		// their search themselves, see get_results_screen().
		$query = $this->get_query_arg( SearchEntries::SEARCH_ARG );
		if ( '' !== $query && ! $this->is_results_request() ) {
			$this->remember_search( $query );
		}

		try {
			WCAdminAssets::register_script( 'wp-admin-scripts', 'settings-search', true );
			// Not registered with WCAdminAssets::register_style(): it would get the same handle as the style of other scripts.
			wp_enqueue_style( 'wc-admin-settings-search', WCAdminAssets::get_url( 'settings-search/style', 'css' ), array( 'wp-components' ), WCAdminAssets::get_file_version( 'css' ) );
			wp_style_add_data( 'wc-admin-settings-search', 'rtl', 'replace' );
		} catch ( \Throwable $e ) {
			// The built files can be missing in the middle of an update: the settings screens work without the search box.
			return;
		}

		$hints = $this->get_highlight_hints();
		$data  = array(
			'restPath'          => '/wc-admin/settings/search',
			'settingsUrl'       => admin_url( 'admin.php?page=wc-settings' ),
			'searchArg'         => SearchEntries::SEARCH_ARG,
			'highlightArg'      => SearchEntries::HIGHLIGHT_ARG,
			'scopeArg'          => self::SCOPE_ARG,
			'scope'             => $this->get_scope()->value,
			'scopeLabels'       => $this->get_scope_labels(),
			'query'             => $this->get_query_arg( SearchEntries::SEARCH_ARG ),
			'highlight'         => $this->get_query_arg( SearchEntries::HIGHLIGHT_ARG ),
			'highlightTitle'    => $hints['title'],
			'highlightSelector' => $hints['selector'],
			'isResults'         => $this->is_results_request(),
			'previewEnabled'    => $this->options->is_preview_enabled(),
			'dropdownLength'    => $this->options->get_preview_results(),
			'showBadges'        => $this->options->are_badges_enabled(),
			'showSourceBadges'  => $this->options->are_source_badges_enabled(),
			'highlightEnabled'  => $this->options->is_highlight_enabled(),
			'markResults'       => $this->options->are_result_marks_enabled(),
			'shortcutEnabled'   => $this->options->is_shortcut_enabled(),
			'kindLabels'        => $this->get_kind_labels(),
			// After a change, the script asks an admin request to collect the settings screens again, so that the
			// search box and the abilities find what only exists in admin screens, without slowing this page down.
			'needsCollection'   => $this->needs_collection(),
			'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
			'collectAction'     => self::COLLECT_ACTION,
			'collectNonce'      => wp_create_nonce( self::COLLECT_ACTION ),
		);

		wp_add_inline_script( 'wc-admin-settings-search', 'window.wcSettingsSearch = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * Get the HTML of the search results screen, when the current request is for it.
	 *
	 * Nothing is printed, so that a search that fails leaves no pieces of this screen in the page.
	 *
	 * @since 11.6.0
	 *
	 * @param array $tabs Tabs of the settings screen: labels keyed by tab id.
	 * @return string|null Null when the request is not for the results screen, or when the search failed.
	 */
	public function get_results_screen( array $tabs ): ?string {
		if ( ! $this->is_results_request() ) {
			return null;
		}

		ob_start();
		try {
			$total = $this->render_results_screen( $tabs );
			$html  = (string) ob_get_contents();
		} catch ( \Throwable $e ) {
			wc_get_logger()->warning(
				sprintf( 'The settings search results screen could not be shown: %1$s: %2$s', get_class( $e ), $e->getMessage() ),
				array( 'source' => 'settings-search' )
			);
			return null;
		} finally {
			ob_end_clean();
		}

		// The script of the settings form fails without the form, which this screen doesn't have.
		wp_dequeue_script( 'woocommerce_settings' );

		$this->remember_search( $this->get_query_arg( SearchEntries::SEARCH_ARG ), $total );

		return $html;
	}

	/**
	 * Render the search results screen, for the search in the current request.
	 *
	 * @param array $tabs Tabs of the settings screen: labels keyed by tab id.
	 * @return int How many results the search found, before applying the filters.
	 */
	private function render_results_screen( array $tabs ): int {
		$query    = $this->get_query_arg( SearchEntries::SEARCH_ARG );
		$scope    = $this->get_scope();
		$filter   = $this->get_filter();
		$base_url = add_query_arg( SearchEntries::SEARCH_ARG, rawurlencode( $query ), admin_url( 'admin.php?page=wc-settings' ) );
		$base_url = SettingsSearchScope::ALL === $scope ? $base_url : add_query_arg( self::SCOPE_ARG, $scope->value, $base_url );
		$found    = $this->settings_search->search(
			$query,
			array(
				'scope'      => $scope,
				'tab'        => self::TAB_ARG === $filter['arg'] ? $filter['value'] : '',
				'kind'       => self::KIND_ARG === $filter['arg'] ? $filter['value'] : '',
				'page'       => max( 1, absint( $this->get_query_arg( 'paged' ) ) ),
				'per_page'   => $this->options->get_per_page(),
				'highlights' => $this->options->are_result_marks_enabled() ? SettingsSearchHighlights::UTF16_CODE_UNITS : SettingsSearchHighlights::NONE,
			)
		);

		echo '<div class="wc-settings-search-screen">';
		echo '<nav class="nav-tab-wrapper woo-nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			echo '<a href="' . esc_url( SearchEntries::get_url( (string) $slug ) ) . '" class="nav-tab">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		echo '<div class="wc-settings-search-results">';
		echo '<h2 class="wc-settings-search-results__heading">';
		/* translators: %s: the searched text. */
		echo esc_html( sprintf( __( 'Search results for: “%s”', 'woocommerce' ), $query ) );
		echo '</h2>';

		$this->render_filters( $found, $filter, $base_url );

		if ( $found['fuzzy'] ) {
			echo '<p class="wc-settings-search-results__note">' . esc_html__( 'Nothing matches exactly. These are the results for similar words.', 'woocommerce' ) . '</p>';
		}

		if ( empty( $found['results'] ) ) {
			$this->render_empty_state( $query, SettingsSearchScope::ALL !== $scope || '' !== $filter['value'] );
		} else {
			$this->render_results( $found['results'], $query );
			$this->render_pagination( $found, '' === $filter['value'] ? $base_url : add_query_arg( $filter['arg'], rawurlencode( $filter['value'] ), $base_url ) );
		}

		echo '</div>';
		echo '</div>';

		return $found['total'];
	}

	/**
	 * Get the filter of the results screen: the query argument that the filter links use, and its value in this request.
	 *
	 * @return array{arg: string, value: string} Both empty when the filter links are turned off.
	 */
	private function get_filter(): array {
		$arg = match ( $this->options->get_filter_links() ) {
			SettingsSearchFilterLinks::BY_TAB  => self::TAB_ARG,
			SettingsSearchFilterLinks::BY_KIND => self::KIND_ARG,
			SettingsSearchFilterLinks::NONE    => '',
		};

		return array(
			'arg'   => $arg,
			'value' => '' === $arg ? '' : $this->get_query_arg( $arg ),
		);
	}

	/**
	 * Render the links that filter the results, by tab or by type of result.
	 *
	 * @param array  $found    Search results as returned by SettingsSearch::search().
	 * @param array  $filter   The filter in use, as returned by get_filter().
	 * @param string $base_url URL of the results screen for the current search and scope.
	 */
	private function render_filters( array $found, array $filter, string $base_url ): void {
		if ( '' === $filter['arg'] ) {
			return;
		}

		$kind_labels = array(
			SettingsSearchResultKind::TAB->value        => __( 'Tabs', 'woocommerce' ),
			SettingsSearchResultKind::SECTION->value    => __( 'Sections', 'woocommerce' ),
			SettingsSearchResultKind::GROUP->value      => __( 'Groups', 'woocommerce' ),
			SettingsSearchResultKind::SETTING->value    => __( 'Settings', 'woocommerce' ),
			SettingsSearchResultKind::SUGGESTION->value => __( 'Suggestions', 'woocommerce' ),
		);
		$choices     = self::TAB_ARG === $filter['arg'] ? $found['tabs'] : $found['kinds'];

		$links = array(
			array(
				'url'     => $base_url,
				'label'   => __( 'All', 'woocommerce' ),
				'count'   => array_sum( array_column( $choices, 'count' ) ),
				'current' => '' === $filter['value'],
			),
		);
		foreach ( $choices as $choice ) {
			$links[] = array(
				'url'     => add_query_arg( $filter['arg'], rawurlencode( $choice['id'] ), $base_url ),
				'label'   => $choice['label'] ?? $kind_labels[ $choice['id'] ] ?? $choice['id'],
				'count'   => $choice['count'],
				'current' => $filter['value'] === $choice['id'],
			);
		}

		echo '<div class="wc-settings-search-filters">';
		echo '<ul class="subsubsub">';
		foreach ( $links as $index => $link ) {
			echo '<li>' . ( $index > 0 ? ' | ' : '' );
			echo '<a href="' . esc_url( $link['url'] ) . '"' . ( $link['current'] ? ' class="current" aria-current="page"' : '' ) . '>';
			echo esc_html( $link['label'] ) . ' <span class="count">(' . esc_html( number_format_i18n( $link['count'] ) ) . ')</span></a></li>';
		}
		echo '</ul>';
		echo '</div>';
	}

	/**
	 * Render the results of a page, as one list or as one list per settings tab.
	 *
	 * @param array[] $results Results as returned by SettingsSearch::search().
	 * @param string  $query   The searched text.
	 */
	private function render_results( array $results, string $query ): void {
		if ( SettingsSearchLayout::GROUPED_BY_TAB !== $this->options->get_layout() ) {
			echo '<ul class="wc-settings-search-list">';
			foreach ( $results as $result ) {
				$this->render_result( $result, $query );
			}
			echo '</ul>';
			return;
		}

		// The tabs keep the order in which the search engine found them, so the most relevant one comes first.
		$by_tab = array();
		foreach ( $results as $result ) {
			$by_tab[ $result['tab'] ][] = $result;
		}

		foreach ( $by_tab as $tab_results ) {
			$tab_crumb = $tab_results[0]['breadcrumb'][0];

			echo '<h3 class="wc-settings-search-group-heading">';
			echo '<a href="' . esc_url( $tab_crumb['url'] ) . '">' . esc_html( $tab_crumb['label'] ) . '</a> ';
			echo '<span class="count">';
			/* translators: %s: number of results. */
			echo esc_html( sprintf( __( '%s on this page', 'woocommerce' ), number_format_i18n( count( $tab_results ) ) ) );
			echo '</span></h3>';

			echo '<ul class="wc-settings-search-list">';
			foreach ( $tab_results as $result ) {
				$this->render_result( $result, $query, true );
			}
			echo '</ul>';
		}
	}

	/**
	 * Render one result.
	 *
	 * @param array  $result      A result as returned by SettingsSearch::search().
	 * @param string $query       The searched text, added to the links so the terms can be marked on arrival.
	 * @param bool   $is_in_group Whether the result is under the heading of its tab, which is then left out of its location.
	 */
	private function render_result( array $result, string $query, bool $is_in_group = false ): void {
		$scope      = $this->get_scope();
		$with_terms = function ( string $url ) use ( $query, $scope ): string {
			$url = add_query_arg( SearchEntries::SEARCH_ARG, rawurlencode( $query ), $url );

			// The scope goes along so the link back to the results gives the same results.
			return SettingsSearchScope::ALL === $scope ? $url : add_query_arg( self::SCOPE_ARG, $scope->value, $url );
		};
		$has_marks  = $this->options->are_result_marks_enabled();
		$marked     = function ( string $field ) use ( $result, $has_marks ): string {
			return SearchEngine::format( $result[ $field ], $has_marks ? ( $result['highlights'][ $field ] ?? array() ) : array(), '<mark>', '</mark>' );
		};

		$location = array();
		foreach ( array_slice( $result['breadcrumb'], $is_in_group ? 1 : 0, -1 ) as $crumb ) {
			$location[] = '<a href="' . esc_url( $with_terms( $crumb['url'] ) ) . '">' . esc_html( $crumb['label'] ) . '</a>';
		}
		if ( empty( $location ) && ! $is_in_group ) {
			$location[] = esc_html__( 'Settings', 'woocommerce' );
		}

		echo '<li class="wc-settings-search-result wc-settings-search-result--' . esc_attr( $result['kind'] ) . '">';
		if ( ! empty( $location ) ) {
			echo '<div class="wc-settings-search-result__location">' . implode( ' <span aria-hidden="true">›</span> ', $location ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		}
		echo '<div class="wc-settings-search-result__title">';
		echo '<a href="' . esc_url( $with_terms( $result['url'] ) ) . '">' . $marked( 'title' ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by SearchEngine::format().
		if ( $this->options->are_badges_enabled() ) {
			echo ' <span class="wc-settings-search-badge">' . esc_html( $this->get_kind_labels()[ $result['kind'] ] ?? '' ) . '</span>';
		}
		if ( '' !== $result['source_name'] && $this->options->are_source_badges_enabled() ) {
			echo ' <span class="wc-settings-search-badge wc-settings-search-badge--source">' . esc_html( $result['source_name'] ) . '</span>';
		}
		echo '</div>';
		if ( '' !== $result['description'] ) {
			echo '<p class="wc-settings-search-result__description">' . $marked( 'description' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by SearchEngine::format().
		}
		if ( '' !== $result['tip'] ) {
			echo '<p class="wc-settings-search-result__tip">' . $marked( 'tip' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by SearchEngine::format().
		}
		if ( in_array( 'keywords', $result['matched'], true ) ) {
			echo '<p class="wc-settings-search-result__keywords">';
			/* translators: %s: comma-separated list of other names of a setting. */
			echo esc_html( sprintf( __( 'Also known as: %s', 'woocommerce' ), implode( ', ', $result['keywords'] ) ) );
			echo '</p>';
		}
		echo '</li>';
	}

	/**
	 * Render the message shown when nothing is found.
	 *
	 * @param string $query       The searched text.
	 * @param bool   $is_filtered Whether the results are narrowed down: by a scope, or by a filter by tab or by type of result.
	 */
	private function render_empty_state( string $query, bool $is_filtered ): void {
		echo '<div class="wc-settings-search-results__empty">';
		echo '<p><strong>';
		/* translators: %s: the searched text. */
		echo esc_html( sprintf( __( 'No settings found for “%s”.', 'woocommerce' ), $query ) );
		echo '</strong></p>';
		echo '<p>' . esc_html__( 'Check the spelling, or try a more general word.', 'woocommerce' ) . '</p>';
		if ( $is_filtered ) {
			$url = add_query_arg( SearchEntries::SEARCH_ARG, rawurlencode( $query ), admin_url( 'admin.php?page=wc-settings' ) );
			echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Search in all the settings', 'woocommerce' ) . '</a></p>';
		}

		$suggestions = array_filter(
			$this->recent_searches->get(),
			function ( string $search ) use ( $query ): bool {
				return 0 !== strcasecmp( $search, $query );
			}
		);
		if ( ! empty( $suggestions ) ) {
			echo '<p>' . esc_html__( 'Or try one of your recent searches:', 'woocommerce' ) . '</p>';
			echo '<ul class="wc-settings-search-results__suggestions">';
			foreach ( $suggestions as $suggestion ) {
				$url = add_query_arg( SearchEntries::SEARCH_ARG, rawurlencode( $suggestion ), admin_url( 'admin.php?page=wc-settings' ) );
				echo '<li><a class="button" href="' . esc_url( $url ) . '">' . esc_html( $suggestion ) . '</a></li>';
			}
			echo '</ul>';
			echo '<div class="wc-settings-search-results__recent-footer">';
			echo '<span>' . esc_html__( 'Searches that found nothing are not kept.', 'woocommerce' ) . '</span>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::CLEAR_RECENT_ACTION ) . '" />';
			echo '<input type="hidden" name="redirect_to" value="' . esc_attr( add_query_arg( SearchEntries::SEARCH_ARG, rawurlencode( $query ), admin_url( 'admin.php?page=wc-settings' ) ) ) . '" />';
			wp_nonce_field( self::CLEAR_RECENT_ACTION, '_wpnonce', false );
			echo '<button type="submit" class="button-link">' . esc_html__( 'Clear recent searches', 'woocommerce' ) . '</button>';
			echo '</form>';
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Render the pagination, with the markup of the WordPress list tables.
	 *
	 * @param array  $found    Search results as returned by SettingsSearch::search().
	 * @param string $base_url URL of the results screen for the current search and filters.
	 */
	private function render_pagination( array $found, string $base_url ): void {
		$page        = $found['page'];
		$total_pages = $found['total_pages'];

		echo '<div class="tablenav bottom"><div class="tablenav-pages' . ( $total_pages < 2 ? ' one-page' : '' ) . '">';
		echo '<span class="displaying-num">';
		/* translators: %s: number of results. */
		echo esc_html( sprintf( _n( '%s result', '%s results', $found['total'], 'woocommerce' ), number_format_i18n( $found['total'] ) ) );
		echo '</span>';

		if ( $total_pages > 1 ) {
			$buttons = array(
				array( 1, '«', __( 'First page', 'woocommerce' ), $page > 1 ),
				array( $page - 1, '‹', __( 'Previous page', 'woocommerce' ), $page > 1 ),
				null,
				array( $page + 1, '›', __( 'Next page', 'woocommerce' ), $page < $total_pages ),
				array( $total_pages, '»', __( 'Last page', 'woocommerce' ), $page < $total_pages ),
			);

			echo '<span class="pagination-links">';
			foreach ( $buttons as $button ) {
				if ( is_null( $button ) ) {
					echo ' <span class="paging-input"><span class="tablenav-paging-text">';
					/* translators: 1: current page, 2: total pages. */
					echo esc_html( sprintf( _x( '%1$s of %2$s', 'paging', 'woocommerce' ), number_format_i18n( $page ), number_format_i18n( $total_pages ) ) );
					echo '</span></span> ';
					continue;
				}

				list( $target, $symbol, $label, $is_enabled ) = $button;
				if ( $is_enabled ) {
					echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $target, $base_url ) ) . '">';
					echo '<span class="screen-reader-text">' . esc_html( $label ) . '</span><span aria-hidden="true">' . esc_html( $symbol ) . '</span></a> ';
				} else {
					echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">' . esc_html( $symbol ) . '</span> ';
				}
			}
			echo '</span>';
		}

		echo '</div></div>';
	}

	/**
	 * Get the search scope of the current request: the one of the results screen, or of the search the user came from.
	 *
	 * @return SettingsSearchScope
	 */
	private function get_scope(): SettingsSearchScope {
		return SettingsSearchScope::tryFrom( $this->get_query_arg( self::SCOPE_ARG ) ) ?? SettingsSearchScope::ALL;
	}

	/**
	 * Get the labels of the search scopes, for the "Search in" selector of the search box.
	 *
	 * @return array<string, string>
	 */
	private function get_scope_labels(): array {
		return array(
			SettingsSearchScope::ALL->value         => __( 'Everything', 'woocommerce' ),
			SettingsSearchScope::TAB->value         => __( 'Tab names', 'woocommerce' ),
			SettingsSearchScope::SECTION->value     => __( 'Section names', 'woocommerce' ),
			SettingsSearchScope::GROUP->value       => __( 'Group names', 'woocommerce' ),
			SettingsSearchScope::TITLE->value       => __( 'Setting titles', 'woocommerce' ),
			SettingsSearchScope::DESCRIPTION->value => __( 'Setting descriptions', 'woocommerce' ),
		);
	}

	/**
	 * Get the names of the kinds of results, as shown next to each result.
	 *
	 * @return array<string, string>
	 */
	private function get_kind_labels(): array {
		$this->kind_labels ??= array(
			SettingsSearchResultKind::TAB->value        => __( 'Tab', 'woocommerce' ),
			SettingsSearchResultKind::SECTION->value    => __( 'Section', 'woocommerce' ),
			SettingsSearchResultKind::GROUP->value      => __( 'Group', 'woocommerce' ),
			SettingsSearchResultKind::SETTING->value    => __( 'Setting', 'woocommerce' ),
			SettingsSearchResultKind::ITEM->value       => __( 'Setting', 'woocommerce' ),
			SettingsSearchResultKind::SUGGESTION->value => __( 'Suggestion', 'woocommerce' ),
		);

		return $this->kind_labels;
	}

	/**
	 * Get what the script needs to find what the current request asks to locate, when its id is not enough.
	 *
	 * Groups have no id in the settings screen, so the script finds them by the text of their heading.
	 * Items of search providers can come with the CSS selector of their place in the screen.
	 *
	 * @return array{title: string, selector: string}
	 */
	private function get_highlight_hints(): array {
		$hints = array(
			'title'    => '',
			'selector' => '',
		);
		$id    = $this->get_query_arg( SearchEntries::HIGHLIGHT_ARG );
		if ( '' === $id ) {
			return $hints;
		}

		$tab     = $this->get_query_arg( 'tab' );
		$section = SearchEntries::get_section_of_request( $tab, $this->get_query_arg( 'section' ), $this->get_query_arg( 'path' ) );
		foreach ( $this->settings_search->get_entries() as $entry ) {
			if ( $entry['id'] !== $id || ! $this->opens_screen( $entry, $tab, $section ) || ( '' !== $entry['capability'] && ! current_user_can( $entry['capability'] ) ) ) {
				continue;
			}
			if ( SettingsSearchResultKind::GROUP->value === $entry['kind'] ) {
				$hints['title'] = $entry['title'];
			}
			if ( '' !== $entry['selector'] ) {
				$hints['selector'] = $entry['selector'];
			}
		}

		return $hints;
	}

	/**
	 * Check if the link of an entry opens the given settings screen.
	 *
	 * The link of a search provider's item can open another screen than the tab and section the item is listed under.
	 *
	 * @param array  $entry   An entry as built by SearchEntries::create().
	 * @param string $tab     The tab id of the screen.
	 * @param string $section The section id of the screen, empty for the default section.
	 * @return bool
	 */
	private function opens_screen( array $entry, string $tab, string $section ): bool {
		$args = array();
		wp_parse_str( (string) wp_parse_url( $entry['url'], PHP_URL_QUERY ), $args );
		if ( ! is_string( $args['tab'] ?? null ) ) {
			return $entry['tab'] === $tab && $entry['section'] === $section;
		}

		$entry_section = is_string( $args['section'] ?? null ) ? $args['section'] : '';
		$entry_path    = is_string( $args['path'] ?? null ) ? $args['path'] : '';

		return $args['tab'] === $tab && SearchEntries::get_section_of_request( $args['tab'], $entry_section, $entry_path ) === $section;
	}

	/**
	 * Check if the search is enabled and the current user can use it.
	 *
	 * @return bool
	 */
	private function is_available(): bool {
		return SettingsSearch::is_enabled() && current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Get a string argument from the query string of the current request.
	 *
	 * @param string $name The argument name.
	 * @return string The sanitized value, empty if the argument is missing.
	 */
	private function get_query_arg( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Read-only arguments that select what to show, sanitized below.
		$value = $_GET[ $name ] ?? '';

		return is_string( $value ) ? trim( sanitize_text_field( wp_unslash( $value ) ) ) : '';
	}
}
