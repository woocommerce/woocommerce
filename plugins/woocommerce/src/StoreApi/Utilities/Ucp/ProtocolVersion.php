<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities\Ucp;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * The UCP version one request is served under, and the one place that knows how versions differ.
 *
 * Each difference is a method here that answers for it; no other code compares version dates.
 *
 * @since 11.5.0
 */
final class ProtocolVersion {
	/**
	 * An integer the protocol carries is no larger than 2^53 - 1.
	 */
	private const CHANGE_INTEGER_CEILING = 'integer_ceiling';

	/**
	 * A cart line may assert the unit its quantity counts in.
	 */
	private const CHANGE_QUANTITY_UNIT = 'quantity_unit';

	/**
	 * An update to a checkout whose completion is in progress is answered with the checkout, unchanged.
	 */
	private const CHANGE_FROZEN_CHECKOUT = 'frozen_checkout';

	/**
	 * A profile publishes its signing keys as a JWK Set.
	 */
	private const CHANGE_JWK_SET = 'jwk_set';

	/**
	 * Version that introduced each change.
	 */
	private const CHANGES = array(
		self::CHANGE_INTEGER_CEILING => '2026-08-25',
		self::CHANGE_QUANTITY_UNIT   => '2026-08-25',
		self::CHANGE_FROZEN_CHECKOUT => '2026-08-25',
		self::CHANGE_JWK_SET         => '2026-08-25',
	);

	/**
	 * Specification page of each capability, under `https://ucp.dev/{version}/specification/`, by the version that set it.
	 */
	private const SPEC_PAGES = array(
		'2026-04-08' => array(
			Utils::CAPABILITY_CATALOG_SEARCH => 'catalog/search',
			Utils::CAPABILITY_CATALOG_LOOKUP => 'catalog/lookup',
			Utils::CAPABILITY_CART           => 'cart',
			Utils::CAPABILITY_CHECKOUT       => 'checkout',
			Utils::CAPABILITY_DISCOUNT       => 'discount',
		),
		'2026-08-25' => array(
			Utils::CAPABILITY_CATALOG_SEARCH => 'shopping/catalog/search',
			Utils::CAPABILITY_CATALOG_LOOKUP => 'shopping/catalog/lookup',
			Utils::CAPABILITY_CART           => 'shopping/cart',
			Utils::CAPABILITY_CHECKOUT       => 'shopping/checkout',
			Utils::CAPABILITY_DISCOUNT       => 'shopping/extensions/discount',
		),
	);

	/**
	 * Capabilities each version after Utils::VERSION is served for.
	 *
	 * A capability joins a version's list as its routes learn that version; until then the version is refused.
	 */
	private const CAPABILITIES = array(
		'2026-08-25' => array( Utils::CAPABILITY_CATALOG_SEARCH, Utils::CAPABILITY_CATALOG_LOOKUP, Utils::CAPABILITY_CART, Utils::CAPABILITY_CHECKOUT ),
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
	private function has( string $change ): bool {
		return strcmp( $this->id, self::CHANGES[ $change ] ) >= 0;
	}

	/**
	 * Address of the specification page for a capability, as this version publishes it.
	 *
	 * @param string $capability One of the Utils::CAPABILITY_* constants.
	 * @return string
	 */
	public function spec_url( string $capability ): string {
		$pages = array();

		// The latest table this version has reached; the tables are listed oldest first.
		foreach ( self::SPEC_PAGES as $since => $table ) {
			if ( strcmp( $this->id, $since ) >= 0 ) {
				$pages = $table;
			}
		}

		return 'https://ucp.dev/' . $this->id . '/specification/' . ( $pages[ $capability ] ?? '' );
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
	 * Whether a cart line's `item.quantity_unit` is read, and refused when it is not a count of whole items.
	 *
	 * @return bool
	 */
	public function reads_quantity_unit(): bool {
		return $this->has( self::CHANGE_QUANTITY_UNIT );
	}

	/**
	 * Whether an update to a checkout whose completion is in progress returns that checkout with a
	 * recoverable error, where earlier versions get a conflict without it.
	 *
	 * @return bool
	 */
	public function returns_frozen_checkout(): bool {
		return $this->has( self::CHANGE_FROZEN_CHECKOUT );
	}

	/**
	 * Top-level profile field that lists the store's public signing keys.
	 *
	 * @return string
	 */
	public function signing_keys_field(): string {
		return $this->has( self::CHANGE_JWK_SET ) ? 'keys' : 'signing_keys';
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
	 * Versions the discovery profile advertises: those every capability is served for, newest first.
	 *
	 * The first is the store's current version; the rest are older ones it still serves.
	 *
	 * @return array<int, string>
	 */
	public static function advertised(): array {
		$versions = array_intersect(
			self::served( Utils::CAPABILITY_CATALOG_SEARCH ),
			self::served( Utils::CAPABILITY_CATALOG_LOOKUP ),
			self::served( Utils::CAPABILITY_CART ),
			self::served( Utils::CAPABILITY_CHECKOUT )
		);

		rsort( $versions );

		return $versions;
	}

	/**
	 * Version a request is served under: the one its `UCP-Agent` header names, and Utils::VERSION when it names none.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @param string           $capability One of the Utils::CAPABILITY_* constants.
	 *
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return self|null Null when the capability's routes do not serve the version named.
	 */
	public static function from_request( \WP_REST_Request $request, string $capability ): ?self {
		$named = Utils::quoted_header_parameter( (string) $request->get_header( 'UCP-Agent' ), 'version' );

		if ( '' === $named ) {
			return new self();
		}

		return in_array( $named, self::served( $capability ), true ) ? new self( $named ) : null;
	}
}
