<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchHighlights;
use Automattic\WooCommerce\Enums\SettingsSearchScope;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchEngine;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchEntries;
use WC_Unit_Test_Case;

/**
 * Tests for the SearchEngine class.
 */
class SearchEngineTest extends WC_Unit_Test_Case {

	/**
	 * Build an entry whose breadcrumb is made of the given ancestors and its own title.
	 *
	 * @param string   $kind      The kind of entry.
	 * @param string   $title     The title.
	 * @param string[] $ancestors Labels of the ancestors, from the tab down.
	 * @param array    $extra     Other entry keys.
	 * @return array
	 */
	private function entry( string $kind, string $title, array $ancestors = array(), array $extra = array() ): array {
		$breadcrumb = array();
		foreach ( array_merge( $ancestors, array( $title ) ) as $label ) {
			$breadcrumb[] = array(
				'label' => $label,
				'url'   => '#',
			);
		}

		return SearchEntries::create(
			array_merge(
				array(
					'kind'       => $kind,
					'id'         => sanitize_title( implode( '-', $ancestors ) . '-' . $title ),
					'title'      => $title,
					'breadcrumb' => $breadcrumb,
				),
				$extra
			)
		);
	}

	/**
	 * Get the titles of the results of a search.
	 *
	 * @param array  $entries The entries to search.
	 * @param string $query   The query.
	 * @param array  $options Search options.
	 * @return string[]
	 */
	private function search_titles( array $entries, string $query, array $options = array() ): array {
		return array_column( array_column( SearchEngine::search( $entries, $query, $options ), 'entry' ), 'title' );
	}

	/**
	 * @testdox Should match terms only where a word starts.
	 */
	public function test_matches_only_at_word_start(): void {
		$entries = array(
			$this->entry( 'setting', 'Private link' ),
			$this->entry( 'setting', 'VAT number' ),
			$this->entry( 'setting', 'Vatican delivery' ),
		);

		$this->assertSame( array( 'VAT number', 'Vatican delivery' ), $this->search_titles( $entries, 'vat' ), 'A whole word goes first, a word start second, and a match inside a word is ignored' );
	}

	/**
	 * @testdox Should require every term, letting some of them match the ancestors when nothing matches by itself.
	 */
	public function test_terms_can_be_spread_over_the_breadcrumb(): void {
		$entries = array(
			$this->entry( 'tab', 'Emails' ),
			$this->entry( 'setting', 'Subject', array( 'Emails', 'New order' ) ),
			$this->entry( 'setting', 'Subject', array( 'Products', 'Stock alert' ) ),
		);

		$results = SearchEngine::search( $entries, 'email subject' );

		$this->assertCount( 1, $results, 'Only the subject under Emails has both terms' );
		$this->assertSame( array( 'Emails', 'New order', 'Subject' ), array_column( $results[0]['entry']['breadcrumb'], 'label' ) );
		$this->assertContains( 'crumb', $results[0]['matched'] );
	}

	/**
	 * @testdox Should not return what is under a tab when the tab itself matches.
	 */
	public function test_ancestor_matches_alone_do_not_count(): void {
		$entries = array(
			$this->entry( 'tab', 'Advanced' ),
			$this->entry( 'section', 'Page setup', array( 'Advanced' ) ),
			$this->entry( 'setting', 'Cart page', array( 'Advanced', 'Page setup' ) ),
		);

		$this->assertSame( array( 'Advanced' ), $this->search_titles( $entries, 'advanced' ) );
		$this->assertSame( array( 'Page setup' ), $this->search_titles( $entries, 'page setup' ), 'Results that need their ancestors are dropped when another one matches by itself' );
	}

	/**
	 * @testdox Should rank a title match above a description match, and a tab above a setting with the same name.
	 */
	public function test_ranking(): void {
		$entries = array(
			$this->entry( 'setting', 'Calculations', array(), array( 'description' => 'Enable the shipping calculator' ) ),
			$this->entry( 'setting', 'Shipping' ),
			$this->entry( 'tab', 'Shipping' ),
		);

		$results = SearchEngine::search( $entries, 'shipping' );

		$this->assertSame( array( 'tab', 'setting', 'setting' ), array_column( array_column( $results, 'entry' ), 'kind' ) );
		$this->assertSame( 'Calculations', $results[2]['entry']['title'] );
	}

	/**
	 * @testdox Should find a word from a slightly longer form of it, and a word with a typo only when asked to.
	 */
	public function test_stemming_and_typos(): void {
		$entries = array(
			$this->entry( 'tab', 'Tax' ),
			$this->entry( 'setting', 'Currency' ),
		);

		$this->assertSame( array( 'Tax' ), $this->search_titles( $entries, 'taxes' ) );
		$this->assertSame( array(), $this->search_titles( $entries, 'curency' ) );
		$this->assertSame( array( 'Currency' ), $this->search_titles( $entries, 'curency', array( 'fuzzy' => true ) ) );
	}

	/**
	 * @testdox Should search keywords, and quoted text as a phrase.
	 */
	public function test_keywords_and_phrases(): void {
		$entries = array(
			$this->entry( 'setting', 'Enable taxes', array(), array( 'keywords' => array( 'VAT', 'sales tax' ) ) ),
			$this->entry( 'setting', 'Sales reports', array(), array( 'description' => 'Tax totals of your sales' ) ),
		);

		$this->assertSame( array( 'Enable taxes' ), $this->search_titles( $entries, 'vat' ) );
		$this->assertSame( array( 'Enable taxes' ), $this->search_titles( $entries, '"sales tax"' ) );
		$this->assertCount( 2, SearchEngine::search( $entries, 'sales tax' ) );
	}

	/**
	 * @testdox Should restrict kinds and fields according to the scope.
	 *
	 * @testWith ["tab", ["Shipping"]]
	 *           ["section", ["Shipping zones"]]
	 *           ["title", ["Shipping destination"]]
	 *           ["description", ["Calculations"]]
	 *
	 * @param string   $scope    The scope.
	 * @param string[] $expected The expected titles.
	 */
	public function test_scopes( string $scope, array $expected ): void {
		$entries = array(
			$this->entry( 'tab', 'Shipping' ),
			$this->entry( 'section', 'Shipping zones', array( 'Shipping' ) ),
			$this->entry( 'setting', 'Shipping destination', array( 'Shipping' ) ),
			$this->entry( 'setting', 'Calculations', array( 'Shipping' ), array( 'description' => 'Enable the shipping calculator' ) ),
		);

		$this->assertSame( $expected, $this->search_titles( $entries, 'shipping', array( 'scope' => SettingsSearchScope::from( $scope ) ) ) );
	}

	/**
	 * @testdox Should return highlight ranges that are valid in the original text, in UTF-16 code units.
	 */
	public function test_highlights(): void {
		$entries = array(
			$this->entry( 'setting', '😀 Dirección de envío', array(), array( 'description' => 'Envío a la dirección del cliente' ) ),
		);

		$results = SearchEngine::search( $entries, 'direccion envio' );

		$this->assertSame(
			array(
				'title'       => array( array( 3, 9 ), array( 16, 5 ) ),
				'description' => array( array( 0, 5 ), array( 11, 9 ) ),
			),
			$results[0]['highlights'],
			'The emoji counts as two units, and accents do not prevent the match'
		);
		$this->assertSame(
			'😀 [Dirección] de [envío]',
			SearchEngine::format( $results[0]['entry']['title'], $results[0]['highlights']['title'], '[', ']' )
		);
	}

	/**
	 * @testdox Should return the highlight ranges in characters when asked to.
	 */
	public function test_highlights_in_characters(): void {
		$entries = array( $this->entry( 'setting', '😀 Dirección de envío' ) );

		$results = SearchEngine::search( $entries, 'direccion envio', array( 'highlights' => SettingsSearchHighlights::CHARACTERS ) );
		$ranges  = $results[0]['highlights']['title'];

		$this->assertSame( array( array( 2, 9 ), array( 15, 5 ) ), $ranges, 'The emoji counts as one character' );
		$this->assertSame( 'Dirección', mb_substr( '😀 Dirección de envío', $ranges[0][0], $ranges[0][1] ) );
		$this->assertSame( 'envío', mb_substr( '😀 Dirección de envío', $ranges[1][0], $ranges[1][1] ) );
	}

	/**
	 * @testdox Should return no highlight ranges when asked not to, and still tell which fields matched.
	 */
	public function test_no_highlights(): void {
		$entries = array( $this->entry( 'setting', 'Dirección de envío' ) );

		$results = SearchEngine::search( $entries, 'direccion', array( 'highlights' => SettingsSearchHighlights::NONE ) );

		$this->assertSame( array(), $results[0]['highlights'] );
		$this->assertSame( array( 'title' ), $results[0]['matched'] );
	}

	/**
	 * @testdox Should escape the text but not the tags when formatting.
	 */
	public function test_format_escapes_text(): void {
		$this->assertSame(
			'a &lt; <mark>b</mark> &amp; c',
			SearchEngine::format( 'a < b & c', array( array( 4, 1 ) ), '<mark>', '</mark>' )
		);
		$this->assertSame( 'a &lt; b', SearchEngine::format( 'a < b', array(), '<mark>', '</mark>' ), 'A text without matches is escaped too' );
	}

	/**
	 * @testdox Should return nothing for a query without letters or digits.
	 *
	 * @testWith [""]
	 *           ["   "]
	 *           ["--- !!"]
	 *
	 * @param string $query The query.
	 */
	public function test_empty_queries( string $query ): void {
		$this->assertSame( array(), SearchEngine::search( array( $this->entry( 'tab', 'General' ) ), $query ) );
	}

	/**
	 * @testdox Should search a repeated term only once, keeping a word and the same word in quotes apart.
	 */
	public function test_repeated_terms(): void {
		$this->assertSame(
			array( 'tax', 'rate', 'tax' ),
			array_column( SearchEngine::parse_query( 'tax TAX rate "tax" tax' ), 'text' )
		);

		$entries = array( $this->entry( 'setting', 'Tax rate' ) );
		$this->assertSame(
			SearchEngine::search( $entries, 'tax' )[0]['highlights'],
			SearchEngine::search( $entries, 'tax tax tax' )[0]['highlights']
		);
	}

	/**
	 * @testdox Should ignore what comes after the maximum length of a query.
	 */
	public function test_long_queries(): void {
		$entries = array( $this->entry( 'setting', 'Tax rate' ) );
		$padding = str_repeat( ' ', SearchEngine::MAX_QUERY_LENGTH - 3 );

		$this->assertSame( array( 'Tax rate' ), $this->search_titles( $entries, 'tax' . $padding . 'hoverboard' ) );
		$this->assertSame( array(), $this->search_titles( $entries, 'tax hoverboard' ) );
	}

	/**
	 * @testdox Should find a phrase that starts a word right after the same text inside another word.
	 */
	public function test_phrase_after_a_match_inside_a_word(): void {
		$entries = array( $this->entry( 'setting', 'Pretax tax tax' ) );

		$this->assertSame( array( 'Pretax tax tax' ), $this->search_titles( $entries, '"tax tax"' ) );
	}
}
