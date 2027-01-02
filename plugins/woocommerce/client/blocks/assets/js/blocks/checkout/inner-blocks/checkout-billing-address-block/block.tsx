/**
 * External dependencies
 */
import { Fragment, useEffect } from '@wordpress/element';
import {
	useCheckoutAddress,
	useCustomerData,
	useEditorContext,
	noticeContexts,
} from '@woocommerce/base-context';
import Noninteractive from '@woocommerce/base-components/noninteractive';
import { StoreNoticesContainer } from '@woocommerce/blocks-components';
import { ShippingAddress } from '@woocommerce/settings';

/**
 * Internal dependencies
 */
import CustomerAddress from './customer-address';

const Block = (): JSX.Element => {
	const {
		defaultFields,
		billingAddress,
		setShippingAddress,
		forcedBillingAddress,
		useBillingAsShipping,
	} = useCheckoutAddress();
	const { isEditor } = useEditorContext();
	const { isInitialized } = useCustomerData();

	// Syncs shipping address with billing address if "Force shipping to the customer billing address" is enabled.
	// This runs each time the cart has loaded: changes made before that are overwritten by the cart response and never
	// sent, so shipping and tax would stay calculated for the saved shipping address.
	useEffect( () => {
		if ( ! isInitialized ) {
			return;
		}

		if ( forcedBillingAddress ) {
			const { email, ...addressValues } = billingAddress;
			const syncValues: Partial< ShippingAddress > = {
				...addressValues,
			};

			if ( defaultFields?.phone?.hidden ) {
				delete syncValues.phone;
			}

			if ( defaultFields?.company?.hidden ) {
				delete syncValues.company;
			}

			setShippingAddress( syncValues );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ isInitialized ] );

	const WrapperComponent = isEditor ? Noninteractive : Fragment;
	const noticeContext = useBillingAsShipping
		? [ noticeContexts.BILLING_ADDRESS, noticeContexts.SHIPPING_ADDRESS ]
		: [ noticeContexts.BILLING_ADDRESS ];

	return (
		<>
			<StoreNoticesContainer context={ noticeContext } />
			<WrapperComponent>
				<CustomerAddress />
			</WrapperComponent>
		</>
	);
};

export default Block;
