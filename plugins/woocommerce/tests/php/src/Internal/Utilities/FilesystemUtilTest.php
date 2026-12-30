<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Utilities;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Utilities\FilesystemUtil;
use WC_Unit_Test_Case;
use WP_Filesystem_Base;
use WP_Filesystem_Direct;

/**
 * FilesystemUtilTest class.
 */
class FilesystemUtilTest extends WC_Unit_Test_Case {
	/**
	 * Tracked temp files to clean up after each test.
	 *
	 * @var string[]
	 */
	private $temp_files = array();

	/**
	 * Tracked temp directories to clean up after each test.
	 *
	 * @var string[]
	 */
	private $temp_dirs = array();

	/**
	 * Set up before running any tests.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		if ( ! class_exists( 'WP_Filesystem_Base' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		}
		unset( $GLOBALS['wp_filesystem'] );
	}

	/**
	 * Tear down between each test.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		foreach ( $this->temp_files as $temp_file ) {
			if ( file_exists( $temp_file ) ) {
				wp_delete_file( $temp_file );
			}
		}
		foreach ( $this->temp_dirs as $temp_dir ) {
			if ( is_dir( $temp_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup of an empty directory we created in this process.
				rmdir( $temp_dir );
			}
		}
		$this->temp_files = array();
		$this->temp_dirs  = array();

		unset( $GLOBALS['wp_filesystem'] );
		$this->reset_legacy_proxy_mocks();
		$this->reset_direct_filesystem_cache();

		parent::tearDown();
	}

	/**
	 * Clear FilesystemUtil's memoized direct filesystem so each test starts
	 * from a cold cache. Without this, a warm cache makes the FS_METHOD-bypass
	 * test pass trivially from cache instead of exercising construction.
	 *
	 * @return void
	 */
	private function reset_direct_filesystem_cache(): void {
		$property = new \ReflectionProperty( FilesystemUtil::class, 'cached_direct_filesystem' );
		$property->setAccessible( true );
		$property->setValue( null, null );
	}

	/**
	 * Create a real temp file inside a directory and track it for cleanup.
	 *
	 * @param string $dir Directory to create the file in.
	 * @return string The absolute path of the file.
	 */
	private function make_temp_file( string $dir ): string {
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			$this->temp_dirs[] = $dir;
		}
		$path = tempnam( $dir, 'fsutil_' );
		if ( false === $path ) {
			throw new \RuntimeException( esc_html( "Could not create a temp file in {$dir}." ) );
		}
		$this->temp_files[] = $path;
		return $path;
	}

	/**
	 * @testdox Check that the get_wp_filesystem method returns an appropriate class instance.
	 */
	public function test_get_wp_filesystem_success(): void {
		$callback = fn() => 'direct';
		add_filter( 'filesystem_method', $callback );

		$this->assertInstanceOf( WP_Filesystem_Base::class, FilesystemUtil::get_wp_filesystem() );
	}

	/**
	 * @testdox Check that the get_wp_filesystem method throws an exception when the filesystem cannot be initialized.
	 */
	public function test_get_wp_filesystem_failure(): void {
		$this->expectException( 'Exception' );

		$callback = fn() => 'asdf';
		add_filter( 'filesystem_method', $callback );

		FilesystemUtil::get_wp_filesystem();
	}

	/**
	 * @testdox Check that get_wp_filesystem validates FTP filesystem instances.
	 *
	 * @testWith [true, true, true]
	 *           [false, false, true]
	 *           [false, true, false]
	 *
	 * @param bool $has_errors   Whether the mock should have connection errors.
	 * @param bool $has_link     Whether the mock should have a connection link.
	 * @param bool $should_throw Whether get_wp_filesystem should throw.
	 */
	public function test_get_wp_filesystem_validates_ftp( bool $has_errors, bool $has_link, bool $should_throw ): void {
		global $wp_filesystem;

		$mock_wp_filesystem         = $this->createMock( WP_Filesystem_Base::class );
		$mock_wp_filesystem->method = 'ftpext';
		$mock_wp_filesystem->errors = $has_errors ? new \WP_Error( 'connect', 'Failed to connect to FTP Server' ) : new \WP_Error();
		$mock_wp_filesystem->link   = $has_link ? true : null;
		$wp_filesystem              = $mock_wp_filesystem; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		if ( $should_throw ) {
			$this->expectException( 'Exception' );
		}

		$result = FilesystemUtil::get_wp_filesystem();

		if ( ! $should_throw ) {
			$this->assertSame( $mock_wp_filesystem, $result );
		}
	}

	/**
	 * @testdox 'get_wp_filesystem_method_or_direct' returns 'direct' if no FS_METHOD constant, not 'ftp_credentials' option and not FTP_HOST constant exist.
	 */
	public function test_get_wp_filesystem_method_with_no_fs_method_nor_ftp_constant() {
		Constants::set_constant( 'FS_METHOD', null );
		$this->register_legacy_proxy_function_mocks(
			array(
				'get_option'            => fn( $name, $default_value = false ) => 'ftp_credentials' === $name ? false : get_option( $name, $default_value ),
				'get_filesystem_method' => function () {
					throw new \Exception( 'Unexpected call to get_filesystem_method' ); },
			)
		);
		Constants::set_constant( 'FTP_HOST', null );

		$this->assertEquals( 'direct', FilesystemUtil::get_wp_filesystem_method_or_direct() );
	}

	/**
	 * @testdox 'get_wp_filesystem_method_or_direct' invokes 'get_filesystem_method' if the FS_METHOD constant, the 'ftp_credentials' option or the FTP_HOST constant exist.
	 *
	 * @testWith ["method", false, null]
	 *           [null, "credentials", null]
	 *           [null, false, "host"]
	 *
	 * @param string|null  $fs_method_constant_value The value of the FS_METHOD constant to test.
	 * @param string|false $ftp_credentials_option_value The value of the 'ftp_credentials' option to test.
	 * @param string|false $ftp_host_option_value The value of the FTP_HOST constant to test.
	 */
	public function test_get_wp_filesystem_method_with_fs_method_or_ftp_constant( $fs_method_constant_value, $ftp_credentials_option_value, $ftp_host_option_value ) {
		Constants::set_constant( 'FS_METHOD', $fs_method_constant_value );
		$this->register_legacy_proxy_function_mocks(
			array(
				'get_option'            => fn( $name, $default_value = false ) => 'ftp_credentials' === $name ? $ftp_credentials_option_value : get_option( $name, $default_value ),
				'get_filesystem_method' => fn() => 'method',
			)
		);
		Constants::set_constant( 'FTP_HOST', $ftp_host_option_value );

		$this->assertEquals( 'method', FilesystemUtil::get_wp_filesystem_method_or_direct() );
	}

	/**
	 * 'get_wp_filesystem_method_or_direct' returns 'direct' if the FS_METHOD constant, the 'ftp_credentials' option or the FTP_HOST constant exist, and 'get_filesystem_method' fails.
	 *
	 * @testWith ["method", false, null]
	 *           [null, "credentials", null]
	 *           [null, false, "host"]
	 *
	 * @param string|null  $fs_method_constant_value The value of the FS_METHOD constant to test.
	 * @param string|false $ftp_credentials_option_value The value of the 'ftp_credentials' option to test.
	 * @param string|false $ftp_host_option_value The value of the FTP_HOST constant to test.
	 */
	public function test_get_wp_filesystem_method_with_fs_method_or_ftp_constant_and_no_wp_filesystem( $fs_method_constant_value, $ftp_credentials_option_value, $ftp_host_option_value ) {
		Constants::set_constant( 'FS_METHOD', $fs_method_constant_value );
		$this->register_legacy_proxy_function_mocks(
			array(
				'get_option'            => fn( $name, $default_value = false ) => 'ftp_credentials' === $name ? $ftp_credentials_option_value : get_option( $name, $default_value ),
				'get_filesystem_method' => fn() => false,
			)
		);
		Constants::set_constant( 'FTP_HOST', $ftp_host_option_value );

		$this->assertEquals( 'direct', FilesystemUtil::get_wp_filesystem_method_or_direct() );
	}

	/**
	 * @testdox 'get_wp_filesystem_direct' returns a WP_Filesystem_Direct instance regardless of FS_METHOD.
	 */
	public function test_get_wp_filesystem_direct_returns_direct_even_with_ftp_method(): void {
		Constants::set_constant( 'FS_METHOD', 'ftpext' );
		Constants::set_constant( 'FTP_HOST', 'ftp.example.com' );

		$result = FilesystemUtil::get_wp_filesystem_direct();

		$this->assertInstanceOf( WP_Filesystem_Direct::class, $result );
		$this->assertSame( 'direct', $result->method );
	}

	/**
	 * @testdox 'get_wp_filesystem_direct' returns the same cached instance on repeated calls.
	 */
	public function test_get_wp_filesystem_direct_caches_instance(): void {
		$first  = FilesystemUtil::get_wp_filesystem_direct();
		$second = FilesystemUtil::get_wp_filesystem_direct();

		$this->assertSame( $first, $second );
	}

	/**
	 * @testdox 'get_wp_filesystem_direct' returns an instance whose method is 'direct' when used to write to a known-writable temp dir.
	 */
	public function test_get_wp_filesystem_direct_writes_through_native_php(): void {
		$dir = sys_get_temp_dir() . '/wc-fsutil-write-' . wp_generate_uuid4();
		wp_mkdir_p( $dir );
		$this->temp_dirs[] = $dir;

		$path  = $dir . '/sentinel.txt';
		$value = 'hello-' . wp_generate_uuid4();
		try {
			$wp_fs  = FilesystemUtil::get_wp_filesystem_direct();
			$result = $wp_fs->put_contents( $path, $value );
		} finally {
			if ( file_exists( $path ) ) {
				$this->temp_files[] = $path;
			}
		}

		$this->assertTrue( $result );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file we just wrote, not a remote URL.
		$this->assertSame( $value, file_get_contents( $path ) );

		// A successful put_contents() with no explicit mode proves the FS_CHMOD_*
		// constants were available; assert them directly to lock in the fix for
		// the "Undefined constant FS_CHMOD_FILE" fatal that motivated this method.
		$this->assertTrue( defined( 'FS_CHMOD_DIR' ) );
		$this->assertTrue( defined( 'FS_CHMOD_FILE' ) );
	}

	/**
	 * @testdox 'validate_upload_file_path' returns without throwing for a real file inside ABSPATH.
	 */
	public function test_validate_upload_file_path_success(): void {
		$this->expectNotToPerformAssertions();

		// Use an existing readable core file so the test does not depend on
		// ABSPATH being writable.
		FilesystemUtil::validate_upload_file_path( ABSPATH . 'index.php' );
	}

	/**
	 * @testdox 'validate_upload_file_path' throws an exception if the file path is not readable.
	 */
	public function test_validate_upload_file_path_failure_on_not_readable(): void {
		$this->expectException( 'Exception' );

		FilesystemUtil::validate_upload_file_path( ABSPATH . 'definitely-does-not-exist-' . wp_generate_uuid4() . '.txt' );
	}

	/**
	 * @testdox 'validate_upload_file_path' throws when the file is outside ABSPATH and the uploads directory.
	 */
	public function test_validate_upload_file_path_failure_on_not_in_directory(): void {
		$this->expectException( 'Exception' );

		$outside_dir = sys_get_temp_dir() . '/wc-fsutil-outside-' . wp_generate_uuid4();
		$path        = $this->make_temp_file( $outside_dir );

		// Make sure the temp file is genuinely outside ABSPATH and uploads.
		$abspath_real = wp_normalize_path( realpath( ABSPATH ) );
		$path_real    = wp_normalize_path( realpath( $path ) );
		$this->assertStringStartsNotWith( $abspath_real, $path_real );

		FilesystemUtil::validate_upload_file_path( $path );
	}

	/**
	 * @testdox 'validate_upload_file_path' returns without throwing for a real file inside the uploads directory.
	 */
	public function test_validate_upload_file_path_success_with_upload_dir(): void {
		$this->expectNotToPerformAssertions();

		$upload_dir = wp_get_upload_dir();
		$path       = $this->make_temp_file( $upload_dir['basedir'] );

		FilesystemUtil::validate_upload_file_path( $path );
	}

	/**
	 * @testdox 'validate_upload_file_path' accepts a file:// protocol prefix on a real path inside ABSPATH.
	 */
	public function test_validate_upload_file_path_success_with_file_protocol(): void {
		$this->expectNotToPerformAssertions();

		// Use an existing readable core file so the test does not depend on
		// ABSPATH being writable.
		FilesystemUtil::validate_upload_file_path( 'file://' . ABSPATH . 'index.php' );
	}

	/**
	 * Absolute paths outside both ABSPATH and the uploads directory.
	 *
	 * @return array<string, array<string>>
	 */
	public function provider_paths_outside_allowed_directories(): array {
		return array(
			'outside root'       => array( '/outside-root/x.csv' ),
			'double slash'       => array( '//host/share/x.csv' ),
			'double backslash'   => array( '\\\\host\\share\\x.csv' ),
			'backslash prefixed' => array( '\\\\?\\UNC\\host\\share\\x.csv' ),
			'phar stream'        => array( 'phar:///outside-root/x.phar/x.csv' ),
			'drive backslash'    => array( 'C:\\outside-root\\x.csv' ),
			'drive slash'        => array( 'C:/outside-root/x.csv' ),
			'traversal'          => array( ABSPATH . '../outside-root/x.csv' ),
		);
	}

	/**
	 * Replace the memoized direct filesystem with a mock that records every
	 * path passed to is_readable(). Recording keeps the check visible even
	 * when the code under test catches exceptions.
	 *
	 * @param array $checked_paths Receives the checked paths.
	 * @return void
	 */
	private function mock_direct_filesystem( array &$checked_paths ): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

		$mock = $this->createMock( WP_Filesystem_Direct::class );
		$mock->method( 'abspath' )->willReturn( ABSPATH );
		$mock->method( 'is_readable' )->willReturnCallback(
			function ( $path ) use ( &$checked_paths ) {
				$checked_paths[] = $path;
				return false;
			}
		);

		$property = new \ReflectionProperty( FilesystemUtil::class, 'cached_direct_filesystem' );
		$property->setAccessible( true );
		$property->setValue( null, $mock );
	}

	/**
	 * @testdox 'validate_upload_file_path' checks the location before reading the file.
	 * @dataProvider provider_paths_outside_allowed_directories
	 *
	 * @param string $path A path outside the allowed directories.
	 */
	public function test_validate_upload_file_path_checks_location_first( string $path ): void {
		$checked_paths = array();
		$this->mock_direct_filesystem( $checked_paths );

		$thrown = null;
		try {
			FilesystemUtil::validate_upload_file_path( $path );
		} catch ( \Exception $e ) {
			$thrown = $e;
		}

		$this->assertInstanceOf( \Exception::class, $thrown );
		$this->assertSame( array(), $checked_paths );
	}

	/**
	 * @testdox 'resolve_upload_file_path' does not read a path outside the allowed directories.
	 * @dataProvider provider_paths_outside_allowed_directories
	 *
	 * @param string $path A path outside the allowed directories.
	 */
	public function test_resolve_upload_file_path_checks_location_first( string $path ): void {
		$checked_paths = array();
		$this->mock_direct_filesystem( $checked_paths );

		$this->assertSame( ABSPATH . $path, FilesystemUtil::resolve_upload_file_path( $path ) );

		$upload_basedir = wp_get_upload_dir()['basedir'];
		foreach ( $checked_paths as $checked_path ) {
			$this->assertTrue(
				0 === strpos( $checked_path, ABSPATH ) || 0 === strpos( $checked_path, $upload_basedir ),
				"Read a path outside the allowed directories: $checked_path"
			);
		}
	}

	/**
	 * @testdox 'validate_upload_file_path' accepts a file in a symlinked directory, but throws when '..' after the link leads outside the allowed locations.
	 */
	public function test_validate_upload_file_path_failure_on_traversal_through_symlink(): void {
		$outside_dir = sys_get_temp_dir() . '/wc-fsutil-outside-' . wp_generate_uuid4();
		wp_mkdir_p( $outside_dir . '/linked' );
		array_push( $this->temp_dirs, $outside_dir . '/linked', $outside_dir );
		$linked_file  = $this->make_temp_file( $outside_dir . '/linked' );
		$outside_file = $this->make_temp_file( $outside_dir );

		$link = wp_get_upload_dir()['basedir'] . '/wc-fsutil-link-' . wp_generate_uuid4();
		if ( ! @symlink( $outside_dir . '/linked', $link ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is handled below.
			$this->markTestSkipped( 'Symlinks are not supported in this environment.' );
		}
		$this->temp_files[] = $link;

		FilesystemUtil::validate_upload_file_path( $link . '/' . basename( $linked_file ) );

		// The OS follows the link before applying '..', so this opens the file outside uploads.
		$path = $link . '/../' . basename( $outside_file );
		$this->assertFileExists( $path );

		$this->expectException( 'Exception' );
		FilesystemUtil::validate_upload_file_path( $path );
	}

	/**
	 * @testdox 'validate_upload_file_path' does not resolve a '..' path on disk when its text is outside the allowed locations.
	 */
	public function test_validate_upload_file_path_does_not_resolve_traversal_outside_allowed_directories(): void {
		$outside_dir = sys_get_temp_dir() . '/wc-fsutil-outside-' . wp_generate_uuid4();
		$file        = $this->make_temp_file( $outside_dir );
		$path        = $outside_dir . '/../' . basename( $outside_dir ) . '/' . basename( $file );
		$is_cached   = fn() => array() !== preg_grep( '#' . preg_quote( basename( $outside_dir ), '#' ) . '#', array_keys( realpath_cache_get() ) );

		// realpath() can't be mocked here, but PHP caches every path that it resolves.
		clearstatcache( true );
		$thrown = null;
		try {
			FilesystemUtil::validate_upload_file_path( $path );
		} catch ( \Exception $e ) {
			$thrown = $e;
		}

		$this->assertInstanceOf( \Exception::class, $thrown );
		$this->assertFalse( $is_cached(), 'A path outside the allowed directories was resolved on disk.' );

		realpath( $path );
		$this->assertTrue( $is_cached(), 'The realpath cache must be enabled for this test to be meaningful.' );
	}

	/**
	 * @testdox 'validate_upload_file_path' accepts a file in an uploads directory configured with '..' in its path.
	 */
	public function test_validate_upload_file_path_success_with_traversal_in_upload_dir(): void {
		$this->expectNotToPerformAssertions();

		$basedir = wp_get_upload_dir()['basedir'];
		$path    = $this->make_temp_file( $basedir );
		add_filter(
			'upload_dir',
			function ( $uploads ) use ( $basedir ) {
				$uploads['basedir'] = $basedir . '/../' . basename( $basedir );
				return $uploads;
			}
		);

		FilesystemUtil::validate_upload_file_path( wp_get_upload_dir()['basedir'] . '/' . basename( $path ) );
	}

	/**
	 * @testdox 'resolve_upload_file_path' resolves a path relative to ABSPATH.
	 */
	public function test_resolve_upload_file_path_relative_to_abspath(): void {
		$this->assertSame( ABSPATH . 'index.php', FilesystemUtil::resolve_upload_file_path( 'index.php' ) );
	}

	/**
	 * @testdox 'resolve_upload_file_path' returns a readable absolute path as-is.
	 */
	public function test_resolve_upload_file_path_absolute(): void {
		$upload_dir = wp_get_upload_dir();
		$path       = $this->make_temp_file( $upload_dir['basedir'] );

		$this->assertSame( $path, FilesystemUtil::resolve_upload_file_path( $path ) );
	}

	/**
	 * @testdox 'resolve_upload_file_path' resolves a path relative to the uploads directory.
	 */
	public function test_resolve_upload_file_path_relative_to_uploads(): void {
		$upload_dir = wp_get_upload_dir();
		$path       = $this->make_temp_file( $upload_dir['basedir'] );

		$this->assertSame( $path, FilesystemUtil::resolve_upload_file_path( basename( $path ) ) );
	}

	/**
	 * @testdox 'resolve_upload_file_path' resolves a path relative to the site root when wp-content lives outside ABSPATH (e.g. symlinked-core hosts).
	 */
	public function test_resolve_upload_file_path_relative_to_site_root(): void {
		$site_root   = sys_get_temp_dir() . '/wc-fsutil-siteroot-' . wp_generate_uuid4();
		$uploads_dir = $site_root . '/wp-content/uploads';
		$path        = $this->make_temp_file( $uploads_dir );

		$this->temp_dirs[] = $site_root . '/wp-content';
		$this->temp_dirs[] = $site_root;

		Constants::set_constant( 'WP_CONTENT_DIR', $site_root . '/wp-content' );
		add_filter(
			'upload_dir',
			function ( $dirs ) use ( $uploads_dir ) {
				$dirs['basedir'] = $uploads_dir;
				$dirs['path']    = $uploads_dir;
				return $dirs;
			}
		);

		$this->assertSame( $path, FilesystemUtil::resolve_upload_file_path( 'wp-content/uploads/' . basename( $path ) ) );
	}

	/**
	 * @testdox 'resolve_upload_file_path' never uses a stream URL as-is: probing user-supplied streams (e.g. phar://) with is_readable() could trigger wrapper side effects.
	 */
	public function test_resolve_upload_file_path_does_not_use_stream_urls_as_is(): void {
		foreach ( array( 'phar://evil.phar/payload.csv', 'PHAR://evil.phar/payload.csv' ) as $stream_url ) {
			$this->assertSame( ABSPATH . $stream_url, FilesystemUtil::resolve_upload_file_path( $stream_url ) );
		}
	}

	/**
	 * @testdox 'resolve_upload_file_path' returns the ABSPATH fallback for paths containing NUL bytes without throwing.
	 */
	public function test_resolve_upload_file_path_nul_byte(): void {
		$file_path = "sample.csv\0.txt";

		$this->assertSame( ABSPATH . $file_path, FilesystemUtil::resolve_upload_file_path( $file_path ) );
	}

	/**
	 * @testdox 'resolve_upload_file_path' skips a readable site-root file outside ABSPATH and uploads and returns the ABSPATH fallback, which 'validate_upload_file_path' rejects.
	 */
	public function test_resolve_upload_file_path_skips_site_root_file_outside_allowed_locations(): void {
		$site_root = sys_get_temp_dir() . '/wc-fsutil-siteroot-' . wp_generate_uuid4();
		$path      = $this->make_temp_file( $site_root );
		$file_name = basename( $path );

		Constants::set_constant( 'WP_CONTENT_DIR', $site_root . '/wp-content' );

		$resolved = FilesystemUtil::resolve_upload_file_path( $file_name );
		$this->assertSame( ABSPATH . $file_name, $resolved );

		$this->expectException( \Exception::class );
		FilesystemUtil::validate_upload_file_path( $resolved );
	}

	/**
	 * @testdox 'resolve_upload_file_path' prefers the uploads candidate when a readable site-root file outside the allowlist shadows it.
	 */
	public function test_resolve_upload_file_path_prefers_allowed_uploads_over_site_root_shadow(): void {
		$upload_dir   = wp_get_upload_dir();
		$uploads_file = $this->make_temp_file( $upload_dir['basedir'] );
		$file_name    = basename( $uploads_file );
		$site_root    = sys_get_temp_dir() . '/wc-fsutil-siteroot-' . wp_generate_uuid4();

		wp_mkdir_p( $site_root );
		$this->temp_dirs[] = $site_root;
		$site_root_file    = $site_root . '/' . $file_name;
		FilesystemUtil::get_wp_filesystem_direct()->put_contents( $site_root_file, '' );
		$this->temp_files[] = $site_root_file;

		Constants::set_constant( 'WP_CONTENT_DIR', $site_root . '/wp-content' );

		$this->assertSame(
			$uploads_file,
			FilesystemUtil::resolve_upload_file_path( $file_name ),
			'A readable site-root candidate outside the allowlist must not shadow the valid uploads candidate.'
		);
	}

	/**
	 * @testdox 'resolve_upload_file_path' prefers the ABSPATH candidate when the same relative path is readable in multiple bases.
	 */
	public function test_resolve_upload_file_path_prefers_abspath_over_uploads(): void {
		$upload_dir   = wp_get_upload_dir();
		$uploads_file = $this->make_temp_file( $upload_dir['basedir'] );
		$file_name    = basename( $uploads_file );
		$abspath_file = ABSPATH . $file_name;

		FilesystemUtil::get_wp_filesystem_direct()->put_contents( $abspath_file, '' );
		$this->temp_files[] = $abspath_file;

		$this->assertSame(
			$abspath_file,
			FilesystemUtil::resolve_upload_file_path( $file_name ),
			'The ABSPATH candidate must take precedence over the uploads-directory candidate.'
		);
	}

	/**
	 * @testdox 'resolve_upload_file_path' falls back to the ABSPATH-relative path when nothing is readable.
	 */
	public function test_resolve_upload_file_path_fallback_when_unreadable(): void {
		$file_path = 'definitely-does-not-exist-' . wp_generate_uuid4() . '.csv';

		$this->assertSame( ABSPATH . $file_path, FilesystemUtil::resolve_upload_file_path( $file_path ) );
	}

	/**
	 * @testdox 'file_is_in_directory' keeps stream-wrapper (e.g. s3://) containment intact for upload paths.
	 *
	 * Exercises the non-file:// protocol branch of the containment check. The
	 * public validate_upload_file_path() gates on is_readable() first, which a
	 * real direct filesystem cannot satisfy for an unregistered s3:// path in a
	 * unit test, so the protocol branch is verified directly. This restores the
	 * coverage previously provided by the (now removed) abspath()-mocking test
	 * and locks in the no-regression claim for WordPress VIP / S3-Uploads sites.
	 */
	public function test_file_is_in_directory_handles_stream_wrapper_protocol(): void {
		$method = new \ReflectionMethod( FilesystemUtil::class, 'file_is_in_directory' );
		$method->setAccessible( true );

		// A path inside an s3:// uploads basedir is contained.
		$this->assertTrue(
			$method->invoke( null, 's3://mock-bucket/test.txt', 's3://mock-bucket/' )
		);
		// A path under a different bucket is rejected.
		$this->assertFalse(
			$method->invoke( null, 's3://other-bucket/test.txt', 's3://mock-bucket/' )
		);
	}

	/**
	 * @testdox get_content_directory_relative_path() derives the path from WP_CONTENT_DIR when it lives under ABSPATH.
	 * @dataProvider provider_content_dir_under_abspath
	 *
	 * @param string $abspath        The ABSPATH value to use.
	 * @param string $wp_content_dir The WP_CONTENT_DIR value to use.
	 * @param string $expected       The expected root-relative content path.
	 */
	public function test_get_content_directory_relative_path_under_abspath( string $abspath, string $wp_content_dir, string $expected ): void {
		Constants::set_constant( 'ABSPATH', $abspath );
		Constants::set_constant( 'WP_CONTENT_DIR', $wp_content_dir );

		$this->assertSame( $expected, FilesystemUtil::get_content_directory_relative_path() );
	}

	/**
	 * Data provider for content directories located under ABSPATH.
	 *
	 * @return array<array<string>>
	 */
	public function provider_content_dir_under_abspath(): array {
		return array(
			// Default layout.
			array( '/var/www/html/', '/var/www/html/wp-content', '/wp-content' ),
			// Renamed content directory.
			array( '/var/www/html/', '/var/www/html/custom-content', '/custom-content' ),
			// Nested content directory.
			array( '/var/www/html/', '/var/www/html/wp/content', '/wp/content' ),
			// WordPress in a subdirectory.
			array( '/var/www/html/wp/', '/var/www/html/wp/wp-content', '/wp-content' ),
		);
	}

	/**
	 * @testdox get_content_directory_relative_path() falls back to the content URL path when WP_CONTENT_DIR is not under ABSPATH.
	 * @dataProvider provider_content_dir_outside_abspath
	 *
	 * @param string $abspath        The ABSPATH value to use.
	 * @param string $wp_content_dir The WP_CONTENT_DIR value to use.
	 */
	public function test_get_content_directory_relative_path_falls_back_to_content_url( string $abspath, string $wp_content_dir ): void {
		Constants::set_constant( 'ABSPATH', $abspath );
		Constants::set_constant( 'WP_CONTENT_DIR', $wp_content_dir );

		// When the content directory is not under ABSPATH the path must come from the content URL,
		// never from a bogus ABSPATH-relative substring of WP_CONTENT_DIR.
		$expected = wp_parse_url( content_url(), PHP_URL_PATH );

		$this->assertSame( $expected, FilesystemUtil::get_content_directory_relative_path() );
	}

	/**
	 * Data provider for content directories that are not located under ABSPATH.
	 *
	 * @return array<array<string>>
	 */
	public function provider_content_dir_outside_abspath(): array {
		return array(
			// Bedrock-style sibling directory.
			array( '/var/www/html/wp/', '/var/www/html/app' ),
			// Sibling sharing a name prefix (must not false-match ABSPATH).
			array( '/var/www/html/', '/var/www/htmlx/wp-content' ),
			// Unrelated absolute path.
			array( '/var/www/html/', '/totally/different/app' ),
			// Empty ABSPATH.
			array( '', '/var/www/html/wp-content' ),
		);
	}

	/**
	 * @testdox 'mkdir_p_not_indexable' writes the expected .htaccess based on the allow_file_access flag.
	 *
	 * @testWith [false, "deny from all"]
	 *           [true, "Options -Indexes"]
	 *
	 * @param bool   $allow_file_access Whether file access should be allowed.
	 * @param string $expected_htaccess The expected .htaccess content.
	 */
	public function test_mkdir_p_not_indexable_writes_expected_htaccess( bool $allow_file_access, string $expected_htaccess ): void {
		$callback = fn() => 'direct';
		add_filter( 'filesystem_method', $callback );

		$dir = trailingslashit( get_temp_dir() ) . 'wc-mkdir-not-indexable-' . ( $allow_file_access ? 'allow' : 'deny' );
		$this->delete_test_dir( $dir );

		try {
			FilesystemUtil::mkdir_p_not_indexable( $dir, $allow_file_access );

			$wp_fs = FilesystemUtil::get_wp_filesystem();
			$this->assertDirectoryExists( $dir, 'The directory should be created.' );
			$this->assertSame(
				$expected_htaccess,
				trim( (string) $wp_fs->get_contents( trailingslashit( $dir ) . '.htaccess' ) ),
				'The .htaccess content should reflect the allow_file_access flag.'
			);
			$this->assertTrue(
				$wp_fs->exists( trailingslashit( $dir ) . 'index.html' ),
				'An empty index.html should be created to prevent directory listing.'
			);
		} finally {
			$this->delete_test_dir( $dir );
		}
	}

	/**
	 * @testdox 'mkdir_p_not_indexable' defaults to denying all access when no flag is passed.
	 */
	public function test_mkdir_p_not_indexable_defaults_to_deny_all(): void {
		$callback = fn() => 'direct';
		add_filter( 'filesystem_method', $callback );

		$dir = trailingslashit( get_temp_dir() ) . 'wc-mkdir-not-indexable-default';
		$this->delete_test_dir( $dir );

		try {
			FilesystemUtil::mkdir_p_not_indexable( $dir );

			$wp_fs = FilesystemUtil::get_wp_filesystem();
			$this->assertSame(
				'deny from all',
				trim( (string) $wp_fs->get_contents( trailingslashit( $dir ) . '.htaccess' ) ),
				'Omitting the allow_file_access argument should keep the deny-all default.'
			);
		} finally {
			$this->delete_test_dir( $dir );
		}
	}

	/**
	 * @testdox 'mkdir_p_not_indexable' leaves an existing directory's .htaccess untouched.
	 */
	public function test_mkdir_p_not_indexable_does_not_overwrite_existing_directory(): void {
		$callback = fn() => 'direct';
		add_filter( 'filesystem_method', $callback );

		$dir = trailingslashit( get_temp_dir() ) . 'wc-mkdir-not-indexable-existing';
		$this->delete_test_dir( $dir );

		try {
			// First call creates the directory with the deny-all default.
			FilesystemUtil::mkdir_p_not_indexable( $dir );

			// A later call requesting file access must not rewrite the existing .htaccess.
			FilesystemUtil::mkdir_p_not_indexable( $dir, true );

			$wp_fs = FilesystemUtil::get_wp_filesystem();
			$this->assertSame(
				'deny from all',
				trim( (string) $wp_fs->get_contents( trailingslashit( $dir ) . '.htaccess' ) ),
				'An existing directory should keep its original .htaccess.'
			);
		} finally {
			$this->delete_test_dir( $dir );
		}
	}

	/**
	 * Removes a test directory and its contents if it exists.
	 *
	 * @param string $dir The directory to delete.
	 * @return void
	 */
	private function delete_test_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		FilesystemUtil::get_wp_filesystem()->rmdir( $dir, true );
	}
}
