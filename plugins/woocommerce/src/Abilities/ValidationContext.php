<?php
/**
 * ValidationContext class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * What a validator that ExtensibleAbilities::register_validator() adds gets:
 * the object to check and the call it belongs to. Nothing is saved
 * yet, so loading an object from storage, as with wc_get_product(), returns it
 * as it was before the call.
 *
 * The API is experimental while the `extensible_abilities` feature exists.
 *
 * @since 11.5.0
 */
final class ValidationContext {

	/**
	 * Object to check.
	 *
	 * @var object
	 */
	private $subject;

	/**
	 * Primary object of the call.
	 *
	 * @var object
	 */
	private $primary;

	/**
	 * Objects the call will save.
	 *
	 * @var object[]
	 */
	private array $objects;

	/**
	 * Objects the call will delete or trash.
	 *
	 * @var object[]
	 */
	private array $objects_to_delete;

	/**
	 * Sent fields of the validator's namespace, keyed by object.
	 *
	 * @var \SplObjectStorage<object, array<string, mixed>>
	 */
	private \SplObjectStorage $sent;

	/**
	 * Core creates the context. Extensions only read it.
	 *
	 * @internal
	 *
	 * @param object            $subject           Object to check.
	 * @param object            $primary           Primary object of the call.
	 * @param object[]          $objects           Objects the call will save.
	 * @param object[]          $objects_to_delete Objects the call will delete or trash.
	 * @param \SplObjectStorage $sent              Sent fields of the validator's namespace, keyed by object.
	 * @phpstan-param \SplObjectStorage<object, array<string, mixed>> $sent
	 */
	public function __construct( $subject, $primary, array $objects, array $objects_to_delete, \SplObjectStorage $sent ) {
		$this->subject           = $subject;
		$this->primary           = $primary;
		$this->objects           = $objects;
		$this->objects_to_delete = $objects_to_delete;
		$this->sent              = $sent;
	}

	/**
	 * The object to check, after Core's changes and the field callbacks, before the save. Values that the save calculates, such as
	 * an order total, are the old ones.
	 *
	 * @return object
	 */
	public function object() {
		return $this->subject;
	}

	/**
	 * The primary object of the call. It differs from object() when the object is a variation that the
	 * call saves through its parent. On product-create that parent is not saved yet, so the variation has
	 * no parent ID and a rule reads the parent from here.
	 *
	 * @return object
	 */
	public function primary() {
		return $this->primary;
	}

	/**
	 * Every object the call will save, the primary object first, with the field writes of all of them
	 * applied, so a rule can compare a variation with the other variations of the same call. An object
	 * that the call deletes is only in objects_to_delete().
	 *
	 * @return object[]
	 */
	public function objects(): array {
		return $this->objects;
	}

	/**
	 * Every object the call will delete or trash, of every resource.
	 *
	 * @return object[]
	 */
	public function objects_to_delete(): array {
		return $this->objects_to_delete;
	}

	/**
	 * Whether the call deletes or trashes object(), such as a variation of a deleted parent, or an item
	 * with `delete` in the `variations` input.
	 *
	 * @return bool
	 */
	public function deleting(): bool {
		return in_array( $this->subject, $this->objects_to_delete, true );
	}

	/**
	 * The `field => value` pairs of the validator's namespace that the call sent for an object. Each value
	 * is the sent value, cast to `input_schema` as the field callbacks receive it. A sent null is kept, so
	 * `array_key_exists()` tells "clear the value" from "not sent". A refused value is left out. An object
	 * that got no fields, or is not in the call, gives an empty array. For a field the call did not send,
	 * read the stored value with the extension's own code.
	 *
	 * @param object $subject Object of the call.
	 * @return array<string, mixed>
	 */
	public function sent( $subject ): array {
		return $this->sent->offsetExists( $subject ) ? $this->sent[ $subject ] : array();
	}
}
