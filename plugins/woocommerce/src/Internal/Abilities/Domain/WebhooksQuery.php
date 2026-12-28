<?php
/**
 * Webhooks query ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\WebhookAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Lists webhooks with how often their deliveries failed.
 */
class WebhooksQuery extends AbstractDomainAbility implements AbilityDefinition {

	use WebhookAbilityTrait;

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/webhooks-query';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		$output_schema                        = self::get_collection_output_schema( 'webhooks', self::get_webhook_output_schema() );
		$output_schema['properties']['total'] = array(
			'type'        => 'integer',
			'description' => __( 'Total number of matching webhooks across all pages.', 'woocommerce' ),
		);

		return array(
			'label'               => __( 'Query webhooks', 'woocommerce' ),
			'description'         => __( 'List webhooks, newest first, with their topic, delivery URL, status and failure count. A failure_count above 0 or the status disabled points to failed deliveries, but a webhook that was repaired since keeps its count until the next successful delivery. The secret is never returned.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'include'  => array(
						'type'        => 'array',
						'description' => __( 'Return only these webhook IDs, up to 100.', 'woocommerce' ),
						'minItems'    => 1,
						'maxItems'    => 100,
						'items'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'status'   => array(
						'type'        => 'string',
						'description' => __( 'Return only webhooks with this status.', 'woocommerce' ),
						'enum'        => array_keys( wc_get_webhook_statuses() ),
					),
					'search'   => array(
						'type'        => 'string',
						'description' => __( 'Text to find in the webhook name. It does not search the delivery URL. Up to 200 characters.', 'woocommerce' ),
						'maxLength'   => 200,
					),
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 50,
						'minimum' => 1,
						'maximum' => 100,
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			'output_schema'       => $output_schema,
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_query_webhooks' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * List webhooks.
	 *
	 * @param array $input Ability input.
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ): array {
		$page     = $input['page'] ?? 1;
		$per_page = $input['per_page'] ?? 50;

		/**
		 * The webhook data store.
		 *
		 * @var \WC_Webhook_Data_Store $data_store
		 */
		$data_store = \WC_Data_Store::load( 'webhook' );

		// The search cache key is only the values joined by commas. Always sending the status, between the IDs and the search text, keeps different queries from sharing an entry.
		$results = $data_store->search_webhooks(
			array(
				'limit'    => $per_page,
				'offset'   => ( $page - 1 ) * $per_page,
				'paginate' => true,
				'include'  => implode( ',', $input['include'] ?? array() ),
				'status'   => $input['status'] ?? '',
				'search'   => $input['search'] ?? '',
			)
		);

		$webhooks = array();
		foreach ( $results->webhooks as $webhook_id ) {
			$webhook = wc_get_webhook( $webhook_id );
			if ( $webhook ) {
				$webhooks[] = self::format_webhook_for_response( $webhook );
			}
		}

		return array(
			'webhooks'    => $webhooks,
			'total'       => $results->total,
			'total_pages' => (int) ceil( $results->total / $per_page ),
			'page'        => $page,
			'per_page'    => $per_page,
		);
	}

	/**
	 * Check webhook read access, as the REST webhooks endpoint does.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_query_webhooks(): bool {
		return (bool) wc_rest_check_manager_permissions( 'webhooks', 'read' );
	}
}
