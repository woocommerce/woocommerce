<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Email;

use Automattic\WooCommerce\Internal\Email\HeldEmails;
use Automattic\WooCommerce\Internal\Utilities\DatabaseTransaction;
use WC_Unit_Test_Case;

/**
 * Tests for the HeldEmails class.
 */
class HeldEmailsTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var HeldEmails
	 */
	private $sut;

	/**
	 * Names of the emails sent, in order.
	 *
	 * @var string[]
	 */
	private array $sent = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut  = new HeldEmails();
		$this->sent = array();
	}

	/**
	 * @testdox Should not hold an email when no frame is open, so the caller sends it.
	 */
	public function test_does_not_hold_without_a_frame(): void {
		$this->assertFalse( $this->sut->hold( $this->send( 'a' ) ) );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * @testdox Should send the held emails once, in order, when the outermost frame is released.
	 */
	public function test_sends_held_emails_once_on_release(): void {
		$this->sut->start();
		$this->assertTrue( $this->sut->hold( $this->send( 'a' ) ) );
		$this->sut->hold( $this->send( 'b' ) );
		$this->assertSame( array(), $this->sent, 'Nothing should go out while the frame is open.' );

		$this->sut->release();
		$this->sut->start();
		$this->sut->release();

		$this->assertSame( array( 'a', 'b' ), $this->sent );
		$this->assertFalse( $this->sut->hold( $this->send( 'c' ) ), 'No frame should stay open after the release.' );
	}

	/**
	 * @testdox Should discard the held emails when the frame is dropped.
	 */
	public function test_discards_held_emails_on_drop(): void {
		$this->sut->start();
		$this->sut->hold( $this->send( 'a' ) );

		$this->sut->drop();
		$this->sut->start();
		$this->sut->release();

		$this->assertSame( array(), $this->sent );
		$this->assertFalse( $this->sut->hold( $this->send( 'b' ) ), 'No frame should stay open after the drop.' );
	}

	/**
	 * @testdox Should hand the emails of a released nested frame to the outer frame, so they wait for its outcome.
	 *
	 * @testWith [true, ["outer", "inner"]]
	 *           [false, []]
	 *
	 * @param bool     $outer_saved Whether the outer change is saved.
	 * @param string[] $expected    Emails that should go out.
	 */
	public function test_nested_release_waits_for_the_outer_frame( bool $outer_saved, array $expected ): void {
		$this->sut->start();
		$this->sut->hold( $this->send( 'outer' ) );
		$this->sut->start();
		$this->sut->hold( $this->send( 'inner' ) );

		$this->sut->release();
		$this->assertSame( array(), $this->sent, 'The inner emails should wait for the outer frame.' );

		$outer_saved ? $this->sut->release() : $this->sut->drop();
		$this->assertSame( $expected, $this->sent );
	}

	/**
	 * @testdox Should send the emails of a frame released inside a transaction only when that transaction commits.
	 *
	 * @testWith [true, ["a"]]
	 *           [false, []]
	 *
	 * @param bool     $commit   Whether the transaction commits.
	 * @param string[] $expected Emails that should go out.
	 */
	public function test_release_waits_for_the_transaction( bool $commit, array $expected ): void {
		$sent_inside = null;
		DatabaseTransaction::run(
			function () use ( $commit, &$sent_inside ) {
				$this->sut->start();
				$this->sut->hold( $this->send( 'a' ) );
				$this->sut->release();
				$sent_inside = $this->sent;
				return $commit ? null : new \WP_Error( 'refused' );
			}
		);

		$this->assertSame( array(), $sent_inside, 'Nothing should go out before the commit.' );
		$this->assertSame( $expected, $this->sent );
	}

	/**
	 * @testdox Should keep the emails of the outer frame when a nested frame is dropped.
	 */
	public function test_nested_drop_keeps_the_outer_emails(): void {
		$this->sut->start();
		$this->sut->hold( $this->send( 'outer' ) );
		$this->sut->start();
		$this->sut->hold( $this->send( 'inner' ) );

		$this->sut->drop();
		$this->sut->release();

		$this->assertSame( array( 'outer' ), $this->sent );
	}

	/**
	 * @testdox Should log a send that throws and still send the other emails.
	 */
	public function test_logs_a_failed_send_and_sends_the_rest(): void {
		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->expects( $this->once() )
			->method( 'critical' )
			->with( $this->stringContains( 'Template exploded' ), array( 'source' => 'transactional-emails' ) );
		add_filter( 'woocommerce_logging_class', fn() => $logger );

		$this->sut->start();
		$this->sut->hold(
			static function (): void {
				throw new \RuntimeException( 'Template exploded' );
			}
		);
		$this->sut->hold( $this->send( 'b' ) );
		$this->sut->release();

		$this->assertSame( array( 'b' ), $this->sent );
	}

	/**
	 * @testdox Should send every held email before a logger that throws can stop the release.
	 */
	public function test_sends_every_email_before_logging_failures(): void {
		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->method( 'critical' )->willThrowException( new \RuntimeException( 'Logger exploded' ) );
		add_filter( 'woocommerce_logging_class', fn() => $logger );

		$this->sut->start();
		$this->sut->hold(
			static function (): void {
				throw new \RuntimeException( 'Template exploded' );
			}
		);
		$this->sut->hold( $this->send( 'b' ) );

		try {
			$this->sut->release();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Logger exploded', $e->getMessage() );
		}

		$this->assertSame( array( 'b' ), $this->sent );
	}

	/**
	 * Send that records the name of its email.
	 *
	 * @param string $name Name of the email.
	 * @return callable
	 */
	private function send( string $name ): callable {
		return function () use ( $name ): void {
			$this->sent[] = $name;
		};
	}
}
