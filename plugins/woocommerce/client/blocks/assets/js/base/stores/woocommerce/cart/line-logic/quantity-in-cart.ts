/**
 * Internal dependencies
 */
import { attributeNamesMatch } from '../../../../utils/variations/attribute-matching';
import type { LineAttribute } from './line-key';
import type { ProductData, QuantityTarget } from './types';

/** The fields of a cart line the Product Button's count reads. */
type CountedLine = {
	readonly id: number;
	readonly type: string;
	readonly parentKey: string | null;
	/** The line's attributes as the Store API shows them, or `null` when unknown. */
	readonly attributes: readonly LineAttribute[] | null;
};

/**
 * Whether a variation line's attributes match the shopper's selection, as
 * `doesCartItemMatchAttributes` decides it, with the parent's attributes taken
 * from the product data.
 *
 * @param line       The cart line.
 * @param attributes The line's attributes as the Store API shows them.
 * @param selection  The selected attributes.
 * @param products   The product data.
 * @return Whether they match.
 */
const matchesSelection = (
	line: CountedLine,
	attributes: readonly LineAttribute[],
	selection: NonNullable< QuantityTarget[ 'selectedAttributes' ] >,
	products: ProductData
): boolean => {
	if ( attributes.length !== selection.length ) {
		return false;
	}
	const parentId = products.productVariations[ line.id ]?.parent;
	const productAttributes =
		( parentId === undefined
			? undefined
			: products.products[ parentId ]?.attributes ) ?? [];

	return attributes.every( ( { attribute, value: termName } ) =>
		selection.some( ( selected ) => {
			const terms = productAttributes.find( ( candidate ) =>
				attributeNamesMatch( attribute, candidate.name )
			)?.terms;
			const termSlug =
				terms?.find( ( term ) => term.name === termName )?.slug ||
				termName;
			return (
				attributeNamesMatch( selected.attribute, attribute ) &&
				selected.value.toLowerCase() === termSlug.toLowerCase()
			);
		} )
	);
};

/**
 * Whether a line counts in a product's quantity in the cart, as
 * `getInCartQuantity` decides it: a line with the target's ID that names no
 * parent and, for a variation line when there is a selection, whose
 * attributes match it.
 *
 * @param line     The cart line.
 * @param target   The product or variation, and the selection if any.
 * @param products The product data.
 * @return Whether it counts, or `null` when its attributes are unknown.
 */
export const countsInQuantity = (
	line: CountedLine,
	target: QuantityTarget,
	products: ProductData
): boolean | null => {
	if ( line.id !== target.id || line.parentKey ) {
		return false;
	}
	if (
		target.selectedAttributes === undefined ||
		line.type !== 'variation'
	) {
		return true;
	}
	if ( line.attributes === null ) {
		return null;
	}
	return matchesSelection(
		line,
		line.attributes,
		target.selectedAttributes,
		products
	);
};
