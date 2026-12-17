<?php
/**
 * Actionable ability class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Abilities;

use Automattic\WooCommerce\Internal\Abilities\Ability;
use Automattic\WooCommerce\Internal\Utilities\DatabaseTransaction;

defined( 'ABSPATH' ) || exit;

/**
 * An ability that changes a primary object, and optionally secondary objects,
 * and saves them in one call. Register it with a subclass as the
 * `ability_class`. The execute callback loads the primary object, checks the
 * `extensions` input against the field input schemas, changes the objects in memory,
 * runs the `validate_callback` and then the `stage_callback` of each field, runs the
 * validators that ExtensibleAbilities::register_validator() adds, saves, runs the
 * `after_save_callback` of each field, and then prepares the response. A rejection before the save saves nothing. When prepare_response()
 * returns a WP_Error or throws, the change is already saved, so the error message names
 * the saved object, and the error data gets `saved` set to true and the `id`
 * of the object.
 *
 * The input schema gets the `extensions` property of the resource, so the
 * ability accepts the fields with no extra code.
 *
 * With the feature off, the input schema gets no `extensions` property and the
 * input is ignored. An ability whose own input schema sets
 * `additionalProperties` to false rejects it instead.
 *
 * Each ability saves its own object in save(). The ID and the type of an object
 * come from the callbacks of its resource, so the resource must be registered
 * with ExtensibleAbilities::register_resource(). The default save() saves a
 * `WC_Data` object. An ability for another object, such as a `WP_Term` or a
 * `WP_Comment`, sets its new values on the object in memory in change(), so the
 * validators see them. Its own save() writes the whole object when the input
 * changed it or when has_staged_fields() says a field's `stage_callback` ran on
 * it, so what the callback set is saved in the same write as Core's values.
 *
 * The object that load() returns is the primary object. An ability that saves
 * more objects returns them from change(). These are the secondary objects. The field
 * writes of every object run first, then the validators of each object's own
 * resource, before the first save. The objects that get_objects_to_delete() lists get the
 * validators too.
 *
 * Only save() saves, inside a database transaction. A WP_Error or an exception
 * from save() rolls back every row it wrote, so an ability that saves secondary
 * objects leaves nothing behind when a later save fails. After the last save,
 * still inside the transaction, the `after_save_callback` of each field writes the
 * value Core does not save with the object, such as a row in a table of the
 * extension. Then the callbacks that ExtensibleAbilities::register_after_save()
 * adds write what the saved objects imply elsewhere, such as the price range a
 * variable parent derives from its variations. They also see the objects the
 * call deleted and the field values the call sent. A refusal in either step rolls
 * the call back too. Once the change is final, the callbacks that
 * ExtensibleAbilities::register_after_complete() adds run, before prepare_response().
 * They may send email and make HTTP requests. When a query hits a
 * deadlock, a lock wait timeout or a snapshot conflict with a parallel call, the call rolls
 * back and fails with a WP_Error instead of reporting the write. A rollback drops the
 * object caches of the objects the call saved or deleted. It does nothing when
 * WC_USE_TRANSACTIONS is false or on a table engine without transactions. The other
 * steps must not save, send email or make HTTP requests.
 *
 * The API is experimental while the `extensible_abilities` feature exists.
 *
 * @since 11.3.0
 */
abstract class ActionableAbility extends Ability {

	/**
	 * The objects that a field's `stage_callback` ran on in the current call.
	 *
	 * @var \SplObjectStorage<object, null>|null
	 */
	private ?\SplObjectStorage $staged = null;

	/**
	 * Resource that the ability changes, for example `product` or `order`. The fields of this resource are written.
	 *
	 * @since 11.3.0
	 *
	 * @return string
	 */
	abstract public function get_resource(): string;

	/**
	 * Load the object to change.
	 *
	 * @since 11.3.0
	 *
	 * @param array $input Ability input.
	 * @return object|\WP_Error
	 */
	abstract protected function load( array $input );

	/**
	 * Change the primary object in memory, and build the secondary objects that
	 * save() also writes. Return the secondary objects, each with its
	 * `extensions` input and, when it differs from get_resource(), the name of
	 * its resource. The field writes and the validators of that resource run on
	 * each one after the primary object, before save(). An optional fourth entry
	 * names the object in the input, such as `line_items[0]`, and starts each
	 * refusal of its fields and validators. An ability that saves
	 * only the primary object returns null. The resource must be registered,
	 * otherwise the call is refused with `woocommerce_ability_resource_unknown`
	 * and nothing is saved.
	 *
	 * @since 11.3.0
	 *
	 * @param object $subject Primary object to change.
	 * @param array  $input   Ability input.
	 * @return null|\WP_Error|array<int, array{0: object, 1: array, 2?: string, 3?: string}> A WP_Error rejects the change, and nothing is saved. The field writes and the validators of the primary object still run, so the client gets their refusals in the same error. An array lists the secondary objects.
	 */
	abstract protected function change( $subject, array $input );

	/**
	 * The ability output for the saved object. It must match the output schema
	 * of the ability.
	 *
	 * @since 11.3.0
	 *
	 * @param object $subject Saved object.
	 * @return mixed|\WP_Error A WP_Error fails the call, but the change stays saved.
	 */
	abstract protected function prepare_response( $subject );

	/**
	 * Save the changed object, and any secondary object. The default saves a
	 * `WC_Data` object with WC_Data::save(). An order's save() catches a failed
	 * write, so the default reads that error from
	 * WC_Abstract_Order::get_last_save_error(). When the save fails or leaves
	 * the object without an ID, it logs the error and returns a WP_Error with a
	 * fixed message, so the exception text stays out of the response. An ability
	 * for another kind of object, such as a `WP_Term`, overrides this method. It
	 * writes the whole object when the input changed it or has_staged_fields() is true.
	 *
	 * @since 11.3.0
	 *
	 * @param object $subject Changed object.
	 * @return null|\WP_Error Null when the object was saved, a WP_Error when it was not.
	 * @throws \BadMethodCallException When the object is not a `WC_Data` object and the ability does not override save().
	 */
	protected function save( $subject ) {
		if ( ! $subject instanceof \WC_Data ) {
			throw new \BadMethodCallException( esc_html( static::class . ' saves a ' . get_class( $subject ) . ', which is not a WC_Data object. Override save() to write it.' ) );
		}

		try {
			$subject->save();
			$error = $subject instanceof \WC_Abstract_Order ? $subject->get_last_save_error() : null;
		} catch ( \Exception $e ) {
			$error = $e;
		}

		if ( null !== $error ) {
			wc_get_logger()->error(
				sprintf( 'Ability "%s" failed to save: %s', $this->get_name(), $error->getMessage() ),
				array( 'source' => 'woocommerce-abilities' )
			);
			return self::save_failed();
		}

		return $subject->get_id() > 0 ? null : self::save_failed();
	}

	/**
	 * Whether a field's `stage_callback` ran on the object in the current call. An ability whose
	 * object is not `WC_Data` writes the whole object in save() when this is true, so what the
	 * callback set is saved. A change made anywhere else than in a `stage_callback` is not saved.
	 *
	 * @since 11.5.0
	 *
	 * @param object $subject An object of the call.
	 * @return bool
	 */
	protected function has_staged_fields( $subject ): bool {
		return null !== $this->staged && $this->staged->offsetExists( $subject );
	}

	/**
	 * Whether the ability writes the extension fields of its resource. An
	 * ability that does not, such as a delete, gets no `extensions` input.
	 *
	 * @since 11.4.0
	 *
	 * @return bool
	 */
	protected function writes_extension_fields(): bool {
		return true;
	}

	/**
	 * Prepare the subject right before change() runs, or refuse the call. Runs only with the extensible_abilities
	 * feature on. after_change() undoes what this did, before the save.
	 *
	 * @internal
	 * @since 11.5.0
	 *
	 * @param object $subject The object from load().
	 * @return \WP_Error|null The refusal, or null to go ahead.
	 */
	protected function before_change( $subject ): ?\WP_Error {
		return null;
	}

	/**
	 * Undo what before_change() did, once change() and the validators have run, before the save.
	 *
	 * @internal
	 * @since 11.5.0
	 *
	 * @param object $subject The object from load().
	 */
	protected function after_change( $subject ): void {}

	/**
	 * Prepare the subject right before save(), inside the transaction. Runs only with the extensible_abilities
	 * feature on, and only for a change that goes on to be saved.
	 *
	 * @internal
	 * @since 11.5.0
	 *
	 * @param object $subject The object from load().
	 */
	protected function before_save( $subject ): void {}

	/**
	 * Finish what before_save() started, once the save is over: run what the ability held until the change is
	 * final, or drop it when the write was rolled back. Without transactions nothing rolls back, so a write that a
	 * callback refused afterwards is kept. Runs only with the extensible_abilities feature on.
	 *
	 * @internal
	 * @since 11.5.0
	 *
	 * @param object $subject The object from load().
	 * @param bool   $kept    Whether the write was kept, so it was not rolled back.
	 */
	protected function finish_change( $subject, bool $kept ): void {}

	/**
	 * Finish the change in memory once the field writes are applied, before the validators. An order checks
	 * and totals its lines here, so the totals include a line or a price that a `stage_callback` added. It
	 * does not run after change() refused. get_objects_to_delete() is read after it.
	 *
	 * @internal
	 * @since 11.5.0
	 *
	 * @param object $subject The object from load(), with the field writes applied.
	 * @return \WP_Error|array<int, array{0: object, 1: string, 2?: string}> A WP_Error rejects the change, and
	 *         nothing is saved. An array lists the objects that the field writes added, such as the lines of a
	 *         bundle, each with its resource and its name in refusals. They get the validators and the save
	 *         callbacks of their resource, as the objects from change() do.
	 */
	protected function after_field_writes( $subject ) {
		return array();
	}

	/**
	 * The objects that save() deleted for good, for the save callbacks. An ability that
	 * deletes objects collects them in save() and returns them here. An object
	 * belongs to the resource of the ability, which gives its ID, unless it is
	 * listed as a pair of the object and the name of its resource. The save
	 * callbacks of a resource get only its own deleted objects.
	 *
	 * @since 11.4.0
	 *
	 * @return array<int, object|array{0: object, 1: string}>
	 */
	protected function get_deleted_objects(): array {
		return array();
	}

	/**
	 * The objects that save() moved to the trash, for the save callbacks. A trashed
	 * object can be restored, so a callback keeps what a restore needs. An object
	 * of another resource is listed as get_deleted_objects() describes.
	 *
	 * @since 11.4.0
	 *
	 * @return array<int, object|array{0: object, 1: string}>
	 */
	protected function get_trashed_objects(): array {
		return array();
	}

	/**
	 * The objects that save() will delete or trash, for the validators. Each one
	 * goes through the validators of the resource before the first save, with
	 * `deleting` in the context, also when no other object of the call has it.
	 * Its value is read after after_field_writes(). An object of another resource is listed
	 * as get_deleted_objects() describes, and gets the validators of that resource. A third
	 * entry names the object in refusals, such as `remove_items[0]`.
	 *
	 * @since 11.4.0
	 *
	 * @return array<int, object|array{0: object, 1: string, 2?: string}>
	 */
	protected function get_objects_to_delete(): array {
		return array();
	}

	/**
	 * Run the change. This is the execute callback of the ability.
	 *
	 * @internal
	 *
	 * @param mixed $input Ability input.
	 * @return mixed|\WP_Error The output of prepare_response(), or the WP_Error of the step that refused the change.
	 * @throws \Throwable When save() throws, after the rollback.
	 */
	public function execute_change( $input = null ) {
		if ( ! ExtensibleAbilities::is_resource_registered( $this->get_resource() ) ) {
			return $this->unknown_resource_error( $this->get_resource(), 'get_resource' );
		}

		$input = is_array( $input ) ? $input : array();
		ExtensibleAbilities::forget_primed();
		$subject = $this->load( $input );
		if ( is_wp_error( $subject ) ) {
			return $subject;
		}
		$this->staged = new \SplObjectStorage();

		$enabled = ExtensibleAbilities::is_enabled();
		$writes  = $enabled && $this->writes_extension_fields();
		$updates = $writes ? $this->prepare_fields( $input['extensions'] ?? array(), $this->get_resource() ) : array();
		if ( is_wp_error( $updates ) ) {
			return $updates;
		}

		if ( $enabled ) {
			$before = $this->before_change( $subject );
			if ( null !== $before ) {
				return $before;
			}
		}

		$refused = new \WP_Error();
		try {
			$changed = $this->change( $subject, $input );
		} catch ( \WC_Data_Exception $e ) {
			$changed = new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		} catch ( \Throwable $e ) {
			$this->log_failure( 'change', $e );
			if ( $enabled ) {
				$this->after_change( $subject );
			}
			return self::save_failed();
		}
		$core_refused = is_wp_error( $changed );
		if ( $core_refused ) {
			$refused->merge_from( $changed );
			$changed = null;
		}

		$objects = array( array( $subject, $updates, $this->get_resource(), '' ) );
		foreach ( (array) $changed as $secondary ) {
			$resource_name = $secondary[2] ?? $this->get_resource();
			if ( ! ExtensibleAbilities::is_resource_registered( $resource_name ) ) {
				if ( $enabled ) {
					$this->after_change( $subject );
				}
				return $this->unknown_resource_error( $resource_name, 'change' );
			}
			$fields = $writes ? $this->prepare_fields( $secondary[1], $resource_name ) : array();
			if ( is_wp_error( $fields ) ) {
				if ( $enabled ) {
					$this->after_change( $subject );
				}
				return $fields;
			}
			$objects[] = array( $secondary[0], $fields, $resource_name, $secondary[3] ?? '' );
		}

		foreach ( $objects as $index => list( $object, $fields, , $label ) ) {
			$objects[ $index ][1] = self::validate_fields( $object, $fields, $refused, $label );
		}
		$sent = array();
		foreach ( $objects as list( $object, $fields, , $label ) ) {
			$this->apply_fields( $object, $fields, $sent, $refused, $label );
		}

		$added = array();
		if ( ! $core_refused ) {
			try {
				$added = $this->after_field_writes( $subject );
			} catch ( \WC_Data_Exception $e ) {
				$added = new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
			} catch ( \Throwable $e ) {
				$this->log_failure( 'change', $e );
				if ( $enabled ) {
					$this->after_change( $subject );
				}
				return self::save_failed();
			}
			if ( is_wp_error( $added ) ) {
				$refused->merge_from( $added );
				$core_refused = true;
			}
		}
		foreach ( $core_refused ? array() : $added as $entry ) {
			if ( ! ExtensibleAbilities::is_resource_registered( $entry[1] ) ) {
				if ( $enabled ) {
					$this->after_change( $subject );
				}
				return $this->unknown_resource_error( $entry[1], 'after_field_writes' );
			}
			$objects[] = array( $entry[0], array(), $entry[1], $entry[2] ?? '' );
		}

		$deleting         = $core_refused ? array() : $this->with_resources( $this->get_objects_to_delete() );
		$deleting_objects = array_column( $deleting, 0 );
		$staged           = array_column( $objects, 0 );
		$saving           = array_values( array_filter( $staged, static fn( $item ) => ! in_array( $item, $deleting_objects, true ) ) );
		$to_check         = $objects;
		foreach ( $deleting as list( $object, $resource_name, $label ) ) {
			if ( ! ExtensibleAbilities::is_resource_registered( $resource_name ) ) {
				if ( $enabled ) {
					$this->after_change( $subject );
				}
				return $this->unknown_resource_error( $resource_name, 'get_objects_to_delete' );
			}
			if ( ! in_array( $object, $staged, true ) ) {
				$to_check[] = array( $object, array(), $resource_name, $label );
			}
		}
		foreach ( $enabled ? $to_check : array() as list( $object, , $resource_name, $label ) ) {
			$this->validate( $object, $resource_name, $subject, $saving, $deleting_objects, $sent, $refused, $label );
		}
		if ( $enabled ) {
			$this->after_change( $subject );
		}
		if ( $core_refused || $refused->has_errors() ) {
			return self::join_refusals( $refused );
		}

		$id_before = ExtensibleAbilities::get_object_id( $subject, $this->get_resource() );
		try {
			$saved = DatabaseTransaction::run(
				function () use ( $subject, $objects, $sent, $enabled ) {
					if ( $enabled ) {
						$this->before_save( $subject );
					}
					$saved = $this->save( $subject );
					if ( is_wp_error( $saved ) || ! $enabled ) {
						return $saved;
					}
					return $this->write_fields_after_save( $objects, $this->get_saved_keys( $objects ) ) ?? $this->after_save( $objects, $sent );
				}
			);
		} catch ( \Throwable $e ) {
			$this->clean_rolled_back_objects( $objects );
			if ( $enabled ) {
				$this->finish_change_after_save( $subject, ! DatabaseTransaction::is_enabled() );
			}
			throw $e;
		}
		if ( is_wp_error( $saved ) ) {
			$this->clean_rolled_back_objects( $objects );
			if ( $enabled ) {
				$this->finish_change_after_save( $subject, ! DatabaseTransaction::is_enabled() );
			}
			return $saved;
		}
		$id = max( ExtensibleAbilities::get_object_id( $subject, $this->get_resource() ), $id_before );
		if ( $enabled ) {
			$failed             = array_filter( array( $this->finish_change_after_save( $subject, true ) ) );
			list( $own, $call ) = $this->get_save_context( $objects );
			$failed             = array_merge( $failed, self::after_complete( $own, $call, $sent ) );
			if ( ! empty( $failed ) ) {
				return ExtensibleAbilities::saved_write_error(
					new \WP_Error( 'woocommerce_after_complete_failed', implode( ' ', $failed ) ),
					$this->get_resource(),
					$id
				);
			}
		}

		try {
			$response = $this->prepare_response( $subject );
		} catch ( \Throwable $e ) {
			$this->log_failure( 'response', $e );
			$response = new \WP_Error(
				'woocommerce_ability_response_failed',
				__( 'The response could not be built.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}
		if ( is_wp_error( $response ) ) {
			return ExtensibleAbilities::saved_write_error( $response, $this->get_resource(), $id );
		}

		return $response;
	}

	/**
	 * Refuse a call whose primary or secondary object has a resource that is not registered,
	 * before anything is saved. Core reads the ID of each object from its resource, also with the feature off.
	 *
	 * @param string $resource_name Resource that is not registered.
	 * @param string $method        Method of the ability that names the resource.
	 * @return \WP_Error
	 */
	private function unknown_resource_error( string $resource_name, string $method ): \WP_Error {
		wc_doing_it_wrong(
			get_class( $this ) . '::' . $method,
			sprintf(
				'The "%s" resource is not registered, so the call is refused. Call ExtensibleAbilities::register_resource() first.',
				$resource_name
			),
			'11.4.0'
		);
		return new \WP_Error(
			'woocommerce_ability_resource_unknown',
			sprintf(
				/* translators: 1: resource name, 2: ability name. */
				__( 'The "%1$s" resource is not registered, so the "%2$s" ability cannot save the change.', 'woocommerce' ),
				$resource_name,
				$this->get_name()
			),
			array(
				'status'   => 500,
				'resource' => $resource_name,
				'ability'  => $this->get_name(),
			)
		);
	}

	/**
	 * The keys of the entries of the call whose object is saved after save(). A
	 * deleted or trashed object is left out, even when it was the primary object.
	 * The check is by resource, so an object listed under two resources can be
	 * saved under one and deleted under the other.
	 *
	 * @param array<int, array{0: object, 1: array, 2: string, 3: string}> $objects The primary object and the secondary objects, with their resources.
	 * @return int[]
	 */
	private function get_saved_keys( array $objects ): array {
		$gone  = array_map( static fn( $entry ) => $entry[1] . ':' . get_class( $entry[0] ) . ':' . ExtensibleAbilities::get_object_id( $entry[0], $entry[1] ), $this->get_gone_objects() );
		$saved = array();
		foreach ( $objects as $key => list( $object, , $resource_name ) ) {
			$id = ExtensibleAbilities::get_object_id( $object, $resource_name );
			if ( $id > 0 && ! in_array( $resource_name . ':' . get_class( $object ) . ':' . $id, $gone, true ) ) {
				$saved[] = $key;
			}
		}
		return $saved;
	}

	/**
	 * Run the `after_save_callback` of each sent field on its saved object, after
	 * the last save and before the callbacks that ExtensibleAbilities::register_after_save()
	 * adds. The first error stops the writes.
	 *
	 * @param array<int, array{0: object, 1: array, 2: string, 3: string}> $objects The primary object and the secondary objects, with their checked fields.
	 * @param int[]                                                        $saved   The keys of the saved entries, from get_saved_keys().
	 * @return \WP_Error|null A WP_Error when a write failed, and then the call rolls back.
	 */
	private function write_fields_after_save( array $objects, array $saved ): ?\WP_Error {
		foreach ( $objects as $key => list( $object, $fields ) ) {
			if ( ! in_array( $key, $saved, true ) ) {
				continue;
			}
			foreach ( $fields as $param => list( $args, $value ) ) {
				if ( isset( $args['after_save_callback'] ) ) {
					$failed = self::run_callback( $args['after_save_callback'], array( $object, $value ), array( 'field' => $param ) );
					if ( null !== $failed ) {
						return $failed;
					}
				}
			}
		}
		return null;
	}

	/**
	 * Run the after-save callbacks of each resource that the call saved or
	 * deleted, once, after the field writes and before the commit.
	 *
	 * @param array<int, array{0: object, 1: array, 2: string, 3: string}>   $objects The primary object and the secondary objects, with their resources.
	 * @param array<string, \SplObjectStorage<object, array<string, mixed>>> $sent    The sent field values of each namespace, from apply_fields().
	 * @return \WP_Error|null A WP_Error when a callback refused, and then the call rolls back.
	 */
	private function after_save( array $objects, array $sent ): ?\WP_Error {
		list( $own, $call ) = $this->get_save_context( $objects );
		foreach ( $own as $resource_name => $resource_saved ) {
			foreach ( ExtensibleAbilities::get_after_save( $resource_name ) as $args ) {
				$context  = new AfterSaveContext( $call['ability'], $call['primary'], $resource_saved, $call['deleted'][ $resource_name ] ?? array(), $call['trashed'][ $resource_name ] ?? array(), self::get_sent_fields( $sent, $args['namespace'] ) );
				$rejected = self::run_callback( $args['callback'], array( $context ), array( 'namespace' => $args['namespace'] ) );
				if ( null !== $rejected ) {
					return $rejected;
				}
			}
		}
		return null;
	}

	/**
	 * Run the after-complete callbacks of each resource that the call saved or
	 * deleted, once the change is final. A callback that throws is logged and does
	 * not stop the others, because the change is already saved and the callbacks of
	 * other extensions still need to run.
	 *
	 * @param array<string, object[]>                                        $own     The saved objects of each resource, from get_save_context().
	 * @param array<string, mixed>                                           $call    The rest of the context, from get_save_context().
	 * @param array<string, \SplObjectStorage<object, array<string, mixed>>> $sent    The sent field values of each namespace, from apply_fields().
	 * @return string[] A message for each callback that threw.
	 */
	private static function after_complete( array $own, array $call, array $sent ): array {
		$failed = array();
		foreach ( $own as $resource_name => $resource_saved ) {
			foreach ( ExtensibleAbilities::get_after_complete( $resource_name ) as $args ) {
				try {
					call_user_func( $args['callback'], new AfterCompleteContext( $call['ability'], $call['primary'], $resource_saved, $call['deleted'][ $resource_name ] ?? array(), $call['trashed'][ $resource_name ] ?? array(), self::get_sent_fields( $sent, $args['namespace'] ) ) );
				} catch ( \Throwable $e ) {
					ExtensibleAbilities::log_error( sprintf( 'After-complete callback of "%s" for "%s" failed: %s', $args['namespace'], $resource_name, $e->getMessage() ) );
					$failed[] = sprintf(
						/* translators: 1: Extension namespace, such as subscriptions. 2: Resource, such as product. */
						__( 'The after-complete callback of "%1$s" for "%2$s" failed.', 'woocommerce' ),
						$args['namespace'],
						$resource_name
					);
				}
			}
		}
		return $failed;
	}

	/**
	 * The saved objects of each resource that the call saved or deleted, and
	 * the name of the ability, the primary object and the deleted and trashed
	 * objects of each resource for the save contexts. A deleted or trashed object
	 * is not in the saved list, even when it was the primary object.
	 *
	 * @param array<int, array{0: object, 1: array, 2: string, 3: string}> $objects The primary object and the secondary objects, with their resources.
	 * @return array{0: array<string, object[]>, 1: array<string, mixed>}
	 */
	private function get_save_context( array $objects ): array {
		$saved = $this->get_saved_keys( $objects );
		$own   = array();
		foreach ( $objects as $key => list( $object, , $resource_name ) ) {
			$own[ $resource_name ] ??= array();
			if ( in_array( $key, $saved, true ) ) {
				$own[ $resource_name ][] = $object;
			}
		}
		foreach ( $this->get_gone_objects() as list( , $resource_name ) ) {
			$own[ $resource_name ] ??= array();
		}
		$call = array(
			'ability' => $this->get_name(),
			'primary' => $objects[0][0],
			'deleted' => array(),
			'trashed' => array(),
		);
		foreach ( array(
			'deleted' => $this->get_deleted_objects(),
			'trashed' => $this->get_trashed_objects(),
		) as $kind => $listed ) {
			foreach ( $this->with_resources( $listed ) as list( $object, $resource_name ) ) {
				$call[ $kind ][ $resource_name ][] = $object;
			}
		}
		return array( $own, $call );
	}

	/**
	 * The objects that save() deleted or trashed, each with its resource.
	 *
	 * @return array<int, array{0: object, 1: string}>
	 */
	private function get_gone_objects(): array {
		return $this->with_resources( array_merge( $this->get_deleted_objects(), $this->get_trashed_objects() ) );
	}

	/**
	 * Pair each object of a list from get_deleted_objects(), get_trashed_objects() or get_objects_to_delete()
	 * with its resource and its name in refusals. An object listed alone belongs to the resource of the ability.
	 *
	 * @param array<int, object|array{0: object, 1: string, 2?: string}> $listed The list.
	 * @return array<int, array{0: object, 1: string, 2: string}>
	 */
	private function with_resources( array $listed ): array {
		return array_values( array_map( fn( $entry ) => is_array( $entry ) ? array( $entry[0], $entry[1], $entry[2] ?? '' ) : array( $entry, $this->get_resource(), '' ), $listed ) );
	}

	/**
	 * Drop the object caches of the objects a rolled back save() touched, the deleted and trashed ones
	 * included. The saves filled the caches with rows the rollback removed, so a read in the
	 * same request would still see them. A failed cleanup is logged, so the
	 * other objects are still cleaned and the caller gets the error of the call.
	 *
	 * @param array<int, array{0: object, 1: array, 2: string, 3: string}> $objects The primary object and the secondary objects.
	 */
	private function clean_rolled_back_objects( array $objects ): void {
		foreach ( array_merge( $objects, array_map( static fn( $entry ) => array( $entry[0], array(), $entry[1] ), $this->get_gone_objects() ) ) as list( $object, , $resource_name ) ) {
			try {
				$id = ExtensibleAbilities::get_object_id( $object, $resource_name );
				if ( $id > 0 ) {
					ExtensibleAbilities::clean_object_cache( $object, $id, $resource_name );
				}
			} catch ( \Throwable $e ) {
				try {
					wc_get_logger()->error(
						sprintf( 'The cache cleanup of the "%s" resource failed after a rollback: %s', $resource_name, $e->getMessage() ),
						array( 'source' => 'extensible-abilities' )
					);
				} catch ( \Throwable $logging_error ) {
					unset( $logging_error );
				}
			}
		}
	}

	/**
	 * Check the input schema. When it refuses the input, name every bad extension
	 * field in one message, because an MCP client gets only the first message of an
	 * error. A failure with no bad extension field keeps the error of the schema.
	 *
	 * @since 11.4.0
	 *
	 * @param mixed $input Ability input.
	 * @return true|\WP_Error
	 */
	public function validate_input( $input = null ) {
		$result = parent::validate_input( $input );
		if ( ! is_wp_error( $result ) || ! is_array( $input ) ) {
			return $result;
		}
		$refusals = $this->get_field_refusals( $input );
		if ( empty( $refusals ) ) {
			return $result;
		}
		return new \WP_Error( 'woocommerce_ability_invalid_fields', implode( ' ', $refusals ), array( 'status' => 400 ) );
	}

	/**
	 * Say what is wrong with each bad extension field of the input. An ability
	 * whose input has more `extensions`, such as one per item, adds those here.
	 *
	 * @since 11.4.0
	 *
	 * @param array $input Ability input that the schema refused.
	 * @return string[]
	 */
	protected function get_field_refusals( array $input ): array {
		if ( ! isset( $this->get_input_schema()['properties']['extensions'] ) ) {
			return array();
		}
		return self::describe_bad_fields( $input['extensions'] ?? null, $this->get_resource() );
	}

	/**
	 * Say what is wrong with each unknown namespace, unknown field, read-only field
	 * and bad value. A value of the wrong shape is left to the input schema.
	 *
	 * @since 11.4.0
	 *
	 * @param mixed         $values        Values keyed by namespace, then field.
	 * @param string        $resource_name Resource of the object that gets the values.
	 * @param callable|null $field_filter  Optional. Gets the arguments of a field and returns whether the object can take it. A field it refuses counts as unknown.
	 * @return string[]
	 */
	protected static function describe_bad_fields( $values, string $resource_name, ?callable $field_filter = null ): array {
		$registered = ExtensibleAbilities::get_fields( $resource_name );
		$refusals   = array();
		foreach ( is_array( $values ) ? $values : array() as $namespace => $fields ) {
			if ( ! isset( $registered[ $namespace ] ) ) {
				/* translators: %s: Extension namespace. */
				$refusals[] = sprintf( __( 'No extension registered the namespace "%s" for this ability. Remove it from the input, or use a namespace from the input schema.', 'woocommerce' ), $namespace );
				continue;
			}
			$candidates = null === $field_filter ? $registered[ $namespace ] : array_filter( $registered[ $namespace ], $field_filter );
			foreach ( is_array( $fields ) ? $fields : array() as $field => $value ) {
				$args = $candidates[ $field ] ?? null;
				if ( null === $args ) {
					$refusals[] = self::describe_unknown_field( $candidates, (string) $namespace, (string) $field );
				} elseif ( ! isset( $args['input_schema'] ) ) {
					/* translators: 1: Extension namespace. 2: Field name. */
					$refusals[] = sprintf( __( 'The extension field "%1$s.%2$s" is read-only. Remove it from the input.', 'woocommerce' ), $namespace, $field );
				} else {
					$param = 'extensions.' . $namespace . '.' . $field;
					$valid = rest_validate_value_from_schema( $value, $args['input_schema'], $param );
					if ( is_wp_error( $valid ) ) {
						$message    = 'rest_additional_properties_forbidden' === $valid->get_error_code() ? $param . ': ' . $valid->get_error_message() : $valid->get_error_message();
						$refusals[] = ( isset( $args['input_schema']['anyOf'] ) ? self::describe_any_of_refusal( $value, $args['input_schema']['anyOf'], $param ) : null ) ?? $message;
					}
				}
			}
		}
		return $refusals;
	}

	/**
	 * Name the types an `anyOf` field takes when the value matches none of them, because the
	 * WordPress message then names no type. Other refusals keep the WordPress message.
	 *
	 * @param mixed                            $value    Value from the input.
	 * @param array<int, array<string, mixed>> $branches The `anyOf` branches.
	 * @param string                           $param    Path of the field in the input.
	 * @return string|null The refusal, or null to keep the WordPress message.
	 */
	private static function describe_any_of_refusal( $value, array $branches, string $param ): ?string {
		$types = array_column( $branches, 'type' );
		if ( count( array_filter( $types, 'is_string' ) ) !== count( $branches ) || '' !== rest_get_best_type_for_value( $value, $types ) ) {
			return null;
		}
		/* translators: 1: Path of the field in the input. 2: Comma-separated list of JSON types. */
		return sprintf( __( '%1$s is not of type %2$s.', 'woocommerce' ), $param, implode( ',', array_unique( $types ) ) );
	}

	/**
	 * Say that a namespace has no such field, and list the fields that the agent can write.
	 *
	 * @param array<string, array> $fields              Fields of the namespace that the object can take.
	 * @param string               $extension_namespace Extension namespace from the input.
	 * @param string               $field               Field name from the input.
	 * @return string
	 */
	private static function describe_unknown_field( array $fields, string $extension_namespace, string $field ): string {
		$writable = array_keys( array_filter( $fields, static fn( array $args ): bool => isset( $args['input_schema'] ) ) );
		if ( empty( $writable ) ) {
			/* translators: 1: Extension namespace. 2: Field name. */
			return sprintf( __( 'The extension namespace "%1$s" has no field "%2$s", and it has no fields you can write. Remove "%1$s.%2$s" from the input.', 'woocommerce' ), $extension_namespace, $field );
		}
		/* translators: 1: Extension namespace. 2: Field name. 3: Comma-separated list of field names. */
		return sprintf( __( 'The extension namespace "%1$s" has no field "%2$s". The fields you can write in this namespace are: %3$s. Use one of them, or remove "%1$s.%2$s" from the input.', 'woocommerce' ), $extension_namespace, $field, implode( ', ', $writable ) );
	}

	/**
	 * Use the change as the execute callback, and add the `extensions` input
	 * when the feature is on.
	 *
	 * @param array $args Ability arguments.
	 * @return array
	 */
	protected function prepare_properties( array $args ): array {
		$args['execute_callback'] = array( $this, 'execute_change' );
		if ( is_array( $args['input_schema'] ?? null ) && ExtensibleAbilities::is_enabled() && $this->writes_extension_fields() ) {
			$args['input_schema'] = $this->add_extensions_input_schema( $args['input_schema'] );
		}
		return parent::prepare_properties( $args );
	}

	/**
	 * Check `extensions.<namespace>.<field>` input values against the input
	 * schema of each field, and cast them. No callback runs here. A null value
	 * passes only where the input schema declares null.
	 *
	 * @param array  $values        Values keyed by namespace, then field.
	 * @param string $resource_name Resource of the object that gets the values.
	 * @return array|\WP_Error A list of field arguments and value pairs, or a WP_Error when a value is rejected.
	 */
	private function prepare_fields( array $values, string $resource_name ) {
		$registered = ExtensibleAbilities::get_fields( $resource_name );
		$updates    = array();
		foreach ( $values as $namespace => $fields ) {
			foreach ( (array) $fields as $field => $value ) {
				$args = $registered[ $namespace ][ $field ] ?? array();
				if ( ! isset( $args['input_schema'] ) ) {
					return new \WP_Error(
						'woocommerce_ability_field_not_writable',
						/* translators: 1: Extension namespace. 2: Field name. */
						sprintf( __( 'The extension field "%1$s.%2$s" cannot be written.', 'woocommerce' ), $namespace, $field ),
						array( 'status' => 400 )
					);
				}
				$param = 'extensions.' . $namespace . '.' . $field;
				$valid = rest_validate_value_from_schema( $value, $args['input_schema'], $param );
				if ( is_wp_error( $valid ) ) {
					return self::with_data( $valid, array( 'field' => $param ) );
				}
				$value = rest_sanitize_value_from_schema( $value, $args['input_schema'], $param );
				if ( is_wp_error( $value ) ) {
					return self::with_data( $value, array( 'field' => $param ) );
				}
				$updates[ $param ] = array( $args, $value );
			}
		}
		return $updates;
	}

	/**
	 * Check each value with the `validate_callback` of its field, also after one
	 * refuses its value. Each refusal goes into the given errors, as add_refusal()
	 * describes.
	 *
	 * @param object    $subject Object to change.
	 * @param array     $updates Pairs of field arguments and value from prepare_fields().
	 * @param \WP_Error $refused Collects the refusals, including a field that does not apply to the object.
	 * @param string    $label   Name of the object in the input, or an empty string.
	 * @return array The pairs that were not refused.
	 */
	private static function validate_fields( $subject, array $updates, \WP_Error $refused, string $label ): array {
		foreach ( $updates as $param => list( $args, $value ) ) {
			if ( ! ExtensibleAbilities::field_applies_to( $args, $subject ) ) {
				$rejected = new \WP_Error(
					'woocommerce_ability_field_object_type',
					sprintf(
						/* translators: 1: extension field, 2: object type, 3: sentence that lists the object types the field applies to. */
						__( 'The %1$s field does not apply to the %2$s type. %3$s', 'woocommerce' ),
						$param,
						ExtensibleAbilities::get_object_type( $subject, $args['resource'] ),
						ExtensibleAbilities::describe_object_types( $args )
					),
					array( 'status' => 400 )
				);
			} else {
				$rejected = isset( $args['validate_callback'] ) ? self::run_callback( $args['validate_callback'], array( $subject, $value ), array( 'field' => $param ) ) : null;
			}
			if ( null !== $rejected ) {
				self::add_refusal( $rejected, explode( '.', $param, 3 )[1], $refused, $label );
				unset( $updates[ $param ] );
			}
		}
		return $updates;
	}

	/**
	 * Write the checked values to the object in memory with the `stage_callback`
	 * of each field that has one, also after one refuses its value. Each
	 * refusal goes into the given errors, as add_refusal() describes. Each
	 * value that was not refused goes into the sent values of its namespace.
	 *
	 * @param object                                                         $subject Object to change.
	 * @param array                                                          $updates Pairs of field arguments and value from validate_fields().
	 * @param array<string, \SplObjectStorage<object, array<string, mixed>>> $sent    Collects the sent values, as get_sent_fields() describes.
	 * @param \WP_Error                                                      $refused Collects the refusals.
	 * @param string                                                         $label   Name of the object in the input, or an empty string.
	 */
	private function apply_fields( $subject, array $updates, array &$sent, \WP_Error $refused, string $label ): void {
		foreach ( $updates as $param => list( $args, $value ) ) {
			$rejected                    = isset( $args['stage_callback'] ) ? self::run_callback( $args['stage_callback'], array( $subject, $value ), array( 'field' => $param ) ) : null;
			list( , $namespace, $field ) = explode( '.', $param, 3 );
			if ( null !== $rejected ) {
				self::add_refusal( $rejected, $namespace, $refused, $label );
			} else {
				$fields             = self::get_sent_fields( $sent, $namespace );
				$fields[ $subject ] = $fields[ $subject ] + array( $field => $value );
				if ( isset( $args['stage_callback'] ) && null !== $this->staged ) {
					$this->staged->offsetSet( $subject, null );
				}
			}
		}
	}

	/**
	 * The sent fields of one namespace: a map from each object of the call
	 * to the `field => value` pairs that the call sent for it in that namespace.
	 * It gives an empty array for any other object. PHP 7.4 has no WeakMap, so
	 * the map is an SplObjectStorage.
	 *
	 * @param array<string, \SplObjectStorage<object, array<string, mixed>>> $sent      The maps of the call, keyed by namespace. A missing one is added.
	 * @param string                                                         $extension Namespace of the field or callback.
	 * @return \SplObjectStorage<object, array<string, mixed>>
	 */
	private static function get_sent_fields( array &$sent, string $extension ): \SplObjectStorage {
		$sent[ $extension ] ??= new class() extends \SplObjectStorage {
			/**
			 * The sent fields of an object, or an empty array.
			 *
			 * @param object $subject Object.
			 * @return array
			 */
			#[\ReturnTypeWillChange]
			public function offsetGet( $subject ) {
				return parent::offsetExists( $subject ) ? parent::offsetGet( $subject ) : array();
			}
		};
		return $sent[ $extension ];
	}

	/**
	 * Run every validator of a resource on the changed object, also after a
	 * field or another validator refuses.
	 *
	 * @param object                                                         $subject           Changed object.
	 * @param string                                                         $resource_name     Resource of the object.
	 * @param object                                                         $primary           Primary object of the call.
	 * @param object[]                                                       $objects           Objects the call saves.
	 * @param object[]                                                       $objects_to_delete Objects the call deletes or trashes.
	 * @param array<string, \SplObjectStorage<object, array<string, mixed>>> $sent              The sent field values of each namespace, from apply_fields().
	 * @param \WP_Error                                                      $refused           Collects the refusals.
	 * @param string                                                         $label             Name of the object in the input, or an empty string.
	 */
	private function validate( $subject, string $resource_name, $primary, array $objects, array $objects_to_delete, array $sent, \WP_Error $refused, string $label ): void {
		foreach ( ExtensibleAbilities::get_validators( $resource_name ) as $args ) {
			$context  = new ValidationContext( $subject, $primary, $objects, $objects_to_delete, self::get_sent_fields( $sent, $args['namespace'] ) );
			$rejected = self::run_callback( $args['callback'], array( $context ), array( 'namespace' => $args['namespace'] ) );
			if ( null !== $rejected ) {
				self::add_refusal( $rejected, $args['namespace'], $refused, $label );
			}
		}
	}

	/**
	 * Add the codes of a rejection to the errors of the call. Each code becomes
	 * `<namespace>:<code>`, so refusals with the same code keep their own data.
	 * When the code is already taken in the same namespace, it gets a numeric
	 * suffix, as `<namespace>:<code>:2`. The errors keep the run order, so the
	 * first rejection gives the response its code and status, and
	 * join_refusals() puts every message into the first one. A message about an
	 * object that the input names, such as a line, starts with that name.
	 *
	 * @param \WP_Error $rejected  Rejection from run_callback().
	 * @param string    $extension Extension that owns the callback.
	 * @param \WP_Error $refused   Collects the refusals.
	 * @param string    $label     Name of the object in the input, or an empty string.
	 */
	private static function add_refusal( \WP_Error $rejected, string $extension, \WP_Error $refused, string $label = '' ): void {
		foreach ( $rejected->get_error_codes() as $code ) {
			$key = $extension . ':' . $code;
			$n   = 1;
			while ( in_array( $key, $refused->get_error_codes(), true ) ) {
				$key = $extension . ':' . $code . ':' . ( ++$n );
			}
			foreach ( $rejected->get_error_messages( $code ) as $message ) {
				$refused->add( $key, '' === $label ? $message : $label . ': ' . $message );
			}
			$refused->add_data( array_merge( $rejected->get_error_data( $code ), array( 'namespace' => $extension ) ), $key );
		}
	}

	/**
	 * Put every refusal message into the first message, once each, because an
	 * MCP client shows only the first message of an error. The other codes and
	 * messages stay as they are for the clients that read all of them.
	 *
	 * @param \WP_Error $refused Refusals in run order.
	 * @return \WP_Error
	 */
	private static function join_refusals( \WP_Error $refused ): \WP_Error {
		$messages = $refused->get_error_messages();
		if ( count( $messages ) > 1 ) {
			$refused->errors[ $refused->get_error_code() ][0] = implode( ' ', array_unique( $messages ) );
		}

		return $refused;
	}

	/**
	 * Run an extension callback. A WP_Error that it returns, or an exception
	 * that it throws, becomes an error with the given data. An exception is
	 * logged and becomes a 500 with a fixed message, so its text never reaches
	 * the client.
	 *
	 * @param callable             $callback Field callback, validator or after-save callback.
	 * @param array                $args     Callback arguments.
	 * @param array<string, mixed> $data     Data that names the field or the namespace.
	 * @return \WP_Error|null
	 */
	private static function run_callback( callable $callback, array $args, array $data ): ?\WP_Error {
		try {
			$result = call_user_func_array( $callback, $args );
		} catch ( \WC_Data_Exception $e ) {
			$result = new \WP_Error( $e->getErrorCode(), $e->getMessage(), $e->getErrorData() );
		} catch ( \Throwable $e ) {
			wc_get_logger()->error(
				sprintf( 'Extension callback "%s" failed: %s', implode( '', $data ), $e->getMessage() ),
				array( 'source' => 'extensible-abilities' )
			);
			$result = new \WP_Error(
				'woocommerce_ability_extension_failed',
				__( 'An extension failed while checking this change.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}
		return is_wp_error( $result ) ? self::with_data( $result, $data ) : null;
	}

	/**
	 * Add the `extensions` property one time, at the top level of the input
	 * schema. Each `oneOf`, `anyOf` and `allOf` branch only accepts the key, so
	 * a branch with `additionalProperties` set to false does not reject it, and
	 * the schema does not grow with the number of branches.
	 *
	 * @param array<string, mixed> $schema Input schema.
	 * @return array<string, mixed>
	 */
	private function add_extensions_input_schema( array $schema ): array {
		$schema['properties']['extensions'] = ExtensibleAbilities::get_input_schema( $this->get_resource() );
		foreach ( array( 'oneOf', 'anyOf', 'allOf' ) as $keyword ) {
			foreach ( array_keys( $schema[ $keyword ] ?? array() ) as $index ) {
				$schema[ $keyword ][ $index ]['properties']['extensions'] = array(
					'type'        => 'object',
					'description' => __( 'The fields are listed in the top-level extensions property.', 'woocommerce' ),
				);
			}
		}
		return $schema;
	}

	/**
	 * Run finish_change() once the save is over. The write is already committed or rolled back, so a throw is
	 * logged and reported, and does not replace the result of the save.
	 *
	 * @param object $subject The object from load().
	 * @param bool   $kept    Whether the write was kept.
	 * @return string|null A message when finish_change() threw.
	 */
	private function finish_change_after_save( $subject, bool $kept ): ?string {
		try {
			$this->finish_change( $subject, $kept );
			return null;
		} catch ( \Throwable $e ) {
			$this->log_failure( 'finish', $e );
			return __( 'The work that follows the save failed.', 'woocommerce' );
		}
	}

	/**
	 * Log an exception that a step of the ability threw. The client gets a fixed error instead of the
	 * exception message, so a logger that throws is ignored.
	 *
	 * @param string     $step      Step that threw, such as change.
	 * @param \Throwable $exception Exception that the step threw.
	 */
	private function log_failure( string $step, \Throwable $exception ): void {
		try {
			wc_get_logger()->error(
				sprintf( 'Ability "%s" failed during %s: %s', $this->get_name(), $step, $exception->getMessage() ),
				array( 'source' => 'woocommerce-abilities' )
			);
		} catch ( \Throwable $logging_error ) {
			unset( $logging_error );
		}
	}

	/**
	 * The error for a save that failed.
	 *
	 * @since 11.5.0
	 *
	 * @return \WP_Error
	 */
	protected static function save_failed(): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_save_failed',
			__( 'The change could not be saved.', 'woocommerce' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Add data to every code of an error, and the 400 status to a code that has
	 * none. It replaces the data of the code, because WP_Error::add_data() would
	 * also keep the old data, and the client would see it in `additional_data`.
	 *
	 * @param \WP_Error            $error Error.
	 * @param array<string, mixed> $data  Data to add.
	 * @return \WP_Error
	 */
	private static function with_data( \WP_Error $error, array $data ): \WP_Error {
		foreach ( $error->get_error_codes() as $code ) {
			$current                    = $error->get_error_data( $code );
			$error->error_data[ $code ] = array_merge( array( 'status' => 400 ), is_array( $current ) ? $current : array(), $data );
		}
		return $error;
	}
}
