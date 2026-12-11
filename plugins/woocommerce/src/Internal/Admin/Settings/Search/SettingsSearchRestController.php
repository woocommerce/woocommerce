<?php
/**
 * SettingsSearchRestController class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchHighlights;
use Automattic\WooCommerce\Enums\SettingsSearchResultKind;
use Automattic\WooCommerce\Enums\SettingsSearchScope;
use Automattic\WooCommerce\Internal\RestApiControllerBase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Controller for the REST endpoints that search in the WooCommerce settings. Both run the same search:
 *
 * - GET /wc/v3/settings-search/search is the public one. It returns a list of results, as other wc/v3
 *   collections do, each with a link to its setting in the REST settings API when it has one.
 * - GET /wc-admin/settings/search is for the search box of the settings screens, and returns what the box needs.
 *
 * @internal
 */
class SettingsSearchRestController extends RestApiControllerBase {

	/**
	 * Namespace and route of the endpoint of the search box.
	 */
	private const ADMIN_NAMESPACE = 'wc-admin';
	private const ADMIN_ROUTE     = '/settings/search';

	/**
	 * Route of the public endpoint, in the namespace of the class.
	 */
	private const PUBLIC_ROUTE = '/settings-search/search';

	/**
	 * The keys of a search result that the public endpoint returns as they are.
	 */
	private const PUBLIC_RESULT_KEYS = array( 'id', 'kind', 'tab', 'section', 'title', 'description', 'tip', 'keywords', 'url', 'breadcrumb', 'source', 'source_name', 'matched', 'settings_group', 'setting_id', 'highlights' );

	/**
	 * The settings search service.
	 *
	 * @var SettingsSearch
	 */
	private SettingsSearch $settings_search;

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param SettingsSearch $settings_search The settings search service.
	 */
	final public function init( SettingsSearch $settings_search ): void {
		$this->settings_search = $settings_search;
	}

	/**
	 * Get the WooCommerce REST API namespace for the class.
	 *
	 * @return string
	 */
	protected function get_rest_api_namespace(): string {
		return 'settings-search';
	}

	/**
	 * Register the REST API endpoints handled by this controller.
	 */
	public function register_routes(): void {
		if ( ! SettingsSearch::is_enabled() ) {
			return;
		}

		register_rest_route(
			$this->route_namespace,
			self::PUBLIC_ROUTE,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'search' ),
					'permission_callback' => fn( $request ) => $this->check_permissions( $request ),
					'args'                => array_merge( $this->get_args_for_search(), $this->get_highlights_arg() ),
				),
				'schema' => fn() => $this->get_result_schema(),
			)
		);

		register_rest_route(
			self::ADMIN_NAMESPACE,
			self::ADMIN_ROUTE,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'search_for_box' ),
					'permission_callback' => fn( $request ) => $this->check_permissions( $request ),
					'args'                => $this->get_args_for_search(),
				),
			)
		);
	}

	/**
	 * Search the settings, for the public endpoint.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	protected function search( WP_REST_Request $request ): WP_REST_Response {
		$found  = $this->find( $request, (string) $request->get_param( 'highlights' ) );
		$server = rest_get_server();

		$items = array();
		foreach ( $found['results'] as $result ) {
			$item          = array_intersect_key( $result, array_flip( self::PUBLIC_RESULT_KEYS ) );
			$item['fuzzy'] = $found['fuzzy'];
			if ( isset( $item['highlights'] ) ) {
				// So that a result found only by the names of its ancestors has an empty object, not an empty list.
				$item['highlights'] = (object) $item['highlights'];
			}

			$response = new WP_REST_Response( $item );
			$group    = $result['settings_group'] ?? '';
			$id       = $result['setting_id'] ?? '';
			// Ids with other characters, like the ones of options kept in an array, have no route in the REST settings API.
			if ( 1 === preg_match( '/^[\w-]+$/', $group ) && 1 === preg_match( '/^[\w-]+$/', $id ) ) {
				$response->add_link( 'setting', rest_url( sprintf( '/%s/settings/%s/%s', $this->route_namespace, $group, $id ) ) );
			}

			$items[] = $server->response_to_data( $response, false );
		}

		return $this->with_totals( new WP_REST_Response( $items ), $found );
	}

	/**
	 * Search the settings, for the search box.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	protected function search_for_box( WP_REST_Request $request ): WP_REST_Response {
		// The box marks the words in JavaScript strings, which are indexed in UTF-16 code units.
		$found = $this->find( $request, SettingsSearchHighlights::UTF16_CODE_UNITS->value );

		return $this->with_totals( new WP_REST_Response( $found ), $found );
	}

	/**
	 * Run the search that a request asks for.
	 *
	 * @param WP_REST_Request $request    The request.
	 * @param string          $highlights Value of SettingsSearchHighlights: whether to return the highlights, and their unit.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array What SettingsSearch::search() returns.
	 */
	private function find( WP_REST_Request $request, string $highlights ): array {
		return $this->settings_search->search(
			(string) $request->get_param( 'search' ),
			array(
				'scope'      => $request->get_param( 'scope' ),
				'tab'        => $request->get_param( 'tab' ),
				'kind'       => $request->get_param( 'kind' ),
				'page'       => $request->get_param( 'page' ),
				'per_page'   => $request->get_param( 'per_page' ),
				'fuzzy'      => $request->get_param( 'fuzzy' ),
				'highlights' => $highlights,
			)
		);
	}

	/**
	 * Add the headers with the number of results and of pages to a response.
	 *
	 * @param WP_REST_Response $response The response.
	 * @param array            $found    What SettingsSearch::search() returned.
	 * @return WP_REST_Response
	 */
	private function with_totals( WP_REST_Response $response, array $found ): WP_REST_Response {
		$response->header( 'X-WP-Total', (string) $found['total'] );
		$response->header( 'X-WP-TotalPages', (string) $found['total_pages'] );

		return $response;
	}

	/**
	 * Check that the current user can see the settings.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return bool|WP_Error
	 */
	private function check_permissions( WP_REST_Request $request ) {
		if ( wc_rest_check_manager_permissions( 'settings', 'read' ) ) {
			return true;
		}

		$error = $this->get_authentication_error_by_method( $request->get_method() );

		return new WP_Error(
			$error['code'] ?? 'woocommerce_rest_cannot_view',
			$error['message'] ?? __( 'Sorry, you cannot view resources.', 'woocommerce' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Get the accepted arguments for the search endpoint.
	 *
	 * @return array
	 */
	private function get_args_for_search(): array {
		return array(
			'search'   => array(
				'description'       => __( 'The text to search for. Text in double quotes is searched as a phrase.', 'woocommerce' ),
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'scope'    => array(
				'description' => __( 'Where to search: everywhere, or only in tab names, section names, group names, setting titles or setting descriptions.', 'woocommerce' ),
				'type'        => 'string',
				'enum'        => SearchEngine::get_scopes(),
				'default'     => SettingsSearchScope::ALL->value,
			),
			'tab'      => array(
				'description'       => __( 'Return only the results under the settings tab with this id.', 'woocommerce' ),
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'kind'     => array(
				'description' => __( 'Return only the results of this kind. Items of search providers that are of no particular kind count as settings.', 'woocommerce' ),
				'type'        => 'string',
				'enum'        => array_merge( array( '' ), SettingsSearch::get_kinds() ),
				'default'     => '',
			),
			'page'     => array(
				'description' => __( 'Current page of the collection.', 'woocommerce' ),
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			),
			'per_page' => array(
				'description' => __( 'Maximum number of items to be returned in result set.', 'woocommerce' ),
				'type'        => 'integer',
				'default'     => SettingsSearch::DEFAULT_PER_PAGE,
				'minimum'     => 1,
				'maximum'     => 100,
			),
			'fuzzy'    => array(
				'description' => __( 'Whether to look for words with a typo when nothing is found.', 'woocommerce' ),
				'type'        => 'boolean',
				'default'     => true,
			),
		);
	}

	/**
	 * Get the argument of the public endpoint that asks for the highlights.
	 *
	 * @return array
	 */
	private function get_highlights_arg(): array {
		return array(
			'highlights' => array(
				'description' => __( 'Whether to return where the searched words were found in each result, and the unit of the offsets: UTF-16 code units (the ones of JavaScript strings) or characters (Unicode code points).', 'woocommerce' ),
				'type'        => 'string',
				'enum'        => array_column( SettingsSearchHighlights::cases(), 'value' ),
				'default'     => SettingsSearchHighlights::NONE->value,
			),
		);
	}

	/**
	 * Get the schema of a search result.
	 *
	 * @return array
	 */
	private function get_result_schema(): array {
		$text = fn( string $description ): array => array(
			'description' => $description,
			'type'        => 'string',
			'context'     => array( 'view' ),
			'readonly'    => true,
		);

		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'settings_search_result',
			'type'       => 'object',
			'properties' => array(
				'id'             => $text( __( 'Id of the result. For settings, the id of the setting.', 'woocommerce' ) ),
				'kind'           => array_merge(
					$text( __( 'What the result is.', 'woocommerce' ) ),
					array( 'enum' => array_column( SettingsSearchResultKind::cases(), 'value' ) )
				),
				'tab'            => $text( __( 'Id of the settings tab where the result is.', 'woocommerce' ) ),
				'section'        => $text( __( 'Id of the section of the tab where the result is. Empty for the default section.', 'woocommerce' ) ),
				'title'          => $text( __( 'Name of the result, as plain text.', 'woocommerce' ) ),
				'description'    => $text( __( 'Description of the result, as plain text.', 'woocommerce' ) ),
				'tip'            => $text( __( 'Help text of the result, as plain text.', 'woocommerce' ) ),
				'keywords'       => array(
					'description' => __( 'Other words the result is found by.', 'woocommerce' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'context'     => array( 'view' ),
					'readonly'    => true,
				),
				'url'            => array_merge(
					$text( __( 'URL of the admin screen that shows the result.', 'woocommerce' ) ),
					array( 'format' => 'uri' )
				),
				'breadcrumb'     => array(
					'description' => __( 'Where the result is, from its settings tab down to the result itself.', 'woocommerce' ),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'label' => array( 'type' => 'string' ),
							'url'   => array( 'type' => 'string' ),
						),
					),
					'context'     => array( 'view' ),
					'readonly'    => true,
				),
				'source'         => $text( __( 'Where the result comes from: "core", the directory of a plugin, "theme:" and the directory of a theme, or "mu-plugin:" and the file of a must-use plugin.', 'woocommerce' ) ),
				'source_name'    => $text( __( 'Name of the plugin or theme the result comes from. Empty for WooCommerce.', 'woocommerce' ) ),
				'matched'        => array(
					'description' => __( 'The fields where the searched words were found.', 'woocommerce' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'context'     => array( 'view' ),
					'readonly'    => true,
				),
				'fuzzy'          => array(
					'description' => __( 'Whether the result was found by words similar to the searched ones, because nothing matched them exactly.', 'woocommerce' ),
					'type'        => 'boolean',
					'context'     => array( 'view' ),
					'readonly'    => true,
				),
				'settings_group' => $text( __( 'Only for settings of settings pages: the id of the group of the setting in the REST settings API.', 'woocommerce' ) ),
				'setting_id'     => $text( __( 'Only for settings of settings pages: the id of the setting in the REST settings API.', 'woocommerce' ) ),
				'highlights'     => array(
					'description'          => __( 'Only when asked for with the highlights argument: where the searched words were found, by field. Each place is a pair of start and length, in the unit asked for.', 'woocommerce' ),
					'type'                 => 'object',
					'additionalProperties' => array(
						'type'  => 'array',
						'items' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
					),
					'context'              => array( 'view' ),
					'readonly'             => true,
				),
			),
		);
	}
}
