<?php
/**
 * AbstractResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;

defined( 'ABSPATH' ) || exit;

/**
 * A Core resource that registers itself with ExtensibleAbilities. Each callback of the resource is a static method
 * of its class.
 *
 * @internal
 *
 * @since 11.5.0
 */
abstract class AbstractResource {

	/**
	 * Slug of the resource, such as `product`.
	 *
	 * @return string
	 */
	abstract protected static function get_name(): string;

	/**
	 * The ID of an object of the resource.
	 *
	 * @param mixed $subject An object of the resource.
	 * @return int
	 */
	abstract public static function get_object_id( $subject ): int;

	/**
	 * The type of an object of the resource.
	 *
	 * @param mixed $subject An object of the resource.
	 * @return string
	 */
	abstract public static function get_object_type( $subject ): string;

	/**
	 * Drop the caches of an object after a rollback undid its save.
	 *
	 * @param mixed $subject An object of the resource.
	 * @return void
	 */
	abstract public static function clean_cache( $subject ): void;

	/**
	 * The other types an object counts as.
	 *
	 * @param mixed $subject An object of the resource.
	 * @return string[]
	 */
	public static function get_parent_types( $subject ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Matches the parent_types_callback signature.
		return array();
	}

	/**
	 * The query clauses the list ability of the resource runs, or null when it has none.
	 *
	 * @return string[]|null
	 */
	protected static function get_query_clauses(): ?array {
		return null;
	}

	/**
	 * Register the resource with ExtensibleAbilities.
	 *
	 * @return void
	 */
	public static function register(): void {
		$args = array(
			'object_id_callback'    => array( static::class, 'get_object_id' ),
			'object_type_callback'  => array( static::class, 'get_object_type' ),
			'parent_types_callback' => array( static::class, 'get_parent_types' ),
			'clean_cache_callback'  => array( static::class, 'clean_cache' ),
		);

		$query_clauses = static::get_query_clauses();
		if ( null !== $query_clauses ) {
			$args['query_clauses'] = $query_clauses;
		}

		ExtensibleAbilities::register_resource( static::get_name(), $args );
	}
}
