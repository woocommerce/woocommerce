<?php
/**
 * CoreSearchProviders class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Admin\Settings\Search\SearchProviderRegistry;
use Automattic\WooCommerce\Enums\SettingsSearchResultKind;
use Automattic\WooCommerce\Internal\Admin\Settings\Payments;
use Automattic\WooCommerce\Internal\Admin\Settings\PaymentsProviders;

defined( 'ABSPATH' ) || exit;

/**
 * Settings search providers for the core settings screens that draw their own UI.
 *
 * The texts and the selectors are copies of the ones in the scripts that render each screen.
 * CoreSearchProvidersTest checks that the texts, the selectors and the routes still exist in those scripts.
 * The exceptions are a few descriptions of parts of the Payments screen, which are written for the search.
 */
class CoreSearchProviders {

	/**
	 * Where the Payments screen shows the suggested payment extensions that are not in its list of providers.
	 */
	private const OTHER_PAYMENTS_SELECTOR = '.other-payment-gateways';

	/**
	 * The options of the settings search.
	 *
	 * @var SearchOptions
	 */
	private SearchOptions $options;

	/**
	 * Hook the registration of the providers.
	 */
	public function __construct() {
		add_action( 'woocommerce_settings_search_register_providers', array( $this, 'handle_woocommerce_settings_search_register_providers' ) );
	}

	/**
	 * Initialize the class with its dependencies.
	 *
	 * @internal
	 *
	 * @param SearchOptions $options The options of the settings search.
	 */
	final public function init( SearchOptions $options ): void {
		$this->options = $options;
	}

	/**
	 * Handle the woocommerce_settings_search_register_providers hook.
	 *
	 * @internal
	 *
	 * @param mixed $registry The registry of search providers.
	 */
	public function handle_woocommerce_settings_search_register_providers( $registry ): void {
		if ( ! $registry instanceof SearchProviderRegistry ) {
			return;
		}

		// Besides their texts, which change with the version of WooCommerce, the rows of the Payments screen include
		// the payment extensions suggested for the country of the business, when network requests are allowed.
		// Each user chooses that country, and can hide suggestions, which changes the ones that are shown.
		$suggestions_key = '';
		if ( $this->options->are_network_requests_allowed() ) {
			$profile = get_user_meta( get_current_user_id(), Payments::PAYMENTS_NOX_PROFILE_KEY, true );
			$hidden  = is_array( $profile ) && is_array( $profile['hidden_suggestions'] ?? null ) ? array_map( 'strval', array_column( $profile['hidden_suggestions'], 'id' ) ) : array();
			sort( $hidden );
			$suggestions_key = wc_get_container()->get( Payments::class )->get_country() . '|' . implode( ',', $hidden );
		}
		$registry->register(
			'woocommerce-payments-settings',
			array( $this, 'get_payments_rows' ),
			array( 'cache_key' => WC()->version . '|' . $suggestions_key )
		);
		$registry->register( 'woocommerce-site-visibility', array( $this, 'get_site_visibility_rows' ), array( 'cache_key' => WC()->version ) );
	}

	/**
	 * Get what can be found in the Payments screen.
	 *
	 * @internal
	 *
	 * @return array[]
	 */
	public function get_payments_rows(): array {
		$rows = array(
			array(
				'id'          => 'payment_providers',
				'kind'        => SettingsSearchResultKind::GROUP->value,
				'tab'         => 'checkout',
				'selector'    => '.settings-payment-gateways',
				'title'       => __( 'Payment providers', 'woocommerce' ),
				'description' => __( 'Enable, set up and reorder the payment methods that customers can use at checkout.', 'woocommerce' ),
				'keywords'    => array( __( 'payment gateways', 'woocommerce' ), __( 'credit card', 'woocommerce' ) ),
			),
			array(
				'id'            => 'offline_payment_methods',
				'tab'           => 'checkout',
				'section'       => 'offline',
				'section_label' => __( 'Take offline payments', 'woocommerce' ),
				'title'         => __( 'Take offline payments', 'woocommerce' ),
				'description'   => __( 'Direct bank transfer, check payments and cash on delivery.', 'woocommerce' ),
			),
			array(
				'id'          => 'other_payment_options',
				'kind'        => SettingsSearchResultKind::GROUP->value,
				'tab'         => 'checkout',
				'selector'    => self::OTHER_PAYMENTS_SELECTOR,
				'title'       => __( 'More payment options', 'woocommerce' ),
				'description' => __( 'Other payment extensions that are available for your business location.', 'woocommerce' ),
			),
		);

		return array_merge( $rows, $this->get_payment_suggestions_rows() );
	}

	/**
	 * Get the payment extensions that the Payments screen suggests to the current user, which are not active yet.
	 *
	 * Once one is activated it's no longer suggested, and its own settings are found instead.
	 *
	 * @return array[]
	 */
	private function get_payment_suggestions_rows(): array {
		// Building the list of suggestions can fetch the promotions that come with them from WooCommerce.com.
		if ( ! $this->options->are_network_requests_allowed() ) {
			return array();
		}

		// Not injected: this class is created on every request, and the Payments service is only needed when the search collects what can be found.
		$payments    = wc_get_container()->get( Payments::class );
		$suggestions = $payments->get_payment_extension_suggestions( $payments->get_country() );

		$rows = array();
		foreach ( array( 'preferred', 'other' ) as $list ) {
			foreach ( is_array( $suggestions[ $list ] ?? null ) ? $suggestions[ $list ] : array() as $suggestion ) {
				if ( ! is_array( $suggestion ) || ! is_string( $suggestion['id'] ?? null ) || ! is_string( $suggestion['title'] ?? null ) ) {
					continue;
				}

				// The preferred ones are in the list of providers, the others inside "More payment options".
				// The element of a suggestion in the list has the id that is used to keep the order of the list.
				$element_id = PaymentsProviders::SUGGESTION_ORDERING_PREFIX . $suggestion['id'];
				$slug       = is_string( $suggestion['plugin']['slug'] ?? null ) ? $suggestion['plugin']['slug'] : '';
				$rows[]     = array(
					'id'          => $element_id,
					'kind'        => SettingsSearchResultKind::SUGGESTION->value,
					'tab'         => 'checkout',
					'group'       => 'preferred' === $list ? __( 'Payment providers', 'woocommerce' ) : __( 'More payment options', 'woocommerce' ),
					'title'       => $suggestion['title'],
					'description' => is_string( $suggestion['description'] ?? null ) ? $suggestion['description'] : '',
					'keywords'    => array( str_replace( array( '-', '_' ), ' ', $suggestion['id'] ), str_replace( '-', ' ', $slug ) ),
					'selector'    => 'preferred' === $list ? '#' . $element_id : self::OTHER_PAYMENTS_SELECTOR,
					// The screen only shows the suggestions to those who can install them.
					'capability'  => 'install_plugins',
				);
			}
		}

		return $rows;
	}

	/**
	 * Get what can be found in the Site visibility screen.
	 *
	 * @internal
	 *
	 * @return array[]
	 */
	public function get_site_visibility_rows(): array {
		$tab     = 'site-visibility';
		$section = '.site-visibility-settings-slotfill > div:nth-of-type(%d)';
		$toggle  = ' .components-toggle-control:nth-of-type(%d)';

		return array(
			array(
				'id'          => 'woocommerce_coming_soon',
				'selector'    => sprintf( $section, 1 ),
				'tab'         => $tab,
				'title'       => __( 'Coming soon', 'woocommerce' ),
				'description' => __( 'Your site is hidden from visitors behind a “Coming soon” landing page until it’s ready for viewing.', 'woocommerce' ),
				'keywords'    => array( __( 'maintenance mode', 'woocommerce' ), __( 'launch', 'woocommerce' ) ),
			),
			array(
				'id'          => 'woocommerce_store_pages_only',
				'selector'    => sprintf( $section . $toggle, 1, 1 ),
				'tab'         => $tab,
				'group'       => __( 'Coming soon', 'woocommerce' ),
				'title'       => __( 'Apply to store pages only', 'woocommerce' ),
				'description' => __( 'Display a "coming soon" message on your store pages — the rest of your site will remain visible.', 'woocommerce' ),
			),
			array(
				'id'          => 'woocommerce_private_link',
				'selector'    => sprintf( $section . $toggle, 1, 2 ),
				'tab'         => $tab,
				'group'       => __( 'Coming soon', 'woocommerce' ),
				'title'       => __( 'Share your site with a private link', 'woocommerce' ),
				'description' => __( 'Share your site with anyone using a private link.', 'woocommerce' ),
			),
			array(
				'id'          => 'woocommerce_live',
				'selector'    => sprintf( $section, 2 ),
				'tab'         => $tab,
				'title'       => __( 'Live', 'woocommerce' ),
				'description' => __( 'Your entire site is visible to everyone.', 'woocommerce' ),
				'keywords'    => array( __( 'launch', 'woocommerce' ) ),
			),
			array(
				'id'          => 'woocommerce_site_visibility_badge',
				'selector'    => '.site-visibility-settings-slotfill-section-visibility-badge',
				'tab'         => $tab,
				'title'       => __( 'Display site visibility badge in admin bar', 'woocommerce' ),
				'description' => __( 'Show the site visibility status badge in the WordPress admin bar.', 'woocommerce' ),
			),
		);
	}
}
