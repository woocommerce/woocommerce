<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Utilities;

/**
 * Converts decimal digits from other writing systems to 0-9.
 *
 * Many keyboards type digits other than 0-9, for example Arabic, Persian, Hindi or full-width digits.
 *
 * @since 11.6.0
 */
class DigitConverter {

	/**
	 * Convert decimal digits to 0-9. All other characters are left unchanged.
	 *
	 * @param string $text Text that may contain digits.
	 * @return string
	 */
	public static function to_ascii( string $text ): string {
		static $digits = null;

		// Digits are only converted when there is something other than ASCII, which is rarely the case.
		if ( ! preg_match( '/[\x80-\xFF]/', $text ) ) {
			return $text;
		}

		if ( null === $digits ) {
			$digits  = array();
			$scripts = array(
				'٠١٢٣٤٥٦٧٨٩', // Arabic.
				'۰۱۲۳۴۵۶۷۸۹', // Persian and Urdu.
				'०१२३४५६७८९', // Devanagari (Hindi, Marathi, Nepali).
				'০১২৩৪৫৬৭৮৯', // Bengali.
				'੦੧੨੩੪੫੬੭੮੯', // Gurmukhi (Punjabi).
				'૦૧૨૩૪૫૬૭૮૯', // Gujarati.
				'୦୧୨୩୪୫୬୭୮୯', // Odia.
				'௦௧௨௩௪௫௬௭௮௯', // Tamil.
				'౦౧౨౩౪౫౬౭౮౯', // Telugu.
				'೦೧೨೩೪೫೬೭೮೯', // Kannada.
				'൦൧൨൩൪൫൬൭൮൯', // Malayalam.
				'๐๑๒๓๔๕๖๗๘๙', // Thai.
				'໐໑໒໓໔໕໖໗໘໙', // Lao.
				'༠༡༢༣༤༥༦༧༨༩', // Tibetan.
				'၀၁၂၃၄၅၆၇၈၉', // Burmese.
				'០១២៣៤៥៦៧៨៩', // Khmer.
				'０１２３４５６７８９', // Full-width (Japanese, Chinese, Korean).
			);

			foreach ( $scripts as $script ) {
				foreach ( preg_split( '//u', $script, -1, PREG_SPLIT_NO_EMPTY ) as $value => $digit ) {
					$digits[ $digit ] = (string) $value;
				}
			}
		}

		return strtr( $text, $digits );
	}
}
