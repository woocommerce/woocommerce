<?php
/**
 * Tests that every action a stage method fires about the marked order fires its staged name.
 *
 * @package WooCommerce\Tests\Abstracts
 */

declare( strict_types = 1 );

use Automattic\WooCommerce\Abilities\StagedOrders;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Abilities\StagedOrdersCompatibility;
use Automattic\WooCommerce\Internal\Tax\EnteredLinePrice;

// phpcs:disable Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps -- Matches the WC_Data class it tests.
/**
 * Marks an order, runs each stage method, and records each action that fires while the mark is set.
 *
 * The boundary: an action that WooCommerce fires (the do_action() call is in a file of the plugin) while the order
 * is marked, and that is about the staged order. It is about the staged order when the code that calls do_action()
 * runs on the order or on one of its items, or when an argument of the action is the order, one of its items, the
 * order ID or an item ID. Every action inside the boundary must fire its staged
 * name, never its old name. There is no list.
 */
class WC_Data_Staged_Actions_Test extends WC_Unit_Test_Case {

	/**
	 * Products created once per test.
	 *
	 * @var WC_Product[]
	 */
	private $products = array();

	/**
	 * Rows: stage method, and the state of the order.
	 *
	 * @return array
	 */
	public function provide_rows(): array {
		$rows = array();
		foreach ( array( 'stage_status', 'stage_product_item', 'stage_taxes', 'stage_recalculated_coupons', 'stage_totals', 'stage_totals_cogs', 'stage_payment_complete', 'stage_payment_complete_invalid_status' ) as $method ) {
			foreach ( array( 'new', 'existing' ) as $state ) {
				$rows[ "$method $state" ] = array( $method, $state );
			}
		}
		foreach ( array( 'stage_taxes', 'stage_totals' ) as $method ) {
			$rows[ "$method split" ] = array( $method, 'split' );
		}
		return $rows;
	}

	/**
	 * @testdox Every action that the staged order or one of its items fires about itself fires its staged name, and never its old name.
	 * @dataProvider provide_rows
	 *
	 * @param string $method Stage method.
	 * @param string $state  new or existing.
	 */
	public function test_every_action_of_a_staged_call_fires_its_staged_name( string $method, string $state ): void {
		$hooks = $this->record( $method, $state );

		self::log_row( $method, $state, $hooks );

		$wrong = array();
		foreach ( $hooks as $key => $hook ) {
			if ( 'action' === $hook['type'] && $hook['inside'] && ! $hook['getter'] && 0 !== strpos( $hook['hook'], 'woocommerce_staged_' ) ) {
				$wrong[ $key ] = $hook;
			}
		}
		$this->assertSame( array(), $wrong, 'These actions of the staged order fire without their staged name: ' . wp_json_encode( $wrong ) );
	}

	/**
	 * @testdox Outside an ability, the old action names fire with their arguments.
	 */
	public function test_saving_path_refuses_nobody(): void {
		$order = $this->create_order( 'existing' );
		$seen  = array();
		foreach ( array( 'woocommerce_order_before_calculate_totals', 'woocommerce_order_after_calculate_totals', 'woocommerce_order_before_calculate_taxes', 'woocommerce_order_item_after_calculate_taxes', 'woocommerce_order_edit_status', 'woocommerce_pre_payment_complete' ) as $hook ) {
			add_action(
				$hook,
				static function ( ...$args ) use ( &$seen, $hook ) {
					$seen[ $hook ] = count( $args );
				},
				10,
				2
			);
		}

		$order->recalculate_coupons();
		$order->set_status( OrderStatus::ON_HOLD, '', true );
		$order->save();
		$order->payment_complete( 'txn' );

		$this->assertSame( OrderStatus::PROCESSING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertCount( 6, $seen );
	}

	/**
	 * Rows: callbacks on the usual action, callbacks on the staged action, and whether the change is refused. A
	 * callback is written as plugin:name, core for a WordPress function, eval for evaluated code, or late for one that is added
	 * while the order is staged.
	 *
	 * @return array
	 */
	public function provide_callbacks(): array {
		return array(
			'nothing on the action'               => array( array(), array(), false ),
			'only the staged action'              => array( array(), array( 'one:a' ), false ),
			'not adapted'                         => array( array( 'one:a' ), array(), true ),
			'adapted with the same callback'      => array( array( 'one:a' ), array( 'one:a' ), false ),
			'adapted with another callback'       => array( array( 'one:a' ), array( 'one:b' ), false ),
			'another plugin adapted'              => array( array( 'one:a' ), array( 'two:a' ), true ),
			'one of two plugins adapted'          => array( array( 'one:a', 'two:a' ), array( 'two:a' ), true ),
			'both plugins adapted'                => array( array( 'one:a', 'two:a' ), array( 'one:b', 'two:b' ), false ),
			'unknown plugin'                      => array( array( 'core' ), array( 'one:a' ), true ),
			'unknown plugin, same callback'       => array( array( 'core' ), array( 'core' ), false ),
			'two snippets of one snippets plugin' => array( array( 'eval' ), array( 'eval' ), true ),
			'added while the order is staged'     => array( array( 'late' ), array(), true ),
		);
	}

	/**
	 * @testdox A staged change is refused, with nothing written, only when a plugin listens on an order action that the change reaches and not on its staged action.
	 * @dataProvider provide_callbacks
	 *
	 * @param string[] $usual   Callbacks on the usual action.
	 * @param string[] $staged  Callbacks on the staged action.
	 * @param bool     $refused Whether the change is refused.
	 */
	public function test_staged_change_is_refused_only_for_unadapted_plugins( array $usual, array $staged, bool $refused ): void {
		add_action( 'woocommerce_order_after_calculate_totals', '__return_null' );
		$callbacks = array();
		foreach ( array( 'one', 'two' ) as $slug ) {
			$callbacks[ $slug ] = $this->get_plugin_callbacks( $slug );
		}
		$add   = static function ( string $hook, string $callback ) use ( $callbacks ) {
			list( $slug, $name ) = explode( ':', $callback . ':' );
			if ( 'late' === $slug ) {
				add_filter(
					'wc_order_statuses',
					static function ( $statuses ) use ( $hook, $callbacks ) {
						add_action( $hook, $callbacks['one']['a'] );
						return $statuses;
					}
				);
			} elseif ( 'eval' === $slug ) {
				add_action( $hook, eval( 'return static function () {};' ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Snippet plugins run code this way.
			} else {
				add_action( $hook, 'core' === $slug ? '__return_null' : $callbacks[ $slug ][ $name ] );
			}
		};
		$order = $this->create_order( 'existing' );
		foreach ( $usual as $callback ) {
			$add( 'woocommerce_order_edit_status', $callback );
		}
		foreach ( $staged as $callback ) {
			$add( 'woocommerce_staged_order_edit_status', $callback );
		}

		$before = wc_get_order( $order->get_id() )->get_status();

		$this->assertSame( $refused, $this->is_status_change_refused( $order ) );
		$this->assertSame( $before, wc_get_order( $order->get_id() )->get_status(), 'Staging writes nothing.' );
	}

	/**
	 * @testdox A plugin that says it has nothing to do on an action no longer blocks a staged change there, and only that plugin on that action.
	 */
	public function test_nothing_to_do_covers_one_plugin_on_one_action(): void {
		$order = $this->create_order( 'existing' );
		add_action( 'woocommerce_order_edit_status', $this->get_plugin_callbacks( 'three' )['a'] );
		$this->assertTrue( $this->is_status_change_refused( $order ) );

		StagedOrders::nothing_to_do( 'woocommerce_order_after_calculate_totals', WP_PLUGIN_DIR . '/staged-probe-three/probe.php' );
		$this->assertTrue( $this->is_status_change_refused( $order ), 'Said for another action.' );

		StagedOrders::nothing_to_do( 'woocommerce_order_edit_status', WP_PLUGIN_DIR . '/staged-probe-four/probe.php' );
		$this->assertTrue( $this->is_status_change_refused( $order ), 'Said by another plugin.' );

		StagedOrders::nothing_to_do( 'woocommerce_order_edit_status', WP_PLUGIN_DIR . '/staged-probe-three/probe.php' );
		$this->assertFalse( $this->is_status_change_refused( $order ) );
	}

	/**
	 * Two callbacks that are defined in a file of a plugin.
	 *
	 * @param string $slug End of the plugin's folder name.
	 * @return array<string, callable>
	 */
	private function get_plugin_callbacks( string $slug ): array {
		$dir = WP_PLUGIN_DIR . "/staged-probe-$slug";
		wp_mkdir_p( $dir );
		file_put_contents( "$dir/probe.php", "<?php\nreturn array( 'a' => static function () {}, 'b' => static function () {} );\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$callbacks = include "$dir/probe.php";
		unlink( "$dir/probe.php" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $callbacks;
	}

	/**
	 * Whether a manual status change of the staged order is refused.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function is_status_change_refused( WC_Order $order ): bool {
		$status = $order->get_status();
		$order->set_staged( true );
		try {
			$order->stage_status( OrderStatus::COMPLETED, '', true );
			return false;
		} catch ( WC_Data_Exception $e ) {
			$this->assertSame( StagedOrdersCompatibility::ERROR_CODE, $e->getErrorCode() );
			$order->set_status( $status );
			return true;
		} finally {
			$order->set_staged( false );
		}
	}

	/**
	 * @testdox A staged payment fires its staged action first, a refused save runs none of its work, and the next stored save adds the note before the status hooks and fires woocommerce_payment_complete once, after them.
	 */
	public function test_staged_payment_complete(): void {
		$order = $this->create_order( 'existing' );
		$fired = array();
		$spy   = static function ( string $hook, ...$args ) use ( &$fired ) {
			$is_payment_note = 'woocommerce_order_note_added' === $hook && 'Payment complete.' === get_comment( $args[0] )->comment_content;
			if ( in_array( $hook, array( 'woocommerce_staged_pre_payment_complete', 'woocommerce_valid_order_statuses_for_payment_complete', 'woocommerce_payment_complete_order_status', 'woocommerce_pre_payment_complete', 'woocommerce_payment_complete', 'woocommerce_order_status_processing' ), true ) || $is_payment_note ) {
				$fired[] = $hook;
			}
		};
		add_action( 'all', $spy );

		$order->set_staged( true );
		$completes = $order->stage_payment_complete( 'txn-1' );
		$order->set_staged( false );

		$refuse = static function () {
			throw new Exception( 'Refused.' );
		};
		add_action( 'woocommerce_before_order_object_save', $refuse );
		$order->save();
		remove_action( 'woocommerce_before_order_object_save', $refuse );

		$fired[] = 'save';
		$order->save();
		$order->save();
		remove_action( 'all', $spy );

		$this->assertTrue( $completes );
		$this->assertSame( array( 'woocommerce_staged_pre_payment_complete', 'woocommerce_valid_order_statuses_for_payment_complete', 'woocommerce_payment_complete_order_status', 'save', 'woocommerce_order_note_added', 'woocommerce_order_status_processing', 'woocommerce_payment_complete' ), $fired );
		$stored = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PROCESSING, $stored->get_status() );
		$this->assertSame( 'txn-1', $stored->get_transaction_id() );
		$this->assertCount( 1, array_filter( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), static fn( $note ) => 'Payment complete.' === $note->content ) );
	}

	/**
	 * @testdox A staged payment followed by a staged cancellation fires woocommerce_payment_complete once, before the cancellation restores the stock it reduced.
	 */
	public function test_staged_payment_then_cancellation_restores_stock(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();
		$order = new WC_Order();
		$order->add_product( $product, 1 );
		$order->save();
		$completed = 0;
		$count     = static function () use ( &$completed ) {
			++$completed;
		};
		add_action( 'woocommerce_payment_complete', $count );

		$order->set_staged( true );
		$order->stage_payment_complete( 'txn-1' );
		$order->stage_status( OrderStatus::CANCELLED );
		$order->set_staged( false );
		try {
			$order->save();
		} finally {
			remove_action( 'woocommerce_payment_complete', $count );
		}

		$this->assertSame( 1, $completed );
		$this->assertSame( 10, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/**
	 * @testdox The work of a stage method waits for the next save of its order, and a clone of the order does not run it.
	 */
	public function test_staged_work_waits_for_the_save_of_its_order(): void {
		$order     = $this->create_order( 'existing' );
		$completed = 0;
		$count     = static function () use ( &$completed ) {
			++$completed;
		};
		add_action( 'woocommerce_payment_complete', $count );

		$order->set_staged( true );
		$order->stage_payment_complete( 'txn-1' );
		$order->set_staged( false );

		( clone $order )->save();
		$this->assertSame( 0, $completed, 'A clone runs nothing.' );

		$order->save();
		$order->save();
		remove_action( 'woocommerce_payment_complete', $count );
		$this->assertSame( 1, $completed, 'The next save runs the work once.' );
	}

	/**
	 * @testdox On an order that counted its coupons, a coupon staged and removed in the same change is not counted, and removing the last two coupons gives both uses back and stores that the order no longer counts any.
	 */
	public function test_staged_coupon_removal_counts_only_saved_lines(): void {
		$order = $this->create_order( 'existing' );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$this->assertTrue( wc_get_order( $order->get_id() )->get_recorded_coupon_usage_counts(), 'The order counted its coupon.' );
		$extra = WC_Helper_Coupon::create_coupon( 'staged-extra' );
		$extra->set_usage_count( 1 );
		$extra->save();

		$order = wc_get_order( $order->get_id() );
		$order->set_staged( true );
		$order->stage_coupon( 'staged-extra' );
		$order->stage_coupon_removal( 'staged-extra' );
		$order->set_staged( false );
		$order->save();
		$this->assertSame( 1, ( new WC_Coupon( $extra->get_id() ) )->get_usage_count(), 'The coupon removed before the save keeps the use of another order, and gains none.' );

		$second = WC_Helper_Coupon::create_coupon( 'staged-second' );
		$order  = wc_get_order( $order->get_id() );
		$order->apply_coupon( 'staged-second' );
		$order->save();
		$this->assertSame( 1, ( new WC_Coupon( $second->get_id() ) )->get_usage_count(), 'The order counted its second coupon.' );

		$order = wc_get_order( $order->get_id() );
		$order->set_staged( true );
		$order->stage_coupon_removal( 'staged10' );
		$order->stage_coupon_removal( 'staged-second' );
		$order->set_staged( false );
		$order->save();
		$this->assertSame( 0, ( new WC_Coupon( 'staged10' ) )->get_usage_count(), 'The first removed coupon gives its use back.' );
		$this->assertSame( 0, ( new WC_Coupon( $second->get_id() ) )->get_usage_count(), 'The second removed coupon gives its use back.' );
		$this->assertFalse( wc_get_order( $order->get_id() )->get_recorded_coupon_usage_counts(), 'The stored order no longer counts coupons.' );
	}

	/**
	 * @testdox When a staged coupon release throws after giving the use back, the order is not written, and the next save releases the other coupon without giving the first use back again.
	 */
	public function test_staged_coupon_release_runs_once_when_it_throws(): void {
		$order = $this->create_order( 'existing' );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$first = new WC_Coupon( 'staged10' );
		$first->set_usage_count( 2 );
		$first->save();
		$second = WC_Helper_Coupon::create_coupon( 'staged-second' );
		$order  = wc_get_order( $order->get_id() );
		$order->apply_coupon( 'staged-second' );
		$order->save();
		$total = wc_get_order( $order->get_id() )->get_total();

		$order = wc_get_order( $order->get_id() );
		$order->set_staged( true );
		$order->stage_coupon_removal( 'staged10' );
		$order->stage_coupon_removal( 'staged-second' );
		$order->set_staged( false );

		$thrown = false;
		$throw  = static function () use ( &$thrown ) {
			if ( ! $thrown ) {
				$thrown = true;
				throw new Exception( 'Listener failed.' );
			}
		};
		add_action( 'woocommerce_decrease_coupon_usage_count', $throw );
		try {
			$order->save();
		} finally {
			remove_action( 'woocommerce_decrease_coupon_usage_count', $throw );
		}

		$stored = wc_get_order( $order->get_id() );
		$this->assertTrue( $thrown, 'The first release should have thrown.' );
		$this->assertSame( $total, $stored->get_total(), 'The failed save should not store the new total.' );
		$this->assertSame( 1, ( new WC_Coupon( $first->get_id() ) )->get_usage_count(), 'The first release should give this order\'s use back.' );
		$this->assertSame( 1, ( new WC_Coupon( $second->get_id() ) )->get_usage_count(), 'The second coupon should stay counted.' );

		$order->save();
		$stored = wc_get_order( $order->get_id() );
		$this->assertSame( array(), $stored->get_coupon_codes(), 'The next save should remove both lines.' );
		$this->assertSame( 1, ( new WC_Coupon( $first->get_id() ) )->get_usage_count(), 'The next save should keep the other order\'s use.' );
		$this->assertSame( 0, ( new WC_Coupon( $second->get_id() ) )->get_usage_count(), 'The next save should give the second use back.' );
		$this->assertFalse( $stored->get_recorded_coupon_usage_counts(), 'The next save should store that the order counts no coupon.' );
	}

	/**
	 * @testdox A staged coupon removal followed by a staged removal of every coupon line gives the coupon's use back.
	 */
	public function test_staged_coupon_removal_then_staged_bulk_removal_gives_the_use_back(): void {
		$order = $this->create_order( 'existing' );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		$order = wc_get_order( $order->get_id() );
		$order->set_staged( true );
		$order->stage_coupon_removal( 'staged10' );
		$order->stage_order_items_removal( 'coupon' );
		$order->set_staged( false );
		$order->save();

		$this->assertSame( 0, ( new WC_Coupon( 'staged10' ) )->get_usage_count(), 'The removed coupon should give its use back.' );
		$this->assertFalse( wc_get_order( $order->get_id() )->get_recorded_coupon_usage_counts(), 'The stored order should count no coupon.' );
	}

	/**
	 * @testdox A save from a status hook counts the coupon it staged before its own status hooks run.
	 */
	public function test_nested_save_counts_its_staged_coupon(): void {
		$order = $this->create_order( 'existing' );
		$extra = WC_Helper_Coupon::create_coupon( 'staged-nested' );
		$stage = static function ( $order_id, $hooked_order ) use ( &$stage ) {
			remove_action( 'woocommerce_order_status_processing', $stage, 10 );
			$hooked_order->set_staged( true );
			$hooked_order->stage_coupon( 'staged-nested' );
			$hooked_order->set_staged( false );
			$hooked_order->save();
		};
		add_action( 'woocommerce_order_status_processing', $stage, 10, 2 );

		$order->set_status( OrderStatus::PROCESSING );
		try {
			$order->save();
		} finally {
			remove_action( 'woocommerce_order_status_processing', $stage, 10 );
		}

		$this->assertSame( 1, ( new WC_Coupon( $extra->get_id() ) )->get_usage_count(), 'The nested save should count the coupon it staged.' );
	}

	/**
	 * @testdox A staged payment fires woocommerce_payment_complete after every status hook, also when a status hook saves the order again, as the new order email does.
	 */
	public function test_staged_payment_work_waits_for_every_status_hook(): void {
		$order  = $this->create_order( 'existing' );
		$events = array();
		$resave = static function ( $order_id, $hooked_order ) use ( &$events ) {
			$events[] = 'pending_to_processing';
			$hooked_order->save();
		};
		$change = static function () use ( &$events ) {
			$events[] = 'status_changed';
		};
		$paid   = static function () use ( &$events ) {
			$events[] = 'payment_complete';
		};
		add_action( 'woocommerce_order_status_pending_to_processing', $resave, 10, 2 );
		add_action( 'woocommerce_order_status_changed', $change );
		add_action( 'woocommerce_payment_complete', $paid );

		$order->set_staged( true );
		$order->stage_payment_complete( 'txn-1' );
		$order->set_staged( false );
		try {
			$order->save();
		} finally {
			remove_action( 'woocommerce_order_status_pending_to_processing', $resave, 10 );
			remove_action( 'woocommerce_order_status_changed', $change );
			remove_action( 'woocommerce_payment_complete', $paid );
		}

		$this->assertSame( array( 'pending_to_processing', 'status_changed', 'payment_complete' ), $events );
	}

	/**
	 * @testdox A staged product line is refused before it is added to the order when code listens on the deprecated woocommerce_order_add_product action.
	 */
	public function test_staged_product_refused_for_deprecated_listener_adds_no_line(): void {
		$order = $this->create_order( 'existing' );
		$count = count( $order->get_items() );
		add_action( 'woocommerce_order_add_product', '__return_null' );

		$order->set_staged( true );
		try {
			$order->stage_product_item( $this->products[1] );
			$this->fail( 'The staged product line was not refused.' );
		} catch ( WC_Data_Exception $e ) {
			$this->assertSame( StagedOrdersCompatibility::ERROR_CODE, $e->getErrorCode() );
		} finally {
			$order->set_staged( false );
			remove_action( 'woocommerce_order_add_product', '__return_null' );
		}

		$this->assertCount( $count, $order->get_items() );
	}

	/**
	 * @testdox A coupon staged, removed and staged again in one change is counted once, and a coupon staged together with a cancellation leaves the coupon's count unchanged.
	 *
	 * @testWith ["readd", 2]
	 *           ["cancel", 1]
	 *
	 * @param string $sequence The staged calls after the coupon is applied.
	 * @param int    $expected The coupon's use count after the save.
	 */
	public function test_staged_coupon_counted_like_apply_coupon( string $sequence, int $expected ): void {
		$order = $this->create_order( 'existing' );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$coupons = array();
		foreach ( array( 'staged-' . $sequence, 'staged-' . $sequence . '-2' ) as $code ) {
			$coupons[ $code ] = WC_Helper_Coupon::create_coupon( $code );
			$coupons[ $code ]->set_usage_count( 1 );
			$coupons[ $code ]->save();
		}

		$order = wc_get_order( $order->get_id() );
		$order->set_staged( true );
		$order->stage_coupon( 'staged-' . $sequence );
		if ( 'readd' === $sequence ) {
			$order->stage_coupon_removal( 'staged-' . $sequence );
			$order->stage_coupon( 'staged-' . $sequence );
		} else {
			$order->stage_coupon( 'staged-' . $sequence . '-2' );
			$order->stage_status( OrderStatus::CANCELLED );
		}
		$order->set_staged( false );
		$order->save();

		$this->assertSame( $expected, ( new WC_Coupon( $coupons[ 'staged-' . $sequence ]->get_id() ) )->get_usage_count() );
		$this->assertSame( 1, ( new WC_Coupon( $coupons[ 'staged-' . $sequence . '-2' ]->get_id() ) )->get_usage_count(), 'A coupon the change did not touch, or a second one it cancels, keeps its count.' );
	}

	/**
	 * @testdox A staged callback that throws during the save is logged, save() does not throw, and the work queued after it still runs.
	 */
	public function test_throwing_staged_callback_does_not_stop_the_save(): void {
		$order     = $this->create_order( 'existing' );
		$completed = 0;
		$count     = static function () use ( &$completed ) {
			++$completed;
		};
		$thrown    = false;
		$throw     = static function ( $note_id ) use ( &$thrown ) {
			if ( 'A staged note.' === get_comment( $note_id )->comment_content ) {
				$thrown = true;
				throw new Exception( 'Listener failed.' );
			}
		};
		add_action( 'woocommerce_order_note_added', $throw );
		add_action( 'woocommerce_payment_complete', $count );

		$order->set_staged( true );
		$order->stage_order_note( 'A staged note.' );
		$order->stage_payment_complete( 'txn-1' );
		$order->set_staged( false );
		try {
			$order->save();
		} finally {
			remove_action( 'woocommerce_order_note_added', $throw );
			remove_action( 'woocommerce_payment_complete', $count );
		}

		$this->assertTrue( $thrown, 'The staged note callback should have thrown.' );
		$this->assertSame( 1, $completed, 'The work queued after the throwing callback should run.' );
	}

	/**
	 * @testdox A staged coupon removal whose save is refused changes no coupon, and the next save gives the use back and stores that the order counts no coupon.
	 */
	public function test_staged_coupon_removal_waits_for_a_stored_save(): void {
		$order = $this->create_order( 'existing' );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$this->assertSame( 1, ( new WC_Coupon( 'staged10' ) )->get_usage_count(), 'The order counted its coupon.' );

		$order = wc_get_order( $order->get_id() );
		$order->set_staged( true );
		$order->stage_coupon_removal( 'staged10' );
		$order->set_staged( false );

		$refuse = static function () {
			throw new Exception( 'Refused.' );
		};
		add_action( 'woocommerce_before_order_object_save', $refuse );
		$order->save();
		remove_action( 'woocommerce_before_order_object_save', $refuse );
		$this->assertSame( 1, ( new WC_Coupon( 'staged10' ) )->get_usage_count(), 'A refused save should change no coupon.' );
		$this->assertContains( 'staged10', wc_get_order( $order->get_id() )->get_coupon_codes(), 'A refused save should keep the coupon line.' );

		$order->save();
		$stored = wc_get_order( $order->get_id() );
		$this->assertSame( 0, ( new WC_Coupon( 'staged10' ) )->get_usage_count(), 'The stored save should give the use back.' );
		$this->assertSame( array(), $stored->get_coupon_codes() );
		$this->assertFalse( $stored->get_recorded_coupon_usage_counts(), 'The stored order should count no coupon.' );
	}

	/**
	 * @testdox A staged payment leaves the order awaiting payment in the session and adds no note until the change is final, so a discarded change or a write that is rolled back keeps checkout on the order.
	 */
	public function test_staged_payment_clears_the_awaiting_order_only_with_the_save(): void {
		$order = $this->create_order( 'existing' );
		WC()->session->set( 'order_awaiting_payment', $order->get_id() );

		$order->stage_payment_complete( 'txn-1' );
		$this->assertSame( $order->get_id(), WC()->session->get( 'order_awaiting_payment' ), 'Staging should not clear the order awaiting payment, also on an order without the staged mark.' );

		$order->save();
		$this->assertFalse( WC()->session->get( 'order_awaiting_payment' ), 'The save should clear it.' );

		$order = $this->create_order( 'existing' );
		WC()->session->set( 'order_awaiting_payment', $order->get_id() );
		$order->set_staged( true );
		$order->stage_payment_complete( 'txn-2' );
		$order->set_staged( false );
		$notes = did_action( 'woocommerce_order_note_added' );
		$order->hold_save_work();
		$order->save();
		$order->release_save_work( false );
		$this->assertSame( $order->get_id(), WC()->session->get( 'order_awaiting_payment' ), 'A write that is rolled back should not clear it.' );
		$this->assertSame( $notes, did_action( 'woocommerce_order_note_added' ), 'A write that is rolled back should add no payment note.' );

		$order = $this->create_order( 'existing' );
		WC()->session->set( 'order_awaiting_payment', $order->get_id() );
		$order->set_staged( true );
		$order->stage_payment_complete( 'txn-3' );
		$order->set_staged( false );
		$notes = did_action( 'woocommerce_order_note_added' );
		$order->hold_save_work();
		$order->save();
		$this->assertSame( $notes, did_action( 'woocommerce_order_note_added' ), 'A held write should add no payment note before it is kept.' );
		$order->release_save_work( true );
		$this->assertFalse( WC()->session->get( 'order_awaiting_payment' ), 'A kept write should clear it.' );
		$this->assertCount( 1, array_filter( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), static fn( $note ) => 'Payment complete.' === $note->content ), 'A kept write should add the payment note once.' );
	}

	/**
	 * @testdox A staged order decides whether it needs processing from its own items, and leaves the cached answer of the stored order alone.
	 */
	public function test_staged_needs_processing_stays_out_of_the_cache(): void {
		$download = WC_Helper_Product::create_simple_product();
		$download->set_virtual( true );
		$download->set_downloadable( true );
		$download->save();
		$order = wc_create_order();
		$order->add_product( $download );
		$order->save();
		$this->assertFalse( wc_get_order( $order->get_id() )->needs_processing(), 'The stored order holds only a virtual download.' );

		$order->set_staged( true );
		$order->stage_product_item( WC_Helper_Product::create_simple_product() );
		$this->assertTrue( $order->needs_processing(), 'The staged order needs processing for its physical line.' );
		$order->set_staged( false );

		$this->assertFalse( wc_get_order( $order->get_id() )->needs_processing(), 'A discarded change leaves the stored answer.' );
	}

	/**
	 * @testdox Staged totals change an existing tax line only in memory, and the save of the order stores it.
	 */
	public function test_staged_totals_store_an_existing_tax_line_only_with_the_save(): void {
		$order = $this->create_order( 'existing' );
		$order->calculate_totals();
		$stored_tax = static fn() => array_sum( array_map( static fn( $tax ) => (float) $tax->get_tax_total(), wc_get_order( $order->get_id() )->get_taxes() ) );
		$before     = $stored_tax();
		$this->assertGreaterThan( 0, $before );
		foreach ( $order->get_items() as $item ) {
			$item->set_total( 2 * (float) $item->get_total() );
		}

		$order->set_staged( true );
		$order->stage_totals();
		$order->set_staged( false );
		$this->assertSame( $before, $stored_tax(), 'A staged change should not write the tax line.' );

		$order->save();
		$this->assertGreaterThan( $before, $stored_tax(), 'The save should write the tax line.' );
	}

	/**
	 * @testdox A refund cannot be marked as staged, because its items could not fire the staged hooks.
	 */
	public function test_refund_cannot_be_marked_staged(): void {
		$refund = new WC_Order_Refund();
		$refund->set_staged( true );

		$this->assertFalse( $refund->is_staged() );
	}

	/**
	 * @testdox A clone of an order that an order ability holds fires its own status hooks when it is saved.
	 */
	public function test_clone_of_a_held_order_is_not_held(): void {
		$order = $this->create_order( 'existing' );
		$order->hold_save_work();
		$clone   = clone $order;
		$changed = did_action( 'woocommerce_order_status_changed' );

		$clone->set_status( OrderStatus::ON_HOLD );
		$clone->save();
		$order->release_save_work( false );

		$this->assertSame( $changed + 1, did_action( 'woocommerce_order_status_changed' ) );
	}

	/**
	 * @testdox An order type without a status transition runs the work of stage methods once, at the end of its save.
	 */
	public function test_refund_runs_deferred_work_once_after_its_save(): void {
		$order  = $this->create_order( 'existing' );
		$refund = new WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( 1 );
		$ran   = array();
		$defer = Closure::bind(
			function ( callable $callback ) {
				$this->defer_until_saved( $callback );
			},
			$refund,
			WC_Order_Refund::class
		);
		$defer(
			static function () use ( $refund, &$ran ) {
				$ran[] = $refund->get_id();
			}
		);

		$this->assertSame( array(), $ran );
		$refund->save();
		$refund->save();

		$this->assertSame( array( $refund->get_id() ), $ran );
		$this->assertGreaterThan( 0, $refund->get_id() );
	}

	/**
	 * @testdox A direct stage call is refused when the class overrides the saving method and not the stage method.
	 */
	public function test_unadopted_override_is_refused(): void {
		$order = new WC_Data_Staged_Actions_Test_Order();

		$this->expectException( WC_Data_Exception::class );
		$this->expectExceptionMessage( 'Nothing was changed. The class WC_Data_Staged_Actions_Test_Order overrides calculate_totals() and needs to override stage_totals() too. The store owner can make this change in WP Admin instead.' );

		$order->stage_recalculated_coupons();
	}

	/**
	 * Hook names that WooCommerce fires only when a listener exists (has_action() or has_filter() with a literal name).
	 *
	 * @return string[]
	 */
	private static function guarded_hook_names(): array {
		static $names = null;
		if ( null === $names ) {
			$names = array();
			$root  = dirname( __DIR__, 4 );
			foreach ( array( 'includes', 'src' ) as $dir ) {
				foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/$dir", FilesystemIterator::SKIP_DOTS ) ) as $file ) {
					if ( 'php' === $file->getExtension() && preg_match_all( "/has_(?:action|filter)\\(\\s*'(?<hook>[a-z0-9_]+)'/", (string) file_get_contents( $file->getPathname() ), $m ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
						// Only a single-quoted, lowercase name right after the opening parenthesis: a variable or a double-quoted name is not found.
						$names = array_merge( $names, $m['hook'] );
					}
				}
			}
			$names = array_values( array_diff( array_unique( $names ), array( 'woocommerce_order_add_product' ) ) );
		}
		return $names;
	}

	/**
	 * Add a listener that accepts every argument to each hook that fires only when a listener exists.
	 */
	private static function add_guard_listeners(): void {
		foreach ( self::guarded_hook_names() as $name ) {
			add_filter( $name, array( self::class, 'pass_through' ), 10, 99 );
		}
	}

	/**
	 * Remove the listeners of add_guard_listeners().
	 */
	private static function remove_guard_listeners(): void {
		foreach ( self::guarded_hook_names() as $name ) {
			remove_filter( $name, array( self::class, 'pass_through' ), 10 );
		}
	}

	/**
	 * A listener that changes nothing.
	 *
	 * @param mixed $value First argument.
	 * @return mixed
	 */
	public static function pass_through( $value = null ) {
		return $value;
	}

	/**
	 * Whether the object is marked, read without firing a hook.
	 *
	 * @param mixed $data_object Object.
	 * @return bool
	 */
	private static function is_marked( $data_object ): bool {
		return $data_object instanceof WC_Abstract_Order && $data_object->is_staged();
	}

	/**
	 * Run a row with a spy on all hooks. For each hook fired while an order is marked, record where it fires, and
	 * whether each boundary puts it inside.
	 *
	 * Owner boundary ("inside"): the method that fires the hook runs on the marked order, or on one of its items. An
	 * item is the order's when it links to it, or when its order ID is the order's ID (items being read).
	 * Old boundary ("inside_old"): the call is in a WooCommerce file, and the caller object or an argument is the
	 * order, a linked item, the order ID or an item ID.
	 *
	 * @param string $method Stage method.
	 * @param string $state  Order state.
	 * @return array<string, array> Keyed by hook and call site.
	 */
	private function record( string $method, string $state ): array {
		$order      = $this->create_order( $state );
		$hooks      = array();
		$plugin_dir = wp_normalize_path( dirname( __DIR__, 4 ) ) . '/';
		$busy       = false;
		$current    = null;
		$fire_fns   = array( 'do_action', 'do_action_ref_array', 'apply_filters', 'apply_filters_ref_array' );
		$getters    = array( 'WC_Data::get_prop', 'WC_Data::get_meta', 'WC_Order::get_address_prop' );
		$spy        = static function ( string $hook, ...$args ) use ( &$hooks, &$busy, &$current, $plugin_dir, $fire_fns, $getters ) {
			if ( $busy ) {
				return;
			}
			$busy   = true;
			$frames = debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT, 14 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- The caller tells how the hook was fired.
			foreach ( $frames as $index => $frame ) {
				if ( ! in_array( $frame['function'], $fire_fns, true ) ) {
					continue;
				}
				$type    = 0 === strpos( $frame['function'], 'do_action' ) ? 'action' : 'filter';
				$caller  = $frames[ $index + 1 ] ?? array();
				$wrapped = 'do_staged_action' === ( $caller['function'] ?? '' );
				$method  = $wrapped ? ( $frames[ $index + 2 ] ?? array() ) : $caller;
				$site_fr = $wrapped ? ( $frames[ $index + 1 ] ?? array() ) : $frame;
				$object  = $method['object'] ?? null;
				$args    = '_ref_array' === substr( $frame['function'], -10 ) ? (array) ( $args[0] ?? array() ) : $args;

				// The order that is marked now: the caller object, the order of a linked item, or one of the arguments.
				if ( null !== $current && ! self::is_marked( $current ) ) {
					$current = null;
				}
				foreach ( array_merge( array( $object ), $args ) as $value ) {
					if ( $value instanceof WC_Abstract_Order && self::is_marked( $value ) ) {
						$current = $value;
					} elseif ( $value instanceof WC_Order_Item && self::item_order( $value ) && self::is_marked( self::item_order( $value ) ) ) {
						$current = self::item_order( $value );
					}
				}
				if ( null === $current ) {
					break;
				}

				$file     = wp_normalize_path( $site_fr['file'] ?? '' );
				$site     = str_replace( $plugin_dir, '', $file ) . ':' . ( $site_fr['line'] ?? 0 );
				$linked   = $object instanceof WC_Order_Item && self::item_order( $object ) === $current;
				$unlinked = $object instanceof WC_Order_Item && ! $linked && $current->get_id() > 0 && (int) $object->get_order_id( 'edit' ) === $current->get_id();
				$inside   = $object === $current || $linked || $unlinked;
				$in_wc    = 0 === strpos( $file, $plugin_dir );
				$old      = $in_wc && self::is_about( $current, $object, $args );
				$fn       = ( $method['class'] ?? '' ) . '::' . ( $method['function'] ?? '' );
				$getter   = in_array( $fn, $getters, true );
				$key      = "$hook $site";
				$entry    = $hooks[ $key ] ?? array(
					'hook'           => $hook,
					'type'           => $type,
					'site'           => $site,
					'function'       => $fn,
					'object'         => is_object( $object ) ? get_class( $object ) : null,
					'inside'         => false,
					'inside_old'     => false,
					'wrapped'        => false,
					'getter'         => $getter,
					'marked'         => false,
					'unlinked'       => false,
					'old_name_fired' => false,
					'fired'          => 0,
				);
				++$entry['fired'];
				$entry['inside']     = $entry['inside'] || $inside;
				$entry['inside_old'] = $entry['inside_old'] || $old;
				$entry['unlinked']   = $entry['unlinked'] || $unlinked;
				if ( $wrapped ) {
					$entry['wrapped'] = true;
					if ( 'woocommerce_staged_' . substr( (string) ( $caller['args'][0] ?? '' ), strlen( 'woocommerce_' ) ) === $hook ) {
						$entry['marked'] = true;
					} elseif ( ! $unlinked && $inside ) {
						$entry['old_name_fired'] = true;
					}
				}
				$hooks[ $key ] = $entry;
				break;
			}
			$busy = false;
		};

		self::add_guard_listeners();
		add_action( 'all', $spy );
		try {
			$this->call( $order, $method, true );
		} finally {
			remove_action( 'all', $spy );
			self::remove_guard_listeners();
			$order->set_staged( false );
		}
		// The guard listeners make deprecated hooks fire. That is expected here.
		$this->caught_deprecated = array();

		ksort( $hooks );
		return $hooks;
	}

	/**
	 * Whether an action is about the staged order: the code that fires it runs on the order or one of its items, or
	 * one of its arguments is the order, one of its items, the order ID or an item ID.
	 *
	 * @param WC_Abstract_Order $order  Staged order.
	 * @param object|null       $caller Object whose method called do_action(), or null for a function or a static method.
	 * @param array             $args   Action arguments.
	 * @return bool
	 */
	private static function is_about( WC_Abstract_Order $order, $caller, array $args ): bool {
		foreach ( array_merge( array( $caller ), $args ) as $value ) {
			if ( $value === $order || ( $value instanceof WC_Order_Item && self::item_order( $value ) === $order ) ) {
				return true;
			}
			if ( is_int( $value ) && $value > 0 && ( $value === $order->get_id() || self::is_item_id( $order, $value ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The order instance an item links to, read without loading anything.
	 *
	 * @param WC_Order_Item $item Item.
	 * @return WC_Abstract_Order|null
	 */
	private static function item_order( WC_Order_Item $item ) {
		$property = new ReflectionProperty( WC_Order_Item::class, 'order' );
		$property->setAccessible( true );
		$reference = $property->getValue( $item );
		return $reference ? $reference->get() : null;
	}

	/**
	 * Whether an ID is the ID of an item that the order holds in memory, read without loading anything.
	 *
	 * @param WC_Abstract_Order $order Order.
	 * @param int               $id    ID.
	 * @return bool
	 */
	private static function is_item_id( WC_Abstract_Order $order, int $id ): bool {
		$property = new ReflectionProperty( WC_Abstract_Order::class, 'items' );
		$property->setAccessible( true );
		foreach ( $property->getValue( $order ) as $items ) {
			foreach ( (array) $items as $item ) {
				if ( $item instanceof WC_Order_Item && $item->get_id() === $id ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Call the stage method of a row on the marked order.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $method Stage method.
	 * @param bool     $mark   Whether to mark the order before a stage method.
	 */
	private function call( WC_Order $order, string $method, bool $mark = false ): void {
		if ( 'stage_totals_cogs' === $method ) {
			update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'yes' );
		}
		if ( 'stage_payment_complete_invalid_status' === $method ) {
			$order->set_status( OrderStatus::COMPLETED );
		}
		$order->set_staged( $mark );
		switch ( $method ) {
			case 'stage_status':
				$order->stage_status( OrderStatus::PROCESSING, 'Staged', true );
				break;
			case 'stage_product_item':
				$order->stage_product_item( $this->products[1], 2, array( 'order' => $order ) );
				break;
			case 'stage_payment_complete':
			case 'stage_payment_complete_invalid_status':
				$order->stage_payment_complete( 'txn' );
				break;
			case 'stage_totals_cogs':
				$order->stage_totals();
				break;
			default:
				$order->$method();
		}
	}


	/**
	 * Append a row's recorded hooks to a JSON lines file when STAGED_HOOKS_LOG is set, for the spike report.
	 *
	 * @param string $method Stage method.
	 * @param string $state  Order state.
	 * @param array  $hooks  Recorded hooks.
	 */
	private static function log_row( string $method, string $state, array $hooks ): void {
		$file = getenv( 'STAGED_HOOKS_LOG' );
		if ( $file ) {
			$hooks = array_values( $hooks );
			file_put_contents( $file, wp_json_encode( compact( 'method', 'state', 'hooks' ) ) . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * Create an order with taxes on: a product line, a shipping line, a positive and a negative fee and a coupon.
	 * A new order has the lines in memory and no ID.
	 *
	 * @param string $state new, existing, or split for an existing order with a line priced including tax.
	 * @return WC_Order
	 */
	private function create_order( string $state ): WC_Order {
		if ( empty( $this->products ) ) {
			update_option( 'woocommerce_calc_taxes', 'yes' );
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate'          => '10.0000',
					'tax_rate_name'     => 'Tax',
					'tax_rate_shipping' => '1',
				)
			);
			$this->products = array( WC_Helper_Product::create_simple_product(), WC_Helper_Product::create_simple_product() );
			WC_Helper_Coupon::create_coupon(
				'staged10',
				array(
					'discount_type' => 'percent',
					'coupon_amount' => '10',
				)
			);
		}

		// needs_processing() caches its answer for a new order under the key of ID 0.
		wp_cache_delete( 'order-needs-processing-0', 'orders' );
		$order = new WC_Order();
		$order->set_billing_country( 'US' );
		$line = new WC_Order_Item_Product();
		$line->set_props(
			array(
				'product'  => $this->products[0],
				'quantity' => 1,
				'subtotal' => 10,
				'total'    => 10,
			)
		);
		$order->add_item( $line );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_props(
			array(
				'method_title' => 'Flat',
				'method_id'    => 'flat_rate',
				'total'        => '5',
			)
		);
		$order->add_item( $shipping );
		foreach ( array( '2', '-1' ) as $total ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_props(
				array(
					'name'       => 'Fee ' . $total,
					'total'      => $total,
					'tax_status' => 'taxable',
				)
			);
			$order->add_item( $fee );
		}
		$coupon = new WC_Order_Item_Coupon();
		$coupon->set_props(
			array(
				'code'     => 'staged10',
				'discount' => 1,
			)
		);
		$order->add_item( $coupon );

		if ( 'existing' === $state || 'split' === $state ) {
			$order->save();
			$order = wc_get_order( $order->get_id() );
		}

		// A second line priced including tax from its product, which the tax calculation splits from that price.
		if ( 'split' === $state ) {
			update_option( 'woocommerce_prices_include_tax', 'yes' );
			$order->set_prices_include_tax( true );
			$order->add_product( $this->products[1], 1, array( 'order' => $order ) );
			$order->calculate_totals( true );
			$order = wc_get_order( $order->get_id() );
			$this->assertNotEmpty( array_filter( $order->get_items(), static fn( $item ) => $item->meta_exists( EnteredLinePrice::META_KEY ) ), 'The order has a split line.' );
		}

		return $order;
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test helper used only by this test.
/**
 * An order class that overrides calculate_totals() and not stage_totals().
 */
class WC_Data_Staged_Actions_Test_Order extends WC_Order {
	/**
	 * Override without a stage twin.
	 *
	 * @param bool $and_taxes Calc taxes if true.
	 * @return float
	 */
	public function calculate_totals( $and_taxes = true ) { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- The test needs a subclass that overrides calculate_totals().
		return parent::calculate_totals( $and_taxes );
	}
}
