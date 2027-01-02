/**
 * External dependencies
 */
import { useSelect } from '@wordpress/data';
import { pluginsStore } from '@woocommerce/data';
import { differenceWith } from 'lodash';

/**
 * Internal dependencies
 */
import { STORE_KEY } from '~/marketing/data-multichannel/constants';
import type { RecommendedChannel } from '~/marketing/data-multichannel/types';
import { getAdminSetting } from '~/utils/admin-settings';

type UseRecommendedChannels = {
	loading: boolean;
	data?: Array< RecommendedChannel >;
};

// Comes from PHP because the REST user capabilities report install_plugins
// for site admins on multisite, even though they can't install plugins.
const { canInstallPlugins = true } = getAdminSetting( 'marketing', {} );

export const useRecommendedChannels = (
	installingPlugins?: string[]
): UseRecommendedChannels => {
	return useSelect(
		( select ) => {
			if ( ! canInstallPlugins ) {
				return { loading: false, data: [] };
			}

			const { hasFinishedResolution, getRecommendedChannels } =
				select( STORE_KEY );
			const { data, error } = getRecommendedChannels() as {
				data?: RecommendedChannel[];
				error?: unknown;
			};

			const { getActivePlugins } = select( pluginsStore );
			const activePlugins = getActivePlugins();

			/**
			 * Retain pending activations in feed order until their registered-channel refresh finishes.
			 */
			const visibleRecommendedChannels =
				data &&
				differenceWith( data, activePlugins, ( a, b ) => {
					return (
						a.product === b &&
						! installingPlugins?.includes( a.product )
					);
				} );

			return {
				loading: ! hasFinishedResolution(
					'getRecommendedChannels',
					[]
				),
				data: visibleRecommendedChannels,
				error,
			};
		},
		[ installingPlugins ]
	);
};
