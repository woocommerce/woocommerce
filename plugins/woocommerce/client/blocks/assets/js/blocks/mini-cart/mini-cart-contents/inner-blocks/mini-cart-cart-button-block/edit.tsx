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
import { defaultCartButtonLabel } from './constants';
import ButtonStyleWrapper, {
	getButtonStyleClassName,
	getButtonWrapperClassName,
} from '../button-style-wrapper';

export const Edit = ( {
	attributes,
	setAttributes,
}: {
	attributes: {
		cartButtonLabel: string;
	};
	setAttributes: ( attributes: Record< string, unknown > ) => void;
} ): JSX.Element => {
	const blockProps = useBlockProps( {
		className: 'wc-block-mini-cart__footer-cart',
	} );
	const buttonStyleProps = useStyleProps( attributes );
	const styleClassName = getButtonStyleClassName(
		blockProps.className,
		'is-style-outline'
	);
	const { cartButtonLabel } = attributes;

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
						'wc-block-mini-cart__footer-cart',
						buttonStyleProps.className,
						styleClassName
					) }
					multiline={ false }
					allowedFormats={ [] }
					value={ cartButtonLabel }
					placeholder={ defaultCartButtonLabel }
					onChange={ ( content ) => {
						setAttributes( {
							cartButtonLabel: content,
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
