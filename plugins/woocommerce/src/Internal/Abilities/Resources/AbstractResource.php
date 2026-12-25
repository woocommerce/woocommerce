<?php
/**
 * AbstractResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;

defined( 'ABSPATH' ) || exit;

/**
 * A Core resource that registers itself with ExtensibleAbilitiesRuntime. Each callback of the resource is a static method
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
	 * @return ExtensibleAbilitiesResource::*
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
	 * @param int   $id      The ID of the object. A deleted object may no longer carry it.
	 * @return void
	 */
	abstract public static function clean_cache( $subject, int $id ): void;

	/**
	 * The query clauses the list ability of the resource runs, or null when it has none.
	 *
	 * @return string[]|null
	 */
	protected static function get_query_clauses(): ?array {
		return null;
	}

	/**
	 * The arguments the resource registers with.
	 *
	 * @return array<string, mixed>
	 */
	protected static function get_args(): array {
		return array(
			'object_id_callback'   => array( static::class, 'get_object_id' ),
			'object_type_callback' => array( static::class, 'get_object_type' ),
			'clean_cache_callback' => array( static::class, 'clean_cache' ),
			'query_clauses'        => static::get_query_clauses(),
		);
	}

	/**
	 * Register the resource with ExtensibleAbilitiesRuntime.
	 *
	 * @return void
	 */
	public static function register(): void {
		ExtensibleAbilitiesRuntime::register_resource( static::get_name(), static::get_args() );
	}
}
