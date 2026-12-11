<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderSendEmail;
use Automattic\WooCommerce\Internal\Email\HeldEmails;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use WC_Unit_Test_Case;

/**
 * The order-send-email ability triggers its email itself and checks that it was sent, so held emails must not catch it.
 */
class OrderSendEmailHeldEmailsTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * Recipients of the emails sent, one entry per email.
	 *
	 * @var string[]
	 */
	private array $mails = array();

	/**
	 * Log in as an administrator and catch outgoing mail.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->isolate_extensible_abilities();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter(
			'pre_wp_mail',
			function ( $short_circuit, $atts ) {
				unset( $short_circuit );
				$this->mails[] = is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'];
				return true;
			},
			10,
			2
		);
		$this->enable_transactional_emails();
	}

	/**
	 * @testdox Should send the email at once while an ability call holds emails.
	 */
	public function test_sends_at_once_while_emails_are_held(): void {
		$order = wc_create_order();
		$order->set_billing_email( 'ana@example.com' );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$this->mails = array();

		$held_emails = wc_get_container()->get( HeldEmails::class );
		$held_emails->start();
		try {
			$result = wp_get_ability( OrderSendEmail::get_name() )->execute(
				array(
					'id'    => $order->get_id(),
					'email' => 'processing',
				)
			);
			$sent   = $this->mails;
		} finally {
			$held_emails->drop();
		}

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( array( 'ana@example.com' ), $sent );
	}
}
