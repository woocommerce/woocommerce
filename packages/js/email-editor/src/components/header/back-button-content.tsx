/**
 * External dependencies
 */
import { Button } from '@wordpress/components';
import { __, isRTL } from '@wordpress/i18n';
import { chevronLeft, chevronRight } from '@wordpress/icons';
import { applyFilters } from '@wordpress/hooks';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { BackButton } from '../../private-apis';
import { recordEvent } from '../../events';
import { storeName } from '../../store';

function useCloseAction() {
	const { urls } = useSelect(
		( select ) => ( {
			urls: select( storeName ).getUrls(),
		} ),
		[]
	);

	return () => {
		recordEvent( 'header_close_button_clicked' );
		const defaultAction = () => {
			if ( ! urls.back ) {
				return;
			}
			try {
				// Resolve against the full current URL so relative paths
				// keep the same meaning as a direct location assignment.
				const backUrl = new URL( urls.back, window.location.href );
				// Only navigate to web URLs so schemes like javascript:
				// cannot reach window.location.
				if ( [ 'http:', 'https:' ].includes( backUrl.protocol ) ) {
					window.location.href = backUrl.href;
				}
			} catch {
				// Do not navigate to an invalid URL.
			}
		};
		const action = applyFilters(
			'woocommerce_email_editor_close_action_callback',
			defaultAction
		);
		( typeof action === 'function' ? action : defaultAction )();
	};
}

/**
 * Back button rendered as a plain chevron matching core.
 */
const DefaultBackButtonContent = () => {
	const onClose = useCloseAction();

	return (
		<Button
			size="compact"
			icon={ isRTL() ? chevronRight : chevronLeft }
			label={ __( 'Close editor', __i18n_text_domain__ ) }
			showTooltip
			tooltipPosition="middle right"
			onClick={ onClose }
		/>
	);
};

export const BackButtonContent = () => {
	const BackButtonUsedContent = applyFilters(
		'woocommerce_email_editor_close_content',
		DefaultBackButtonContent
	) as React.ComponentType;

	return (
		<BackButton>
			{ ( { length } ) => length <= 1 && <BackButtonUsedContent /> }
		</BackButton>
	);
};
