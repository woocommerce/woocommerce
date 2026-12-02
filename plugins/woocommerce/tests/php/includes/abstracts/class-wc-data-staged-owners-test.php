<?php
/**
 * Spike measurements of the per-plugin check of the staged twin hooks: which owner each kind of callback gets, and
 * where the check refuses wrongly or misses a listener.
 *
 * @package WooCommerce\Tests\Abstracts
 */

declare( strict_types = 1 );

// phpcs:disable Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps, WordPress.WP.AlternativeFunctions, Squiz.PHP.Eval.Discouraged -- Spike test that writes plugin, theme and mu-plugin fixtures.
/**
 * Fires woocommerce_order_after_calculate_totals on a marked order with listeners from fixture plugins, themes and
 * mu-plugins, and records whether the call is refused and which listeners ran.
 */
class WC_Data_Staged_Owners_Test extends WC_Unit_Test_Case {

	const HOOK = 'woocommerce_order_after_calculate_totals';

	/**
	 * Files and folders the test created.
	 *
	 * @var string[]
	 */
	private static $created = array();

	/**
	 * Listeners that ran, by name.
	 *
	 * @var string[]
	 */
	public static $ran = array();

	/**
	 * Remove the fixtures, so a mu-plugin is not loaded by the next bootstrap.
	 */
	public static function tearDownAfterClass(): void {
		foreach ( array_reverse( self::$created ) as $path ) {
			if ( is_link( $path ) || is_file( $path ) ) {
				unlink( $path );
			} elseif ( is_dir( $path ) ) {
				rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}
		parent::tearDownAfterClass();
	}

	/**
	 * Reset the record of listeners that ran, and remove all listeners of the hook and its twin.
	 */
	public function setUp(): void {
		parent::setUp();
		self::$ran = array();
		remove_all_actions( self::HOOK );
		remove_all_actions( self::HOOK . '_staged' );
	}

	/**
	 * @testdox Fixture owners: plugin folder, class of the object for an inherited method, closure, theme, mu-plugin, eval, PHP and WordPress functions.
	 */
	public function test_owner_of_each_kind_of_callback(): void {
		$this->load_fixtures();
		$cases = array(
			'plugin method'                    => array( array( new Twin_Owner_A(), 'old' ), 'twin-owner-a' ),
			'inherited method, object of B'    => array( array( new Twin_Owner_B(), 'old' ), 'twin-owner-b' ),
			'inherited method, static B'       => array( 'Twin_Owner_B::static_old', 'twin-owner-b' ),
			'closure from a plugin file'       => array( Twin_Owner_A::closure(), 'twin-owner-a' ),
			'Closure::fromCallable on B'       => array( Closure::fromCallable( array( new Twin_Owner_B(), 'old' ) ), 'twin-owner-a' ),
			'theme functions.php'              => array( 'twin_owner_theme_listener', 'theme:twin-owner-theme' ),
			'mu-plugin file'                   => array( 'twin_owner_mu_listener', 'mu-plugin:twin-owner-mu.php' ),
			'eval in a snippets plugin'        => array( 'twin_owner_snippet_one', 'twin-owner-snippets' ),
			'PHP internal function'            => array( 'strval', 'php' ),
			'WordPress helper __return_true'   => array( '__return_true', 'WordPress' ),
			'symlinked plugin, not registered' => array( 'twin_owner_sym_listener', 'twin-real-sym' ),
		);
		$seen  = array();
		foreach ( $cases as $label => $case ) {
			remove_all_actions( self::HOOK );
			add_action( self::HOOK, $case[0], 10, 2 );
			$seen[ $label ] = $this->owner_in_refusal();
		}
		$this->log( 'owners', $seen );
		foreach ( $cases as $label => $case ) {
			$this->assertStringEndsWith( '/' . $case[1], '/' . $seen[ $label ], $label );
		}

		// WordPress maps a symlinked plugin folder back when it loads the plugin through wp_register_plugin_realpath().
		remove_all_actions( self::HOOK );
		wp_register_plugin_realpath( WP_PLUGIN_DIR . '/twin-owner-sym/sym.php' );
		add_action( self::HOOK, 'twin_owner_sym_listener_2', 10, 2 );
		$this->assertSame( 'twin-owner-sym', $this->owner_in_refusal() );
	}

	/**
	 * @testdox Miss: a plugin with two listeners on the old name and one on the staged name passes, and its second listener does not run.
	 */
	public function test_one_staged_listener_covers_two_old_ones(): void {
		$this->load_fixtures();
		$a = new Twin_Owner_A();
		add_action( self::HOOK, array( $a, 'old' ), 10, 2 );
		add_action( self::HOOK, array( $a, 'second' ), 20, 2 );
		add_action( self::HOOK . '_staged', array( $a, 'staged' ), 10, 2 );

		$this->assertNull( $this->fire() );
		$this->assertSame( array( 'A::staged' ), self::$ran );
	}

	/**
	 * @testdox Correct refusal: B extends A, B registers the inherited method on the old name, A registers on the staged name.
	 */
	public function test_subclass_in_another_plugin_is_its_own_owner(): void {
		$this->load_fixtures();
		add_action( self::HOOK, array( new Twin_Owner_B(), 'old' ), 10, 2 );
		add_action( self::HOOK . '_staged', array( new Twin_Owner_A(), 'staged' ), 10, 2 );

		$this->assertStringContainsString( 'Twin_Owner_B::old (twin-owner-b)', (string) $this->fire() );
	}

	/**
	 * @testdox Miss: two snippets run by eval() in one snippets plugin share an owner, so one staged snippet covers the other.
	 */
	public function test_snippets_share_one_owner(): void {
		$this->load_fixtures();
		add_action( self::HOOK, 'twin_owner_snippet_one', 10, 2 );
		add_action( self::HOOK . '_staged', 'twin_owner_snippet_two', 10, 2 );

		$this->assertNull( $this->fire() );
		$this->assertSame( array( 'snippet_two' ), self::$ran );
	}

	/**
	 * @testdox Miss: plugin X adds __return_true on the old name, plugin Y adds __return_false on the staged name. Both are WordPress functions, so X passes and its value is lost.
	 */
	public function test_wordpress_helpers_share_one_owner(): void {
		$order  = new WC_Order();
		$exempt = Closure::bind(
			function () {
				return $this->is_vat_exempt();
			},
			$order,
			WC_Abstract_Order::class
		);
		$order->set_staged( true );
		add_filter( 'woocommerce_order_is_vat_exempt', '__return_true' );
		$refused_alone = null;
		try {
			$exempt();
		} catch ( WC_Data_Exception $e ) {
			$refused_alone = $e->getMessage();
		}
		add_filter( 'woocommerce_order_is_vat_exempt_staged', '__return_false' );
		$staged_value = $exempt();
		$order->set_staged( false );
		$saving_value = $exempt();
		remove_all_filters( 'woocommerce_order_is_vat_exempt' );
		remove_all_filters( 'woocommerce_order_is_vat_exempt_staged' );

		$this->log( 'wordpress-helpers', compact( 'refused_alone', 'staged_value', 'saving_value' ) );
		$this->assertStringContainsString( '__return_true (WordPress)', (string) $refused_alone );
		$this->assertFalse( $staged_value );
		$this->assertTrue( $saving_value );
	}

	/**
	 * @testdox Webhooks are not checked and do not fire on a staged order.
	 */
	public function test_webhook_is_exempt_and_skipped(): void {
		$webhook = $this->getMockBuilder( WC_Webhook::class )->onlyMethods( array( 'process' ) )->getMock();
		$webhook->expects( $this->never() )->method( 'process' );
		add_action( self::HOOK, array( $webhook, 'process' ) );

		$this->assertNull( $this->fire() );
	}

	/**
	 * @testdox remove_action() on the old name does not remove the staged listener: code that turns a plugin's listener off still gets it on a staged order.
	 */
	public function test_remove_action_on_the_old_name_leaves_the_staged_listener(): void {
		$this->load_fixtures();
		$a = new Twin_Owner_A();
		add_action( self::HOOK, array( $a, 'old' ), 10, 2 );
		add_action( self::HOOK . '_staged', array( $a, 'staged' ), 10, 2 );
		remove_action( self::HOOK, array( $a, 'old' ), 10 );

		$this->assertNull( $this->fire() );
		$this->assertSame( array( 'A::staged' ), self::$ran );
	}

	/**
	 * @testdox Order between plugins on the staged name follows the priorities each plugin chose there, not the old ones.
	 */
	public function test_priority_order_on_the_staged_name(): void {
		$this->load_fixtures();
		$a = new Twin_Owner_A();
		add_action( self::HOOK, array( $a, 'old' ), 10, 2 );
		add_action( self::HOOK, 'twin_owner_theme_listener', 20, 2 );
		add_action( self::HOOK . '_staged', array( $a, 'staged' ), 30, 2 );
		add_action( self::HOOK . '_staged', 'twin_owner_theme_listener', 20, 2 );

		$this->assertNull( $this->fire() );
		$this->assertSame( array( 'theme', 'A::staged' ), self::$ran );
	}

	/**
	 * @testdox A plugin with a listener on the staged name only is never checked, and runs on staged orders only.
	 */
	public function test_staged_only_listener(): void {
		$this->load_fixtures();
		add_action( self::HOOK . '_staged', array( new Twin_Owner_A(), 'staged' ), 10, 2 );

		$this->assertNull( $this->fire() );
		$order = new WC_Order();
		$order->calculate_totals();
		$this->assertSame( array( 'A::staged' ), self::$ran );
	}

	/**
	 * @testdox A staged-only listener on woocommerce_get_product_from_item runs, because Core's has_filter() guard checks both names.
	 */
	public function test_staged_only_listener_behind_has_filter(): void {
		$product = WC_Helper_Product::create_simple_product();
		$order   = new WC_Order();
		$item    = new WC_Order_Item_Product();
		$item->set_product( $product );
		$order->add_item( $item );
		$order->set_staged( true );
		$ran = 0;
		$cb  = static function ( $value ) use ( &$ran ) {
			++$ran;
			return $value;
		};
		add_filter( 'woocommerce_get_product_from_item_staged', $cb );
		$item->get_product();
		remove_filter( 'woocommerce_get_product_from_item_staged', $cb );
		$order->set_staged( false );

		$this->assertSame( 1, $ran );
	}

	/**
	 * @testdox The deprecated woocommerce_order_add_product has no staged twin: a listener refuses stage_product_item() on a marked order.
	 */
	public function test_deprecated_add_product_refuses(): void {
		$order = new WC_Order();
		$cb    = static function () {};
		add_action( 'woocommerce_order_add_product', $cb );
		$order->set_staged( true );
		try {
			$order->stage_product_item( WC_Helper_Product::create_simple_product(), 1 );
			$this->fail( 'Not refused' );
		} catch ( WC_Data_Exception $e ) {
			$this->assertStringContainsString( 'woocommerce_order_add_product', $e->getMessage() );
		} finally {
			$order->set_staged( false );
			remove_action( 'woocommerce_order_add_product', $cb );
		}
	}

	/**
	 * @testdox A listener added after the first check is still checked: the cached result changes with the listeners.
	 */
	public function test_cache_sees_a_listener_added_later(): void {
		$this->load_fixtures();
		$this->assertNull( $this->fire() );
		add_action( self::HOOK, array( new Twin_Owner_A(), 'old' ), 10, 2 );
		$this->assertStringContainsString( 'twin-owner-a', (string) $this->fire() );
	}

	/**
	 * Fire the hook on a marked order through do_staged_action().
	 *
	 * @return string|null The refusal message, or null.
	 */
	private function fire() {
		$order = new WC_Order();
		$order->set_staged( true );
		try {
			( function () {
				$this->do_staged_action( WC_Data_Staged_Owners_Test::HOOK, true, $this );
			} )->call( $order );
		} catch ( WC_Data_Exception $e ) {
			return $e->getMessage();
		} finally {
			$order->set_staged( false );
		}
		return null;
	}

	/**
	 * The owner the refusal names for the only listener.
	 *
	 * @return string
	 */
	private function owner_in_refusal(): string {
		$message = (string) $this->fire();
		return preg_match( '/ \(([^()]+)\)\. While/', $message, $m ) ? $m[1] : 'no refusal: ' . $message;
	}

	/**
	 * Append a measurement to the file in STAGED_OWNERS_LOG.
	 *
	 * @param string $label Label.
	 * @param mixed  $data  Data.
	 */
	private function log( string $label, $data ): void {
		$file = getenv( 'STAGED_OWNERS_LOG' );
		if ( $file ) {
			file_put_contents( $file, wp_json_encode( array( $label => $data ) ) . "\n", FILE_APPEND );
		}
	}

	/**
	 * Write a file, creating its folder, and remember both for cleanup.
	 *
	 * @param string $path File path.
	 * @param string $code File content.
	 */
	private static function write( string $path, string $code ): void {
		if ( ! is_dir( dirname( $path ) ) ) {
			wp_mkdir_p( dirname( $path ) );
			self::$created[] = dirname( $path );
		}
		file_put_contents( $path, $code );
		self::$created[] = $path;
	}

	/**
	 * Write and load the fixture plugins, theme, mu-plugin and the symlinked plugin once.
	 */
	private function load_fixtures(): void {
		if ( class_exists( 'Twin_Owner_A', false ) ) {
			return;
		}
		$ran = 'WC_Data_Staged_Owners_Test::$ran[] =';
		self::write(
			WP_PLUGIN_DIR . '/twin-owner-a/a.php',
			"<?php class Twin_Owner_A {
				public function old() { $ran 'A::old'; }
				public function second() { $ran 'A::second'; }
				public function staged() { $ran 'A::staged'; }
				public static function static_old() { $ran 'A::static_old'; }
				public static function closure() { return static function () { $ran 'A::closure'; }; }
			}"
		);
		self::write( WP_PLUGIN_DIR . '/twin-owner-b/b.php', '<?php class Twin_Owner_B extends Twin_Owner_A {}' );
		self::write( get_theme_root() . '/twin-owner-theme/functions.php', "<?php function twin_owner_theme_listener() { $ran 'theme'; }" );
		self::write( WPMU_PLUGIN_DIR . '/twin-owner-mu.php', "<?php function twin_owner_mu_listener() { $ran 'mu'; }" );
		self::write( WP_PLUGIN_DIR . '/twin-owner-snippets/runner.php', '<?php function twin_owner_snippets_run( $code ) { eval( $code ); }' );
		$real = get_temp_dir() . 'twin-real-sym';
		self::write( "$real/sym.php", "<?php function twin_owner_sym_listener() { $ran 'sym'; } function twin_owner_sym_listener_2() { $ran 'sym2'; }" );
		symlink( $real, WP_PLUGIN_DIR . '/twin-owner-sym' );
		self::$created[] = WP_PLUGIN_DIR . '/twin-owner-sym';

		require WP_PLUGIN_DIR . '/twin-owner-a/a.php';
		require WP_PLUGIN_DIR . '/twin-owner-b/b.php';
		require get_theme_root() . '/twin-owner-theme/functions.php';
		require WPMU_PLUGIN_DIR . '/twin-owner-mu.php';
		require WP_PLUGIN_DIR . '/twin-owner-snippets/runner.php';
		require WP_PLUGIN_DIR . '/twin-owner-sym/sym.php';
		twin_owner_snippets_run( "function twin_owner_snippet_one() { $ran 'snippet_one'; }" );
		twin_owner_snippets_run( "function twin_owner_snippet_two() { $ran 'snippet_two'; }" );
	}
}
