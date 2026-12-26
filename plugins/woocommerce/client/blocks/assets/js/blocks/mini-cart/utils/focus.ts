/**
 * Internal dependencies
 */
import { getFocusableElements } from '../../../utils/get-focusable-elements';

/**
 * Element to focus when a cart item is removed, so focus stays in the Mini-Cart drawer.
 *
 * @param removeButton The remove button of the item being removed.
 * @return The next or previous item's remove button, else the drawer's first focusable element.
 */
export function getFocusTargetAfterRemoval(
	removeButton?: HTMLElement | null
): HTMLElement | undefined {
	const focusableElements = getFocusableElements(
		removeButton?.closest< HTMLElement >( '.wc-block-mini-cart__drawer' )
	);
	const removeButtons = focusableElements.filter( ( element ) =>
		element.matches( '.wc-block-cart-item__remove-link' )
	);
	const index = removeButton ? removeButtons.indexOf( removeButton ) : -1;

	return (
		( index >= 0 &&
			( removeButtons[ index + 1 ] || removeButtons[ index - 1 ] ) ) ||
		focusableElements[ 0 ]
	);
}
