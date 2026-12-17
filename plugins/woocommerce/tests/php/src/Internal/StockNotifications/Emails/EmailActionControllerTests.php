<?php

declare( strict_types = 1 );
namespace Automattic\WooCommerce\Tests\Internal\StockNotifications\Emails;

use Automattic\WooCommerce\Internal\StockNotifications\Config;
use Automattic\WooCommerce\Internal\StockNotifications\Emails\EmailActionController;
use Automattic\WooCommerce\Internal\StockNotifications\Emails\EmailManager;
use Automattic\WooCommerce\Internal\StockNotifications\Enums\NotificationCancellationSource;
use Automattic\WooCommerce\Internal\StockNotifications\Notification;
use Automattic\WooCommerce\Internal\StockNotifications\Factory;
use Automattic\WooCommerce\Internal\StockNotifications\Enums\NotificationStatus;
use Automattic\WooCommerce\Tests\Internal\StockNotifications\StockNotificationsFeatureTrait;
use WC_Helper_Product;

/**
 * EmailActionControllerTests tests.
 */
class EmailActionControllerTests extends \WC_Unit_Test_Case {

	use StockNotificationsFeatureTrait;

	/**
	 * The System Under Test.
	 *
	 * @var EmailActionController
	 */
	private $sut;

	/**
	 * Mock email manager.
	 *
	 * @var EmailManager&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $email_manager;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->enable_stock_notifications_feature();

		// Intercept redirects so headers aren't emitted, and throw so the trailing `exit;`
		// in production code never runs during the test.
		add_filter( 'wp_redirect', array( $this, 'intercept_redirect' ) );

		$this->email_manager = $this->createMock( EmailManager::class );
		$this->sut           = new EmailActionController();
		$this->sut->init( $this->email_manager );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		$this->restore_stock_notifications_feature_option();
		parent::tearDown();
	}

	/**
	 * `wp_redirect` filter callback that throws so the SUT's trailing `exit;`
	 * never executes and the test can still assert state after the method.
	 *
	 * @param string $location Redirect target.
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	public function intercept_redirect( string $location ): void {
		throw new \RuntimeException( 'wp_redirect intercepted: ' . esc_url_raw( $location ) );
	}

	/**
	 * Persist a notification with a single action-key meta entry.
	 *
	 * @param string $status     Initial NotificationStatus value to set on the notification.
	 * @param string $meta_key   Meta key to store the action key under (e.g. 'verification_action_key').
	 * @param string $stored_key Already-formatted key value (caller hashes/timestamps as needed).
	 * @return int Saved notification id.
	 */
	private function arrange_notification( string $status, string $meta_key, string $stored_key ): int {
		$product      = WC_Helper_Product::create_simple_product();
		$notification = new Notification();
		$notification->set_product_id( $product->get_id() );
		$notification->set_status( $status );
		$notification->set_user_email( 'test@example.com' );
		$notification->update_meta_data( $meta_key, $stored_key );
		return $notification->save();
	}

	/**
	 * Run an email action request and assert it ends in a redirect.
	 *
	 * @param int    $id     Notification id.
	 * @param string $key    Action key sent with the request.
	 * @param string $action Email action: 'verify' or 'unsubscribe'.
	 */
	private function assert_request_redirects( int $id, string $key, string $action ): void {
		try {
			$this->sut->validate_and_maybe_process_request( $id, $key, $action );
			$this->fail( 'Expected redirect to be intercepted via exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wp_redirect intercepted', $e->getMessage() );
		}
	}

	/**
	 * @testdox Should set notification status to active when verification key matches.
	 */
	public function test_process_verification_action_sets_status_active() {
		$id = $this->arrange_notification(
			NotificationStatus::PENDING,
			'verification_action_key',
			time() . ':' . wp_fast_hash( 'test' )
		);

		try {
			$this->sut->validate_and_maybe_process_request( $id, 'test', 'verify' );
			$this->fail( 'Expected redirect to be intercepted via exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wp_redirect intercepted', $e->getMessage() );
		}

		$this->assertEquals( NotificationStatus::ACTIVE, Factory::get_notification( $id )->get_status() );
	}

	/**
	 * @testdox Should send the verified email after a successful verification.
	 */
	public function test_verified_email_sent_after_successful_verification() {
		$id = $this->arrange_notification(
			NotificationStatus::PENDING,
			'verification_action_key',
			time() . ':' . wp_fast_hash( 'test' )
		);

		$this->email_manager
			->expects( $this->once() )
			->method( 'send_verified_email' )
			->with(
				$this->callback(
					static function ( $arg ) use ( $id ) {
						return $arg instanceof Notification && $arg->get_id() === $id;
					}
				)
			);

		try {
			$this->sut->validate_and_maybe_process_request( $id, 'test', 'verify' );
			$this->fail( 'Expected redirect to be intercepted via exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wp_redirect intercepted', $e->getMessage() );
		}
	}

	/**
	 * @testdox Should not send the verified email when the verification key is invalid.
	 */
	public function test_verified_email_not_sent_when_verification_key_invalid() {
		$id = $this->arrange_notification(
			NotificationStatus::PENDING,
			'verification_action_key',
			time() . ':' . wp_fast_hash( 'correct' )
		);

		$this->email_manager
			->expects( $this->never() )
			->method( 'send_verified_email' );

		$this->assert_request_redirects( $id, 'wrong-key', 'verify' );
	}

	/**
	 * @testdox Should only dispatch the verified email once when the same verification URL is hit repeatedly.
	 */
	public function test_verified_email_sent_only_once_on_repeated_verification_hits() {
		$product      = WC_Helper_Product::create_simple_product();
		$notification = new Notification();
		$notification->set_product_id( $product->get_id() );
		$notification->set_status( NotificationStatus::PENDING );
		$notification->set_user_email( 'test@example.com' );
		$key = time() . ':' . wp_fast_hash( 'test' );
		$notification->update_meta_data( 'verification_action_key', $key );
		$id = $notification->save();

		$this->email_manager
			->expects( $this->once() )
			->method( 'send_verified_email' );

		// First hit transitions PENDING -> ACTIVE and dispatches the verified email. The
		// trailing redirect throws via the intercept filter so the SUT's `exit;` is skipped.
		try {
			$this->sut->validate_and_maybe_process_request( $id, 'test', 'verify' );
			$this->fail( 'Expected redirect to be intercepted via exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wp_redirect intercepted', $e->getMessage() );
		}

		// Second hit (double-click, email prefetch, bot) must short-circuit without re-dispatch.
		$this->assert_request_redirects( $id, 'test', 'verify' );
	}

	/**
	 * @testdox Should set notification status to cancelled and cancellation source to user on unsubscribe from $status.
	 * @dataProvider provide_cancellable_statuses
	 *
	 * @param string $status Initial notification status.
	 */
	public function test_process_unsubscribe_action_sets_status_cancelled( $status ) {
		$id = $this->arrange_notification(
			$status,
			'unsubscribe_action_key',
			wp_fast_hash( 'test' )
		);

		try {
			$this->sut->validate_and_maybe_process_request( $id, 'test', 'unsubscribe' );
			$this->fail( 'Expected redirect to be intercepted via exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wp_redirect intercepted', $e->getMessage() );
		}

		$updated = Factory::get_notification( $id );
		$this->assertEquals( NotificationStatus::CANCELLED, $updated->get_status() );
		$this->assertEquals( NotificationCancellationSource::USER, $updated->get_cancellation_source() );
	}

	/**
	 * Statuses an unsubscribe link can cancel.
	 *
	 * @return array
	 */
	public function provide_cancellable_statuses() {
		return array(
			'active'  => array( NotificationStatus::ACTIVE ),
			'pending' => array( NotificationStatus::PENDING ),
		);
	}

	/**
	 * @testdox Should leave a sent notification unchanged and show a neutral notice on unsubscribe.
	 */
	public function test_process_unsubscribe_action_leaves_sent_notification_unchanged() {
		$id           = $this->arrange_notification( NotificationStatus::SENT, 'unsubscribe_action_key', wp_fast_hash( 'test' ) );
		$notification = Factory::get_notification( $id );
		$notification->set_date_notified( time() - DAY_IN_SECONDS );
		$notification->save();
		$date_notified = Factory::get_notification( $id )->get_date_notified();

		try {
			$this->sut->validate_and_maybe_process_request( $id, 'test', 'unsubscribe' );
			$this->fail( 'Expected redirect to be intercepted via exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wp_redirect intercepted', $e->getMessage() );
		}

		$updated = Factory::get_notification( $id );
		$this->assertEquals( NotificationStatus::SENT, $updated->get_status() );
		$this->assertNotNull( $date_notified );
		$this->assertEquals( $date_notified->getTimestamp(), $updated->get_date_notified()->getTimestamp() );
		$this->assertNull( $updated->get_date_cancelled() );
		$this->assertSame( 1, wc_notice_count( 'notice' ) );
		$this->assertSame( 0, wc_notice_count( 'success' ) );
	}

	/**
	 * @testdox Should leave a cancelled notification unchanged and show a neutral notice on unsubscribe.
	 */
	public function test_process_unsubscribe_action_leaves_cancelled_notification_unchanged() {
		$id           = $this->arrange_notification( NotificationStatus::CANCELLED, 'unsubscribe_action_key', wp_fast_hash( 'test' ) );
		$notification = Factory::get_notification( $id );
		$notification->set_cancellation_source( NotificationCancellationSource::ADMIN );
		$notification->save();

		try {
			$this->sut->validate_and_maybe_process_request( $id, 'test', 'unsubscribe' );
			$this->fail( 'Expected redirect to be intercepted via exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wp_redirect intercepted', $e->getMessage() );
		}

		$updated = Factory::get_notification( $id );
		$this->assertEquals( NotificationStatus::CANCELLED, $updated->get_status() );
		$this->assertEquals( NotificationCancellationSource::ADMIN, $updated->get_cancellation_source() );
		$this->assertSame( 1, wc_notice_count( 'notice' ) );
		$this->assertSame( 0, wc_notice_count( 'success' ) );
	}

	/**
	 * @testdox Should show an error notice and leave the notification pending when the verification key is garbage.
	 */
	public function test_process_verification_action_with_invalid_key_leaves_status_pending() {
		$id = $this->arrange_notification(
			NotificationStatus::PENDING,
			'verification_action_key',
			time() . ':' . wp_fast_hash( 'real-key' )
		);

		$this->assert_request_redirects( $id, 'wrong-key', 'verify' );

		$this->assertEquals( NotificationStatus::PENDING, Factory::get_notification( $id )->get_status() );
		$this->assertSame( 1, wc_notice_count( 'error' ) );
		$this->assertSame( 0, wc_notice_count( 'success' ) );
	}

	/**
	 * @testdox Should show an error notice and leave the notification pending when the link was superseded by a resend.
	 */
	public function test_process_verification_action_with_superseded_key_leaves_status_pending() {
		$id = $this->arrange_notification(
			NotificationStatus::PENDING,
			'verification_action_key',
			time() . ':' . wp_fast_hash( 'first-email-key' )
		);
		// Resending the verification email rotates the stored key.
		Factory::get_notification( $id )->get_verification_key( true );

		$this->assert_request_redirects( $id, 'first-email-key', 'verify' );

		$this->assertEquals( NotificationStatus::PENDING, Factory::get_notification( $id )->get_status() );
		$this->assertSame( 1, wc_notice_count( 'error' ) );
		$this->assertSame( 0, wc_notice_count( 'success' ) );
	}

	/**
	 * @testdox Should show an error notice and leave the notification pending when the verification link has expired.
	 */
	public function test_process_verification_action_with_expired_key_leaves_status_pending() {
		$id = $this->arrange_notification(
			NotificationStatus::PENDING,
			'verification_action_key',
			( time() - Config::get_verification_expiration_time_threshold() - MINUTE_IN_SECONDS ) . ':' . wp_fast_hash( 'test' )
		);

		$this->email_manager
			->expects( $this->never() )
			->method( 'send_verified_email' );

		$this->assert_request_redirects( $id, 'test', 'verify' );

		$this->assertEquals( NotificationStatus::PENDING, Factory::get_notification( $id )->get_status() );
		$this->assertSame( 1, wc_notice_count( 'error' ) );
		$this->assertSame( 0, wc_notice_count( 'success' ) );
	}

	/**
	 * @testdox Should show a neutral notice and leave the notification unchanged when it is already verified.
	 */
	public function test_process_verification_action_on_already_verified_notification_leaves_it_unchanged() {
		$id           = $this->arrange_notification( NotificationStatus::ACTIVE, 'verification_action_key', time() . ':' . wp_fast_hash( 'test' ) );
		$notification = Factory::get_notification( $id );
		$notification->set_date_confirmed( time() - DAY_IN_SECONDS );
		$notification->save();
		$date_confirmed = Factory::get_notification( $id )->get_date_confirmed();

		$this->email_manager
			->expects( $this->never() )
			->method( 'send_verified_email' );

		$this->assert_request_redirects( $id, 'test', 'verify' );

		$updated = Factory::get_notification( $id );
		$this->assertEquals( NotificationStatus::ACTIVE, $updated->get_status() );
		$this->assertNotNull( $date_confirmed );
		$this->assertEquals( $date_confirmed->getTimestamp(), $updated->get_date_confirmed()->getTimestamp() );
		$this->assertSame( 1, wc_notice_count( 'notice' ) );
		$this->assertSame( 0, wc_notice_count( 'success' ) );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
	}

	/**
	 * @testdox Should report an already-verified sign-up as verified even after its verification link has expired.
	 */
	public function test_process_verification_action_on_already_verified_notification_with_expired_key_reports_verified() {
		$id = $this->arrange_notification(
			NotificationStatus::ACTIVE,
			'verification_action_key',
			( time() - Config::get_verification_expiration_time_threshold() - MINUTE_IN_SECONDS ) . ':' . wp_fast_hash( 'test' )
		);

		$this->email_manager
			->expects( $this->never() )
			->method( 'send_verified_email' );

		$this->assert_request_redirects( $id, 'test', 'verify' );

		$this->assertEquals( NotificationStatus::ACTIVE, Factory::get_notification( $id )->get_status() );
		$this->assertSame( 1, wc_notice_count( 'notice' ) );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
	}

	/**
	 * @testdox Should show a generic error notice when the $action link points at a notification that no longer exists.
	 * @dataProvider provider_email_actions
	 *
	 * @param string $action Email action: 'verify' or 'unsubscribe'.
	 */
	public function test_process_action_with_missing_notification_shows_error_notice( string $action ) {
		$this->assert_request_redirects( PHP_INT_MAX, 'any-key', $action );

		$this->assertSame( 1, wc_notice_count( 'error' ) );
		$this->assertSame( 0, wc_notice_count( 'success' ) );
	}

	/**
	 * Email actions that reach the shopper via a link.
	 *
	 * @return array[]
	 */
	public function provider_email_actions(): array {
		return array(
			array( 'verify' ),
			array( 'unsubscribe' ),
		);
	}

	/**
	 * @testdox Should show an error notice and leave the notification unchanged when the unsubscribe key is garbage.
	 */
	public function test_process_unsubscribe_action_with_invalid_key_leaves_notification_unchanged() {
		$id = $this->arrange_notification( NotificationStatus::ACTIVE, 'unsubscribe_action_key', wp_fast_hash( 'real-key' ) );

		$this->assert_request_redirects( $id, 'wrong-key', 'unsubscribe' );

		$updated = Factory::get_notification( $id );
		$this->assertEquals( NotificationStatus::ACTIVE, $updated->get_status() );
		$this->assertNull( $updated->get_date_cancelled() );
		$this->assertSame( 1, wc_notice_count( 'error' ) );
		$this->assertSame( 0, wc_notice_count( 'success' ) );
	}

	/**
	 * An `unsubscribe` action routed against a notification that only has a
	 * verification key must not cancel the notification.
	 */
	public function test_process_unsubscribe_action_with_only_verification_key_does_not_cancel() {
		// Only a verification key is stored — the unsubscribe_action_key meta
		// is deliberately empty to simulate a mis-routed link.
		$id = $this->arrange_notification(
			NotificationStatus::ACTIVE,
			'verification_action_key',
			time() . ':' . wp_fast_hash( 'test' )
		);

		$this->assert_request_redirects( $id, 'test', 'unsubscribe' );

		$this->assertEquals( NotificationStatus::ACTIVE, Factory::get_notification( $id )->get_status() );
	}

	/**
	 * Calling with a zero/missing notification id must early-return without
	 * error.
	 */
	public function test_process_action_with_missing_notification_id_handles_gracefully() {
		// The guard in validate_and_maybe_process_request short-circuits when
		// the id is 0; no side-effect to assert, so suppress PHPUnit's risky
		// warning without a no-op assertion.
		$this->expectNotToPerformAssertions();

		$this->sut->validate_and_maybe_process_request( 0, 'any-key', 'verify' );
	}

	/**
	 * Unknown action tokens must no-op rather than running either the verify
	 * or unsubscribe code paths.
	 */
	public function test_process_action_with_unknown_token_does_not_mutate_notification() {
		$id = $this->arrange_notification(
			NotificationStatus::PENDING,
			'verification_action_key',
			time() . ':' . wp_fast_hash( 'test' )
		);

		$this->sut->validate_and_maybe_process_request( $id, 'test', 'bogus-action' );

		$this->assertEquals( NotificationStatus::PENDING, Factory::get_notification( $id )->get_status() );
	}

	/**
	 * An empty \$action is a caller-side bug (missing argument) that must
	 * short-circuit before the switch; asserted separately from the
	 * unknown-token branch, which takes the `default:` debug-log path.
	 */
	public function test_process_action_with_empty_action_early_returns() {
		$id = $this->arrange_notification(
			NotificationStatus::PENDING,
			'verification_action_key',
			time() . ':' . wp_fast_hash( 'test' )
		);

		$this->sut->validate_and_maybe_process_request( $id, 'test', '' );

		$this->assertEquals( NotificationStatus::PENDING, Factory::get_notification( $id )->get_status() );
	}

	/**
	 * Persist a sign-up the Back In Stock Notifications extension moved from one of its own.
	 *
	 * @param string $status     Notification status.
	 * @param string $meta_key   Meta key of the action key.
	 * @param string $stored_key Already-formatted key value.
	 * @param int    $legacy_id  The extension's sign-up id.
	 * @return int Saved notification id.
	 */
	private function arrange_moved_notification( string $status, string $meta_key, string $stored_key, int $legacy_id ): int {
		$id           = $this->arrange_notification( $status, $meta_key, $stored_key );
		$notification = Factory::get_notification( $id );
		$notification->update_meta_data( '_wc_bis_core_migration_legacy_id_' . $legacy_id, (string) $legacy_id );
		$notification->save();
		return $id;
	}

	/**
	 * Run a legacy email link request with the given query args.
	 *
	 * @param array $query Query args of the extension's email link.
	 * @return bool Whether the request ended in a redirect.
	 */
	private function run_legacy_request( array $query ): bool {
		$_GET = $query;
		try {
			$this->sut->maybe_process_legacy_email_action();
			return false;
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'wp_redirect intercepted', $e->getMessage() );
			return true;
		} finally {
			$_GET = array();
		}
	}

	/**
	 * @testdox The extension's unsubscribe link cancels the sign-up it moved to WooCommerce.
	 */
	public function test_legacy_unsubscribe_link_cancels_moved_notification(): void {
		$id = $this->arrange_moved_notification( NotificationStatus::ACTIVE, 'unsubscribe_action_key', wp_fast_hash( 'legacy-hash' ), 41 );

		$redirected = $this->run_legacy_request(
			array(
				'bis_unsub'     => base64_encode( 'legacy-hash' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'bis_unsub_ref' => 'confirmation',
				'bis_unsub_id'  => '41',
			)
		);

		$this->assertTrue( $redirected );
		$notification = Factory::get_notification( $id );
		$this->assertSame( NotificationStatus::CANCELLED, $notification->get_status() );
		$this->assertSame( NotificationCancellationSource::USER, $notification->get_cancellation_source() );
	}

	/**
	 * @testdox The extension's verify link activates the pending sign-up it moved to WooCommerce.
	 */
	public function test_legacy_verify_link_activates_moved_notification(): void {
		$id = $this->arrange_moved_notification( NotificationStatus::PENDING, 'verification_action_key', time() . ':' . wp_fast_hash( 'legacy-hash' ), 42 );

		$this->email_manager->expects( $this->once() )->method( 'send_verified_email' );

		$redirected = $this->run_legacy_request(
			array(
				'bis_ver'      => base64_encode( 'legacy-hash' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'bis_ver_id'   => '42',
				'bis_ver_code' => '123456',
			)
		);

		$this->assertTrue( $redirected );
		$this->assertSame( NotificationStatus::ACTIVE, Factory::get_notification( $id )->get_status() );
	}

	/**
	 * @testdox The extension's link with a wrong key leaves the moved sign-up unchanged.
	 */
	public function test_legacy_link_with_wrong_key_leaves_moved_notification_unchanged(): void {
		$id = $this->arrange_moved_notification( NotificationStatus::ACTIVE, 'unsubscribe_action_key', wp_fast_hash( 'legacy-hash' ), 43 );

		$redirected = $this->run_legacy_request(
			array(
				'bis_unsub'    => base64_encode( 'wrong-hash' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'bis_unsub_id' => '43',
			)
		);

		$this->assertTrue( $redirected );
		$this->assertSame( NotificationStatus::ACTIVE, Factory::get_notification( $id )->get_status() );
		$this->assertSame( 1, wc_notice_count( 'error' ) );
	}

	/**
	 * @testdox The extension's link for a sign-up that wasn't moved is left to the extension.
	 */
	public function test_legacy_link_for_unmoved_notification_does_nothing(): void {
		$id = $this->arrange_moved_notification( NotificationStatus::ACTIVE, 'unsubscribe_action_key', wp_fast_hash( 'legacy-hash' ), 44 );

		$redirected = $this->run_legacy_request(
			array(
				'bis_unsub'    => base64_encode( 'legacy-hash' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'bis_unsub_id' => '999',
			)
		);

		$this->assertFalse( $redirected );
		$this->assertSame( NotificationStatus::ACTIVE, Factory::get_notification( $id )->get_status() );
		$this->assertSame( 0, wc_notice_count() );
	}
}
