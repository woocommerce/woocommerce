<?php
/**
 * AbstractResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Abilities\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the query clauses, which an extension can change on a registered resource.
 *
 * @since 11.5.0
 */
abstract class AbstractResource implements ExtensibleResource {

	/**
	 * Null allows any clause.
	 *
	 * @var string[]|null
	 */
	protected ?array $query_clauses = null;

	/**
	 * Every type counts only as itself unless a resource says otherwise.
	 *
	 * @since 11.5.0
	 *
	 * @param object $subject An object of the resource.
	 * @return string[]
	 */
	public function get_parent_types( $subject ): array {
		return array();
	}

	/**
	 * Null allows any clause.
	 *
	 * @since 11.5.0
	 *
	 * @return string[]|null
	 */
	public function get_query_clauses(): ?array {
		return $this->query_clauses;
	}

	/**
	 * Does nothing on a resource that allows any clause.
	 *
	 * @since 11.5.0
	 *
	 * @param string ...$clauses Clause names, such as `meta_query`.
	 * @return void
	 */
	public function add_query_clauses( string ...$clauses ): void {
		if ( null !== $this->query_clauses ) {
			$this->query_clauses = array_values( array_unique( array_merge( $this->query_clauses, $clauses ) ) );
		}
	}

	/**
	 * Removing the last clause leaves a resource whose filters can return no clause at all.
	 *
	 * @since 11.5.0
	 *
	 * @param string ...$clauses Clause names, such as `meta_query`.
	 * @return void
	 */
	public function remove_query_clauses( string ...$clauses ): void {
		if ( null !== $this->query_clauses ) {
			$this->query_clauses = array_values( array_diff( $this->query_clauses, $clauses ) );
		}
	}

	/**
	 * Keeps no cache of its own unless a resource says otherwise.
	 *
	 * @since 11.5.0
	 *
	 * @param object $subject An object of the resource.
	 * @return void
	 */
	public function clean_cache( $subject ): void {
	}
}
