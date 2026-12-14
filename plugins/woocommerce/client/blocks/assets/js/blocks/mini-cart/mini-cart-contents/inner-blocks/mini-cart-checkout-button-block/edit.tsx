/**
 * External dependencies
 */
import { RichText, useBlockProps } from '@wordpress/block-editor';
import { useStyleProps } from '@woocommerce/base-hooks';
import clsx from 'clsx';
import type { JSX } from 'react';

/**
 * Internal dependencies
 */
import { defaultCheckoutButtonLabel } from './constants';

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
		className: 'wp-block-button wc-block-mini-cart__footer-checkout',
	} );
	const buttonStyleProps = useStyleProps( attributes );
	const { checkoutButtonLabel } = attributes;

	return (
		<div { ...blockProps } style={ undefined }>
			<RichText
				tagName="a"
				className={ clsx(
					'wc-block-components-button wp-block-button__link wp-element-button wc-block-mini-cart__footer-checkout',
					buttonStyleProps.className
				) }
				value={ checkoutButtonLabel }
				placeholder={ defaultCheckoutButtonLabel }
				onChange={ ( content ) => {
					setAttributes( {
						checkoutButtonLabel: content,
					} );
				} }
				style={ buttonStyleProps.style }
				multiline={ false }
				allowedFormats={ [] }
			/>
		</div>
	);
};

export const Save = (): JSX.Element => {
	return <div { ...useBlockProps.save() }></div>;
};
