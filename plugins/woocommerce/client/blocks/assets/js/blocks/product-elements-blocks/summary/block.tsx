/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import clsx from 'clsx';
import Summary from '@woocommerce/base-components/summary';
import { blocksConfig } from '@woocommerce/block-settings';
import { isEmpty, ProductResponseItem } from '@woocommerce/types';

import {
	useInnerBlockLayoutContext,
	useProductDataContext,
} from '@woocommerce/shared-context';
import { useStyleProps } from '@woocommerce/base-hooks';
import { withProductDataContext } from '@woocommerce/shared-hocs';
import { ProductEntityResponse } from '@woocommerce/entities';

/**
 * Internal dependencies
 */
import './style.scss';
import type { BlockProps } from './types';

const isLegacyProductSummary = ( props: Partial< BlockProps > ) => {
	const {
		isDescendantOfAllProducts,
		summaryLength,
		showDescriptionIfEmpty,
		showLink,
	} = props;
	return (
		isDescendantOfAllProducts &&
		isEmpty( summaryLength ) &&
		isEmpty( showDescriptionIfEmpty ) &&
		isEmpty( showLink )
	);
};

const getSource = (
	product: ProductResponseItem | ProductEntityResponse,
	showDescriptionIfEmpty: boolean
) => {
	// eslint-disable-next-line @typescript-eslint/naming-convention
	const { short_description, description } = product;

	if ( short_description ) {
		return short_description;
	}

	if ( showDescriptionIfEmpty && description ) {
		return description;
	}

	return '';
};

const Block = ( props: BlockProps ): JSX.Element | null => {
	const {
		className,
		showDescriptionIfEmpty: showDescriptionIfEmptyAttr,
		summaryLength: summaryLengthAttr,
		showLink: showLinkAttr,
		linkText,
		isDescendantOfAllProducts,
		isDescendentOfSingleProductTemplate,
		product: productEntity,
		isAdmin,
		children,
	} = props;
	const { parentClassName } = useInnerBlockLayoutContext();
	const { product } = useProductDataContext( {
		product: productEntity,
		isAdmin,
	} );
	const styleProps = useStyleProps( props );

	// The attributes of this block have been updated. There's migration
	// implemented with Deprecation API but it doesn't have an effect
	// on All Products which is client-side rendered. That means new block.tsx
	// is in use on the frontend even before merchant goes to Editor where
	// migration can happen.
	// In that case we're setting up hardcoded values like summaryLength: 150
	// and showDescriptionIfEmptyFinal: true which corresponds to original
	// Product Summary settings.
	const isLegacy = isLegacyProductSummary( props );
	const allProductsSummaryLength = 150;
	const allProductsshowDescriptionIfEmpty = true;
	const allProductsShowLink = false;

	const summaryLength = isLegacy
		? allProductsSummaryLength
		: summaryLengthAttr;
	const showDescriptionIfEmpty = isLegacy
		? allProductsshowDescriptionIfEmpty
		: showDescriptionIfEmptyAttr;
	const showLink = isLegacy ? allProductsShowLink : showLinkAttr;

	const source = product ? getSource( product, showDescriptionIfEmpty ) : '';
	const maxLength = summaryLength || Infinity;

	const summaryClassName = 'wc-block-components-product-summary';

	if ( isDescendentOfSingleProductTemplate ) {
		return (
			<div
				className={ clsx( summaryClassName, styleProps.className ) }
				style={ styleProps.style }
			>
				<p>
					{ __(
						'This block displays the product summary and all its customizations.',
						'woocommerce'
					) }
				</p>
				{ children }
			</div>
		);
	}

	if ( ! product ) {
		return (
			<div
				className={ clsx( className, summaryClassName, {
					'wp-block-woocommerce-product-summary':
						isDescendantOfAllProducts,
					[ `${ parentClassName }__product-summary` ]:
						parentClassName,
				} ) }
			/>
		);
	}

	if ( ! source ) {
		return isDescendantOfAllProducts ? null : (
			<div
				className={ clsx( summaryClassName, styleProps.className ) }
				style={ styleProps.style }
			>
				<p>{ __( 'No product summary to show.', 'woocommerce' ) }</p>
				{ children }
			</div>
		);
	}

	const summaryProps = {
		className: clsx( className, styleProps.className, summaryClassName, {
			'wp-block-woocommerce-product-summary': isDescendantOfAllProducts,
			[ `${ parentClassName }__product-summary` ]: parentClassName,
		} ),
		style: styleProps.style,
	};
	const summary = (
		<Summary
			source={ source }
			maxLength={ maxLength }
			countType={ blocksConfig.wordCountType || 'words' }
		/>
	);

	// The editor passes the "Read more" link as children. It goes inside the
	// styled element, as the storefront renders it.
	if ( children ) {
		return (
			<div { ...summaryProps }>
				{ summary }
				{ children }
			</div>
		);
	}

	return (
		<>
			<Summary
				{ ...summaryProps }
				source={ source }
				maxLength={ maxLength }
				countType={ blocksConfig.wordCountType || 'words' }
			/>
			{ isDescendantOfAllProducts &&
			showLink &&
			linkText &&
			product?.permalink ? (
				<a href={ `${ product.permalink }#tab-description` }>
					{ linkText }
				</a>
			) : null }
		</>
	);
};

export default ( props: BlockProps ) => {
	// It is necessary because this block has to support several contexts:
	// - Inside `All Products Block` -> `withProductDataContext` HOC
	// - Inside `Products Block` -> Gutenberg Context
	// - Inside `Single Product Template` -> Gutenberg Context
	// - Without any parent -> `WithSelector` and `withProductDataContext` HOCs
	// For more details, check https://github.com/woocommerce/woocommerce-blocks/pull/8609
	if ( props.isDescendentOfSingleProductTemplate ) {
		return <Block { ...props } />;
	}
	return withProductDataContext( Block )( props );
};
