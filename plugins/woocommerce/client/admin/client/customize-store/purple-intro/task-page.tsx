/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import {
	WooHeaderNavigationItem,
	WooHeaderPageTitle,
} from '@woocommerce/admin-layout';
import type { ReactNode } from 'react';

/**
 * Internal dependencies
 */
import { BackButton } from '~/task-lists/components/back-button';

export const TaskPage = ( { children }: { children?: ReactNode } ) => {
	const title = __( 'Customize your store', 'woocommerce' );

	return (
		<>
			<WooHeaderNavigationItem>
				<BackButton title={ title } />
			</WooHeaderNavigationItem>
			<WooHeaderPageTitle>{ title }</WooHeaderPageTitle>
			<div className="woocommerce-purple-intro">{ children }</div>
		</>
	);
};
