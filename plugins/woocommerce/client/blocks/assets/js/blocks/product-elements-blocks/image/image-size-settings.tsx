/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { BlockAttributes } from '@wordpress/blocks';
import {
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToolsPanel as ToolsPanel,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToolsPanelItem as ToolsPanelItem,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalUnitControl as UnitControl,
	ToggleControl,
} from '@wordpress/components';

interface ImageSizeSettingProps {
	scale: string;
	width: string | undefined;
	height: string | undefined;
	fillHeight: boolean | undefined;
	setAttributes: ( attrs: BlockAttributes ) => void;
}

const scaleHelp: Record< string, string > = {
	cover: __(
		'Image is scaled and cropped to fill the entire space without being distorted.',
		'woocommerce'
	),
	contain: __(
		'Image is scaled to fill the space without clipping nor distorting.',
		'woocommerce'
	),
	fill: __(
		'Image will be stretched and distorted to completely fill the space.',
		'woocommerce'
	),
};

const sizeUnits: { value: string; label: string }[] = [
	{
		value: 'px',
		label: 'px',
	},
	{
		value: 'em',
		label: 'em',
	},
	{
		value: 'rem',
		label: 'rem',
	},
	{
		value: '%',
		label: '%',
	},
	{
		value: 'vw',
		label: 'vw',
	},
	{
		value: 'vh',
		label: 'vh',
	},
];

export const ImageSizeSettings = ( {
	scale,
	width,
	height,
	fillHeight,
	setAttributes,
}: ImageSizeSettingProps ) => {
	return (
		<ToolsPanel
			className="wc-block-product-image__tools-panel"
			label={ __( 'Image size', 'woocommerce' ) }
		>
			<UnitControl
				__next40pxDefaultSize
				label={ __( 'Height', 'woocommerce' ) }
				onChange={ ( value: string ) => {
					setAttributes( { height: value } );
				} }
				value={ height }
				units={ sizeUnits }
			/>
			<UnitControl
				__next40pxDefaultSize
				label={ __( 'Width', 'woocommerce' ) }
				onChange={ ( value: string ) => {
					setAttributes( { width: value } );
				} }
				value={ width }
				units={ sizeUnits }
			/>
			<ToolsPanelItem
				hasValue={ () => !! fillHeight }
				label={ __( 'Fill height', 'woocommerce' ) }
				onDeselect={ () => setAttributes( { fillHeight: undefined } ) }
				isShownByDefault
			>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Fill height', 'woocommerce' ) }
					help={ __(
						'Stretch the image to fill a taller space, such as a card set to grow, and crop it to fit.',
						'woocommerce'
					) }
					checked={ !! fillHeight }
					onChange={ ( value: boolean ) =>
						setAttributes( { fillHeight: value || undefined } )
					}
				/>
			</ToolsPanelItem>
			{ height && (
				<ToolsPanelItem
					hasValue={ () => true }
					label={ __( 'Scale', 'woocommerce' ) }
				>
					<ToggleGroupControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Scale', 'woocommerce' ) }
						value={ scale }
						help={ scaleHelp[ scale ] }
						onChange={ ( value: string ) =>
							setAttributes( {
								scale: value,
							} )
						}
						isBlock
					>
						<>
							<ToggleGroupControlOption
								value="cover"
								label={ __( 'Cover', 'woocommerce' ) }
							/>
							<ToggleGroupControlOption
								value="contain"
								label={ __( 'Contain', 'woocommerce' ) }
							/>
							<ToggleGroupControlOption
								value="fill"
								label={ __( 'Fill', 'woocommerce' ) }
							/>
						</>
					</ToggleGroupControl>
				</ToolsPanelItem>
			) }
		</ToolsPanel>
	);
};
