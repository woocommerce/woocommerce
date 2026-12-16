/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { useEditorContext, noticeContexts } from '@woocommerce/base-context';
import { StoreNoticesContainer } from '@woocommerce/blocks-components';
import { CURRENT_USER_IS_ADMIN } from '@woocommerce/settings';
import { checkoutStore, paymentStore } from '@woocommerce/block-data';
import { useSelect } from '@wordpress/data';
import { Skeleton } from '@woocommerce/base-components/skeleton';
import { useDelayedSkeleton } from '@woocommerce/base-components/delayed-content-with-skeleton';
import clsx from 'clsx';

/**
 * Internal dependencies
 */
import ExpressPaymentMethods from '../express-payment-methods';
import './style.scss';
import { getExpressPaymentMethodsState } from './express-payment-methods-helpers';

const CheckoutExpressPayment = () => {
	const {
		isCalculating,
		isProcessing,
		isAfterProcessing,
		isBeforeProcessing,
		isComplete,
		hasError,
		availableExpressPaymentMethods = {},
		expressPaymentMethodsInitialized,
		isExpressPaymentMethodActive,
		registeredExpressPaymentMethods = {},
	} = useSelect( ( select ) => {
		const checkout = select( checkoutStore );
		const payment = select( paymentStore );
		return {
			isCalculating: checkout.isCalculating(),
			isProcessing: checkout.isProcessing(),
			isAfterProcessing: checkout.isAfterProcessing(),
			isBeforeProcessing: checkout.isBeforeProcessing(),
			isComplete: checkout.isComplete(),
			hasError: checkout.hasError(),
			availableExpressPaymentMethods:
				payment.getAvailableExpressPaymentMethods(),
			expressPaymentMethodsInitialized:
				payment.expressPaymentMethodsInitialized(),
			isExpressPaymentMethodActive:
				payment.isExpressPaymentMethodActive(),
			registeredExpressPaymentMethods:
				payment.getRegisteredExpressPaymentMethods(),
		};
	}, [] );
	const { isEditor } = useEditorContext();

	const {
		hasRegisteredExpressPaymentMethods,
		hasRegisteredNotInitializedExpressPaymentMethods,
		hasNoValidRegisteredExpressPaymentMethods,
		availableExpressPaymentsCount,
	} = getExpressPaymentMethodsState( {
		availableExpressPaymentMethods,
		expressPaymentMethodsInitialized,
		registeredExpressPaymentMethods,
	} );

	// The skeleton is only for initial load, while registered methods have not yet
	// initialized. It must not replace the buttons during recalculation (e.g. after
	// an address change): unmounting them swallows the shopper's first click if they
	// click while the skeleton is shown, so they stay mounted (dimmed, aria-busy)
	// while recalculating instead.
	const isLoading = useDelayedSkeleton(
		hasRegisteredNotInitializedExpressPaymentMethods
	);
	const isRecalculating =
		isCalculating && ! hasRegisteredNotInitializedExpressPaymentMethods;

	if (
		! hasRegisteredExpressPaymentMethods ||
		hasNoValidRegisteredExpressPaymentMethods
	) {
		// Make sure errors are shown in the editor and for admins. For example,
		// when a payment method fails to register.
		if ( isEditor || CURRENT_USER_IS_ADMIN ) {
			return (
				<StoreNoticesContainer
					context={ noticeContexts.EXPRESS_PAYMENTS }
				/>
			);
		}
		return null;
	}

	// Set disabled state for express payment methods when
	// checkout is processing or an express payment method is active
	const isAreaDisabled =
		isProcessing ||
		isAfterProcessing ||
		isBeforeProcessing ||
		( isComplete && ! hasError ) ||
		isExpressPaymentMethodActive;

	// We show the skeleton only on initial load, while the express payment
	// methods are not initialized. During recalculation the buttons stay mounted.
	const showSkeleton = isLoading;

	return (
		<>
			<div
				className={ clsx(
					'wc-block-components-express-payment',
					'wc-block-components-express-payment--checkout',
					{
						'wc-block-components-express-payment--recalculating':
							isRecalculating && ! isAreaDisabled,
						'wc-block-components-express-payment--disabled':
							isAreaDisabled,
					}
				) }
				aria-disabled={ isAreaDisabled }
				aria-live="polite"
				{ ...( isRecalculating && ! isAreaDisabled && {
					'aria-busy': true,
				} ) }
				{ ...( isAreaDisabled && {
					'aria-busy': true,
					'aria-label': __(
						'Processing express checkout',
						'woocommerce'
					),
				} ) }
			>
				<div className="wc-block-components-express-payment__title-container">
					<h2 className="wc-block-components-express-payment__title">
						{ hasRegisteredNotInitializedExpressPaymentMethods ? (
							<Skeleton
								width="127px"
								height="20px"
								ariaMessage={ __(
									'Loading express payment area…',
									'woocommerce'
								) }
							/>
						) : (
							// eslint-disable-next-line @wordpress/i18n-no-flanking-whitespace
							__( ' Express Checkout', 'woocommerce' )
						) }
					</h2>
				</div>
				<div className="wc-block-components-express-payment__content">
					<StoreNoticesContainer
						context={ noticeContexts.EXPRESS_PAYMENTS }
					/>
					{ showSkeleton ? (
						<ul className="wc-block-components-express-payment__event-buttons">
							{ Array.from( {
								length: availableExpressPaymentsCount,
							} ).map( ( _, index ) => (
								<li key={ index }>
									<Skeleton
										height="48px"
										ariaMessage={ __(
											'Loading express payment method…',
											'woocommerce'
										) }
									/>
								</li>
							) ) }
						</ul>
					) : (
						<ExpressPaymentMethods />
					) }
				</div>
			</div>
			<div className="wc-block-components-express-payment-continue-rule wc-block-components-express-payment-continue-rule--checkout">
				{ __( 'Or continue below', 'woocommerce' ) }
			</div>
		</>
	);
};

export default CheckoutExpressPayment;
