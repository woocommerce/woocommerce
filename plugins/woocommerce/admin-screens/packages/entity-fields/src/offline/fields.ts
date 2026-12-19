/**
 * External dependencies
 */
import { store as coreStore } from '@wordpress/core-data';
import { resolveSelect } from '@wordpress/data';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * Internal dependencies
 */
import type { FieldsScriptParts } from '../types';
import { editSetting, getSettingValue } from './settings';
import type { OfflineGatewaySettings, ShippingMethodOptions } from './types';

/**
 * List the shipping method options as one flat list. Each label already names its method.
 */
export function getShippingMethodElements(
	options: ShippingMethodOptions
): { value: string; label: string }[] {
	return Object.values( options ).flatMap( ( methods ) =>
		Object.entries( methods ).map( ( [ value, label ] ) => ( {
			value,
			label: decodeEntities( label ),
		} ) )
	);
}

/**
 * JavaScript parts for the `instructions` field shared by all offline payment methods.
 */
export const instructions: FieldsScriptParts< OfflineGatewaySettings >[ string ] =
	{
		getValue: ( { item } ) => {
			const value = getSettingValue( item.settings.instructions );
			return typeof value === 'string' ? value : '';
		},
		setValue: ( { item, value } ) =>
			editSetting(
				item.settings,
				'instructions',
				typeof value === 'string' ? value : ''
			),
	};

/**
 * JavaScript parts for the `enable_for_methods` field of a gateway.
 *
 * The options come with the gateway's saved record, which the page has already loaded.
 */
export function getEnableForMethods(
	kind: string,
	name: string
): FieldsScriptParts< OfflineGatewaySettings >[ string ] {
	return {
		getElements: async () => {
			const record = ( await resolveSelect( coreStore ).getEntityRecord(
				kind,
				name,
				name
			) ) as OfflineGatewaySettings | undefined;
			const setting = record?.settings.enable_for_methods;
			return getShippingMethodElements(
				setting && ! Array.isArray( setting )
					? ( setting.options ?? {} )
					: {}
			);
		},
		getValue: ( { item } ) => {
			const value = getSettingValue( item.settings.enable_for_methods );
			return Array.isArray( value ) ? ( value as string[] ) : [];
		},
		setValue: ( { item, value } ) =>
			editSetting(
				item.settings,
				'enable_for_methods',
				Array.isArray( value ) ? value : []
			),
	};
}

/**
 * JavaScript parts for the `enable_for_virtual` field shared by all offline payment methods.
 */
export const enableForVirtual: FieldsScriptParts< OfflineGatewaySettings >[ string ] =
	{
		// Like the gateway, treat a missing setting as its "yes" default.
		getValue: ( { item } ) =>
			( getSettingValue( item.settings.enable_for_virtual ) ?? 'yes' ) ===
			'yes',
		setValue: ( { item, value } ) =>
			editSetting(
				item.settings,
				'enable_for_virtual',
				value ? 'yes' : 'no'
			),
	};
