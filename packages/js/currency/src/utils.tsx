/**
 * External dependencies
 */
import { createElement } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { sprintf } from '@wordpress/i18n';
import { NumberConfig, numberFormat, parseNumber } from '@woocommerce/number';
import deprecated from '@wordpress/deprecated';

/**
 * @typedef {import('@woocommerce/number').NumberConfig} NumberConfig
 */
/**
 * @typedef {Object} CurrencyProps
 * @property {string} code           Currency ISO code.
 * @property {string} symbol         Symbol, can be multi-character. Should be in plain text, w/o HTML markup. HTML entities will be decoded.
 * @property {string} symbolPosition Where the symbol should be relative to the amount. One of `'left' | 'right' | 'left_space | 'right_space'`.
 * @typedef {NumberConfig & CurrencyProps} CurrencyConfig
 */

export type SymbolPosition = 'left' | 'right' | 'left_space' | 'right_space';

export type CurrencyProps = {
	code: string;
	symbol: string;
	symbolPosition: SymbolPosition;
	priceFormat?: string;
};

export type CurrencyConfig = Partial< NumberConfig & CurrencyProps >;

export type Currency = {
	code: string;
	symbol: string;
	symbolPosition: string;
	decimalSeparator: string;
	priceFormat: string;
	thousandSeparator: string;
	precision: number;
};

export type CountryInfo = {
	// https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/i18n/locale-info.php#L15-L28
	currency_code: string;
	currency_pos: SymbolPosition;
	thousand_sep: string;
	decimal_sep: string;
	num_decimals: number;
	weight_unit: string;
	dimension_unit: string;
	direction: string;
	default_locale: string;
	name: string;
	singular: string;
	plural: string;
	short_symbol: string;
	locales: string[];
};

/**
 *
 * @param {CurrencyConfig} currencySetting
 * @return {Object} currency object
 */
const CurrencyFactoryBase = function ( currencySetting?: CurrencyConfig ) {
	let currency: Currency;

	function stripTags( str: string ) {
		// sanitize Polyfill - see https://github.com/WordPress/WordPress/blob/master/wp-includes/js/wp-sanitize.js
		const strippedStr = str
			.replace( /<!--[\s\S]*?(-->|$)/g, '' )
			.replace( /<(script|style)[^>]*>[\s\S]*?(<\/\1>|$)/gi, '' )
			.replace( /<\/?[a-z][\s\S]*?(>|$)/gi, '' );

		if ( strippedStr !== str ) {
			return stripTags( strippedStr );
		}

		return strippedStr;
	}

	/**
	 * Get the default price format from a currency.
	 *
	 * @param {CurrencyConfig} config Currency configuration.
	 * @return {string} Price format.
	 */
	function getPriceFormat( config: CurrencyConfig ) {
		if ( config.priceFormat ) {
			return stripTags( config.priceFormat.toString() );
		}

		switch ( config.symbolPosition ) {
			case 'left':
				return '%1$s%2$s';
			case 'right':
				return '%2$s%1$s';
			case 'left_space':
				return '%1$s %2$s';
			case 'right_space':
				return '%2$s %1$s';
		}

		return '%1$s%2$s';
	}

	function setCurrency( setting?: CurrencyConfig ) {
		const defaultCurrency = {
			code: 'USD',
			symbol: '$',
			symbolPosition: 'left' as const,
			thousandSeparator: ',',
			decimalSeparator: '.',
			precision: 2,
		};
		const config = { ...defaultCurrency, ...setting };

		let precision = config.precision;
		if ( precision === null ) {
			// eslint-disable-next-line no-console
			console.warn( 'Currency precision is null' );
			// eslint-enable-next-line no-console

			precision = NaN;
		} else if ( typeof precision === 'string' ) {
			precision = parseInt( precision, 10 );
		}

		currency = {
			code: config.code.toString(),
			symbol: decodeEntities( config.symbol.toString() ),
			symbolPosition: config.symbolPosition.toString(),
			decimalSeparator: config.decimalSeparator.toString(),
			priceFormat: getPriceFormat( config ),
			thousandSeparator: config.thousandSeparator.toString(),
			precision,
		};
	}

	/**
	 * Formats money value.
	 *
	 * @param {number|string} number          number to format
	 * @param {boolean}       [useCode=false] Set to `true` to use the currency code instead of the symbol.
	 * @return {?string} A formatted string.
	 */
	function formatAmount( number: number | string, useCode = false ) {
		const formattedNumber = numberFormat( currency, number );

		if ( formattedNumber === '' ) {
			return formattedNumber;
		}

		const { priceFormat, symbol, code } = currency;

		// Like wc_price(), put the minus sign in front of the whole formatted
		// amount (-$10.00), not between the currency symbol and the number.
		const isNegative = formattedNumber.charAt( 0 ) === '-';
		const digits = isNegative
			? formattedNumber.slice( 1 )
			: formattedNumber;

		// @ts-expect-error priceFormat is dynamic, but is expected to include placeholders for the currency and amount.
		const amount = sprintf( priceFormat, useCode ? code : symbol, digits );

		return isNegative ? `-${ amount }` : amount;
	}

	/**
	 * Formats money value.
	 *
	 * @deprecated
	 * @param {number|string} number number to format
	 * @return {?string} A formatted string.
	 */
	function formatCurrency( number: number | string ) {
		deprecated( 'Currency().formatCurrency', {
			version: '5.0.0',
			alternative: 'Currency().formatAmount',
			plugin: 'WooCommerce',
			hint: '`formatAmount` accepts the same arguments as formatCurrency',
		} );
		return formatAmount( number );
	}

	/**
	 * Get formatted data for a country from supplied locale and symbol info.
	 *
	 * @param {string} countryCode     Country code.
	 * @param {Object} localeInfo      Locale info by country code.
	 * @param {Object} currencySymbols Currency symbols by symbol code. HTML entities will be decoded.
	 * @return {CurrencyConfig | {}} Formatted currency data for country.
	 */
	function getDataForCountry(
		countryCode: string,
		localeInfo: Record< string, CountryInfo | undefined > = {},
		currencySymbols: Record< string, string | undefined > = {}
	): CurrencyConfig | Record< string, never > {
		const countryInfo = localeInfo[ countryCode ];
		if ( ! countryInfo ) {
			return {};
		}

		const symbol = currencySymbols[ countryInfo.currency_code ];
		if ( ! symbol ) {
			return {};
		}

		return {
			code: countryInfo.currency_code,
			symbol: decodeEntities( symbol ),
			symbolPosition: countryInfo.currency_pos,
			thousandSeparator: countryInfo.thousand_sep,
			decimalSeparator: countryInfo.decimal_sep,
			precision: countryInfo.num_decimals,
		};
	}

	setCurrency( currencySetting );

	/**
	 * Format decimal values with the display formatter, without separators.
	 * Locutus can return a non-numeric string when its exponent shift produces
	 * scientific notation, so retain the previous result in those cases.
	 */
	function formatDecimalValue( number: number, precision: number ) {
		if (
			! Number.isInteger( precision ) ||
			precision < 0 ||
			precision > 100 ||
			! Number.isFinite( number ) ||
			Math.abs( number ) >= 1e21
		) {
			return undefined;
		}
		const formatted = numberFormat(
			{ precision, decimalSeparator: '.', thousandSeparator: '' },
			number
		);
		return Number.isFinite( Number( formatted ) ) ? formatted : undefined;
	}

	return {
		getCurrencyConfig: () => {
			return { ...currency };
		},
		getDataForCountry,
		setCurrency,
		formatAmount,
		formatCurrency,
		getPriceFormat,

		/**
		 * Get the rounded decimal value of a number at the precision used for the current currency.
		 * This is a work-around for fraction-cents, meant to be used like `wc_format_decimal`
		 *
		 * @param {number|string} number A floating point number (or integer), or string that converts to a number
		 * @return {number} The original number rounded to a decimal point
		 */
		formatDecimal( number: number | string ) {
			if ( typeof number !== 'number' ) {
				number = parseFloat( number );
			}
			if ( Number.isNaN( number ) ) {
				return 0;
			}
			const { precision } = currency;
			const formatted = formatDecimalValue( number, precision );
			if ( formatted !== undefined ) {
				return Number( formatted );
			}
			const exponent = Math.pow( 10, precision );
			return Math.round( number * exponent ) / exponent;
		},

		/**
		 * Get the string representation of a floating point number to the precision used by the current currency.
		 * This is different from `formatAmount` by not returning the currency symbol.
		 *
		 * @param {number|string} number A floating point number (or integer), or string that converts to a number
		 * @return {string}               The original number rounded to a decimal point
		 */
		formatDecimalString( number: number | string ) {
			if ( typeof number !== 'number' ) {
				number = parseFloat( number );
			}
			if ( Number.isNaN( number ) ) {
				return '';
			}
			const { precision } = currency;
			return (
				formatDecimalValue( number, precision ) ??
				number.toFixed( precision )
			);
		},

		/**
		 * Render a currency for display in a component.
		 *
		 * @param {number|string} number A floating point number (or integer), or string that converts to a number
		 * @return {Node|string} The number formatted as currency and rendered for display.
		 */
		render( number: number | string ) {
			if ( typeof number !== 'number' ) {
				number = parseFloat( number );
			}
			if ( number < 0 ) {
				return (
					<span className="is-negative">
						{ formatAmount( number ) }
					</span>
				);
			}
			return formatAmount( number );
		},
	};
};

export const CurrencyFactory = CurrencyFactoryBase;

/**
 * Returns currency data by country/region. Contains code, symbol, position, thousands separator, decimal separator, and precision.
 *
 * Dev Note: When adding new currencies below, the exchange rate array should also be updated in WooCommerce Admin's `business-details.js`.
 *
 * @deprecated
 * @return {Object} Currency data.
 */
export function getCurrencyData() {
	deprecated( 'getCurrencyData', {
		version: '3.1.0',
		alternative: 'CurrencyFactory.getDataForCountry',
		plugin: 'WooCommerce Admin',
		hint: 'Pass in the country, locale data, and symbol info to use getDataForCountry',
	} );

	// See https://github.com/woocommerce/woocommerce-admin/issues/3101.
	return {
		US: {
			code: 'USD',
			symbol: '$',
			symbolPosition: 'left',
			thousandSeparator: ',',
			decimalSeparator: '.',
			precision: 2,
		},
		EU: {
			code: 'EUR',
			symbol: '€',
			symbolPosition: 'left',
			thousandSeparator: '.',
			decimalSeparator: ',',
			precision: 2,
		},
		IN: {
			code: 'INR',
			symbol: '₹',
			symbolPosition: 'left',
			thousandSeparator: ',',
			decimalSeparator: '.',
			precision: 2,
		},
		GB: {
			code: 'GBP',
			symbol: '£',
			symbolPosition: 'left',
			thousandSeparator: ',',
			decimalSeparator: '.',
			precision: 2,
		},
		BR: {
			code: 'BRL',
			symbol: 'R$',
			symbolPosition: 'left',
			thousandSeparator: '.',
			decimalSeparator: ',',
			precision: 2,
		},
		VN: {
			code: 'VND',
			symbol: '₫',
			symbolPosition: 'right',
			thousandSeparator: '.',
			decimalSeparator: ',',
			precision: 1,
		},
		ID: {
			code: 'IDR',
			symbol: 'Rp',
			symbolPosition: 'left',
			thousandSeparator: '.',
			decimalSeparator: ',',
			precision: 0,
		},
		BD: {
			code: 'BDT',
			symbol: '৳',
			symbolPosition: 'left',
			thousandSeparator: ',',
			decimalSeparator: '.',
			precision: 0,
		},
		PK: {
			code: 'PKR',
			symbol: '₨',
			symbolPosition: 'left',
			thousandSeparator: ',',
			decimalSeparator: '.',
			precision: 2,
		},
		RU: {
			code: 'RUB',
			symbol: '₽',
			symbolPosition: 'right',
			thousandSeparator: ' ',
			decimalSeparator: ',',
			precision: 2,
		},
		TR: {
			code: 'TRY',
			symbol: '₺',
			symbolPosition: 'left',
			thousandSeparator: '.',
			decimalSeparator: ',',
			precision: 2,
		},
		MX: {
			code: 'MXN',
			symbol: '$',
			symbolPosition: 'left',
			thousandSeparator: ',',
			decimalSeparator: '.',
			precision: 2,
		},
		CA: {
			code: 'CAD',
			symbol: '$',
			symbolPosition: 'left',
			thousandSeparator: ',',
			decimalSeparator: '.',
			precision: 2,
		},
	};
}

/**
 * Escape special characters for user input in regex.
 *
 * @param {string} string
 * @return {string} string
 */
const escapeRegExp = ( string: string ) => {
	return string.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
};

/**
 * Localises a number or numeric string for display, adding the appropriate thousands and decimal separators.
 * For compatibility reasons, it returns the input if it's not a number or a string of numbers.
 */
export const localiseMonetaryValue = (
	config: NumberConfig,
	number: number | string | unknown
) => {
	if ( typeof number === 'number' ) {
		return numberFormat( config, number );
	}

	if ( typeof number === 'string' ) {
		const dot = escapeRegExp( config.decimalSeparator );
		const comma = escapeRegExp( config.thousandSeparator );

		// Regex to match strictly numbers with arbitrary thousands and decimal separators.
		// Example: /^\s*(\d+|\d{1,3}(?:,\d{3})*)(?:\.\d+)?\s*$/ for default config.
		const regex = new RegExp(
			`^\\s*(\\d+|\\d{1,3}(?:${ comma }\\d{3})*)(?:${ dot }\\d+)?\\s*$`
		);

		return number.replace( regex, ( n ) => {
			const parsed = parseNumber( config, n );
			return numberFormat( config, parsed );
		} );
	}

	return number;
};

export const unformatLocalisedMonetaryValue = (
	config: NumberConfig,
	inputNumber: number | string | unknown
) => {
	if ( ! inputNumber ) {
		throw new Error( 'Input value is undefined' );
	}

	if ( Number.isFinite( inputNumber ) ) {
		return inputNumber;
	}

	if ( typeof inputNumber !== 'string' ) {
		throw new Error( 'Input value is not a number or a numeric string' );
	}

	// Brackets signal a formula. Avoid unformatting these values.
	if ( inputNumber.includes( '[' ) && inputNumber.includes( ']' ) ) {
		throw new Error( 'Input value contains formula' );
	}

	// Check if the string contains any non-numeric characters except allowed separators and whitespace
	const allowedChars = new RegExp(
		`^\\s*[0-9${ escapeRegExp( config.thousandSeparator ) }${ escapeRegExp(
			config.decimalSeparator
		) }]+\\s*$`
	);

	if ( ! allowedChars.test( inputNumber ) ) {
		throw new Error(
			'Input value contains non-numeric characters and is not a formula'
		);
	}

	if (
		// check that there is only 1 decimal separator and it is not to the left of
		// the thousands separator if there is a thousands separator in the value
		inputNumber.split( config.decimalSeparator ).length > 2 ||
		( inputNumber.includes( config.thousandSeparator ) &&
			inputNumber.includes( config.decimalSeparator ) &&
			inputNumber.indexOf( config.decimalSeparator ) <=
				inputNumber.indexOf( config.thousandSeparator ) )
	) {
		throw new Error( 'Invalid decimal separator' );
	}

	const unformattedValue = inputNumber
		.replace(
			new RegExp( escapeRegExp( config.thousandSeparator ), 'g' ),
			''
		)
		.replace( config.decimalSeparator, '.' );

	return Number( unformattedValue );
};
