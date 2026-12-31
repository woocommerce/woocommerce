<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Ucp;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Ucp\SigningKey;
use Automattic\WooCommerce\Internal\Ucp\UcpDiscovery;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils;

/**
 * Tests for the `/.well-known/ucp` discovery profile.
 */
class UcpDiscoveryTest extends \WC_Unit_Test_Case {
	private const RULE = UcpDiscovery::RULE;

	/**
	 * System under test.
	 *
	 * @var UcpDiscovery
	 */
	private UcpDiscovery $sut;

	/**
	 * Static discovery file path, inside a per-test temp dir.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Set up the system under test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut  = new UcpDiscovery();
		$this->file = get_temp_dir() . uniqid( 'wc-ucp-' ) . '/.well-known/ucp';
		add_filter( 'woocommerce_ucp_discovery_file_path', fn() => $this->file );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Undo the global rewrite state register_feature_hooks() may have touched.
	 */
	public function tearDown(): void {
		global $wp_rewrite;
		unset( $wp_rewrite->extra_rules_top[ self::RULE ] );
		delete_option( 'woocommerce_queue_flush_rewrite_rules' );
		if ( is_file( $this->file ) ) {
			wp_delete_file( $this->file );
		}
		parent::tearDown();
	}

	/**
	 * @testdox With several versions served, the profile declares the newest and points each older one at its own complete profile.
	 */
	public function test_versioned_profiles(): void {
		update_option( 'woocommerce_feature_ucp_multi_version_enabled', 'yes' );
		add_action( 'rest_api_init', array( $this->sut, 'register_versioned_profile_route' ) );
		// Rebuilt on the next rest_get_server() call, which fires rest_api_init.
		$GLOBALS['wp_rest_server'] = null;

		$profile = $this->sut->get_profile();
		$route   = '/wc/ucp/v1/profile/' . Utils::VERSION;

		$this->assertSame( '2026-08-25', $profile['ucp']['version'] );
		$this->assertSame( '2026-08-25', $profile['ucp']['capabilities'][ Utils::CAPABILITY_CART ][0]['version'] );
		$this->assertSame( array( Utils::VERSION => rest_url( $route ) ), $profile['ucp']['supported_versions'] );

		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', $route ) );
		$older    = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'public, max-age=300', $response->get_headers()['Cache-Control'] );
		$this->assertSame( Utils::VERSION, $older['ucp']['version'] );
		$this->assertSame( Utils::VERSION, $older['ucp']['capabilities'][ Utils::CAPABILITY_CART ][0]['version'] );
		$this->assertArrayNotHasKey( 'supported_versions', $older['ucp'], 'A profile for one version points at no other' );
		$this->assertSame( rest_url( $route ), $older['links'][0]['href'] );

		$this->assertSame( 404, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/ucp/v1/profile/2026-08-25' ) )->get_status(), 'The current version is served at /.well-known/ucp only' );

		delete_option( 'woocommerce_feature_ucp_multi_version_enabled' );
		$this->assertSame( 404, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', $route ) )->get_status() );
		$this->assertArrayNotHasKey( 'supported_versions', $this->sut->get_profile()['ucp'] );
	}

	/**
	 * @testdox The profile points at the local UCP REST namespace and lists every capability Utils declares.
	 */
	public function test_profile_shape(): void {
		$profile = $this->sut->get_profile();

		$this->assertSame( array( 'ucp', 'links' ), array_keys( $profile ) );
		$this->assertSame( Utils::VERSION, $profile['ucp']['version'] );
		$this->assertSame( rest_url( 'wc/ucp/v1' ), $profile['ucp']['services']['dev.ucp.shopping'][0]['endpoint'] );
		$declarations = Utils::capability_declarations();
		$this->assertSame( array_keys( $declarations ), array_keys( $profile['ucp']['capabilities'] ) );
		foreach ( $declarations as $capability => $declaration ) {
			$this->assertSame( array( $declaration ), $profile['ucp']['capabilities'][ $capability ] );
		}
		$this->assertSame( home_url( '/.well-known/ucp' ), $profile['links'][0]['href'] );
		$this->assertSame( '{}', wp_json_encode( $profile['ucp']['payment_handlers'] ) );
	}

	/**
	 * @testdox The public half of the key constant is published, and a changed or removed constant updates the static file on the next sync.
	 */
	public function test_signing_key_follows_the_constant(): void {
		$this->set_permalink_structure( '' );
		update_option( 'woocommerce_feature_ucp_multi_version_enabled', 'yes' );
		update_option( 'woocommerce_feature_ucp_enabled', 'yes' );
		$published = function (): ?array {
			$this->sut->maybe_sync_file();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			return json_decode( file_get_contents( $this->file ), true )['keys'] ?? null;
		};
		$this->assertNull( $published() );

		Constants::set_constant( SigningKey::CONSTANT, MessageSignaturesTest::private_key() );
		$jwk = $this->sut->get_profile()['keys'][0];
		$this->assertSame( array( 'kid', 'crv', 'kty', 'x', 'y', 'use', 'alg' ), array_keys( $jwk ), 'The private `d` must not be published' );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $jwk['x'] );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $jwk['y'] );
		$this->assertSame( 'file_outdated', UcpDiscovery::serve_status() );
		$this->assertSame( array( $jwk ), $published() );

		Constants::set_constant( SigningKey::CONSTANT, MessageSignaturesTest::private_key() );
		$this->assertNotSame( $jwk['kid'], $published()[0]['kid'] );

		Constants::clear_single_constant( SigningKey::CONSTANT );
		$this->assertNull( $published() );
	}

	/**
	 * @testdox Each profile publishes the key only under the field its own version reads, and under none without a key.
	 */
	public function test_signing_key_field_follows_the_profile_version(): void {
		update_option( 'woocommerce_feature_ucp_enabled', 'yes' );
		$fields = fn( array $profile ): array => array_values( array_intersect( array( 'keys', 'signing_keys' ), array_keys( $profile ) ) );
		$older  = new \WP_REST_Request();
		$older->set_param( 'version', Utils::VERSION );
		foreach ( array( false, true ) as $has_key ) {
			if ( $has_key ) {
				Constants::set_constant( SigningKey::CONSTANT, MessageSignaturesTest::private_key() );
			}

			update_option( 'woocommerce_feature_ucp_multi_version_enabled', 'no' );
			$this->assertSame( $has_key ? array( 'signing_keys' ) : array(), $fields( $this->sut->get_profile() ) );

			update_option( 'woocommerce_feature_ucp_multi_version_enabled', 'yes' );
			$this->assertSame( $has_key ? array( 'keys' ) : array(), $fields( $this->sut->get_profile() ) );
			$this->assertSame( $has_key ? array( 'signing_keys' ) : array(), $fields( $this->sut->get_versioned_profile_response( $older )->get_data() ) );
		}
	}

	/**
	 * @testdox The rewrite rule is registered only when UCP is enabled and pretty permalinks are on; the renderer whenever UCP is enabled.
	 * @testWith ["yes", "/%postname%/", true]
	 *           ["no", "/%postname%/", false]
	 *           ["yes", "", false]
	 *
	 * @param string $enabled   Feature option value.
	 * @param string $structure Permalink structure.
	 * @param bool   $expected  Whether the rule should be registered.
	 */
	public function test_rewrite_rule_registration( string $enabled, string $structure, bool $expected ): void {
		global $wp_rewrite;
		update_option( 'woocommerce_feature_ucp_enabled', $enabled );
		$this->set_permalink_structure( $structure );

		$this->sut->register_feature_hooks();

		$this->assertSame( $expected ? 'index.php?' . UcpDiscovery::QUERY_VAR . '=1' : null, $wp_rewrite->extra_rules_top[ self::RULE ] ?? null );
		$this->assertSame( $expected, in_array( UcpDiscovery::QUERY_VAR, apply_filters( 'query_vars', array() ), true ) );
		$this->assertSame( 'yes' === $enabled ? 0 : false, has_action( 'parse_request', array( $this->sut, 'maybe_render' ) ) );
	}

	/**
	 * @testdox Toggling the UCP feature queues a rewrite rules flush.
	 */
	public function test_feature_toggle_queues_flush(): void {
		update_option( 'woocommerce_queue_flush_rewrite_rules', 'no' );

		$this->sut->maybe_flush_rewrite_rules( 'some_other_feature' );
		$this->assertSame( 'no', get_option( 'woocommerce_queue_flush_rewrite_rules' ) );

		$this->sut->maybe_flush_rewrite_rules( Utils::FEATURE_ID );
		$this->assertSame( 'yes', get_option( 'woocommerce_queue_flush_rewrite_rules' ) );
	}

	/**
	 * @testdox serve_status reads the permalink setting and the static file: no file is fine with permalinks WordPress routes, and with Plain or index.php permalinks before UCP is on when the file can be written; a file must be WooCommerce's and current.
	 * @testWith ["/%postname%/", null, "ok"]
	 *           ["/%postname%/", "current", "ok"]
	 *           ["/%postname%/", "foreign", "file_in_the_way"]
	 *           ["/%postname%/", "outdated", "file_outdated"]
	 *           ["", null, "ok"]
	 *           ["", "current", "ok"]
	 *           ["", "current, other formatting", "ok"]
	 *           ["", "foreign", "file_in_the_way"]
	 *           ["", "not json", "file_unusable"]
	 *           ["", "cut short", "file_unusable"]
	 *           ["", "outdated", "file_outdated"]
	 *           ["/index.php/%postname%/", null, "ok"]
	 *           ["/index.php/%postname%/", "current", "ok"]
	 *           ["/index.php/%postname%/", "foreign", "file_in_the_way"]
	 *
	 * @param string      $structure Permalink structure.
	 * @param string|null $file      The static file, or null for none.
	 * @param string      $expected  Expected status.
	 */
	public function test_serve_status( string $structure, ?string $file, string $expected ): void {
		$path = get_temp_dir() . uniqid( 'wc-ucp-' ) . '/.well-known/ucp';
		add_filter( 'woocommerce_ucp_discovery_file_path', fn() => $path );
		$this->set_permalink_structure( $structure );
		if ( null !== $file ) {
			$ours    = $this->sut->get_profile();
			$old     = $ours;
			$foreign = $ours;

			$foreign['links'] = array( $ours['links'][0] );

			$old['ucp']['services']['dev.ucp.shopping'][0]['endpoint'] = 'http://old.example/wp-json/wc/ucp/v1';

			$current  = (string) wp_json_encode( $ours, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			$contents = array(
				'current'                   => $current,
				'current, other formatting' => (string) wp_json_encode( $ours ),
				'foreign'                   => (string) wp_json_encode( $foreign ),
				'outdated'                  => (string) wp_json_encode( $old ),
				'not json'                  => 'not json',
				'cut short'                 => substr( $current, 0, (int) ( strlen( $current ) / 2 ) ),
			);
			wp_mkdir_p( dirname( $path ) );
			file_put_contents( $path, $contents[ $file ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		try {
			$this->assertSame( $expected, UcpDiscovery::serve_status() );
		} finally {
			self::remove_ucp_file( $path );
		}
	}

	/**
	 * @testdox serve_status counts a file it can't read as in the way, even when it holds WooCommerce's current profile.
	 */
	public function test_serve_status_unreadable_file(): void {
		$path = get_temp_dir() . uniqid( 'wc-ucp-' ) . '/.well-known/ucp';
		add_filter( 'woocommerce_ucp_discovery_file_path', fn() => $path );
		$this->set_permalink_structure( '' );

		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, (string) wp_json_encode( $this->sut->get_profile() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		chmod( $path, 0000 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		try {
			if ( is_readable( $path ) ) {
				$this->markTestSkipped( 'The test runs as a user who can read any file (root).' );
			}
			$this->assertSame( 'not_readable', UcpDiscovery::serve_status() );
		} finally {
			chmod( $path, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			self::remove_ucp_file( $path );
		}
	}

	/**
	 * @testdox Plain and index.php permalinks are not ok once UCP is on without a file, or when the folder can't be written.
	 */
	public function test_serve_status_no_file_when_the_address_cannot_be_served(): void {
		update_option( 'woocommerce_feature_ucp_enabled', 'yes' );
		// Turning UCP on writes the file, so remove it again.
		self::remove_ucp_file( $this->file );
		$this->set_permalink_structure( '' );
		$this->assertSame( 'no_file', UcpDiscovery::serve_status() );

		$this->set_permalink_structure( '/index.php/%postname%/' );
		$this->assertSame( 'no_file', UcpDiscovery::serve_status(), 'A structure starting with index.php does not route /.well-known/ucp' );

		update_option( 'woocommerce_feature_ucp_enabled', 'no' );
		$locked = get_temp_dir() . uniqid( 'wc-ucp-locked-' );
		mkdir( $locked ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		chmod( $locked, 0555 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		add_filter( 'woocommerce_ucp_discovery_file_path', fn() => $locked . '/ucp' );
		try {
			if ( is_writable( $locked ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
				$this->markTestSkipped( 'The test runs as a user who can write any directory (root).' );
			}
			$this->set_permalink_structure( '' );
			$this->assertSame( 'no_file', UcpDiscovery::serve_status() );
			$fix = UcpDiscovery::discovery_fix( 'no_file' );
			$this->assertStringContainsString( 'except Plain', $fix );
			$this->assertStringContainsString( 'index.php', $fix );
			$this->assertStringContainsString( 'writable', $fix );
			$this->assertStringContainsString( $locked, $fix );
		} finally {
			chmod( $locked, 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			rmdir( $locked ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/**
	 * @testdox The static file is written under plain permalinks, removed under pretty ones, and removed when UCP is turned off or WooCommerce is deactivated.
	 */
	public function test_sync_file(): void {
		$this->set_permalink_structure( '' );
		$this->sut->maybe_sync_file();
		$this->assertSame( wp_json_encode( $this->sut->get_profile(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), file_get_contents( $this->file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->set_permalink_structure( '/%postname%/' );
		$this->sut->maybe_sync_file();
		$this->assertFileDoesNotExist( $this->file );

		$this->set_permalink_structure( '/index.php/%postname%/' );
		$this->sut->maybe_sync_file();
		$this->assertFileExists( $this->file, 'PATHINFO permalinks are served from the static file' );
		wp_delete_file( $this->file );

		$this->set_permalink_structure( '' );
		$this->sut->maybe_sync_file();
		$this->sut->maybe_flush_rewrite_rules( Utils::FEATURE_ID, false );
		$this->assertFileDoesNotExist( $this->file );

		update_option( 'woocommerce_feature_ucp_enabled', 'yes' );
		$this->sut->register_feature_hooks();
		$this->sut->maybe_sync_file();
		do_action( 'deactivate_' . plugin_basename( WC_PLUGIN_FILE ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$this->assertFileDoesNotExist( $this->file );
	}

	/**
	 * @testdox A stale file WooCommerce wrote is rewritten and removed; a file it did not write is never touched.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $owned Whether the existing file carries the WooCommerce marker.
	 */
	public function test_sync_file_only_touches_owned_file( bool $owned ): void {
		$stale = (string) wp_json_encode( array( 'links' => array( array( 'rel' => $owned ? UcpDiscovery::LINK_REL : 'other' ) ) ) );
		wp_mkdir_p( dirname( $this->file ) );
		// phpcs:disable WordPress.WP.AlternativeFunctions
		file_put_contents( $this->file, $stale );

		$this->set_permalink_structure( '' );
		$this->sut->maybe_sync_file();
		$this->assertSame( ! $owned, file_get_contents( $this->file ) === $stale );

		$this->sut->maybe_flush_rewrite_rules( Utils::FEATURE_ID, false );
		$this->assertSame( ! $owned, is_file( $this->file ) );

		file_put_contents( $this->file, $stale );
		$this->set_permalink_structure( '/%postname%/' );
		$this->sut->maybe_sync_file();
		$this->assertSame( ! $owned, is_file( $this->file ) );
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	/**
	 * @testdox The static file is not written for ajax requests or users who cannot manage the store.
	 * @testWith [true, "administrator"]
	 *           [false, "subscriber"]
	 *
	 * @param bool   $ajax Whether the request is an ajax request.
	 * @param string $role Current user role.
	 */
	public function test_sync_file_is_gated( bool $ajax, string $role ): void {
		$this->set_permalink_structure( '' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		add_filter( 'wp_doing_ajax', $ajax ? '__return_true' : '__return_false' );

		$this->sut->maybe_sync_file();

		$this->assertFileDoesNotExist( $this->file );
	}

	/**
	 * Run maybe_render() for a request, capturing output and treating wp_send_json()'s exit as an exception.
	 *
	 * @param string $matched_rule Value of WP::$matched_rule.
	 * @param string $query_var    Value of the discovery query var.
	 * @param string $uri          Request URI.
	 * @return string|null Captured output, or null when the renderer returned without sending.
	 */
	private function render( string $matched_rule, string $query_var, string $uri = '/?wc_ucp_discovery=1' ): ?string {
		$wp               = new \WP();
		$wp->matched_rule = $matched_rule;
		$wp->query_vars   = array( UcpDiscovery::QUERY_VAR => $query_var );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = $uri;
		$die_handler               = function () {
			return function () {
				throw new \WPDieException();
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_handler );

		ob_start();
		try {
			$this->sut->maybe_render( $wp );
			ob_end_clean();
			return null;
		} catch ( \WPDieException $e ) {
			return (string) ob_get_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die_handler );
		}
	}

	/**
	 * @testdox maybe_render sends the profile as JSON when the rewrite rule matched.
	 */
	public function test_maybe_render_sends_profile(): void {
		$output = $this->render( self::RULE, '1' );

		$this->assertNotNull( $output );
		$this->assertSame( $this->json_profile(), json_decode( (string) $output, true ) );
	}

	/**
	 * @testdox maybe_render sends the profile for a /.well-known/ucp request URI when no rewrite rule matched.
	 */
	public function test_maybe_render_request_uri_fallback(): void {
		$output = $this->render( '', '', '/.well-known/ucp/' );

		$this->assertSame( $this->json_profile(), json_decode( (string) $output, true ) );
	}

	/**
	 * @testdox maybe_render ignores requests where the query var is set but the rewrite rule did not match.
	 * @testWith ["", "1"]
	 *           ["^shop/?$", "1"]
	 *           ["^\\.well-known/ucp/?$", ""]
	 *
	 * @param string $matched_rule Matched rewrite rule.
	 * @param string $query_var    Discovery query var value.
	 */
	public function test_maybe_render_ignores_other_requests( string $matched_rule, string $query_var ): void {
		$this->assertNull( $this->render( $matched_rule, $query_var ) );
	}

	/**
	 * Delete a test discovery file and the two folders created for it.
	 *
	 * @param string $path File path under a `wc-ucp-*` temp folder.
	 */
	private static function remove_ucp_file( string $path ): void {
		wp_delete_file( $path );
		foreach ( array( dirname( $path ), dirname( $path, 2 ) ) as $dir ) {
			if ( is_dir( $dir ) ) {
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}
	}

	/**
	 * The profile after a JSON round trip, as a client decodes it.
	 *
	 * @return array
	 */
	private function json_profile(): array {
		return json_decode( (string) wp_json_encode( $this->sut->get_profile() ), true );
	}

	/**
	 * @testdox On WordPress.com the fix names its support where other stores are pointed to their hosting provider.
	 */
	public function test_discovery_fix_on_wordpress_com(): void {
		$statuses = array( 'not_readable', 'file_unusable', 'file_in_the_way', 'file_outdated' );
		if ( ! is_multisite() ) {
			// On multisite the no_file fix only names the permalink setting, so it names no one to contact.
			$statuses[] = 'no_file';
		}
		foreach ( $statuses as $status ) {
			$wpcom = UcpDiscovery::discovery_fix( $status, true );
			$other = UcpDiscovery::discovery_fix( $status, false );
			$this->assertStringContainsString( 'contact WordPress.com support', $wpcom, $status );
			$this->assertStringNotContainsString( 'hosting provider', $wpcom, $status );
			$this->assertStringContainsString( 'ask your hosting provider', $other, $status );
			$this->assertStringNotContainsString( 'WordPress.com', $other, $status );
		}
		$this->assertStringContainsString( '.well-known/ucp', UcpDiscovery::discovery_fix( 'not_readable', true ) );
		$this->assertSame( '', UcpDiscovery::discovery_fix( 'ok', true ) );
	}
}
