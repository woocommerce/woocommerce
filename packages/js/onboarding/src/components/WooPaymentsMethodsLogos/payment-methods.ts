/**
 * Internal dependencies
 */
import visa from '../../images/cards/visa.svg';
import mastercard from '../../images/cards/mastercard.svg';
import amex from '../../images/cards/amex.svg';
import discover from '../../images/cards/discover.svg';
import applepay from '../../images/cards/applepay.svg';
import googlepay from '../../images/cards/googlepay.svg';
import jcb from '../../images/cards/jcb.svg';
import cartebancaire from '../../images/cards/cb.svg';
import unionpay from '../../images/cards/unionpay.svg';
import diners from '../../images/cards/diners.svg';
import eftpos from '../../images/cards/eftpos.svg';
import woopay from '../../images/payment-methods/woopay.svg';
import afterpay from '../../images/payment-methods/afterpay.svg';
import cashappafterpay from '../../images/payment-methods/cashappafterpay.svg';
import clearpay from '../../images/payment-methods/clearpay.svg';
import affirm from '../../images/payment-methods/affirm.svg';
import klarna from '../../images/payment-methods/klarna.svg';
import amazonpay from '../../images/payment-methods/amazonpay.svg';
import ideal from '../../images/payment-methods/ideal.svg';
import bancontact from '../../images/payment-methods/bancontact.svg';
import eps from '../../images/payment-methods/eps.svg';
import grabpay from '../../images/payment-methods/grabpay.svg';
import alipay from '../../images/payment-methods/alipay.svg';
import wechatpay from '../../images/payment-methods/wechatpay.svg';
import multibanco from '../../images/payment-methods/multibanco.svg';

export interface PaymentMethodLogo {
	name: string;
	/** The WooPayments payment method ID. All card networks belong to `card`. */
	method: string;
	/** URL of the logo asset. */
	src: string;
	/**
	 * CSS background painted on the element behind the logo. Some marks ship
	 * with a non-transparent backdrop; since the logo is rendered through an
	 * <img> (and letterboxed to the fixed box), the backdrop has to live on
	 * the element rather than inside the asset so it fills the whole box.
	 */
	background?: string;
	/** Business countries for regional card networks and regional branding. */
	countries?: string[];
}

/**
 * The logos, in display order.
 */
const LOGOS: PaymentMethodLogo[] = [
	{ name: 'visa', method: 'card', src: visa },
	{ name: 'mastercard', method: 'card', src: mastercard },
	{ name: 'amex', method: 'card', src: amex, background: '#006FCF' },
	{ name: 'discover', method: 'card', src: discover },
	{ name: 'woopay', method: 'woopay', src: woopay, background: '#873EFF' },
	{ name: 'applepay', method: 'apple_pay', src: applepay },
	{ name: 'googlepay', method: 'google_pay', src: googlepay },
	{
		name: 'afterpay',
		method: 'afterpay_clearpay',
		src: afterpay,
		background: '#B2FCE4',
		countries: [ 'AU', 'CA', 'NZ' ],
	},
	{
		name: 'cashappafterpay',
		method: 'afterpay_clearpay',
		src: cashappafterpay,
		background: '#00D633',
		countries: [ 'US' ],
	},
	{
		name: 'clearpay',
		method: 'afterpay_clearpay',
		src: clearpay,
		background: '#B2FCE4',
		countries: [ 'GB' ],
	},
	{ name: 'affirm', method: 'affirm', src: affirm },
	{ name: 'klarna', method: 'klarna', src: klarna, background: '#FFA8CD' },
	{ name: 'amazonpay', method: 'amazon_pay', src: amazonpay },
	{
		name: 'cartebancaire',
		method: 'card',
		src: cartebancaire,
		background:
			'linear-gradient(30deg, #2E2E79 0%, #2581C4 25%, #E6D6DB 50%, #E3756A 75%, #C90C0F 100%)',
		countries: [ 'FR' ],
	},
	{ name: 'unionpay', method: 'card', src: unionpay },
	{ name: 'diners', method: 'card', src: diners },
	{
		name: 'eftpos',
		method: 'card',
		src: eftpos,
		background: 'rgba(31, 0, 56, 1)',
		countries: [ 'AU' ],
	},
	{
		name: 'jcb',
		method: 'card',
		src: jcb,
		background: 'rgba(14, 76, 150, 1)',
	},
	{ name: 'bancontact', method: 'bancontact', src: bancontact },
	{ name: 'eps', method: 'eps', src: eps },
	{ name: 'ideal', method: 'ideal', src: ideal },
	{ name: 'grabpay', method: 'grabpay', src: grabpay },
	{ name: 'alipay', method: 'alipay', src: alipay },
	{ name: 'wechatpay', method: 'wechat_pay', src: wechatpay },
	{ name: 'multibanco', method: 'multibanco', src: multibanco },
];

const toCountries = ( codes: string ) => codes.split( ' ' );

/**
 * The methods WooPayments offers in every country it supports.
 */
const WORLDWIDE_METHODS = [ 'card', 'apple_pay', 'google_pay' ];

const BANK_REDIRECT_COUNTRIES = toCountries(
	'AT AU BE BG CA CH CY CZ DE DK EE ES FI FR GB GR HK HR HU IE IT JP LT LU LV MT NL NO NZ PL PT RO SE SG SI SK US'
);

/**
 * Business countries where WooPayments offers each of the other methods. A method or country missing here hides logos,
 * it never shows wrong ones.
 *
 * This is a snapshot of the WooPayments recommended payment methods (WooPayments 11.3.1, January 2027), used while
 * there is no live list because WooPayments is not active.
 */
const METHOD_COUNTRIES: Record< string, string[] > = {
	woopay: [ 'US' ],
	afterpay_clearpay: toCountries( 'AU CA GB NZ US' ),
	affirm: toCountries( 'CA US' ),
	klarna: toCountries( 'AT BE DE DK ES FI FR GB IE IT NL NO SE US' ),
	amazon_pay: toCountries( 'DE ES FR GB IT LU US' ),
	bancontact: BANK_REDIRECT_COUNTRIES,
	eps: BANK_REDIRECT_COUNTRIES,
	ideal: BANK_REDIRECT_COUNTRIES,
	grabpay: [ 'SG' ],
	alipay: toCountries(
		'AT AU BE BG CA CH CY CZ DE DK EE ES FI FR GB GR HK HR HU IE IT JP LT LU LV MT NL NO NZ PT RO SE SG SI SK US'
	),
	wechat_pay: toCountries(
		'AT AU BE CA CH DE DK ES FI FR GB HK IE IT JP LU NL NO PT SE SG US'
	),
	multibanco: toCountries(
		'AT BE BG CH CY CZ DE DK EE ES FI FR GB GR HR HU IE IT LT LU LV MT NL NO PL PT RO SE SI SK US'
	),
};

/**
 * Get the logos of the payment methods WooPayments offers in a business country.
 *
 * @param country            The business country code. Without one, only the logos that apply everywhere are returned.
 * @param recommendedMethods The WooPayments recommended payment methods for the country. When empty, the bundled
 *                           availability is used, since an empty list also means that fetching it failed.
 */
export const getPaymentMethodLogos = (
	country: string | null,
	recommendedMethods: { id: string }[] = []
): PaymentMethodLogo[] => {
	const isOffered = ( method: string ) =>
		recommendedMethods.length > 0
			? recommendedMethods.some( ( { id } ) => id === method )
			: WORLDWIDE_METHODS.includes( method ) ||
				METHOD_COUNTRIES[ method ]?.includes( country ?? '' );

	return LOGOS.filter(
		( { method, countries } ) =>
			isOffered( method ) &&
			( ! countries || countries.includes( country ?? '' ) )
	);
};
