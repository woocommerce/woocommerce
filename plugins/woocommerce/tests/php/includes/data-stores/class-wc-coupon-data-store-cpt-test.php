<?php
declare( strict_types = 1 );

/**
 * Tests for the WC_Coupon_Data_Store_CPT class.
 *
 * @package WooCommerce\Tests\DataStores
 */

/**
 * Class WC_Coupon_Data_Store_CPT_Test.
 *
 * Covers the woocommerce_coupon_updated_props action (per-save payload) and its
 * deprecated predecessor woocommerce_coupon_object_updated_props (payload
 * accumulated across saves through one data store instance). Tests without a
 * listener on the deprecated action also implicitly verify that saving a coupon
 * triggers no deprecation notice, because the WordPress test case fails on any
 * unexpected deprecation.
 */
class WC_Coupon_Data_Store_CPT_Test extends WC_Unit_Test_Case {

	/**
	 * The payload of every woocommerce_coupon_updated_props fire, in order.
	 *
	 * @var array[]
	 */
	private $captured_payloads = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->captured_payloads = array();
	}

	/**
	 * Record the payload of every woocommerce_coupon_updated_props fire.
	 *
	 * Registered at priority 10 so that it observes the outer payload before any
	 * listener registered at a later priority can trigger a nested save.
	 */
	private function capture_updated_props(): void {
		add_action(
			'woocommerce_coupon_updated_props',
			function ( $coupon, $updated_props ) {
				$this->captured_payloads[] = $updated_props;
			},
			10,
			2
		);
	}

	/**
	 * Create a coupon and save it once before any assertion.
	 *
	 * WC_Helper_Coupon::create_coupon() writes every mapped meta key except
	 * date_expires (it writes the legacy expiry_date instead). On the first save
	 * that absent row is created with a null value, which counts as an update and
	 * puts 'date_expires' in the payload. This throwaway save creates the row, and
	 * reloading the coupon gives the assertions a fresh data store without that
	 * throwaway write in its updated-props accumulator.
	 *
	 * @return WC_Coupon
	 */
	private function create_settled_coupon(): WC_Coupon {
		$coupon = WC_Helper_Coupon::create_coupon( 'updated-props-test' );
		$coupon->save();

		return new WC_Coupon( $coupon->get_id() );
	}

	/**
	 * @testdox Should persist usage records on creation without changing the total usage count.
	 */
	public function test_set_used_by_before_creation(): void {
		$sut = new WC_Coupon();
		$sut->set_code( 'used-by-create' );
		$sut->set_usage_count( 7 );
		$sut->set_used_by( array( 45, 45, 50, 'Guest@Example.com' ) );
		$sut->save();

		$reloaded = new WC_Coupon( $sut->get_id() );
		$expected = array( '45', '45', '50', 'guest@example.com' );
		$this->assertSame( $expected, $reloaded->get_used_by(), 'Each use should have its own metadata row.' );
		$this->assertSame( $expected, $sut->get_used_by(), 'The saved object should reflect the persisted records.' );
		$this->assertSame( 7, $reloaded->get_usage_count(), 'Replacing records must not change the total count.' );
		$this->assertSame( $expected, get_post_meta( $sut->get_id(), '_used_by', false ) );
		$this->assertArrayNotHasKey( 'used_by', $sut->get_changes() );
	}

	/**
	 * @testdox Should replace usage records with a shorter list or an empty list.
	 */
	public function test_set_used_by_replaces_existing_records(): void {
		$sut = $this->create_settled_coupon();
		$sut->increase_usage_count( 45 );
		$sut->increase_usage_count( 45 );
		$sut->increase_usage_count( 50 );
		$this->capture_updated_props();

		$sut->set_used_by( array( 45 ) );
		$sut->save();

		$this->assertSame( array( '45' ), $sut->get_used_by(), 'A shorter replacement must not retain old array elements.' );
		$this->assertSame( array( '45' ), ( new WC_Coupon( $sut->get_id() ) )->get_used_by() );
		$this->assertSame( array( array( 'used_by' ) ), $this->captured_payloads );

		$sut->set_used_by( array() );
		$sut->save();

		$this->assertSame( array(), $sut->get_used_by(), 'An empty replacement should clear the in-memory records.' );
		$this->assertSame( array(), ( new WC_Coupon( $sut->get_id() ) )->get_used_by() );
		$this->assertSame( 3, ( new WC_Coupon( $sut->get_id() ) )->get_usage_count() );
		$this->assertSame( array( array( 'used_by' ), array( 'used_by' ) ), $this->captured_payloads );
	}

	/**
	 * @testdox Should reconcile duplicate usage counts without rewriting retained rows.
	 */
	public function test_set_used_by_reconciles_duplicate_records(): void {
		$sut         = $this->create_settled_coupon();
		$kept_ids    = array(
			add_post_meta( $sut->get_id(), '_used_by', '45' ),
			add_post_meta( $sut->get_id(), '_used_by', 'guest@example.com' ),
		);
		$removed_ids = array(
			add_post_meta( $sut->get_id(), '_used_by', '45' ),
			add_post_meta( $sut->get_id(), '_used_by', '50' ),
		);
		$this->capture_updated_props();

		$sut->set_used_by( array( 45, 'Guest@Example.com', 'Guest@Example.com', 60 ) );
		$sut->save();

		$expected = array( '45', 'guest@example.com', 'guest@example.com', '60' );
		$this->assertSame( $expected, $sut->get_used_by(), 'Only missing occurrences should be appended.' );
		$this->assertSame( $expected, ( new WC_Coupon( $sut->get_id() ) )->get_used_by() );
		foreach ( $kept_ids as $meta_id ) {
			$this->assertNotFalse( get_metadata_by_mid( 'post', $meta_id ), 'Retained records should keep their metadata IDs.' );
		}
		foreach ( $removed_ids as $meta_id ) {
			$this->assertFalse( get_metadata_by_mid( 'post', $meta_id ), 'Only surplus records should be removed.' );
		}
		$this->assertSame( array( array( 'used_by' ) ), $this->captured_payloads );
	}

	/**
	 * @testdox Should ignore reordered usage records when their duplicate counts are unchanged.
	 */
	public function test_set_used_by_reordered_records(): void {
		$sut      = $this->create_settled_coupon();
		$meta_ids = array(
			add_post_meta( $sut->get_id(), '_used_by', '45' ),
			add_post_meta( $sut->get_id(), '_used_by', '45' ),
			add_post_meta( $sut->get_id(), '_used_by', '50' ),
		);
		$this->capture_updated_props();

		$sut->set_used_by( array( 50, 45, 45 ) );
		$sut->save();

		$this->assertSame( array( array() ), $this->captured_payloads, 'Reordering alone should not report an update.' );
		$this->assertSame( array( '45', '45', '50' ), $sut->get_used_by(), 'The object should reflect the retained row order.' );
		foreach ( $meta_ids as $meta_id ) {
			$this->assertNotFalse( get_metadata_by_mid( 'post', $meta_id ), 'Reordering should not replace any records.' );
		}
		$this->assertArrayNotHasKey( 'used_by', $sut->get_changes() );
	}

	/**
	 * @testdox Should not rewrite usage records during an unrelated save from a stale object.
	 */
	public function test_unrelated_save_preserves_new_usages(): void {
		$sut = $this->create_settled_coupon();
		$this->assertSame( array(), $sut->get_used_by() );

		$fresh = new WC_Coupon( $sut->get_id() );
		$fresh->increase_usage_count( 45 );
		$sut->set_amount( 10 );
		$sut->save();

		$reloaded = new WC_Coupon( $sut->get_id() );
		$this->assertSame( array( '45' ), $reloaded->get_used_by(), 'An unrelated save must not replace newer usage history.' );
		$this->assertSame( 1, $reloaded->get_usage_count() );
	}

	/**
	 * @testdox Should preserve a usage added while explicitly replacing existing usage records.
	 */
	public function test_set_used_by_preserves_interleaved_checkout_usage(): void {
		$sut = $this->create_settled_coupon();
		$sut->increase_usage_count( 45 );
		$sut->increase_usage_count( 50 );
		$fresh = new WC_Coupon( $sut->get_id() );
		$added = false;
		$hook  = function ( $meta_ids, $post_id, $meta_key ) use ( $fresh, &$added ) {
			if ( $added || $post_id !== $fresh->get_id() || '_used_by' !== $meta_key ) {
				return;
			}
			$added = true;
			$fresh->increase_usage_count( 60 );
		};
		add_action( 'delete_post_meta', $hook, 10, 3 );

		try {
			$sut->set_used_by( array() );
			$sut->save();
		} finally {
			remove_action( 'delete_post_meta', $hook, 10 );
		}

		$this->assertTrue( $added, 'The test should interleave a checkout with the replacement.' );
		$this->assertSame( array( '60' ), ( new WC_Coupon( $sut->get_id() ) )->get_used_by() );
		$this->assertSame( array( '60' ), $sut->get_used_by(), 'The saved object should include the concurrent usage.' );
		$this->assertSame( 3, ( new WC_Coupon( $sut->get_id() ) )->get_usage_count() );
	}

	/**
	 * @testdox Should not leave persisted usage changes pending for a later save.
	 * @dataProvider usage_count_operations
	 *
	 * @param string $operation Usage count operation.
	 */
	public function test_usage_count_operation_does_not_replay_records( string $operation ): void {
		$sut = $this->create_settled_coupon();
		$sut->increase_usage_count( 45 );
		$sut->increase_usage_count( 45 );
		$sut->set_amount( 10 );
		$sut->{$operation}( 45 );

		$this->assertArrayNotHasKey( 'used_by', $sut->get_changes(), 'Already persisted records should not remain dirty.' );
		$this->assertArrayHasKey( 'amount', $sut->get_changes(), 'Refreshing records must not apply unrelated pending changes.' );

		$fresh = new WC_Coupon( $sut->get_id() );
		$fresh->increase_usage_count( 50 );
		$expected = get_post_meta( $sut->get_id(), '_used_by', false );
		$sut->set_amount( 10 );
		$sut->save();

		$this->assertSame( $expected, ( new WC_Coupon( $sut->get_id() ) )->get_used_by(), 'Saving must not replay an older usage snapshot.' );
		$this->assertSame( $fresh->get_usage_count(), ( new WC_Coupon( $sut->get_id() ) )->get_usage_count() );
	}

	/**
	 * @testdox Should not report unchanged usage records as updated.
	 */
	public function test_set_used_by_unchanged_records(): void {
		$sut = $this->create_settled_coupon();
		$sut->increase_usage_count( 45 );
		$this->capture_updated_props();

		$sut->set_used_by( array( 45 ) );
		$sut->save();

		$this->assertSame( array( array() ), $this->captured_payloads );
		$this->assertSame( array( '45' ), ( new WC_Coupon( $sut->get_id() ) )->get_used_by() );
		$this->assertArrayNotHasKey( 'used_by', $sut->get_changes() );
	}

	/**
	 * Usage count operations.
	 *
	 * @return array
	 */
	public function usage_count_operations(): array {
		return array(
			'increase' => array( 'increase_usage_count' ),
			'decrease' => array( 'decrease_usage_count' ),
		);
	}

	/**
	 * @testdox Should retain historical emails for remaining users and remove them when their last use is removed.
	 */
	public function test_set_used_by_updates_recorded_emails(): void {
		$user_id = self::factory()->user->create( array( 'user_email' => 'historical@example.com' ) );
		$sut     = $this->create_settled_coupon();
		$sut->set_usage_limit_per_user( 3 );
		$sut->save();
		$sut->increase_usage_count( $user_id );
		$sut->increase_usage_count( $user_id );
		wp_update_user(
			array(
				'ID'         => $user_id,
				'user_email' => 'current@example.com',
			)
		);

		$sut->set_used_by( array( $user_id ) );
		$sut->save();
		$this->assertSame( array( $user_id . ':historical@example.com' ), $this->get_used_by_emails( $sut ) );

		$sut->set_used_by( array() );
		$sut->save();
		$this->assertSame( array(), $this->get_used_by_emails( $sut ) );

		$sut->set_used_by( array( $user_id ) );
		$sut->save();
		$this->assertSame( array( $user_id . ':current@example.com' ), $this->get_used_by_emails( $sut ) );
	}

	/**
	 * @testdox Should roll back usage records and email associations after a failed write, then allow retry.
	 * @dataProvider usage_replacement_failures
	 *
	 * @param string $failure Write to fail.
	 */
	public function test_set_used_by_rolls_back_failed_replacement( string $failure ): void {
		global $wpdb;

		$old_ids = self::factory()->user->create_many( 2 );
		$new_ids = self::factory()->user->create_many( 2 );
		$sut     = $this->create_settled_coupon();
		$sut->set_usage_limit_per_user( 3 );
		$sut->save();
		$sut->increase_usage_count( $old_ids[0] );
		$sut->increase_usage_count( $old_ids[0] );
		$sut->increase_usage_count( $old_ids[1] );
		$original_records = get_post_meta( $sut->get_id(), '_used_by', false );
		$original_emails  = $this->get_used_by_emails( $sut );
		$original_rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, meta_value FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = '_used_by' ORDER BY meta_id;",
				$sut->get_id()
			),
			ARRAY_A
		);
		$fail_insert      = function ( $check, $post_id, $meta_key, $value ) use ( $sut, $new_ids, $failure ) {
			if ( $post_id !== $sut->get_id() ) {
				return $check;
			}
			if ( 'usage_insert' === $failure && '_used_by' === $meta_key && (string) $new_ids[1] === $value ) {
				return false;
			}
			if ( 'email_insert' === $failure && '_used_by_email' === $meta_key && 0 === strpos( $value, $new_ids[1] . ':' ) ) {
				return false;
			}
			return $check;
		};
		$fail_delete      = function ( $query ) use ( $wpdb, $sut, $old_ids, $failure ) {
			if ( 'email_delete' === $failure && 0 === strpos( $query, "DELETE FROM $wpdb->postmeta" ) && false !== strpos( $query, "post_id = {$sut->get_id()}" ) && false !== strpos( $query, "'_used_by_email'" ) && false !== strpos( $query, $old_ids[1] . ':' ) ) {
				return 'INVALID COUPON EMAIL DELETE';
			}
			return $query;
		};
		$prime_cache      = function ( $meta_id, $post_id ) use ( $sut ) {
			if ( $post_id === $sut->get_id() ) {
				get_post_meta( $post_id );
			}
		};
		add_filter( 'add_post_metadata', $fail_insert, 10, 4 );
		add_filter( 'query', $fail_delete );
		add_action( 'added_post_meta', $prime_cache, 10, 2 );
		$suppress = $wpdb->suppress_errors();
		$sut->set_used_by( $new_ids );

		try {
			$sut->save();
			$this->fail( 'The replacement should report the failed write.' );
		} catch ( WC_Data_Exception $exception ) {
			$this->assertSame( 'coupon_usage_update_failed', $exception->getErrorCode() );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'add_post_metadata', $fail_insert, 10 );
			remove_filter( 'query', $fail_delete );
			remove_action( 'added_post_meta', $prime_cache, 10 );
		}

		$this->assertSame( $original_records, get_post_meta( $sut->get_id(), '_used_by', false ), 'Rollback should restore all duplicate usages and clear stale caches.' );
		$this->assertSame( $original_emails, $this->get_used_by_emails( $sut ), 'Rollback should restore historical email associations.' );
		foreach ( $original_rows as $row ) {
			$this->assertSame( $row['meta_value'], get_metadata_by_mid( 'post', $row['meta_id'] )->meta_value, 'Rollback should preserve the original row IDs.' );
		}
		$this->assertArrayHasKey( 'used_by', $sut->get_changes(), 'The requested replacement should remain pending for retry.' );

		$sut->save();

		$this->assertSame( array_map( 'strval', $new_ids ), $sut->get_used_by(), 'Retry should persist the complete replacement.' );
		$expected_emails = array_map( fn( $user_id ) => $user_id . ':' . get_userdata( $user_id )->user_email, $new_ids );
		sort( $expected_emails );
		$this->assertSame( $expected_emails, $this->get_used_by_emails( $sut ), 'Retry should add new associations and remove old ones.' );
		$this->assertSame( 3, ( new WC_Coupon( $sut->get_id() ) )->get_usage_count(), 'Replacement should not change the total usage count.' );
	}

	/**
	 * Writes that can fail during a usage replacement.
	 *
	 * @return array
	 */
	public function usage_replacement_failures(): array {
		return array(
			'second usage insertion' => array( 'usage_insert' ),
			'second email insertion' => array( 'email_insert' ),
			'second email deletion'  => array( 'email_delete' ),
		);
	}

	/**
	 * @testdox Should not accumulate props across repeated saves of the same coupon object.
	 */
	public function test_updated_props_do_not_accumulate_across_saves(): void {
		$coupon = $this->create_settled_coupon();
		$this->capture_updated_props();

		$coupon->set_amount( 5 );
		$coupon->save();

		$coupon->set_amount( 10 );
		$coupon->save();

		$this->assertSame(
			array( array( 'amount' ), array( 'amount' ) ),
			$this->captured_payloads,
			'Each save should report only the props that save changed, with no duplicates carried over.'
		);
	}

	/**
	 * @testdox Should report an empty prop list for a save that changes nothing.
	 */
	public function test_no_op_save_reports_no_updated_props(): void {
		$coupon = $this->create_settled_coupon();
		$this->capture_updated_props();

		$coupon->set_amount( 5 );
		$coupon->save();

		$coupon->save();

		$this->assertSame(
			array( array( 'amount' ), array() ),
			$this->captured_payloads,
			'A save that changes nothing must not report props left over from an earlier save.'
		);
	}

	/**
	 * @testdox Should report only the current save's props when different props change.
	 */
	public function test_each_save_reports_only_its_own_props(): void {
		$coupon = $this->create_settled_coupon();
		$this->capture_updated_props();

		$coupon->set_amount( 5 );
		$coupon->save();

		$coupon->set_usage_limit( 3 );
		$coupon->save();

		$this->assertSame(
			array( array( 'amount' ), array( 'usage_limit' ) ),
			$this->captured_payloads,
			'The second save should report usage_limit only, not the amount from the first save.'
		);
	}

	/**
	 * @testdox Should not carry props from a create into a subsequent update.
	 */
	public function test_update_after_create_reports_only_changed_props(): void {
		$this->capture_updated_props();

		$coupon = new WC_Coupon();
		$coupon->set_code( 'create-then-update' );
		$coupon->set_amount( 5 );
		$coupon->save();

		$coupon->set_amount( 10 );
		$coupon->save();

		$this->assertCount( 2, $this->captured_payloads, 'Create and update should each fire the action exactly once.' );
		$this->assertContains( 'amount', $this->captured_payloads[0], 'The create should report the amount it wrote.' );
		$this->assertSame(
			array( 'amount' ),
			$this->captured_payloads[1],
			'The update should report amount only, not the props written during the create.'
		);
	}

	/**
	 * @testdox Should report only its own props for a save triggered from inside the hook.
	 */
	public function test_nested_save_from_listener_reports_only_its_own_props(): void {
		$coupon = $this->create_settled_coupon();
		$this->capture_updated_props();

		$nested_save_done = false;

		add_action(
			'woocommerce_coupon_updated_props',
			function ( $listener_coupon ) use ( &$nested_save_done ) {
				if ( $nested_save_done ) {
					return;
				}
				$nested_save_done = true;

				$listener_coupon->set_usage_limit( 3 );
				$listener_coupon->save();
			},
			20,
			2
		);

		$coupon->set_amount( 5 );
		$coupon->save();

		$this->assertSame(
			array( array( 'amount' ), array( 'usage_limit' ) ),
			$this->captured_payloads,
			'A save triggered from inside the hook must report only its own props, not the outer save\'s.'
		);
	}

	/**
	 * @testdox Should isolate nested and outer props when re-entered during a metadata update.
	 */
	public function test_nested_save_from_metadata_hook_does_not_contaminate_outer_payload(): void {
		$coupon = $this->create_settled_coupon();
		$this->capture_updated_props();

		// The nested save re-enters mid-write, when individual_use's meta row is written, so both
		// payloads land in $captured_payloads. Which slot each lands in is guaranteed: the nested
		// save runs to completion inside the outer save's update_or_delete_post_meta() call, so its
		// hook always fires first, whichever meta key triggers the re-entry. The order of the props
		// within a payload is not guaranteed — it follows the $meta_key_to_props map — so the slots
		// are pinned below but their contents compare canonicalized.
		$nested_save_done  = false;
		$metadata_listener = function ( $meta_id, $object_id, $meta_key ) use ( $coupon, &$nested_save_done ) {
			unset( $meta_id );

			if ( $nested_save_done || $coupon->get_id() !== $object_id || 'individual_use' !== $meta_key ) {
				return;
			}
			$nested_save_done = true;

			$coupon->set_usage_limit( 3 );
			$coupon->save();
		};

		add_action( 'updated_post_meta', $metadata_listener, 10, 3 );

		try {
			$coupon->set_amount( 5 );
			$coupon->set_individual_use( true );
			$coupon->save();
		} finally {
			remove_action( 'updated_post_meta', $metadata_listener, 10 );
		}

		$this->assertCount( 2, $this->captured_payloads, 'The nested save and the outer save should each fire the action exactly once.' );
		$this->assertEqualsCanonicalizing(
			array( 'usage_limit' ),
			$this->captured_payloads[0],
			'The nested save fires first, and must report only the prop it wrote.'
		);
		$this->assertEqualsCanonicalizing(
			array( 'amount', 'individual_use' ),
			$this->captured_payloads[1],
			'A nested metadata-hook save must not erase or contaminate the outer save\'s props.'
		);
	}

	/**
	 * @testdox Should keep firing the deprecated action with its historical accumulated payload.
	 */
	public function test_deprecated_action_receives_accumulated_props(): void {
		$this->setExpectedDeprecated( 'woocommerce_coupon_object_updated_props' );

		$coupon = $this->create_settled_coupon();

		$received = array();
		add_action(
			'woocommerce_coupon_object_updated_props',
			function ( $coupon, $updated_props ) use ( &$received ) {
				$received[] = $updated_props;
			},
			10,
			2
		);

		$coupon->set_amount( 5 );
		$coupon->save();

		$coupon->set_amount( 10 );
		$coupon->save();

		$this->assertSame(
			array( array( 'amount' ), array( 'amount', 'amount' ) ),
			$received,
			'A listener on the deprecated action must keep receiving the historical accumulate-with-duplicates payload.'
		);
	}

	/**
	 * @testdox Should accumulate deprecated-action props across coupons when a store instance is shared.
	 */
	public function test_deprecated_action_accumulates_across_coupons_when_store_is_shared(): void {
		$this->setExpectedDeprecated( 'woocommerce_coupon_object_updated_props' );

		$store = new WC_Coupon_Data_Store_CPT();

		// Returning an object shares one store instance across every coupon in this test.
		$store_filter = function () use ( $store ) {
			return $store;
		};
		add_filter( 'woocommerce_coupon_data_store', $store_filter );

		$fires = array();

		try {
			$coupon_a = WC_Helper_Coupon::create_coupon( 'shared-store-a' );
			$coupon_a->save();
			$coupon_b = WC_Helper_Coupon::create_coupon( 'shared-store-b' );
			$coupon_b->save();

			add_action(
				'woocommerce_coupon_object_updated_props',
				function ( $coupon, $accumulated_props ) use ( &$fires ) {
					$fires[] = array(
						'coupon_id'   => $coupon->get_id(),
						'accumulated' => $accumulated_props,
					);
				},
				10,
				2
			);

			$coupon_a->set_amount( 5 );
			$coupon_a->save();

			$coupon_b->set_usage_limit( 3 );
			$coupon_b->save();
		} finally {
			remove_filter( 'woocommerce_coupon_data_store', $store_filter );
		}

		$this->assertCount( 2, $fires, 'Each coupon save should fire the deprecated action exactly once.' );
		$this->assertSame( $coupon_b->get_id(), $fires[1]['coupon_id'], 'The second fire belongs to coupon B.' );
		$this->assertSame(
			array( 'amount', 'usage_limit' ),
			array_slice( $fires[1]['accumulated'], -2 ),
			'With a shared store instance, coupon B\'s payload retains the prop written for coupon A: accumulation belongs to the store instance, not the coupon.'
		);
	}

	/**
	 * @testdox Should keep accumulating in the deprecated updated-props property.
	 */
	public function test_deprecated_updated_props_property_keeps_accumulating(): void {
		$store = new class() extends WC_Coupon_Data_Store_CPT {
			/**
			 * Expose the deprecated updated-props state that a subclass may still read.
			 *
			 * @return array
			 */
			public function get_updated_props(): array {
				return $this->updated_props;
			}
		};

		// Returning an object shares one store instance across every coupon in this test.
		$store_filter = function () use ( $store ) {
			return $store;
		};
		add_filter( 'woocommerce_coupon_data_store', $store_filter );

		try {
			$coupon = $this->create_settled_coupon();

			$coupon->set_amount( 5 );
			$coupon->save();

			$coupon->set_amount( 10 );
			$coupon->save();
		} finally {
			remove_filter( 'woocommerce_coupon_data_store', $store_filter );
		}

		$this->assertSame(
			array( 'amount', 'amount' ),
			array_slice( $store->get_updated_props(), -2 ),
			'A subclass reading the deprecated property must keep seeing the historical accumulated list after saves.'
		);
	}

	/**
	 * @testdox Should update coupon with empty post_date_gmt without error and without pinning date_created.
	 */
	public function test_update_coupon_with_empty_post_date_gmt(): void {
		global $wpdb;

		$coupon    = $this->create_settled_coupon();
		$coupon_id = $coupon->get_id();

		// Simulate empty post_date_gmt as found in unpublished or draft posts.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status'   => 'draft',
				'post_date_gmt' => '0000-00-00 00:00:00',
			),
			array( 'ID' => $coupon_id )
		);
		clean_post_cache( $coupon_id );

		$coupon = new WC_Coupon( $coupon_id );
		$this->assertNull( $coupon->get_date_created( 'edit' ) );

		$coupon->set_description( 'Updated description' );
		$coupon->save();

		$reloaded_coupon = new WC_Coupon( $coupon_id );
		$this->assertNull( $reloaded_coupon->get_date_created( 'edit' ) );
		$this->assertSame( 'Updated description', $reloaded_coupon->get_description() );
	}

	/**
	 * @testdox Creating and updating a coupon keeps backslashes and quotes in its code and description.
	 */
	public function test_create_and_update_keep_backslashes_in_post_fields(): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( 'save\\10' );
		$coupon->set_description( 'Path C:\\temp, it\'s "quoted"' );
		$coupon->save();

		$post = get_post( $coupon->get_id() );
		$this->assertSame( 'save\\10', $post->post_title, 'The created code should keep its backslash.' );
		$this->assertSame( 'Path C:\\temp, it\'s "quoted"', $post->post_excerpt, 'The created description should keep its backslash and quotes.' );

		$coupon->set_code( 'save\\20' );
		$coupon->set_description( 'Path D:\\temp, it\'s "quoted"' );
		$coupon->save();

		$post = get_post( $coupon->get_id() );
		$this->assertSame( 'save\\20', $post->post_title, 'The updated code should keep its backslash.' );
		$this->assertSame( 'Path D:\\temp, it\'s "quoted"', $post->post_excerpt, 'The updated description should keep its backslash and quotes.' );
	}

	/**
	 * @testdox Saving a coupon keeps the existing behavior for a description that is already slashed.
	 */
	public function test_save_unslashes_already_slashed_description(): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( 'slashed-description' );
		$coupon->set_description( wp_filter_post_kses( 'It\'s 12" off' ) );
		$coupon->save();

		$this->assertSame( 'It\'s 12" off', get_post( $coupon->get_id() )->post_excerpt );
	}

	/**
	 * Create a published coupon with a per-user usage limit.
	 *
	 * @param string $code           Coupon code.
	 * @param int    $limit_per_user Usage limit per user, 0 for none.
	 * @return WC_Coupon
	 */
	private function create_limited_coupon( string $code, int $limit_per_user = 1 ): WC_Coupon {
		WC_Helper_Coupon::create_coupon( $code, array( 'usage_limit_per_user' => $limit_per_user ? (string) $limit_per_user : '' ) );
		return new WC_Coupon( $code );
	}

	/**
	 * Get the `_used_by_email` rows of a coupon.
	 *
	 * @param WC_Coupon $coupon Coupon object.
	 * @return string[]
	 */
	private function get_used_by_emails( WC_Coupon $coupon ): array {
		$values = get_post_meta( $coupon->get_id(), '_used_by_email', false );
		sort( $values );
		return $values;
	}

	/**
	 * @testdox A use counted under a user ID records the account email and the order billing email.
	 */
	public function test_increase_usage_count_records_account_and_billing_email_for_user(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'Account@Example.com' ) );
		$coupon  = $this->create_limited_coupon( 'record_user_emails' );
		$order   = WC_Helper_Order::create_order( $user_id );
		$order->set_billing_email( 'billing@example.com' );
		$order->save();

		$coupon->increase_usage_count( (string) $user_id, $order );

		$this->assertSame(
			array( $user_id . ':account@example.com', $user_id . ':billing@example.com' ),
			$this->get_used_by_emails( $coupon )
		);
	}

	/**
	 * @testdox No email record is written for guest uses or for coupons without a per-user limit.
	 */
	public function test_increase_usage_count_skips_email_record_for_guests_and_unlimited_coupons(): void {
		$user_id   = $this->factory->user->create( array( 'user_email' => 'unlimited@example.com' ) );
		$unlimited = $this->create_limited_coupon( 'no_per_user_limit', 0 );
		$limited   = $this->create_limited_coupon( 'guest_use' );

		$unlimited->increase_usage_count( (string) $user_id );
		$limited->increase_usage_count( 'guest@example.com' );

		$this->assertSame( array(), $this->get_used_by_emails( $unlimited ) );
		$this->assertSame( array(), $this->get_used_by_emails( $limited ) );
	}

	/**
	 * @testdox Repeated uses by the same user do not duplicate their email records.
	 */
	public function test_increase_usage_count_does_not_duplicate_email_records(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'repeat@example.com' ) );
		$coupon  = $this->create_limited_coupon( 'repeat_user', 3 );

		$coupon->increase_usage_count( (string) $user_id );
		$coupon->increase_usage_count( (string) $user_id );

		$this->assertSame( array( $user_id . ':repeat@example.com' ), $this->get_used_by_emails( $coupon ) );
		$this->assertCount( 2, ( new WC_Coupon( 'repeat_user' ) )->get_used_by() );
	}

	/**
	 * @testdox A user's email records are removed only when their last use of the coupon is removed.
	 */
	public function test_decrease_usage_count_removes_email_records_after_last_use(): void {
		$user_id  = $this->factory->user->create( array( 'user_email' => 'release@example.com' ) );
		$other_id = $this->factory->user->create( array( 'user_email' => 'other@example.com' ) );
		$coupon   = $this->create_limited_coupon( 'release_user', 3 );

		$coupon->increase_usage_count( (string) $user_id );
		$coupon->increase_usage_count( (string) $user_id );
		$coupon->increase_usage_count( (string) $other_id );

		$coupon->decrease_usage_count( (string) $user_id );
		$this->assertContains( $user_id . ':release@example.com', $this->get_used_by_emails( $coupon ), 'One use remains, so the record stays' );

		$coupon->decrease_usage_count( (string) $user_id );
		$this->assertSame( array( $other_id . ':other@example.com' ), $this->get_used_by_emails( $coupon ) );
	}

	/**
	 * @testdox Recorded user IDs are added for matching emails on the same coupon only.
	 */
	public function test_add_recorded_user_ids_to_aliases_maps_emails_to_users(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'mapped@example.com' ) );
		$coupon  = $this->create_limited_coupon( 'map_aliases' );
		$other   = $this->create_limited_coupon( 'map_aliases_other' );
		$coupon->increase_usage_count( (string) $user_id );
		wp_update_user(
			array(
				'ID'         => $user_id,
				'user_email' => 'renamed@example.com',
			)
		);

		$data_store = WC_Data_Store::load( 'coupon' );

		$this->assertEqualsCanonicalizing(
			array( 'Mapped@Example.com', $user_id ),
			$data_store->add_recorded_user_ids_to_aliases( $coupon, array( 'Mapped@Example.com' ) )
		);
		$this->assertSame( array( 'mapped@example.com' ), $data_store->add_recorded_user_ids_to_aliases( $other, array( 'mapped@example.com' ) ) );
		$this->assertSame( array( 'unrelated@example.com' ), $data_store->add_recorded_user_ids_to_aliases( $coupon, array( 'unrelated@example.com' ) ) );
	}

	/**
	 * @testdox Usage by aliases counts each use once, including uses found through a recorded email and current holds.
	 */
	public function test_get_usage_by_aliases_counts_each_use_once(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'count@example.com' ) );
		$coupon  = $this->create_limited_coupon( 'count_aliases', 5 );
		$coupon->increase_usage_count( (string) $user_id );
		$coupon->increase_usage_count( 'count@example.com' );

		$data_store = WC_Data_Store::load( 'coupon' );

		$this->assertSame( 2, $data_store->get_usage_by_aliases( $coupon, array( 'count@example.com' ) ) );
		$this->assertSame( 2, $data_store->get_usage_by_aliases( $coupon, array( 'count@example.com', $user_id, (string) $user_id ) ) );

		$data_store->check_and_hold_coupon_for_user( $coupon, array( 'count@example.com' ), 'count@example.com' );
		$this->assertSame( 3, $data_store->get_usage_by_aliases( $coupon, array( 'count@example.com' ) ) );
	}

	/**
	 * @testdox Email records are not exposed as coupon meta data.
	 */
	public function test_used_by_email_is_internal_meta(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'internal@example.com' ) );
		$coupon  = $this->create_limited_coupon( 'internal_meta' );
		$coupon->increase_usage_count( (string) $user_id );

		$keys = wp_list_pluck( ( new WC_Coupon( 'internal_meta' ) )->get_meta_data(), 'key' );

		$this->assertNotContains( '_used_by_email', $keys );
	}
}
