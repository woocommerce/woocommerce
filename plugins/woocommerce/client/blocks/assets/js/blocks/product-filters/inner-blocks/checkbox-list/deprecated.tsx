/**
 * External dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import clsx from 'clsx';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import { getColorCSSVar } from '../../utils/colors';

type V1Attributes = {
	className?: string;
	optionElement?: string;
	customOptionElement?: string;
	optionElementBorder?: string;
	customOptionElementBorder?: string;
	optionElementSelected?: string;
	customOptionElementSelected?: string;
	labelElement?: string;
	customLabelElement?: string;
};

/**
 * The List used to have its own option and label colors. The option colors
 * styled the custom checkbox, which is gone, so they are dropped. The label
 * color moves to the core text color.
 */
const v1 = {
	apiVersion: metadata.apiVersion,
	attributes: {
		optionElementBorder: {
			type: 'string',
			default: '',
		},
		customOptionElementBorder: {
			type: 'string',
			default: '',
		},
		optionElementSelected: {
			type: 'string',
			default: '',
		},
		customOptionElementSelected: {
			type: 'string',
			default: '',
		},
		optionElement: {
			type: 'string',
			default: '',
		},
		customOptionElement: {
			type: 'string',
			default: '',
		},
		labelElement: {
			type: 'string',
			default: '',
		},
		customLabelElement: {
			type: 'string',
			default: '',
		},
	},
	supports: {
		interactivity: true,
		woocommerce: { innerBlockDisplayStyle: true },
	},
	save( { attributes }: { attributes: V1Attributes } ) {
		const vars: Record< string, string > = {
			'--wc-product-filter-checkbox-list-option-element': getColorCSSVar(
				attributes.optionElement,
				attributes.customOptionElement
			),
			'--wc-product-filter-checkbox-list-option-element-border':
				getColorCSSVar(
					attributes.optionElementBorder,
					attributes.customOptionElementBorder
				),
			'--wc-product-filter-checkbox-list-option-element-selected':
				getColorCSSVar(
					attributes.optionElementSelected,
					attributes.customOptionElementSelected
				),
			'--wc-product-filter-checkbox-list-label-element': getColorCSSVar(
				attributes.labelElement,
				attributes.customLabelElement
			),
		};
		const style = Object.fromEntries(
			Object.entries( vars ).filter( ( [ , value ] ) => value )
		);

		return (
			<div
				{ ...useBlockProps.save( {
					className: clsx(
						'wc-block-product-filter-checkbox-list',
						attributes.className,
						{
							'has-option-element-color':
								attributes.optionElement ||
								attributes.customOptionElement,
							'has-option-element-border-color':
								attributes.optionElementBorder ||
								attributes.customOptionElementBorder,
							'has-option-element-selected-color':
								attributes.optionElementSelected ||
								attributes.customOptionElementSelected,
							'has-label-element-color':
								attributes.labelElement ||
								attributes.customLabelElement,
						}
					),
					style,
				} ) }
			/>
		);
	},
	migrate( {
		optionElement,
		customOptionElement,
		optionElementBorder,
		customOptionElementBorder,
		optionElementSelected,
		customOptionElementSelected,
		labelElement,
		customLabelElement,
		...attributes
	}: V1Attributes & Record< string, unknown > ) {
		if ( labelElement ) {
			return { ...attributes, textColor: labelElement };
		}
		if ( customLabelElement ) {
			return {
				...attributes,
				style: { color: { text: customLabelElement } },
			};
		}
		return attributes;
	},
};

export default [ v1 ];
