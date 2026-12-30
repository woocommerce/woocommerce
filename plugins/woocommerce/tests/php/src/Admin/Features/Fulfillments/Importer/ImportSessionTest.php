<?php declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\Importer;

use Automattic\WooCommerce\Admin\Features\Fulfillments\Importer\FulfillmentsCsvImporter;
use Automattic\WooCommerce\Admin\Features\Fulfillments\Importer\ImportSession;
use Automattic\WooCommerce\Internal\Admin\ImportExport\CSVUploadHelper;
use Automattic\WooCommerce\Tests\Internal\TransientFiles\TransientFilesTestStreamWrapper;

/**
 * Tests for the ImportSession value object.
 */
class ImportSessionTest extends \WC_Unit_Test_Case {

	/**
	 * Action Scheduler group the session schedules its cleanup in.
	 */
	private const CLEANUP_GROUP = 'woocommerce-fulfillments-importer';

	/**
	 * Scheme the stream wrapper tests register their uploads directory under.
	 */
	private const STREAM_SCHEME = 'wcfulfillmentstest';

	/**
	 * Temporary files created by tests; removed in tearDown.
	 *
	 * @var array<int, string>
	 */
	private array $temp_files = array();

	/**
	 * Clean up files created during a test. Transients and scheduled actions are
	 * rolled back with the test transaction.
	 */
	public function tearDown(): void {
		foreach ( $this->temp_files as $path ) {
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}
		$this->temp_files = array();
		parent::tearDown();
	}

	/**
	 * Create a session with fixed headers and totals.
	 *
	 * @param int    $user_id User ID.
	 * @param string $file    Staged file path to store.
	 * @return ImportSession
	 */
	private function make_session( int $user_id, string $file = '/tmp/sample.csv' ): ImportSession {
		return ImportSession::create(
			$user_id,
			$file,
			',',
			array( 'order_number', 'tracking_number', 'shipment_provider' ),
			42,
			false,
			true
		);
	}

	/**
	 * Write a small CSV inside the wc-imports directory and track it for tearDown.
	 *
	 * @return string Absolute path.
	 */
	private function make_staged_file(): string {
		$dir  = wc_get_container()->get( CSVUploadHelper::class )->get_import_dir();
		$file = trailingslashit( $dir ) . 'wc-fulfillments-import-' . wp_generate_uuid4() . '.csv';
		file_put_contents( $file, "a,b,c\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture write.
		$this->temp_files[] = $file;
		return $file;
	}

	/**
	 * Action Scheduler arguments the session schedules its cleanup with.
	 *
	 * @param ImportSession $session Session.
	 * @return array{0:int, 1:string, 2:string, 3:int}
	 */
	private function cleanup_args( ImportSession $session ): array {
		return array( $session->user_id(), $session->token(), $session->file(), $session->attachment_id() );
	}

	/**
	 * Run a test with the uploads directory served by a stream wrapper, as on an S3-backed site.
	 *
	 * @param callable $test        Receives the wrapper path of the uploads directory, e.g. "wcfulfillmentstest://uploads".
	 * @param string   $uploads_dir Name of the uploads directory under the wrapper root.
	 */
	private function run_with_stream_uploads( callable $test, string $uploads_dir = 'uploads' ): void {
		$root    = sys_get_temp_dir() . '/wc-fulfillments-stream-' . wp_generate_uuid4();
		$uploads = self::STREAM_SCHEME . '://' . $uploads_dir;
		wp_mkdir_p( $root . '/' . $uploads_dir . '/wc-imports' );
		TransientFilesTestStreamWrapper::register( self::STREAM_SCHEME, $root );

		$upload_dir_filter = static function ( $upload_dir ) use ( $uploads ) {
			$upload_dir['basedir'] = $uploads;
			$upload_dir['path']    = $uploads;
			return $upload_dir;
		};
		add_filter( 'upload_dir', $upload_dir_filter );

		try {
			$test( $uploads );
		} finally {
			remove_filter( 'upload_dir', $upload_dir_filter );
			TransientFilesTestStreamWrapper::unregister( self::STREAM_SCHEME );
			self::remove_directory( $root );
		}
	}

	/**
	 * Remove a fixture directory and everything in it.
	 *
	 * @param string $dir Absolute path.
	 */
	private static function remove_directory( string $dir ): void {
		$entries = scandir( $dir );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) ) {
				self::remove_directory( $path );
			} else {
				wp_delete_file( $path );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removing a test fixture directory.
	}

	/**
	 * @testdox create() persists the payload and load() returns it back unchanged.
	 */
	public function test_create_then_load_roundtrip(): void {
		$user_id = 7;
		$session = $this->make_session( $user_id );
		$token   = $session->token();

		$this->assertNotEmpty( $token );

		$loaded = ImportSession::load( $user_id, $token );
		$this->assertNotNull( $loaded );
		$this->assertSame( '/tmp/sample.csv', $loaded->file() );
		$this->assertSame( ',', $loaded->delimiter() );
		$this->assertSame( array( 'order_number', 'tracking_number', 'shipment_provider' ), $loaded->headers() );
		$this->assertSame( 42, $loaded->total() );
		$this->assertSame( 0, $loaded->processed() );
		$this->assertFalse( $loaded->notify_customer() );
		$this->assertTrue( $loaded->update_existing() );
		$this->assertSame( array(), $loaded->seen_tracking_pairs() );
	}

	/**
	 * @testdox create() stores the staged file's real size and mtime for the staged-file integrity check.
	 */
	public function test_create_stores_file_size_and_mtime(): void {
		$path               = wp_tempnam( 'wc-fulfillments-session-' );
		$this->temp_files[] = $path;
		file_put_contents( $path, "order_number,tracking_number,shipment_provider\n1,TRK-1,ups\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture write.

		$session = $this->make_session( 31, $path );

		$loaded = ImportSession::load( 31, $session->token() );
		$this->assertNotNull( $loaded );
		$this->assertSame( (int) filesize( $path ), $loaded->file_size() );
		$this->assertGreaterThan( 0, $loaded->file_size() );
		$this->assertSame( (int) filemtime( $path ), $loaded->file_mtime() );
	}

	/**
	 * @testdox A missing transient yields a null load result.
	 */
	public function test_load_returns_null_for_unknown_token(): void {
		$this->assertNull( ImportSession::load( 9, 'no-such-token' ) );
	}

	/**
	 * @testdox load() respects user scoping; another user cannot load someone else's session.
	 */
	public function test_load_is_user_scoped(): void {
		$session = $this->make_session( 11 );
		$token   = $session->token();

		$this->assertNotNull( ImportSession::load( 11, $token ) );
		$this->assertNull( ImportSession::load( 12, $token ) );
	}

	/**
	 * @testdox active_for_user() returns the current session, or null if none.
	 */
	public function test_active_for_user_returns_open_session(): void {
		$this->assertNull( ImportSession::active_for_user( 51 ) );

		$session = $this->make_session( 51 );
		$active  = ImportSession::active_for_user( 51 );
		$this->assertNotNull( $active );
		$this->assertSame( $session->token(), $active->token() );
	}

	/**
	 * @testdox cleanup_abandoned_file() refuses a readable path under ABSPATH that is outside the uploads directory.
	 */
	public function test_cleanup_abandoned_file_refuses_path_under_abspath(): void {
		$file               = ABSPATH . 'wc-fulfillments-import-' . wp_generate_uuid4() . '.csv';
		$this->temp_files[] = $file;
		file_put_contents( $file, "a,b,c\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture write.

		ImportSession::cleanup_abandoned_file( 75, 'ghost', $file );

		$this->assertFileExists( $file, 'Only files staged in the import directory may be cleaned up' );
	}

	/**
	 * @testdox cleanup_abandoned_file() refuses a path in the system temp directory.
	 */
	public function test_cleanup_abandoned_file_refuses_path_in_system_temp_dir(): void {
		$file               = '/tmp/wc-fulfillments-not-in-uploads-' . wp_generate_uuid4() . '.csv';
		$this->temp_files[] = $file;
		file_put_contents( $file, "a,b,c\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture write outside uploads on purpose.

		ImportSession::cleanup_abandoned_file( 91, 'no-such-token', $file );

		$this->assertFileExists( $file );
	}

	/**
	 * @testdox The cleanup hook callback coerces loosely typed arguments instead of fataling.
	 */
	public function test_cleanup_hook_callback_coerces_arguments(): void {
		$file = $this->make_staged_file();

		add_action( ImportSession::CLEANUP_HOOK, array( ImportSession::class, 'handle_cleanup_hook' ), 10, 4 );

		try {
			// Action Scheduler payloads are persisted, so the user ID can come back as a string.
			do_action( ImportSession::CLEANUP_HOOK, '73', 'ghost', $file, '0' );
		} finally {
			remove_action( ImportSession::CLEANUP_HOOK, array( ImportSession::class, 'handle_cleanup_hook' ), 10 );
		}

		$this->assertFileDoesNotExist( $file );
	}

	/**
	 * @testdox The cleanup hook callback ignores a non-scalar file argument.
	 */
	public function test_cleanup_hook_callback_ignores_non_scalar_args(): void {
		$file = $this->make_staged_file();

		ImportSession::handle_cleanup_hook( 74, 'ghost', array( $file ) );

		$this->assertFileExists( $file, 'A non-scalar file argument must not be coerced into a path' );
	}

	/**
	 * @testdox cleanup_abandoned_file() deletes the staged file when the session transient is gone.
	 */
	public function test_cleanup_abandoned_file_deletes_when_session_is_gone(): void {
		$file = $this->make_staged_file();

		// Fake an abandoned session: no transient is set for token "ghost".
		ImportSession::cleanup_abandoned_file( 71, 'ghost', $file );

		$this->assertFileDoesNotExist( $file );
	}

	/**
	 * @testdox cleanup_abandoned_file() leaves the file alone and reschedules itself while the session is still active.
	 */
	public function test_cleanup_abandoned_file_reschedules_for_live_session(): void {
		$file    = $this->make_staged_file();
		$session = $this->make_session( 81, $file );
		$args    = $this->cleanup_args( $session );

		// Drop the action create() scheduled so the one asserted below can only come from the cleanup.
		as_unschedule_all_actions( ImportSession::CLEANUP_HOOK, $args, self::CLEANUP_GROUP );
		$this->assertFalse( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $args, self::CLEANUP_GROUP ) );

		ImportSession::cleanup_abandoned_file( 81, $session->token(), $file );

		$this->assertFileExists( $file );
		$next = as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $args, self::CLEANUP_GROUP );
		$this->assertIsInt( $next, 'A live session must get its cleanup scheduled again' );
		$this->assertGreaterThan( time() + 4 * MINUTE_IN_SECONDS, $next, 'The retry must wait at least the grace period' );
		$this->assertLessThanOrEqual( time() + HOUR_IN_SECONDS + 5 * MINUTE_IN_SECONDS, $next, 'The retry must not wait longer than TTL plus the grace period' );
	}

	/**
	 * @testdox cleanup_abandoned_file() also deletes the attachment post created for the staged file.
	 */
	public function test_cleanup_abandoned_file_deletes_attachment(): void {
		$file = $this->make_staged_file();

		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => 'Fulfillments import test CSV',
				'post_mime_type' => 'text/csv',
			),
			$file
		);
		$this->assertGreaterThan( 0, $attachment_id );

		ImportSession::cleanup_abandoned_file( 72, 'ghost', $file, (int) $attachment_id );

		$this->assertFileDoesNotExist( $file );
		$this->assertNull( get_post( $attachment_id ), 'The attachment post must not be left behind' );
	}

	/**
	 * @testdox cleanup_abandoned_file() ignores an attachment ID that no longer points at the staged file.
	 */
	public function test_cleanup_abandoned_file_ignores_mismatched_attachment(): void {
		$file  = $this->make_staged_file();
		$other = $this->make_staged_file();

		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => 'Unrelated attachment',
				'post_mime_type' => 'text/csv',
			),
			$other
		);
		$this->assertGreaterThan( 0, $attachment_id );

		ImportSession::cleanup_abandoned_file( 73, 'ghost', $file, (int) $attachment_id );

		$this->assertFileDoesNotExist( $file );
		$this->assertNotNull( get_post( $attachment_id ), 'An attachment for a different file must not be deleted' );
	}

	/**
	 * @testdox is_staged_path() accepts files in wc-imports only, not the rest of the uploads directory.
	 */
	public function test_is_staged_path_is_limited_to_the_import_directory(): void {
		$staged = $this->make_staged_file();
		$media  = trailingslashit( wp_upload_dir()['basedir'] ) . 'wc-fulfillments-import-' . wp_generate_uuid4() . '.csv';
		file_put_contents( $media, "a,b,c\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture write.
		$this->temp_files[] = $media;

		$this->assertTrue( ImportSession::is_staged_path( $staged ), 'A file in wc-imports is staged' );
		$this->assertFalse( ImportSession::is_staged_path( $media ), 'A file elsewhere in uploads is not staged' );
		$this->assertFalse( ImportSession::is_staged_path( '' ), 'An empty path is not staged' );

		$gone_staged = dirname( $staged ) . '/wc-fulfillments-import-gone.csv';
		$gone_media  = dirname( $media ) . '/wc-fulfillments-import-gone.csv';
		$this->assertFileDoesNotExist( $gone_staged );
		$this->assertTrue( ImportSession::is_staged_path( $gone_staged ), 'A missing file in wc-imports is still a staged path' );
		$this->assertFalse( ImportSession::is_staged_path( $gone_media ), 'A missing file elsewhere in uploads is not staged' );
		$this->assertFalse( ImportSession::is_staged_path( dirname( $staged ) . '/../wc-fulfillments-import-gone.csv' ), 'A missing path that climbs out of wc-imports is not staged' );
		$this->assertFalse( ImportSession::is_staged_path( dirname( $staged ) . '/missing-dir/wc-fulfillments-import-gone.csv' ), 'A missing path in a missing directory is not staged' );
	}

	/**
	 * @testdox cleanup_abandoned_file() keeps an attachment whose missing file is outside wc-imports.
	 */
	public function test_cleanup_abandoned_file_keeps_attachment_for_missing_file_outside_import_dir(): void {
		$media = trailingslashit( wp_upload_dir()['basedir'] ) . 'wc-fulfillments-import-' . wp_generate_uuid4() . '.jpg';
		$this->assertFileDoesNotExist( $media );

		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => 'Media with a missing original',
				'post_mime_type' => 'image/jpeg',
			),
			$media
		);
		$this->assertGreaterThan( 0, $attachment_id );

		ImportSession::cleanup_abandoned_file( 74, 'ghost', $media, (int) $attachment_id );

		$this->assertNotNull( get_post( $attachment_id ), 'An attachment outside wc-imports must not be deleted even when its file is gone' );
	}

	/**
	 * @testdox delete_staged_file() removes a staged file and the attachment that points at it.
	 */
	public function test_delete_staged_file_removes_file_and_matching_attachment(): void {
		$file          = $this->make_staged_file();
		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => 'Fulfillments import test CSV',
				'post_mime_type' => 'text/csv',
			),
			$file
		);
		$this->assertGreaterThan( 0, $attachment_id );

		$this->assertTrue( ImportSession::delete_staged_file( $file, (int) $attachment_id ) );

		$this->assertFileDoesNotExist( $file );
		$this->assertNull( get_post( $attachment_id ), 'The attachment post must go with the file' );
		$this->assertTrue( ImportSession::delete_staged_file( $file, (int) $attachment_id ), 'A second call for a file that is already gone is a no-op' );
	}

	/**
	 * @testdox delete_staged_file() refuses a path outside wc-imports and keeps its attachment, even when the file is missing.
	 */
	public function test_delete_staged_file_refuses_path_outside_import_dir(): void {
		$media = trailingslashit( wp_upload_dir()['basedir'] ) . 'wc-fulfillments-import-' . wp_generate_uuid4() . '.jpg';
		file_put_contents( $media, 'not a csv' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture write.
		$this->temp_files[] = $media;
		$attachment_id      = wp_insert_attachment(
			array(
				'post_title'     => 'Media the importer must not touch',
				'post_mime_type' => 'image/jpeg',
			),
			$media
		);
		$this->assertGreaterThan( 0, $attachment_id );

		$this->assertFalse( ImportSession::delete_staged_file( $media, (int) $attachment_id ) );
		$this->assertFileExists( $media, 'A file outside wc-imports must not be deleted' );
		$this->assertNotNull( get_post( $attachment_id ), 'Its attachment must not be deleted' );

		wp_delete_file( $media );
		$this->assertFalse( ImportSession::delete_staged_file( $media, (int) $attachment_id ), 'The containment check must run for a missing file too' );
		$this->assertNotNull( get_post( $attachment_id ), 'An attachment outside wc-imports must survive even when its file is gone' );
	}

	/**
	 * @testdox delete() removes the session record, its index pointer and its cleanup action.
	 */
	public function test_delete_removes_session_and_cleanup_action(): void {
		$session = $this->make_session( 33 );
		$token   = $session->token();
		$args    = $this->cleanup_args( $session );

		$timeout = (int) get_option( '_transient_timeout_wc_fulfillment_import_33_' . $token );
		$this->assertGreaterThan( time(), $timeout );
		$this->assertLessThanOrEqual( time() + HOUR_IN_SECONDS, $timeout, 'A session must expire within an hour' );
		$this->assertIsInt( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $args, self::CLEANUP_GROUP ) );

		$session->delete();

		$this->assertNull( ImportSession::load( 33, $token ) );
		$this->assertNull( ImportSession::active_for_user( 33 ), 'The index pointer must be cleared' );
		$this->assertFalse( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $args, self::CLEANUP_GROUP ), 'The cleanup action must be unscheduled' );
	}

	/**
	 * @testdox persist() extends the payload TTL even when the payload is unchanged, so it keeps pace with the index pointer.
	 */
	public function test_persist_slides_payload_ttl_for_unchanged_payload(): void {
		$session           = $this->make_session( 48, $this->make_staged_file() );
		$timeout_option    = '_transient_timeout_wc_fulfillment_import_48_' . $session->token();
		$shortened_timeout = time() + 10 * MINUTE_IN_SECONDS;
		update_option( $timeout_option, $shortened_timeout );

		$persist = new \ReflectionMethod( ImportSession::class, 'persist' );
		$persist->setAccessible( true );

		$this->assertTrue( $persist->invoke( $session ), 'An unchanged payload still counts as stored' );
		$this->assertGreaterThanOrEqual( time() + HOUR_IN_SECONDS - MINUTE_IN_SECONDS, (int) get_option( $timeout_option ), 'The payload TTL must be a full hour again after persist(), even when the payload is unchanged' );
	}

	/**
	 * @testdox Creating a second session for the same user invalidates the first.
	 */
	public function test_create_replaces_prior_session_for_same_user(): void {
		$first       = $this->make_session( 44 );
		$first_token = $first->token();

		$second = $this->make_session( 44 );
		$this->assertNotSame( $first_token, $second->token() );

		$this->assertNull( ImportSession::load( 44, $first_token ), 'Prior session should be invalidated.' );
		$this->assertNotNull( ImportSession::load( 44, $second->token() ) );
	}

	/**
	 * @testdox create() reports the session it replaced, so overlapping prepares each learn which session they retired.
	 */
	public function test_create_reports_replaced_session(): void {
		$first = $this->make_session( 46, $this->make_staged_file() );
		$this->assertNull( $first->replaced(), 'The first session of a user replaces nothing' );

		$second = $this->make_session( 46, $this->make_staged_file() );
		$third  = $this->make_session( 46, $this->make_staged_file() );

		$this->assertNotNull( $second->replaced() );
		$this->assertSame( $first->token(), $second->replaced()->token() );
		$this->assertSame( $first->file(), $second->replaced()->file() );
		$this->assertNotNull( $third->replaced() );
		$this->assertSame( $second->token(), $third->replaced()->token(), 'The replaced session is the one active at create() time, not an earlier read' );
		$this->assertNull( ImportSession::load( 46, $second->token() ), 'The replaced session record must be gone' );
	}

	/**
	 * @testdox create() drops the session and reports it as not persisted when the cleanup cannot be scheduled.
	 */
	public function test_create_drops_session_when_cleanup_cannot_be_scheduled(): void {
		$file  = $this->make_staged_file();
		$prior = $this->make_session( 47, $this->make_staged_file() );

		$fail_schedule = static function () {
			return 0;
		};
		add_filter( 'pre_as_schedule_single_action', $fail_schedule );
		try {
			$session = $this->make_session( 47, $file );
		} finally {
			remove_filter( 'pre_as_schedule_single_action', $fail_schedule );
		}

		$this->assertFalse( $session->persisted() );
		$this->assertNull( ImportSession::load( 47, $session->token() ), 'A session without a cleanup owner must not be stored' );
		$this->assertNull( ImportSession::active_for_user( 47 ) );
		$this->assertFalse( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $this->cleanup_args( $session ), self::CLEANUP_GROUP ) );
		$this->assertNotNull( $session->replaced() );
		$this->assertSame( $prior->token(), $session->replaced()->token(), 'The prior session was retired before the schedule failed, so the caller must still clean its file up' );
		$this->assertFileExists( $file, 'The session API leaves file deletion to the caller' );
	}

	/**
	 * @testdox Creating a second session for the same user unschedules the first session's cleanup action.
	 */
	public function test_create_unschedules_prior_session_cleanup_action(): void {
		$first      = $this->make_session( 45, $this->make_staged_file() );
		$first_args = $this->cleanup_args( $first );
		$this->assertIsInt( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $first_args, self::CLEANUP_GROUP ) );

		$second = $this->make_session( 45, $this->make_staged_file() );

		$this->assertFalse( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $first_args, self::CLEANUP_GROUP ), 'The replaced session must not keep a cleanup action' );
		$this->assertIsInt( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $this->cleanup_args( $second ), self::CLEANUP_GROUP ) );
	}

	/**
	 * @testdox is_staged_path() accepts a file in wc-imports when the uploads directory is a stream wrapper path.
	 */
	public function test_is_staged_path_accepts_stream_wrapper_import_directory(): void {
		$this->run_with_stream_uploads(
			function ( string $uploads ) {
				$staged = $uploads . '/wc-imports/wc-fulfillments-import-' . wp_generate_uuid4() . '.csv';
				file_put_contents( $staged, "a,b,c\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture write.

				$this->assertTrue( ImportSession::is_staged_path( $staged ), 'A file in wc-imports on a stream wrapper is staged' );
				$this->assertTrue( ImportSession::is_staged_path( $uploads . '/wc-imports/wc-fulfillments-import-gone.csv' ), 'A missing file in wc-imports on a stream wrapper is still a staged path' );
				$this->assertFalse( ImportSession::is_staged_path( $uploads . '/wc-fulfillments-import-gone.csv' ), 'A file elsewhere in the stream uploads directory is not staged' );
				$this->assertFalse( ImportSession::is_staged_path( $uploads . '/wc-imports/../wc-fulfillments-import-gone.csv' ), 'A stream path that climbs out of wc-imports is not staged' );
				$this->assertFalse( ImportSession::is_staged_path( $uploads . '/wc-imports/' ), 'The stream import directory itself is not a staged file' );
			}
		);
	}

	/**
	 * @testdox is_staged_path() on a stream wrapper does not depend on what wp_normalize_path() cached before the wrapper existed.
	 */
	public function test_is_staged_path_ignores_stale_wp_normalize_path_cache_for_stream_wrapper(): void {
		// Before the wrapper is registered, wp_normalize_path() collapses the "://" and caches that form.
		wp_normalize_path( self::STREAM_SCHEME . '://stale-uploads/wc-imports' );

		$this->run_with_stream_uploads(
			function ( string $uploads ) {
				$staged = $uploads . '/wc-imports/wc-fulfillments-import-' . wp_generate_uuid4() . '.csv';
				file_put_contents( $staged, "a,b,c\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture write.

				$this->assertTrue( ImportSession::is_staged_path( $staged ), 'A stale wp_normalize_path() cache entry must not break the stream path check' );
			},
			'stale-uploads'
		);
	}

	/**
	 * @testdox cleanup_abandoned_file() deletes the staged file when the uploads directory is a stream wrapper path.
	 */
	public function test_cleanup_abandoned_file_deletes_stream_wrapper_file_when_session_is_gone(): void {
		$this->run_with_stream_uploads(
			function ( string $uploads ) {
				$staged = $uploads . '/wc-imports/wc-fulfillments-import-' . wp_generate_uuid4() . '.csv';
				file_put_contents( $staged, "a,b,c\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture write.

				ImportSession::cleanup_abandoned_file( 76, 'ghost', $staged );

				$this->assertFileDoesNotExist( $staged, 'An abandoned file on a stream wrapper must be deleted like a local one' );
			}
		);
	}

	/**
	 * Build a result in the shape FulfillmentsCsvImporter::import_chunk() returns.
	 *
	 * @param int  $consumed    Data rows the chunk processed.
	 * @param int  $created     Rows created by the chunk.
	 * @param int  $byte_offset Position the next chunk resumes from.
	 * @param bool $eof         Whether the chunk reached the end of the file.
	 * @return array<string, mixed>
	 */
	private function chunk_result( int $consumed, int $created, int $byte_offset, bool $eof = false ): array {
		return array(
			'counts'              => array(
				FulfillmentsCsvImporter::STATUS_CREATED => $created,
				FulfillmentsCsvImporter::STATUS_UPDATED => 1,
				FulfillmentsCsvImporter::STATUS_SKIPPED => 3,
				FulfillmentsCsvImporter::STATUS_FAILED  => 0,
				'notified'                              => 0,
				'skipped_duplicate'                     => 2,
				'skipped_existing'                      => 1,
			),
			'rows'                => array(
				array(
					'row'     => $byte_offset,
					'status'  => FulfillmentsCsvImporter::STATUS_CREATED,
					'message' => 'Fulfillment created.',
				),
			),
			'seen_tracking_pairs' => array( 'pair-' . $byte_offset => true ),
			'consumed'            => $consumed,
			'byte_offset'         => $byte_offset,
			'next_record_number'  => $consumed + 2,
			'eof'                 => $eof,
		);
	}

	/**
	 * @testdox record_chunk() advances processed, adds counts and stores the resume position and the last chunk's rows.
	 */
	public function test_record_chunk_persists_progress(): void {
		$session = $this->make_session( 81 );

		$this->assertTrue( $session->record_chunk( 0, $this->chunk_result( 10, 7, 400 ) ) );
		$this->assertTrue( $session->record_chunk( 10, $this->chunk_result( 5, 3, 650, true ) ) );

		$reloaded = ImportSession::load( 81, $session->token() );
		$this->assertNotNull( $reloaded );
		$this->assertSame( 15, $reloaded->processed(), 'processed is the chunk offset plus the rows it consumed' );
		$this->assertSame( 650, $reloaded->byte_offset() );
		$this->assertSame( 7, $reloaded->next_record_number() );
		$this->assertSame( 10, $reloaded->counts()[ FulfillmentsCsvImporter::STATUS_CREATED ], 'Counts of each chunk are added up' );
		$this->assertSame( 2, $reloaded->counts()[ FulfillmentsCsvImporter::STATUS_UPDATED ] );
		$this->assertSame( 6, $reloaded->counts()[ FulfillmentsCsvImporter::STATUS_SKIPPED ] );
		$this->assertSame( 4, $reloaded->counts()['skipped_duplicate'], 'Skip reasons are added up too' );
		$this->assertSame( 2, $reloaded->counts()['skipped_existing'] );
		$this->assertSame( 0, $reloaded->counts()['skipped_unchanged'], 'A reason no chunk counted is zero' );
		$this->assertSame( array( 'pair-650' => true ), $reloaded->seen_tracking_pairs(), 'The dedupe set is replaced, not merged' );
		$last = $reloaded->last_chunk();
		$this->assertSame( 10, $last['offset'] );
		$this->assertSame( $this->chunk_result( 5, 3, 650 )['rows'], $last['rows'], 'Only the last chunk keeps its rows, so a replay of it can return them' );
		$this->assertTrue( $last['eof'] );
	}

	/**
	 * @testdox record_chunk() refuses an offset other than the recorded progress, so a replayed chunk is never counted twice.
	 */
	public function test_record_chunk_refuses_an_offset_that_is_not_the_recorded_progress(): void {
		$session = $this->make_session( 82 );
		$this->assertNull( $session->last_chunk() );
		$session->record_chunk( 0, $this->chunk_result( 10, 7, 400 ) );

		$this->assertFalse( $session->record_chunk( 0, $this->chunk_result( 10, 7, 400 ) ), 'A replayed offset must be refused' );
		$this->assertFalse( $session->record_chunk( 20, $this->chunk_result( 10, 7, 800 ) ), 'An offset ahead of the progress must be refused' );

		$reloaded = ImportSession::load( 82, $session->token() );
		$this->assertSame( 10, $reloaded->processed() );
		$this->assertSame( 7, $reloaded->counts()[ FulfillmentsCsvImporter::STATUS_CREATED ] );
		$this->assertSame( 400, $reloaded->byte_offset() );
	}

	/**
	 * @testdox record_chunk() refuses an error result, a stale copy of the session, a deleted session and a lost write.
	 */
	public function test_record_chunk_refuses_what_it_cannot_store_safely(): void {
		$session = $this->make_session( 84 );
		$stale   = ImportSession::load( 84, $session->token() );

		$this->assertFalse( $session->record_chunk( 0, array( 'error' => array( 'code' => 'file_not_readable' ) ) ), 'An error result is refused' );
		$this->assertTrue( $session->record_chunk( 0, $this->chunk_result( 10, 7, 400 ) ) );
		$this->assertFalse( $stale->record_chunk( 0, $this->chunk_result( 10, 3, 999 ) ), 'A copy loaded before the stored progress moved is refused' );
		$this->assertSame( 400, ImportSession::load( 84, $session->token() )->byte_offset(), 'The stale copy cannot replace newer progress' );

		add_filter(
			'pre_update_option__transient_wc_fulfillment_import_84_' . $session->token(),
			function ( $value, $old ) {
				unset( $value );
				return $old;
			},
			10,
			2
		);
		$this->assertFalse( $session->record_chunk( 10, $this->chunk_result( 5, 1, 650 ) ), 'A lost write is reported' );
		$this->assertSame( 10, $session->processed(), 'A lost write does not advance the session in memory' );

		$gone = $this->make_session( 85 );
		$gone->delete();
		$this->assertFalse( $gone->record_chunk( 0, $this->chunk_result( 5, 1, 650 ) ), 'A deleted session is refused' );
		$this->assertNull( ImportSession::load( 85, $gone->token() ), 'A refused chunk does not bring the session back' );
	}

	/**
	 * @testdox freeze_run_settings() stores the first mapping and options and keeps them.
	 */
	public function test_freeze_run_settings_keeps_the_first_settings(): void {
		$mapping = array(
			0 => 'order_number',
			1 => 'tracking_number',
			2 => 'shipment_provider',
		);
		$session = $this->make_session( 83 );

		$this->assertTrue( $session->freeze_run_settings( $mapping, true, false ) );
		$this->assertTrue( ImportSession::load( 83, $session->token() )->freeze_run_settings( array( 0 => 'tracking_number' ), false, true ) );

		$reloaded = ImportSession::load( 83, $session->token() );
		$this->assertSame( $mapping, $reloaded->frozen_mapping(), 'The first settings are stored and a second call keeps them' );
		$this->assertTrue( $reloaded->notify_customer() );
		$this->assertFalse( $reloaded->update_existing() );
	}

	/**
	 * @testdox freeze_run_settings() rolls back a lost write, builds on a newer stored copy and refuses a deleted session.
	 */
	public function test_freeze_run_settings_writes_only_on_top_of_the_stored_session(): void {
		$mapping = array( 0 => 'order_number' );
		$session = $this->make_session( 86 );
		$keep    = function ( $value, $old ) {
			unset( $value );
			return $old;
		};
		add_filter( 'pre_update_option__transient_wc_fulfillment_import_86_' . $session->token(), $keep, 10, 2 );
		$this->assertFalse( $session->freeze_run_settings( $mapping, true, true ), 'A lost write is reported' );
		remove_filter( 'pre_update_option__transient_wc_fulfillment_import_86_' . $session->token(), $keep, 10 );
		$this->assertTrue( $session->freeze_run_settings( $mapping, true, true ) );
		$this->assertSame( $mapping, ImportSession::load( 86, $session->token() )->frozen_mapping(), 'A retry stores the settings' );

		$first  = $this->make_session( 87 );
		$second = ImportSession::load( 87, $first->token() );
		$first->freeze_run_settings( $mapping, true, true );
		$first->record_chunk( 0, $this->chunk_result( 10, 7, 400 ) );
		$this->assertTrue( $second->freeze_run_settings( array( 0 => 'tracking_number' ), false, false ) );
		$reloaded = ImportSession::load( 87, $first->token() );
		$this->assertSame( $mapping, $reloaded->frozen_mapping(), 'A stale copy does not replace the stored settings' );
		$this->assertSame( 10, $reloaded->processed(), 'A stale copy does not rewind the stored progress' );
		$this->assertSame( $mapping, $second->frozen_mapping(), 'The stale copy takes the stored settings' );

		$early = $this->make_session( 89 );
		$late  = ImportSession::load( 89, $early->token() );
		$early->freeze_run_settings( $mapping, true, false );
		$this->assertTrue( $late->record_chunk( 0, $this->chunk_result( 10, 7, 400 ) ) );
		$reloaded = ImportSession::load( 89, $early->token() );
		$this->assertSame( $mapping, $reloaded->frozen_mapping(), 'A chunk recorded by an older copy keeps the stored settings' );
		$this->assertTrue( $reloaded->notify_customer() );
		$this->assertFalse( $reloaded->update_existing() );
		$this->assertSame( 10, $reloaded->processed() );

		$gone = $this->make_session( 88 );
		$gone->delete();
		$this->assertFalse( $gone->freeze_run_settings( $mapping, true, true ), 'A deleted session is refused' );
		$this->assertNull( ImportSession::load( 88, $gone->token() ) );
	}

	/**
	 * @testdox done() is true once every row the prepare step counted is processed, not when the reader stops early.
	 *
	 * @testWith [41, false, false]
	 *           [42, false, true]
	 *           [42, true, true]
	 *           [10, true, false]
	 *
	 * @param int  $consumed Rows the recorded chunk consumed, of the 42 in the session.
	 * @param bool $eof      Whether the chunk reached the end of the file.
	 * @param bool $expected Expected result.
	 */
	public function test_done_follows_the_recorded_progress( int $consumed, bool $eof, bool $expected ): void {
		$session = $this->make_session( 90 );
		$this->assertFalse( $session->done(), 'A session without a recorded chunk is not done' );

		$this->assertTrue( $session->record_chunk( 0, $this->chunk_result( $consumed, 1, 400, $eof ) ) );

		$this->assertSame( $expected, ImportSession::load( 90, $session->token() )->done() );
	}

	/**
	 * @testdox complete() marks a finished session, releases its staged file and cleanup, and keeps the record.
	 */
	public function test_complete_releases_the_staged_file_and_keeps_the_record(): void {
		$file    = $this->make_staged_file();
		$session = $this->make_session( 91, $file );
		$args    = $this->cleanup_args( $session );

		$this->assertFalse( $session->complete(), 'A session that is not done cannot be completed' );
		$this->assertFileExists( $file );

		$this->assertTrue( $session->record_chunk( 0, $this->chunk_result( 42, 42, 900, true ) ) );

		$this->assertTrue( $session->complete() );
		$this->assertFileDoesNotExist( $file );
		$this->assertFalse( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $args, self::CLEANUP_GROUP ), 'The cleanup action must be unscheduled' );
		$reloaded = ImportSession::load( 91, $session->token() );
		$this->assertTrue( $reloaded->completed() );
		$this->assertSame( 42, $reloaded->processed(), 'The record keeps the progress of the import' );
		$this->assertFalse( $reloaded->complete(), 'A completed session is not completed twice' );
	}

	/**
	 * @testdox complete() refuses a copy of the session that was loaded before another copy completed it.
	 */
	public function test_complete_refuses_a_copy_loaded_before_the_session_was_completed(): void {
		$session = $this->make_session( 97 );
		$this->assertTrue( $session->record_chunk( 0, $this->chunk_result( 42, 42, 900, true ) ) );
		$earlier_copy = ImportSession::load( 97, $session->token() );

		$this->assertTrue( $session->complete() );
		$this->assertFalse( $earlier_copy->complete(), 'The stored session is already completed' );
		$this->assertTrue( $earlier_copy->completed(), 'The copy takes over the stored state' );
	}

	/**
	 * @testdox complete() leaves the staged file and its cleanup in place when the flag cannot be stored.
	 */
	public function test_complete_keeps_the_file_when_the_flag_cannot_be_stored(): void {
		$file    = $this->make_staged_file();
		$session = $this->make_session( 92, $file );
		$this->assertTrue( $session->record_chunk( 0, $this->chunk_result( 42, 42, 900, true ) ) );
		add_filter(
			'pre_update_option__transient_wc_fulfillment_import_92_' . $session->token(),
			function ( $value, $old ) {
				unset( $value );
				return $old;
			},
			10,
			2
		);

		$this->assertFalse( $session->complete() );
		$this->assertFalse( $session->completed() );
		$this->assertFileExists( $file );
		$this->assertIsInt( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $this->cleanup_args( $session ), self::CLEANUP_GROUP ) );
	}

	/**
	 * @testdox complete() keeps the scheduled cleanup when the staged file could not be deleted.
	 */
	public function test_complete_keeps_the_cleanup_when_the_file_cannot_be_deleted(): void {
		$file    = $this->make_staged_file();
		$session = $this->make_session( 93, $file );
		$this->assertTrue( $session->record_chunk( 0, $this->chunk_result( 42, 42, 900, true ) ) );
		// An empty path from this filter makes wp_delete_file() leave the file in place.
		add_filter( 'wp_delete_file', '__return_empty_string' );

		$completed = $session->complete();
		// Removed before tearDown() deletes the file through the same function.
		remove_filter( 'wp_delete_file', '__return_empty_string' );

		$this->assertTrue( $completed, 'The import is completed whether or not the file could be deleted' );
		$this->assertFileExists( $file );
		$this->assertIsInt( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $this->cleanup_args( $session ), self::CLEANUP_GROUP ), 'The cleanup stays scheduled for the file that is left' );
	}

	/**
	 * @testdox complete() completes the session and keeps the cleanup when deleting the staged attachment throws.
	 */
	public function test_complete_survives_a_cleanup_that_throws(): void {
		$file          = $this->make_staged_file();
		$attachment_id = wp_insert_attachment( array( 'post_mime_type' => 'text/csv' ), $file );
		$session       = ImportSession::create( 94, $file, ',', array( 'order_number' ), 1, false, true, $attachment_id );
		$this->assertTrue( $session->record_chunk( 0, $this->chunk_result( 1, 1, 30, true ) ) );
		add_action(
			'delete_attachment',
			function () {
				throw new \RuntimeException( 'A listener failed while the attachment was deleted.' );
			}
		);

		$this->assertTrue( $session->complete(), 'The session is completed although its file could not be released' );
		$this->assertFalse( doing_action( 'delete_attachment' ), 'The hook the callback threw from is taken off the stack' );
		$this->assertTrue( ImportSession::load( 94, $session->token() )->completed() );
		$this->assertIsInt( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $this->cleanup_args( $session ), self::CLEANUP_GROUP ), 'The cleanup stays scheduled for what is left' );
	}

	/**
	 * @testdox complete() keeps the cleanup when the staged attachment could not be deleted.
	 */
	public function test_complete_keeps_the_cleanup_when_the_attachment_is_left(): void {
		$file          = $this->make_staged_file();
		$attachment_id = wp_insert_attachment( array( 'post_mime_type' => 'text/csv' ), $file );
		$session       = ImportSession::create( 95, $file, ',', array( 'order_number' ), 1, false, true, $attachment_id );
		$this->assertTrue( $session->record_chunk( 0, $this->chunk_result( 1, 1, 30, true ) ) );
		add_filter( 'pre_delete_attachment', '__return_false' );

		$this->assertTrue( $session->complete() );
		$this->assertFileDoesNotExist( $file, 'Only the attachment is left' );
		$this->assertNotNull( get_post( $attachment_id ), 'The attachment is still there' );
		$this->assertIsInt( as_next_scheduled_action( ImportSession::CLEANUP_HOOK, $this->cleanup_args( $session ), self::CLEANUP_GROUP ), 'The cleanup stays scheduled for the attachment that is left' );
	}

	/**
	 * @testdox complete() refuses a session that was replaced and does not bring it back.
	 */
	public function test_complete_refuses_a_session_that_was_replaced(): void {
		$stale = $this->make_session( 96 );
		$this->assertTrue( $stale->record_chunk( 0, $this->chunk_result( 42, 42, 900, true ) ) );
		$replacement = $this->make_session( 96 );

		$this->assertFalse( $stale->complete(), 'A session that is gone cannot be completed' );
		$this->assertNull( ImportSession::load( 96, $stale->token() ), 'The replaced session is not stored again' );
		$this->assertSame( $replacement->token(), ImportSession::active_for_user( 96 )->token(), 'The replacement stays the active session' );
	}

	/**
	 * @testdox keep_alive() gives the stored session its full lifetime again and does not bring back one that is gone.
	 */
	public function test_keep_alive_extends_the_stored_session(): void {
		$session        = $this->make_session( 98 );
		$timeout_option = '_transient_timeout_wc_fulfillment_import_98_' . $session->token();
		update_option( $timeout_option, time() + 5 );

		$this->assertTrue( $session->keep_alive() );
		$this->assertGreaterThanOrEqual( time() + HOUR_IN_SECONDS - MINUTE_IN_SECONDS, (int) get_option( $timeout_option ), 'The session has a full hour again' );

		update_option( $timeout_option, time() + 5 );
		$keep_old_timeout = function ( $value, $old ) {
			unset( $value );
			return $old;
		};
		add_filter( 'pre_update_option_' . $timeout_option, $keep_old_timeout, 10, 2 );
		$this->assertFalse( $session->keep_alive(), 'A lifetime that was not renewed is reported' );
		remove_filter( 'pre_update_option_' . $timeout_option, $keep_old_timeout, 10 );

		$copy = ImportSession::load( 98, $session->token() );
		$session->delete();
		$this->assertFalse( $copy->keep_alive(), 'A session that is gone is refused' );
		$this->assertNull( ImportSession::load( 98, $session->token() ), 'A refused call does not store the session again' );
	}
}
