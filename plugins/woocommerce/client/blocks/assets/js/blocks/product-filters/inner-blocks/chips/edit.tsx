/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { Disabled } from '@wordpress/components';
import clsx from 'clsx';
import { decodeHtmlEntities } from '@woocommerce/utils';
import { getSetting } from '@woocommerce/settings';
import {
	useBlockProps,
	useInnerBlocksProps,
	// @ts-expect-error - no types.
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalUseBorderProps as useBorderProps,
	// @ts-expect-error - no types.
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalGetSpacingClassesAndStyles as useSpacingProps,
} from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import { EditProps } from './types';
import './editor.scss';
import { getColorClasses, getColorVars, withoutBorderColor } from './utils';
import {
	getVisualAttributeTermStyle,
	isVisualAttributeTermEmpty,
} from '../../../../base/utils/visual-attribute-terms';

const LOADING_WIDTHS = [
	'42%',
	'67%',
	'31%',
	'55%',
	'73%',
	'28%',
	'48%',
	'61%',
];

const Edit = ( props: EditProps ): JSX.Element => {
	const { context, attributes } = props;
	const { isLoading = false, items = [] } =
		context?.[ 'woocommerce/selectableItems' ] ?? {};

	const hasVisualSwatches = items.some( ( item ) => 'visual' in item );

	const globalColors = getSetting< { background?: string; text?: string } >(
		'globalStylesColors',
		{}
	);
	// Global Styles → Blocks → Chips → Button, used when the block has no Button colors of its own.
	const globalButton = getSetting< { background?: string; text?: string } >(
		'globalStylesChipsButtonColors',
		{}
	);
	const colorVars = getColorVars( attributes );
	const selectedBackground =
		colorVars[ '--wc-product-filter-chips-selected-background' ] ||
		globalButton.background;
	// The border color reaches the chips through a variable, so the selected chip can override it.
	const borderProps = useBorderProps( withoutBorderColor( attributes ) );
	const spacingProps = useSpacingProps( attributes );

	const blockProps = useBlockProps( {
		className: clsx( 'wc-block-product-filter-chips', {
			'is-loading': isLoading,
			'is-style-swatch': hasVisualSwatches,
			...getColorClasses( attributes ),
			'has-selected-chip-border-color': selectedBackground,
		} ),
		style: {
			...colorVars,
			'--wc-product-filter-chips-selected-text':
				colorVars[ '--wc-product-filter-chips-selected-text' ] ||
				globalButton.text ||
				undefined,
			'--wc-product-filter-chips-selected-background':
				selectedBackground || undefined,
			'--wc-product-filter-chips-selected-border':
				selectedBackground || undefined,
			'--wc-product-filter-chips-text':
				colorVars[ '--wc-product-filter-chips-text' ] ||
				globalColors.text ||
				undefined,
			'--wc-product-filter-chips-background':
				colorVars[ '--wc-product-filter-chips-background' ] ||
				globalColors.background ||
				undefined,
		},
	} );
	const innerBlocksProps = useInnerBlocksProps( blockProps, {
		templateLock: 'all',
	} );

	if ( ! items ) {
		return <></>;
	}

	const threshold = 15;
	const isLongList = items.length > threshold;

	const chipItemClassName = clsx(
		'wc-block-product-filter-chips__item',
		! hasVisualSwatches && borderProps.className,
		! hasVisualSwatches && spacingProps.className
	);
	const { fontStyle, fontWeight, lineHeight } =
		attributes.style?.typography ?? {};
	const chipItemStyle = hasVisualSwatches
		? undefined
		: {
				...borderProps.style,
				...spacingProps.style,
				fontStyle,
				fontWeight,
				lineHeight,
			};
	const loadingState = LOADING_WIDTHS.map( ( width, i ) => (
		<div
			className={ chipItemClassName }
			key={ i }
			style={ {
				...chipItemStyle,
				/* stylelint-disable */
				width,
			} }
		>
			&nbsp;
		</div>
	) );

	return (
		<div { ...innerBlocksProps }>
			<Disabled>
				<div className="wc-block-product-filter-chips__items">
					{ isLoading && loadingState }
					{ ! isLoading &&
						( isLongList
							? items.slice( 0, threshold )
							: items
						).map( ( item, index ) => (
							<div
								key={ index }
								className={ chipItemClassName }
								style={ chipItemStyle }
								aria-checked={ !! item.selected }
							>
								<span className="wc-block-product-filter-chips__label">
									<span
										className={ clsx(
											'wc-block-product-filter-chips__swatch',
											{
												'wc-block-product-filter-chips__swatch--no-color':
													isVisualAttributeTermEmpty(
														item.visual
													),
											}
										) }
										style={ getVisualAttributeTermStyle(
											item.visual
										) }
										aria-hidden="true"
									/>
									<span className="wc-block-product-filter-chips__text">
										{ typeof item.label === 'string'
											? decodeHtmlEntities( item.label )
											: item.label }
									</span>
									{ item.count !== undefined && (
										<span className="wc-block-product-filter-chips__count">
											{ ` (${ item.count })` }
										</span>
									) }
								</span>
							</div>
						) ) }
				</div>
				{ ! isLoading && isLongList && (
					<button className="wc-block-product-filter-chips__show-more">
						{ __( 'Show more…', 'woocommerce' ) }
					</button>
				) }
			</Disabled>
		</div>
	);
};

export default Edit;
