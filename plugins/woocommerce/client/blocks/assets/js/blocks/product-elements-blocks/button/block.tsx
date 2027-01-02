/**
 * External dependencies
 */
import { useEffect } from '@wordpress/element';
import clsx from 'clsx';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	useStoreEvents,
	useStoreAddToCart,
} from '@woocommerce/base-context/hooks';
import { useStyleProps } from '@woocommerce/base-hooks';
import { decodeEntities } from '@wordpress/html-entities';
import {
	CART_URL,
	isExperimentalWcRestApiV4Enabled,
} from '@woocommerce/block-settings';
import { getSetting } from '@woocommerce/settings';
import {
	useInnerBlockLayoutContext,
	useProductDataContext,
} from '@woocommerce/shared-context';
import { withProductDataContext } from '@woocommerce/shared-hocs';
import { ProductEntityResponse } from '@woocommerce/entities';

/**
 * Internal dependencies
 */
import './style.scss';
import type {
	BlockAttributes,
	AddToCartButtonAttributes,
	AddToCartButtonPlaceholderAttributes,
	AddToCartProductDetails,
} from './types';
import { useProductTypeSelector } from '../../../shared/stores/product-type-template-state';

const getButtonText = ( {
	cartQuantity,
	productCartDetails,
	isDescendantOfAddToCartWithOptions,
}: {
	cartQuantity: number;
	productCartDetails: AddToCartProductDetails;
	isDescendantOfAddToCartWithOptions: boolean | undefined;
} ) => {
	const addedToCart = Number.isFinite( cartQuantity ) && cartQuantity > 0;

	if ( addedToCart ) {
		return sprintf(
			/* translators: %s number of products in cart. */
			_n( '%d in cart', '%d in cart', cartQuantity, 'woocommerce' ),
			cartQuantity
		);
	}

	if (
		isDescendantOfAddToCartWithOptions &&
		productCartDetails?.single_text
	) {
		return productCartDetails?.single_text;
	}

	return productCartDetails?.text || __( 'Add to cart', 'woocommerce' );
};

/**
 * This is used to render the button for the admin side.
 */
const AddToCartButtonAdminSide = ( {
	product,
	isDescendantOfAddToCartWithOptions,
	collection,
}: {
	product: ProductEntityResponse;
	isDescendantOfAddToCartWithOptions: boolean | undefined;
	collection?: string;
} ): JSX.Element => {
	const isCartContents =
		collection === 'woocommerce/product-collection/cart-contents';

	const isExternal = product.type === 'external';
	// We need to use the button_text for external products
	const singleTextToRender = isExternal
		? product.button_text
		: product.add_to_cart?.single_text;

	let buttonText: string | undefined;
	if ( isCartContents ) {
		buttonText = __( 'Finish checkout', 'woocommerce' );
	} else {
		buttonText = isDescendantOfAddToCartWithOptions
			? singleTextToRender
			: product.add_to_cart?.text;
	}

	return (
		<button
			disabled={ false }
			className={ clsx(
				'wp-block-button__link',
				'wp-element-button',
				'add_to_cart_button',
				'wc-block-components-product-button__button'
			) }
			style={ {} }
		>
			{ /* We need to use the button_text for external products*/ }
			{ isExternal
				? product.button_text
				: buttonText || __( 'Add to cart', 'woocommerce' ) }
		</button>
	);
};

export const AddToCartButton = ( {
	product,
	isDescendantOfAddToCartWithOptions,
	className,
	style,
	collection,
	noticeContext,
}: AddToCartButtonAttributes ): JSX.Element => {
	const {
		id,
		permalink,
		add_to_cart: productCartDetails,
		has_options: hasOptions,
		is_purchasable: isPurchasable,
		is_in_stock: isInStock,
	} = product;
	const { dispatchStoreEvent } = useStoreEvents();
	const { cartQuantity, addingToCart, addToCart } = useStoreAddToCart(
		id,
		noticeContext
	);
	const addedToCart = Number.isFinite( cartQuantity ) && cartQuantity > 0;

	// Check if this is a cart-contents collection
	const isCartContents =
		collection === 'woocommerce/product-collection/cart-contents';

	const allowAddToCart = ! hasOptions && isPurchasable && isInStock;
	const buttonAriaLabel = decodeEntities(
		productCartDetails?.description || ''
	);
	const buttonText = isCartContents
		? __( 'Finish checkout', 'woocommerce' )
		: getButtonText( {
				cartQuantity,
				productCartDetails,
				isDescendantOfAddToCartWithOptions,
			} );

	const ButtonTag = allowAddToCart && ! isCartContents ? 'button' : 'a';
	const buttonProps = {} as HTMLAnchorElement & { onClick: () => void };

	if ( isCartContents ) {
		// For cart contents, always link to cart page
		buttonProps.href = CART_URL;
		buttonProps.rel = 'nofollow';
		buttonProps.onClick = () => {
			dispatchStoreEvent( 'cart-view-link', {
				product,
			} );
		};
	} else if ( ! allowAddToCart ) {
		buttonProps.href = permalink;
		buttonProps.onClick = () => {
			dispatchStoreEvent( 'product-view-link', {
				product,
			} );
		};
	} else {
		buttonProps.onClick = async () => {
			await addToCart();
			dispatchStoreEvent( 'cart-add-item', {
				product,
			} );
			// redirect to cart if the setting to redirect to the cart page
			// on cart add item is enabled
			const { cartRedirectAfterAdd }: { cartRedirectAfterAdd: boolean } =
				getSetting( 'productsSettings' );
			if ( cartRedirectAfterAdd ) {
				window.location.href = CART_URL;
			}
		};
	}

	return (
		<ButtonTag
			{ ...buttonProps }
			aria-label={ buttonAriaLabel }
			disabled={ addingToCart }
			className={ clsx(
				className,
				'wp-block-button__link',
				'wp-element-button',
				'add_to_cart_button',
				'wc-block-components-product-button__button',
				{
					loading: addingToCart,
					added: addedToCart,
				}
			) }
			style={ style }
		>
			{ buttonText }
		</ButtonTag>
	);
};

const LoadingAddToCartButton = ( {
	className,
	style,
}: {
	className: string;
	style: React.CSSProperties;
} ): JSX.Element => {
	return (
		<button
			className={ clsx(
				'wp-block-button__link',
				'wp-element-button',
				'add_to_cart_button',
				'wc-block-components-product-button__button',
				'wc-block-components-product-button__button--placeholder',
				className
			) }
			style={ style }
			disabled={ true }
		>
			{ __( 'Add to cart', 'woocommerce' ) }
		</button>
	);
};

const AddToCartButtonPlaceholder = ( {
	className,
	style,
	blockClientId,
	collection,
}: AddToCartButtonPlaceholderAttributes & {
	collection?: string;
} ): JSX.Element => {
	const {
		current: currentProductType,
		registerListener,
		unregisterListener,
	} = useProductTypeSelector();

	useEffect( () => {
		if ( blockClientId ) {
			registerListener( blockClientId );
			return () => {
				unregisterListener( blockClientId );
			};
		}
	}, [ blockClientId, registerListener, unregisterListener ] );

	const isCartContents =
		collection === 'woocommerce/product-collection/cart-contents';

	let buttonText: string;
	if ( isCartContents ) {
		buttonText = __( 'Finish checkout', 'woocommerce' );
	} else {
		buttonText =
			currentProductType?.slug === 'external'
				? __( 'Buy product', 'woocommerce' )
				: __( 'Add to cart', 'woocommerce' );
	}

	return (
		<button
			className={ clsx(
				'wp-block-button__link',
				'wp-element-button',
				'add_to_cart_button',
				'wc-block-components-product-button__button',
				className
			) }
			style={ style }
			disabled={ true }
		>
			{ buttonText }
		</button>
	);
};

export const Block = ( props: BlockAttributes ): JSX.Element => {
	const { className, textAlign, blockClientId, collection } = props;
	const styleProps = useStyleProps( props );
	const {
		margin,
		marginTop,
		marginRight,
		marginBottom,
		marginLeft,
		...buttonStyle
	} = styleProps.style;
	const blockMarginStyle = {
		margin,
		marginTop,
		marginRight,
		marginBottom,
		marginLeft,
	};
	// Match the class the store adds for core's text align, which the button's CSS reads.
	const buttonClassName = clsx( styleProps.className, {
		[ `has-text-align-${ buttonStyle.textAlign }` ]: buttonStyle.textAlign,
	} );
	const { parentClassName } = useInnerBlockLayoutContext();
	const { product, isLoading } = useProductDataContext( {
		product: props.product,
		isAdmin: props.isAdmin,
	} );

	const showNewAddToCartButton =
		product?.id && props.isAdmin && isExperimentalWcRestApiV4Enabled();

	return (
		<div
			className={ clsx(
				className,
				'wp-block-button',
				'wc-block-components-product-button',
				{
					[ `${ parentClassName }__product-add-to-cart` ]:
						parentClassName,
					[ `align-${ textAlign }` ]: textAlign,
				}
			) }
			style={ props.isAdmin ? undefined : blockMarginStyle }
		>
			{ isLoading ? (
				<LoadingAddToCartButton
					className={ buttonClassName }
					style={ buttonStyle }
				/>
			) : (
				<>
					{ showNewAddToCartButton && (
						<AddToCartButtonAdminSide
							product={ product as ProductEntityResponse }
							isDescendantOfAddToCartWithOptions={
								props[
									'woocommerce/isDescendantOfAddToCartWithOptions'
								]
							}
							collection={ collection }
						/>
					) }
					{ ! showNewAddToCartButton &&
						( product && product?.id ? (
							<AddToCartButton
								product={ product }
								style={ buttonStyle }
								className={ buttonClassName }
								isAdmin={ props.isAdmin }
								isDescendantOfAddToCartWithOptions={
									props[
										'woocommerce/isDescendantOfAddToCartWithOptions'
									]
								}
								productEntity={ props.product }
								collection={ collection }
								noticeContext={ props.noticeContext }
							/>
						) : (
							<AddToCartButtonPlaceholder
								style={ buttonStyle }
								className={ buttonClassName }
								isLoading={ isLoading ?? false }
								blockClientId={ blockClientId }
								collection={ collection }
							/>
						) ) }
				</>
			) }
		</div>
	);
};

export default withProductDataContext( Block );
