/**
 * Script module of the `bacs` collection: `@woocommerce/entity-fields/bacs`.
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
import { fieldExtensions as accounts } from './accounts/field';
import type { BacsSettings } from './types';

const fields: FieldsScriptParts< BacsSettings > = {
	instructions,
	enable_for_methods: getEnableForMethods( 'woo_settings_payments', 'bacs' ),
	enable_for_virtual: enableForVirtual,
	accounts,
};

export default fields;
