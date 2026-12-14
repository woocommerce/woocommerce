<?php
/**
 * ExtensibleResource interface file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Abilities\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * The objects of one resource, such as `product`, as the extensible abilities see them.
 *
 * @since 11.5.0
 */
interface ExtensibleResource {

	/**
	 * A slug of lowercase letters, numbers, dashes and underscores, such as `product_term`; fields and abilities use it.
	 *
	 * @since 11.5.0
	 *
	 * @return string
	 */
	public function get_name(): string;

	/**
	 * Zero while the object is not saved yet.
	 *
	 * @since 11.5.0
	 *
	 * @param object $subject An object of the resource.
	 * @return int
	 */
	public function get_object_id( $subject ): int;

	/**
	 * Compared with the `object_types` of a field, such as the product type or the taxonomy of a term.
	 *
	 * @since 11.5.0
	 *
	 * @param object $subject An object of the resource.
	 * @return string
	 */
	public function get_object_type( $subject ): string;

	/**
	 * Other types the object counts as, so a field that lists one of them also applies unless it is `exact`.
	 *
	 * @since 11.5.0
	 *
	 * @param object $subject An object of the resource.
	 * @return string[]
	 */
	public function get_parent_types( $subject ): array;

	/**
	 * Clauses the list ability of the resource runs, so a query filter can return only these. Null allows any clause.
	 *
	 * @since 11.5.0
	 *
	 * @return string[]|null
	 */
	public function get_query_clauses(): ?array;

	/**
	 * Called after a rollback undid a save or delete of the object, so a later read sees the database again.
	 *
	 * @since 11.5.0
	 *
	 * @param object $subject An object of the resource.
	 * @return void
	 */
	public function clean_cache( $subject ): void;
}
