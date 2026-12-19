<?php
/**
 * SearchEngine class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchHighlights;
use Automattic\WooCommerce\Enums\SettingsSearchScope;
use Automattic\WooCommerce\Enums\SettingsSearchResultKind;

defined( 'ABSPATH' ) || exit;

/**
 * Matching, ranking and highlighting of settings search entries.
 *
 * It knows nothing about where the entries come from: it works on plain arrays.
 * Offsets in the returned highlights are UTF-16 code units unless asked otherwise, so that they can be used as they are in JavaScript.
 */
class SearchEngine {

	/**
	 * How much a match in each field is worth.
	 */
	private const WEIGHTS = array(
		'title'       => 10,
		'keywords'    => 6,
		'parent'      => 4,
		'description' => 4,
		'tip'         => 2,
		'crumb'       => 1.5,
	);

	/**
	 * How many characters of a query are used. The rest is ignored.
	 */
	public const MAX_QUERY_LENGTH = 200;

	/**
	 * Get the names of the supported search scopes.
	 *
	 * @since 11.6.0
	 *
	 * @return string[]
	 */
	public static function get_scopes(): array {
		return array_column( SettingsSearchScope::cases(), 'value' );
	}

	/**
	 * Get which kinds of entries and which of their fields a search scope looks at.
	 *
	 * @param SettingsSearchScope $scope The scope.
	 * @return array{kinds: SettingsSearchResultKind[]|null, fields: string[], crumb: bool} A null 'kinds' is all of them.
	 */
	private static function get_scope_rules( SettingsSearchScope $scope ): array {
		return match ( $scope ) {
			SettingsSearchScope::ALL         => array(
				'kinds'  => null,
				'fields' => array( 'title', 'keywords', 'parent', 'description', 'tip' ),
				'crumb'  => true,
			),
			SettingsSearchScope::TAB         => array(
				'kinds'  => array( SettingsSearchResultKind::TAB ),
				'fields' => array( 'title' ),
				'crumb'  => false,
			),
			SettingsSearchScope::SECTION     => array(
				'kinds'  => array( SettingsSearchResultKind::SECTION ),
				'fields' => array( 'title' ),
				'crumb'  => false,
			),
			SettingsSearchScope::GROUP       => array(
				'kinds'  => array( SettingsSearchResultKind::GROUP ),
				'fields' => array( 'title' ),
				'crumb'  => false,
			),
			SettingsSearchScope::TITLE       => array(
				'kinds'  => array( SettingsSearchResultKind::SETTING, SettingsSearchResultKind::ITEM, SettingsSearchResultKind::SUGGESTION ),
				'fields' => array( 'title', 'parent' ),
				'crumb'  => false,
			),
			SettingsSearchScope::DESCRIPTION => array(
				'kinds'  => array( SettingsSearchResultKind::SETTING, SettingsSearchResultKind::ITEM, SettingsSearchResultKind::SUGGESTION, SettingsSearchResultKind::GROUP ),
				'fields' => array( 'description', 'tip' ),
				'crumb'  => false,
			),
		};
	}

	/**
	 * Get the score multiplier of a kind of entry: a tab named like the query goes before a setting named like the query.
	 *
	 * @param string $kind The kind of an entry.
	 * @return float
	 */
	private static function get_kind_boost( string $kind ): float {
		return match ( SettingsSearchResultKind::tryFrom( $kind ) ) {
			SettingsSearchResultKind::TAB     => 1.5,
			SettingsSearchResultKind::SECTION => 1.3,
			SettingsSearchResultKind::GROUP   => 1.15,
			default                           => 1.0,
		};
	}

	/**
	 * Lower-case a text and remove its diacritics, keeping the number of characters unchanged.
	 *
	 * @since 11.6.0
	 *
	 * @param string $text The text to normalize.
	 * @return string
	 */
	public static function normalize( string $text ): string {
		if ( ! preg_match( '/[\x80-\xff]/', $text ) ) {
			return strtolower( $text );
		}

		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return strtolower( $text );
		}

		$out = '';
		foreach ( $chars as $char ) {
			if ( 1 === strlen( $char ) ) {
				$out .= strtolower( $char );
				continue;
			}
			$base = mb_strtolower( remove_accents( $char ), 'UTF-8' );
			// A character that expands or disappears is replaced by a single one, so offsets stay valid in the original text.
			$out .= 1 === mb_strlen( $base, 'UTF-8' ) ? $base : ( '' === $base ? ' ' : mb_substr( $base, 0, 1, 'UTF-8' ) );
		}

		return $out;
	}

	/**
	 * Split a query into terms. Text in double quotes is kept as one term.
	 *
	 * @since 11.6.0
	 *
	 * @param string $query The search query.
	 * @return array<int, array{text: string, phrase: bool, length: int}>
	 */
	public static function parse_query( string $query ): array {
		$terms = array();
		if ( ! preg_match_all( '/"([^"]+)"|(\S+)/u', $query, $matches, PREG_SET_ORDER ) ) {
			return $terms;
		}

		foreach ( $matches as $match ) {
			$is_phrase = '' !== ( $match[1] ?? '' );
			$text      = self::normalize( $is_phrase ? $match[1] : ( $match[2] ?? '' ) );
			$text      = (string) preg_replace( '/\s+/u', ' ', $text );
			$text      = (string) preg_replace( '/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $text );
			if ( '' !== $text ) {
				// Keyed so that a repeated term is only searched once.
				$terms[ ( $is_phrase ? 'p:' : 'w:' ) . $text ] = array(
					'text'   => $text,
					'phrase' => $is_phrase,
					'length' => mb_strlen( $text, 'UTF-8' ),
				);
			}
		}

		return array_values( $terms );
	}

	/**
	 * Search a list of entries.
	 *
	 * Every term must match. At least one term must match one of the entry's own fields; the others may match
	 * the names of its ancestors. Entries that needed their ancestors are only returned when no entry matches by itself.
	 *
	 * @since 11.6.0
	 *
	 * @param array  $entries Entries as built by SearchEntries::create().
	 * @param string $query   The search query. Only its first MAX_QUERY_LENGTH characters are used.
	 * @param array  $options 'scope' (a SettingsSearchScope, everything by default), 'fuzzy' (whether to accept words with a typo)
	 *                        and 'highlights' (a SettingsSearchHighlights, UTF-16 code units by default).
	 * @return array[] Sorted by relevance. Each item has 'entry', 'score', 'highlights' (ranges per field, empty when not asked for)
	 *                 and 'matched' (field names).
	 */
	public static function search( array $entries, string $query, array $options = array() ): array {
		$scope = self::get_scope_rules( ( $options['scope'] ?? null ) instanceof SettingsSearchScope ? $options['scope'] : SettingsSearchScope::ALL );
		$fuzzy = (bool) ( $options['fuzzy'] ?? false );
		$unit  = ( $options['highlights'] ?? null ) instanceof SettingsSearchHighlights ? $options['highlights'] : SettingsSearchHighlights::UTF16_CODE_UNITS;
		$query = mb_substr( $query, 0, self::MAX_QUERY_LENGTH, 'UTF-8' );
		$terms = self::parse_query( $query );
		if ( empty( $terms ) ) {
			return array();
		}

		$full_query = trim( (string) preg_replace( '/\s+/u', ' ', self::normalize( $query ) ) );
		$own        = array();
		$assisted   = array();
		$position   = 0;

		foreach ( $entries as $entry ) {
			++$position;
			if ( ! is_null( $scope['kinds'] ) && ! in_array( SettingsSearchResultKind::tryFrom( (string) $entry['kind'] ), $scope['kinds'], true ) ) {
				continue;
			}

			$result = self::match_entry( $entry, $terms, $scope, $fuzzy, $full_query, $unit );
			if ( is_null( $result ) ) {
				continue;
			}

			$result['position'] = $position;
			if ( $result['assisted'] ) {
				$assisted[] = $result;
			} else {
				$own[] = $result;
			}
		}

		$results = empty( $own ) ? $assisted : $own;

		usort(
			$results,
			function ( array $a, array $b ): int {
				return ( $b['score'] <=> $a['score'] ) ? ( $b['score'] <=> $a['score'] ) : ( $a['position'] <=> $b['position'] );
			}
		);

		return array_map(
			function ( array $result ): array {
				unset( $result['position'], $result['assisted'] );
				return $result;
			},
			$results
		);
	}

	/**
	 * Wrap the highlighted ranges of a plain text with the given tags.
	 *
	 * @since 11.6.0
	 *
	 * @param string $text   The plain text.
	 * @param array  $ranges Ranges as returned by search(): pairs of start and length in UTF-16 code units.
	 * @param string $pre    What to put before each range.
	 * @param string $post   What to put after each range.
	 * @return string
	 */
	public static function format( string $text, array $ranges, string $pre, string $post ): string {
		if ( empty( $ranges ) ) {
			return esc_html( $text );
		}

		$is_ascii = ! preg_match( '/[\x80-\xff]/', $text );
		$units    = $is_ascii ? $text : (string) mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' );
		$width    = $is_ascii ? 1 : 2;
		$slice    = function ( int $start, ?int $length = null ) use ( $units, $width, $is_ascii ): string {
			$piece = is_null( $length ) ? substr( $units, $start * $width ) : substr( $units, $start * $width, $length * $width );
			return $is_ascii ? $piece : (string) mb_convert_encoding( $piece, 'UTF-8', 'UTF-16LE' );
		};

		$out = '';
		$pos = 0;
		foreach ( $ranges as $range ) {
			list( $start, $length ) = $range;
			$out                   .= esc_html( $slice( $pos, $start - $pos ) ) . $pre . esc_html( $slice( $start, $length ) ) . $post;
			$pos                    = $start + $length;
		}

		return $out . esc_html( $slice( $pos ) );
	}

	/**
	 * Match one entry against all the terms.
	 *
	 * @param array                    $entry      The entry.
	 * @param array                    $terms      Terms from parse_query().
	 * @param array                    $scope      Rules from get_scope_rules().
	 * @param bool                     $fuzzy      Whether to accept words with a typo.
	 * @param string                   $full_query The whole normalized query, for the title bonuses.
	 * @param SettingsSearchHighlights $unit The unit of the offsets of the highlights.
	 * @return array|null Null when the entry doesn't match.
	 */
	private static function match_entry( array $entry, array $terms, array $scope, bool $fuzzy, string $full_query, SettingsSearchHighlights $unit ): ?array {
		$fields = array();
		foreach ( $scope['fields'] as $name ) {
			$text = 'keywords' === $name ? implode( ' , ', $entry['keywords'] ?? array() ) : (string) ( $entry[ $name ] ?? '' );
			if ( '' !== $text ) {
				$fields[ $name ] = self::prepare_field( $text );
			}
		}

		$crumb      = null;
		$score      = 0.0;
		$own_hits   = 0;
		$used_crumb = false;
		$highlights = array();

		foreach ( $terms as $term ) {
			$term_score = 0.0;
			foreach ( $fields as $name => $field ) {
				$match = self::match_term( $field, $term, $fuzzy );
				if ( $match['score'] > 0 ) {
					$term_score          = max( $term_score, $match['score'] * self::WEIGHTS[ $name ] );
					$highlights[ $name ] = array_merge( $highlights[ $name ] ?? array(), $match['ranges'] );
				}
			}

			if ( $term_score > 0 ) {
				++$own_hits;
			} elseif ( $scope['crumb'] ) {
				$crumb = $crumb ?? self::prepare_field( implode( ' › ', array_column( array_slice( $entry['breadcrumb'] ?? array(), 0, -1 ), 'label' ) ) );
				$match = self::match_term( $crumb, $term, false );
				if ( $match['score'] > 0 ) {
					$term_score = $match['score'] * self::WEIGHTS['crumb'];
					$used_crumb = true;
				}
			}

			if ( $term_score <= 0 ) {
				return null;
			}
			$score += $term_score;
		}

		if ( 0 === $own_hits ) {
			return null;
		}

		if ( isset( $fields['title'] ) ) {
			$title = $fields['title']['text'];
			if ( $title === $full_query ) {
				$score += 50;
			} elseif ( str_starts_with( $title, $full_query ) ) {
				$score += 15;
			} elseif ( count( $terms ) > 1 && str_contains( $title, $full_query ) ) {
				$score += 10;
			}
		}
		$score *= self::get_kind_boost( (string) $entry['kind'] );

		$matched = array_merge( array_keys( $highlights ), $used_crumb ? array( 'crumb' ) : array() );
		if ( SettingsSearchHighlights::NONE === $unit ) {
			$highlights = array();
		}
		foreach ( $highlights as $name => $ranges ) {
			$highlights[ $name ] = self::convert_ranges( $fields[ $name ], self::merge_ranges( $ranges ), $unit );
		}

		return array(
			'entry'      => $entry,
			'score'      => $score,
			'highlights' => $highlights,
			'matched'    => $matched,
			'assisted'   => $used_crumb,
		);
	}

	/**
	 * Normalize a text and locate its words, as byte offsets in the normalized text.
	 *
	 * @param string $text The text of a field.
	 * @return array{text: string, ascii: bool, words: array, starts: array<int, bool>, ends: array<int, bool>}
	 */
	private static function prepare_field( string $text ): array {
		$normalized = self::normalize( $text );
		$field      = array(
			'text'   => $normalized,
			'ascii'  => ! preg_match( '/[\x80-\xff]/', $normalized ),
			'words'  => array(),
			'starts' => array(),
			'ends'   => array(),
		);

		if ( preg_match_all( '/[\p{L}\p{N}_]+/u', $normalized, $matches, PREG_OFFSET_CAPTURE ) ) {
			$field['words'] = $matches[0];
			foreach ( $matches[0] as $word ) {
				$field['starts'][ $word[1] ]                    = true;
				$field['ends'][ $word[1] + strlen( $word[0] ) ] = true;
			}
		}

		return $field;
	}

	/**
	 * Find a term in a prepared field.
	 *
	 * The score is 3 for a whole word, 2 for the start of a word, 1.5 when the term is a slightly longer
	 * form of a word ("taxes" finds "tax") and 0.6 for a word with a typo. Matches inside a word don't count.
	 *
	 * @param array $field Field from prepare_field().
	 * @param array $term  Term from parse_query().
	 * @param bool  $fuzzy Whether to accept words with a typo.
	 * @return array{score: float, ranges: array} Ranges are pairs of byte offset and byte length.
	 */
	private static function match_term( array $field, array $term, bool $fuzzy ): array {
		$ranges = array();
		$best   = 0.0;
		$needle = $term['text'];
		$length = strlen( $needle );
		$from   = 0;

		while ( true ) {
			$at = strpos( $field['text'], $needle, $from );
			if ( false === $at ) {
				break;
			}
			if ( isset( $field['starts'][ $at ] ) ) {
				$ranges[] = array( $at, $length );
				$best     = max( $best, isset( $field['ends'][ $at + $length ] ) ? 3.0 : 2.0 );
				$from     = $at + $length;
			} else {
				// A match that starts inside a word can overlap one that starts a word.
				$from = $at + 1;
			}
		}

		if ( $best > 0 || $term['phrase'] || $term['length'] < 4 ) {
			return array(
				'score'  => $best,
				'ranges' => $ranges,
			);
		}

		// Stemming without a dictionary, so it works in any language.
		foreach ( $field['words'] as $word ) {
			$word_length = $field['ascii'] ? strlen( $word[0] ) : mb_strlen( $word[0], 'UTF-8' );
			if ( $word_length >= 3 && $term['length'] - $word_length <= 2 && str_starts_with( $needle, $word[0] ) ) {
				$ranges[] = array( $word[1], strlen( $word[0] ) );
				$best     = 1.5;
			}
		}

		if ( $best <= 0 && $fuzzy ) {
			$max_distance = $term['length'] >= 8 ? 2 : 1;
			$term_chars   = self::split_chars( $needle );
			foreach ( $field['words'] as $word ) {
				$word_chars = self::split_chars( $word[0] );
				if ( ( $word_chars[0] ?? '' ) === $term_chars[0] && self::is_within_edit_distance( $term_chars, $word_chars, $max_distance ) ) {
					$ranges[] = array( $word[1], strlen( $word[0] ) );
					$best     = 0.6;
				}
			}
		}

		return array(
			'score'  => $best,
			'ranges' => $ranges,
		);
	}

	/**
	 * Split a string into its characters.
	 *
	 * @param string $text The string.
	 * @return string[]
	 */
	private static function split_chars( string $text ): array {
		$chars = preg_match( '/[\x80-\xff]/', $text ) ? preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ) : str_split( $text );
		return is_array( $chars ) ? $chars : str_split( $text );
	}

	/**
	 * Check if two words are at most a given number of single-character edits apart.
	 *
	 * @param string[] $a   Characters of the first word.
	 * @param string[] $b   Characters of the second word.
	 * @param int      $max The maximum distance.
	 * @return bool
	 */
	private static function is_within_edit_distance( array $a, array $b, int $max ): bool {
		$a_length = count( $a );
		$b_length = count( $b );
		if ( abs( $a_length - $b_length ) > $max ) {
			return false;
		}

		$previous = range( 0, $b_length );
		for ( $i = 1; $i <= $a_length; $i++ ) {
			$current = array( $i );
			$row_min = $i;
			for ( $j = 1; $j <= $b_length; $j++ ) {
				$current[ $j ] = min( $previous[ $j ] + 1, $current[ $j - 1 ] + 1, $previous[ $j - 1 ] + ( $a[ $i - 1 ] === $b[ $j - 1 ] ? 0 : 1 ) );
				$row_min       = min( $row_min, $current[ $j ] );
			}
			if ( $row_min > $max ) {
				return false;
			}
			$previous = $current;
		}

		return $previous[ $b_length ] <= $max;
	}

	/**
	 * Sort ranges and join the ones that overlap.
	 *
	 * @param array $ranges Pairs of start and length.
	 * @return array
	 */
	private static function merge_ranges( array $ranges ): array {
		usort(
			$ranges,
			function ( array $a, array $b ): int {
				return $a[0] <=> $b[0];
			}
		);

		$merged = array();
		foreach ( $ranges as $range ) {
			$last = count( $merged ) - 1;
			if ( $last >= 0 && $range[0] <= $merged[ $last ][0] + $merged[ $last ][1] ) {
				$merged[ $last ][1] = max( $merged[ $last ][1], $range[0] + $range[1] - $merged[ $last ][0] );
			} else {
				$merged[] = $range;
			}
		}

		return $merged;
	}

	/**
	 * Convert byte ranges in a normalized text to ranges in UTF-16 code units or in characters.
	 *
	 * The normalized text has the same characters count as the original, so the result is valid for the original too.
	 *
	 * @param array                    $field  Field from prepare_field().
	 * @param array                    $ranges Pairs of byte offset and byte length.
	 * @param SettingsSearchHighlights $unit   The unit to convert to.
	 * @return array
	 */
	private static function convert_ranges( array $field, array $ranges, SettingsSearchHighlights $unit ): array {
		if ( $field['ascii'] ) {
			return $ranges;
		}

		$units = function ( int $bytes ) use ( $field, $unit ): int {
			$text = substr( $field['text'], 0, $bytes );
			return SettingsSearchHighlights::CHARACTERS === $unit ? mb_strlen( $text, 'UTF-8' ) : (int) ( strlen( (string) mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' ) ) / 2 );
		};

		return array_map(
			function ( array $range ) use ( $units ): array {
				$start = $units( $range[0] );
				return array( $start, $units( $range[0] + $range[1] ) - $start );
			},
			$ranges
		);
	}
}
