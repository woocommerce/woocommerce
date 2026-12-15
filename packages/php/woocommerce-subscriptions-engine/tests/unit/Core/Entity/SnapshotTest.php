<?php
/**
 * Unit tests for the Snapshot entity.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Tests\Unit\Core\Entity;

use ReflectionClass;
use ReflectionMethod;
use UnexpectedValueException;
use PHPUnit\Framework\TestCase;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Snapshot;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ValidationErrorCode;
use Automattic\WooCommerce\SubscriptionsEngine\Tests\Unit\AssertsInvalidInput;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Snapshot
 */
class SnapshotTest extends TestCase {

	use AssertsInvalidInput;

	/**
	 * @testdox create() builds an unsaved snapshot from the given attributes.
	 */
	public function test_create_builds_an_unsaved_snapshot(): void {
		$snapshot = Snapshot::create(
			array(
				'id'               => 99,
				'contract_id'      => 7,
				'type'             => SnapshotType::PLAN,
				'parent_id'        => 3,
				'schema_version'   => 2,
				'payload'          => array( 'name' => 'Monthly' ),
				'date_created_gmt' => '2026-01-01 00:00:00',
			)
		);

		$this->assertNull( $snapshot->get_id() );
		$this->assertNull( $snapshot->get_date_created_gmt() );
		$this->assertSame( 7, $snapshot->get_contract_id() );
		$this->assertSame( 'plan', $snapshot->get_type() );
		$this->assertSame( 3, $snapshot->get_parent_id() );
		$this->assertSame( 2, $snapshot->get_schema_version() );
		$this->assertSame( array( 'name' => 'Monthly' ), $snapshot->get_payload() );
	}

	/**
	 * @testdox create() reports every invalid attribute at once, each with its code, field and params.
	 */
	public function test_create_reports_every_error_at_once(): void {
		$this->assert_invalid_inputs(
			static function (): void {
				Snapshot::create(
					array(
						'contract_id'    => 7,
						'type'           => 'order',
						'schema_version' => 0,
						'payload'        => array( 'amount' => NAN ),
					)
				);
			},
			array(
				array( ValidationErrorCode::NOT_IN_ENUM, 'type', array( 'allowed' => array( 'plan', 'items' ) ) ),
				array(
					ValidationErrorCode::OUT_OF_BOUNDS,
					'schema_version',
					array(
						'min' => 1,
						'max' => 65535,
					),
				),
				array( ValidationErrorCode::INVALID_VALUE, 'payload', array() ),
			)
		);
	}

	/**
	 * @testdox create() refuses an invalid attribute with its code, field and params.
	 * @dataProvider provide_invalid_attributes
	 *
	 * @param array<string, mixed> $args   Attributes to replace.
	 * @param string               $code   Expected error code.
	 * @param string               $field  Expected field.
	 * @param array<string, mixed> $params Expected params.
	 */
	public function test_create_refuses_an_invalid_attribute( array $args, string $code, string $field, array $params ): void {
		$this->assert_invalid_input(
			function () use ( $args ): void {
				$this->snapshot( $args );
			},
			$code,
			$field,
			$params
		);
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2: string, 3: array<string, mixed>}>
	 */
	public function provide_invalid_attributes(): array {
		$bounds = array(
			'min' => 1,
			'max' => 65535,
		);

		return array(
			'missing type'          => array( array( 'type' => null ), ValidationErrorCode::REQUIRED, 'type', array() ),
			'empty type'            => array( array( 'type' => '' ), ValidationErrorCode::REQUIRED, 'type', array() ),
			'non-string type'       => array( array( 'type' => 5 ), ValidationErrorCode::INVALID_TYPE, 'type', array( 'type' => 'string' ) ),
			'unknown type'          => array( array( 'type' => 'PLAN' ), ValidationErrorCode::NOT_IN_ENUM, 'type', array( 'allowed' => array( 'plan', 'items' ) ) ),
			'missing version'       => array( array( 'schema_version' => null ), ValidationErrorCode::REQUIRED, 'schema_version', array() ),
			'non-integer version'   => array( array( 'schema_version' => '1.0' ), ValidationErrorCode::INVALID_TYPE, 'schema_version', array( 'type' => 'integer' ) ),
			'version 0'             => array( array( 'schema_version' => 0 ), ValidationErrorCode::OUT_OF_BOUNDS, 'schema_version', $bounds ),
			'version 65536'         => array( array( 'schema_version' => 65536 ), ValidationErrorCode::OUT_OF_BOUNDS, 'schema_version', $bounds ),
			'missing payload'       => array( array( 'payload' => null ), ValidationErrorCode::REQUIRED, 'payload', array() ),
			'non-array payload'     => array( array( 'payload' => 'text' ), ValidationErrorCode::INVALID_TYPE, 'payload', array( 'type' => 'object' ) ),
			'non-encodable payload' => array( array( 'payload' => array( 'text' => "\xB1\x31" ) ), ValidationErrorCode::INVALID_VALUE, 'payload', array() ),
		);
	}

	/**
	 * @testdox The highest schema version the column holds is accepted.
	 */
	public function test_the_highest_schema_version_is_accepted(): void {
		$this->assertSame( 65535, $this->snapshot( array( 'schema_version' => 65535 ) )->get_schema_version() );
	}

	/**
	 * @testdox A digit string schema version with a leading zero is kept as its integer.
	 */
	public function test_a_leading_zero_schema_version_is_kept_as_its_integer(): void {
		$snapshot = $this->snapshot( array( 'schema_version' => '01' ) );

		$this->assertSame( 1, $snapshot->get_schema_version() );
		$this->assertSame( 1, $snapshot->to_storage()['schema_version'] );
	}

	/**
	 * @testdox A payload nested as deep as json_decode() reads is accepted and round-trips; one level deeper is refused.
	 */
	public function test_the_payload_depth_is_what_storage_reads_back(): void {
		$payload = array();
		for ( $level = 1; $level < 511; $level++ ) {
			$payload = array( $payload );
		}

		$stored            = $this->snapshot( array( 'payload' => $payload ) )->to_storage();
		$stored['payload'] = json_encode( $payload ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$this->assertSame( $payload, Snapshot::from_storage( $stored )->get_payload() );

		$this->assert_invalid_input(
			function () use ( $payload ): void {
				$this->snapshot( array( 'payload' => array( $payload ) ) );
			},
			ValidationErrorCode::INVALID_VALUE,
			'payload'
		);
	}

	/**
	 * @testdox The payload leaves to_storage() as an array and is decoded from JSON on hydration.
	 * @dataProvider provide_payloads
	 *
	 * @param array<int|string, mixed> $payload Payload.
	 */
	public function test_payload_round_trips_through_storage( array $payload ): void {
		$stored = $this->snapshot( array( 'payload' => $payload ) )->to_storage();
		$this->assertSame( $payload, $stored['payload'] );

		$stored['payload']          = json_encode( $payload ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$stored['id']               = '5';
		$stored['date_created_gmt'] = '2026-01-01 00:00:00';
		$hydrated                   = Snapshot::from_storage( $stored );

		$this->assertSame( 5, $hydrated->get_id() );
		$this->assertSame( '2026-01-01 00:00:00', $hydrated->get_date_created_gmt() );
		$this->assertSame( $payload, $hydrated->get_payload() );
	}

	/**
	 * @return array<string, array{0: array<int|string, mixed>}>
	 */
	public function provide_payloads(): array {
		return array(
			'empty'        => array( array() ),
			'nested UTF-8' => array(
				array(
					'name'  => 'Café ☕',
					'items' => array( array( 'taxes' => array( 'total' => array( 3 => '1.50' ) ) ), null, true ),
				),
			),
		);
	}

	/**
	 * @testdox from_storage() throws for a payload that does not decode to an array, naming the snapshot and not the payload.
	 * @dataProvider provide_unreadable_payloads
	 *
	 * @param string|null $payload Stored payload.
	 */
	public function test_from_storage_throws_for_an_unreadable_payload( ?string $payload ): void {
		try {
			Snapshot::from_storage(
				array(
					'id'      => '41',
					'payload' => $payload,
				)
			);
			$this->fail( 'Expected the unreadable payload to throw.' );
		} catch ( UnexpectedValueException $e ) {
			$this->assertSame( 'The payload of snapshot 41 cannot be decoded.', $e->getMessage() );
		}
	}

	/**
	 * @return array<string, array{0: string|null}>
	 */
	public function provide_unreadable_payloads(): array {
		return array(
			'not JSON'      => array( 'not json' ),
			'empty'         => array( '' ),
			'JSON null'     => array( 'null' ),
			'a JSON string' => array( '"text"' ),
			'no value'      => array( null ),
		);
	}

	/**
	 * @testdox from_storage() does not validate the other stored values.
	 */
	public function test_from_storage_keeps_an_unknown_type(): void {
		$snapshot = Snapshot::from_storage(
			array(
				'id'             => '4',
				'contract_id'    => '7',
				'type'           => 'from_a_later_version',
				'schema_version' => '0',
				'payload'        => '[]',
			)
		);

		$this->assertSame( 4, $snapshot->get_id() );
		$this->assertSame( 'from_a_later_version', $snapshot->get_type() );
		$this->assertSame( 0, $snapshot->get_schema_version() );
		$this->assertNull( $snapshot->get_parent_id() );
	}

	/**
	 * @testdox The entity is immutable: it has no setters.
	 */
	public function test_the_entity_has_no_setters(): void {
		$methods = ( new ReflectionClass( Snapshot::class ) )->getMethods( ReflectionMethod::IS_PUBLIC );
		foreach ( $methods as $method ) {
			$this->assertStringStartsNotWith( 'set_', $method->getName() );
		}
	}

	/**
	 * A valid new snapshot with some attributes replaced.
	 *
	 * @param array<string, mixed> $overrides Attributes to replace.
	 */
	private function snapshot( array $overrides = array() ): Snapshot {
		return Snapshot::create(
			$overrides + array(
				'contract_id'    => 7,
				'type'           => SnapshotType::ITEMS,
				'schema_version' => 1,
				'payload'        => array( 'items' => array() ),
			)
		);
	}
}
