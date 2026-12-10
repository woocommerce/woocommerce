<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine;

use Codeception\Stub\Expected;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\Renderer;
use Automattic\WooCommerce\EmailEditor\Engine\Personalizer;
use MailPoet\WP\Functions as WPFunctions;

/**
 * Unit test for Send_Preview_Email_Test class.
 */
class Send_Preview_Email_Test extends \Email_Editor_Integration_Test_Case {

	/**
	 * Instance of Send_Preview_Email
	 *
	 * @var Send_Preview_Email
	 */
	private $send_preview_email;

	/**
	 * Instance of Renderer
	 *
	 * @var Renderer
	 */
	private $renderer_mock;

	/**
	 * Callback to register the test email post type.
	 *
	 * @var callable
	 */
	private $post_register_callback;

	/**
	 * Set up before each test
	 */
	public function setUp(): void {
		parent::setUp();

		$this->post_register_callback = function ( $post_types ) {
			$post_types[] = array(
				'name' => 'custom_email_type',
				'args' => array(),
				'meta' => array(),
			);
			return $post_types;
		};
		add_filter( 'woocommerce_email_editor_post_types', $this->post_register_callback );

		$this->renderer_mock = $this->createMock( Renderer::class );
		$this->renderer_mock->method( 'render' )->willReturn(
			array(
				'html' => 'test html',
				'text' => 'test text',
			)
		);

		$this->send_preview_email = $this->getServiceWithOverrides(
			Send_Preview_Email::class,
			array(
				'renderer' => $this->renderer_mock,
			)
		);
	}

	/**
	 * Test it sends preview email.
	 */
	public function testItSendsPreviewEmail(): void {
		$mock = $this->createPartialMock( Send_Preview_Email::class, array( 'send_email', 'set_personalize_content' ) );
		$mock->expects( $this->once() )
			->method( 'send_email' )
			->willReturn( true );
		$mock->method( 'set_personalize_content' )
			->willReturnArgument( 0 );

		$personalizer = $this->createMock( Personalizer::class );
		$mock->__construct( $this->renderer_mock, $personalizer );

		$email_post_id = $this->factory->post->create(
			array(
				'post_type'    => 'custom_email_type',
				'post_content' => '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link has-background wp-element-button">Button</a></div><!-- /wp:button -->',
			)
		);

		$post_data = array(
			'newsletterId' => 2,
			'email'        => 'hello@example.com',
			'postId'       => $email_post_id,
		);

		$result = $mock->send_preview_email( $post_data );

		$this->assertTrue( $result );
	}

	/**
	 * Test it returns the status of send_mail.
	 */
	public function testItReturnsTheStatusOfSendMail(): void {
		$mailing_status = false;

		$mock = $this->createPartialMock( Send_Preview_Email::class, array( 'send_email', 'set_personalize_content' ) );
		$mock->expects( $this->once() )
			->method( 'send_email' )
			->willReturn( $mailing_status );

		$mock->method( 'set_personalize_content' )
			->willReturnArgument( 0 );

		$personalizer = $this->createMock( Personalizer::class );
		$mock->__construct( $this->renderer_mock, $personalizer );

		$email_post_id = $this->factory->post->create(
			array(
				'post_type'    => 'custom_email_type',
				'post_content' => '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link has-background wp-element-button">Button</a></div><!-- /wp:button -->',
			)
		);

		$post_data = array(
			'newsletterId' => 2,
			'email'        => 'hello@example.com',
			'postId'       => $email_post_id,
		);

		$result = $mock->send_preview_email( $post_data );

		$this->assertEquals( $mailing_status, $result );
	}

	/**
	 * Test the preview email subject defaults to the post title.
	 */
	public function testGetPreviewEmailSubjectDefaultsToPostTitle(): void {
		$post = $this->factory->post->create_and_get(
			array(
				'post_title' => 'My Email Subject',
			)
		);
		$this->assertInstanceOf( \WP_Post::class, $post );
		/**
		 * Email post used for preview testing.
		 *
		 * @var \WP_Post $post
		 */

		$result = $this->send_preview_email->get_preview_email_subject( $post );

		$this->assertEquals( 'My Email Subject', $result );
	}

	/**
	 * Test the preview email subject can be filtered.
	 */
	public function testGetPreviewEmailSubjectCanBeFiltered(): void {
		$post = $this->factory->post->create_and_get(
			array(
				'post_title' => 'Original Subject',
			)
		);
		$this->assertInstanceOf( \WP_Post::class, $post );
		/**
		 * Email post used for preview testing.
		 *
		 * @var \WP_Post $post
		 */

		$filter = function ( $subject, $filter_post ) use ( $post ) {
			$this->assertInstanceOf( \WP_Post::class, $filter_post );
			$this->assertEquals( $post->ID, $filter_post->ID );
			return 'Filtered: ' . $subject;
		};
		add_filter( 'woocommerce_email_editor_send_preview_email_subject', $filter, 10, 2 );

		$result = $this->send_preview_email->get_preview_email_subject( $post );

		$this->assertEquals( 'Filtered: Original Subject', $result );

		remove_filter( 'woocommerce_email_editor_send_preview_email_subject', $filter );
	}

	/**
	 * Test compatibility with existing subclass overrides.
	 */
	public function testLegacyPersonalizerOverrideRemainsCompatible(): void {
		$preview = new class( $this->renderer_mock, $this->createMock( Personalizer::class ) ) extends Send_Preview_Email {
			/**
			 * Override personalization using the original public signature.
			 *
			 * @param string $content HTML content.
			 * @return string
			 */
			public function set_personalize_content( string $content ): string {
				return 'Overridden: ' . $content;
			}
		};

		$post = $this->factory->post->create_and_get();
		$this->assertInstanceOf( \WP_Post::class, $post );
		/**
		 * Email post used for preview testing.
		 *
		 * @var \WP_Post $post
		 */

		$this->assertSame( 'Overridden: test html', $preview->render_html( $post ) );
	}

	/**
	 * Test that preview post context does not leak into direct calls.
	 */
	public function testPreviewPostContextIsReset(): void {
		$post           = $this->factory->post->create_and_get();
		$this->assertInstanceOf( \WP_Post::class, $post );
		/**
		 * Email post used for preview testing.
		 *
		 * @var \WP_Post $post
		 */
		$received_posts = array();

		$filter = function ( $context, $email_post = null ) use ( &$received_posts ) {
			$received_posts[] = $email_post;
			return $context;
		};

		add_filter( 'woocommerce_email_editor_send_preview_email_personalizer_context', $filter, 10, 2 );

		try {
			$this->send_preview_email->render_html( $post );
			$this->send_preview_email->set_personalize_content( 'test html' );
		} finally {
			remove_filter( 'woocommerce_email_editor_send_preview_email_personalizer_context', $filter );
		}

		$this->assertCount( 2, $received_posts );
		$this->assertInstanceOf( \WP_Post::class, $received_posts[0] );
		/**
		 * First post received by the filter.
		 *
		 * @var \WP_Post $first_received_post
		 */
		$first_received_post = $received_posts[0];
		$this->assertSame( $post->ID, $first_received_post->ID );
		$this->assertNull( $received_posts[1] );
	}

	/**
	 * Test the preview personalizer context filter receives the email post.
	 */
	public function testPreviewPersonalizerContextReceivesPost(): void {
		$post          = $this->factory->post->create_and_get();
		$this->assertInstanceOf( \WP_Post::class, $post );
		/**
		 * Email post used for preview testing.
		 *
		 * @var \WP_Post $post
		 */
		$received_post = null;

		$filter = function ( $context, $email_post = null ) use ( &$received_post ) {
			$received_post = $email_post;
			return $context;
		};

		add_filter( 'woocommerce_email_editor_send_preview_email_personalizer_context', $filter, 10, 2 );

		try {
			$this->send_preview_email->render_html( $post );
		} finally {
			remove_filter( 'woocommerce_email_editor_send_preview_email_personalizer_context', $filter );
		}

		$this->assertInstanceOf( \WP_Post::class, $received_post );
		/**
		 * Email post received by the filter.
		 *
		 * @var \WP_Post $received_post
		 */
		$this->assertSame( $post->ID, $received_post->ID );
	}

	/**
	 * Test it throws an exception with invalid email
	 */
	public function testItThrowsAnExceptionWithInvalidEmail(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid email' );
		$post_data = array(
			'newsletterId' => 2,
			'email'        => 'hello@example',
			'postId'       => 4,
		);
		$this->send_preview_email->send_preview_email( $post_data );
	}

	/**
	 * Test it throws an exception when post id is not provided
	 */
	public function testItThrowsAnExceptionWhenPostIdIsNotProvided(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Missing required data' );
		$post_data = array(
			'newsletterId' => 2,
			'email'        => 'hello@example.com',
			'postId'       => null,
		);
		$this->send_preview_email->send_preview_email( $post_data );
	}

	/**
	 * Test it throws an exception when the post is not of an email post type
	 */
	public function testItThrowsAnExceptionWhenPostIsNotAnEmailPostType(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => 'post' ) );
		$this->assertIsInt( $post_id );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Invalid post' );
		$post_data = array(
			'email'  => 'hello@example.com',
			'postId' => $post_id,
		);
		$this->send_preview_email->send_preview_email( $post_data );
	}

	/**
	 * Test it throws an exception when the post cannot be found
	 */
	public function testItThrowsAnExceptionWhenPostCannotBeFound(): void {
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Invalid post' );
		$post_data = array(
			'newsletterId' => 2,
			'email'        => 'hello@example.com',
			'postId'       => 100,
		);
		$this->send_preview_email->send_preview_email( $post_data );
	}

	/**
	 * Clean up after each test
	 */
	public function tearDown(): void {
		remove_filter( 'woocommerce_email_editor_post_types', $this->post_register_callback );
		parent::tearDown();
	}
}
