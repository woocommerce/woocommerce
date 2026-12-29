<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * The UCP version one request is served under, and the one place that knows how versions differ.
 *
 * Routes ask has() for a change by name; no other code compares version dates.
 *
 * @since 11.6.0
 */
class ProtocolVersion {
	/**
	 * Specification pages are published under `shopping/`, and the extensions under `shopping/extensions/`.
	 */
	const CHANGE_SHOPPING_SPEC_PATHS = 'shopping_spec_paths';

	/**
	 * An integer the protocol carries is no larger than 2^53 - 1.
	 */
	const CHANGE_INTEGER_CEILING = 'integer_ceiling';

	/**
	 * Version that introduced each change.
	 */
	private const CHANGES = array(
		self::CHANGE_SHOPPING_SPEC_PATHS => '2026-08-25',
		self::CHANGE_INTEGER_CEILING     => '2026-08-25',
	);

	/**
	 * Capabilities each version after Utils::VERSION is served for.
	 *
	 * A capability joins a version's list as its routes learn that version; until then the version is refused.
	 */
	private const CAPABILITIES = array(
		'2026-08-25' => array( Utils::CAPABILITY_CATALOG_SEARCH, Utils::CAPABILITY_CATALOG_LOOKUP ),
	);

	/**
	 * Version date, such as `2026-04-08`.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Constructor.
	 *
	 * @param string $id Version date.
	 */
	public function __construct( string $id = Utils::VERSION ) {
		$this->id = $id;
	}

	/**
	 * Version date, as the `ucp.version` of a response gives it.
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Whether this version includes a change.
	 *
	 * @param string $change One of the CHANGE_* constants.
	 * @return bool
	 */
	public function has( string $change ): bool {
		return isset( self::CHANGES[ $change ] ) && strcmp( $this->id, self::CHANGES[ $change ] ) >= 0;
	}

	/**
	 * Exclusive upper bound for an integer a request carries, such as an amount.
	 *
	 * @return float Never more than an integer cast can hold.
	 */
	public function integer_limit(): float {
		$limit = (float) PHP_INT_MAX;

		return $this->has( self::CHANGE_INTEGER_CEILING ) ? min( $limit, 9007199254740992.0 ) : $limit;
	}

	/**
	 * Versions a capability's routes serve, Utils::VERSION first.
	 *
	 * @param string $capability One of the Utils::CAPABILITY_* constants.
	 * @return array<int, string>
	 */
	public static function served( string $capability ): array {
		$versions = array( Utils::VERSION );

		// Temporary: removed once they are served by default.
		if ( FeaturesUtil::feature_is_enabled( 'ucp_multi_version' ) ) {
			foreach ( self::CAPABILITIES as $version => $capabilities ) {
				if ( in_array( $capability, $capabilities, true ) ) {
					$versions[] = $version;
				}
			}
		}

		return $versions;
	}

	/**
	 * Settle the version a request is served under, refusing one the capability's routes do not serve.
	 *
	 * The version is the one the `UCP-Agent` header names, and Utils::VERSION when it names none.
	 * https://ucp.dev/2026-04-08/specification/overview/#request-time-validation
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @param string           $capability One of the Utils::CAPABILITY_* constants.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return self|\WP_REST_Response The version, or the 422 refusal.
	 */
	public static function from_request( \WP_REST_Request $request, string $capability ) {
		$named  = Utils::quoted_header_parameter( (string) $request->get_header( 'UCP-Agent' ), 'version' );
		$served = self::served( $capability );

		if ( '' === $named ) {
			return new self();
		}

		if ( in_array( $named, $served, true ) ) {
			return new self( $named );
		}

		return Utils::error_response(
			$capability,
			'version_unsupported',
			sprintf(
				/* translators: 1: protocol version the agent asked for, 2: protocol versions the store implements, comma separated. */
				_n(
					'UCP version %1$s is not supported. This store implements version %2$s.',
					'UCP version %1$s is not supported. This store implements versions %2$s.',
					count( $served ),
					'woocommerce'
				),
				$named,
				implode( ', ', $served )
			),
			'unrecoverable',
			422
		);
	}
}
