/**
 * External dependencies
 */
import { dispatch } from '@wordpress/data';
import { OPTIONS_STORE_NAME } from '@woocommerce/data';
import type { MouseEvent } from 'react';

/**
 * Marks "Customize your store" as done, then follows the link.
 */
export const completeTaskThenNavigate = async (
	event: MouseEvent< HTMLElement >,
	href: string
) => {
	const opensNewTab = event.metaKey || event.ctrlKey || event.shiftKey;

	if ( ! opensNewTab ) {
		event.preventDefault();
	}

	const saved = dispatch( OPTIONS_STORE_NAME ).updateOptions( {
		woocommerce_admin_customize_store_completed: 'yes',
	} );

	if ( ! opensNewTab ) {
		// Leaving the page before this finishes could cancel the save.
		await saved;
		window.location.href = href;
	}
};
