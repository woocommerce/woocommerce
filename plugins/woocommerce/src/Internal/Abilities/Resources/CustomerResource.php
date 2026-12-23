<?php
/**
 * CustomerResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `customer` resource. The type of a customer is its role.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class CustomerResource extends WCDataResource {

	/**
	 * Slug of the resource.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::CUSTOMER;
	}

	/**
	 * The role of the customer.
	 *
	 * @param \WC_Customer $subject The object.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		return $subject->get_role();
	}

	/**
	 * The query clauses the list ability runs.
	 *
	 * @return string[]
	 */
	protected static function get_query_clauses(): array {
		return array( 'include_ids', 'exclude_ids' );
	}
}
