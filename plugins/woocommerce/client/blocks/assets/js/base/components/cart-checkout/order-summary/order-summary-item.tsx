/**
 * External dependencies
 */
import clsx from 'clsx';
import { sprintf, _n } from '@wordpress/i18n';
// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
import { __unstableStripHTML as stripHTML } from '@wordpress/dom';
import { Label } from '@woocommerce/blocks-components';
import ProductPrice from '@woocommerce/base-components/product-price';
import ProductName from '@woocommerce/base-components/product-name';
import {
	getCurrencyFromPriceResponse,
	formatPrice,
} from '@woocommerce/price-format';
import {
	applyCheckoutFilter,
	productPriceScreenReaderValidation,
	productPriceValidation,
} from '@woocommerce/blocks-checkout';
import { getSetting } from '@woocommerce/settings';
import { useMemo } from '@wordpress/element';
import { useStoreCart } from '@woocommerce/base-context/hooks';
import { CartItem, isString } from '@woocommerce/types';
import { calculateSaleAmount } from '@woocommerce/base-utils';
import { dinero, halfUp, transformScale, toSnapshot } from 'dinero.js';
import { USD } from 'dinero.js/currencies'; // USD is used as a placeholder currency for arithmetic; actual formatting is handled elsewhere.

/**
 * Internal dependencies
 */
import ProductBackorderBadge from '../product-backorder-badge';
import ProductImage from '../product-image';
import ProductMetadata from '../product-metadata';
import ProductSaleBadge from '../product-sale-badge';
import RoundedTotalInfo, { useRoundingNote } from '../rounded-total-info';

interface OrderSummaryProps {
	cartItem: CartItem;
	disableProductDescriptions: boolean;
}

const OrderSummaryItem = ( {
	cartItem,
	disableProductDescriptions,
}: OrderSummaryProps ): JSX.Element => {
	const {
		images,
		show_backorder_badge: showBackorderBadge,
		name: initialName,
		permalink,
		prices,
		quantity,
		short_description: shortDescription,
		description: fullDescription,
		item_data: itemData,
		variation,
		totals,
		extensions,
	} = cartItem;

	// Prepare props to pass to the applyCheckoutFilter filter.
	// We need to pluck out receiveCart.

	const { receiveCart, ...cart } = useStoreCart();

	const arg = useMemo(
		() => ( {
			context: 'summary',
			cartItem,
			cart,
		} ),
		[ cartItem, cart ]
	);

	const priceCurrency = getCurrencyFromPriceResponse( prices );

	const name = applyCheckoutFilter( {
		filterName: 'itemName',
		defaultValue: initialName,
		extensions,
		arg,
	} );

	const rawPrecision = isString( prices.raw_prices.precision )
		? parseInt( prices.raw_prices.precision, 10 )
		: prices.raw_prices.precision;

	// Round half up, like the classic cart and the Mini-Cart: £1.995 shows as £2.00, not £1.99.
	const regularPriceSingle = toSnapshot(
		transformScale(
			dinero( {
				amount: parseInt( prices.raw_prices.regular_price, 10 ),
				currency: USD,
				scale: rawPrecision,
			} ),
			priceCurrency.minorUnit,
			halfUp
		)
	).amount;
	const priceSingle = toSnapshot(
		transformScale(
			dinero( {
				amount: parseInt( prices.raw_prices.price, 10 ),
				currency: USD,
				scale: rawPrecision,
			} ),
			priceCurrency.minorUnit,
			halfUp
		)
	).amount;
	const totalsCurrency = getCurrencyFromPriceResponse( totals );

	let lineSubtotal = parseInt( totals.line_subtotal, 10 );
	if ( getSetting( 'displayCartPricesIncludingTax', false ) ) {
		lineSubtotal += parseInt( totals.line_subtotal_tax, 10 );
	}
	const subtotalPrice = toSnapshot(
		dinero( {
			amount: lineSubtotal,
			currency: USD,
			scale: totalsCurrency.minorUnit,
		} )
	).amount;

	const saleAmountSingle = calculateSaleAmount(
		prices,
		priceCurrency.minorUnit
	);
	const roundingNote = useRoundingNote( cartItem.key );

	const subtotalPriceFormat = applyCheckoutFilter( {
		filterName: 'subtotalPriceFormat',
		defaultValue: '<price/>',
		extensions,
		arg,
		validation: productPriceValidation,
	} );

	const saleBadgePriceFormat = applyCheckoutFilter( {
		filterName: 'saleBadgePriceFormat',
		defaultValue: '<price/>',
		extensions,
		arg,
		validation: productPriceValidation,
	} );

	// Allow extensions to filter how the price is displayed. Ie: prepending or appending some values.
	const productPriceFormat = applyCheckoutFilter( {
		filterName: 'cartItemPrice',
		defaultValue: '<price/>',
		extensions,
		arg,
		validation: productPriceValidation,
	} );

	/* translators: <quantity/>, <productName/> and <price/> are placeholders and should not be translated. */
	const productPriceScreenReaderDefault = _n(
		'Total price for <quantity/> <productName/> item: <price/>',
		'Total price for <quantity/> <productName/> items: <price/>',
		quantity,
		'woocommerce'
	);

	const productPriceScreenReaderFormat = applyCheckoutFilter( {
		filterName: 'cartItemScreenReaderPrice',
		defaultValue: productPriceScreenReaderDefault,
		extensions,
		arg,
		validation: productPriceScreenReaderValidation,
	} );

	// Build as one string (not React nodes) so screen readers announce the
	// full sentence as a single unit rather than separate sibling text nodes.
	const productPriceScreenReaderText = productPriceScreenReaderFormat.replace(
		/<(quantity|productName|price)\/>/g,
		( _match, key ) => {
			switch ( key ) {
				case 'quantity':
					return String( quantity );
				case 'productName':
					// `name` is HTML; stripHTML removes tags and decodes entities once, matching the visible name.
					return stripHTML( name );
				case 'price':
					return formatPrice( subtotalPrice, totalsCurrency );
			}
			return '';
		}
	);

	const cartItemClassNameFilter = applyCheckoutFilter( {
		filterName: 'cartItemClass',
		defaultValue: '',
		extensions,
		arg,
	} );

	const productMetaProps = disableProductDescriptions
		? {
				itemData,
				variation,
			}
		: {
				itemData,
				variation,
				shortDescription,
				fullDescription,
			};

	return (
		<div
			className={ clsx(
				'wc-block-components-order-summary-item',
				cartItemClassNameFilter
			) }
		>
			<div className="wc-block-components-order-summary-item__image">
				<div className="wc-block-components-order-summary-item__quantity">
					<Label
						label={ quantity.toString() }
						screenReaderLabel={ sprintf(
							/* translators: %d number of products of the same type in the cart */
							_n(
								'%d item',
								'%d items',
								quantity,
								'woocommerce'
							),
							quantity
						) }
					/>
				</div>
				<ProductImage
					image={ images.length ? images[ 0 ] : {} }
					fallbackAlt={ name }
					width={ 48 }
					height={ 48 }
				/>
			</div>
			<div className="wc-block-components-order-summary-item__description">
				<ProductName
					disabled={ true }
					name={ name }
					permalink={ permalink }
					disabledTagName="h3"
				/>
				<div className="wc-block-cart-item__prices">
					<ProductPrice
						currency={ priceCurrency }
						price={ priceSingle }
						regularPrice={ regularPriceSingle }
						className="wc-block-components-order-summary-item__individual-prices"
						priceClassName="wc-block-components-order-summary-item__individual-price"
						regularPriceClassName="wc-block-components-order-summary-item__regular-individual-price"
						format={ subtotalPriceFormat }
					/>
				</div>
				{ showBackorderBadge && <ProductBackorderBadge /> }
				<ProductMetadata { ...productMetaProps } />
			</div>
			<span className="screen-reader-text">
				{ productPriceScreenReaderText }
			</span>
			{ /* The screen reader text above announces the total, so only the rounding details button is exposed here. */ }
			<div className="wc-block-components-order-summary-item__total-price">
				<div className="wc-block-cart-item__total-price-and-sale-badge-wrapper">
					<RoundedTotalInfo note={ roundingNote }>
						<span aria-hidden="true">
							<ProductPrice
								currency={ totalsCurrency }
								format={ productPriceFormat }
								price={ subtotalPrice }
							/>
						</span>
					</RoundedTotalInfo>
					<span aria-hidden="true">
						<ProductSaleBadge
							currency={ priceCurrency }
							saleAmount={ saleAmountSingle * quantity }
							format={ saleBadgePriceFormat }
						/>
					</span>
				</div>
			</div>
		</div>
	);
};

export default OrderSummaryItem;
