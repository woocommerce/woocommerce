<?php
/**
 * Snapshot - a stored copy of plan terms or billed items, written on the owning extension's command.
 *
 * The engine gives the payload no meaning: it is the extension's opaque data, stored as JSON with a
 * `schema_version` the extension sets and reads. `type` ({@see SnapshotType}) decides which links may
 * use the snapshot, and `parent_id` is the extension's optional reference to the source. Snapshots
 * are immutable: there are no setters, and a stored one is built with {@see self::from_storage()}.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine\Core\Entity
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Core\Entity;

use UnexpectedValueException;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ArgumentValidator;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\Coercion;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\InvalidInputException;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshot entity.
 *
 * Construct via {@see self::create()} for a new (unsaved) snapshot or
 * {@see self::from_storage()} when hydrating a stored row.
 */
final class Snapshot {

	/**
	 * Snapshot id, or null before it is persisted.
	 *
	 * @var int|null
	 */
	private $id;

	/**
	 * Contract id.
	 *
	 * @var int
	 */
	private $contract_id;

	/**
	 * Snapshot type. See {@see SnapshotType}.
	 *
	 * @var string
	 */
	private $type;

	/**
	 * The extension's reference to the source (for example the plan id), or null.
	 *
	 * @var int|null
	 */
	private $parent_id;

	/**
	 * Payload format version, set and read by the extension.
	 *
	 * @var int
	 */
	private $schema_version;

	/**
	 * The extension's opaque payload.
	 *
	 * @var array<int|string, mixed>
	 */
	private $payload;

	/**
	 * When the engine stored the snapshot (GMT `Y-m-d H:i:s`), or null before it is persisted.
	 *
	 * @var string|null
	 */
	private $date_created_gmt;

	/**
	 * Use {@see self::create()} or {@see self::from_storage()}. Coerces each attribute to its
	 * property type; unknown keys are ignored, missing keys take the default.
	 *
	 * @param array<string, mixed> $data Raw attributes keyed by property name.
	 */
	private function __construct( array $data ) {
		$this->id               = Coercion::coerce_nullable_int( $data['id'] ?? null );
		$this->contract_id      = Coercion::coerce_int( $data['contract_id'] ?? null );
		$this->type             = Coercion::coerce_string( $data['type'] ?? null );
		$this->parent_id        = Coercion::coerce_nullable_int( $data['parent_id'] ?? null );
		$this->schema_version   = Coercion::coerce_int( $data['schema_version'] ?? null );
		$this->payload          = is_array( $data['payload'] ?? null ) ? $data['payload'] : array();
		$this->date_created_gmt = Coercion::coerce_nullable_string( $data['date_created_gmt'] ?? null );
	}

	/**
	 * Build a new, unsaved snapshot. `type` is one of {@see SnapshotType}, `schema_version` is 1 to
	 * 65535, and `payload` is a JSON-encodable array (it may be empty). Every invalid attribute is
	 * reported in one exception.
	 *
	 * @param array<string, mixed> $args `contract_id`, `type`, `schema_version`, `payload`, `parent_id`.
	 * @throws InvalidInputException If the snapshot attributes are not valid.
	 */
	public static function create( array $args ): self {
		// A new snapshot is always unsaved; the engine sets the id and the creation time on insert.
		unset( $args['id'], $args['date_created_gmt'] );

		$errors = array_filter(
			array(
				self::get_type_error( $args['type'] ?? null ),
				self::get_schema_version_error( $args['schema_version'] ?? null ),
				self::get_payload_error( $args['payload'] ?? null ),
			)
		);
		if ( array() !== $errors ) {
			throw InvalidInputException::from_errors( array_values( $errors ) );
		}

		// Keep the validated integer: a digit string such as '01' would otherwise coerce to 0.
		$args['schema_version'] = ArgumentValidator::validate_schema_version( $args['schema_version'] );

		return new self( $args );
	}

	/**
	 * Hydrate from a stored row, decoding the JSON payload. A payload that cannot be decoded throws,
	 * so it never reads as an empty one; the other stored values are not validated.
	 *
	 * @param array<string, mixed> $row Snapshot row.
	 * @throws UnexpectedValueException If the payload does not decode to an array.
	 */
	public static function from_storage( array $row ): self {
		$payload = $row['payload'] ?? null;
		if ( is_string( $payload ) ) {
			$payload = json_decode( $payload, true );
		}
		if ( ! is_array( $payload ) ) {
			throw new UnexpectedValueException( sprintf( 'The payload of snapshot %d cannot be decoded.', Coercion::coerce_int( $row['id'] ?? null ) ) );
		}
		$row['payload'] = $payload;

		return new self( $row );
	}

	/**
	 * Snapshot id, or null before save.
	 */
	public function get_id(): ?int {
		return $this->id;
	}

	/**
	 * Contract id.
	 */
	public function get_contract_id(): int {
		return $this->contract_id;
	}

	/**
	 * Snapshot type. See {@see SnapshotType}.
	 */
	public function get_type(): string {
		return $this->type;
	}

	/**
	 * The extension's reference to the source, or null.
	 */
	public function get_parent_id(): ?int {
		return $this->parent_id;
	}

	/**
	 * Payload format version, set and read by the extension.
	 */
	public function get_schema_version(): int {
		return $this->schema_version;
	}

	/**
	 * The extension's payload.
	 *
	 * @return array<int|string, mixed>
	 */
	public function get_payload(): array {
		return $this->payload;
	}

	/**
	 * When the engine stored the snapshot (GMT `Y-m-d H:i:s`), or null before save.
	 */
	public function get_date_created_gmt(): ?string {
		return $this->date_created_gmt;
	}

	/**
	 * The stored columns. The payload stays an array: the repository encodes it as JSON.
	 *
	 * @return array{id: int|null, contract_id: int, type: string, parent_id: int|null, schema_version: int, payload: array<int|string, mixed>, date_created_gmt: string|null}
	 */
	public function to_storage(): array {
		return array(
			'id'               => $this->id,
			'contract_id'      => $this->contract_id,
			'type'             => $this->type,
			'parent_id'        => $this->parent_id,
			'schema_version'   => $this->schema_version,
			'payload'          => $this->payload,
			'date_created_gmt' => $this->date_created_gmt,
		);
	}

	/**
	 * The error for a type that is not one of {@see SnapshotType}, or null.
	 *
	 * @param mixed $type Type to check.
	 */
	private static function get_type_error( $type ): ?InvalidInputException {
		try {
			ArgumentValidator::validate_snapshot_type( 'type', $type );
		} catch ( InvalidInputException $e ) {
			return $e;
		}

		return null;
	}

	/**
	 * The error for a schema version that is missing or not an integer the column holds, or null.
	 *
	 * @param mixed $schema_version Schema version to check.
	 */
	private static function get_schema_version_error( $schema_version ): ?InvalidInputException {
		try {
			ArgumentValidator::validate_schema_version( $schema_version );
		} catch ( InvalidInputException $e ) {
			return $e;
		}

		return null;
	}

	/**
	 * The error for a payload that is missing or not a JSON-encodable array, or null.
	 *
	 * @param mixed $payload Payload to check.
	 */
	private static function get_payload_error( $payload ): ?InvalidInputException {
		try {
			ArgumentValidator::validate_required_array( 'payload', $payload );
			ArgumentValidator::validate_payload( $payload );
		} catch ( InvalidInputException $e ) {
			return $e;
		}

		return null;
	}
}
