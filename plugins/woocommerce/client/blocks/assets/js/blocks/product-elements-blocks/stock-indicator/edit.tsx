/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import EditProductLink from '@woocommerce/editor-components/edit-product-link';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToolsPanel as ToolsPanel,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToolsPanelItem as ToolsPanelItem,
} from '@wordpress/components';
import type { BlockEditProps } from '@wordpress/blocks';
import { ProductQueryContext as Context } from '@woocommerce/blocks/product-query/types';

/**
 * Internal dependencies
 */
import Block from './block';
import type { BlockAttributes } from './types';

const Edit = ( {
	attributes,
	setAttributes,
	context,
}: BlockEditProps< BlockAttributes > & { context: Context } ): JSX.Element => {
	const { style, ...blockProps } = useBlockProps( {
		className: 'wc-block-components-product-stock-indicator',
	} );

	const blockAttrs = {
		...attributes,
		...context,
	};

	return (
		<div
			{ ...blockProps }
			/**
			 * If block is a descendant of the All Products block, we don't
			 * want to apply style here because it will be applied inside
			 * Block using useColors, useTypography, and useSpacing hooks.
			 */
			style={ attributes.isDescendantOfAllProducts ? undefined : style }
		>
			<InspectorControls>
				<ToolsPanel
					label={ __( 'Settings', 'woocommerce' ) }
					resetAll={ () =>
						setAttributes( { hideWhenInStock: undefined } )
					}
				>
					<ToolsPanelItem
						label={ __( 'Show', 'woocommerce' ) }
						hasValue={ () => !! attributes.hideWhenInStock }
						onDeselect={ () =>
							setAttributes( { hideWhenInStock: undefined } )
						}
						isShownByDefault
					>
						<ToggleGroupControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Show', 'woocommerce' ) }
							help={
								attributes.hideWhenInStock
									? __(
											'Shows low stock, out of stock, and backorder. Hides other in stock products.',
											'woocommerce'
										)
									: __(
											'Shows the stock status of every product.',
											'woocommerce'
										)
							}
							value={ attributes.hideWhenInStock ? 'low' : 'all' }
							onChange={ ( value ) =>
								setAttributes( {
									hideWhenInStock:
										value === 'low' || undefined,
								} )
							}
							isBlock
						>
							<ToggleGroupControlOption
								value="all"
								label={ __( 'All statuses', 'woocommerce' ) }
							/>
							<ToggleGroupControlOption
								value="low"
								label={ __( 'Low or no stock', 'woocommerce' ) }
							/>
						</ToggleGroupControl>
					</ToolsPanelItem>
				</ToolsPanel>
			</InspectorControls>
			<EditProductLink />
			<Block { ...blockAttrs } />
		</div>
	);
};

const StockIndicatorEdit: React.FC<
	BlockEditProps< BlockAttributes > & { context: Context }
> = ( props ) => {
	return <Edit { ...props } />;
};

export default StockIndicatorEdit;
