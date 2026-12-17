<?php
/**
 * AfterCompleteContext class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * What a callback that ExtensibleAbilities::register_after_complete() adds gets: the
 * saved objects of its own resource and the ability call they belong to. It runs
 * once the change is final. Its methods match AfterSaveContext today, with no
 * promise that they stay the same.
 *
 * The API is experimental while the `extensible_abilities` feature exists.
 *
 * @since 11.5.0
 */
final class AfterCompleteContext {

	/**
	 * Name of the ability.
	 *
	 * @var string
	 */
	private string $ability;

	/**
	 * Primary object of the call.
	 *
	 * @var object
	 */
	private $primary;

	/**
	 * Saved objects of the callback's own resource.
	 *
	 * @var object[]
	 */
	private array $saved;

	/**
	 * Objects of the callback's own resource that the call deleted for good.
	 *
	 * @var object[]
	 */
	private array $deleted;

	/**
	 * Objects of the callback's own resource that the call moved to the trash.
	 *
	 * @var object[]
	 */
	private array $trashed;

	/**
	 * Sent fields of the callback's namespace, keyed by object.
	 *
	 * @var \SplObjectStorage<object, array<string, mixed>>
	 */
	private \SplObjectStorage $sent;

	/**
	 * Core creates the context. Extensions only read it.
	 *
	 * @internal
	 *
	 * @param string            $ability Name of the ability.
	 * @param object            $primary Primary object of the call.
	 * @param object[]          $saved   Saved objects of the callback's own resource.
	 * @param object[]          $deleted Objects of the callback's own resource that the call deleted for good.
	 * @param object[]          $trashed Objects of the callback's own resource that the call moved to the trash.
	 * @param \SplObjectStorage $sent    Sent fields of the callback's namespace, keyed by object.
	 * @phpstan-param \SplObjectStorage<object, array<string, mixed>> $sent
	 */
	public function __construct( string $ability, $primary, array $saved, array $deleted, array $trashed, \SplObjectStorage $sent ) {
		$this->ability = $ability;
		$this->primary = $primary;
		$this->saved   = $saved;
		$this->deleted = $deleted;
		$this->trashed = $trashed;
		$this->sent    = $sent;
	}

	/**
	 * The name of the ability, such as `woocommerce/product-update`.
	 *
	 * @return string
	 */
	public function ability(): string {
		return $this->ability;
	}

	/**
	 * The primary object of the call, also when it belongs to another resource or the call deleted it.
	 *
	 * @return object
	 */
	public function primary() {
		return $this->primary;
	}

	/**
	 * Every saved object of the callback's own resource, the primary object first unless the call
	 * deleted it. It is empty when the call only deleted or trashed objects of the resource.
	 *
	 * @return object[]
	 */
	public function saved(): array {
		return $this->saved;
	}

	/**
	 * Every object of the callback's own resource that the call deleted for good, as it was before the delete, with its ID.
	 *
	 * @return object[]
	 */
	public function deleted(): array {
		return $this->deleted;
	}

	/**
	 * Every object of the callback's own resource that the call moved to the trash. It can be restored, so a callback keeps what a restore needs.
	 *
	 * @return object[]
	 */
	public function trashed(): array {
		return $this->trashed;
	}

	/**
	 * The `field => value` pairs of the callback's namespace that the call sent for an object. Each value
	 * is the sent value, cast to `input_schema` as the field callbacks receive it, and not what the
	 * `stage_callback` stored. A sent null is kept, so `array_key_exists()` tells "clear the value" from
	 * "not sent". A refused value is left out. An object that got no fields, or is not in the call, gives
	 * an empty array.
	 *
	 * @param object $subject Object of the call.
	 * @return array<string, mixed>
	 */
	public function sent( $subject ): array {
		return $this->sent->offsetExists( $subject ) ? $this->sent[ $subject ] : array();
	}
}
