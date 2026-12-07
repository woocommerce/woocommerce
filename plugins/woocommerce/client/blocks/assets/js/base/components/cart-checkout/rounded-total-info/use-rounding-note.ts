/**
 * External dependencies
 */
import { useSelect } from '@wordpress/data';
import { cartStore } from '@woocommerce/block-data';

/**
 * The note that explains why a total doesn't add up from the prices shown, from the Store API cart.
 *
 * @param target A cart item key, or "subtotal".
 * @return The note's plain text, or null when the total adds up.
 */
export const useRoundingNote = ( target: string ): string | null =>
	useSelect(
		( select ) =>
			select( cartStore )
				.getCartData()
				.experimentalNotes?.find( ( note ) => note.target === target )
				?.message ?? null,
		[ target ]
	);
