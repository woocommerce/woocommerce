/**
 * External dependencies
 */
import { PartialProduct, ProductDimensions } from '@woocommerce/data';
import { isEmpty } from '@woocommerce/types';
import { __ } from '@wordpress/i18n';

export const ACCORDION_BLOCK_NAMES = {
	group: 'core/accordion',
	item: 'core/accordion-item',
	header: 'core/accordion-heading',
	panel: 'core/accordion-panel',
};

export const isAdditionalProductDataEmpty = (
	product: PartialProduct
): boolean => {
	const isDimensionsEmpty = ( value: ProductDimensions | undefined ) => {
		return (
			! value ||
			Object.values( value ).every(
				( val ) => ! val || val.trim() === ''
			)
		);
	};
	return (
		isEmpty( product.weight ) &&
		isDimensionsEmpty( product.dimensions ) &&
		isEmpty( product.attributes )
	);
};

export const getTemplate = (
	product: PartialProduct | null,
	{
		isInnerBlockOfSingleProductBlock,
	}: { isInnerBlockOfSingleProductBlock: boolean }
) => {
	const additionalProductDataEmpty =
		product !== null &&
		product !== undefined &&
		isAdditionalProductDataEmpty( product ) &&
		isInnerBlockOfSingleProductBlock;

	const blockNames = ACCORDION_BLOCK_NAMES;

	return [
		[
			blockNames.group,
			{
				metadata: {
					isDescendantOfProductDetails: true,
				},
			},
			[
				[
					blockNames.item,
					{
						openByDefault: true,
					},
					[
						[
							blockNames.header,
							{ title: __( 'Description', 'woocommerce' ) },
							[],
						],
						[
							blockNames.panel,
							{},
							[ [ 'woocommerce/product-description', {}, [] ] ],
						],
					],
				],
				...( ! additionalProductDataEmpty
					? [
							[
								blockNames.item,
								{},
								[
									[
										blockNames.header,
										{
											title: __(
												'Additional Information',
												'woocommerce'
											),
										},
										[],
									],
									[
										blockNames.panel,
										{},
										[
											[
												'woocommerce/product-specifications',
												{},
											],
										],
									],
								],
							],
						]
					: [] ),
				[
					blockNames.item,
					{},
					[
						[
							blockNames.header,
							{ title: __( 'Reviews', 'woocommerce' ) },
							[],
						],
						[
							blockNames.panel,
							{},
							[ [ 'woocommerce/product-reviews', {} ] ],
						],
					],
				],
			],
		],
	];
};
