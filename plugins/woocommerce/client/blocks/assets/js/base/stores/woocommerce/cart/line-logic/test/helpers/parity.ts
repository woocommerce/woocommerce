/**
 * Internal dependencies
 */
import type { SelectedAttributes } from '../../../../types';
import type {
	CartChange,
	Kind,
	PermissionList,
	PermissionName,
	Permissions,
	ProductData,
	QuantityTarget,
	ServerCart,
} from '../../types';
import parityCases from '../parity-cases.json';
import parityRecording from '../parity-recording.json';

/** A list allowing every value for every kind, written `"all"` in the cases. */
type ListSpec = 'all' | Record< string, readonly Kind[] >;

/** A parity case, as the case file holds it. */
export type ParityCase = {
	id: string;
	title: string;
	expect: 'computed' | 'cant-tell';
	group?: string;
	changes: { cantTell: string[]; batch?: number }[];
	targets?: Record<
		string,
		{ id: string; selectedAttributes: SelectedAttributes[] }
	>;
	replays?: {
		permissions:
			| 'all'
			| null
			| {
					properties: ListSpec;
					lines?: Record< string, ListSpec >;
					productTypes?: Record< string, ListSpec >;
			  };
		expect: Record< string, string >;
		prefixes?: Record< string, Record< string, string > >;
	}[];
};

/** A parity case's answers, as the PHP test records them from the Store API. */
export type RecordedCase = {
	refs: {
		products: Record< string, number >;
		lines: Record< string, string >;
	};
	products: ProductData;
	cart: ServerCart;
	changes: { change: CartChange; status: number; cart: ServerCart }[];
};

export const cases = ( parityCases as unknown as { cases: ParityCase[] } )
	.cases;

const recording = parityRecording as unknown as {
	formulas: Record< Kind, PermissionName[] >;
	cases: Record< string, RecordedCase >;
};

/** The server model's formulas table: for each kind, the values it lists. */
export const formulas = recording.formulas;

/**
 * A case's recorded answers.
 *
 * @param parityCase The case.
 * @return The answers.
 */
export const getRecorded = ( parityCase: ParityCase ): RecordedCase => {
	const recorded = recording.cases[ parityCase.id ];
	if ( ! recorded ) {
		throw new Error(
			`The recording has no answers for the parity case "${ parityCase.id }".`
		);
	}
	return recorded;
};

const ALL_KINDS: readonly Kind[] = [
	'add_new',
	'add_existing',
	'update',
	'remove',
];

const ALL: PermissionList = {
	items: ALL_KINDS,
	'items.*.quantity': ALL_KINDS,
	'items.*.parent_item_key': ALL_KINDS,
	items_count: ALL_KINDS,
};

const getList = ( spec: ListSpec ): PermissionList =>
	spec === 'all' ? ALL : spec;

/**
 * A replay's permissions, with line references resolved to keys.
 *
 * @param spec     The permissions, as the case holds them.
 * @param recorded The case's answers.
 * @return The permissions.
 */
export const getPermissions = (
	spec: NonNullable< ParityCase[ 'replays' ] >[ number ][ 'permissions' ],
	recorded: RecordedCase
): Permissions | null => {
	if ( spec === null ) {
		return null;
	}
	if ( spec === 'all' ) {
		return { properties: ALL };
	}
	const mapLists = ( lists: Record< string, ListSpec >, isLines: boolean ) =>
		Object.fromEntries(
			Object.entries( lists ).map( ( [ key, list ] ) => [
				isLines ? recorded.refs.lines[ key.slice( 1 ) ] : key,
				getList( list ),
			] )
		);
	return {
		properties: getList( spec.properties ),
		...( spec.lines ? { lines: mapLists( spec.lines, true ) } : {} ),
		...( spec.productTypes
			? { productTypes: mapLists( spec.productTypes, false ) }
			: {} ),
	};
};

/**
 * The targets whose quantity in the cart the tests check, by value name:
 * every product of the case without a selection, and the case's named
 * targets.
 *
 * @param parityCase The case.
 * @param recorded   The case's answers.
 * @return The targets.
 */
export const getTargets = (
	parityCase: ParityCase,
	recorded: RecordedCase
): Record< string, QuantityTarget > => ( {
	...Object.fromEntries(
		Object.entries( recorded.refs.products ).map( ( [ ref, id ] ) => [
			`quantityInCart:${ ref }`,
			{ id },
		] )
	),
	...Object.fromEntries(
		Object.entries( parityCase.targets ?? {} ).map(
			( [ name, { id, selectedAttributes } ] ) => [
				`quantityInCart:${ name }`,
				{
					id: recorded.refs.products[ id.slice( 1 ) ],
					selectedAttributes,
				},
			]
		)
	),
} );

/** The values the logic gives per server line. */
export const LINE_VALUES = [ 'quantities', 'parents' ] as const;

export type LineValue = ( typeof LINE_VALUES )[ number ];

/**
 * A line value in a Store API cart: a line's quantity or the key of the line
 * it names as its parent, `null` when the cart doesn't hold the line.
 *
 * @param cart  The cart.
 * @param key   The line's key.
 * @param value The value.
 * @return The value.
 */
export const readLineValue = (
	cart: ServerCart,
	key: string,
	value: LineValue
): number | string | null => {
	const item = cart.items.find( ( candidate ) => candidate.key === key );
	if ( ! item ) {
		return null;
	}
	return value === 'quantities'
		? item.quantity
		: ( item.parent_item_key ?? null );
};

/**
 * A line value's name: `quantity:<line>` or `parent:<line>` for a line of
 * the starting cart, and `line <key> <value>` for one a change created.
 *
 * @param recorded The case's answers.
 * @param key      The line's key.
 * @param value    The value.
 * @return The name.
 */
export const getLineValueName = (
	recorded: RecordedCase,
	key: string,
	value: LineValue
): string => {
	const ref = Object.keys( recorded.refs.lines ).find(
		( candidate ) => recorded.refs.lines[ candidate ] === key
	);
	return ref === undefined
		? `line ${ key } ${ value }`
		: `${ value === 'quantities' ? 'quantity' : 'parent' }:${ ref }`;
};

/**
 * Whether two recorded cases, at a number of changes, give the logic the
 * same inputs: the cart before, the product data and the changes.
 *
 * @param a      A case's answers.
 * @param b      Another case's answers.
 * @param from   How many changes the carts are after.
 * @param length How many changes follow.
 * @return Whether the inputs are the same.
 */
export const haveSameInputs = (
	a: RecordedCase,
	b: RecordedCase,
	from: number,
	length: number
): boolean => {
	const inputs = ( recorded: RecordedCase ) =>
		recorded.changes.length < from + length
			? null
			: JSON.stringify( [
					from ? recorded.changes[ from - 1 ].cart : recorded.cart,
					recorded.products,
					recorded.changes
						.slice( from, from + length )
						.map( ( { change } ) => change ),
				] );
	return inputs( a ) !== null && inputs( a ) === inputs( b );
};
