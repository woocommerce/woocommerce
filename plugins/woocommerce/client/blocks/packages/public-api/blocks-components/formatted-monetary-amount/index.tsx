/**
 * External dependencies
 */
import { NumericFormat } from 'react-number-format';
import type {
	NumberFormatValues,
	NumericFormatProps,
} from 'react-number-format';
import clsx from 'clsx';
import type { ReactElement, ReactNode } from 'react';
import type { Currency } from '@woocommerce/types';
import { SITE_CURRENCY } from '@woocommerce/settings';
import { isRTL } from '@wordpress/i18n';
import { decodeHtmlEntities } from '@woocommerce/utils';

/**
 * Internal dependencies
 */
import './style.scss';

export interface FormattedMonetaryAmountProps extends Omit<
	NumericFormatProps,
	'onValueChange' | 'displayType'
> {
	className?: string;
	displayType?: NumericFormatProps[ 'displayType' ] | undefined;
	allowNegative?: boolean;
	isAllowed?: ( formattedValue: NumberFormatValues ) => boolean;
	value: number | string; // Value of money amount.
	currency?: Currency | undefined; // Currency configuration object. Defaults to site currency.
	onValueChange?: ( unit: number ) => void; // Function to call when value changes.
	style?: React.CSSProperties | undefined;
	// Hands rendering to the caller, replacing the element structure this
	// component composes; a price rendered this way loses the currency symbol
	// isolation. Prefer wrapping the component over using this.
	renderText?: NonNullable< NumericFormatProps[ 'renderText' ] >;
}

/**
 * Splits a currency prefix or suffix into the symbol and the spacing around it,
 * which the position setting bakes into the same string: "left with space"
 * gives "€ ", "left" gives "€".
 *
 * The spacing is returned separately so it can be placed outside the isolating
 * element; inside an RTL isolate a trailing space is drawn on the wrong side of
 * the symbol.
 */
const splitCurrencySymbolAndSpacing = ( currencySymbol: string ) => {
	const symbol = currencySymbol.trim();
	const symbolStart = currencySymbol.indexOf( symbol );

	return {
		before: currencySymbol.slice( 0, symbolStart ),
		symbol,
		after: currencySymbol.slice( symbolStart + symbol.length ),
	};
};

// Characters a browser uses to pick the direction of `dir="auto"` text:
// letters, the two letter-like currency signs (Afghani, Rial) and the
// directional marks.
const STRONG_CHARACTER = /[\p{L}\u060B\u061C\u200E\u200F\uFDFC]/u;
const RTL_CHARACTER =
	/[\u0590-\u08FF\u200F\uFB1D-\uFDFF\uFE70-\uFEFF\u{10800}-\u{10FFF}\u{1E800}-\u{1EFFF}]/u;

/**
 * Whether the first strong character of the text is right-to-left, which is
 * how a `<bdi>` picks its direction. Mirrors the check in `wc_price()`.
 */
const readsFromRtl = ( text: string ): boolean => {
	const firstStrong = text.match( STRONG_CHARACTER );

	return !! firstStrong && RTL_CHARACTER.test( firstStrong[ 0 ] );
};

/**
 * Renders the currency symbol in its own element, mirroring the
 * `woocommerce-Price-currencySymbol` span `wc_price()` emits.
 *
 * `dir="auto"` keeps the symbol a self-contained run, so it cannot pull the
 * neighbouring digits into a right-to-left run and land on the wrong side of
 * the amount. A `<span dir="auto">` rather than a nested `<bdi>` to keep the
 * structure identical to the PHP-rendered price, which uses a span because it
 * has to survive `wp_kses_post()` (kses strips `bdi` but keeps `dir`).
 *
 * On a right-to-left page the symbol gets no `dir`: the `<bdi>` skips a child
 * that has one, and the symbol is what sets its direction.
 */
const renderIsolatedSymbol = (
	currencySymbol: string,
	isRtlPage: boolean
): ReactNode => {
	const { before, symbol, after } =
		splitCurrencySymbolAndSpacing( currencySymbol );

	// A symbol that is nothing but spacing has nothing to isolate.
	if ( ! symbol ) {
		return currencySymbol;
	}

	return (
		<>
			{ before }
			<span
				className="wc-block-components-formatted-money-amount__currency-symbol"
				dir={ isRtlPage ? undefined : 'auto' }
			>
				{ symbol }
			</span>
			{ after }
		</>
	);
};

/**
 * Maps the currency separators onto the props NumericFormat expects.
 */
const currencyToNumericFormatProps = ( currency: Currency ) => {
	const { thousandSeparator, decimalSeparator } = currency;
	// Decode HTML entities in separators
	const decodedThousandSeparator = decodeHtmlEntities( thousandSeparator );
	// NumericFormat throws when both separators are identical; an empty
	// decimal separator would collide with the thousand separator cleared
	// below, so fall back to '.'.
	const decodedDecimalSeparator =
		decodeHtmlEntities( decimalSeparator ) || '.';

	const hasDuplicateSeparator =
		decodedThousandSeparator === decodedDecimalSeparator;
	if ( hasDuplicateSeparator ) {
		// eslint-disable-next-line no-console
		console.warn(
			'Thousand separator and decimal separator are the same. This may cause formatting issues.'
		);
	}
	return {
		thousandSeparator: hasDuplicateSeparator
			? ''
			: decodedThousandSeparator,
		decimalSeparator: decodedDecimalSeparator,
		fixedDecimalScale: true,
		valueIsNumericString: true,
	};
};

/**
 * Builds the NumericFormat `renderText` callback that composes a price out of
 * elements, matching the structure `wc_price()` produces.
 *
 * NumericFormat renders nothing of its own once `renderText` is set, so the
 * props it would have applied to its span arrive as the second argument and are
 * spread here instead.
 */
const createStructuredPriceRenderer =
	( {
		prefix,
		suffix,
		getInputRef,
	}: {
		prefix: string;
		suffix: string;
		getInputRef?: NumericFormatProps[ 'getInputRef' ] | undefined;
	} ): NonNullable< NumericFormatProps[ 'renderText' ] > =>
	( formattedValue, spanProps ) => {
		// `wc_price()` puts the negative sign inside the `<bdi>`, ahead of the
		// symbol, so split it off the amount.
		const isNegative = formattedValue.startsWith( '-' );
		// On a right-to-left page a price whose first strong character is
		// right-to-left (an Arabic or Hebrew letter) reads right to left, as
		// in `wc_price()`. Any other price gets no direction.
		const isRtlPage = isRTL();
		const isRtlPrice = isRtlPage && readsFromRtl( prefix + suffix );

		return (
			<span
				dir={ isRtlPrice ? 'rtl' : undefined }
				{ ...( spanProps as React.HTMLAttributes< HTMLSpanElement > ) }
				ref={ getInputRef as React.Ref< HTMLSpanElement > }
			>
				<bdi>
					{ isNegative ? '-' : '' }
					{ renderIsolatedSymbol( prefix, isRtlPage ) }
					{ isNegative ? formattedValue.slice( 1 ) : formattedValue }
					{ renderIsolatedSymbol( suffix, isRtlPage ) }
				</bdi>
			</span>
		);
	};

/**
 * FormattedMonetaryAmount component.
 *
 * Takes a price and returns a formatted price using the NumericFormat component.
 *
 * More detailed docs on the additional props can be found here:https://s-yadav.github.io/react-number-format/docs/intro
 */
const FormattedMonetaryAmount = ( {
	className,
	value: rawValue,
	currency: rawCurrency = SITE_CURRENCY,
	onValueChange,
	displayType = 'text',
	...props
}: FormattedMonetaryAmountProps ): ReactElement | null => {
	// Merge currency configuration with site currency.
	const currency = {
		...SITE_CURRENCY,
		...rawCurrency,
	};

	// Convert values to int.
	const value =
		typeof rawValue === 'string' ? parseInt( rawValue, 10 ) : rawValue;

	if ( ! Number.isFinite( value ) ) {
		return null;
	}

	const priceValue = value / 10 ** currency.minorUnit;

	if ( ! Number.isFinite( priceValue ) ) {
		return null;
	}

	const classes = clsx(
		'wc-block-formatted-money-amount',
		'wc-block-components-formatted-money-amount',
		className
	);
	const decimalScale = props.decimalScale ?? currency?.minorUnit;
	const decodedPrefix = decodeHtmlEntities( currency.prefix );
	const decodedSuffix = decodeHtmlEntities( currency.suffix );

	// Compose the price as markup so it matches the structure `wc_price()`
	// produces everywhere else in the store. An input value cannot hold
	// elements, and a consumer-supplied renderText owns its output, so both keep
	// the plain string.
	const renderAsMarkup = displayType === 'text' && ! props.renderText;

	const numericFormatProps = {
		...props,
		...currencyToNumericFormatProps( currency ),
		prefix: renderAsMarkup ? '' : decodedPrefix,
		suffix: renderAsMarkup ? '' : decodedSuffix,
		decimalScale,
		value: undefined,
		currency: undefined,
		onValueChange: undefined,
	};

	if ( renderAsMarkup ) {
		numericFormatProps.renderText = createStructuredPriceRenderer( {
			prefix: decodedPrefix,
			suffix: decodedSuffix,
			getInputRef: props.getInputRef,
		} );
	}

	// Wrapper for NumericFormat onValueChange which handles subunit conversion.
	// Like v4, this also fires for `value` prop changes; kept deliberately so
	// the major bump does not change the callback's behaviour.
	const onValueChangeWrapper = onValueChange
		? ( values: NumberFormatValues ) => {
				const minorUnitValue = +values.value * 10 ** currency.minorUnit;
				onValueChange( minorUnitValue );
			}
		: () => void 0;

	return (
		<NumericFormat
			className={ classes }
			displayType={ displayType }
			translate="no"
			{ ...numericFormatProps }
			value={ priceValue }
			onValueChange={ onValueChangeWrapper }
		/>
	);
};

export default FormattedMonetaryAmount;
