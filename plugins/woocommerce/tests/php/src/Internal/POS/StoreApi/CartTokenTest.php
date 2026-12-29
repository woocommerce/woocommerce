<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Internal\POS\StoreApi\CartToken;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken;
use WC_Unit_Test_Case;

/**
 * Tests for the CartToken class.
 */
class CartTokenTest extends WC_Unit_Test_Case {

	private const SESSION_ID = 't_0123456789abcdef0123456789abcd';

	/**
	 * @testdox Should read back the session and expiration a POS token was created for.
	 */
	public function test_reads_back_its_own_token(): void {
		$expiration = time() + 600;

		$session = CartToken::get_session( CartToken::create( self::SESSION_ID, $expiration ) );

		$this->assertSame(
			array(
				'session_id' => self::SESSION_ID,
				'expiration' => $expiration,
			),
			$session
		);
	}

	/**
	 * @testdox Should give a new cart about six hours, not the web cart's two days.
	 */
	public function test_new_cart_expires_in_six_hours(): void {
		$this->assertEqualsWithDelta( time() + 6 * HOUR_IN_SECONDS, CartToken::get_new_expiration(), 5 );
	}

	/**
	 * @testdox Should refuse a token that is not a valid POS cart token: $_dataName.
	 * @dataProvider provide_refused_tokens
	 *
	 * @param callable $make_token Builds the token.
	 */
	public function test_refuses_other_tokens( callable $make_token ): void {
		$this->assertNull( CartToken::get_session( $make_token() ) );
	}

	/**
	 * Tokens POS must refuse.
	 *
	 * @return array<string, array{callable}>
	 */
	public function provide_refused_tokens(): array {
		return array(
			'web cart token'          => array(
				static function () {
					return CartTokenUtils::get_cart_token( self::SESSION_ID );
				},
			),
			'cart link token'         => array(
				static function () {
					return CartTokenUtils::get_cart_link_token( self::SESSION_ID );
				},
			),
			'expired POS token'       => array(
				static function () {
					return CartToken::create( self::SESSION_ID, time() - 1 );
				},
			),
			'POS token for a user id' => array(
				static function () {
					return CartToken::create( '1', time() + 600 );
				},
			),
			'POS issuer, web secret'  => array(
				static function () {
					return JsonWebToken::create(
						array(
							'user_id' => self::SESSION_ID,
							'exp'     => time() + 600,
							'iss'     => CartToken::ISSUER,
						),
						'@' . wp_salt()
					);
				},
			),
			'tampered POS token'      => array(
				static function () {
					$parts    = explode( '.', CartToken::create( self::SESSION_ID, time() + 600 ) );
					$parts[1] = rtrim( strtr( base64_encode( (string) wp_json_encode( array( 'user_id' => 't_other', 'exp' => time() + 600, 'iss' => CartToken::ISSUER ) ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Forging a JWT payload.
					return implode( '.', $parts );
				},
			),
			'not a token'             => array(
				static function () {
					return 'not-a-token';
				},
			),
			'empty string'            => array(
				static function () {
					return '';
				},
			),
		);
	}

	/**
	 * @testdox Should create tokens the web Store API refuses, both as a cart token and as a cart link.
	 */
	public function test_web_refuses_a_pos_token(): void {
		$token = CartToken::create( self::SESSION_ID, time() + 600 );

		$this->assertFalse( CartTokenUtils::validate_cart_token( $token ) );
		$this->assertSame( '', CartTokenUtils::get_cart_token_payload( $token )['user_id'] );
		$this->assertSame( '', CartTokenUtils::get_cart_link_customer_id( $token ) );
	}
}
