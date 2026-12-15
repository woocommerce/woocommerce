/**
 * External dependencies
 */
import { useBlockProps, RichText } from '@wordpress/block-editor';
import { useStyleProps } from '@woocommerce/base-hooks';
import clsx from 'clsx';
import type { JSX } from 'react';

/**
 * Internal dependencies
 */
import { defaultCheckoutButtonLabel } from './constants';
import ButtonStyleWrapper, {
	getButtonStyleClassName,
	getButtonWrapperClassName,
} from '../button-style-wrapper';

export const Edit = ( {
	attributes,
	setAttributes,
}: {
	attributes: {
		checkoutButtonLabel: string;
	};
	setAttributes: ( attributes: Record< string, unknown > ) => void;
} ): JSX.Element => {
	const blockProps = useBlockProps( {
		className: 'wc-block-mini-cart__footer-checkout',
	} );
	const buttonStyleProps = useStyleProps( attributes );
	const styleClassName = getButtonStyleClassName( blockProps.className );
	const { checkoutButtonLabel } = attributes;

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
			<ButtonStyleWrapper className={ styleClassName }>
				<RichText
					tagName="a"
					className={ clsx(
						'wp-block-button__link wp-element-button wc-block-components-button',
						'wc-block-mini-cart__footer-checkout',
						buttonStyleProps.className,
						styleClassName
					) }
					multiline={ false }
					allowedFormats={ [] }
					value={ checkoutButtonLabel }
					placeholder={ defaultCheckoutButtonLabel }
					onChange={ ( content ) => {
						setAttributes( {
							checkoutButtonLabel: content,
						} );
					} }
					style={ buttonStyleProps.style }
				/>
			</ButtonStyleWrapper>
		</div>
	);
};

export const Save = (): JSX.Element => {
	return <div { ...useBlockProps.save() }></div>;
};
