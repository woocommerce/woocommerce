<?php
/**
 * This file is part of the WooCommerce Email Editor package.
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);

namespace Automattic\WooCommerce\EmailEditor\Engine;

use Automattic\WooCommerce\EmailEditor\Engine\Logger\Email_Editor_Logger;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\HTML_Tag_Processor;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tag;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tags_Registry;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\Html2Text;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Html_Processing_Helper;

/**
 * Class for replacing personalization tags with their values in the email content.
 */
class Personalizer {

	/**
	 * Regex pattern for matching personalization tag names (e.g., "woocommerce/store-url", "user-firstname").
	 * Used in both tag detection and parsing.
	 */
	private const TAG_NAME_PATTERN = '[a-zA-Z0-9\-\/]+';

	/**
	 * Regex pattern for the optional arguments part of a tag token inside a link, e.g. ` default="a [2026]"`.
	 * A value quoted right after "=" and closed before a space or "]" is consumed whole, so a "]" inside it
	 * does not end the token, while an apostrophe inside an unquoted value (O'Brien) and a quote that is
	 * never closed are plain characters. The possessive quantifier stops
	 * backtracking, which keeps the scan linear.
	 *
	 * @internal Shared with the Renderer, which protects tag tokens in the plain-text version; not a public API.
	 */
	public const TAG_ARGUMENTS_PATTERN = '(?:\s(?:=(?:"[^"]*"(?=[\s\]])|\'[^\']*\'(?=[\s\]]))|[^\]])*+)?';

	/**
	 * Rendering context for HTML content. Tag values are rendered into HTML markup.
	 */
	public const RENDERING_CONTEXT_HTML = 'html';

	/**
	 * Rendering context for plain-text content (e.g., email subject, preheader, plain-text body).
	 * Text-typed tags return raw text; values of HTML-typed tags are converted to plain text.
	 */
	public const RENDERING_CONTEXT_TEXT = 'text';

	/**
	 * Rendering context for link destinations. Tag callbacks must return a raw, unescaped URL
	 * (or URL component); URL escaping is applied when the attribute is written.
	 */
	public const RENDERING_CONTEXT_HREF = 'href';

	/**
	 * Reserved key under which the current rendering context is exposed in the context array
	 * passed to tag callbacks. Any value set via set_context() under this key is overwritten.
	 */
	public const RENDERING_CONTEXT_KEY = 'rendering_context';

	/**
	 * Personalization tags registry.
	 *
	 * @var Personalization_Tags_Registry
	 */
	private Personalization_Tags_Registry $tags_registry;

	/**
	 * Context for personalization tags.
	 *
	 * The `context` is an associative array containing recipient-specific or
	 * campaign-specific data. This data is used to resolve personalization tags
	 * and provide input for tag callbacks during email content processing.
	 *
	 * Example context:
	 * array(
	 *     'recipient_email' => 'john@example.com', // Recipient's email
	 *     'custom_field'    => 'Special Value',    // Custom campaign-specific data
	 * )
	 *
	 * @var array<string, mixed>
	 */
	private array $context;

	/**
	 * Optional callback intercepting each resolved personalization tag value before
	 * it is written into the content.
	 *
	 * @var (callable(string, string, string, Personalization_Tag): string)|null
	 */
	private $value_interceptor = null;

	/**
	 * Logger for tag callbacks that fail.
	 *
	 * @var Email_Editor_Logger|null
	 */
	private ?Email_Editor_Logger $logger;

	/**
	 * Class constructor with required dependencies.
	 *
	 * @param Personalization_Tags_Registry $tags_registry Personalization tags registry.
	 * @param Email_Editor_Logger|null      $logger Logger for tag callbacks that fail.
	 */
	public function __construct( Personalization_Tags_Registry $tags_registry, ?Email_Editor_Logger $logger = null ) {
		$this->tags_registry = $tags_registry;
		$this->logger        = $logger;
		$this->context       = array();
	}

	/**
	 * Run a tag callback. A callback that throws gives an empty value, so one broken tag does not stop the email.
	 *
	 * @param Personalization_Tag   $tag The tag.
	 * @param string                $rendering_context One of the RENDERING_CONTEXT_* constants.
	 * @param array<string, string> $arguments The parsed tag arguments.
	 * @return string The tag value.
	 */
	private function get_tag_value( Personalization_Tag $tag, string $rendering_context, array $arguments ): string {
		try {
			return $tag->execute_callback( $this->get_callback_context( $rendering_context ), $arguments );
		} catch ( \Throwable $e ) {
			if ( $this->logger ) {
				$this->logger->error(
					'Personalization tag callback failed',
					array(
						'token' => $tag->get_token(),
						'error' => $e->getMessage(),
					)
				);
			}
			return '';
		}
	}

	/**
	 * Set the context for personalization.
	 *
	 * The `context` provides data required for resolving personalization tags
	 * during content processing. This method allows the context to be set or updated.
	 *
	 * Example usage:
	 * $personalizer->set_context(array(
	 *     'recipient_email' => 'john@example.com',
	 * ));
	 *
	 * @param array<string, mixed> $context Associative array containing personalization data.
	 * @return void
	 */
	public function set_context( array $context ) {
		$this->context = $context;
	}

	/**
	 * Get the current context.
	 *
	 * The `context` is an associative array containing recipient-specific or
	 * campaign-specific data. This data is used to resolve personalization tags
	 * and provide input for tag callbacks during email content processing.
	 *
	 * @return array<string, mixed> The current context.
	 */
	public function get_context(): array {
		return $this->context;
	}

	/**
	 * Set a callback intercepting each resolved personalization tag value before it is written.
	 *
	 * The interceptor receives the resolved value (after any context-driven escaping or plain-text conversion),
	 * the raw source text being replaced (the trimmed tag token including arguments,
	 * the raw data-link-href attribute value, or the tag token found inside a plain href),
	 * the rendering context of the replacement site — one of the RENDERING_CONTEXT_HTML,
	 * RENDERING_CONTEXT_TEXT, or RENDERING_CONTEXT_HREF constants — and the registered
	 * Personalization_Tag instance. Callbacks accepting only the first three arguments remain supported.
	 * The return value is written instead of the resolved value — verbatim in the html and text rendering
	 * contexts. In the href rendering context the return value ends up in the href
	 * attribute, which WordPress escapes with esc_url(): characters not allowed in URLs
	 * (such as curly braces) are stripped and a missing scheme is prepended, so a
	 * "{{placeholder}}" return comes out as "http://placeholder". An empty return value
	 * in the href rendering context means no replacement — the link is left untouched,
	 * just like an empty resolved value. This allows consumers (e.g. bulk-sending integrations)
	 * to substitute placeholders for values while recording the values externally.
	 *
	 * The interceptor persists until cleared by passing null, and the Personalizer
	 * instance may be shared with other consumers, so clear or restore the interceptor
	 * (e.g. in a finally block) as soon as the work it was registered for is done.
	 * The previously registered interceptor is returned to support restoring it.
	 *
	 * @param callable|null $interceptor The interceptor callback or null to clear. The callback receives
	 *                                    the resolved value, the raw source token, a RENDERING_CONTEXT_* constant,
	 *                                    and the registered Personalization_Tag instance.
	 * @return callable|null The previously registered interceptor, or null when none was set.
	 */
	public function set_value_interceptor( ?callable $interceptor ): ?callable {
		$previous                = $this->value_interceptor;
		$this->value_interceptor = $interceptor;
		return $previous;
	}

	/**
	 * Run a resolved value through the registered interceptor, if any.
	 *
	 * @param string              $value The resolved personalization tag value about to be written.
	 * @param string              $source The raw source text being replaced.
	 * @param string              $rendering_context One of the RENDERING_CONTEXT_* constants.
	 * @param Personalization_Tag $tag The registered personalization tag.
	 * @return string The value to write.
	 */
	private function intercept_value( string $value, string $source, string $rendering_context, Personalization_Tag $tag ): string {
		if ( null === $this->value_interceptor ) {
			return $value;
		}
		return ( $this->value_interceptor )( $value, $source, $rendering_context, $tag );
	}

	/**
	 * Personalize the content by replacing the personalization tags with their values.
	 *
	 * In the text rendering context, tags in "[text](url)" link targets are replaced too. A tag comment that
	 * cannot be resolved is removed, since the recipient would see it as text, and so is a link target that
	 * is only such a tag.
	 *
	 * @param string $content The content to personalize.
	 * @param string $rendering_context The rendering context of the content — one of the RENDERING_CONTEXT_HTML
	 *                                  or RENDERING_CONTEXT_TEXT constants. Unknown values fall back to RENDERING_CONTEXT_HTML.
	 * @return string The personalized content.
	 */
	public function personalize_content( string $content, string $rendering_context = self::RENDERING_CONTEXT_HTML ): string {
		if ( ! in_array( $rendering_context, array( self::RENDERING_CONTEXT_HTML, self::RENDERING_CONTEXT_TEXT ), true ) ) {
			$rendering_context = self::RENDERING_CONTEXT_HTML;
		}

		// Link targets go first, so tag values inserted below are never scanned for link targets.
		if ( self::RENDERING_CONTEXT_TEXT === $rendering_context ) {
			$content = $this->personalize_text_link_targets( $content );
		}

		return $this->replace_tags( $content, $rendering_context, false );
	}

	/**
	 * Personalize rich text, such as a subject or preheader edited in the editor, and return it as plain text.
	 *
	 * Tags get the text rendering context, and each value is escaped as it goes into the rich text, so the
	 * field stays HTML until a single conversion to plain text at the end. Neither the author's text nor a
	 * tag value is read as HTML twice. Unresolved tags and other comments are dropped.
	 *
	 * @param string $rich_text The rich text as stored by the editor.
	 * @return string The personalized plain text.
	 */
	public function personalize_rich_text_as_plain_text( string $rich_text ): string {
		return Html_Processing_Helper::get_plain_text( $this->replace_tags( $rich_text, self::RENDERING_CONTEXT_TEXT, true ) );
	}

	/**
	 * Replace the personalization tags in the content with their values.
	 *
	 * @param string $content           The content to personalize.
	 * @param string $rendering_context One of the RENDERING_CONTEXT_HTML or RENDERING_CONTEXT_TEXT constants.
	 * @param bool   $escape_values     Whether to escape tag values for HTML as they are inserted.
	 * @return string The personalized content.
	 */
	private function replace_tags( string $content, string $rendering_context, bool $escape_values ): string {
		$content_processor = new HTML_Tag_Processor( $content );
		while ( $content_processor->next_token() ) {
			if ( $content_processor->get_token_type() === '#comment' ) {
				$modifiable_text = $content_processor->get_modifiable_text();
				$token           = $this->parse_token( $modifiable_text );
				$tag             = $this->tags_registry->get_by_token( $token['token'] );
				if ( ! $tag ) {
					// In plain text the comment would be shown to the recipient, so an unresolved tag is removed.
					if ( self::RENDERING_CONTEXT_TEXT === $rendering_context && '' !== $token['token'] ) {
						$content_processor->replace_token( '' );
					}
					continue;
				}

				$arguments = $token['arguments'];
				if ( self::RENDERING_CONTEXT_HTML === $rendering_context && Personalization_Tag::VALUE_TYPE_HTML === $tag->get_value_type() ) {
					// An HTML-typed callback may output an argument as it is, so in HTML content it gets the values escaped for HTML.
					$arguments = array_map( 'esc_html', $arguments );
				}
				$value = $this->get_tag_value( $tag, $rendering_context, $arguments );
				if ( self::RENDERING_CONTEXT_HTML === $rendering_context && Personalization_Tag::VALUE_TYPE_TEXT === $tag->get_value_type() ) {
					$value = esc_html( $value );
				} elseif ( self::RENDERING_CONTEXT_TEXT === $rendering_context && Personalization_Tag::VALUE_TYPE_HTML === $tag->get_value_type() ) {
					$value = $this->convert_html_value_to_text( $value );
				}
				$value = $this->intercept_value( (string) $value, trim( $modifiable_text ), $rendering_context, $tag );
				$content_processor->replace_token( $escape_values ? htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ) : $value );

			} elseif ( $content_processor->get_token_type() === '#tag' && $content_processor->get_tag() === 'TITLE' ) {
				// The title tag contains the subject of the email which should be personalized. HTML_Tag_Processor does parse the header tags.
				// The title content is effectively plain text, so it is personalized in the text rendering context.
				$modifiable_text = $content_processor->get_modifiable_text();
				$title           = $this->personalize_content( $modifiable_text, self::RENDERING_CONTEXT_TEXT );
				$content_processor->set_modifiable_text( $title );

			} elseif ( $content_processor->get_token_type() === '#tag' && $content_processor->get_tag() === 'A' && $content_processor->get_attribute( 'data-link-href' ) ) {
				// The anchor tag contains the data-link-href attribute which should be personalized.
				$href  = (string) $content_processor->get_attribute( 'data-link-href' );
				$token = $this->parse_token( $href );
				$tag   = $this->tags_registry->get_by_token( $token['token'] );
				if ( ! $tag ) {
					continue;
				}

				$value = $this->get_tag_value( $tag, self::RENDERING_CONTEXT_HREF, $token['arguments'] );
				$value = $this->replace_link_href( $href, $tag->get_token(), $value );
				$value = $this->intercept_value( $value, $href, self::RENDERING_CONTEXT_HREF, $tag );
				if ( '' !== $value ) {
					$content_processor->set_attribute( 'href', $value );
					$content_processor->remove_attribute( 'data-link-href' );
					$content_processor->remove_attribute( 'contenteditable' );
				}
			} elseif ( $content_processor->get_token_type() === '#tag' && $content_processor->get_tag() === 'A' ) {
				$href = $content_processor->get_attribute( 'href' );
				if ( ! is_string( $href ) ) {
					continue;
				}

				$personalized_href = $this->personalize_href_tokens( $href );
				if ( null !== $personalized_href ) {
					$content_processor->set_attribute( 'href', $personalized_href );
				}
			}
		}

		$content_processor->flush_updates();
		return $content_processor->get_updated_html();
	}

	/**
	 * Replace tags in the "[text](url)" link targets of the Renderer's text version. Only the "](url)" part
	 * is matched, so link text with tags or brackets does not matter; the URL may hold one level of "(…)".
	 * A target that is only a tag that cannot be resolved is dropped, leaving "[text]", so no raw tag
	 * reaches the recipient.
	 *
	 * @param string $content Plain-text content.
	 * @return string The content with link targets personalized.
	 */
	private function personalize_text_link_targets( string $content ): string {
		return (string) preg_replace_callback(
			'/\]\((\[' . self::TAG_NAME_PATTERN . self::TAG_ARGUMENTS_PATTERN . '\]|(?:[^()\s]++|\([^()\s]*\))++)\)/',
			function ( array $matches ): string {
				$url = $this->personalize_href_tokens( $matches[1] );
				if ( null !== $url ) {
					return '](' . $url . ')';
				}
				return '[' === $matches[1][0] ? ']' : $matches[0];
			},
			$content
		);
	}

	/**
	 * Convert an HTML tag value to plain text the same way the Renderer converts the plain-text body.
	 * Values without markup or entities are returned untouched, so a bare "&" or "<3" and the
	 * value's own whitespace survive.
	 *
	 * @param string $value The tag value.
	 * @return string The plain-text value.
	 */
	private function convert_html_value_to_text( string $value ): string {
		if ( ! preg_match( '/<[a-z!\/]|&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i', $value ) ) {
			return $value;
		}
		// Encode a "<" that does not start a tag, or older libxml versions drop the text after it.
		$value = (string) preg_replace( '/<(?![a-z!\/])/i', '&lt;', $value );
		$text  = Html2Text::convert( $value, array( 'ignore_errors' => true ) );

		// Html2Text trims its output, so keep a space where the value started or ended with one,
		// otherwise a separator such as "&nbsp;" between two tags disappears.
		$space    = '(?:\s|&nbsp;|&#160;|&#xa0;)';
		$leading  = preg_match( '/^' . $space . '/i', $value ) ? ' ' : '';
		$trailing = preg_match( '/' . $space . '$/i', $value ) ? ' ' : '';
		if ( '' === $text ) {
			return ( '' !== $leading . $trailing ) ? ' ' : '';
		}
		return $leading . $text . $trailing;
	}

	/**
	 * Replace personalization tag tokens embedded in a link URL.
	 *
	 * @param string $href The href attribute value.
	 * @return string|null The href with tokens replaced, or null when nothing was replaced.
	 */
	private function personalize_href_tokens( string $href ): ?string {
		// Decode both URL encoding (%XX) and HTML entities (&#039;) to handle various encoding scenarios.
		$decoded_href = html_entity_decode( urldecode( $href ), ENT_QUOTES, 'UTF-8' );
		if ( ! preg_match_all( '/\[' . self::TAG_NAME_PATTERN . self::TAG_ARGUMENTS_PATTERN . '\]/', $decoded_href, $matches ) ) {
			return null;
		}

		// Resolve every replaceable token first.
		$replacements = array();
		foreach ( array_unique( $matches[0] ) as $token_string ) {
			$token = $this->parse_token( $token_string );
			$tag   = $this->tags_registry->get_by_token( $token['token'] );
			if ( ! $tag ) {
				continue;
			}

			$value = $this->get_tag_value( $tag, self::RENDERING_CONTEXT_HREF, $token['arguments'] );
			$value = $this->intercept_value( $value, $token_string, self::RENDERING_CONTEXT_HREF, $tag );
			if ( '' !== $value ) {
				$replacements[ $token_string ] = $value;
			}
		}

		if ( ! $replacements ) {
			return null;
		}

		// Prefer the original attribute value as the replacement base so legitimate
		// percent-encoding in the surrounding URL is preserved; fall back to the decoded
		// form when a replaced token occurrence exists only there (e.g. URL-encoded tokens).
		// Only tokens that are actually replaced matter here — an unregistered bracket
		// sequence that exists purely in the decoded form must not force the decoded base.
		// Known tradeoff: the base is chosen for the whole href, so when the decoded form
		// is used, unrelated percent-encoding elsewhere in the URL is decoded too.
		$base = $href;
		foreach ( array_keys( $replacements ) as $token_string ) {
			if ( substr_count( $href, $token_string ) !== substr_count( $decoded_href, $token_string ) ) {
				$base = $decoded_href;
				break;
			}
		}

		// The editor forces a protocol prefix when a tag is used as the whole URL
		// ("http://[tag]"). Strip it only when the token directly after it is being
		// replaced, so the tag value is used as-is while any suffix (e.g. appended
		// query parameters) is kept.
		if ( preg_match( '#^https?://(\[' . self::TAG_NAME_PATTERN . self::TAG_ARGUMENTS_PATTERN . '\])#i', $base, $prefix_match ) && isset( $replacements[ $prefix_match[1] ] ) ) {
			$base = (string) preg_replace( '#^https?://#i', '', $base );
		}

		// Single-pass replacement — tag values are never re-scanned for other tokens,
		// and a regex replacement would interpret `$` and `\` in them.
		return strtr( $base, $replacements );
	}

	/**
	 * Build the context array passed to a tag callback, exposing the rendering context
	 * of the current replacement site under the reserved key.
	 *
	 * @param string $rendering_context One of the RENDERING_CONTEXT_* constants.
	 * @return array<string, mixed> The callback context.
	 */
	private function get_callback_context( string $rendering_context ): array {
		// array_replace() (unlike array_merge()) preserves integer keys in the consumer's context.
		return array_replace( $this->context, array( self::RENDERING_CONTEXT_KEY => $rendering_context ) );
	}

	/**
	 * Parse a personalization tag to the token and attributes.
	 *
	 * @param string $token The token to parse.
	 * @return array{token: string, arguments: array<string, string>} The parsed token.
	 */
	private function parse_token( string $token ): array {
		$result = array(
			'token'     => '',
			'arguments' => array(),
		);

		// Step 1: Separate the tag and attributes.
		if ( preg_match( '/^\[(' . self::TAG_NAME_PATTERN . ')\s*(.*?)\]$/', trim( $token ), $matches ) ) {
			$result['token']   = "[{$matches[1]}]"; // The tag part (e.g., "[mailpoet/subscriber-firstname]").
			$attributes_string = $matches[2]; // The attributes part (e.g., 'default="subscriber"').

			// Step 2: Extract attributes from the attribute string.
			// Match quoted values (double or single quotes separately to avoid mixing) and unquoted values.
			// Unquoted values can occur when esc_url() strips quotes from personalization tags.
			// For unquoted values with spaces, capture until the next key= pattern or closing bracket.
			// The negative lookahead (?!\w+=) is critical for preventing ReDoS:
			// it ensures the inner loop terminates as soon as the next key= pattern appears,
			// preventing excessive backtracking despite the nested quantifiers.
			if ( preg_match_all( '/(\w+)=(?:"([^"]*)"|\'([^\']*)\'|([^\s\]]+(?:\s+(?!\w+=)[^\s\]]+)*))/', $attributes_string, $attribute_matches, PREG_SET_ORDER ) ) {
				foreach ( $attribute_matches as $attribute ) {
					// $attribute[2] is double-quoted value, $attribute[3] is single-quoted value,
					// $attribute[4] is unquoted value (may contain spaces).
					// Use null coalescing as only one of these will be populated depending on which pattern matched.
					$double_quoted_value = $attribute[2] ?? '';
					$single_quoted_value = $attribute[3] ?? '';
					$unquoted_value      = $attribute[4] ?? '';

					if ( '' !== $double_quoted_value ) {
						$value = $double_quoted_value;
					} elseif ( '' !== $single_quoted_value ) {
						$value = $single_quoted_value;
					} else {
						$value = $unquoted_value;
					}
					// Tokens live in comments and attributes, so values can carry entities such as &#039; from esc_attr().
					$result['arguments'][ $attribute[1] ] = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
			}
		}

		return $result;
	}

	/**
	 * Replace the href attribute of the anchor tag with the personalized value.
	 * The replacement uses regular expression to match the shortcode and its attributes.
	 *
	 * @param string $content The content to replace the link href.
	 * @param string $token Personalization tag token.
	 * @param string $replacement The callback output to replace the link href.
	 * @return string
	 */
	private function replace_link_href( string $content, string $token, string $replacement ) {
		// Escape the shortcode name for safe regex usage and strip the brackets.
		$escaped_shortcode = preg_quote( substr( $token, 1, strlen( $token ) - 2 ), '/' );

		// Create a regex pattern dynamically.
		$pattern = '/\[' . $escaped_shortcode . self::TAG_ARGUMENTS_PATTERN . '\]/';

		// Escape `$` and `\` so they are inserted literally instead of being interpreted as backreferences.
		return trim( (string) preg_replace( $pattern, addcslashes( $replacement, '\\$' ), $content ) );
	}
}
