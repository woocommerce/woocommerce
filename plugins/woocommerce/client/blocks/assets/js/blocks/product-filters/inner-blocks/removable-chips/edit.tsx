/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import clsx from 'clsx';
import { Icon, closeSmall, arrowRight, arrowDown } from '@wordpress/icons';
import { Label } from '@woocommerce/blocks-components';
import { ToolbarGroup, ToolbarButton } from '@wordpress/components';
import { getBlockSupport } from '@wordpress/blocks';
import {
	useBlockProps,
	useInnerBlocksProps,
	BlockControls,
	// @ts-expect-error - no types.
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalUseBorderProps as useBorderProps,
} from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import { EditProps } from './types';
import { getColorClasses, getColorVars } from './utils';
import { withoutBorderColor } from '../../utils/colors';

const Edit = ( props: EditProps ): JSX.Element => {
	const { name, context, attributes, setAttributes } = props;
	const { layout } = attributes;
	const removableItemsContext = context[ 'woocommerce/removableItems' ];
	const { items } = removableItemsContext ?? {};

	// Extract attributes from block layout
	const layoutBlockSupport = getBlockSupport( name, 'layout' );
	const defaultBlockLayout = layoutBlockSupport?.default;
	const usedLayout = layout || defaultBlockLayout || {};

	const blockProps = useBlockProps( {
		className: clsx( 'wc-block-product-filter-removable-chips', {
			...getColorClasses( attributes ),
		} ),
		style: getColorVars( attributes ),
	} );

	const innerBlocksProps = useInnerBlocksProps( blockProps, {} );
	// The border color reaches the chips through a variable, so only the other border styles go on each chip.
	const borderProps = useBorderProps( withoutBorderColor( attributes ) );
	const removeText = ( label: string ): string => {
		return sprintf(
			/* translators: %s attribute value used in the filter. For example: yellow, green, small, large. */
			__( 'Remove %s filter', 'woocommerce' ),
			label
		);
	};

	return (
		<div { ...innerBlocksProps }>
			<BlockControls>
				<ToolbarGroup>
					<ToolbarButton
						icon={ arrowRight }
						label={ __( 'Horizontal', 'woocommerce' ) }
						onClick={ () =>
							setAttributes( {
								layout: {
									...usedLayout,
									orientation: 'horizontal',
								},
							} )
						}
						isPressed={
							usedLayout.orientation === 'horizontal' ||
							! usedLayout.orientation
						}
					/>
					<ToolbarButton
						icon={ arrowDown }
						label={ __( 'Vertical', 'woocommerce' ) }
						onClick={ () =>
							setAttributes( {
								layout: {
									...usedLayout,
									orientation: 'vertical',
								},
							} )
						}
						isPressed={ usedLayout.orientation === 'vertical' }
					/>
				</ToolbarGroup>
			</BlockControls>
			<ul className="wc-block-product-filter-removable-chips__items">
				{ items?.map( ( item, index ) => (
					<li
						key={ index }
						className={ clsx(
							'wc-block-product-filter-removable-chips__item',
							borderProps.className
						) }
						style={ borderProps.style }
					>
						<span className="wc-block-product-filter-removable-chips__label">
							{ item.type + ': ' + item.label }
						</span>
						<button className="wc-block-product-filter-removable-chips__remove">
							<Icon
								className="wc-block-product-filter-removable-chips__remove-icon"
								icon={ closeSmall }
								size={ 25 }
							/>
							<Label
								screenReaderLabel={ removeText(
									item.type + ': ' + item.label
								) }
							/>
						</button>
					</li>
				) ) }
			</ul>
		</div>
	);
};

export default Edit;
