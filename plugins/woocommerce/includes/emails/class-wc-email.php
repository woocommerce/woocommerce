<?php
/**
 * Class WC_Email file.
 *
 * @package WooCommerce\Emails
 */

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\Html2Text;
use Automattic\WooCommerce\Internal\Email\EmailHeaders;
use Automattic\WooCommerce\Internal\EmailEditor\BlockEmailRenderer;
use Automattic\WooCommerce\Internal\EmailEditor\TransactionalEmailPersonalizer;
use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Automattic\WooCommerce\Vendor\Pelago\Emogrifier\CssInliner;
use Automattic\WooCommerce\Vendor\Pelago\Emogrifier\HtmlProcessor\CssToAttributeConverter;
use Automattic\WooCommerce\Vendor\Pelago\Emogrifier\HtmlProcessor\HtmlPruner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'WC_Email', false ) ) {
	return;
}

/**
 * Email Class
 *
 * WooCommerce Email Class which is extended by specific email template classes to add emails to WooCommerce
 *
 * @class       WC_Email
 * @version     2.5.0
 * @package     WooCommerce\Classes\Emails
 * @extends     WC_Settings_API
 */
class WC_Email extends WC_Settings_API {

	/**
	 * Skip-reason identifier used when the email has no recipient address.
	 *
	 * @since 10.9.0
	 */
	public const SKIP_REASON_NO_RECIPIENT = 'no_recipient';

	/**
	 * Skip-reason identifier used when the unpaid order timer cancelled the order and the email is set not to send for those.
	 *
	 * @since 11.4.0
	 */
	public const SKIP_REASON_UNPAID_TIMEOUT = 'unpaid_timeout_notifications_disabled';

	/**
	 * Email method ID.
	 *
	 * @var string
	 */
	public $id;

	/**
	 * Email method title.
	 *
	 * @var string
	 */
	public $title;

	/**
	 * 'yes' if the method is enabled.
	 *
	 * @var string yes, no
	 */
	public $enabled;

	/**
	 * Description for the email.
	 *
	 * @var string
	 */
	public $description;

	/**
	 * Default heading.
	 *
	 * Supported for backwards compatibility but we recommend overloading the
	 * get_default_x methods instead so localization can be done when needed.
	 *
	 * @var string
	 */
	public $heading = '';

	/**
	 * Default subject.
	 *
	 * Supported for backwards compatibility but we recommend overloading the
	 * get_default_x methods instead so localization can be done when needed.
	 *
	 * @var string
	 */
	public $subject = '';

	/**
	 * Plain text template path.
	 *
	 * @var string
	 */
	public $template_plain;

	/**
	 * HTML template path.
	 *
	 * @var string
	 */
	public $template_html;

	/**
	 * Initial email block template path.
	 *
	 * @var string
	 */
	public $template_block;

	/**
	 * Template path.
	 *
	 * @var string
	 */
	public $template_base;

	/**
	 * Recipients for the email.
	 *
	 * @var string
	 */
	public $recipient;

	/**
	 * Cc recipients for the email.
	 *
	 * @var string
	 */
	public $cc;

	/**
	 * Bcc recipients for the email.
	 *
	 * @var string
	 */
	public $bcc;

	/**
	 * Object this email is for, for example a customer, product, or email.
	 *
	 * @var object|bool
	 */
	public $object;

	/**
	 * Mime boundary (for multipart emails).
	 *
	 * @var string
	 */
	public $mime_boundary;

	/**
	 * Mime boundary header (for multipart emails).
	 *
	 * @var string
	 */
	public $mime_boundary_header;

	/**
	 * True when email is being sent.
	 *
	 * @var bool
	 */
	public $sending;

	/**
	 * True when the email notification is sent manually only.
	 *
	 * @var bool
	 */
	protected $manual = false;

	/**
	 * True when the email notification is sent to customers.
	 *
	 * @var bool
	 */
	protected $customer_email = false;

	/**
	 * Email group slug.
	 *
	 * @var string
	 */
	public $email_group = '';

	/**
	 * The last-resort plain-text rule, which removes entities no earlier rule handles.
	 *
	 * @var string
	 */
	private const PLAIN_TEXT_CATCH_ALL_RULE = '/&[^&\s;]+;/i';

	/**
	 *  List of preg* regular expression patterns to search for,
	 *  used in conjunction with $plain_replace.
	 *  https://raw.github.com/ushahidi/wp-silcc/master/class.html2text.inc
	 *
	 *  @var array $plain_search
	 *  @see $plain_replace
	 */
	public $plain_search = array(
		"/\r/",                                                  // Non-legal carriage return.
		'/&(nbsp|#0*160);/i',                                    // Non-breaking space.
		'/&(quot|rdquo|ldquo|#0*8220|#0*8221|#0*147|#0*148);/i', // Double quotes.
		'/&(apos|rsquo|lsquo|#0*39|#x0*27|#0*8216|#0*8217);/i',  // Single quotes.
		'/&gt;/i',                                               // Greater-than.
		'/&lt;/i',                                               // Less-than.
		'/&#0*38;/i',                                            // Ampersand.
		'/&amp;/i',                                              // Ampersand.
		'/&(copy|#0*169);/i',                                    // Copyright.
		'/&(trade|#0*8482|#0*153);/i',                           // Trademark.
		'/&(reg|#0*174);/i',                                     // Registered.
		'/&(mdash|#0*151|#0*8212);/i',                           // mdash.
		'/&(ndash|minus|#0*8211|#0*8722);/i',                    // ndash.
		'/&(bull|#0*149|#0*8226);/i',                            // Bullet.
		'/&(pound|#0*163);/i',                                   // Pound sign.
		'/&(euro|#0*8364);/i',                                   // Euro sign.
		'/&(dollar|#0*36);/i',                                   // Dollar sign.
		self::PLAIN_TEXT_CATCH_ALL_RULE,                         // Unknown/unhandled entities.
		'/[ ]{2,}/',                                             // Runs of spaces, post-handling.
	);

	/**
	 *  List of pattern replacements corresponding to patterns searched.
	 *
	 *  @var array $plain_replace
	 *  @see $plain_search
	 */
	public $plain_replace = array(
		'',                                             // Non-legal carriage return.
		' ',                                            // Non-breaking space.
		'"',                                            // Double quotes.
		"'",                                            // Single quotes.
		'>',                                            // Greater-than.
		'<',                                            // Less-than.
		'&',                                            // Ampersand.
		'&',                                            // Ampersand.
		'(c)',                                          // Copyright.
		'(tm)',                                         // Trademark.
		'(R)',                                          // Registered.
		'--',                                           // mdash.
		'-',                                            // ndash.
		'*',                                            // Bullet.
		'£',                                            // Pound sign.
		'EUR',                                          // Euro sign. € ?.
		'$',                                            // Dollar sign.
		'',                                             // Unknown/unhandled entities.
		' ',                                             // Runs of spaces, post-handling.
	);

	/**
	 * Strings to find/replace in subjects/headings.
	 *
	 * @var array
	 */
	public $placeholders = array();

	/**
	 * Strings to find in subjects/headings.
	 *
	 * @deprecated 3.2.0 in favour of placeholders
	 * @var array
	 */
	public $find = array();

	/**
	 * Strings to replace in subjects/headings.
	 *
	 * @deprecated 3.2.0 in favour of placeholders
	 * @var array
	 */
	public $replace = array();

	/**
	 * E-mail type: plain, html or multipart.
	 *
	 * @var string
	 */
	public $email_type;

	/**
	 * Whether email improvements feature is enabled.
	 *
	 * @var bool
	 */
	public $email_improvements_enabled;

	/**
	 * Whether email block editor feature is enabled.
	 *
	 * @var bool
	 */
	public $block_email_editor_enabled;

	/**
	 * Whether the email being sent is a block email, whose plain text part is built from its HTML.
	 *
	 * @var bool
	 */
	private $is_block_email = false;

	/**
	 * Whether Cc/Bcc recipients can be configured for this email.
	 *
	 * False for emails that carry a credential such as a password reset key.
	 * The Cc/Bcc settings are then hidden and stored values are ignored.
	 * The Cc/Bcc recipient filters still apply.
	 *
	 * @since 11.2.0
	 * @var bool
	 */
	protected $supports_cc_bcc = true;



	/**
	 * Personalizer instance for converting Personalization tags.
	 *
	 * @var TransactionalEmailPersonalizer
	 */
	public $personalizer;

	/**
	 * Block content template path.
	 *
	 * @var string
	 */
	public $template_block_content = 'emails/block/general-block-email.php';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->email_improvements_enabled = FeaturesUtil::feature_is_enabled( 'email_improvements' );
		$this->block_email_editor_enabled = FeaturesUtil::feature_is_enabled( 'block_email_editor' );

		// Find/replace.
		$this->placeholders = array_merge(
			array(
				'{site_title}'   => $this->get_blogname(),
				'{site_address}' => wp_parse_url( home_url(), PHP_URL_HOST ),
				'{site_url}'     => wp_parse_url( home_url(), PHP_URL_HOST ),
				'{store_email}'  => $this->get_from_address(),
			),
			$this->placeholders
		);

		// Init settings.
		$this->init_form_fields();
		$this->init_settings();

		// Default template base if not declared in child constructor.
		if ( is_null( $this->template_base ) ) {
			$this->template_base = WC()->plugin_path() . '/templates/';
		}

		$this->email_type = $this->get_option( 'email_type' );
		$this->enabled    = $this->get_option( 'enabled' );
		if ( FeaturesUtil::feature_is_enabled( 'email_improvements' ) && $this->supports_cc_bcc() ) {
			$this->cc  = $this->get_option( 'cc', '' );
			$this->bcc = $this->get_option( 'bcc', '' );
		}

		if ( $this->block_email_editor_enabled ) {
			$this->personalizer = wc_get_container()->get( TransactionalEmailPersonalizer::class );
		}
		add_action( 'phpmailer_init', array( $this, 'handle_multipart' ) );
		add_action( 'woocommerce_update_options_email_' . $this->id, array( $this, 'process_admin_options' ) );

		// Use priority 1 to ensure our attribute changes are applied before lazy loading plugins process the images.
		add_filter( 'wp_get_attachment_image_attributes', array( $this, 'prevent_lazy_loading_on_attachment' ), 1, 1 );
	}

	/**
	 * Handle multipart mail.
	 *
	 * @param  \PHPMailer\PHPMailer\PHPMailer $mailer PHPMailer object.
	 * @return \PHPMailer\PHPMailer\PHPMailer
	 */
	public function handle_multipart( $mailer ) {
		if ( ! $this->sending ) {
			return $mailer;
		}

		$alt_body = '';
		if ( 'multipart' === $this->get_email_type() ) {
			$alt_body = $this->is_block_email
				? Html2Text::convert( $mailer->Body, array( 'ignore_errors' => true ) ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				: $this->wrap_plain_text( $this->apply_plain_text_rules( wp_strip_all_tags( $this->get_content_plain() ) ), 75 );
		}
		$mailer->AltBody = $alt_body; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$this->is_block_email = false;
		$this->sending        = false;
		return $mailer;
	}

	/**
	 * Format email string.
	 *
	 * @param mixed $string Text to replace placeholders in.
	 * @return string
	 */
	public function format_string( $string ) {
		$find    = array_keys( $this->placeholders );
		$replace = array_values( $this->placeholders );

		// If using legacy find replace, add those to our find/replace arrays first. @todo deprecate in 4.0.0.
		$find    = array_merge( (array) $this->find, $find );
		$replace = array_merge( (array) $this->replace, $replace );

		// Take care of blogname which is no longer defined as a valid placeholder.
		$find[]    = '{blogname}';
		$replace[] = $this->get_blogname();

		// If using the older style filters for find and replace, ensure the array is associative and then pass through filters. @todo deprecate in 4.0.0.
		if ( has_filter( 'woocommerce_email_format_string_replace' ) || has_filter( 'woocommerce_email_format_string_find' ) ) {
			$legacy_find    = $this->find;
			$legacy_replace = $this->replace;

			foreach ( $this->placeholders as $find => $replace ) {
				$legacy_key                    = sanitize_title( str_replace( '_', '-', trim( $find, '{}' ) ) );
				$legacy_find[ $legacy_key ]    = $find;
				$legacy_replace[ $legacy_key ] = $replace;
			}

			$string = str_replace( apply_filters( 'woocommerce_email_format_string_find', $legacy_find, $this ), apply_filters( 'woocommerce_email_format_string_replace', $legacy_replace, $this ), $string );
		}

		/**
		 * Filter for main find/replace.
		 *
		 * @since 3.2.0
		 */
		return apply_filters( 'woocommerce_email_format_string', str_replace( $find, $replace, $string ), $this );
	}

	/**
	 * Set the locale to the store locale for customer emails to make sure emails are in the store language.
	 */
	public function setup_locale() {

		/**
		 * Filter the ability to switch email locale.
		 *
		 * @since 6.8.0
		 *
		 * @param bool $default_value The default returned value.
		 * @param WC_Email $email The WC_Email object.
		 */
		$switch_email_locale = apply_filters( 'woocommerce_allow_switching_email_locale', true, $this );

		if ( $switch_email_locale && $this->is_customer_email() && apply_filters( 'woocommerce_email_setup_locale', true ) ) {
			wc_switch_to_site_locale();
		}
	}

	/**
	 * Restore the locale to the default locale. Use after finished with setup_locale.
	 */
	public function restore_locale() {

		/**
		 * Filter the ability to restore email locale.
		 *
		 * @since 6.8.0
		 *
		 * @param bool $default_value The default returned value.
		 * @param WC_Email $email The WC_Email object.
		 */
		$restore_email_locale = apply_filters( 'woocommerce_allow_restoring_email_locale', true, $this );

		if ( $restore_email_locale && $this->is_customer_email() && apply_filters( 'woocommerce_email_restore_locale', true ) ) {
			wc_restore_locale();
		}
	}

	/**
	 * Get available email groups with their titles.
	 *
	 * @since 10.3.0
	 * @return array Associative array of email group slugs => titles.
	 */
	public function get_email_groups() {
		$email_groups = array(
			'accounts'         => __( 'Accounts', 'woocommerce' ),
			'orders'           => __( 'Orders', 'woocommerce' ),
			'order-processing' => __( 'Order updates', 'woocommerce' ),  // @deprecated Please use 'order-updates' instead. Will be removed in 10.5.0.
			'order-updates'    => __( 'Order updates', 'woocommerce' ),
			'order-exceptions' => __( 'Order changes', 'woocommerce' ),  // @deprecated Please use 'order-changes' instead. Will be removed in 10.5.0.
			'order-changes'    => __( 'Order changes', 'woocommerce' ),
			'payments'         => __( 'Payments', 'woocommerce' ),
		);

		/**
		 * Filter the available email groups.
		 *
		 * @since 10.3.0
		 * @param array $email_groups Associative array of email group slugs => titles.
		 */
		return apply_filters( 'woocommerce_email_groups', $email_groups );
	}

	/**
	 * Get the title for the current email group.
	 *
	 * @since 10.3.0
	 * @return string The email group title. Falls back to the email group slug if not found.
	 */
	public function get_email_group_title() {
		$email_groups = $this->get_email_groups();
		$title        = isset( $email_groups[ $this->email_group ] ) ? $email_groups[ $this->email_group ] : $this->email_group;

		/**
		 * Filter the email group title.
		 *
		 * @since 10.3.0
		 * @param string $title The email group title.
		 * @param string $email_group The email group slug.
		 * @param array $email_groups Associative array of email group slugs => titles.
		 */
		return (string) apply_filters( 'woocommerce_email_group_title', $title, $this->email_group, $email_groups );
	}

	/**
	 * Get email subject.
	 *
	 * @since  3.1.0
	 * @return string
	 */
	public function get_default_subject() {
		return $this->subject;
	}

	/**
	 * Get email heading.
	 *
	 * @since  3.1.0
	 * @return string
	 */
	public function get_default_heading() {
		return $this->heading;
	}

	/**
	 * Default content to show below main email content.
	 *
	 * @since 3.7.0
	 * @return string
	 */
	public function get_default_additional_content() {
		return '';
	}

	/**
	 * Return content from the additional_content field.
	 *
	 * Displayed above the footer.
	 *
	 * @since 3.7.0
	 * @return string
	 */
	public function get_additional_content() {
		/**
		 * Provides an opportunity to inspect and modify additional content for the email.
		 *
		 * @since 3.7.0
		 *
		 * @param string      $additional_content Additional content to be added to the email.
		 * @param object|bool $object             The object (ie, product or order) this email relates to, if any.
		 * @param WC_Email    $email              WC_Email instance managing the email.
		 */
		return apply_filters( 'woocommerce_email_additional_content_' . $this->id, $this->format_string( $this->get_option_or_transient( 'additional_content' ) ), $this->object, $this );
	}

	/**
	 * Get email subject.
	 *
	 * @return string
	 */
	public function get_subject() {
		/**
		 * Provides an opportunity to inspect and modify subject for the email.
		 *
		 * @since 2.0.0
		 *
		 * @param string      $subject Subject of the email.
		 * @param object|bool $object  The object (ie, product or order) this email relates to, if any.
		 * @param WC_Email    $email   WC_Email instance managing the email.
		 */
		$subject = apply_filters( 'woocommerce_email_subject_' . $this->id, $this->format_string( $this->get_option_or_transient( 'subject', $this->get_default_subject() ) ), $this->object, $this );
		if ( $this->block_email_editor_enabled ) {
			// The block email editor edits the subject as rich text, so convert it to personalized plain text.
			$subject = $this->personalizer->personalize_transactional_rich_text_as_plain_text( $subject, $this );
		}
		return $subject;
	}



	/**
	 * Get email preheader.
	 *
	 * @return string
	 */
	public function get_preheader() {
		/**
		 * Provides an opportunity to inspect and modify preheader for the email.
		 *
		 * @since 9.9.0
		 *
		 * @param string      $preheader Preheader of the email.
		 * @param object|bool $object  The object (ie, product or order) this email relates to, if any.
		 * @param WC_Email    $email   WC_Email instance managing the email.
		 */
		$preheader = apply_filters( 'woocommerce_email_preheader' . $this->id, $this->format_string( $this->get_option_or_transient( 'preheader', '' ) ), $this->object, $this );
		if ( $this->block_email_editor_enabled ) {
			$preheader = $this->personalizer->personalize_transactional_rich_text_as_plain_text( $preheader, $this );
		}
		return $preheader;
	}

	/**
	 * Get email heading.
	 *
	 * @return string
	 */
	public function get_heading() {
		/**
		 * Provides an opportunity to inspect and modify heading for the email.
		 *
		 * @since 2.0.0
		 *
		 * @param string      $heading Heading to be added to the email.
		 * @param object|bool $object  The object (ie, product or order) this email relates to, if any.
		 * @param WC_Email    $email   WC_Email instance managing the email.
		 */
		return apply_filters( 'woocommerce_email_heading_' . $this->id, $this->format_string( $this->get_option_or_transient( 'heading', $this->get_default_heading() ) ), $this->object, $this );
	}

	/**
	 * Get valid recipients.
	 *
	 * @return string
	 */
	public function get_recipient() {
		/**
		 * Filter the recipient for the email.
		 *
		 * @since 2.0.0
		 * @since 3.7.0 Added $email parameter.
		 * @param string   $recipient Recipient.
		 * @param object   $object    The object (ie, product or order) this email relates to, if any.
		 * @param WC_Email $email     WC_Email instance managing the email.
		 */
		$recipient  = apply_filters( 'woocommerce_email_recipient_' . $this->id, $this->recipient, $this->object, $this );
		$recipients = array_map( 'trim', explode( ',', $recipient ?? '' ) );
		$recipients = array_filter( $recipients, 'is_email' );
		return implode( ', ', $recipients );
	}

	/**
	 * Whether Cc/Bcc recipients can be configured for this email.
	 *
	 * @since 11.2.0
	 *
	 * @return bool
	 */
	public function supports_cc_bcc() {
		return $this->supports_cc_bcc;
	}

	/**
	 * Get valid Cc recipients.
	 *
	 * @return string
	 */
	public function get_cc_recipient() {
		/**
		 * Filter the Cc recipient for the email.
		 *
		 * @since 9.8.0
		 * @since 11.2.0 The base value is empty when the email does not support Cc/Bcc.
		 * @param string   $cc     Cc recipient.
		 * @param object   $object The object (ie, product or order) this email relates to, if any.
		 * @param WC_Email $email  WC_Email instance managing the email.
		 */
		$cc  = apply_filters( 'woocommerce_email_cc_recipient_' . $this->id, $this->supports_cc_bcc() ? $this->cc : '', $this->object, $this );
		$ccs = array_map( 'trim', explode( ',', $cc ?? '' ) );
		$ccs = array_filter( $ccs, 'is_email' );
		$ccs = array_map( 'sanitize_email', $ccs );
		return implode( ', ', $ccs );
	}

	/**
	 * Get valid Bcc recipients.
	 *
	 * @return string
	 */
	public function get_bcc_recipient() {
		/**
		 * Filter the Bcc recipient for the email.
		 *
		 * @since 9.8.0
		 * @since 11.2.0 The base value is empty when the email does not support Cc/Bcc.
		 * @param string   $bcc    Bcc recipient.
		 * @param object   $object The object (ie, product or order) this email relates to, if any.
		 * @param WC_Email $email  WC_Email instance managing the email.
		 */
		$bcc  = apply_filters( 'woocommerce_email_bcc_recipient_' . $this->id, $this->supports_cc_bcc() ? $this->bcc : '', $this->object, $this );
		$bccs = array_map( 'trim', explode( ',', $bcc ?? '' ) );
		$bccs = array_filter( $bccs, 'is_email' );
		$bccs = array_map( 'sanitize_email', $bccs );
		return implode( ', ', $bccs );
	}

	/**
	 * Get email headers.
	 *
	 * @return string
	 */
	public function get_headers() {
		$header = 'Content-Type: ' . $this->get_content_type() . "\r\n";

		// For order notification emails sent to admin, always use customer's billing email as reply-to.
		if ( in_array( $this->id, array( 'new_order', 'cancelled_order', 'failed_order' ), true ) ) {
			if ( $this->object instanceof WC_Order ) {
				$reply_to_name  = EmailHeaders::sanitize_reply_to_name( $this->object->get_billing_first_name() . ' ' . $this->object->get_billing_last_name() );
				$reply_to_email = sanitize_email( $this->object->get_billing_email() );

				if ( '' !== $reply_to_name && is_email( $reply_to_email ) ) {
					$header .= 'Reply-to: ' . $reply_to_name . ' <' . $reply_to_email . ">\r\n";
				}
			}
		} else {
			// Check if custom reply-to is enabled and configured for non-admin notification emails.
			$reply_to_enabled = $this->get_reply_to_enabled();
			$reply_to_address = $this->get_reply_to_address();
			$reply_to_name    = $this->get_reply_to_name();

			if ( $reply_to_enabled && ! empty( $reply_to_address ) && is_email( $reply_to_address ) ) {
				$reply_to_name = EmailHeaders::sanitize_reply_to_name( $reply_to_name );

				if ( '' === $reply_to_name ) {
					$reply_to_name = EmailHeaders::sanitize_reply_to_name( $this->get_from_name() );
				}

				$header .= 'Reply-to: ' . $reply_to_name . ' <' . $reply_to_address . ">\r\n";
			} else {
				$from_address = $this->get_from_address();
				$from_name    = EmailHeaders::sanitize_reply_to_name( $this->get_from_name() );

				if ( $from_address && '' !== $from_name ) {
					$header .= 'Reply-to: ' . $from_name . ' <' . $from_address . ">\r\n";
				}
			}
		}

		if ( FeaturesUtil::feature_is_enabled( 'email_improvements' ) || ! empty( $this->cc ) || ! empty( $this->bcc ) ) {
			$cc = $this->get_cc_recipient();
			if ( ! empty( $cc ) ) {
				$header .= 'Cc: ' . sanitize_text_field( $cc ) . "\r\n";
			}

			$bcc = $this->get_bcc_recipient();
			if ( ! empty( $bcc ) ) {
				$header .= 'Bcc: ' . sanitize_text_field( $bcc ) . "\r\n";
			}
		}

		return apply_filters( 'woocommerce_email_headers', $header, $this->id, $this->object, $this );
	}

	/**
	 * Get email attachments.
	 *
	 * @return array
	 */
	public function get_attachments() {
		return apply_filters( 'woocommerce_email_attachments', array(), $this->id, $this->object, $this );
	}

	/**
	 * Return email type.
	 *
	 * @return string
	 */
	public function get_email_type() {
		$email_type = $this->email_type;
		/**
		 * This filter is documented in templates/emails/email-styles.php
		 *
		 * @since 9.6.0
		 * @param bool $is_email_preview Whether the email is being previewed.
		 */
		$is_email_preview = apply_filters( 'woocommerce_is_email_preview', false );
		// Transient is used for live email preview without saving the settings.
		if ( $is_email_preview ) {
			$transient  = get_transient( "woocommerce_{$this->id}_email_type" );
			$email_type = $transient ? $transient : $email_type;
		}
		return $email_type && class_exists( 'DOMDocument' ) ? $email_type : 'plain';
	}

	/**
	 * Get block editor email template content.
	 *
	 * @return string
	 */
	public function get_block_editor_email_template_content() {
		return wc_get_template_html(
			$this->template_block_content,
			array(
				'order'         => $this->object,
				'sent_to_admin' => false,
				'plain_text'    => false,
				'email'         => $this,
			)
		);
	}

	/**
	 * Get email content type.
	 *
	 * @param string $default_content_type Default wp_mail() content type.
	 * @return string
	 */
	public function get_content_type( $default_content_type = '' ) {
		switch ( $this->get_email_type() ) {
			case 'html':
				$content_type = 'text/html';
				break;
			case 'multipart':
				$content_type = 'multipart/alternative';
				break;
			default:
				$content_type = 'text/plain';
				break;
		}

		return apply_filters( 'woocommerce_email_content_type', $content_type, $this, $default_content_type );
	}

	/**
	 * Return the email's title
	 *
	 * @return string
	 */
	public function get_title() {
		return apply_filters( 'woocommerce_email_title', $this->title, $this );
	}

	/**
	 * Return the email's description
	 *
	 * @return string
	 */
	public function get_description() {
		return apply_filters( 'woocommerce_email_description', $this->description, $this );
	}

	/**
	 * Proxy to parent's get_option and attempt to localize the result using gettext.
	 *
	 * @param string $key Option key.
	 * @param mixed  $empty_value Value to use when option is empty.
	 * @return string
	 */
	public function get_option( $key, $empty_value = null ) {
		// Don't pass $empty_value to parent::get_option(), which mutates $this->settings[$key] in memory.
		$value = parent::get_option( $key );
		if ( ! is_null( $empty_value ) && '' === $value ) {
			$value = $empty_value;
		}
		return apply_filters( 'woocommerce_email_get_option', $value, $this, $value, $key, $empty_value );
	}

	/**
	 * Checks if this email is enabled and will be sent.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return apply_filters( 'woocommerce_email_enabled_' . $this->id, 'yes' === $this->enabled, $this->object, $this );
	}

	/**
	 * Checks if this email is manually sent
	 *
	 * @return bool
	 */
	public function is_manual() {
		return $this->manual;
	}

	/**
	 * Checks if this email is customer focussed.
	 *
	 * @return bool
	 */
	public function is_customer_email() {
		return $this->customer_email;
	}

	/**
	 * Get WordPress blog name.
	 *
	 * @return string
	 */
	public function get_blogname() {
		return wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
	}

	/**
	 * Get email content.
	 *
	 * @return string
	 */
	public function get_content() {
		$this->sending = true;

		$block_email_content  = $this->get_block_email_html_content();
		$this->is_block_email = (bool) $block_email_content;
		if ( $block_email_content ) {
			$this->email_type = 'plain' === $this->email_type ? 'html' : $this->email_type;
			return $block_email_content;
		}

		if ( 'plain' === $this->get_email_type() ) {
			$email_content = $this->wrap_plain_text( $this->apply_plain_text_rules( wp_strip_all_tags( $this->get_content_plain() ) ), 70 );
		} else {
			$email_content = $this->get_content_html();
		}

		return $email_content;
	}

	/**
	 * Wrap plain-text email content at the filtered line width.
	 *
	 * @param string $text          Plain text.
	 * @param int    $default_width Line width in bytes.
	 * @return string
	 */
	private function wrap_plain_text( string $text, int $default_width ): string {
		/**
		 * Filters the line width that plain-text email content is wrapped at.
		 *
		 * Applies to plain-text emails and the text part of multipart emails built from the classic templates, not to block emails.
		 * Return 0 or less to turn wrapping off. A fractional width is rounded up, and a value that is not a finite
		 * number falls back to the default width.
		 *
		 * @since 11.6.0
		 *
		 * @param int      $width Line width in bytes: 70 for plain-text emails, 75 for the text part of multipart emails.
		 * @param WC_Email $email Email being sent.
		 */
		$width = apply_filters( 'woocommerce_email_plain_text_wrap_width', $default_width, $this );
		$width = is_numeric( $width ) && is_finite( (float) $width ) ? ceil( (float) $width ) : (float) $default_width;

		// No line is longer than the text, so a width of that size or more changes nothing. It may also be too large for an integer.
		if ( $width <= 0 || $width >= strlen( $text ) ) {
			return $text;
		}

		return wordwrap( $text, (int) $width );
	}

	/**
	 * Convert plain template output to plain text with the $plain_search rules.
	 *
	 * Entities that the rules before the catch-all don't handle are decoded instead of dropped, so symbols such as ¥ or ₹ stay.
	 * If an extension removed the catch-all, changed its replacement or set the rules to a string, the rules run as they are.
	 *
	 * @param string $text Plain template output without tags.
	 * @return string
	 */
	private function apply_plain_text_rules( string $text ): string {
		if ( ! is_array( $this->plain_search ) || ! is_array( $this->plain_replace ) ) {
			return (string) preg_replace( $this->plain_search, $this->plain_replace, $text );
		}

		// preg_replace() pairs patterns and replacements by order, not by key.
		$search    = array_values( $this->plain_search );
		$replace   = array_values( $this->plain_replace );
		$catch_all = array_search( self::PLAIN_TEXT_CATCH_ALL_RULE, $search, true );

		if ( false === $catch_all || '' !== ( $replace[ $catch_all ] ?? '' ) ) {
			return (string) preg_replace( $search, $replace, $text );
		}

		$text = (string) preg_replace( array_slice( $search, 0, $catch_all ), array_slice( $replace, 0, $catch_all ), $text );
		$text = (string) preg_replace_callback(
			self::PLAIN_TEXT_CATCH_ALL_RULE,
			static function ( array $entity ): string {
				// UTF-8 rather than the blog charset: html_entity_decode() warns on charsets it doesn't support.
				$character = html_entity_decode( $entity[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );

				// Entities that decode to control characters, such as &#10; or &#9;, are removed so they can't break or shift lines.
				return ( $character === $entity[0] || preg_match( '/[\x00-\x1F\x7F]/', $character ) ) ? '' : $character;
			},
			$text
		);

		return (string) preg_replace( array_slice( $search, $catch_all + 1 ), array_slice( $replace, $catch_all + 1 ), $text );
	}

	/**
	 * Apply inline styles to dynamic content.
	 *
	 * We only inline CSS for html emails.
	 *
	 * @version 10.2.0
	 * @param string|null $content Content that will receive inline styles.
	 * @return string
	 */
	public function style_inline( $content ) {
		if ( in_array( $this->get_content_type(), array( 'text/html', 'multipart/alternative' ), true ) ) {
			/**
			 * Filter to allow the ability to override the email inline styling method.
			 *
			 * @since 10.2.0
			 *
			 * @param callable $style_inline_callback The default email inline styling callback.
			 * @param string|null $content Content that will receive inline styles.
			 * @param WC_Email $email The WC_Email object.
			 */
			$style_inline_callback = apply_filters( 'woocommerce_mail_style_inline_callback', array( $this, 'apply_inline_style' ), $content, $this );

			if ( ! is_callable( $style_inline_callback ) ) {
				$style_inline_callback = array( $this, 'apply_inline_style' );
			}

			return call_user_func( $style_inline_callback, $content );
		}

		return $content;
	}


	/**
	 * Apply inline styles to dynamic content using Emogrifier library (if supported).
	 *
	 * @since 10.2.0
	 * @param string|null $content Content that will receive inline styles.
	 * @return string
	 */
	private function apply_inline_style( $content ) {
		$css  = '';
		$css .= $this->get_must_use_css_styles();
		$css .= "\n";

		ob_start();
		wc_get_template( 'emails/email-styles.php' );
		$css .= ob_get_clean();

		/**
		 * Provides an opportunity to filter the CSS styles included in e-mails.
		 *
		 * @since 2.3.0
		 *
		 * @param string    $css   CSS code.
		 * @param \WC_Email $email E-mail instance.
		 */
		$css = apply_filters( 'woocommerce_email_styles', $css, $this );

		$css_inliner_class = CssInliner::class;

		if ( $this->supports_emogrifier() && class_exists( $css_inliner_class ) ) {
			try {
				$css_inliner = CssInliner::fromHtml( $content )->inlineCss( $css );

				/**
				 * Action hook fired when an email content has been processed by Emogrifier CssInliner instance.
				 *
				 * @since 4.1.0
				 *
				 * @param CssInliner $css_inliner CssInliner instance.
				 * @param WC_Email $email WC_Email instance.
				 */
				do_action( 'woocommerce_emogrifier', $css_inliner, $this );

				$dom_document = $css_inliner->getDomDocument();

				// When the email is rendered in the block editor, we don't want to remove the elements with display: none.
				// The main reason is using preview text in the email body which is hidden by default.
				if ( ! $this->block_email_editor_enabled ) {
					HtmlPruner::fromDomDocument( $dom_document )->removeElementsWithDisplayNone();
				}
				$content = CssToAttributeConverter::fromDomDocument( $dom_document )
					->convertCssToVisualAttributes()
					->render();
			} catch ( Exception $e ) {
				$logger = wc_get_logger();
				$logger->error( $e->getMessage(), array( 'source' => 'emogrifier' ) );
			}
		} else {
			$content = '<style type="text/css">' . $css . '</style>' . $content;
		}

		return $content;
	}

	/**
	 * Returns CSS styles that should be included with all HTML e-mails, regardless of theme specific customizations.
	 *
	 * @since 9.1.0
	 *
	 * @return string
	 */
	protected function get_must_use_css_styles(): string {
		$css = <<<'EOF'

		/*
		* Temporary measure until e-mail clients more properly support the correct styles.
		* See https://github.com/woocommerce/woocommerce/pull/47738.
		*/
		.screen-reader-text {
			display: none;
		}

		EOF;

		return $css;
	}

	/**
	 * Return if emogrifier library is supported.
	 *
	 * @version 4.0.0
	 * @since 3.5.0
	 * @return bool
	 */
	protected function supports_emogrifier() {
		return class_exists( 'DOMDocument' );
	}

	/**
	 * Get the email content in plain text format.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return '';
	}

	/**
	 * Get the email content in HTML format.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return '';
	}

	/**
	 * Get the from name for outgoing emails.
	 *
	 * @param string $from_name Default wp_mail() name associated with the "from" email address.
	 * @return string
	 */
	public function get_from_name( $from_name = '' ) {
		$default = get_bloginfo( 'name', 'display' );
		/**
		 * Filters the "from" name for outgoing emails.
		 *
		 * @since 2.1.0
		 *
		 * @param string|mixed $from_name        The from name.
		 * @param WC_Email     $email            Email object.
		 * @param string       $default_from_name Default from name.
		 */
		$from_name = apply_filters( 'woocommerce_email_from_name', get_option( 'woocommerce_email_from_name', $default ), $this, $from_name );
		return wp_specialchars_decode( esc_html( $from_name ), ENT_QUOTES );
	}

	/**
	 * Get the from address for outgoing emails.
	 *
	 * @param string $from_email Default wp_mail() email address to send from.
	 * @return string
	 */
	public function get_from_address( $from_email = '' ) {
		$from_email = apply_filters( 'woocommerce_email_from_address', get_option( 'woocommerce_email_from_address' ), $this, $from_email );
		return sanitize_email( $from_email );
	}

	/**
	 * Check if reply-to is enabled for outgoing emails.
	 *
	 * @return bool
	 */
	public function get_reply_to_enabled() {
		/**
		 * Filter whether reply-to is enabled for emails.
		 *
		 * @since 10.4.0
		 * @param bool     $enabled Whether reply-to is enabled.
		 * @param WC_Email $email   WC_Email instance managing the email.
		 */
		$enabled = apply_filters( 'woocommerce_email_reply_to_enabled', 'yes' === get_option( 'woocommerce_email_reply_to_enabled', 'no' ), $this );
		return (bool) $enabled;
	}

	/**
	 * Get the reply-to name for outgoing emails.
	 *
	 * @param string $reply_to_name Default reply-to name.
	 * @return string
	 */
	public function get_reply_to_name( $reply_to_name = '' ) {
		/**
		 * Filter the reply-to name for emails.
		 *
		 * @since 10.4.0
		 * @param string   $reply_to_name Reply-to name.
		 * @param WC_Email $email         WC_Email instance managing the email.
		 * @param string   $default_name  Default reply-to name.
		 */
		$reply_to_name = apply_filters( 'woocommerce_email_reply_to_name', get_option( 'woocommerce_email_reply_to_name', '' ), $this, $reply_to_name );
		return wp_specialchars_decode( sanitize_text_field( $reply_to_name ), ENT_QUOTES );
	}

	/**
	 * Get the reply-to address for outgoing emails.
	 *
	 * @param string $reply_to_email Default reply-to email address.
	 * @return string
	 */
	public function get_reply_to_address( $reply_to_email = '' ) {
		/**
		 * Filter the reply-to address for emails.
		 *
		 * @since 10.4.0
		 * @param string   $reply_to_email Reply-to email address.
		 * @param WC_Email $email          WC_Email instance managing the email.
		 * @param string   $default_email  Default reply-to email address.
		 */
		$reply_to_email = apply_filters( 'woocommerce_email_reply_to_address', get_option( 'woocommerce_email_reply_to_address', '' ), $this, $reply_to_email );
		return sanitize_email( $reply_to_email );
	}

	/**
	 * Set the object for the outgoing email.
	 *
	 * @param object $object Object this email is for, e.g. customer, or product.
	 * @return void
	 */
	public function set_object( $object ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.objectFound
		$this->object = $object;
	}

	/**
	 * Send the email notification when enabled and a recipient is available.
	 *
	 * This is the standard helper used by trigger() methods. It checks whether the email
	 * is enabled and whether a recipient address exists, fires appropriate action hooks for
	 * the disabled or skipped outcome, and otherwise delegates to send() with the
	 * standard content parameters.
	 *
	 * Subclasses that intentionally bypass the enabled check (e.g. manually-triggered invoice
	 * emails, POS receipts) should NOT call this method and should continue to call send()
	 * directly.
	 *
	 * @since 10.9.0
	 * @return bool Whether the email was sent successfully.
	 */
	protected function send_notification(): bool {
		if ( ! $this->is_enabled() ) {
			/**
			 * Fires when a transactional email is not sent because the email type is disabled.
			 *
			 * @since 10.9.0
			 *
			 * @param string   $email_id The email type ID (e.g. `customer_processing_order`).
			 * @param WC_Email $email    The WC_Email instance.
			 */
			do_action( 'woocommerce_email_disabled', $this->id, $this );
			return false;
		}

		$recipient = $this->get_recipient();

		if ( ! $recipient ) {
			/**
			 * Fires when a transactional email is not sent for a reason other than being disabled.
			 *
			 * The $reason parameter identifies why the email was not sent:
			 * - WC_Email::SKIP_REASON_NO_RECIPIENT: No recipient address was available at send time.
			 * - WC_Email::SKIP_REASON_UNPAID_TIMEOUT: The unpaid order timer cancelled the order and the email is set not to send for those.
			 *
			 * @since 10.9.0
			 *
			 * @param string   $reason   Short identifier for why the email was skipped.
			 * @param string   $email_id The email type ID.
			 * @param WC_Email $email    The WC_Email instance.
			 */
			do_action( 'woocommerce_email_skipped', self::SKIP_REASON_NO_RECIPIENT, $this->id, $this );
			return false;
		}

		return $this->send(
			$recipient,
			$this->get_subject(),
			$this->get_content(),
			$this->get_headers(),
			$this->get_attachments()
		);
	}

	/**
	 * Send the email when a recipient is available, regardless of the enabled setting.
	 *
	 * This helper is intended for manually-triggered emails (e.g. invoice resend, POS receipts)
	 * that intentionally bypass the enabled/disabled check. It fires
	 * `woocommerce_email_skipped` with reason {@see WC_Email::SKIP_REASON_NO_RECIPIENT} when
	 * no recipient is available so the outcome is still observable via the EmailLogger, and
	 * otherwise delegates to send().
	 *
	 * @since 10.9.0
	 * @return bool Whether the email was sent successfully.
	 */
	protected function send_if_recipient(): bool {
		$recipient = $this->get_recipient();

		if ( ! $recipient ) {
			/**
			 * Fires when a transactional email is not sent for a reason other than being disabled.
			 *
			 * This action is documented in includes/emails/class-wc-email.php
			 *
			 * @since 10.9.0
			 */
			do_action( 'woocommerce_email_skipped', self::SKIP_REASON_NO_RECIPIENT, $this->id, $this );
			return false;
		}

		return $this->send(
			$recipient,
			$this->get_subject(),
			$this->get_content(),
			$this->get_headers(),
			$this->get_attachments()
		);
	}

	/**
	 * Send an email.
	 *
	 * @param string $to Email to.
	 * @param string $subject Email subject.
	 * @param string $message Email message.
	 * @param string $headers Email headers.
	 * @param array  $attachments Email attachments.
	 * @return bool success
	 */
	public function send( $to, $subject, $message, $headers, $attachments ) {
		add_filter( 'wp_mail_from', array( $this, 'get_from_address' ) );
		add_filter( 'wp_mail_from_name', array( $this, 'get_from_name' ) );
		add_filter( 'wp_mail_content_type', array( $this, 'get_content_type' ) );

		$message              = apply_filters( 'woocommerce_mail_content', $this->style_inline( $message ) );
		$mail_callback        = apply_filters( 'woocommerce_mail_callback', 'wp_mail', $this );
		$mail_callback_params = apply_filters( 'woocommerce_mail_callback_params', array( $to, wp_specialchars_decode( $subject ), $message, $headers, $attachments ), $this );
		$return               = $mail_callback( ...$mail_callback_params );
		if ( ! is_bool( $return ) ) {
			$original_type = gettype( $return );

			$return = is_scalar( $return ) ? wc_string_to_bool( (string) $return ) : false;

			wc_doing_it_wrong(
				__METHOD__,
				sprintf(
					'The callback registered to the woocommerce_mail_callback filter should return a boolean; %s returned.',
					$original_type
				),
				'11.1.0'
			);
		}

		remove_filter( 'wp_mail_from', array( $this, 'get_from_address' ) );
		remove_filter( 'wp_mail_from_name', array( $this, 'get_from_name' ) );
		remove_filter( 'wp_mail_content_type', array( $this, 'get_content_type' ) );

		// Clear the AltBody (if set) so that it does not leak across to different emails.
		$this->clear_alt_body_field();

		/**
		 * Action hook fired when an email is sent.
		 *
		 * @since 5.6.0
		 * @param bool     $return Whether the email was sent successfully.
		 * @param string   $id     Email ID.
		 * @param WC_Email $email  WC_Email instance.
		 */
		do_action( 'woocommerce_email_sent', $return, (string) $this->id, $this );

		return $return;
	}

	/**
	 * Initialise Settings Form Fields - these are generic email options most will use.
	 */
	public function init_form_fields() {
		/* translators: %s: list of placeholders */
		$placeholder_text  = sprintf( __( 'Available placeholders: %s', 'woocommerce' ), '<code>' . esc_html( implode( '</code>, <code>', array_keys( $this->placeholders ) ) ) . '</code>' );
		$this->form_fields = array(
			'enabled'            => array(
				'abilities' => array(
					'read'  => true,
					'write' => true,
				),
				'title'     => __( 'Enable/Disable', 'woocommerce' ),
				'type'      => 'checkbox',
				'label'     => __( 'Enable this email notification', 'woocommerce' ),
				'default'   => 'yes',
			),
			'subject'            => array(
				'abilities'   => array(
					'read'  => true,
					'write' => true,
				),
				'title'       => __( 'Subject', 'woocommerce' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholder_text,
				'placeholder' => $this->get_default_subject(),
				'default'     => '',
			),
			'heading'            => array(
				'abilities'   => array(
					'read'  => true,
					'write' => true,
				),
				'title'       => __( 'Email heading', 'woocommerce' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => $placeholder_text,
				'placeholder' => $this->get_default_heading(),
				'default'     => '',
			),
			'additional_content' => array(
				'abilities'   => array(
					'read'  => true,
					'write' => true,
				),
				'title'       => __( 'Additional content', 'woocommerce' ),
				'description' => __( 'Text to appear below the main email content.', 'woocommerce' ) . ' ' . $placeholder_text,
				'css'         => 'width:400px; height: 75px;',
				'placeholder' => __( 'N/A', 'woocommerce' ),
				'type'        => 'textarea',
				'default'     => $this->get_default_additional_content(),
				'desc_tip'    => true,
			),
			'email_type'         => array(
				'abilities'   => array(
					'read'  => true,
					'write' => true,
				),
				'title'       => __( 'Email type', 'woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Choose which format of email to send.', 'woocommerce' ),
				'default'     => 'html',
				'class'       => 'email_type wc-enhanced-select',
				'options'     => $this->get_email_type_options(),
				'desc_tip'    => true,
			),
		);
		if ( FeaturesUtil::feature_is_enabled( 'email_improvements' ) && $this->supports_cc_bcc() ) {
			$this->form_fields['cc']  = $this->get_cc_field();
			$this->form_fields['bcc'] = $this->get_bcc_field();
		}
		if ( $this->block_email_editor_enabled ) {
			$this->form_fields['preheader'] = $this->get_preheader_field();
		}
	}

	/**
	 * Get the cc field definition.
	 *
	 * @return array
	 */
	protected function get_cc_field() {
		return array(
			'title'       => __( 'Cc(s)', 'woocommerce' ),
			'type'        => 'text',
			/* translators: %s: admin email */
			'description' => __( 'Enter Cc recipients (comma-separated) for this email.', 'woocommerce' ),
			'placeholder' => '',
			'default'     => '',
			'desc_tip'    => true,
		);
	}

	/**
	 * Get the bcc field definition.
	 *
	 * @return array
	 */
	protected function get_bcc_field() {
		return array(
			'title'       => __( 'Bcc(s)', 'woocommerce' ),
			'type'        => 'text',
			/* translators: %s: admin email */
			'description' => __( 'Enter Bcc recipients (comma-separated) for this email.', 'woocommerce' ),
			'placeholder' => '',
			'default'     => '',
			'desc_tip'    => true,
		);
	}

	/**
	 * Get the preheader field definition.
	 *
	 * @return array
	 */
	protected function get_preheader_field() {
		return array(
			'title'       => __( 'Preheader', 'woocommerce' ),
			'description' => __( 'Shown as a preview in the Inbox, next to the subject line. (Max 150 characters).', 'woocommerce' ),
			'placeholder' => '',
			'type'        => 'text',
			'default'     => '',
			'desc_tip'    => true,
		);
	}

	/**
	 * Email type options.
	 *
	 * @return array
	 */
	public function get_email_type_options() {
		$types = array( 'plain' => __( 'Plain text', 'woocommerce' ) );

		if ( class_exists( 'DOMDocument' ) ) {
			$types['html']      = __( 'HTML', 'woocommerce' );
			$types['multipart'] = __( 'Multipart', 'woocommerce' );
		}

		return $types;
	}

	/**
	 * Admin Panel Options Processing.
	 */
	public function process_admin_options() {
		// Save regular options.
		parent::process_admin_options();

		$post_data = $this->get_post_data();

		// Save templates.
		if ( isset( $post_data['template_html_code'] ) ) {
			$this->save_template( $post_data['template_html_code'], $this->template_html );
		}
		if ( isset( $post_data['template_plain_code'] ) ) {
			$this->save_template( $post_data['template_plain_code'], $this->template_plain );
		}
	}

	/**
	 * Get template.
	 *
	 * @param  string $type Template type. Can be either 'template_html', 'template_plain' or 'template_block'.
	 * @return string
	 */
	public function get_template( $type ) {
		$type = basename( $type );

		if ( 'template_html' === $type ) {
			return $this->template_html;
		} elseif ( 'template_plain' === $type ) {
			return $this->template_plain;
		} elseif ( 'template_block' === $type ) {
			return $this->template_block;
		}
		return '';
	}

	/**
	 * Save the email templates.
	 *
	 * @since 2.4.0
	 * @param string $template_code Template code.
	 * @param string $template_path Template path.
	 */
	protected function save_template( $template_code, $template_path ) {
		if ( current_user_can( 'edit_themes' ) && ! empty( $template_code ) && ! empty( $template_path ) ) {
			$saved = false;
			$file  = $this->get_theme_template_file( $template_path );
			$code  = wp_unslash( $template_code );

			if ( is_writeable( $file ) ) { // phpcs:ignore WordPress.VIP.FileSystemWritesDisallow.file_ops_is_writeable
				$f = fopen( $file, 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen

				if ( false !== $f ) {
					fwrite( $f, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fwrite
					fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
					$saved = true;
				}
			}

			if ( ! $saved ) {
				$redirect = add_query_arg( 'wc_error', rawurlencode( __( 'Could not write to template file.', 'woocommerce' ) ) );
				wp_safe_redirect( $redirect );
				exit;
			}
			wc_clear_template_cache();
		}
	}

	/**
	 * Get the template file in the current theme.
	 *
	 * @param  string $template Template name.
	 *
	 * @return string
	 */
	public function get_theme_template_file( $template ) {
		return get_stylesheet_directory() . '/' . apply_filters( 'woocommerce_template_directory', 'woocommerce', $template ) . '/' . $template;
	}

	/**
	 * Move template action.
	 *
	 * @param string $template_type Template type.
	 */
	protected function move_template_action( $template_type ) {
		$template = $this->get_template( $template_type );
		if ( ! empty( $template ) ) {
			$theme_file = $this->get_theme_template_file( $template );

			if ( wp_mkdir_p( dirname( $theme_file ) ) && ! file_exists( $theme_file ) ) {

				// Locate template file.
				$core_file     = $this->template_base . $template;
				$template_file = apply_filters( 'woocommerce_locate_core_template', $core_file, $template, $this->template_base, $this->id );

				// Copy template file.
				copy( $template_file, $theme_file );

				/**
				 * Action hook fired after copying email template file.
				 *
				 * @param string $template_type The copied template type
				 * @param string $email The email object
				 */
				do_action( 'woocommerce_copy_email_template', $template_type, $this );

				wc_clear_template_cache();
				?>
				<div class="updated">
					<p><?php echo esc_html__( 'Template file copied to theme.', 'woocommerce' ); ?></p>
				</div>
				<?php
			}
		}
	}

	/**
	 * Delete template action.
	 *
	 * @param string $template_type Template type.
	 */
	protected function delete_template_action( $template_type ) {
		$template = $this->get_template( $template_type );

		if ( $template ) {
			if ( ! empty( $template ) ) {
				$theme_file = $this->get_theme_template_file( $template );

				if ( file_exists( $theme_file ) ) {
					unlink( $theme_file ); // phpcs:ignore WordPress.VIP.FileSystemWritesDisallow.file_ops_unlink

					/**
					 * Action hook fired after deleting template file.
					 *
					 * @param string $template The deleted template type
					 * @param string $email The email object
					 */
					do_action( 'woocommerce_delete_email_template', $template_type, $this );

					wc_clear_template_cache();
					?>
					<div class="updated">
						<p><?php echo esc_html__( 'Template file deleted from theme.', 'woocommerce' ); ?></p>
					</div>
					<?php
				}
			}
		}
	}

	/**
	 * Admin actions.
	 */
	protected function admin_actions() {
		// Handle any actions.
		if (
			( ! empty( $this->template_html ) || ! empty( $this->template_plain ) )
			&& ( ! empty( $_GET['move_template'] ) || ! empty( $_GET['delete_template'] ) )
			&& 'GET' === $_SERVER['REQUEST_METHOD'] // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		) {
			if ( empty( $_GET['_wc_email_nonce'] ) || ! wp_verify_nonce( wc_clean( wp_unslash( $_GET['_wc_email_nonce'] ) ), 'woocommerce_email_template_nonce' ) ) {
				wp_die( esc_html__( 'Action failed. Please refresh the page and retry.', 'woocommerce' ) );
			}

			if ( ! current_user_can( 'edit_themes' ) ) {
				wp_die( esc_html__( 'You don&#8217;t have permission to do this.', 'woocommerce' ) );
			}

			if ( ! empty( $_GET['move_template'] ) ) {
				$this->move_template_action( wc_clean( wp_unslash( $_GET['move_template'] ) ) );
			}

			if ( ! empty( $_GET['delete_template'] ) ) {
				$this->delete_template_action( wc_clean( wp_unslash( $_GET['delete_template'] ) ) );
			}
		}
	}

	/**
	 * Admin Options.
	 *
	 * Setup the email settings screen.
	 * Override this in your email.
	 *
	 * @since 1.0.0
	 */
	public function admin_options() {
		// Do admin actions.
		$this->admin_actions();
		?>
		<?php wc_back_header( $this->get_title(), __( 'Return to emails', 'woocommerce' ), admin_url( 'admin.php?page=wc-settings&tab=email' ) ); ?>

		<?php echo wpautop( wp_kses_post( $this->get_description() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses_post() sanitizes the description before wpautop() formats it. ?>

		<?php
		/**
		 * Action hook fired before displaying email settings.
		 *
		 * @param string $email The email object
		 */
		do_action( 'woocommerce_email_settings_before', $this );
		?>

		<table class="form-table">
			<?php $this->generate_settings_html(); ?>
		</table>

		<?php
		/**
		 * Action hook fired after displaying email settings.
		 *
		 * @param string $email The email object
		 */
		do_action( 'woocommerce_email_settings_after', $this );
		?>

		<?php

		if ( current_user_can( 'edit_themes' ) && ( ! empty( $this->template_html ) || ! empty( $this->template_plain ) ) ) {
			?>
			<div id="template">
				<?php
				$templates = array(
					'template_html'  => __( 'HTML template', 'woocommerce' ),
					'template_plain' => __( 'Plain text template', 'woocommerce' ),
				);

				foreach ( $templates as $template_type => $title ) :
					$template = $this->get_template( $template_type );

					if ( empty( $template ) ) {
						continue;
					}

					$local_file    = $this->get_theme_template_file( $template );
					$core_file     = $this->template_base . $template;
					$template_file = apply_filters( 'woocommerce_locate_core_template', $core_file, $template, $this->template_base, $this->id );
					$template_dir  = apply_filters( 'woocommerce_template_directory', 'woocommerce', $template );
					?>
					<div class="template <?php echo esc_attr( $template_type ); ?>">
						<h4><?php echo wp_kses_post( $title ); ?></h4>

						<?php if ( file_exists( $local_file ) ) : ?>
							<p>
								<a href="#" class="button toggle_editor"></a>

								<?php if ( is_writable( $local_file ) ) : // phpcs:ignore WordPress.VIP.FileSystemWritesDisallow.file_ops_is_writable ?>
									<a href="<?php echo esc_url( wp_nonce_url( remove_query_arg( array( 'move_template', 'saved' ), add_query_arg( 'delete_template', $template_type ) ), 'woocommerce_email_template_nonce', '_wc_email_nonce' ) ); ?>" class="delete_template button">
										<?php esc_html_e( 'Delete template file', 'woocommerce' ); ?>
									</a>
								<?php endif; ?>

								<?php
								/* translators: %s: Path to template file */
								printf( esc_html__( 'This template has been overridden by your theme and can be found in: %s.', 'woocommerce' ), '<code>' . esc_html( trailingslashit( basename( get_stylesheet_directory() ) ) . $template_dir . '/' . $template ) . '</code>' );
								?>
							</p>

							<div class="editor" style="display:none">
								<textarea class="code" cols="25" rows="20"
								<?php
								if ( ! is_writable( $local_file ) ) : // phpcs:ignore WordPress.VIP.FileSystemWritesDisallow.file_ops_is_writable
									?>
									readonly="readonly" disabled="disabled"
								<?php else : ?>
									data-name="<?php echo esc_attr( $template_type ) . '_code'; ?>"<?php endif; ?>><?php echo esc_html( file_get_contents( $local_file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents ?></textarea>
							</div>
						<?php elseif ( file_exists( $template_file ) ) : ?>
							<p>
								<a href="#" class="button toggle_editor"></a>

								<?php
								$emails_dir    = get_stylesheet_directory() . '/' . $template_dir . '/emails';
								$templates_dir = get_stylesheet_directory() . '/' . $template_dir;
								$theme_dir     = get_stylesheet_directory();

								if ( is_dir( $emails_dir ) ) {
									$target_dir = $emails_dir;
								} elseif ( is_dir( $templates_dir ) ) {
									$target_dir = $templates_dir;
								} else {
									$target_dir = $theme_dir;
								}

								if ( is_writable( $target_dir ) ) : // phpcs:ignore WordPress.VIP.FileSystemWritesDisallow.file_ops_is_writable
									?>
									<a href="<?php echo esc_url( wp_nonce_url( remove_query_arg( array( 'delete_template', 'saved' ), add_query_arg( 'move_template', $template_type ) ), 'woocommerce_email_template_nonce', '_wc_email_nonce' ) ); ?>" class="button">
										<?php esc_html_e( 'Copy file to theme', 'woocommerce' ); ?>
									</a>
								<?php endif; ?>

								<?php
								/* translators: 1: Path to template file 2: Path to theme folder */
								printf( esc_html__( 'To override and edit this email template copy %1$s to your theme folder: %2$s.', 'woocommerce' ), '<code>' . esc_html( plugin_basename( $template_file ) ) . '</code>', '<code>' . esc_html( trailingslashit( basename( get_stylesheet_directory() ) ) . $template_dir . '/' . $template ) . '</code>' );
								?>
							</p>

							<div class="editor" style="display:none">
								<textarea class="code" readonly="readonly" disabled="disabled" cols="25" rows="20"><?php echo esc_html( file_get_contents( $template_file ) );  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents ?></textarea>
							</div>
						<?php else : ?>
							<p><?php esc_html_e( 'File was not found.', 'woocommerce' ); ?></p>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>

			<?php
			$handle = 'wc-admin-settings-email';
			wp_register_script( $handle, '', array( 'jquery' ), WC_VERSION, array( 'in_footer' => true ) );
			wp_enqueue_script( $handle );
			wp_add_inline_script(
				$handle,
				"jQuery( 'select.email_type' ).on( 'change', function() {

					const val = jQuery( this ).val();

					jQuery( '.template_plain, .template_html' ).show();

					if ( val != 'multipart' && val != 'html' ) {
						jQuery('.template_html').hide();
					}

					if ( val != 'multipart' && val != 'plain' ) {
						jQuery('.template_plain').hide();
					}

				}).trigger( 'change' );

				const view = '" . esc_js( __( 'View template', 'woocommerce' ) ) . "';
				const hide = '" . esc_js( __( 'Hide template', 'woocommerce' ) ) . "';

				jQuery( 'a.toggle_editor' ).text( view ).on( 'click', function() {
					let label = hide;

					if ( jQuery( this ).closest(' .template' ).find( '.editor' ).is(':visible') ) {
						label = view;
					}

					jQuery( this ).text( label ).closest(' .template' ).find( '.editor' ).slideToggle();
					return false;
				} );

				jQuery( 'a.delete_template' ).on( 'click', function() {
					if ( window.confirm('" . esc_js( __( 'Are you sure you want to delete this template file?', 'woocommerce' ) ) . "') ) {
						return true;
					}

					return false;
				});

				jQuery( '.editor textarea' ).on( 'change', function() {
					const name = jQuery( this ).attr( 'data-name' );

					if ( name ) {
						jQuery( this ).attr( 'name', name );
					}
				});"
			);
		}
	}

	/**
	 * Clears the PhpMailer AltBody field, to prevent that content from leaking across emails.
	 */
	private function clear_alt_body_field(): void {
		global $phpmailer;

		if ( $phpmailer instanceof PHPMailer\PHPMailer\PHPMailer ) {
			$phpmailer->AltBody = ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
	}

	/**
	 * Get an option or transient for email preview.
	 *
	 * @param string $key Option key.
	 * @param mixed  $empty_value Value to use when option is empty.
	 */
	protected function get_option_or_transient( string $key, $empty_value = null ) {
		$option = $this->get_option( $key, $empty_value );

		/**
		 * This filter is documented in templates/emails/email-styles.php
		 *
		 * @since 9.6.0
		 * @param bool $is_email_preview Whether the email is being previewed.
		 */
		$is_email_preview = apply_filters( 'woocommerce_is_email_preview', false );
		if ( $is_email_preview ) {
			$plugin_id = $this->plugin_id;
			$email_id  = $this->id;
			$transient = get_transient( "{$plugin_id}{$email_id}_{$key}" );
			if ( false !== $transient ) {
				$option = $transient ? $transient : $empty_value;
			}
		}

		return $option;
	}

	/**
	 * Gerenerates the HTML content for the email from a block based email.
	 * and if so, it renders the block email content.
	 *
	 * @return string|null
	 */
	private function get_block_email_html_content(): ?string {
		if ( ! $this->block_email_editor_enabled ) {
			return null;
		}

		/** Service for rendering emails from block content @var BlockEmailRenderer $renderer */
		$renderer = wc_get_container()->get( BlockEmailRenderer::class );
		return $renderer->maybe_render_block_email( $this );
	}

	/**
	 * Prevent lazy loading on attachment images in email context by removing web-only attributes and adding skip classes.
	 * This is hooked into the wp_get_attachment_image_attributes filter.
	 *
	 * @param array $attributes The image attributes array.
	 * @return array The modified image attributes array.
	 */
	public function prevent_lazy_loading_on_attachment( $attributes ) {
		// Only process if we're currently sending an email.
		if ( ! $this->sending ) {
			return $attributes;
		}

		// Apple Mail does not load images marked loading="lazy", and the others do nothing in email.
		unset( $attributes['loading'], $attributes['decoding'], $attributes['fetchpriority'], $attributes['srcset'], $attributes['sizes'] );

		// Skip classes to prevent lazy loading plugins from applying lazy loading.
		// These are the most common skip classes used by popular lazy loading plugins.
		$skip_classes = array( 'skip-lazy', 'no-lazyload', 'lazyload-disabled', 'no-lazy', 'skip-lazyload' );

		// Add skip classes to prevent lazy loading plugins from applying lazy loading.
		if ( isset( $attributes['class'] ) ) {
			$classes             = array_filter( array_map( 'trim', explode( ' ', $attributes['class'] ) ) );
			$classes             = array_unique( array_merge( $classes, $skip_classes ) );
			$attributes['class'] = implode( ' ', $classes );
		} else {
			// No class attribute exists, add one with skip classes.
			$attributes['class'] = implode( ' ', $skip_classes );
		}

		// Add data-skip-lazy attribute as an additional safeguard.
		$attributes['data-skip-lazy'] = 'true';

		return $attributes;
	}
}
