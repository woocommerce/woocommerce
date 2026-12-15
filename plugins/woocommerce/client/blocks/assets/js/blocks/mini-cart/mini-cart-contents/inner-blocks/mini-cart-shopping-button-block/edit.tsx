/**
 * External dependencies
 */
import { useBlockProps, RichText } from '@wordpress/block-editor';
import { useStyleProps } from '@woocommerce/base-hooks';
import type { JSX } from 'react';

/**
 * Internal dependencies
 */
import { defaultStartShoppingButtonLabel } from './constants';
import ButtonStyleWrapper, {
	getButtonStyleClassName,
	getButtonWrapperClassName,
} from '../button-style-wrapper';

export const Edit = ( {
	attributes,
	setAttributes,
}: {
	attributes: {
		startShoppingButtonLabel: string;
	};
	setAttributes: ( attributes: Record< string, unknown > ) => void;
} ): JSX.Element => {
	const blockProps = useBlockProps( {
		className: 'wp-block-button aligncenter',
	} );
	const buttonStyleProps = useStyleProps( attributes );
	const { startShoppingButtonLabel } = attributes;

	// Same markup and classes as a core Button block, so the theme's button styles apply in the editor too.
	const linkClassName = [
		'wp-block-button__link',
		'wp-element-button',
		'wc-block-mini-cart__shopping-button',
		buttonStyleProps.className,
	]
		.filter( Boolean )
		.join( ' ' );

	return (
		<div
			{ ...blockProps }
			className={ getButtonWrapperClassName(
				blockProps.className,
				buttonStyleProps.className,
				attributes
			) }
			style={ undefined }
		>
			<ButtonStyleWrapper
				className={ getButtonStyleClassName( blockProps.className ) }
			>
				<RichText
					tagName="a"
					className={ linkClassName }
					style={ buttonStyleProps.style }
					multiline={ false }
					allowedFormats={ [] }
					value={ startShoppingButtonLabel }
					placeholder={ defaultStartShoppingButtonLabel }
					onChange={ ( content ) => {
						setAttributes( {
							startShoppingButtonLabel: content,
						} );
					} }
				/>
			</ButtonStyleWrapper>
		</div>
	);
};

export const Save = (): JSX.Element => {
	return <div { ...useBlockProps.save() }></div>;
};
