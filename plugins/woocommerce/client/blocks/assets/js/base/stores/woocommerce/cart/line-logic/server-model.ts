/**
 * Internal dependencies
 */
import { getLineKey, readVariationAttributes } from './line-key';
import type { LineAttribute } from './line-key';
import { isAllowed } from './permissions';
import type { ChangeWay } from './permissions';
import { countsInQuantity } from './quantity-in-cart';
import { CANT_TELL } from './types';
import type {
	CartChange,
	Kind,
	Known,
	PermissionName,
	Permissions,
	ProductData,
	ProductInput,
	QuantityTarget,
	ServerCart,
} from './types';

/*
 * A model of what the Store API cart routes do when only WooCommerce's own
 * callbacks run on the cart's hooks. The inputs don't show every fact the
 * server's answer depends on, such as whether a product manages its stock or
 * whether the shopper entered a product's password. The model runs each
 * change once for each value of those facts the inputs admit, and each run is
 * a reading.
 */

/** A cart line in the model. */
export type ModelLine = {
	readonly key: string;
	readonly id: number;
	readonly type: string;
	readonly quantity: number;
	readonly parentKey: string | null;
	/** The line's attributes as the Store API shows them, `null` when unknown. */
	readonly attributes: readonly LineAttribute[] | null;
	readonly limits: {
		readonly minimum: number;
		readonly maximum: number;
		readonly multiple_of: number;
		readonly editable: boolean;
	};
	readonly soldIndividually: boolean;
	/** A variation line's parent product, `undefined` when unknown. */
	readonly parentId: number | undefined;
	readonly isServerLine: boolean;
};

/** A remaining stock the inputs bound but don't fix. */
type StockRange = { readonly min: number; readonly max: number };

type FactValue = boolean | string | StockRange;

/**
 * What a reading can't follow, after a change the model doesn't cover or a
 * change whose permissions don't allow a value. `quantities` and `parents`
 * hold the keys of the lines whose quantity or parent is unknown, `products`
 * the IDs that may have lines the reading doesn't hold, and `presence`
 * whether the server lines it holds may be gone and those it doesn't may be
 * back.
 */
type Unknowns = {
	readonly itemsCount: boolean;
	readonly items: boolean;
	readonly presence: boolean;
	readonly quantities: ReadonlySet< string > | 'all';
	readonly parents: ReadonlySet< string > | 'all';
	readonly products: ReadonlySet< number > | 'all';
};

/** The cart and the facts of one reading. */
export type World = {
	readonly lines: readonly ModelLine[];
	readonly itemsCount: number;
	readonly facts: Readonly< Record< string, FactValue > >;
	readonly unknowns: Unknowns | null;
};

/**
 * The values a change can change, were the server to accept it, and the ways
 * the server may apply it, which decide whether it may be predicted. Every
 * change can change `items_count`.
 */
export type Touch = {
	readonly ways: readonly ChangeWay[];
	readonly items: boolean;
	readonly quantities: ReadonlySet< string > | 'all';
	readonly parents: ReadonlySet< string > | 'all';
	readonly quantityInCart: ( target: QuantityTarget ) => boolean;
};

/** A reading after a change, and what the change touches in it. */
type Branch = { readonly world: World; readonly touch: Touch };

type Context = {
	readonly products: ProductData;
	readonly serverLines: ReadonlyMap< string, ModelLine >;
};

type StockMode = 'unmanaged' | 'own' | 'parent';

/**
 * The way the server applies a change on a line.
 *
 * @param kind    The kind of change.
 * @param lineKey The line's key.
 * @return The way, alone.
 */
const onLine = ( kind: Kind, lineKey: string ): ChangeWay[] => [
	{ kind, lineKey, productTypes: [] },
];

/**
 * The most readings the model keeps. An add that would need more is treated
 * as one it doesn't cover, so the work stays bounded whatever the inputs.
 */
const MAX_READINGS = 64;

/** Thrown when a reading needs a fact it hasn't fixed yet. */
class MissingFact {
	constructor(
		readonly name: string,
		readonly values: readonly FactValue[]
	) {}
}

const hasOwn = ( object: object, key: string ): boolean =>
	Object.prototype.hasOwnProperty.call( object, key );

/**
 * Reads a fact of the reading, or asks for a reading per possible value.
 *
 * @param world  The reading.
 * @param name   The fact.
 * @param values The values it can take.
 * @return Its value in this reading.
 */
const readFact = < T extends FactValue >(
	world: World,
	name: string,
	values: readonly T[]
): T => {
	if ( hasOwn( world.facts, name ) ) {
		return world.facts[ name ] as T;
	}
	if ( values.length === 1 ) {
		return values[ 0 ];
	}
	throw new MissingFact( name, values );
};

/**
 * Whether a stock pool's remaining stock is at least an amount, splitting
 * the reading when the inputs leave both answers open.
 *
 * @param world   The reading.
 * @param pool    The stock pool.
 * @param initial The range the product data admits for it.
 * @param amount  The amount.
 * @return Whether it remains.
 */
const hasStock = (
	world: World,
	pool: string,
	initial: StockRange,
	amount: number
): boolean => {
	const name = `stock:${ pool }`;
	const range = hasOwn( world.facts, name )
		? ( world.facts[ name ] as StockRange )
		: initial;
	if ( range.min >= amount ) {
		return true;
	}
	if ( range.max < amount ) {
		return false;
	}
	throw new MissingFact( name, [
		{ min: range.min, max: amount - 1 },
		{ min: amount, max: range.max },
	] );
};

/**
 * The remaining stock a maximum admits. A sold-individually product shows 1
 * whatever its stock. Otherwise the server shows the remaining stock of a
 * product that manages stock without backorders, and 9999 when nothing
 * limits it.
 *
 * @param maximum          The maximum the product data or the line shows.
 * @param soldIndividually Whether the product is sold individually.
 * @return Whether it may have no stock check, and the remaining stock if it has.
 */
const getStockProfile = (
	maximum: number,
	soldIndividually: boolean
): { canBeUnmanaged: boolean; remaining: StockRange } => {
	if ( soldIndividually ) {
		return { canBeUnmanaged: true, remaining: { min: 1, max: Infinity } };
	}
	return maximum === 9999
		? { canBeUnmanaged: true, remaining: { min: 9999, max: 9999 } }
		: { canBeUnmanaged: false, remaining: { min: maximum, max: maximum } };
};

/**
 * How a product or variation may manage its stock: not at all, on its own,
 * or, for a variation, through its parent, which then shows the same maximum.
 *
 * @param maximum          The maximum shown for it.
 * @param soldIndividually Whether it is sold individually.
 * @param isVariation      Whether it is a variation.
 * @param parent           The parent's product data, when known.
 * @return The modes.
 */
const getStockModes = (
	maximum: number,
	soldIndividually: boolean,
	isVariation: boolean,
	parent: ProductInput | undefined
): StockMode[] => {
	const modes: StockMode[] = [];
	if ( getStockProfile( maximum, soldIndividually ).canBeUnmanaged ) {
		modes.push( 'unmanaged' );
	}
	modes.push( 'own' );
	if (
		isVariation &&
		( parent === undefined ||
			soldIndividually ||
			parent.add_to_cart.maximum === maximum )
	) {
		modes.push( 'parent' );
	}
	return modes;
};

/**
 * The values a fact can take in a reading: its value when the reading has
 * fixed it, or every value it can take.
 *
 * @param world  The reading.
 * @param name   The fact.
 * @param values The values it can take.
 * @return The values.
 */
const getFactValues = < T extends FactValue >(
	world: World,
	name: string,
	values: readonly T[]
): readonly T[] =>
	hasOwn( world.facts, name ) ? [ world.facts[ name ] as T ] : values;

/**
 * Whether the server's stock check passes for an add, as
 * `CartController::validate_add_to_cart` runs it: the quantity of every line
 * that shares the product's stock, plus the added quantity, must not pass the
 * remaining stock. When every value of the facts the check reads gives the
 * same answer, the reading isn't split on them.
 *
 * @param world    The reading.
 * @param product  The added product or variation.
 * @param quantity The added quantity.
 * @param context  The model's inputs.
 * @return Whether it passes.
 */
const passesStockCheck = (
	world: World,
	product: ProductInput,
	quantity: number,
	context: Context
): boolean => {
	const { maximum } = product.add_to_cart;
	const isVariation = product.type === 'variation';
	const modeFact = `stock-mode:${ product.id }`;
	const modes = getStockModes(
		maximum,
		product.sold_individually,
		isVariation,
		isVariation ? context.products.products[ product.parent ] : undefined
	);
	const remaining = getStockProfile(
		maximum,
		product.sold_individually
	).remaining;
	const getPool = ( mode: StockMode ) =>
		mode === 'parent' ? `parent:${ product.parent }` : `${ product.id }`;

	let ownQuantity = 0;
	// The other variation lines that may share the parent's stock, with the
	// facts that decide whether they do.
	const siblings: {
		quantity: number;
		parentFact: string | null;
		modeFact: string;
		modes: StockMode[];
	}[] = [];
	for ( const line of world.lines ) {
		if ( line.id === product.id ) {
			ownQuantity += line.quantity;
		} else if (
			isVariation &&
			line.type === 'variation' &&
			line.limits.maximum === maximum &&
			line.soldIndividually === product.sold_individually &&
			( line.parentId === undefined || line.parentId === product.parent )
		) {
			siblings.push( {
				quantity: line.quantity,
				parentFact:
					line.parentId === undefined
						? `parent:${ line.id }:${ product.parent }`
						: null,
				modeFact: `stock-mode:${ line.id }`,
				modes: getStockModes(
					line.limits.maximum,
					line.soldIndividually,
					true,
					line.parentId === undefined
						? undefined
						: context.products.products[ line.parentId ]
				),
			} );
		}
	}

	// The answer in a mode, from the facts the reading has fixed, or
	// `undefined` when the facts it hasn't fixed leave it open.
	const settle = ( mode: StockMode ): boolean | undefined => {
		if ( mode === 'unmanaged' ) {
			return true;
		}
		let least = ownQuantity;
		let most = ownQuantity;
		if ( mode === 'parent' ) {
			for ( const sibling of siblings ) {
				const isSibling =
					sibling.parentFact === null
						? [ true ]
						: getFactValues( world, sibling.parentFact, [
								true,
								false,
							] );
				const siblingModes = getFactValues(
					world,
					sibling.modeFact,
					sibling.modes
				);
				if (
					isSibling.includes( true ) &&
					siblingModes.includes( 'parent' )
				) {
					most += sibling.quantity;
					if (
						! isSibling.includes( false ) &&
						siblingModes.length === 1
					) {
						least += sibling.quantity;
					}
				}
			}
		}
		const [ range ] = getFactValues( world, `stock:${ getPool( mode ) }`, [
			remaining,
		] ) as StockRange[];
		if ( range.min >= most + quantity ) {
			return true;
		}
		return range.max < least + quantity ? false : undefined;
	};
	const [ answer, ...otherAnswers ] = getFactValues(
		world,
		modeFact,
		modes
	).map( settle );
	if (
		answer !== undefined &&
		otherAnswers.every( ( other ) => other === answer )
	) {
		return answer;
	}

	const mode = readFact( world, modeFact, modes );
	if ( mode === 'unmanaged' ) {
		return true;
	}
	let inCart = ownQuantity;
	if ( mode === 'parent' ) {
		for ( const sibling of siblings ) {
			if (
				( sibling.parentFact === null ||
					readFact( world, sibling.parentFact, [ true, false ] ) ) &&
				readFact( world, sibling.modeFact, sibling.modes ) === 'parent'
			) {
				inCart += sibling.quantity;
			}
		}
	}
	return hasStock( world, getPool( mode ), remaining, inCart + quantity );
};

/**
 * Whether a quantity is a multiple of a step, as
 * `QuantityLimits::is_multiple_of` decides it.
 *
 * @param quantity   The quantity.
 * @param multipleOf The step.
 * @return Whether it is.
 */
const isMultipleOf = ( quantity: number, multipleOf: number ): boolean =>
	multipleOf > 0 &&
	Math.abs( quantity / multipleOf - Math.round( quantity / multipleOf ) ) <
		0.0001;

/**
 * Whether a line may hold a quantity, as
 * `QuantityLimits::validate_cart_item_quantity` checks it. A line that isn't
 * editable is rejected above its maximum like any other.
 *
 * @param quantity The quantity.
 * @param limits   The line's limits.
 * @return Whether the server accepts it.
 */
const isValidLineQuantity = (
	quantity: number,
	limits: ModelLine[ 'limits' ]
): boolean =>
	quantity >= limits.minimum &&
	quantity <= limits.maximum &&
	isMultipleOf( quantity, limits.multiple_of );

/**
 * The quantity of a new line, as `CartController::add_to_cart` limits it with
 * the product's add-to-cart limits.
 *
 * @param quantity The added quantity.
 * @param limits   The product's add-to-cart limits.
 * @return The line's quantity.
 */
const getNewLineQuantity = (
	quantity: number,
	limits: ProductInput[ 'add_to_cart' ]
): number => {
	const { minimum, maximum, multiple_of: multipleOf } = limits;
	const limited = Math.max(
		maximum ? Math.min( quantity, maximum ) : quantity,
		minimum
	);
	return multipleOf <= 0 || isMultipleOf( limited, multipleOf )
		? limited
		: Math.round( limited / multipleOf ) * multipleOf;
};

/**
 * The keys of the server cart's lines with one of some IDs, also those an
 * earlier change removed, which an add can create again with the same key.
 *
 * @param context The model's inputs.
 * @param ids     The line IDs.
 * @return The keys.
 */
const getServerKeys = (
	context: Context,
	ids: ReadonlySet< number > | 'all'
): ReadonlySet< string > | 'all' =>
	ids === 'all'
		? 'all'
		: new Set(
				[ ...context.serverLines.values() ]
					.filter( ( line ) => ids.has( line.id ) )
					.map( ( line ) => line.key )
			);

/**
 * A set holding a key when it is a server cart line's.
 *
 * @param context The model's inputs.
 * @param key     The key.
 * @return The set.
 */
const getServerKey = ( context: Context, key: string ): Set< string > =>
	new Set( context.serverLines.has( key ) ? [ key ] : [] );

const isQuantityUnknown = ( world: World, key: string ): boolean =>
	world.unknowns !== null &&
	( world.unknowns.quantities === 'all' ||
		world.unknowns.quantities.has( key ) );

const isParentUnknown = ( world: World, key: string ): boolean =>
	world.unknowns !== null &&
	( world.unknowns.parents === 'all' || world.unknowns.parents.has( key ) );

const union = < T >(
	a: ReadonlySet< T > | 'all',
	b: ReadonlySet< T > | 'all'
): ReadonlySet< T > | 'all' =>
	a === 'all' || b === 'all' ? 'all' : new Set( [ ...a, ...b ] );

/**
 * Marks what a reading can no longer follow.
 *
 * @param world    The reading.
 * @param unknowns What it can no longer follow, besides what it already can't.
 * @return The reading.
 */
const addUnknowns = ( world: World, unknowns: Partial< Unknowns > ): World => {
	const known: Unknowns = world.unknowns ?? {
		itemsCount: false,
		items: false,
		presence: false,
		quantities: new Set(),
		parents: new Set(),
		products: new Set(),
	};
	return {
		...world,
		unknowns: {
			itemsCount: known.itemsCount || !! unknowns.itemsCount,
			items: known.items || !! unknowns.items,
			presence: known.presence || !! unknowns.presence,
			quantities: union(
				known.quantities,
				unknowns.quantities ?? new Set()
			),
			parents: union( known.parents, unknowns.parents ?? new Set() ),
			products: union( known.products, unknowns.products ?? new Set() ),
		},
	};
};

/**
 * Sets a line's quantity. When the line's quantity was unknown, so is
 * `items_count` after it.
 *
 * @param world    The reading.
 * @param line     The line.
 * @param quantity Its new quantity.
 * @return The reading after the change.
 */
const setQuantity = (
	world: World,
	line: ModelLine,
	quantity: number
): World => {
	const quantities = world.unknowns?.quantities;
	const after: World = {
		...world,
		lines: world.lines.map( ( candidate ) =>
			candidate === line ? { ...line, quantity } : candidate
		),
		itemsCount: world.itemsCount + quantity - line.quantity,
		unknowns: world.unknowns && {
			...world.unknowns,
			quantities:
				quantities === 'all' || ! quantities?.has( line.key )
					? world.unknowns.quantities
					: new Set(
							[ ...quantities ].filter(
								( key ) => key !== line.key
							)
						),
		},
	};
	return isQuantityUnknown( world, line.key )
		? addUnknowns( after, { itemsCount: true } )
		: after;
};

/**
 * Whether a change the model doesn't cover may have touched the lines or the
 * stock an add of a product reads.
 *
 * @param world   The reading.
 * @param product The added product or variation.
 * @param context The model's inputs.
 * @return Whether it may have.
 */
const isAddAffectedByUnknowns = (
	world: World,
	product: ProductInput,
	context: Context
): boolean => {
	const { unknowns } = world;
	if ( unknowns === null ) {
		return false;
	}
	if ( unknowns.products === 'all' ) {
		return true;
	}
	const isRelated = ( id: number, parentId: number | null | undefined ) =>
		id === product.id ||
		( product.type === 'variation' &&
			parentId !== null &&
			( parentId === undefined || parentId === product.parent ) );
	const { products, productVariations } = context.products;
	for ( const id of unknowns.products ) {
		const parentId =
			productVariations[ id ]?.parent ??
			( products[ id ] ? null : undefined );
		if ( isRelated( id, parentId ) ) {
			return true;
		}
	}
	const quantities = unknowns.quantities;
	return world.lines.some(
		( line ) =>
			( quantities === 'all' || quantities.has( line.key ) ) &&
			isRelated(
				line.id,
				line.type === 'variation' ? line.parentId : null
			)
	);
};

/**
 * An add the model doesn't cover: every value it may change is unknown from
 * then on. A value is predicted through it only when the lists of every way
 * it may go allow it: creating a line, growing each line it may grow, and
 * adding any product type when its type is unknown.
 *
 * @param world   The reading.
 * @param product The product data of the posted ID, if any.
 * @param context The model's inputs.
 * @return The reading after the add.
 */
const applyUnknownAdd = (
	world: World,
	product: ProductInput | undefined,
	context: Context
): Branch => {
	// A variable product's add resolves to one of its variations.
	const ids: ReadonlySet< number > | 'all' =
		product && product.type !== 'variable'
			? new Set( [ product.id ] )
			: 'all';
	let productTypes: readonly string[] | 'any' = 'any';
	if ( product ) {
		productTypes =
			product.type === 'variable'
				? [ 'variable', 'variation' ]
				: [ product.type ];
	}
	// It may create a line, or grow a line of its product that the reading
	// holds. When the server may hold lines the reading doesn't, it may grow
	// one of those too: any line without its own list, or a server line.
	const isOfProduct = ( id: number ) => ids === 'all' || ids.has( id );
	const heldKeys = world.lines
		.filter( ( line ) => isOfProduct( line.id ) )
		.map( ( line ) => line.key );
	const unknownProducts = world.unknowns?.products;
	const unheldKeys =
		unknownProducts === 'all' ||
		( unknownProducts && [ ...unknownProducts ].some( isOfProduct ) )
			? [
					null,
					...[ ...context.serverLines.values() ]
						.filter(
							( line ) =>
								isOfProduct( line.id ) &&
								! heldKeys.includes( line.key )
						)
						.map( ( line ) => line.key ),
				]
			: [];
	const ways: ChangeWay[] = [
		{ kind: 'add_new', lineKey: null, productTypes },
		...[ ...heldKeys, ...unheldKeys ].map( ( lineKey ): ChangeWay => ( {
			kind: 'add_existing',
			lineKey,
			productTypes,
		} ) ),
	];
	const quantities = union(
		ids === 'all'
			? 'all'
			: new Set(
					world.lines
						.filter( ( line ) => ids.has( line.id ) )
						.map( ( line ) => line.key )
				),
		getServerKeys( context, ids )
	);
	return {
		world: addUnknowns( world, {
			itemsCount: true,
			items: true,
			quantities,
			products: ids,
		} ),
		touch: {
			ways,
			items: true,
			quantities,
			parents: new Set(),
			quantityInCart: ( target ) => ids === 'all' || ids.has( target.id ),
		},
	};
};

/**
 * Runs an add, as `CartController::add_to_cart` does.
 *
 * @param world   The reading.
 * @param input   What was posted.
 * @param context The model's inputs.
 * @return The reading after the add.
 */
const applyAdd = (
	world: World,
	input: Extract< CartChange, { kind: 'add' } >[ 'input' ],
	context: Context
): Branch => {
	const { products, productVariations } = context.products;
	const product = products[ input.id ] ?? productVariations[ input.id ];
	if (
		! product ||
		product.type === 'variable' ||
		! Number.isInteger( input.quantity )
	) {
		return applyUnknownAdd( world, product, context );
	}

	const isVariation = product.type === 'variation';
	const parent = isVariation ? products[ product.parent ] : undefined;
	let attributes: readonly ( readonly [ string, string ] )[] = [];
	let lineAttributes: readonly LineAttribute[] | null = [];
	let earlierMatches: readonly number[] = [];
	if ( isVariation ) {
		const reading = parent
			? readVariationAttributes( product, parent, input.variation ?? [] )
			: { kind: 'unknown' as const };
		if ( reading.kind === 'unknown' ) {
			return applyUnknownAdd( world, product, context );
		}
		if ( reading.kind === 'invalid' ) {
			return {
				world,
				touch: {
					ways: [
						{
							kind: 'add_new',
							lineKey: null,
							productTypes: [ product.type ],
						},
						{
							kind: 'add_existing',
							lineKey: null,
							productTypes: [ product.type ],
						},
					],
					items: true,
					quantities: getServerKeys(
						context,
						new Set( [ product.id ] )
					),
					parents: new Set(),
					quantityInCart: ( target ) => target.id === product.id,
				},
			};
		}
		( { attributes, lineAttributes, earlierMatches } = reading );
	}
	if ( isAddAffectedByUnknowns( world, product, context ) ) {
		return applyUnknownAdd( world, product, context );
	}

	const productId = isVariation ? product.parent : product.id;
	const key = getLineKey(
		productId,
		isVariation ? product.id : 0,
		attributes
	);
	const existing = world.lines.find( ( line ) => line.key === key );
	const newLine: ModelLine = {
		key,
		id: product.id,
		type: product.type,
		quantity: 0,
		parentKey: null,
		attributes: lineAttributes,
		limits: {
			...product.add_to_cart,
			editable: ! product.sold_individually,
		},
		soldIndividually: product.sold_individually,
		parentId: isVariation ? product.parent : undefined,
		isServerLine: false,
	};
	const grownOrNewLine = existing ?? newLine;
	const touch: Touch = {
		ways: [
			{
				kind: existing ? 'add_existing' : 'add_new',
				lineKey: existing ? key : null,
				productTypes: [ product.type ],
			},
		],
		items: ! existing,
		quantities: getServerKey( context, key ),
		parents: new Set(),
		quantityInCart: ( target ) =>
			countsInQuantity( grownOrNewLine, target, context.products ) !==
			false,
	};
	const rejected: Branch = { world, touch };

	const quantity = product.sold_individually ? 1 : input.quantity;
	if (
		! product.is_purchasable ||
		quantity <= 0 ||
		! product.is_in_stock ||
		earlierMatches.some( ( id ) =>
			readFact( world, `available:${ id }`, [ true, false ] )
		) ||
		! passesStockCheck( world, product, quantity, context ) ||
		( product.is_password_protected !== false &&
			! readFact( world, `password:${ productId }`, [ true, false ] ) )
	) {
		return rejected;
	}

	if ( existing ) {
		const quantityAfter = existing.quantity + quantity;
		return isValidLineQuantity( quantityAfter, existing.limits )
			? { world: setQuantity( world, existing, quantityAfter ), touch }
			: rejected;
	}

	const lineQuantity = getNewLineQuantity( quantity, product.add_to_cart );
	return {
		world: {
			...world,
			lines: [ ...world.lines, { ...newLine, quantity: lineQuantity } ],
			itemsCount: world.itemsCount + lineQuantity,
		},
		touch,
	};
};

/**
 * An update or removal of a key that is neither a line of the reading nor a
 * server line an earlier change removed: every value it may change is
 * unknown from then on. A removal may drop a line that others name as their
 * parent.
 *
 * @param world The reading.
 * @param kind  The kind of change.
 * @param key   The posted key.
 * @return The reading after the change.
 */
const applyUnknownLineChange = (
	world: World,
	kind: 'update' | 'remove',
	key: string
): Branch => {
	const parents = kind === 'remove' ? 'all' : new Set< string >();
	return {
		world: addUnknowns( world, {
			itemsCount: true,
			items: kind === 'remove',
			quantities: new Set(),
			parents,
			products: 'all',
		} ),
		touch: {
			ways: onLine( kind, key ),
			items: kind === 'remove',
			quantities: new Set(),
			parents,
			quantityInCart: () => true,
		},
	};
};

/**
 * The touch of a change on a server line an earlier change removed.
 *
 * @param kind    The kind of change.
 * @param line    The server line.
 * @param context The model's inputs.
 * @return The touch.
 */
const getRemovedLineTouch = (
	kind: 'update' | 'remove',
	line: ModelLine,
	context: Context
): Touch => ( {
	ways: onLine( kind, line.key ),
	items: kind === 'remove',
	quantities: new Set( [ line.key ] ),
	parents: new Set(),
	quantityInCart: ( target ) =>
		countsInQuantity( line, target, context.products ) !== false,
} );

/**
 * Runs an update, as `CartController::set_cart_item_quantity` does.
 *
 * @param world   The reading.
 * @param input   What was posted.
 * @param context The model's inputs.
 * @return The reading after the update.
 */
const applyUpdate = (
	world: World,
	input: Extract< CartChange, { kind: 'update' } >[ 'input' ],
	context: Context
): Branch => {
	const line = world.lines.find( ( { key } ) => key === input.key );
	const removed = line ? undefined : context.serverLines.get( input.key );
	if ( ! line && ! removed ) {
		return applyUnknownLineChange( world, 'update', input.key );
	}

	const touch: Touch = line
		? {
				ways: onLine( 'update', line.key ),
				items: false,
				quantities: getServerKey( context, line.key ),
				parents: new Set(),
				quantityInCart: ( target ) =>
					countsInQuantity( line, target, context.products ) !==
					false,
			}
		: getRemovedLineTouch( 'update', removed as ModelLine, context );
	// The outcome is unknown when the lines may be gone or back, and for a
	// fractional quantity.
	if (
		world.unknowns?.presence ||
		( line && ! Number.isInteger( input.quantity ) )
	) {
		return {
			world: addUnknowns( world, {
				itemsCount: true,
				quantities: new Set( [ input.key ] ),
			} ),
			touch,
		};
	}
	if ( ! line ) {
		return { world, touch };
	}
	return isValidLineQuantity( input.quantity, line.limits )
		? { world: setQuantity( world, line, input.quantity ), touch }
		: { world, touch };
};

/**
 * Runs a removal, as the `cart/remove-item` route does. The lines that named
 * the removed line as their parent name none in the server's answer.
 *
 * @param world   The reading.
 * @param input   What was posted.
 * @param context The model's inputs.
 * @return The reading after the removal.
 */
const applyRemove = (
	world: World,
	input: Extract< CartChange, { kind: 'remove' } >[ 'input' ],
	context: Context
): Branch => {
	const line = world.lines.find( ( { key } ) => key === input.key );
	const removed = line ? undefined : context.serverLines.get( input.key );
	if ( ! line && ! removed ) {
		return applyUnknownLineChange( world, 'remove', input.key );
	}

	const children = world.lines.filter(
		( { parentKey } ) => parentKey === input.key
	);
	const orphans = children.map( ( child ) => ( {
		...child,
		parentKey: null,
	} ) );
	const getServerKeysOf = ( keys: readonly string[] ) =>
		new Set( keys.filter( ( key ) => context.serverLines.has( key ) ) );
	const touch: Touch = line
		? {
				ways: onLine( 'remove', line.key ),
				items: true,
				quantities: getServerKey( context, line.key ),
				parents: getServerKeysOf( [
					...( line.parentKey === null ? [] : [ line.key ] ),
					...children.map( ( { key } ) => key ),
				] ),
				quantityInCart: ( target ) =>
					[ line, ...orphans ].some(
						( touched ) =>
							countsInQuantity(
								touched,
								target,
								context.products
							) !== false
					),
			}
		: getRemovedLineTouch( 'remove', removed as ModelLine, context );
	// The outcome is unknown when the lines may be gone or back.
	if ( world.unknowns?.presence ) {
		const parents = getServerKeysOf( [
			input.key,
			...children.map( ( { key } ) => key ),
		] );
		return {
			world: addUnknowns( world, {
				itemsCount: true,
				quantities: new Set( [ input.key ] ),
				parents,
			} ),
			touch: { ...touch, parents },
		};
	}
	if ( ! line ) {
		return { world, touch };
	}

	const after: World = {
		...world,
		lines: world.lines
			.filter( ( candidate ) => candidate !== line )
			.map( ( candidate ) =>
				candidate.parentKey === line.key
					? { ...candidate, parentKey: null }
					: candidate
			),
		itemsCount: world.itemsCount - line.quantity,
	};
	return {
		world: isQuantityUnknown( world, line.key )
			? addUnknowns( after, { itemsCount: true } )
			: after,
		touch,
	};
};

/**
 * Marks as unknown the values the permissions don't allow for a change, as a
 * hooked callback may change them on its path. The lines may be gone or back
 * only when neither the list nor the quantities are allowed. Lines the reading
 * doesn't hold may exist only when the list isn't allowed and `items_count` or
 * the quantities aren't either, since such a line changes one of them. A
 * product's quantity in the cart isn't marked: no change reads it.
 *
 * @param world       The reading after the change.
 * @param touch       The change, in that reading.
 * @param permissions The permissions.
 * @return The reading the next change starts from.
 */
const markDisallowed = (
	world: World,
	touch: Touch,
	permissions: Permissions
): World => {
	const isDisallowed = ( name: PermissionName ) =>
		! isAllowed( name, touch.ways, permissions );
	const items = isDisallowed( 'items' );
	const quantities = isDisallowed( 'items.*.quantity' );
	const parents = isDisallowed( 'items.*.parent_item_key' );
	const itemsCount = isDisallowed( 'items_count' );
	return items || quantities || parents || itemsCount
		? addUnknowns( world, {
				itemsCount,
				items,
				presence: items && quantities,
				quantities: quantities ? 'all' : new Set(),
				parents: parents ? 'all' : new Set(),
				products:
					items && ( itemsCount || quantities ) ? 'all' : new Set(),
			} )
		: world;
};

/**
 * The reading of a server cart before any change.
 *
 * @param cart     The server cart.
 * @param products The product data.
 * @return The reading.
 */
const getInitialWorld = (
	cart: ServerCart,
	products: ProductData
): World => ( {
	lines: cart.items.map( ( item ) => ( {
		key: item.key,
		id: item.id,
		type: item.type,
		quantity: item.quantity,
		parentKey: item.parent_item_key ?? null,
		attributes: item.variation,
		limits: item.quantity_limits,
		soldIndividually: item.sold_individually,
		parentId:
			item.type === 'variation'
				? products.productVariations[ item.id ]?.parent
				: undefined,
		isServerLine: true,
	} ) ),
	itemsCount: cart.items_count,
	facts: {},
	unknowns: null,
} );

/**
 * Runs a change in a reading, once for each value of the facts it needs
 * that the reading hasn't fixed. Only adds read facts. An add that would need
 * more readings than the budget is treated as one the model doesn't cover.
 *
 * @param world   The reading.
 * @param change  The change.
 * @param context The model's inputs.
 * @param budget  The most readings the change may leave, at least 1.
 * @return A branch per reading after the change.
 */
const applyChange = (
	world: World,
	change: CartChange,
	context: Context,
	budget: number
): Branch[] => {
	if ( change.kind === 'update' ) {
		return [ applyUpdate( world, change.input, context ) ];
	}
	if ( change.kind === 'remove' ) {
		return [ applyRemove( world, change.input, context ) ];
	}
	const branches: Branch[] = [];
	const pending = [ world ];
	while ( pending.length ) {
		const current = pending.pop() as World;
		try {
			branches.push( applyAdd( current, change.input, context ) );
		} catch ( error ) {
			if ( ! ( error instanceof MissingFact ) ) {
				throw error;
			}
			if (
				branches.length + pending.length + error.values.length >
				budget
			) {
				const { products, productVariations } = context.products;
				return [
					applyUnknownAdd(
						world,
						products[ change.input.id ] ??
							productVariations[ change.input.id ],
						context
					),
				];
			}
			for ( const value of error.values ) {
				pending.push( {
					...current,
					facts: { ...current.facts, [ error.name ]: value },
				} );
			}
		}
	}
	return branches;
};

/** One reading through the changes: its cart before and after each. */
export type Path = {
	readonly worlds: readonly World[];
	readonly touches: readonly Touch[];
};

/**
 * Runs changes in order from a server cart, under every reading, keeping at
 * most `MAX_READINGS` of them. With permissions, each change starts from a
 * reading where the values the earlier change's list doesn't allow are
 * unknown; the reading after a change is what the model computes for it.
 *
 * @param cart        The server cart.
 * @param products    The product data.
 * @param changes     The changes, in the order the server processes them.
 * @param permissions The permissions of a replay, if any.
 * @return One path per reading.
 */
export const runChanges = (
	cart: ServerCart,
	products: ProductData,
	changes: readonly CartChange[],
	permissions?: Permissions
): Path[] => {
	const initial = getInitialWorld( cart, products );
	const context: Context = {
		products,
		serverLines: new Map(
			initial.lines.map( ( line ) => [ line.key, line ] )
		),
	};
	let paths: Path[] = [ { worlds: [ initial ], touches: [] } ];
	for ( const change of changes ) {
		const next: Path[] = [];
		paths.forEach( ( { worlds, touches }, index ) => {
			// Each path still to run keeps room for at least one reading.
			const budget =
				MAX_READINGS - next.length - ( paths.length - index - 1 );
			const last = worlds[ worlds.length - 1 ];
			const start =
				permissions && touches.length
					? markDisallowed(
							last,
							touches[ touches.length - 1 ],
							permissions
						)
					: last;
			for ( const { world, touch } of applyChange(
				start,
				change,
				context,
				budget
			) ) {
				next.push( {
					worlds: [ ...worlds, world ],
					touches: [ ...touches, touch ],
				} );
			}
		} );
		paths = next;
	}
	return paths;
};

/**
 * The keys of the server lines a reading holds, in order. A line the server
 * hasn't returned yet makes the list unknown.
 *
 * @param world The reading.
 * @return The keys.
 */
export const getItems = ( world: World ): Known< readonly string[] > =>
	world.unknowns?.items || world.lines.some( ( line ) => ! line.isServerLine )
		? CANT_TELL
		: world.lines.map( ( line ) => line.key );

/**
 * A server line's quantity in a reading, `null` once removed.
 *
 * @param world The reading.
 * @param key   The line's key.
 * @return The quantity.
 */
export const getQuantity = (
	world: World,
	key: string
): Known< number | null > =>
	isQuantityUnknown( world, key )
		? CANT_TELL
		: ( world.lines.find( ( line ) => line.key === key )?.quantity ??
			null );

/**
 * The key of the line a server line names as its parent in a reading, `null`
 * when it names none or once removed.
 *
 * @param world The reading.
 * @param key   The line's key.
 * @return The parent's key.
 */
export const getParent = (
	world: World,
	key: string
): Known< string | null > =>
	isParentUnknown( world, key )
		? CANT_TELL
		: ( world.lines.find( ( line ) => line.key === key )?.parentKey ??
			null );

/**
 * The cart's `items_count` in a reading.
 *
 * @param world The reading.
 * @return The count.
 */
export const getItemsCount = ( world: World ): Known< number > =>
	world.unknowns?.itemsCount ? CANT_TELL : world.itemsCount;

/**
 * Whether a selection's quantity in the cart reads, in a reading, how the
 * server shows a line's attributes: whether the reading holds a line it
 * matches against the selection, or may hold lines of the target it doesn't.
 *
 * @param world    The reading.
 * @param target   The product or variation, and the selection if any.
 * @param products The product data.
 * @return Whether it does.
 */
export const readsShownAttributes = (
	world: World,
	target: QuantityTarget,
	products: ProductData
): boolean => {
	if ( target.selectedAttributes === undefined ) {
		return false;
	}
	const unknownProducts = world.unknowns?.products;
	if ( unknownProducts === 'all' || unknownProducts?.has( target.id ) ) {
		return true;
	}
	return world.lines.some(
		( line ) =>
			countsInQuantity(
				{
					...line,
					parentKey: isParentUnknown( world, line.key )
						? null
						: line.parentKey,
					attributes: null,
				},
				target,
				products
			) === null
	);
};

/**
 * A product's quantity in the cart in a reading, as the Product Button
 * counts it, including lines the server hasn't returned yet.
 *
 * @param world    The reading.
 * @param target   The product or variation, and the selection if any.
 * @param products The product data.
 * @return The quantity.
 */
export const getQuantityInCart = (
	world: World,
	target: QuantityTarget,
	products: ProductData
): Known< number > => {
	const unknownProducts = world.unknowns?.products;
	if ( unknownProducts === 'all' || unknownProducts?.has( target.id ) ) {
		return CANT_TELL;
	}
	let quantity = 0;
	for ( const line of world.lines ) {
		// A line whose parent is unknown may count, so it is read as one that
		// names none.
		const counts = countsInQuantity(
			isParentUnknown( world, line.key )
				? { ...line, parentKey: null }
				: line,
			target,
			products
		);
		if ( counts === false ) {
			continue;
		}
		if (
			counts === null ||
			isQuantityUnknown( world, line.key ) ||
			isParentUnknown( world, line.key )
		) {
			return CANT_TELL;
		}
		quantity += line.quantity;
	}
	return quantity;
};
