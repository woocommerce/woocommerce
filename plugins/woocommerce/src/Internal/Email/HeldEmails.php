<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Email;

use Automattic\WooCommerce\Internal\Utilities\DatabaseTransaction;

/**
 * Transactional emails held until the ability call that triggered them saves its change, and dropped if it rolls back.
 *
 * Emails go out when the outermost ability call ends, not when a transaction the caller opened around it commits.
 *
 * @internal
 * @since 11.5.0
 */
final class HeldEmails {

	/**
	 * Open frames, innermost last. Each holds the sends of its emails, oldest first.
	 *
	 * @var array<int, array<int, callable>>
	 */
	private array $frames = array();

	/**
	 * Open a frame. Every start() must be followed by one release() or drop().
	 */
	public function start(): void {
		$this->frames[] = array();
	}

	/**
	 * Hold an email in the innermost frame.
	 *
	 * @param callable $send Sends or queues the email.
	 * @return bool False when no frame is open, so the caller sends the email itself.
	 */
	public function hold( callable $send ): bool {
		if ( empty( $this->frames ) ) {
			return false;
		}
		$this->frames[ array_key_last( $this->frames ) ][] = $send;
		return true;
	}

	/**
	 * Close the innermost frame and keep its emails. They move to the frame around it, or go out when it was the
	 * outermost one. Inside an open DatabaseTransaction::run(), they go out once it commits.
	 */
	public function release(): void {
		$sends = array_pop( $this->frames ) ?? array();
		if ( ! empty( $this->frames ) ) {
			$outer                  = array_key_last( $this->frames );
			$this->frames[ $outer ] = array_merge( $this->frames[ $outer ], $sends );
			return;
		}

		DatabaseTransaction::after_commit( fn() => $this->send_all( $sends ) );
	}

	/**
	 * Run every send, then log the ones that threw.
	 *
	 * @param array<int, callable> $sends Sends, oldest first.
	 */
	private function send_all( array $sends ): void {
		$failures = array();
		foreach ( $sends as $send ) {
			try {
				$send();
			} catch ( \Throwable $e ) {
				$failures[] = $e->getMessage();
			}
		}
		foreach ( $failures as $message ) {
			wc_get_logger()->critical( 'Held transactional email failed: ' . $message, array( 'source' => 'transactional-emails' ) );
		}
	}

	/**
	 * Close the innermost frame and discard its emails, because its change rolled back.
	 */
	public function drop(): void {
		array_pop( $this->frames );
	}
}
