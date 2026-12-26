<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Admin\Notes\Note;
use Automattic\WooCommerce\Caches\ProductCountCache;
use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\RestApi\UnitTests\LoggerSpyTrait;

/**
 * Class WC_Install_Test.
 */
class WC_Install_Test extends \WC_Unit_Test_Case {
	use LoggerSpyTrait;

	/**
	 * Test if verify base table can detect missing tables and clear the stored missing table list.
	 *
	 * @ddlInTransaction WC_Install creates, verifies and re-keys the tables under test.
	 */
	public function test_verify_base_tables_stores_and_removes_missing_tables() {
		global $wpdb;

		// Remove drop filter because we do want to drop temp table if it exists.
		// This filter was added to only allow dropping temporary tables which will then be rollbacked after the test.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$original_table_name = "{$wpdb->prefix}wc_tax_rate_classes";
		$changed_table_name  = "{$wpdb->prefix}wc_tax_rate_classes_2";
		$clear_query         = 'DROP TABLE IF EXISTS %s;';
		$rename_table_query  = 'RENAME TABLE %s to %s;';

		// Workaround to call a private function.
		$schema = function () {
			return static::get_schema();
		};

		// Rename a base table to simulate it as non-existing.
		dbDelta( $schema->call( new \WC_Install() ) ); // Restore correct state.
		$wpdb->query( sprintf( $clear_query, $changed_table_name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( sprintf( $rename_table_query, $original_table_name, $changed_table_name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$missing_tables = \WC_Install::verify_base_tables();

		$wpdb->query( sprintf( $rename_table_query, $changed_table_name, $original_table_name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->assertContains( $original_table_name, $missing_tables );
		$this->assertContains( $original_table_name, get_option( 'woocommerce_schema_missing_tables', array() ) );

		// Ideally, no missing table anymore because we have switched back table name.
		$missing_tables = \WC_Install::verify_base_tables();

		$this->assertNotContains( $original_table_name, $missing_tables );
		$this->assertSame( array(), get_option( 'woocommerce_schema_missing_tables', array() ) );
	}


	/**
	 * Test if verify base table can fix the table as well.
	 *
	 * @ddlInTransaction WC_Install creates, verifies and re-keys the tables under test.
	 */
	public function test_verify_base_tables_fix_tables() {
		global $wpdb;

		// Remove drop filter because we do want to drop temp table if it exists.
		// This filter was added to only allow dropping temporary tables which will then be rollbacked after the test.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$original_table_name = "{$wpdb->prefix}wc_tax_rate_classes";
		$changed_table_name  = "{$wpdb->prefix}wc_tax_rate_classes_2";
		$clear_query         = 'DROP TABLE IF EXISTS %s;';
		$rename_table_query  = 'RENAME TABLE %s to %s;';

		// Workaround to call a private function.
		$schema = function () {
			return static::get_schema();
		};

		// Rename a base table to simulate it as non-existing.
		dbDelta( $schema->call( new \WC_Install() ) ); // Restore correct state.
		$wpdb->query( sprintf( $clear_query, $changed_table_name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( sprintf( $rename_table_query, $original_table_name, $changed_table_name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$missing_tables = \WC_Install::verify_base_tables( true, true );

		$wpdb->query( sprintf( $clear_query, $original_table_name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( sprintf( $rename_table_query, $changed_table_name, $original_table_name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		// Ideally, no missing table because verify base tables created the table as well.
		$this->assertNotContains( $original_table_name, $missing_tables );
		$this->assertSame( array(), get_option( 'woocommerce_schema_missing_tables', array() ) );
	}

	/**
	 * Test that premium support link is shown only when wccom is connected.
	 */
	public function test_plugin_row_meta() {
		// Simulate connection break.
		delete_option( 'woocommerce_helper_data' );
		$plugin_row_data = \WC_Install::plugin_row_meta( array(), WC_PLUGIN_BASENAME );

		$this->assertNotContains( 'premium_support', array_keys( $plugin_row_data ) );

		update_option( 'woocommerce_helper_data', array( 'auth' => 'random token' ) );
		$plugin_row_data = \WC_Install::plugin_row_meta( array(), WC_PLUGIN_BASENAME );
		$this->assertContains( 'premium_support', array_keys( $plugin_row_data ) );
	}

	/**
	 * Test that dbDelta is a noop on an installed site.
	 */
	public function test_dbDelta_is_a_noop() {
		$db_delta_result = WC_Install::create_tables();
		$this->assertEmpty( $db_delta_result );
	}

	/**
	 * dbDelta cannot change a primary key, so wc_order_tax_lookup is re-keyed by a guarded ALTER in
	 * create_tables(). The rows a store carries into it have to survive, and since create_tables()
	 * runs again on every update, the second pass has to leave everything alone.
	 *
	 * @testdox create_tables() re-keys the tax lookup by tax order item, keeps its rows, and runs once.
	 *
	 * @ddlInTransaction WC_Install creates, verifies and re-keys the tables under test.
	 */
	public function test_create_tables_rekeys_the_order_tax_lookup_by_tax_order_item(): void {
		global $wpdb;

		// The lookup tables are real rather than temporary, so let this test alter them.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$table = "{$wpdb->prefix}wc_order_tax_lookup";
		$key   = function () use ( $wpdb, $table ) {
			return $wpdb->get_var( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY' AND Column_name = 'order_item_id'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		$rows  = function () use ( $wpdb, $table ) {
			return $wpdb->get_results( "SELECT * FROM `{$table}` WHERE order_id = 4242", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};

		// Put the table back in the shape it held before it was keyed by tax order item.
		$wpdb->query( "ALTER TABLE `{$table}` DROP PRIMARY KEY, DROP COLUMN order_item_id, ADD PRIMARY KEY (order_id, tax_rate_id)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->insert(
			$table,
			array(
				'order_id'     => 4242,
				'tax_rate_id'  => 7,
				'date_created' => '2023-02-10 10:00:00',
				'total_tax'    => 6.0,
			)
		);

		$this->assertEmpty( $key(), 'The table should start out on the released key.' );

		WC_Install::create_tables();

		$this->assertNotEmpty( $key(), 'The primary key should gain the tax order item column.' );
		$this->assertCount( 1, $rows(), 'The rows a store carried into the re-key should survive it.' );
		$this->assertSame( 0, (int) $rows()[0]['order_item_id'], 'Rows that predate the column should land on its default and keep reporting on their rate id alone.' );

		$before = $rows();
		WC_Install::create_tables();

		$this->assertNotEmpty( $key(), 'The second pass should leave the key alone.' );
		$this->assertSame( $before, $rows(), 'The second pass should leave the rows alone.' );

		$wpdb->delete( $table, array( 'order_id' => 4242 ), array( '%d' ) );
		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * The reports read a table the re-key never reached the way they always did, so nothing else
	 * says the store missed the fix.
	 *
	 * @testdox create_tables() logs a tax lookup re-key that did not land.
	 *
	 * @ddlInTransaction WC_Install creates, verifies and re-keys the tables under test.
	 */
	public function test_create_tables_logs_a_failed_order_tax_lookup_rekey(): void {
		global $wpdb;

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$table = "{$wpdb->prefix}wc_order_tax_lookup";

		// Put the table back in the shape it held before it was keyed by tax order item.
		$wpdb->query( "ALTER TABLE `{$table}` DROP PRIMARY KEY, DROP COLUMN order_item_id, ADD PRIMARY KEY (order_id, tax_rate_id)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Fail every ALTER against the table, the way a server that refuses the statement would.
		$break_alter = function ( $query ) use ( $table ) {
			if ( 0 === strpos( $query, "ALTER TABLE {$table} " ) ) {
				return "ALTER TABLE `{$table}_missing` ADD COLUMN broken bigint";
			}

			return $query;
		};
		add_filter( 'query', $break_alter );

		$suppress = $wpdb->suppress_errors( true );
		WC_Install::create_tables();
		$wpdb->suppress_errors( $suppress );

		remove_filter( 'query', $break_alter );

		$this->assertLogged( 'error', 'wc_order_tax_lookup', array( 'source' => 'wc-order-tax-lookup-migration' ) );

		// Put the key right again for the tests that follow.
		WC_Install::create_tables();

		$this->assertNotEmpty(
			$wpdb->get_var( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY' AND Column_name = 'order_item_id'" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'The re-key should land again once the server accepts the ALTER.'
		);

		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Test that delete_obsolete_notes deletes notes.
	 */
	public function test_delete_obsolete_notes_deletes_notes() {
		$data_store = \WC_Data_Store::load( 'admin-note' );

		$note_name = 'wc-admin-welcome-note';

		$note = new Note();
		$note->set_name( $note_name );
		$note->set_status( Note::E_WC_ADMIN_NOTE_UNACTIONED );
		$note->add_action( 'test-action', 'Primary Action', 'https://example.com', Note::E_WC_ADMIN_NOTE_UNACTIONED, true );
		$note->add_action( 'test-action-2', 'Action 2', 'https://example.com' );
		$data_store->create( $note );

		$this->assertEquals( 1, count( $data_store->get_notes_with_name( $note_name ) ) );

		WC_Install::delete_obsolete_notes();

		$this->assertEmpty( $data_store->get_notes_with_name( $note_name ) );
	}

	/**
	 * Test that delete_obsolete_notes doesn't delete other notes.
	 */
	public function test_delete_obsolete_notes_deletes_only_selected_notes() {
		$data_store = \WC_Data_Store::load( 'admin-note' );

		$note_name = 'wc-admin-welcome-note';

		$note = new Note();
		$note->set_name( $note_name );
		$note->set_status( Note::E_WC_ADMIN_NOTE_UNACTIONED );
		$note->add_action( 'test-action', 'Primary Action', 'https://example.com', Note::E_WC_ADMIN_NOTE_UNACTIONED, true );
		$note->add_action( 'test-action-2', 'Action 2', 'https://example.com' );
		$data_store->create( $note );

		$note_name_2 = 'wc-admin-welcome-note-from-the-queen';

		$note_2 = new Note();
		$note_2->set_name( $note_name_2 );
		$note_2->set_status( Note::E_WC_ADMIN_NOTE_UNACTIONED );
		$note_2->add_action( 'test-action', 'Primary Action', 'https://example.com', Note::E_WC_ADMIN_NOTE_UNACTIONED, true );
		$note_2->add_action( 'test-action-2', 'Action 2', 'https://example.com' );
		$data_store->create( $note_2 );

		$this->assertEquals( '2', $data_store->get_notes_count( array( Note::E_WC_ADMIN_NOTE_INFORMATIONAL ), array() ) );

		WC_Install::delete_obsolete_notes();

		$this->assertEmpty( $data_store->get_notes_with_name( $note_name ) );
		$this->assertEquals( '1', $data_store->get_notes_count( array( Note::E_WC_ADMIN_NOTE_INFORMATIONAL ), array() ) );

		$data_store->delete( $note_2 );
	}

	/**
	 * Test that maybe_set_store_id only sets an ID when it isn't already present.
	 */
	public function test_maybe_set_store_id() {

		// simulate a store ID not being set.
		delete_option( \WC_Install::STORE_ID_OPTION );
		\WC_Install::maybe_set_store_id();
		$store_id = get_option( \WC_Install::STORE_ID_OPTION );
		// uuid4 is 36 characters long.
		$this->assertSame( 36, strlen( $store_id ) );

		// simulate a store ID already being set.
		\WC_Install::maybe_set_store_id();
		$existing_store_id = get_option( \WC_Install::STORE_ID_OPTION );
		$this->assertSame( $store_id, $existing_store_id );
	}

	/**
	 * Documents the expected behavior of `WC_Install::is_new_install()`, and describes certain characteristics such as
	 * a lazy approach to invoking post counts.
	 *
	 * @return void
	 */
	public function test_is_new_install(): void {
		// Determining if we are in a new install is based on the following factors.
		$version         = false;
		$shop_id         = null;
		$post_count      = 0;
		$counted_posts   = false;
		$coming_soon     = 'yes';
		$completed_lists = array();

		$supply_version = function () use ( &$version ) {
			return $version;
		};

		$supply_shop_id = function () use ( &$shop_id ) {
			return $shop_id;
		};

		$supply_post_count = function () use ( &$post_count, &$counted_posts ) {
			$counted_posts = true;
			return (object) array( ProductStatus::PUBLISH => $post_count );
		};

		$supply_coming_soon = function () use ( &$coming_soon ) {
			return $coming_soon;
		};

		$supply_completed_lists = function () use ( &$completed_lists ) {
			return $completed_lists;
		};

		// Make it straightforward to test different values for our key variables.
		add_filter( 'option_woocommerce_version', $supply_version );
		add_filter( 'woocommerce_get_shop_page_id', $supply_shop_id );
		add_filter( 'wp_count_posts', $supply_post_count );
		add_filter( 'pre_option_woocommerce_coming_soon', $supply_coming_soon );
		add_filter( 'pre_option_woocommerce_task_list_completed_lists', $supply_completed_lists );

		$this->assertTrue( WC_Install::is_new_install(), 'We are in a new install if the WC version is null.' );

		$shop_id = 1;
		$this->assertTrue( WC_Install::is_new_install(), 'We are in a new install if the WC version is null (even if the shop ID is set).' );

		$post_count = 1;
		$this->assertTrue( WC_Install::is_new_install(), 'We are in a new install if the WC version is null (even if the shop ID is set and we have one or more products).' );

		$version     = '9.0.0';
		$coming_soon = 'no';
		$this->assertFalse( WC_Install::is_new_install(), 'We are not in a new install if the store is live (coming soon is disabled).' );

		$coming_soon     = 'yes';
		$completed_lists = array( 'setup' );
		$this->assertFalse( WC_Install::is_new_install(), 'We are not in a new install if onboarding has been completed.' );

		$completed_lists = array();
		$this->assertFalse( WC_Install::is_new_install(), 'We are not in a new install if the WC version is set, we have a shop ID and we have one or more products.' );

		$shop_id = null;
		$this->assertFalse( WC_Install::is_new_install(), 'We are not in a new install if the WC version is set and we have one or more products (even if the shop ID is not set).' );

		$post_count = 0;
		( new ProductCountCache() )->flush( 'product' );
		$this->assertTrue( WC_Install::is_new_install(), 'We are in a new install if the WC version is set but the shop ID is not set and we do not have any products.' );

		$counted_posts = false;
		$version       = '9.0.0';
		$shop_id       = 10;
		WC_Install::is_new_install();
		$this->assertFalse( $counted_posts, 'For established stores (version and shop ID both set), we do not need to count the number of existing products.' );
	}

	/**
	 * Tests that database updates are scheduled automatically (or not) depending on whether auto-updates are enabled.
	 *
	 * @testWith [true]
	 *           [false]
	 *           [null]
	 *
	 * @since 9.9.0
	 *
	 * @param bool|null $auto_update Whether to enable auto-updates (TRUE) or not. NULL means use the defaults.
	 */
	public function test_db_auto_updates( ?bool $auto_update = null ): void {
		$update_versions = array_keys( WC_Install::get_db_update_callbacks() );
		$from_version    = $update_versions[ count( $update_versions ) - 2 ];
		$maybe_update_db = function () {
			static::maybe_update_db_version();
		};

		if ( ! is_null( $auto_update ) ) {
			add_filter( 'woocommerce_enable_auto_update_db', fn() => $auto_update );
		}

		update_option( 'woocommerce_db_version', $from_version );
		$maybe_update_db->call( new WC_Install() );

		// Did we schedule anything automatically?
		$update_scheduled = ! is_null( WC()->queue()->get_next( 'woocommerce_run_update_callback', null, 'woocommerce-db-updates' ) );

		if ( $auto_update || is_null( $auto_update ) ) {
			$this->assertTrue( $update_scheduled );
		} else {
			$this->assertFalse( $update_scheduled );
		}
	}

	/**
	 * @testdox Cron schedule labels are not translated before after_setup_theme and init, but are translated afterwards.
	 */
	public function test_cron_schedules_are_not_translated_before_init(): void {
		global $wp_actions, $l10n;

		$translate = fn( $translation ) => 'translated:' . $translation;
		add_filter( 'gettext', $translate );

		$original_init_count  = $wp_actions['init'] ?? null;
		$original_setup_count = $wp_actions['after_setup_theme'] ?? null;
		$original_l10n        = $l10n['woocommerce'] ?? null;
		unset( $wp_actions['init'], $wp_actions['after_setup_theme'], $l10n['woocommerce'] );

		try {
			$early = WC_Install::cron_schedules( array() );

			// After `after_setup_theme` but before `init`, translations are safe to load.
			$wp_actions['after_setup_theme'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate the hook having fired.

			$setup = WC_Install::cron_schedules( array() );
			unset( $wp_actions['after_setup_theme'] );

			// Before both hooks, but with the text domain already loaded, translations are also safe.
			$l10n['woocommerce'] = new Translations(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate a loaded text domain.

			$loaded = WC_Install::cron_schedules( array() );
		} finally {
			if ( null !== $original_init_count ) {
				$wp_actions['init'] = $original_init_count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the init action count after simulating a pre-init call.
			}
			if ( null !== $original_setup_count ) {
				$wp_actions['after_setup_theme'] = $original_setup_count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the action count.
			}
			if ( null !== $original_l10n ) {
				$l10n['woocommerce'] = $original_l10n; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the loaded text domain.
			} else {
				unset( $l10n['woocommerce'] );
			}
		}

		$late = WC_Install::cron_schedules( array() );
		remove_filter( 'gettext', $translate );

		$this->assertSame( 'translated:Monthly', $setup['monthly']['display'] );
		$this->assertSame( 'translated:Every 15 Days', $setup['fifteendays']['display'] );

		$this->assertSame( 'translated:Monthly', $loaded['monthly']['display'] );
		$this->assertSame( 'translated:Every 15 Days', $loaded['fifteendays']['display'] );

		$this->assertSame( 'Monthly', $early['monthly']['display'] );
		$this->assertSame( 'Every 15 Days', $early['fifteendays']['display'] );
		$this->assertSame( MONTH_IN_SECONDS, $early['monthly']['interval'] );
		$this->assertSame( 15 * DAY_IN_SECONDS, $early['fifteendays']['interval'] );

		$this->assertSame( 'translated:Monthly', $late['monthly']['display'] );
		$this->assertSame( 'translated:Every 15 Days', $late['fifteendays']['display'] );
	}

	/**
	 * @testdox The scheduled DB version action does not lower a newer stored database version.
	 */
	public function test_db_version_action_does_not_lower_newer_version(): void {
		update_option( 'woocommerce_db_version', '11.4.0' );

		do_action( 'woocommerce_update_db_to_current_version', '11.1.0-1' );

		$this->assertSame( '11.4.0', get_option( 'woocommerce_db_version' ), 'An action queued by an earlier upgrade must not roll the database version back.' );
	}

	/**
	 * @testdox The scheduled DB version action only moves the stored version forward.
	 *
	 * @testWith ["11.1.0", "11.4.0", "11.4.0"]
	 *           ["11.4.0", "11.4.0", "11.4.0"]
	 *           ["11.4.0", "11.1.0-1", "11.4.0"]
	 *           ["", "11.1.0", "11.1.0"]
	 *
	 * @param string $stored   The stored database version, empty for none.
	 * @param string $version  The version the scheduled action carries.
	 * @param string $expected The stored database version afterwards.
	 */
	public function test_scheduled_db_version_action_only_moves_forward( string $stored, string $version, string $expected ): void {
		if ( '' === $stored ) {
			delete_option( 'woocommerce_db_version' );
		} else {
			update_option( 'woocommerce_db_version', $stored );
		}

		WC_Install::update_db_version_from_scheduled_action( $version );

		$this->assertSame( $expected, get_option( 'woocommerce_db_version' ), 'The scheduled action must only move the stored database version forward.' );
	}

	/**
	 * @testdox The scheduled DB version action checks the version in the database, not a stale cached copy.
	 */
	public function test_scheduled_db_version_action_reads_version_from_database(): void {
		global $wpdb;
		update_option( 'woocommerce_db_version', '11.1.0' );
		// Another request finished the upgrade; this request's options cache still holds the old value.
		$wpdb->update( $wpdb->options, array( 'option_value' => '11.4.0' ), array( 'option_name' => 'woocommerce_db_version' ) );

		WC_Install::update_db_version_from_scheduled_action( '11.1.0-1' );

		$stored_version = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'woocommerce_db_version' ) );
		$this->assertSame( '11.4.0', $stored_version, 'The action must compare against the version another request just stored.' );
	}

	/**
	 * @testdox The scheduled DB version action refreshes the cached option after writing.
	 */
	public function test_scheduled_db_version_action_refreshes_cached_option(): void {
		update_option( 'woocommerce_db_version', '11.1.0' );

		WC_Install::update_db_version_from_scheduled_action( '11.4.0' );

		$this->assertSame( '11.4.0', get_option( 'woocommerce_db_version' ), 'get_option() must return the version the action just wrote.' );
	}

	/**
	 * @testdox A direct call with an explicit version stores it even when it is lower.
	 */
	public function test_update_db_version_stores_lower_explicit_version(): void {
		update_option( 'woocommerce_db_version', '11.4.0' );

		WC_Install::update_db_version( '11.1.0' );

		$this->assertSame( '11.1.0', get_option( 'woocommerce_db_version' ), 'Direct callers keep the ability to set any version.' );
	}

	/**
	 * @testdox Scheduling DB updates replaces a pending DB version action left from an earlier upgrade.
	 */
	public function test_update_replaces_stale_db_version_action(): void {
		$stale_args = array( 'version' => '1.0.0' );
		WC()->queue()->schedule_single( time() + HOUR_IN_SECONDS, 'woocommerce_update_db_to_current_version', $stale_args, 'woocommerce-db-updates' );
		update_option( 'woocommerce_db_version', '11.3.0' );

		WC_Install::run_manual_database_update();

		$last_db_version = array_key_last( WC_Install::get_db_update_callbacks() );
		$expected        = version_compare( WC()->version, $last_db_version, '>' ) ? WC()->version : $last_db_version;
		$this->assertNull( WC()->queue()->get_next( 'woocommerce_update_db_to_current_version', $stale_args ), 'The stale DB version action should be cancelled.' );
		$this->assertNotNull(
			WC()->queue()->get_next( 'woocommerce_update_db_to_current_version', array( 'version' => $expected ), 'woocommerce-db-updates' ),
			'A DB version action for the current version should be scheduled.'
		);
	}

	/**
	 * @testdox Without an explicit version, the DB version is set to the current version even if it is lower.
	 */
	public function test_update_db_version_without_version_sets_current(): void {
		$last_db_version = array_key_last( WC_Install::get_db_update_callbacks() );
		$expected        = version_compare( WC()->version, $last_db_version, '>' ) ? WC()->version : $last_db_version;
		update_option( 'woocommerce_db_version', '999.0.0' );

		WC_Install::update_db_version();

		$this->assertSame( $expected, get_option( 'woocommerce_db_version' ), 'Calls without a version keep their existing behaviour.' );
	}

	/**
	 * @testdox Scheduling DB updates again keeps a pending DB version action that already targets the current version.
	 */
	public function test_update_keeps_pending_db_version_action_for_current_version(): void {
		update_option( 'woocommerce_db_version', '11.3.0' );
		WC_Install::run_manual_database_update();
		$pending_actions = WC()->queue()->search(
			array(
				'hook'   => 'woocommerce_update_db_to_current_version',
				'status' => 'pending',
			)
		);
		$first_id        = array_key_first( $pending_actions );

		WC_Install::run_manual_database_update();

		$pending_ids = WC()->queue()->search(
			array(
				'hook'   => 'woocommerce_update_db_to_current_version',
				'status' => 'pending',
			),
			'ids'
		);
		$this->assertSame( array( (int) $first_id ), array_map( 'intval', array_values( $pending_ids ) ), 'A retry must keep the existing DB version action rather than replace it.' );
	}

	/**
	 * @testdox A stale DB version action is kept when the action for the current version cannot be scheduled.
	 */
	public function test_update_keeps_stale_db_version_action_when_scheduling_fails(): void {
		$stale_args = array( 'version' => '1.0.0' );
		WC()->queue()->schedule_single( time() + HOUR_IN_SECONDS, 'woocommerce_update_db_to_current_version', $stale_args, 'woocommerce-db-updates' );
		update_option( 'woocommerce_db_version', '11.3.0' );
		add_filter(
			'pre_as_schedule_single_action',
			fn( $pre, $timestamp, $hook ) => 'woocommerce_update_db_to_current_version' === $hook ? 0 : $pre,
			10,
			3
		);

		WC_Install::run_manual_database_update();

		$this->assertNotNull( WC()->queue()->get_next( 'woocommerce_update_db_to_current_version', $stale_args ), 'The stale action must only be cancelled once its replacement is queued.' );
	}

	/**
	 * @testdox Stores already on 11.3 schedule the MPN schema migration when upgrading.
	 */
	public function test_mpn_migration_is_scheduled_after_113(): void {
		$args = array( 'update_callback' => 'wc_update_1140_add_mpn_to_product_lookup_table' );
		update_option( 'woocommerce_db_version', '11.3.0' );
		$this->assertNull( WC()->queue()->get_next( 'woocommerce_run_update_callback', $args, 'woocommerce-db-updates' ) );

		WC_Install::run_manual_database_update();

		$this->assertNotNull(
			WC()->queue()->get_next( 'woocommerce_run_update_callback', $args, 'woocommerce-db-updates' ),
			'Stores already on 11.3 must receive the MPN schema migration.'
		);
	}

	/**
	 * Tests that the version check reaches the automatic database updater.
	 *
	 * This is a single end-to-end smoke test of the check_version() -> install() ->
	 * maybe_update_db_version() wiring; the auto-update on/off/default decision logic
	 * itself is covered for all variations by test_db_auto_updates() above.
	 *
	 * @testdox The version check schedules the automatic database update.
	 */
	public function test_version_check_schedules_db_auto_update(): void {
		// Simulate version older than WC()->version is installed.
		update_option( 'woocommerce_db_version', '9.4.0' );
		update_option( 'woocommerce_version', '9.4.0' );

		WC_Install::check_version();

		$this->assertNotNull( WC()->queue()->get_next( 'woocommerce_run_update_callback', null, 'woocommerce-db-updates' ) );
	}

	/**
	 * @testdox Updating WooCommerce clears the stored plugin and theme updates only when one was held back for a version the store now runs.
	 */
	public function test_updating_woocommerce_clears_update_offers_it_releases(): void {
		$held_back = array(
			'requires_wc'       => '1.0',
			'requires_wc_unmet' => true,
		);

		$this->store_update_offers_and_update_woocommerce( (object) $held_back, $held_back );

		$this->assertFalse( get_site_transient( 'update_plugins' ), 'The stored plugin updates should be cleared' );
		$this->assertFalse( get_site_transient( 'update_themes' ), 'The stored theme updates should be cleared' );
	}

	/**
	 * @testdox Updating WooCommerce keeps the stored plugin and theme updates when none can be released.
	 */
	public function test_updating_woocommerce_keeps_update_offers_it_does_not_release(): void {
		$still_held_back = array(
			'requires_wc'       => '999.0',
			'requires_wc_unmet' => true,
		);
		$never_held_back = array( 'requires_wc' => '1.0' );

		$this->store_update_offers_and_update_woocommerce( (object) $still_held_back, $never_held_back );

		$this->assertIsObject( get_site_transient( 'update_plugins' ), 'An update that still needs a newer WooCommerce stays stored' );
		$this->assertIsObject( get_site_transient( 'update_themes' ), 'An update that was never held back stays stored' );
	}

	/**
	 * @testdox Updating WooCommerce leaves stored plugin and theme updates it can't read alone, without errors.
	 */
	public function test_updating_woocommerce_ignores_malformed_update_offers(): void {
		$malformed = array(
			'not an offer',
			null,
			array( 'requires_wc_unmet' => true ),
			array(
				'requires_wc'       => array( '1.0' ),
				'requires_wc_unmet' => true,
			),
		);
		$plugins   = static fn() => (object) array( 'response' => $malformed );
		$themes    = static fn() => 'not a list of updates';
		add_filter( 'pre_site_transient_update_plugins', $plugins );
		add_filter( 'pre_site_transient_update_themes', $themes );
		$deleted = 0;
		$count   = static function () use ( &$deleted ) {
			++$deleted;
		};
		add_action( 'delete_site_transient_update_plugins', $count );
		add_action( 'delete_site_transient_update_themes', $count );

		try {
			WC_Install::clear_update_offers();
		} finally {
			remove_filter( 'pre_site_transient_update_plugins', $plugins );
			remove_filter( 'pre_site_transient_update_themes', $themes );
			remove_action( 'delete_site_transient_update_plugins', $count );
			remove_action( 'delete_site_transient_update_themes', $count );
		}

		$this->assertSame( 0, $deleted );
	}

	/**
	 * Stores one plugin and one theme update, then runs the WooCommerce update routine.
	 *
	 * @param object $plugin_offer The plugin update to store.
	 * @param array  $theme_offer  The theme update to store.
	 */
	private function store_update_offers_and_update_woocommerce( object $plugin_offer, array $theme_offer ): void {
		// Storing these runs an extension update check, which must not reach WooCommerce.com.
		add_filter(
			'pre_http_request',
			fn() => array(
				'response' => array( 'code' => 200 ),
				'body'     => '[]',
			)
		);
		set_site_transient( 'update_plugins', (object) array( 'response' => array( 'extension/extension.php' => $plugin_offer ) ) );
		set_site_transient( 'update_themes', (object) array( 'response' => array( 'extension-theme' => $theme_offer ) ) );
		update_option( 'woocommerce_version', '9.4.0' );

		WC_Install::check_version();
	}

	/**
	 * @testdox New stores get AI shopping on, with the connection URL file under plain permalinks; a value already stored, as on a store that updates, is kept.
	 */
	public function test_ai_shopping_is_on_for_new_stores_only(): void {
		$this->assertSame( 20, has_action( 'woocommerce_newly_installed', array( WC_Install::class, 'enable_ai_shopping_for_newly_installed' ) ), 'It runs on a new install only' );
		$this->assertFalse( has_action( 'woocommerce_updated', array( WC_Install::class, 'enable_ai_shopping_for_newly_installed' ) ), 'Not when a store updates' );

		$file = get_temp_dir() . uniqid( 'wc-ucp-' ) . '/.well-known/ucp';
		add_filter( 'woocommerce_ucp_discovery_file_path', fn() => $file );
		$this->set_permalink_structure( '' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		delete_option( 'woocommerce_feature_ucp_enabled' );
		WC_Install::enable_ai_shopping_for_newly_installed();
		$this->assertSame( 'yes', get_option( 'woocommerce_feature_ucp_enabled' ) );
		$this->assertFileExists( $file, 'Plain permalinks get the connection URL file on the same request' );
		wp_delete_file( $file );

		update_option( 'woocommerce_feature_ucp_enabled', 'no' );
		WC_Install::enable_ai_shopping_for_newly_installed();
		$this->assertSame( 'no', get_option( 'woocommerce_feature_ucp_enabled' ), 'A value set before is kept' );
		$this->assertFileDoesNotExist( $file, 'No file while it stays off' );
	}

	/**
	 * Ensures that the versions in `WC_Install::$db_update_callbacks` are correct.
	 */
	public function test_db_update_callbacks_versions(): void {
		$callbacks = \WC_Install::get_db_update_callbacks();
		$versions  = array_keys( $callbacks );
		usort( $versions, 'version_compare' );

		// Array must be sorted by version.
		$this->assertSame(
			$versions,
			array_keys( $callbacks ),
			'WC_Install::$db_update_callbacks must be sorted by version.',
		);

		// Greatest version can't be ahead of current stable (except, possibly, for its suffix).
		$this->assertTrue(
			empty( $versions ) || version_compare( preg_replace( '/-.*$/', '', end( $versions ) ), WC()->stable_version(), '<=' ),
			'WC_Install::$db_update_callbacks must not contain versions that are ahead of current stable (except, possibly, for suffix).',
		);

		// Sequential keys (X.Y.Z-1, X.Y.Z-2) are not needed for -dev versions.
		if ( '-dev' === substr( WC()->version, -4 ) ) {
			$this->assertEmpty(
				preg_grep( '/^' . preg_quote( WC()->stable_version(), '/' ) . '-/', $versions ),
				sprintf( 'WC_Install::$db_update_callbacks must not contain sequential keys for %1$s while the version is %2$s. Add the callbacks to the plain \'%1$s\' key instead.', WC()->stable_version(), WC()->version ),
			);
		}
	}

	/**
	 * Test that order stats table schema includes fulfillment_status column for new installations with fulfillments feature enabled.
	 *
	 * @return void
	 */
	public function test_order_stats_schema_includes_fulfillment_status_for_new_install_with_fulfillments_feature_enabled(): void {
		// Mock is_new_install to return true.
		$version = false;
		$shop_id = null;

		$supply_version = function () use ( &$version ) {
			return $version;
		};

		$supply_shop_id = function () use ( &$shop_id ) {
			return $shop_id;
		};

		$supply_feature_enabled = function () {
			return 'yes';
		};

		add_filter( 'option_woocommerce_version', $supply_version );
		add_filter( 'woocommerce_get_shop_page_id', $supply_shop_id );
		add_filter( 'pre_option_woocommerce_feature_fulfillments_enabled', $supply_feature_enabled );

		// Verify that is_new_install returns true.
		$this->assertTrue( WC_Install::is_new_install(), 'is_new_install should return true for testing new installation.' );

		// Get the schema using reflection to call private method.
		$get_order_stats_schema = function ( $collate ) {
			return static::get_order_stats_table_schema( $collate );
		};
		$schema                 = $get_order_stats_schema->call( new \WC_Install(), '' );

		// Assert that the schema includes fulfillment_status column.
		$this->assertStringContainsString( 'fulfillment_status varchar(50) DEFAULT NULL,', $schema, 'Schema should include fulfillment_status column for new installations.' );

		// Assert that the schema includes fulfillment_status index.
		$this->assertStringContainsString( 'KEY fulfillment_status (fulfillment_status),', $schema, 'Schema should include fulfillment_status index for new installations.' );
	}

	/**
	 * Test that order stats table schema does not includes fulfillment_status column for new installations without fulfillments feature enabled.
	 *
	 * @return void
	 */
	public function test_order_stats_schema_does_not_include_fulfillment_status_for_new_install_without_fulfillments_feature_enabled(): void {
		// Ensure the fulfillments feature is disabled (a prior test class may have enabled it).
		delete_option( 'woocommerce_feature_fulfillments_enabled' );

		// Mock is_new_install to return true.
		$version = false;
		$shop_id = null;

		$supply_version = function () use ( &$version ) {
			return $version;
		};

		$supply_shop_id = function () use ( &$shop_id ) {
			return $shop_id;
		};

		add_filter( 'option_woocommerce_version', $supply_version );
		add_filter( 'woocommerce_get_shop_page_id', $supply_shop_id );

		// Verify that is_new_install returns true.
		$this->assertTrue( WC_Install::is_new_install(), 'is_new_install should return true for testing new installation.' );

		// Get the schema using reflection to call private method.
		$get_order_stats_schema = function ( $collate ) {
			return static::get_order_stats_table_schema( $collate );
		};
		$schema                 = $get_order_stats_schema->call( new \WC_Install(), '' );

		// Assert that the schema does NOT include fulfillment_status column.
		$this->assertStringNotContainsString( 'fulfillment_status varchar(50) DEFAULT NULL,', $schema, 'Schema should NOT include fulfillment_status column for new installations without fulfillments feature enabled.' );

		// Assert that the schema does NOT include fulfillment_status index.
		$this->assertStringNotContainsString( 'KEY fulfillment_status (fulfillment_status),', $schema, 'Schema should NOT include fulfillment_status index for new installations without fulfillments feature enabled.' );
	}

	/**
	 * Test that order stats table schema excludes fulfillment_status column for existing installations without the column.
	 *
	 * @return void
	 */
	public function test_order_stats_schema_excludes_fulfillment_status_for_existing_install_without_column(): void {
		// Mock is_new_install to return false.
		$version = '9.0.0';
		$shop_id = 10;

		$supply_version = function () use ( &$version ) {
			return $version;
		};

		$supply_shop_id = function () use ( &$shop_id ) {
			return $shop_id;
		};

		add_filter( 'option_woocommerce_version', $supply_version );
		add_filter( 'woocommerce_get_shop_page_id', $supply_shop_id );

		// Mock has_fulfillment_status_column to return false (column does not exist).
		$supply_column_status = function () {
			return 'no';
		};

		add_filter( 'pre_option_' . \Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore::OPTION_ORDER_STATS_TABLE_HAS_COLUMN_ORDER_FULFILLMENT_STATUS, $supply_column_status );

		// Verify that is_new_install returns false.
		$this->assertFalse( WC_Install::is_new_install(), 'is_new_install should return false for testing existing installation.' );

		// Get the schema using reflection to call private method.
		$get_order_stats_schema = function ( $collate ) {
			return static::get_order_stats_table_schema( $collate );
		};
		$schema                 = $get_order_stats_schema->call( new \WC_Install(), '' );

		// Assert that the schema does NOT include fulfillment_status column.
		$this->assertStringNotContainsString( 'fulfillment_status', $schema, 'Schema should NOT include fulfillment_status column for existing installations without the column.' );
	}

	/**
	 * Test that order stats table schema includes fulfillment_status column for existing installations with the column.
	 *
	 * @return void
	 */
	public function test_order_stats_schema_includes_fulfillment_status_for_existing_install_with_column(): void {
		// Mock is_new_install to return false.
		$version = '9.0.0';
		$shop_id = 10;

		$supply_version = function () use ( &$version ) {
			return $version;
		};

		$supply_shop_id = function () use ( &$shop_id ) {
			return $shop_id;
		};

		add_filter( 'option_woocommerce_version', $supply_version );
		add_filter( 'woocommerce_get_shop_page_id', $supply_shop_id );

		// Mock has_fulfillment_status_column to return true (column exists).
		$supply_column_status = function () {
			return 'yes';
		};

		add_filter( 'pre_option_' . \Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore::OPTION_ORDER_STATS_TABLE_HAS_COLUMN_ORDER_FULFILLMENT_STATUS, $supply_column_status );

		// Verify that is_new_install returns false.
		$this->assertFalse( WC_Install::is_new_install(), 'is_new_install should return false for testing existing installation.' );

		// Get the schema using reflection to call private method.
		$get_order_stats_schema = function ( $collate ) {
			return static::get_order_stats_table_schema( $collate );
		};
		$schema                 = $get_order_stats_schema->call( new \WC_Install(), '' );

		// Assert that the schema DOES include fulfillment_status column for consistency.
		$this->assertStringContainsString( 'fulfillment_status', $schema, 'Schema should include fulfillment_status column for existing installations that already have the column.' );
	}

	/**
	 * @testdox Should return every actionscheduler_* table that exists in the database, each prefixed with the table prefix.
	 */
	public function test_get_action_scheduler_tables_matches_database_tables(): void {
		global $wpdb;

		// Action Scheduler is bundled with WooCommerce, so its tables exist in the test database. Comparing
		// against the live schema (rather than re-listing the same hardcoded names the method returns) means
		// this test fails if Action Scheduler ever adds, renames or drops a table and the method drifts out
		// of sync, which would otherwise leave those tables behind on uninstall.
		$actual_tables = $wpdb->get_col(
			"SHOW TABLES LIKE '" . $wpdb->esc_like( $wpdb->prefix . 'actionscheduler_' ) . "%'"
		);

		$this->assertNotEmpty(
			$actual_tables,
			'No actionscheduler_* tables were found in the database; the test environment is not set up as expected.'
		);

		$reported_tables = WC_Install::get_action_scheduler_tables();

		foreach ( $reported_tables as $table ) {
			$this->assertStringStartsWith(
				$wpdb->prefix,
				$table,
				"Action Scheduler table {$table} should be prefixed with the database table prefix."
			);
		}

		sort( $actual_tables );
		sort( $reported_tables );

		$this->assertSame(
			$actual_tables,
			$reported_tables,
			'get_action_scheduler_tables() should match the actionscheduler_* tables present in the database.'
		);
	}

	/**
	 * @testdox Should delete the placeholder image attachment and its meta.
	 */
	public function test_delete_placeholder_image_removes_attachment(): void {
		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => 'woocommerce-placeholder',
				'post_mime_type' => 'image/webp',
				'post_status'    => 'inherit',
				'post_type'      => 'attachment',
			)
		);
		update_post_meta( $attachment_id, '_wp_attached_file', 'woocommerce-placeholder.webp' );
		update_option( 'woocommerce_placeholder_image', $attachment_id );

		WC_Install::delete_placeholder_image();

		$this->assertNull( get_post( $attachment_id ), 'The placeholder attachment post should be deleted.' );
		$this->assertSame(
			'',
			get_post_meta( $attachment_id, '_wp_attached_file', true ),
			'The placeholder attachment meta should be deleted.'
		);
	}

	/**
	 * @testdox Should not delete a custom image set by the merchant as the placeholder.
	 */
	public function test_delete_placeholder_image_keeps_custom_attachment(): void {
		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => 'merchant-logo',
				'post_mime_type' => 'image/png',
				'post_status'    => 'inherit',
				'post_type'      => 'attachment',
			)
		);
		update_post_meta( $attachment_id, '_wp_attached_file', '2026/06/merchant-logo.png' );
		update_option( 'woocommerce_placeholder_image', $attachment_id );

		WC_Install::delete_placeholder_image();

		$this->assertInstanceOf(
			WP_Post::class,
			get_post( $attachment_id ),
			'A custom merchant placeholder attachment should not be deleted.'
		);
	}

	/**
	 * @testdox Should reference block patterns instead of baking translated empty cart strings into the Cart page content.
	 */
	public function test_cart_block_content_references_empty_cart_patterns(): void {
		$method = new ReflectionMethod( WC_Install::class, 'get_cart_block_content' );
		$method->setAccessible( true );
		$content = $method->invoke( null );

		$this->assertStringContainsString(
			'<!-- wp:pattern {"slug":"woocommerce/cart-empty-message"} /-->',
			$content,
			'The empty cart title should be stored as a pattern reference so it is translated at render time.'
		);
		$this->assertStringContainsString(
			'<!-- wp:pattern {"slug":"woocommerce/cart-new-in-store-message"} /-->',
			$content,
			'The "New in store" heading should be stored as a pattern reference so it is translated at render time.'
		);
		$this->assertStringNotContainsString(
			'Your cart is empty',
			$content,
			'The empty cart title must not be frozen into the page content in the install-time locale.'
		);
		$this->assertStringNotContainsString(
			'New in store',
			$content,
			'The "New in store" heading must not be frozen into the page content in the install-time locale.'
		);
	}

	/**
	 * @testdox Should render the empty cart title, the Return to shop button, and the New in store heading from the referenced patterns.
	 */
	public function test_empty_cart_message_patterns_render_expected_markup(): void {
		$registry = WP_Block_Patterns_Registry::get_instance();
		$this->assertTrue(
			$registry->is_registered( 'woocommerce/cart-empty-message' ),
			'The cart-empty-message pattern must be registered during bootstrap; the installed Cart page renders nothing for it otherwise.'
		);
		$this->assertTrue(
			$registry->is_registered( 'woocommerce/cart-new-in-store-message' ),
			'The cart-new-in-store-message pattern must be registered during bootstrap; the installed Cart page renders nothing for it otherwise.'
		);

		$rendered = do_blocks(
			'<!-- wp:pattern {"slug":"woocommerce/cart-empty-message"} /--><!-- wp:pattern {"slug":"woocommerce/cart-new-in-store-message"} /-->'
		);

		$this->assertStringContainsString(
			'Your cart is empty',
			$rendered,
			'The cart-empty-message pattern should render the empty cart title.'
		);
		$this->assertStringContainsString(
			'wc-block-cart__empty-cart__title',
			$rendered,
			'The rendered empty cart title should keep the markup the installer previously inlined.'
		);
		$this->assertStringNotContainsString(
			'with-empty-cart-icon',
			$rendered,
			'The empty cart heading must not carry the class that used to inject the icon via CSS (WOOPLUG-2240).'
		);
		$this->assertStringContainsString(
			'New in store',
			$rendered,
			'The cart-new-in-store-message pattern should render the "New in store" heading.'
		);
		$this->assertStringContainsString(
			'Return to shop',
			$rendered,
			'The cart-empty-message pattern should render the Return to shop button that the default Cart page lost when it moved to installer-generated content in 8.3.0.'
		);
		$this->assertStringContainsString(
			'wp-block-button__link',
			$rendered,
			'The Return to shop link should render as a core button, matching the empty Mini-Cart.'
		);
	}

	/**
	 * @testdox Should reference a block pattern instead of baking the translated cross-sells heading into the Cart page content.
	 */
	public function test_cart_block_content_references_cross_sells_pattern(): void {
		$method = new ReflectionMethod( WC_Install::class, 'get_cart_block_content' );
		$method->setAccessible( true );
		$content = $method->invoke( null );

		$this->assertStringContainsString(
			'<!-- wp:pattern {"slug":"woocommerce/cart-cross-sells-message"} /-->',
			$content,
			'The cross-sells heading should be stored as a pattern reference so it is translated at render time.'
		);
		$this->assertStringNotContainsString(
			'You may be interested in',
			$content,
			'The cross-sells heading must not be frozen into the page content in the install-time locale.'
		);
	}

	/**
	 * @testdox Should render the cross-sells heading from the referenced pattern with the markup the installer used to inline.
	 */
	public function test_cart_cross_sells_message_pattern_renders_installer_markup(): void {
		$registry = WP_Block_Patterns_Registry::get_instance();
		$this->assertTrue(
			$registry->is_registered( 'woocommerce/cart-cross-sells-message' ),
			'The cart-cross-sells-message pattern must be registered during bootstrap; the installed Cart page renders nothing for it otherwise.'
		);

		$rendered = do_blocks( '<!-- wp:pattern {"slug":"woocommerce/cart-cross-sells-message"} /-->' );

		// The literal ellipsis is the msgid the blocks JS defaults use, so every path that renders this
		// heading shares one string. Asserting the exact spelling keeps that alignment deliberate: the
		// classic template's '&hellip;' variant is a different msgid with different translation coverage.
		$this->assertStringContainsString(
			'You may be interested in…',
			$rendered,
			'The pattern should render the cross-sells heading with the literal-ellipsis msgid the blocks JS defaults use.'
		);
		// The pattern predates #60278, which restyled the heading in the installer without updating the
		// pattern. These two assertions catch the styling drifting apart again and visibly changing the cart.
		$this->assertStringContainsString(
			'has-text-align-left',
			$rendered,
			'The rendered cross-sells heading should keep the alignment the installer previously inlined.'
		);
		$this->assertStringContainsString(
			'margin-bottom:1rem',
			$rendered,
			'The rendered cross-sells heading should keep the bottom margin the installer previously inlined.'
		);
	}

	/**
	 * The point of the fix, asserted directly: the heading comes from the translation layer on each
	 * request instead of the copy the installer used to freeze into post_content.
	 *
	 * The pattern resolves its own string when it registers, not when it renders, so a plain
	 * switch_to_locale() here would prove nothing — the registry already holds the finished content.
	 * Re-registering under the filter is what stands in for a request served in another language.
	 *
	 * @testdox Should take the cross-sells heading from the active translation rather than a frozen string.
	 */
	public function test_cart_cross_sells_heading_follows_the_active_translation(): void {
		$slug      = 'woocommerce/cart-cross-sells-message';
		$reference = '<!-- wp:pattern {"slug":"' . $slug . '"} /-->';
		$sentinel  = 'PSEUDO_TRANSLATED_CROSS_SELLS_HEADING';

		$translate = static function ( $translation, $text, $domain ) use ( $sentinel ) {
			return ( 'woocommerce' === $domain && 'You may be interested in…' === $text ) ? $sentinel : $translation;
		};

		add_filter( 'gettext', $translate, 10, 3 );
		$this->reregister_block_patterns();
		$translated = do_blocks( $reference );
		remove_filter( 'gettext', $translate, 10 );

		// Leave the registry as this test found it, for anything that renders the pattern later.
		$this->reregister_block_patterns();
		$untranslated = do_blocks( $reference );

		$this->assertStringContainsString(
			$sentinel,
			$translated,
			'The heading should come from the translation layer, so a translated site renders translated copy.'
		);
		$this->assertStringNotContainsString(
			'You may be interested in',
			$translated,
			'The English copy must not survive alongside the translation; that would mean it is frozen somewhere.'
		);
		$this->assertStringContainsString(
			'You may be interested in…',
			$untranslated,
			'Dropping the translation should fall back to the English source string.'
		);
	}

	/**
	 * @testdox Should not log a database error or take over a fresh installation lock held by another request.
	 */
	public function test_install_lock_contention_does_not_log_database_error(): void {
		global $wpdb, $EZSQL_ERROR;

		$lock_value = (string) time();
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('wc_installing', %s, 'no')",
				$lock_value
			)
		);

		$errors_before = count( (array) $EZSQL_ERROR );

		WC_Install::install();

		$this->assertCount( $errors_before, (array) $EZSQL_ERROR, 'Lock contention must not record a database error.' );
		$this->assertSame(
			$lock_value,
			$wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'wc_installing'" ),
			'A fresh lock held elsewhere must not be taken over or released.'
		);
	}

	/**
	 * Rebuilds the patterns through the real registration, so the test exercises the content
	 * BlockTypesController ships rather than a copy of it that could drift. Registering a pattern that
	 * is already live replaces it, so the siblings this also rebuilds just get their own content back.
	 */
	private function reregister_block_patterns(): void {
		wc_get_container()->get( \Automattic\WooCommerce\Blocks\BlockTypesController::class )->register_block_patterns();
	}
}
