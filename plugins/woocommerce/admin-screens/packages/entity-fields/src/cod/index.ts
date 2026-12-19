/**
 * Script module of the `cod` collection: `@woocommerce/entity-fields/cod`.
 *
 * The fields' data is in their `field.php` files. This module adds the parts PHP can't describe.
 */

/**
 * Internal dependencies
 */
import type { FieldsScriptParts } from '../types';
import {
	enableForVirtual,
	getEnableForMethods,
	instructions,
} from '../offline/fields';
import type { OfflineGatewaySettings } from '../offline/types';

const fields: FieldsScriptParts< OfflineGatewaySettings > = {
	instructions,
	enable_for_methods: getEnableForMethods( 'woo_settings_payments', 'cod' ),
	enable_for_virtual: enableForVirtual,
};

export default fields;
