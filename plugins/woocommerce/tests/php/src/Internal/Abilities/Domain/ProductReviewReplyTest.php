<?php
/**
 * Product review reply tests.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Internal\Abilities\Domain\ProductReviewReply;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;

/**
 * Tests review replies through the Abilities API.
 */
class ProductReviewReplyTest extends \WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;

	/**
	 * The System Under Test.
	 *
	 * @var \WP_Ability
	 */
	private $sut;

	/**
	 * Product the reviews belong to.
	 *
	 * @var int
	 */
	private $product_id;

	/**
	 * A shop manager that every test acts as.
	 *
	 * @var int
	 */
	private static $shop_manager_id;

	/**
	 * The product every test reviews; each test's changes to it roll back.
	 *
	 * @var int
	 */
	private static $shared_product_id;

	/**
	 * Create the fixtures that no test changes beyond its own transaction.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$shop_manager_id   = $factory->user->create( array( 'role' => 'shop_manager' ) );
		self::$shared_product_id = self::with_direct_product_attribute_lookup_updates(
			static fn() => \WC_Helper_Product::create_simple_product()
		)->get_id();
	}

	/**
	 * Delete the shared product, whose lookup rows the WordPress class cleanup leaves behind.
	 */
	public static function wpTearDownAfterClass(): void {
		wc_get_product( self::$shared_product_id )->delete( true );
	}

	/**
	 * Set up a shop manager and a product.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->isolate_extensible_abilities();
		wp_set_current_user( self::$shop_manager_id );
		$this->sut        = new ProductReviewReply( ProductReviewReply::ABILITY_NAME, ProductReviewReply::get_registration_args() );
		$this->product_id = self::$shared_product_id;
	}

	/**
	 * Create a review.
	 *
	 * @param string $approved comment_approved value.
	 * @return int
	 */
	private function review( string $approved = '1' ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'      => $this->product_id,
				'comment_type'         => 'review',
				'comment_approved'     => $approved,
				'comment_content'      => 'Lovely item',
				'comment_author'       => 'Private Reviewer',
				'comment_author_email' => 'private@example.test',
			)
		);
	}

	/**
	 * @testdox Should publish the reply under the review as the current user, without unsafe HTML.
	 */
	public function test_replies_as_the_current_user(): void {
		$review = $this->review();

		$result = $this->sut->execute(
			array(
				'id'      => $review,
				'content' => 'Thanks for the kind words!<script>alert(1)</script>',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( $review, $result['review_id'] );
		$this->assertSame( 'approved', $result['status'], 'A shop manager can moderate comments, so the reply is approved.' );
		$this->assertStringStartsWith( 'Thanks for the kind words!', $result['reply'], 'Whether the script text survives depends on the WordPress version.' );
		$reply = get_comment( $result['id'] );
		$this->assertSame( (string) $review, $reply->comment_parent );
		$this->assertSame( 'comment', $reply->comment_type );
		$this->assertSame( get_current_user_id(), (int) $reply->user_id );
		$this->assertStringNotContainsString( '<script', $reply->comment_content );
		$this->assertStringNotContainsString( 'Private Reviewer', wp_json_encode( $result ) );
	}

	/**
	 * @testdox Should refuse replies to held reviews, to replies, and text that is only unsafe tags.
	 */
	public function test_refused_replies(): void {
		$cases = array(
			'woocommerce_ability_product_review_not_approved' => array( $this->review( '0' ), 'Thanks' ),
			'woocommerce_ability_product_review_not_found' => array(
				self::factory()->comment->create(
					array(
						'comment_post_ID' => $this->product_id,
						'comment_parent'  => $this->review(),
					)
				),
				'Thanks',
			),
			'woocommerce_ability_product_review_reply_empty' => array( $this->review(), '<script> </script>' ),
		);

		foreach ( $cases as $code => list( $id, $content ) ) {
			$result = $this->sut->execute(
				array(
					'id'      => $id,
					'content' => $content,
				)
			);

			$this->assertWPError( $result );
			$this->assertSame( $code, $result->get_error_code() );
		}
	}

	/**
	 * @testdox Should keep no reply when the review is moderated during the reply, or report the reply it could not delete, with transactions $transactions.
	 * @testWith [true, false]
	 *           [true, true]
	 *           [false, false]
	 *           [false, true]
	 *
	 * @param bool $transactions Whether WC_USE_TRANSACTIONS is on.
	 * @param bool $delete_fails Whether deleting the stray reply fails.
	 */
	public function test_review_moderated_during_reply( bool $transactions, bool $delete_fails ): void {
		global $wpdb;
		Constants::set_constant( 'WC_USE_TRANSACTIONS', $transactions );
		if ( $delete_fails ) {
			add_filter( 'query', static fn( $query ) => 0 === strpos( $query, "DELETE FROM `{$wpdb->comments}`" ) ? '' : $query );
		}
		$review = $this->review();
		add_filter(
			'preprocess_comment',
			function ( $commentdata ) use ( $review ) {
				wp_trash_comment( $review );
				return $commentdata;
			}
		);

		$result = $this->sut->execute(
			array(
				'id'      => $review,
				'content' => 'Thanks!',
			)
		);

		$kept = $delete_fails && ! $transactions;
		$this->assertWPError( $result );
		$this->assertSame( $kept ? 'woocommerce_ability_product_review_reply_failed' : 'woocommerce_ability_product_review_not_approved', $result->get_error_code() );
		$this->assertSame( $kept, $result->get_error_data()['saved'] ?? false );
		$this->assertSame(
			$kept ? 1 : 0,
			(int) get_comments(
				array(
					'post_id' => $this->product_id,
					'user_id' => get_current_user_id(),
					'status'  => 'all',
					'count'   => true,
				)
			),
			'Only a reply that could not be deleted stays.'
		);
	}

	/**
	 * @testdox Should report the stored reply only when it stays after a failed read-back, with transactions $transactions.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $transactions Whether WC_USE_TRANSACTIONS is on.
	 */
	public function test_reply_not_read_back( bool $transactions ): void {
		Constants::set_constant( 'WC_USE_TRANSACTIONS', $transactions );
		$review   = $this->review();
		$inserted = 0;
		add_action(
			'comment_post',
			static function ( $id ) use ( &$inserted ): void {
				$inserted = (int) $id;
				add_filter( 'get_comment', '__return_null' );
			},
			PHP_INT_MAX
		);

		$result = $this->sut->execute(
			array(
				'id'      => $review,
				'content' => 'Thanks!',
			)
		);
		remove_all_filters( 'get_comment' );

		$replies = get_comments(
			array(
				'parent' => $review,
				'status' => 'all',
				'fields' => 'ids',
			)
		);
		$this->assertWPError( $result );
		$this->assertCount( $transactions ? 0 : 1, $replies );
		$this->assertSame( $transactions ? null : $replies[0], $result->get_error_data()['id'] ?? null );
		$this->assertSame( $transactions ? null : true, $result->get_error_data()['saved'] ?? null );
		$this->assertSame( ! $transactions, get_comment( $inserted ) instanceof \WP_Comment, 'A rolled-back reply should not stay in the comment cache.' );
	}

	/**
	 * @testdox Should drop a rolled-back reply from the cache when a hook inserts another comment and throws.
	 */
	public function test_reply_hook_throws(): void {
		Constants::set_constant( 'WC_USE_TRANSACTIONS', true );
		$review   = $this->review();
		$inserted = 0;
		add_action(
			'comment_post',
			static function ( $id ) use ( &$inserted ): void {
				$inserted = (int) $id;
				wp_insert_comment( array( 'comment_post_ID' => get_comment( $id )->comment_post_ID ) );
				throw new \RuntimeException( 'Hook failed.' );
			}
		);

		try {
			$this->sut->execute(
				array(
					'id'      => $review,
					'content' => 'Thanks!',
				)
			);
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}

		$this->assertGreaterThan( 0, $inserted );
		$this->assertNull( get_comment( $inserted ), 'A rolled-back reply should not stay in the comment cache.' );
	}

	/**
	 * @testdox Should save a staged extension field with the reply, write another after the save and return it, and save no reply when the field refuses or its write fails.
	 */
	public function test_writes_extension_fields(): void {
		$review = $this->review();
		$this->enable_extensible_abilities(
			static function () {
				ExtensibleAbilities::register_field(
					array(
						'resource'       => 'product_review',
						'namespace'      => 'test-ext',
						'field'          => 'karma',
						'input_schema'   => array( 'type' => 'integer' ),
						'stage_callback' => static function ( \WP_Comment $comment, int $karma ) {
							$comment->comment_karma = (string) $karma;
						},
					)
				);
				ExtensibleAbilities::register_field(
					array(
						'resource'            => 'product_review',
						'namespace'           => 'test-ext',
						'field'               => 'label',
						'output_schema'       => array( 'type' => 'string' ),
						'input_schema'        => array( 'type' => 'string' ),
						'get_callback'        => static function ( \WP_Comment $reply ) {
							$label = get_comment_meta( $reply->comment_ID, '_test_label', true );
							return '' === $label ? null : $label;
						},
						'validate_callback'   => static fn( \WP_Comment $reply, string $label ) => 'refused' === $label ? new \WP_Error( 'refused', 'Refused.' ) : null,
						'after_save_callback' => static function ( \WP_Comment $reply, string $label ) {
							if ( 'fail' === $label ) {
								return new \WP_Error( 'write_failed', 'The write failed.' );
							}
							update_comment_meta( (int) $reply->comment_ID, '_test_label', $label );
							return null;
						},
					)
				);
			}
		);
		$ability = new ProductReviewReply( ProductReviewReply::ABILITY_NAME, ProductReviewReply::get_registration_args() );
		$reply   = static fn( string $label ) => array(
			'id'         => $review,
			'content'    => 'Thanks ' . $label,
			'extensions' => array(
				'test-ext' => array(
					'label' => $label,
					'karma' => 2,
				),
			),
		);

		$saved   = $ability->execute( $reply( 'kept' ) );
		$refused = $ability->execute( $reply( 'refused' ) );
		$failed  = $ability->execute( $reply( 'fail' ) );

		$this->assertSame( 'kept', get_comment_meta( $saved['id'], '_test_label', true ) );
		$this->assertSame( 'kept', $saved['extensions']['test-ext']['label'], 'The reply returns its fields.' );
		$this->assertSame( '2', get_comment( $saved['id'] )->comment_karma, 'What a stage_callback sets on the reply is saved with it.' );
		$this->assertSame( 'test-ext:refused', $refused->get_error_code() );
		$this->assertSame( 'write_failed', $failed->get_error_code() );
		$this->assertCount( 1, get_comments( array( 'parent' => $review ) ), 'Only the first reply is stored.' );
	}

	/**
	 * @testdox Should pass on WordPress's duplicate check with its status.
	 */
	public function test_duplicate_reply(): void {
		$input = array(
			'id'      => $this->review(),
			'content' => 'Thanks!',
		);

		$this->sut->execute( $input );
		$result = $this->sut->execute( $input );

		$this->assertSame( 'woocommerce_ability_product_review_reply_failed', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertStringNotContainsString( '&#', $result->get_error_message(), 'The message should be plain text.' );
	}

	/**
	 * @testdox Should require edit_products and the right to edit the product.
	 */
	public function test_permissions(): void {
		$input = array(
			'id'      => $this->review(),
			'content' => 'Thanks!',
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'ability_invalid_permissions', $this->sut->execute( $input )->get_error_code(), 'moderate_comments alone is not enough.' );

		$user = new \WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$user->add_cap( 'edit_products' );
		wp_set_current_user( $user->ID );
		$this->assertSame( 'ability_invalid_permissions', $this->sut->execute( $input )->get_error_code(), 'Editing a published product of another user takes more than edit_products.' );
	}
}
