/**
 * Internal dependencies
 */
import { getFocusableElements } from '../../../utils/get-focusable-elements';

const ROW_SELECTOR = 'tr.wc-block-cart-items__row';

const findSiblingRow = (
	row: Element,
	direction: 'nextElementSibling' | 'previousElementSibling'
): HTMLElement | undefined => {
	let sibling = row[ direction ];
	while ( sibling ) {
		if (
			sibling instanceof HTMLElement &&
			sibling.matches( ROW_SELECTOR ) &&
			! sibling.hidden
		) {
			return sibling;
		}
		sibling = sibling[ direction ];
	}
	return undefined;
};

/**
 * Element to focus when a cart item is removed, so focus stays in the Mini-Cart drawer.
 *
 * @param removeButton The remove button of the item being removed.
 * @return The next or previous item row, else the drawer's first focusable element.
 */
export function getFocusTargetAfterRemoval(
	removeButton?: HTMLElement | null
): HTMLElement | undefined {
	const row = removeButton?.closest( ROW_SELECTOR );
	const siblingRow =
		row &&
		( findSiblingRow( row, 'nextElementSibling' ) ||
			findSiblingRow( row, 'previousElementSibling' ) );

	return (
		siblingRow ||
		getFocusableElements(
			removeButton?.closest< HTMLElement >(
				'.wc-block-mini-cart__drawer'
			)
		)[ 0 ]
	);
}
