<?php
/**
 * Per-user import session backed by a WordPress transient.
 *
 * @package Automattic\WooCommerce\Admin\Features\Fulfillments\Importer
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Admin\Features\Fulfillments\Importer;

use Automattic\WooCommerce\Internal\Admin\ImportExport\CSVUploadHelper;
defined( 'ABSPATH' ) || exit;

/**
 * Per-user import session stored in a transient.
 *
 * The prepare endpoint creates it with the staged file path, attachment ID, delimiter,
 * headers and row total, and schedules the cleanup of the staged file. The import run
 * freezes its mapping here and records each chunk's progress (processed, byte_offset,
 * counts, seen_tracking_pairs, last chunk). A finished import is marked completed and
 * its record is kept until it expires. One session is active per user at a time.
 *
 * @internal
 * @since 11.4.0
 */
final class ImportSession {

	/**
	 * Transient TTL for an in-flight import session.
	 */
	private const TTL = HOUR_IN_SECONDS;

	/**
	 * Action Scheduler hook fired to clean up an abandoned staged CSV file.
	 */
	public const CLEANUP_HOOK = 'woocommerce_fulfillments_import_session_cleanup';

	/**
	 * Grace period (in seconds) added to TTL before the cleanup action fires.
	 */
	private const CLEANUP_GRACE = 5 * MINUTE_IN_SECONDS;

	/**
	 * Prefix for session payload transients.
	 */
	private const PREFIX = 'wc_fulfillment_import_';

	/**
	 * Prefix for the per-user active-token pointer transient.
	 */
	private const INDEX_PREFIX = 'wc_fulfillment_import_active_';

	/**
	 * Owning user ID.
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * Session token (also embedded in the transient key).
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Stored payload.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Whether the last write of the payload transient succeeded.
	 *
	 * @var bool
	 */
	private bool $persisted = true;

	/**
	 * Session this one replaced when it was created, if any.
	 *
	 * @var self|null
	 */
	private ?self $replaced = null;

	/**
	 * Constructor.
	 *
	 * @param int                  $user_id User who owns the session.
	 * @param string               $token   Opaque session token.
	 * @param array<string, mixed> $data    Stored payload (see ::create()).
	 */
	private function __construct( int $user_id, string $token, array $data ) {
		$this->user_id = $user_id;
		$this->token   = $token;
		$this->data    = $data;
	}

	/**
	 * Create a fresh import session for a user, replacing any existing one.
	 *
	 * The session active at this moment is retired here (transient and cleanup action
	 * dropped) and exposed through replaced(), so the caller deletes the staged file and
	 * attachment of exactly that session. When the new session cannot be stored, or its
	 * cleanup cannot be scheduled, its record and index pointer are removed again and
	 * persisted() reports false; the caller then removes the new staged file as well.
	 *
	 * @since 11.4.0
	 *
	 * @param int                $user_id       User ID.
	 * @param string             $file          Absolute path to the staged CSV file.
	 * @param string             $delimiter     Effective delimiter (resolved by parse_headers()).
	 * @param array<int, string> $headers       Header row.
	 * @param int                $total         Number of non-blank data rows after the header.
	 * @param bool               $notify        Whether to fire customer notifications during the import run.
	 * @param bool               $update        Whether to update existing fulfillments on tracking-number match.
	 * @param int                $attachment_id Attachment post created for the staged CSV by the upload handler.
	 * @return self
	 */
	public static function create( int $user_id, string $file, string $delimiter, array $headers, int $total, bool $notify, bool $update, int $attachment_id = 0 ): self {
		$replaced = self::active_for_user( $user_id );
		if ( $replaced instanceof self ) {
			$replaced->delete();
		}

		$token = self::generate_token();
		$data  = array(
			'file'                => $file,
			'attachment_id'       => max( 0, $attachment_id ),
			'file_size'           => file_exists( $file ) ? (int) filesize( $file ) : 0,
			'file_mtime'          => file_exists( $file ) ? (int) filemtime( $file ) : 0,
			'file_head_hash'      => self::hash_file_head( $file ),
			'delimiter'           => $delimiter,
			'headers'             => array_values( array_map( 'strval', $headers ) ),
			'total'               => max( 0, $total ),
			'processed'           => 0,
			'byte_offset'         => 0,
			'notify_customer'     => $notify,
			'update_existing'     => $update,
			'seen_tracking_pairs' => array(),
			'counts'              => array(
				'created'  => 0,
				'updated'  => 0,
				'skipped'  => 0,
				'failed'   => 0,
				'notified' => 0,
			),
		);

		$session           = new self( $user_id, $token, $data );
		$session->replaced = $replaced;

		// A staged file without a scheduled cleanup would stay behind forever, so a session
		// that cannot be stored, or whose cleanup cannot be scheduled, is not kept. persist()
		// writes the index pointer even when the payload write fails, so delete() runs for both.
		if ( ! $session->persist() || ! self::schedule_cleanup( $user_id, $token, $file, max( 0, $attachment_id ), self::TTL ) ) {
			$session->delete();
			$session->persisted = false;
		}

		return $session;
	}

	/**
	 * Whether the session is stored and its cleanup is scheduled.
	 *
	 * @since 11.4.0
	 *
	 * @return bool
	 */
	public function persisted(): bool {
		return $this->persisted;
	}

	/**
	 * Session that was active for the user when this one was created.
	 *
	 * Its record and cleanup action are already gone; its staged file and attachment are
	 * left for the caller to delete.
	 *
	 * @since 11.4.0
	 *
	 * @return self|null Null when the user had no active session.
	 */
	public function replaced(): ?self {
		return $this->replaced;
	}

	/**
	 * Schedule the Action Scheduler action that removes the staged file if the session is
	 * abandoned (transient expires without the wizard ever completing the import).
	 *
	 * @param int    $user_id       User ID.
	 * @param string $token         Session token.
	 * @param string $file          Absolute path to the staged CSV.
	 * @param int    $attachment_id Attachment post created for the staged CSV.
	 * @param int    $ttl           Seconds the session transient can still live; the action
	 *                              fires after that plus the grace period.
	 * @return bool Whether the action is scheduled. True for an empty path, which has nothing to clean up.
	 */
	private static function schedule_cleanup( int $user_id, string $token, string $file, int $attachment_id, int $ttl ): bool {
		if ( '' === $file ) {
			return true;
		}
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			wc_get_logger()->error(
				sprintf( 'Action Scheduler is unavailable; the cleanup of the staged fulfillments import file %s cannot be scheduled.', $file ),
				array( 'source' => 'fulfillments-importer' )
			);
			return false;
		}

		/**
		 * Fires (via Action Scheduler) after a fulfillments import session's TTL plus a small grace
		 * window to clean up the staged CSV when the wizard never finishes the import.
		 *
		 * The action also fires while the session is still live, when a later write extended
		 * its TTL; the default handler, {@see ImportSession::handle_cleanup_hook()}, then
		 * schedules it again. Listeners that act on an abandoned session check
		 * {@see ImportSession::load()} first, which returns null once the session is gone.
		 * Action Scheduler fires the hook, so this docblock sits on the scheduling call rather
		 * than on a do_action().
		 *
		 * @since 11.4.0
		 *
		 * @param int    $user_id       User who owned the session.
		 * @param string $token         Session token.
		 * @param string $file          Absolute path to the staged CSV.
		 * @param int    $attachment_id Attachment post created for the staged CSV.
		 */
		$action_id = as_schedule_single_action(
			time() + max( 0, $ttl ) + self::CLEANUP_GRACE,
			self::CLEANUP_HOOK,
			array( $user_id, $token, $file, $attachment_id ),
			'woocommerce-fulfillments-importer'
		);

		if ( 0 === $action_id ) {
			wc_get_logger()->error(
				sprintf( 'Could not schedule the cleanup of the staged fulfillments import file %s.', $file ),
				array( 'source' => 'fulfillments-importer' )
			);
			return false;
		}

		return true;
	}

	/**
	 * Hook callback for the cleanup action.
	 *
	 * The arguments arrive from a persisted Action Scheduler payload and from anything else
	 * that fires the hook, so they are coerced before reaching the typed method below.
	 *
	 * @see ImportSession::schedule_cleanup() for the hook docblock.
	 *
	 * @since 11.4.0
	 *
	 * @param mixed $user_id       User the session belongs to.
	 * @param mixed $token         Session token.
	 * @param mixed $file          Absolute path to the staged CSV.
	 * @param mixed $attachment_id Attachment post created for the staged CSV.
	 */
	public static function handle_cleanup_hook( $user_id = 0, $token = '', $file = '', $attachment_id = 0 ): void {
		if ( ! is_scalar( $token ) || ! is_scalar( $file ) ) {
			return;
		}
		self::cleanup_abandoned_file(
			is_numeric( $user_id ) ? (int) $user_id : 0,
			(string) $token,
			(string) $file,
			is_numeric( $attachment_id ) ? (int) $attachment_id : 0
		);
	}

	/**
	 * Delete the staged CSV of a session that was never finished.
	 *
	 * Only deletes the file when the matching session transient has expired. While the
	 * session is still live (persist() slides its TTL), the cleanup is scheduled again for
	 * the remaining TTL plus the grace period.
	 *
	 * @since 11.4.0
	 *
	 * @param int    $user_id       User the session belongs to.
	 * @param string $token         Session token.
	 * @param string $file          Absolute path to the staged CSV.
	 * @param int    $attachment_id Attachment post created for the staged CSV.
	 */
	public static function cleanup_abandoned_file( int $user_id, string $token, string $file, int $attachment_id = 0 ): void {
		if ( '' === $file ) {
			return;
		}
		$payload_key = self::PREFIX . $user_id . '_' . $token;
		if ( false !== get_transient( $payload_key ) ) {
			self::schedule_cleanup( $user_id, $token, $file, $attachment_id, self::remaining_ttl( $payload_key ) );
			return;
		}

		self::delete_staged_file( $file, $attachment_id );
	}

	/**
	 * Delete a staged CSV and the attachment post created for it.
	 *
	 * This is the one place a staged file read back from stored state (a session payload or
	 * an Action Scheduler argument) is deleted, so the containment rule lives here: the path
	 * must resolve inside the wc-imports directory, and the check runs for a missing file too
	 * because the attachment delete does not need the file. An attachment is only deleted
	 * while it still points at that path, so a tampered ID cannot remove unrelated media.
	 *
	 * @since 11.4.0
	 *
	 * @param string $file          Absolute path to the staged CSV.
	 * @param int    $attachment_id Attachment post created for the staged CSV; 0 when none.
	 * @return bool False when the path was refused, true otherwise.
	 */
	public static function delete_staged_file( string $file, int $attachment_id = 0 ): bool {
		if ( '' === $file || ( ! file_exists( $file ) && $attachment_id <= 0 ) ) {
			return true;
		}

		if ( ! self::is_staged_path( $file ) ) {
			wc_get_logger()->warning(
				sprintf( 'Refusing to delete a staged fulfillments import file outside the import directory: %s', $file ),
				array( 'source' => 'fulfillments-importer' )
			);
			return false;
		}

		if ( $attachment_id > 0 && get_attached_file( $attachment_id ) === $file ) {
			wp_delete_attachment( $attachment_id, true );
		}
		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
		}
		return true;
	}

	/**
	 * Seconds left before a live session transient expires.
	 *
	 * The timeout option only exists without a persistent object cache; otherwise the
	 * full TTL is assumed, which is the latest the transient can expire.
	 *
	 * @param string $payload_key Session payload transient key.
	 * @return int
	 */
	private static function remaining_ttl( string $payload_key ): int {
		if ( wp_using_ext_object_cache() ) {
			return self::TTL;
		}
		$timeout = (int) get_option( '_transient_timeout_' . $payload_key, 0 );
		if ( $timeout <= 0 ) {
			return self::TTL;
		}
		return max( 0, min( self::TTL, $timeout - time() ) );
	}

	/**
	 * Whether a path resolves inside the wc-imports directory CSVUploadHelper stages files in.
	 *
	 * The uploads directory itself holds media the cleanup must never touch, so the check
	 * is against the import subdirectory only. A path whose file is already gone is
	 * resolved through its directory, so the cleanup can still refuse it before deleting
	 * an attachment that claims the same path. Both paths are canonicalized the same way,
	 * so an uploads directory served by a stream wrapper (S3-backed sites) is checked too.
	 *
	 * @since 11.4.0
	 *
	 * @param string $path Absolute path to check.
	 * @return bool
	 */
	public static function is_staged_path( string $path ): bool {
		if ( '' === $path ) {
			return false;
		}

		try {
			$staging_dir = self::canonical_path( wc_get_container()->get( CSVUploadHelper::class )->get_import_dir( false ) );
		} catch ( \Exception $e ) {
			return false;
		}
		$resolved = self::canonical_path( $path );
		if ( null === $staging_dir || null === $resolved ) {
			return false;
		}

		return 0 === strpos( $resolved, trailingslashit( $staging_dir ) );
	}

	/**
	 * Canonical form of a path for the staged-path check.
	 *
	 * A local path goes through realpath(), so a symlink or a dot segment cannot make a path
	 * outside wc-imports look like one inside it; a missing file is resolved through its
	 * directory. realpath() returns false for a stream wrapper path (an uploads directory on
	 * S3 reads "s3://bucket/uploads"), so that path is only normalized, and refused when it
	 * contains a dot or empty segment because nothing resolves one for a stream. The
	 * normalization is done here rather than by wp_normalize_path(), which caches its result
	 * by the raw string and collapses the "://" of a scheme whose wrapper was not registered
	 * at the time.
	 *
	 * @param string $path Absolute path or stream wrapper URL.
	 * @return string|null Path with forward slashes, or null when it cannot be resolved.
	 */
	private static function canonical_path( string $path ): ?string {
		if ( wp_is_stream( $path ) ) {
			list( $scheme, $rest ) = explode( '://', $path, 2 );

			$rest     = ltrim( (string) preg_replace( '#/+#', '/', str_replace( '\\', '/', $rest ) ), '/' );
			$segments = explode( '/', $rest );
			if ( in_array( '.', $segments, true ) || in_array( '..', $segments, true ) || in_array( '', $segments, true ) ) {
				return null;
			}
			return $scheme . '://' . $rest;
		}

		$resolved = realpath( $path );
		if ( false === $resolved ) {
			$name = wp_basename( $path );
			$dir  = realpath( dirname( $path ) );
			if ( false === $dir || '' === $name || '.' === $name || '..' === $name ) {
				return null;
			}
			$resolved = trailingslashit( $dir ) . $name;
		}

		return wp_normalize_path( $resolved );
	}

	/**
	 * Load whichever session is currently active for a user, if any.
	 *
	 * @since 11.4.0
	 *
	 * @param int $user_id User ID.
	 * @return self|null
	 */
	public static function active_for_user( int $user_id ): ?self {
		$token = get_transient( self::INDEX_PREFIX . $user_id );
		if ( ! is_string( $token ) || '' === $token ) {
			return null;
		}
		return self::load( $user_id, $token );
	}

	/**
	 * Load an existing session belonging to a user.
	 *
	 * @since 11.4.0
	 *
	 * @param int    $user_id User ID.
	 * @param string $token   Token previously returned by ::create()->token().
	 * @return self|null Null when the token is missing, expired, or owned by a different user.
	 */
	public static function load( int $user_id, string $token ): ?self {
		if ( '' === $token ) {
			return null;
		}
		$payload = get_transient( self::PREFIX . $user_id . '_' . $token );
		if ( ! is_array( $payload ) ) {
			return null;
		}
		return new self( $user_id, $token, $payload );
	}

	/**
	 * Delete the session, its index pointer and its pending cleanup action.
	 *
	 * The staged file is left in place; the caller decides whether it is still needed.
	 *
	 * @since 11.4.0
	 */
	public function delete(): void {
		delete_transient( self::PREFIX . $this->user_id . '_' . $this->token );

		// Only clear the index pointer if it still points at this session; a newer session may have replaced it.
		$current = get_transient( self::INDEX_PREFIX . $this->user_id );
		if ( $current === $this->token ) {
			delete_transient( self::INDEX_PREFIX . $this->user_id );
		}

		$this->unschedule_cleanup();
	}

	/**
	 * Unschedule the pending cleanup action of the staged file.
	 */
	private function unschedule_cleanup(): void {
		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action(
				self::CLEANUP_HOOK,
				array( $this->user_id, $this->token, $this->file(), $this->attachment_id() ),
				'woocommerce-fulfillments-importer'
			);
		}
	}

	/**
	 * Session token.
	 *
	 * @since 11.4.0
	 *
	 * @return string
	 */
	public function token(): string {
		return $this->token;
	}

	/**
	 * Absolute path to the staged CSV file.
	 *
	 * @since 11.4.0
	 *
	 * @return string
	 */
	public function file(): string {
		return (string) ( $this->data['file'] ?? '' );
	}

	/**
	 * Attachment post created for the staged CSV by the upload handler.
	 *
	 * @since 11.4.0
	 *
	 * @return int Attachment ID; 0 when the file was staged without one.
	 */
	public function attachment_id(): int {
		return max( 0, (int) ( $this->data['attachment_id'] ?? 0 ) );
	}

	/**
	 * Size of the staged CSV when the session was created, in bytes.
	 *
	 * @since 11.4.0
	 *
	 * @return int
	 */
	public function file_size(): int {
		return (int) ( $this->data['file_size'] ?? 0 );
	}

	/**
	 * Modification time of the staged CSV when the session was created.
	 *
	 * @since 11.4.0
	 *
	 * @return int Unix timestamp; 0 when unknown.
	 */
	public function file_mtime(): int {
		return (int) ( $this->data['file_mtime'] ?? 0 );
	}

	/**
	 * Hash of the first bytes of the staged CSV when the session was created.
	 *
	 * @since 11.4.0
	 *
	 * @return string Hash string; empty when the file could not be read.
	 */
	public function file_head_hash(): string {
		return (string) ( $this->data['file_head_hash'] ?? '' );
	}

	/**
	 * Hash the first 4 KB of a file, closing the size and mtime blind spot in
	 * the staged-file integrity check.
	 *
	 * @since 11.4.0
	 *
	 * @param string $file Absolute file path.
	 * @return string Hash string; empty when the file could not be read.
	 */
	public static function hash_file_head( string $file ): string {
		if ( '' === $file || ! is_readable( $file ) ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reading a staged local file head for integrity hashing.
		$handle = fopen( $file, 'rb' );
		if ( false === $handle ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See above.
		$head = fread( $handle, 4096 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		fclose( $handle );
		return false === $head ? '' : md5( $head );
	}

	/**
	 * Effective CSV delimiter for this session.
	 *
	 * @since 11.4.0
	 *
	 * @return string
	 */
	public function delimiter(): string {
		$delimiter = (string) ( $this->data['delimiter'] ?? ',' );
		return '' === $delimiter ? ',' : $delimiter;
	}

	/**
	 * Header row as parsed at prepare time.
	 *
	 * @since 11.4.0
	 *
	 * @return array<int, string>
	 */
	public function headers(): array {
		return array_values( array_map( 'strval', (array) ( $this->data['headers'] ?? array() ) ) );
	}

	/**
	 * Number of non-blank data rows after the header, as counted at prepare time.
	 *
	 * @since 11.4.0
	 *
	 * @return int
	 */
	public function total(): int {
		return (int) ( $this->data['total'] ?? 0 );
	}

	/**
	 * Cumulative processed-row count.
	 *
	 * @since 11.4.0
	 *
	 * @return int
	 */
	public function processed(): int {
		return (int) ( $this->data['processed'] ?? 0 );
	}

	/**
	 * Whether customer notifications should fire during the import run.
	 *
	 * @since 11.4.0
	 *
	 * @return bool
	 */
	public function notify_customer(): bool {
		return ! empty( $this->data['notify_customer'] );
	}

	/**
	 * Whether existing fulfillments should be updated on tracking-number match.
	 *
	 * @since 11.4.0
	 *
	 * @return bool
	 */
	public function update_existing(): bool {
		return ! empty( $this->data['update_existing'] );
	}

	/**
	 * Column mapping stored by the import run, or null until it stores one.
	 *
	 * @since 11.4.0
	 *
	 * @return array<int, string>|null CSV column index => canonical column key.
	 */
	public function frozen_mapping(): ?array {
		$mapping = $this->data['mapping'] ?? null;
		if ( ! is_array( $mapping ) ) {
			return null;
		}
		$out = array();
		foreach ( $mapping as $col => $canonical ) {
			$out[ (int) $col ] = (string) $canonical;
		}
		return $out;
	}

	/**
	 * Freeze the mapping and run options so every chunk imports under the same rules.
	 *
	 * Only the first call stores the values; later calls keep them. The stored payload is read
	 * first and this copy takes it over, so a copy loaded before another request froze the
	 * settings or recorded a chunk cannot write over them. That narrows the window for two
	 * requests freezing at once; the caller's lock closes it.
	 *
	 * @since 11.5.0
	 *
	 * @param array<int, string> $mapping CSV column index => canonical column key.
	 * @param bool               $notify  Whether to fire customer notifications.
	 * @param bool               $update  Whether to update existing fulfillments on tracking-number match.
	 * @return bool False when the session is gone or the settings could not be stored.
	 */
	public function freeze_run_settings( array $mapping, bool $notify, bool $update ): bool {
		if ( null !== $this->frozen_mapping() ) {
			return true;
		}
		$stored = get_transient( self::PREFIX . $this->user_id . '_' . $this->token );
		if ( ! is_array( $stored ) ) {
			return false;
		}
		$this->data = $stored;
		if ( null !== $this->frozen_mapping() ) {
			return true;
		}
		$this->data['mapping']         = $mapping;
		$this->data['notify_customer'] = $notify;
		$this->data['update_existing'] = $update;
		if ( $this->persist() ) {
			return true;
		}
		$this->data = $stored;
		return false;
	}

	/**
	 * Byte offset in the CSV reached by the import run.
	 *
	 * @since 11.4.0
	 *
	 * @return int
	 */
	public function byte_offset(): int {
		return (int) ( $this->data['byte_offset'] ?? 0 );
	}

	/**
	 * Physical record number of the row at byte_offset(), passed back to the reader on resume.
	 *
	 * @since 11.5.0
	 *
	 * @return int 0 until a chunk is recorded.
	 */
	public function next_record_number(): int {
		return (int) ( $this->data['next_record_number'] ?? 0 );
	}

	/**
	 * The most recently recorded chunk: its offset, per-row results and end-of-file flag.
	 *
	 * Lets a caller answer a replay of that chunk without importing its rows again.
	 *
	 * @since 11.5.0
	 *
	 * @return array{offset:int, rows:array<int, array<string, mixed>>, eof:bool}|null Null until a chunk is recorded.
	 */
	public function last_chunk(): ?array {
		$chunk = $this->data['last_chunk'] ?? null;
		if ( ! is_array( $chunk ) ) {
			return null;
		}
		return array(
			'offset' => (int) ( $chunk['offset'] ?? 0 ),
			'rows'   => is_array( $chunk['rows'] ?? null ) ? $chunk['rows'] : array(),
			'eof'    => ! empty( $chunk['eof'] ),
		);
	}

	/**
	 * Record a chunk returned by FulfillmentsCsvImporter::import_chunk() and persist the session.
	 *
	 * Only a chunk that starts at the recorded progress, in memory and in the stored payload,
	 * is accepted, so a replayed or out-of-order chunk never adds its counts twice. This
	 * protects the counts only: the caller compares the offset before importing the rows.
	 * Re-reading the payload narrows the window for two requests recording the same chunk;
	 * the caller's lock closes it. The chunk is written on top of the stored payload, so
	 * settings another copy froze are kept. The dedupe set and the resume position are
	 * replaced, and only this chunk's rows are kept, which bounds the payload.
	 *
	 * @since 11.5.0
	 *
	 * @param int                  $offset Data rows processed before this chunk; must equal processed().
	 * @param array<string, mixed> $chunk  Result of import_chunk() without an error.
	 * @return bool False for an error result, an offset that is not the recorded progress, a
	 *              session that is gone, or a payload that could not be stored.
	 */
	public function record_chunk( int $offset, array $chunk ): bool {
		if ( isset( $chunk['error'] ) || $offset !== $this->processed() ) {
			return false;
		}
		$stored = get_transient( self::PREFIX . $this->user_id . '_' . $this->token );
		if ( ! is_array( $stored ) || (int) ( $stored['processed'] ?? 0 ) !== $offset ) {
			return false;
		}
		// Build on the stored payload, which may hold settings frozen by a copy loaded later.
		$this->data = $stored;

		$counts = $this->counts();
		foreach ( array_keys( $counts ) as $key ) {
			$counts[ $key ] += (int) ( $chunk['counts'][ $key ] ?? 0 );
		}
		$rows = is_array( $chunk['rows'] ?? null ) ? array_values( $chunk['rows'] ) : array();
		$seen = $chunk['seen_tracking_pairs'] ?? array();

		$this->data['processed']           = $offset + max( 0, (int) ( $chunk['consumed'] ?? 0 ) );
		$this->data['counts']              = $counts;
		$this->data['seen_tracking_pairs'] = is_array( $seen ) ? $seen : array();
		$this->data['byte_offset']         = max( 0, (int) ( $chunk['byte_offset'] ?? 0 ) );
		$this->data['next_record_number']  = max( 0, (int) ( $chunk['next_record_number'] ?? 0 ) );
		$this->data['last_chunk']          = array(
			'offset' => $offset,
			'rows'   => $rows,
			'eof'    => ! empty( $chunk['eof'] ),
		);

		if ( $this->persist() ) {
			return true;
		}
		$this->data = $stored;
		return false;
	}

	/**
	 * Cumulative result counts recorded by the import run.
	 *
	 * @since 11.4.0
	 *
	 * @return array{created:int, updated:int, skipped:int, failed:int, notified:int}
	 */
	public function counts(): array {
		$counts = is_array( $this->data['counts'] ?? null ) ? $this->data['counts'] : array();
		return array(
			FulfillmentsCsvImporter::STATUS_CREATED => (int) ( $counts[ FulfillmentsCsvImporter::STATUS_CREATED ] ?? 0 ),
			FulfillmentsCsvImporter::STATUS_UPDATED => (int) ( $counts[ FulfillmentsCsvImporter::STATUS_UPDATED ] ?? 0 ),
			FulfillmentsCsvImporter::STATUS_SKIPPED => (int) ( $counts[ FulfillmentsCsvImporter::STATUS_SKIPPED ] ?? 0 ),
			FulfillmentsCsvImporter::STATUS_FAILED  => (int) ( $counts[ FulfillmentsCsvImporter::STATUS_FAILED ] ?? 0 ),
			'notified'                              => (int) ( $counts['notified'] ?? 0 ),
		) + $this->skip_counts( $counts );
	}

	/**
	 * The per-reason skip totals, as whole numbers and in a fixed key order.
	 *
	 * @param array<string, mixed> $counts Stored counts.
	 * @return array<string, int>
	 */
	private function skip_counts( array $counts ): array {
		$totals = array();
		foreach ( FulfillmentsCsvImporter::SKIP_COUNT_KEYS as $key ) {
			$totals[ $key ] = (int) ( $counts[ $key ] ?? 0 );
		}

		return $totals;
	}

	/**
	 * The stored counts plus an empty rows list, in the shape the import run reports.
	 *
	 * Rows are left empty here; the rows of the last recorded chunk are in last_chunk().
	 *
	 * @since 11.4.0
	 *
	 * @return array<string, mixed>
	 */
	public function summary(): array {
		return array_merge( $this->counts(), array( 'rows' => array() ) );
	}

	/**
	 * Write the stored session again so it does not expire while a chunk is imported.
	 *
	 * A session expires an hour after its last write. A chunk that starts just before
	 * that would write its rows and then find no session to record them on. The stored
	 * payload replaces this copy, so the caller checks the progress after this call.
	 *
	 * @since 11.5.0
	 *
	 * @return bool False when the session is gone, could not be stored, or did not get its lifetime renewed.
	 */
	public function keep_alive(): bool {
		$payload_key = self::PREFIX . $this->user_id . '_' . $this->token;
		$stored      = get_transient( $payload_key );
		if ( ! is_array( $stored ) ) {
			return false;
		}
		$this->data = $stored;
		if ( ! $this->persist() ) {
			return false;
		}
		// set_transient() does not report a failed timeout write, so the lifetime is read back.
		return self::remaining_ttl( $payload_key ) > self::TTL - MINUTE_IN_SECONDS;
	}

	/**
	 * Whether every data row the prepare step counted has been processed.
	 *
	 * The end of the file alone does not end the import: a reader that stops before the
	 * counted rows hit a read failure, and the rows it did not reach are still expected.
	 *
	 * @since 11.5.0
	 *
	 * @return bool
	 */
	public function done(): bool {
		return $this->processed() >= $this->total();
	}

	/**
	 * Whether the session was marked completed.
	 *
	 * The staged file is released after this flag is stored, so the flag does not prove the
	 * file is gone: a file that could not be deleted is left to its scheduled cleanup.
	 *
	 * @since 11.5.0
	 *
	 * @return bool
	 */
	public function completed(): bool {
		return ! empty( $this->data['completed'] );
	}

	/**
	 * Mark a finished import as completed and release its staged file.
	 *
	 * The record itself is kept until it expires or the user's next upload replaces it, so
	 * a request that repeats the last chunk can still be answered. The flag is stored
	 * first: when that fails the file and its scheduled cleanup stay, and a later call
	 * can complete the session. The stored payload is read first, as record_chunk() does,
	 * so a copy of a session that was replaced or deleted cannot store it again.
	 *
	 * @since 11.5.0
	 *
	 * @return bool True when this call completed the session; false when it was already
	 *              completed, is not done yet, is gone, or the flag could not be stored.
	 */
	public function complete(): bool {
		if ( $this->completed() || ! $this->done() ) {
			return false;
		}
		$stored = get_transient( self::PREFIX . $this->user_id . '_' . $this->token );
		if ( ! is_array( $stored ) ) {
			return false;
		}
		$this->data = $stored;
		if ( $this->completed() ) {
			return false;
		}

		$this->data['completed'] = true;
		if ( ! $this->persist() ) {
			unset( $this->data['completed'] );
			return false;
		}

		// The import is completed either way; what could not be deleted keeps a cleanup.
		$this->release_staged_file();
		return true;
	}

	/**
	 * Delete the staged file of a session that no longer needs it, and its attachment.
	 *
	 * For a completed session and for one that was replaced. When the file and the
	 * attachment are gone the scheduled cleanup goes too. When something is left, because
	 * a delete failed or a callback threw, a cleanup stays scheduled and tries again later.
	 *
	 * @since 11.5.0
	 *
	 * @return bool Whether the file and its attachment are gone.
	 */
	public function release_staged_file(): bool {
		$hook_depth = count( $GLOBALS['wp_current_filter'] );
		try {
			self::delete_staged_file( $this->file(), $this->attachment_id() );
		} catch ( \Throwable $e ) {
			// WordPress leaves the hook on the stack when a callback throws.
			array_splice( $GLOBALS['wp_current_filter'], $hook_depth );
			wc_get_logger()->error(
				sprintf( 'The staged file of fulfillments import session %1$s could not be released: %2$s', $this->token, $e->getMessage() ),
				array( 'source' => 'fulfillments-importer' )
			);
		}

		$attachment_left = $this->attachment_id() > 0 && null !== get_post( $this->attachment_id() );
		if ( ! file_exists( $this->file() ) && ! $attachment_left ) {
			$this->unschedule_cleanup();
			return true;
		}

		// A path outside the import directory is never deleted, so it gets no cleanup either.
		$args = array( $this->user_id, $this->token, $this->file(), $this->attachment_id() );
		if (
			self::is_staged_path( $this->file() )
			&& function_exists( 'as_next_scheduled_action' )
			&& false === as_next_scheduled_action( self::CLEANUP_HOOK, $args, 'woocommerce-fulfillments-importer' )
		) {
			self::schedule_cleanup( $this->user_id, $this->token, $this->file(), $this->attachment_id(), 0 );
		}
		return false;
	}

	/**
	 * Tracking-number pairs already seen by the import run, used for deduplication.
	 *
	 * @since 11.4.0
	 *
	 * @return array<string, true>
	 */
	public function seen_tracking_pairs(): array {
		$seen = $this->data['seen_tracking_pairs'] ?? array();
		return is_array( $seen ) ? $seen : array();
	}

	/**
	 * Owning user ID.
	 *
	 * @since 11.4.0
	 *
	 * @return int
	 */
	public function user_id(): int {
		return $this->user_id;
	}

	/**
	 * Persist the current payload back to its transient.
	 *
	 * The payload and the index pointer are both rewritten on every call, so their TTLs
	 * slide together. set_transient() returns false when the stored value is unchanged
	 * even though it still extends the timeout, so a false result is confirmed by reading
	 * the transient back before it is treated as a lost write.
	 *
	 * @return bool Whether the payload is stored.
	 */
	private function persist(): bool {
		$payload_key = self::PREFIX . $this->user_id . '_' . $this->token;

		$stored = set_transient( $payload_key, $this->data, self::TTL );
		if ( ! $stored ) {
			$stored = get_transient( $payload_key ) === $this->data;
		}

		set_transient( self::INDEX_PREFIX . $this->user_id, $this->token, self::TTL );

		if ( ! $stored ) {
			wc_get_logger()->error(
				sprintf(
					'Fulfillments import session %s could not be persisted.',
					$this->token
				),
				array( 'source' => 'fulfillments-importer' )
			);
		}

		$this->persisted = (bool) $stored;
		return $this->persisted;
	}

	/**
	 * Generate an opaque session token.
	 *
	 * @return string
	 */
	private static function generate_token(): string {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			return (string) wp_generate_uuid4();
		}
	}
}
