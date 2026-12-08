/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import EditProductLink from '@woocommerce/editor-components/edit-product-link';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	ToggleControl,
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
						label={ __(
							'Only show low or no stock',
							'woocommerce'
						) }
						hasValue={ () => !! attributes.hideWhenInStock }
						onDeselect={ () =>
							setAttributes( { hideWhenInStock: undefined } )
						}
						isShownByDefault
					>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Only show low or no stock',
								'woocommerce'
							) }
							help={ __(
								'Shows low stock, out of stock, and backorder. Hides other products.',
								'woocommerce'
							) }
							checked={ !! attributes.hideWhenInStock }
							onChange={ ( value ) =>
								setAttributes( {
									hideWhenInStock: value || undefined,
								} )
							}
						/>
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
