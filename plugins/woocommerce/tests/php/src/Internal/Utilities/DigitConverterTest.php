<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Utilities;

use Automattic\WooCommerce\Internal\Utilities\DigitConverter;
use WC_Unit_Test_Case;

/**
 * Tests for the DigitConverter class.
 */
class DigitConverterTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Should convert digits of other writing systems and leave the rest unchanged.
	 * @testWith ["1234.5", "1234.5"]
	 *           ["٠١٢٣٤٥٦٧٨٩", "0123456789"]
	 *           ["۰۱۲۳۴۵۶۷۸۹", "0123456789"]
	 *           ["०१२३४५६७८९", "0123456789"]
	 *           ["০১২৩৪৫৬৭৮৯", "0123456789"]
	 *           ["੦੧੨੩੪੫੬੭੮੯", "0123456789"]
	 *           ["૦૧૨૩૪૫૬૭૮૯", "0123456789"]
	 *           ["୦୧୨୩୪୫୬୭୮୯", "0123456789"]
	 *           ["௦௧௨௩௪௫௬௭௮௯", "0123456789"]
	 *           ["౦౧౨౩౪౫౬౭౮౯", "0123456789"]
	 *           ["೦೧೨೩೪೫೬೭೮೯", "0123456789"]
	 *           ["൦൧൨൩൪൫൬൭൮൯", "0123456789"]
	 *           ["๐๑๒๓๔๕๖๗๘๙", "0123456789"]
	 *           ["໐໑໒໓໔໕໖໗໘໙", "0123456789"]
	 *           ["༠༡༢༣༤༥༦༧༨༩", "0123456789"]
	 *           ["၀၁၂၃၄၅၆၇၈၉", "0123456789"]
	 *           ["០១២៣៤៥៦៧៨៩", "0123456789"]
	 *           ["０１２３４５６７８９", "0123456789"]
	 *           ["€ ۱2३ ½ é", "€ 123 ½ é"]
	 *           ["", ""]
	 *
	 * @param string $text     Text to convert.
	 * @param string $expected Expected text.
	 */
	public function test_to_ascii_converts_digits( string $text, string $expected ): void {
		$this->assertSame( $expected, DigitConverter::to_ascii( $text ) );
	}
}
