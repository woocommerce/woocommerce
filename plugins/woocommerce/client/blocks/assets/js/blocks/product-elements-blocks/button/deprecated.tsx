/**
 * Internal dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import clsx from 'clsx';
import metadata from './block.json';
import { BlockAttributes } from './types';

const { attributes: blockAttributes, supports } = metadata;
const textAlignAttribute = { textAlign: { type: 'string', default: '' } };

// The block's own `textAlign` set where the button sits in its box, which is now the layout's justification.
const migrateTextAlign = ( { textAlign, ...attributes }: BlockAttributes ) => {
	if ( ! textAlign ) {
		return attributes;
	}
	return {
		...attributes,
		layout: {
			type: 'flex',
			orientation: 'vertical',
			justifyContent: textAlign,
		},
	};
};

interface V1Attributes extends BlockAttributes {
	isDescendentOfQueryLoop?: boolean;
	isDescendentOfSingleProductBlock?: boolean;
}

const save = ( {
	attributes,
	innerBlocks,
}: {
	attributes: V1Attributes;
	innerBlocks?: unknown[];
} ) => {
	if (
		attributes.isDescendentOfQueryLoop ||
		attributes.isDescendentOfSingleProductBlock ||
		! innerBlocks ||
		innerBlocks?.length === 0
	) {
		return null;
	}

	return (
		<div
			{ ...useBlockProps.save( {
				className: clsx( 'is-loading', attributes.className, {
					[ `has-custom-width wp-block-button__width-${ attributes.width }` ]:
						attributes.width,
				} ),
			} ) }
		/>
	);
};

const v2 = {
	attributes: { ...blockAttributes, ...textAlignAttribute },
	// Without supports, the editor drops style attributes such as fontSize when it migrates the block.
	supports,
	save: () => null,
	isEligible: ( { textAlign }: BlockAttributes ) => !! textAlign,
	migrate: migrateTextAlign,
	apiVersion: 3,
};

const v1 = {
	attributes: {
		...blockAttributes,
		...textAlignAttribute,
		isDescendentOfQueryLoop: { type: 'boolean', default: false },
		isDescendentOfSingleProductBlock: {
			type: 'boolean',
			default: false,
		},
	},
	save,
	migrate: migrateTextAlign,
	apiVersion: 3,
};

const deprecated = [ v2, v1 ];

export default deprecated;
