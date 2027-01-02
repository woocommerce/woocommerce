/**
 * External dependencies
 */
import { useSelect } from '@wordpress/data';
import { cartStore } from '@woocommerce/block-data';

/**
 * The note that explains why a line total doesn't add up from the unit price shown, from the Store API cart.
 *
 * @param cartItemKey The cart item key.
 * @return The note's plain text, or null when the line adds up.
 */
export const useRoundingNote = ( cartItemKey: string ): string | null =>
	useSelect(
		( select ) =>
			select( cartStore )
				.getCartData()
				.experimentalNotes?.find(
					( note ) => note.target === cartItemKey
				)?.message ?? null,
		[ cartItemKey ]
	);
