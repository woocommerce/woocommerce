<?php
/**
 * CustomerResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Abilities\Resources\DataResource;

defined( 'ABSPATH' ) || exit;

/**
 * Customers count as their user role.
 *
 * @since 11.5.0
 */
final class CustomerResource extends DataResource {

	/**
	 * Core's `customer` resource.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'customer';
	}

	/**
	 * Clauses that the list ability of the resource runs.
	 *
	 * @var string[]|null
	 */
	protected ?array $query_clauses = array( 'include_ids', 'exclude_ids' );

	/**
	 * The user role, such as `customer`.
	 *
	 * @param \WC_Customer $subject An object of the resource.
	 * @return string
	 */
	public function get_object_type( $subject ): string {
		return (string) $subject->get_role();
	}
}
