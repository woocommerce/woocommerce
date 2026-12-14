<?php
/**
 * CallbackResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Abilities\Resources\AbstractResource;

defined( 'ABSPATH' ) || exit;

/**
 * A resource registered with the array arguments of `register_resource()`, which ExtensibleAbilities checked.
 *
 * @since 11.5.0
 */
final class CallbackResource extends AbstractResource {

	/**
	 * The slug it was registered under.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * The checked arguments, with the callbacks under their argument names.
	 *
	 * @var array<string, mixed>
	 */
	private array $args;

	/**
	 * The query clauses of the arguments become the mutable clauses of the resource.
	 *
	 * @param string               $name Slug of the resource.
	 * @param array<string, mixed> $args Checked arguments of `register_resource()`.
	 */
	public function __construct( string $name, array $args ) {
		$this->name          = $name;
		$this->args          = $args;
		$this->query_clauses = $args['query_clauses'] ?? null;
	}

	/**
	 * The slug it was registered under.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return $this->name;
	}

	/**
	 * Zero while the object is not saved yet.
	 *
	 * @param object $subject An object of the resource.
	 * @return int
	 */
	public function get_object_id( $subject ): int {
		return (int) call_user_func( $this->args['object_id_callback'], $subject );
	}

	/**
	 * Whatever the `object_type_callback` returns, as a string.
	 *
	 * @param object $subject An object of the resource.
	 * @return string
	 */
	public function get_object_type( $subject ): string {
		return (string) call_user_func( $this->args['object_type_callback'], $subject );
	}

	/**
	 * Only the strings the `parent_types_callback` returns, since an extension's callback can return anything.
	 *
	 * @param object $subject An object of the resource.
	 * @return string[]
	 */
	public function get_parent_types( $subject ): array {
		if ( ! isset( $this->args['parent_types_callback'] ) ) {
			return array();
		}
		$parents = call_user_func( $this->args['parent_types_callback'], $subject );
		return is_array( $parents ) ? array_values( array_filter( $parents, 'is_string' ) ) : array();
	}

	/**
	 * Does nothing without a `clean_cache_callback`.
	 *
	 * @param object $subject An object of the resource.
	 * @return void
	 */
	public function clean_cache( $subject ): void {
		if ( isset( $this->args['clean_cache_callback'] ) ) {
			call_user_func( $this->args['clean_cache_callback'], $subject, $this->get_object_id( $subject ) );
		}
	}
}
