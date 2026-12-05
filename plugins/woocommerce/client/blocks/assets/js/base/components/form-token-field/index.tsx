/**
 * External dependencies
 */
import { FormTokenField as WPFormTokenField } from 'wc-bundled-wordpress-components';
import { Portal, PortalContext } from 'wc-bundled-wordpress-ariakit-portal';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import type { CSSProperties } from 'react';
import clsx from 'clsx';

/**
 * Internal dependencies
 */
import './style.scss';

export interface Props {
	className?: string;
	disabled?: boolean;
	displayTransform?: ( value: string ) => string;
	label?: string;
	messages?: Record< string, string >;
	multiple?: boolean;
	onChange: ( value: string[] ) => void;
	placeholder?: string;
	saveTransform?: ( value: string ) => string;
	style?: CSSProperties;
	suggestions: string[];
	validateInput?: ( token: string ) => boolean;
	value: string[];
}

const FormTokenField = ( {
	className,
	style,
	suggestions,
	multiple = true,
	saveTransform = ( incompleteToken ) =>
		incompleteToken.trim().replace( /\s/g, '-' ),
	validateInput = ( token: string ) => suggestions.includes( token ),
	label = '',
	messages,
	onChange,
	...props
}: Props ) => {
	const [ tooltipPortal, setTooltipPortal ] = useState< HTMLElement | null >(
		null
	);
	const messagesWithDefaults = messages && {
		added: __( 'Item added.', 'woocommerce' ),
		removed: __( 'Item removed.', 'woocommerce' ),
		remove: __( 'Remove item', 'woocommerce' ),
		__experimentalInvalid: __( 'Invalid item', 'woocommerce' ),
		...messages,
	};

	return (
		<div
			className={ clsx(
				'wc-blocks-components-form-token-field-wrapper',
				className,
				{
					'single-selection': ! multiple,
				}
			) }
			style={ style }
		>
			<PortalContext.Provider value={ tooltipPortal }>
				<WPFormTokenField
					label={ label }
					__experimentalExpandOnFocus={ true }
					__experimentalShowHowTo={ false }
					__experimentalValidateInput={ validateInput }
					saveTransform={ saveTransform }
					{ ...( multiple ? {} : { maxLength: 1 } ) }
					{ ...( messagesWithDefaults && {
						messages: messagesWithDefaults,
					} ) }
					suggestions={ suggestions }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					onChange={ ( tokens ) =>
						onChange(
							tokens.map( ( token ) =>
								typeof token === 'string' ? token : token.value
							)
						)
					}
					{ ...props }
				/>
			</PortalContext.Provider>
			<Portal
				className="wc-blocks-legacy-filter-tooltip-portal"
				ref={ setTooltipPortal }
			/>
		</div>
	);
};

export default FormTokenField;
