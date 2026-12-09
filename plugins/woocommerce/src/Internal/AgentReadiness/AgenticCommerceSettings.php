<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\AgentReadiness;

use Automattic\Jetpack\Identity_Crisis;
use Automattic\WooCommerce\Internal\Jetpack\JetpackConnection;
use Automattic\WooCommerce\Internal\RegisterHooksInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the WooCommerce > Settings > AI tools tab, and names the options it saves.
 *
 * @since 11.4.0
 */
class AgenticCommerceSettings implements RegisterHooksInterface {

	public const TAB = 'ai-tools';

	/**
	 * The AI shopping section of the tab, which the landing page's Manage button opens.
	 */
	public const SHOPPING_SECTION = 'shopping';

	/**
	 * The AI shopping health section of the tab, which View all checks on the landing page opens.
	 */
	public const HEALTH_SECTION = 'health';

	/**
	 * The admin-post action, and its nonce action, behind Connect to WordPress.com on the Overview.
	 */
	public const CONNECT_ACTION = 'woocommerce_ai_tools_connect';

	/**
	 * Query argument the Overview gets back after connecting: connected or error.
	 */
	public const CONNECT_RESULT = 'wc_ai_connect';

	public const PRIVACY_PAGE_OPTION = 'wp_page_for_privacy_policy';

	public const TERMS_PAGE_OPTION = 'woocommerce_terms_page_id';

	public const REFUND_RETURNS_PAGE_OPTION = 'woocommerce_refund_returns_page_id';

	public const SHIPPING_POLICY_PAGE_OPTION = 'woocommerce_shipping_policy_page_id';

	public const FAQ_PAGE_OPTION = 'woocommerce_faq_page_id';

	/**
	 * UCP Phase 1 sends it as the warranty_policy link. Not in the settings design yet.
	 */
	public const WARRANTY_PAGE_OPTION = 'woocommerce_warranty_page_id';


	/**
	 * Store conditions.
	 *
	 * @var StoreConditions
	 */
	private StoreConditions $store_conditions;

	/**
	 * Readiness service.
	 *
	 * @var AgentReadiness
	 */
	private AgentReadiness $agent_readiness;

	/**
	 * Sales readiness.
	 *
	 * @var ReadinessCheckPage
	 */
	private ReadinessCheckPage $readiness_page;

	/**
	 * Initialize dependencies.
	 *
	 * @internal
	 *
	 * @param StoreConditions    $store_conditions    Store conditions.
	 * @param AgentReadiness     $agent_readiness     Readiness service.
	 * @param ReadinessCheckPage $readiness_page      Sales readiness.
	 */
	final public function init( StoreConditions $store_conditions, AgentReadiness $agent_readiness, ReadinessCheckPage $readiness_page ): void {
		$this->store_conditions = $store_conditions;
		$this->agent_readiness  = $agent_readiness;
		$this->readiness_page   = $readiness_page;
	}

	/**
	 * Link to the AI tools tab: its landing page, or a section of it.
	 *
	 * @param string $section Section id, or '' for the landing page.
	 */
	public static function url( string $section = '' ): string {
		return admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB . ( '' === $section ? '' : '&section=' . $section ) );
	}

	/**
	 * Register hooks. The feature check waits for init, since feature definitions load translations.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'handle_init' ) );
	}

	/**
	 * Add the settings page in the admin.
	 *
	 * @internal
	 */
	public function handle_init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_filter( 'woocommerce_get_settings_pages', array( $this, 'handle_woocommerce_get_settings_pages' ) );
		add_action( 'admin_post_' . self::CONNECT_ACTION, array( $this, 'handle_connect' ) );
		add_filter( 'admin_body_class', array( $this, 'handle_admin_body_class' ), 20 );
		// After WooCommerce's rating request (priority 1) and version (20).
		add_filter( 'admin_footer_text', array( $this, 'handle_admin_footer' ), 99 );
		add_filter( 'update_footer', array( $this, 'handle_admin_footer' ), 99 );
		add_action( 'admin_init', array( $this, 'handle_old_health_url' ) );
	}

	/**
	 * Send the 11.4 address of AI shopping health, a wc-admin page then, to its section of this tab.
	 *
	 * @internal
	 */
	public function handle_old_health_url(): void {
		if ( self::is_old_health_url() && wp_safe_redirect( ReadinessCheckPage::url() ) ) {
			exit;
		}
	}

	/**
	 * Whether this request is the 11.4 address of AI shopping health (`page=wc-admin&path=/sales-readiness`).
	 */
	public static function is_old_health_url(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only picks where to send a page view.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$path = isset( $_GET['path'] ) && is_string( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return 'wc-admin' === $page && '/sales-readiness' === $path;
	}

	/**
	 * Connect to WordPress.com: registers the site if needed, then sends the user to the Jetpack
	 * connection screen, which returns to the Overview.
	 *
	 * @since 11.4.0
	 *
	 * @internal
	 */
	public function handle_connect(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to connect this store.', 'woocommerce' ), 403 );
		}
		check_admin_referer( self::CONNECT_ACTION );
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- wordpress_com_https_url() allows only https on wordpress.com and jetpack.wordpress.com.
		wp_redirect( self::connect_redirect() );
		exit;
	}

	/**
	 * Where Connect to WordPress.com goes: the authorization URL, or back to the Overview with an error
	 * when the site can't be registered or that URL is not https on WordPress.com.
	 *
	 * Only a Connect click reaches this, so registration is forced past the connection package's backoff.
	 *
	 * @since 11.4.0
	 */
	public static function connect_redirect(): string {
		self::ensure_jetpack_activation_source();
		$result    = JetpackConnection::get_authorization_url( add_query_arg( self::CONNECT_RESULT, 'connected', self::url() ), 'woocommerce-core-profiler', true );
		$candidate = ! empty( $result['success'] ) && is_string( $result['url'] ?? null ) ? $result['url'] : '';
		$url       = self::wordpress_com_https_url( $candidate );
		return '' !== $url ? $url : add_query_arg( self::CONNECT_RESULT, 'error', self::url() );
	}

	/**
	 * Jetpack unpacks this option with list(). An unset option is false, which PHP 8.5 rejects.
	 *
	 * @since 11.4.0
	 */
	private static function ensure_jetpack_activation_source(): void {
		$source = get_option( 'jetpack_activation_source' );
		if ( is_array( $source ) && isset( $source[0], $source[1] ) ) {
			return;
		}
		update_option( 'jetpack_activation_source', array( 'woocommerce', 'ai-tools' ) );
	}

	/**
	 * An https URL on wordpress.com or jetpack.wordpress.com, the hosts Jetpack sends users to for the
	 * connection, with a lowercased scheme, or an empty string.
	 *
	 * @since 11.4.0
	 *
	 * @param string $url Candidate redirect.
	 * @return string
	 */
	public static function wordpress_com_https_url( string $url ): string {
		// Browsers read a backslash as a slash, so a host PHP parses as on wordpress.com could lead elsewhere.
		if ( 1 === preg_match( '/[\\\\\s]/', $url ) ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$raw_scheme = isset( $parts['scheme'] ) ? $parts['scheme'] : '';
		$scheme     = strtolower( $raw_scheme );
		$host       = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( 'https' !== $scheme || ! in_array( $host, array( 'wordpress.com', 'jetpack.wordpress.com' ), true ) ) {
			return '';
		}
		return 'https' . substr( $url, strlen( $raw_scheme ) );
	}

	/**
	 * The Overview's connection card: whether this store and user are connected to WordPress.com, the
	 * notice to show after a connection attempt, and the POST that starts one. In an identity crisis the
	 * store is neither connected nor offered Connect: the Safe Mode notice resolves it.
	 *
	 * @since 11.4.0
	 * @since 11.5.0 Added identity_crisis.
	 *
	 * @return array{connected: bool, identity_crisis: bool, notice: string, url: string, action: string, nonce: string}
	 */
	public static function connect_view(): array {
		$manager = JetpackConnection::get_manager();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the notice.
		$result          = isset( $_GET[ self::CONNECT_RESULT ] ) && is_string( $_GET[ self::CONNECT_RESULT ] ) ? sanitize_key( wp_unslash( $_GET[ self::CONNECT_RESULT ] ) ) : '';
		$identity_crisis = false !== Identity_Crisis::check_identity_crisis();
		$connected       = ! $identity_crisis && $manager->is_connected() && $manager->is_user_connected();
		$can_connect     = ! $connected && ! $identity_crisis;
		if ( $identity_crisis ) {
			$notice = '';
		} elseif ( 'connected' === $result ) {
			$notice = $connected ? 'connected' : 'error';
		} elseif ( 'error' === $result && ! $connected ) {
			$notice = 'error';
		} else {
			$notice = '';
		}
		return array(
			'connected'       => $connected,
			'identity_crisis' => $identity_crisis,
			'notice'          => $notice,
			'url'             => $can_connect ? admin_url( 'admin-post.php' ) : '',
			'action'          => $can_connect ? self::CONNECT_ACTION : '',
			'nonce'           => $can_connect ? wp_create_nonce( self::CONNECT_ACTION ) : '',
		);
	}

	/**
	 * No admin footer on the AI tools tab and on Sales readiness, as in the design: the rating request
	 * and the version would sit under, or over, the last card.
	 *
	 * @internal
	 *
	 * @param mixed $text Footer text.
	 * @return mixed
	 */
	public function handle_admin_footer( $text ) {
		return self::is_own_screen() ? '' : $text;
	}

	/**
	 * Whether this request is the AI tools tab, AI shopping health included.
	 */
	private static function is_own_screen(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only picks what the footer shows.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return 'wc-settings' === $page && self::TAB === $tab;
	}

	/**
	 * Mark the AI tools tab on the body, so its panel can be white like the Payments tab.
	 *
	 * @internal
	 *
	 * @param mixed $classes Body classes.
	 * @return mixed
	 */
	public function handle_admin_body_class( $classes ) {
		global $current_tab;

		if ( ! is_string( $classes ) || self::TAB !== $current_tab ) {
			return $classes;
		}
		return "$classes woocommerce-settings-ai-tools-tab";
	}

	/**
	 * Add the AI tools tab to the settings pages.
	 *
	 * @internal
	 *
	 * @param mixed $pages Settings pages.
	 * @return mixed
	 */
	public function handle_woocommerce_get_settings_pages( $pages ) {
		if ( ! is_array( $pages ) || ! class_exists( \WC_Settings_Page::class, false ) ) {
			return $pages;
		}
		$pages[] = new AgenticCommerceSettingsPage( $this->store_conditions, $this->agent_readiness, $this->readiness_page );
		return $pages;
	}
}
