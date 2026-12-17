/**
 * External dependencies
 */
import { decodeEntities } from '@wordpress/html-entities';
import { type RecommendedPaymentMethod } from '@woocommerce/data';
import { ToggleControl } from '@wordpress/components';
import { useRef } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import { Notice, Tooltip, VisuallyHidden } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import sanitizeHTML from '~/lib/sanitize-html';
import { shouldRenderPaymentMethodInMainList } from '~/settings-payments/utils';

type PaymentMethodListItemProps = {
	/**
	 * The recommended payment method to display.
	 */
	method: RecommendedPaymentMethod;
	/**
	 * Current state of payment methods, mapping method IDs to their enabled status.
	 */
	paymentMethodsState: Record< string, boolean >;
	/**
	 * Callback to update the state of payment methods. Receives a new state object as a parameter.
	 */
	setPaymentMethodsState: ( state: Record< string, boolean > ) => void;
	/**
	 * Indicates whether the payment methods list is currently expanded.
	 */
	isExpanded: boolean;
	/**
	 * The pre-calculated initial visibility status passed from the parent.
	 * If undefined, the component calculates its own initial visibility.
	 */
	initialVisibilityStatus?: boolean | null;
	/**
	 * Indicates whether this payment method is currently being saved.
	 */
	isLoading?: boolean;
};

/**
 * A component that renders a recommended payment method as a list item.
 * Displays the payment method's icon, title, description, and a toggle control to enable or disable it.
 */
export const PaymentMethodListItem = ( {
	method,
	paymentMethodsState,
	setPaymentMethodsState,
	isExpanded,
	initialVisibilityStatus,
	isLoading = false,
	...props
}: PaymentMethodListItemProps ) => {
	// Internal ref for fallback mechanism when prop is not provided
	const shouldRenderInMainListRef = useRef< boolean | null >( null );

	// Fallback: Calculate initial visibility internally if prop is not provided
	if ( initialVisibilityStatus === undefined ) {
		// Only initialize the ref once the state for this method is available.
		if (
			shouldRenderInMainListRef.current === null &&
			paymentMethodsState[ method.id ] !== undefined
		) {
			shouldRenderInMainListRef.current =
				shouldRenderPaymentMethodInMainList(
					method,
					paymentMethodsState[ method.id ]
				);
		}
	}

	// Determine final rendering decision:
	// Prioritize the prop if provided, otherwise use the internal ref state.
	const baseVisibility =
		initialVisibilityStatus !== undefined
			? ( initialVisibilityStatus ?? false )
			: ( shouldRenderInMainListRef.current ?? false );

	const shouldRender = isExpanded || baseVisibility;
	const isRequired = method.required ?? false;
	const isAppleGoogle = method.id === 'apple_google';

	if ( ! shouldRender ) {
		return null;
	}

	// Both the wrapper's name and the tooltip text. Screen readers reach the
	// wrapper by Tab, away from the title, so it names the method.
	const requiredLabel = isRequired
		? sprintf(
				/* translators: %s: Payment method name, e.g. "Credit/debit card". */
				__( '%s is required and can’t be turned off.', 'woocommerce' ),
				decodeEntities( method.title )
			)
		: '';

	// The combined Apple Pay and Google Pay row toggles both methods at once.
	const toggleLabel =
		isAppleGoogle && method.extraTitle
			? sprintf(
					/* translators: 1: first payment method title, e.g. Apple Pay. 2: second payment method title, e.g. Google Pay. */
					_x(
						'%1$s and %2$s',
						'two payment method names, used as a switch label for screen readers',
						'woocommerce'
					),
					decodeEntities( method.title ),
					decodeEntities( method.extraTitle )
				)
			: decodeEntities( method.title );

	const toggle = (
		<ToggleControl
			checked={ paymentMethodsState[ method.id ] ?? false }
			onChange={ ( isChecked: boolean ) => {
				setPaymentMethodsState( {
					...paymentMethodsState,
					[ method.id ]: isChecked,
				} );
			} }
			disabled={ isRequired || isLoading }
			label={
				<VisuallyHidden render={ <span /> }>
					{ toggleLabel }
				</VisuallyHidden>
			}
		/>
	);

	return (
		<div
			id={ method.id }
			className="woocommerce-list__item woocommerce-list__item-enter-done"
			{ ...props }
		>
			<div className="woocommerce-list__item-inner">
				{ /* Default layout for regular payment methods */ }
				{ ! isAppleGoogle && (
					<>
						<div className="woocommerce-list__item-before">
							<img
								src={ method.icon }
								alt={ method.title + ' logo' }
							/>
						</div>
						<div className="woocommerce-list__item-text">
							<span className="woocommerce-list__item-title">
								{ method.title }
								{ method.notice?.badge && (
									<span
										className="woocommerce-list__item-notice-badge"
										data-testid="payment-method-notice-badge"
									>
										{ method.notice.badge }
									</span>
								) }
							</span>
							<span
								className="woocommerce-list__item-content"

								dangerouslySetInnerHTML={ sanitizeHTML(
									decodeEntities( method.description )
								) }
							/>
						</div>
					</>
				) }
				{ /* Special layout for "apple_google" payment methods */ }
				{ isAppleGoogle && (
					<div className="woocommerce-list__item-multi">
						<div className="woocommerce-list__item-multi-row multi-row-space">
							<div className="woocommerce-list__item-before">
								<img
									src={ method.icon }
									alt={ method.title + ' logo' }
								/>
							</div>
							<div className="woocommerce-list__item-text">
								<span className="woocommerce-list__item-title">
									{ method.title }
									{ method.notice?.badge && (
										<span
											className="woocommerce-list__item-notice-badge"
											data-testid="payment-method-notice-badge"
										>
											{ method.notice.badge }
										</span>
									) }
								</span>
								<span
									className="woocommerce-list__item-content"

									dangerouslySetInnerHTML={ sanitizeHTML(
										decodeEntities( method.description )
									) }
								/>
							</div>
						</div>
						<div className="woocommerce-list__item-multi-row">
							<div className="woocommerce-list__item-before">
								<img
									src={ method.extraIcon }
									alt={ method.extraTitle + ' logo' }
								/>
							</div>
							<div className="woocommerce-list__item-text">
								<span className="woocommerce-list__item-title">
									{ method.extraTitle }
								</span>
								<span
									className="woocommerce-list__item-content"

									dangerouslySetInnerHTML={ sanitizeHTML(
										decodeEntities(
											method.extraDescription ?? ''
										)
									) }
								/>
							</div>
						</div>
					</div>
				) }
				<div className="woocommerce-list__item-after">
					<div className="woocommerce-list__item-after__actions wc-settings-prevent-change-event">
						{ isRequired ? (
							<Tooltip.Root>
								{ /* The disabled toggle can't take hover or focus, so the wrapper does. */ }
								<Tooltip.Trigger
									render={
										<span
											className="woocommerce-list__item-required-toggle"
											role="group"
										/>
									}
									tabIndex={ 0 }
									aria-label={ requiredLabel }
								>
									{ toggle }
								</Tooltip.Trigger>
								<Tooltip.Popup>{ requiredLabel }</Tooltip.Popup>
							</Tooltip.Root>
						) : (
							toggle
						) }
					</div>
				</div>
			</div>
			{ method.notice?.message &&
				( paymentMethodsState[ method.id ] ?? false ) && (
					<Notice.Root
						className="woocommerce-list__item-notice-info"
						data-testid="payment-method-notice-info"
						intent="info"
						spokenMessage={ decodeEntities(
							method.notice.message
						) }
					>
						<Notice.Description>
							{ decodeEntities( method.notice.message ) }
						</Notice.Description>
						{ method.notice.link_url && method.notice.link_text && (
							<Notice.Actions>
								<Notice.ActionLink
									href={ method.notice.link_url }
									openInNewTab
									rel="noopener noreferrer"
								>
									{ decodeEntities(
										method.notice.link_text
									) }
								</Notice.ActionLink>
							</Notice.Actions>
						) }
					</Notice.Root>
				) }
		</div>
	);
};
