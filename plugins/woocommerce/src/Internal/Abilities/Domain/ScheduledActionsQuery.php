<?php
/**
 * Scheduled actions query ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ScheduledActionAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the background jobs in Action Scheduler, without their arguments. The search of Action Scheduler is
 * left out on purpose: it also matches arguments, so it could confirm a value the output hides.
 */
class ScheduledActionsQuery extends AbstractDomainAbility implements AbilityDefinition {

	use ScheduledActionAbilityTrait;

	/**
	 * Filters that `include` cannot be combined with.
	 */
	private const FILTERS = array( 'hook', 'group', 'status', 'attempted_after', 'scheduled_before' );

	/**
	 * Ability ID, stable once released.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/scheduled-actions-query';
	}

	/**
	 * Read-only, shop-manager-level registration.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		$output_schema                        = self::get_collection_output_schema( 'actions', self::get_scheduled_action_output_schema() );
		$output_schema['properties']['total'] = array(
			'type'        => 'integer',
			'description' => __( 'Total number of matching actions across all pages.', 'woocommerce' ),
		);

		return array(
			'label'               => __( 'Query scheduled actions', 'woocommerce' ),
			'description'         => __(
				'List the background jobs under WooCommerce > Status > Scheduled Actions, such as subscription renewals, webhook deliveries, analytics imports and extension jobs, to see which are waiting, failed or overdue. Finished actions are deleted after a while, so an empty result does not prove that a job never ran.',
				'woocommerce'
			),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'include'          => array(
						'type'        => 'array',
						'description' => __( 'Return only these action IDs, at most 100. Cannot be combined with other filters.', 'woocommerce' ),
						'minItems'    => 1,
						'maxItems'    => 100,
						'items'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'hook'             => array(
						'type'        => 'string',
						'description' => __( 'Exact name of the job, at most 191 characters, for example woocommerce_scheduled_subscription_payment for subscription renewals.', 'woocommerce' ),
						'minLength'   => 1,
						'maxLength'   => 191,
					),
					'group'            => array(
						'type'        => 'string',
						'description' => __( 'Exact name of the group, at most 191 characters.', 'woocommerce' ),
						'minLength'   => 1,
						'maxLength'   => 191,
					),
					'status'           => array(
						'type'        => 'string',
						'description' => __( 'A pending action whose scheduled date has passed is overdue.', 'woocommerce' ),
						'enum'        => array(
							\ActionScheduler_Store::STATUS_PENDING,
							\ActionScheduler_Store::STATUS_RUNNING,
							\ActionScheduler_Store::STATUS_COMPLETE,
							\ActionScheduler_Store::STATUS_FAILED,
							\ActionScheduler_Store::STATUS_CANCELED,
						),
					),
					'attempted_after'  => array(
						'type'        => 'string',
						'format'      => 'date-time',
						'description' => __( 'Only actions that last ran at or after this time, for example failures of this week. Without a timezone, the store timezone applies.', 'woocommerce' ),
					),
					'scheduled_before' => array(
						'type'        => 'string',
						'format'      => 'date-time',
						'description' => __( 'Only actions due at or before this time. Without a timezone, the store timezone applies.', 'woocommerce' ),
					),
					'order'            => array(
						'type'        => 'string',
						'description' => __( 'Order by action ID, which follows the time the action was created.', 'woocommerce' ),
						'enum'        => array( 'asc', 'desc' ),
						'default'     => 'desc',
					),
					'page'             => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page'         => array(
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 100,
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			'output_schema'       => $output_schema,
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_read_scheduled_actions' ),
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
	 * List the actions.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ) {
		$error = self::get_unavailable_error();
		if ( null !== $error ) {
			return $error;
		}

		$page     = $input['page'] ?? 1;
		$per_page = $input['per_page'] ?? 20;
		$include  = array_values( array_unique( $input['include'] ?? array() ) );
		$filters  = array_intersect_key( $input, array_flip( self::FILTERS ) );

		if ( $include && $filters ) {
			return new \WP_Error(
				'woocommerce_ability_filters_with_include',
				__( 'Send either include or the other filters, not both.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$order = $input['order'] ?? 'desc';

		if ( $include ) {
			sort( $include );
			$include = 'asc' === $order ? $include : array_reverse( $include );
			$loaded  = array_values( array_filter( array_map( array( __CLASS__, 'load_scheduled_action' ), $include ) ) );
			$total   = count( $loaded );
			$loaded  = array_slice( $loaded, ( $page - 1 ) * $per_page, $per_page );
		} else {
			$query  = self::get_store_query( $filters );
			$store  = \ActionScheduler::store();
			$total  = (int) $store->query_actions( $query, 'count' );
			$ids    = $store->query_actions(
				$query + array(
					// Many actions share a scheduled date, and the store has no second sort key to keep the pages stable.
					'orderby'  => 'action_id',
					'order'    => strtoupper( $order ),
					'offset'   => ( $page - 1 ) * $per_page,
					'per_page' => $per_page,
				)
			);
			$loaded = array_filter( array_map( array( __CLASS__, 'load_scheduled_action' ), array_map( 'intval', (array) $ids ) ) );
		}

		return array(
			'actions'     => array_values( array_map( array( __CLASS__, 'format_scheduled_action' ), $loaded ) ),
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
			'page'        => $page,
			'per_page'    => $per_page,
		);
	}

	/**
	 * Translate the filters for the store, which accepts one bound for each of its two dates.
	 *
	 * @param array $filters Filters from the input.
	 * @return array
	 */
	private static function get_store_query( array $filters ): array {
		$query = array_intersect_key( $filters, array_flip( array( 'hook', 'group', 'status' ) ) );

		if ( isset( $filters['attempted_after'] ) ) {
			$query['modified']         = new \DateTime( $filters['attempted_after'], wp_timezone() );
			$query['modified_compare'] = '>=';
		}

		if ( isset( $filters['scheduled_before'] ) ) {
			$query['date']         = new \DateTime( $filters['scheduled_before'], wp_timezone() );
			$query['date_compare'] = '<=';
		}

		return $query;
	}
}
