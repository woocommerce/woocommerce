<?php
/**
 * SettingsSearchRestController class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Internal\RestApiControllerBase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Controller for the REST endpoint that searches in the WooCommerce settings: GET /wc-admin/settings/search.
 *
 * @internal
 */
class SettingsSearchRestController extends RestApiControllerBase {

	/**
	 * The root namespace for the JSON REST API endpoints.
	 *
	 * @var string
	 */
	protected string $route_namespace = 'wc-admin';

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected string $rest_base = 'settings/search';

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
		return 'wc-admin-settings-search';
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
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( $request ) => $this->run( $request, 'search' ),
					'permission_callback' => fn( $request ) => $this->check_permissions( $request ),
					'args'                => $this->get_args_for_search(),
				),
			)
		);
	}

	/**
	 * Search the settings.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	protected function search( WP_REST_Request $request ): WP_REST_Response {
		$found = $this->settings_search->search(
			(string) $request->get_param( 'search' ),
			array(
				'scope'    => $request->get_param( 'scope' ),
				'tab'      => $request->get_param( 'tab' ),
				'kind'     => $request->get_param( 'kind' ),
				'page'     => $request->get_param( 'page' ),
				'per_page' => $request->get_param( 'per_page' ),
				'fuzzy'    => $request->get_param( 'fuzzy' ),
			)
		);

		$pre_tag  = $request->get_param( 'highlight_pre_tag' );
		$post_tag = $request->get_param( 'highlight_post_tag' );
		if ( is_string( $pre_tag ) && is_string( $post_tag ) && '' !== $pre_tag ) {
			foreach ( $found['results'] as &$result ) {
				$result['formatted'] = array();
				foreach ( array( 'title', 'description', 'tip' ) as $field ) {
					$result['formatted'][ $field ] = SearchEngine::format( $result[ $field ], $result['highlights'][ $field ] ?? array(), $pre_tag, $post_tag, 'esc_html' );
				}
			}
			unset( $result );
		}

		$response = new WP_REST_Response( $found );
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
			'search'             => array(
				'description'       => __( 'The text to search for. Text in double quotes is searched as a phrase.', 'woocommerce' ),
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'scope'              => array(
				'description' => __( 'Where to search: everywhere, or only in tab names, section names, group names, setting titles or setting descriptions.', 'woocommerce' ),
				'type'        => 'string',
				'enum'        => SearchEngine::get_scopes(),
				'default'     => 'all',
			),
			'tab'                => array(
				'description'       => __( 'Return only the results under the settings tab with this id.', 'woocommerce' ),
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'kind'               => array(
				'description' => __( 'Return only the results of this kind. Items of search providers that are of no particular kind count as settings.', 'woocommerce' ),
				'type'        => 'string',
				'enum'        => array_merge( array( '' ), SettingsSearch::get_kinds() ),
				'default'     => '',
			),
			'page'               => array(
				'description' => __( 'Current page of the collection.', 'woocommerce' ),
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			),
			'per_page'           => array(
				'description' => __( 'Maximum number of items to be returned in result set.', 'woocommerce' ),
				'type'        => 'integer',
				'default'     => SettingsSearch::DEFAULT_PER_PAGE,
				'minimum'     => 1,
				'maximum'     => 100,
			),
			'fuzzy'              => array(
				'description' => __( 'Whether to look for words with a typo when nothing is found.', 'woocommerce' ),
				'type'        => 'boolean',
				'default'     => true,
			),
			'highlight_pre_tag'  => array(
				'description' => __( 'When set, each result gets a "formatted" object with HTML-escaped texts where this is inserted before each match.', 'woocommerce' ),
				'type'        => 'string',
			),
			'highlight_post_tag' => array(
				'description' => __( 'What to insert after each match in the formatted texts.', 'woocommerce' ),
				'type'        => 'string',
			),
		);
	}
}
