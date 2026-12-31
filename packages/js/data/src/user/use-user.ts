/**
 * External dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { store } from './';
import { WCUser } from './types';

/**
 * Custom react hook for shortcut methods around user.
 *
 * This is a wrapper around @wordpress/core-data's getCurrentUser().
 */
export const useUser = () => {
	const userData = useSelect( ( select ) => {
		// eslint-disable-next-line @typescript-eslint/ban-ts-comment
		// @ts-ignore
		const { getCurrentUser, hasStartedResolution, hasFinishedResolution } =
			select( store );

		return {
			isRequesting:
				hasStartedResolution( 'getCurrentUser', [] ) &&
				! hasFinishedResolution( 'getCurrentUser', [] ),
			// We register additional user data in backend so we need to use a type assertion here for WC user.
			user: getCurrentUser() as WCUser,
			getCurrentUser,
		};
	}, [] );

	const currentUserCan = ( capability: string ) => {
		if ( userData.user?.is_super_admin ) {
			return true;
		}

		// Before it resolves, core-data's current user is `{}`, with no
		// capabilities to read.
		return Boolean( userData.user?.capabilities?.[ capability ] );
	};

	return {
		currentUserCan,
		user: userData.user,
		isRequesting: userData.isRequesting,
	};
};
