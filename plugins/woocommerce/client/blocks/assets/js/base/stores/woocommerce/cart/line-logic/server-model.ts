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
 * callbacks run on the cart's hooks. It follows one cart through the changes,
 * with each value known or unknown. The inputs don't show every fact the
 * server's checks on an add read, such as whether a product manages its stock
 * or whether the shopper entered a product's password. When those facts
 * decide whether the server accepts an add, the add has two outcomes, accepted
 * or rejected, and only the values both give stay known.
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

/** Whether a check passes, fails, or depends on facts the inputs leave open. */
type CheckResult = boolean | 'open';

/**
 * What the model can't follow, after a change the model doesn't cover, an
 * add whose acceptance is open, or a change whose permissions don't allow a
 * value. `quantities` and `parents` hold the keys of the lines whose quantity
 * or parent is unknown, `absent` those of the lines it holds that may not be
 * in the cart, `products` the IDs that may have lines it doesn't hold, and
 * `presence` whether the server lines it holds may be gone and those it
 * doesn't may be back.
 */
type Unknowns = {
	readonly itemsCount: boolean;
	readonly items: boolean;
	readonly presence: boolean;
	readonly absent: ReadonlySet< string >;
	readonly quantities: ReadonlySet< string > | 'all';
	readonly parents: ReadonlySet< string > | 'all';
	readonly products: ReadonlySet< number > | 'all';
};

/** The cart in the model, and what it can't follow. */
export type World = {
	readonly lines: readonly ModelLine[];
	readonly itemsCount: number;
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

/** The cart after a change, and what the change touches. */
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
 * The lines the server's stock check counts for an add: the product's own
 * lines, and the other variation lines that may share the parent's stock
 * with it. None of those is sure to, as each may manage its own.
 *
 * @param world   The cart.
 * @param product The added product or variation.
 * @param context The model's inputs.
 * @return The own lines and the lines that may share the stock.
 */
const getStockLines = (
	world: World,
	product: ProductInput,
	context: Context
): { own: ModelLine[]; shared: ModelLine[] } => {
	const { maximum } = product.add_to_cart;
	const isVariation = product.type === 'variation';
	const mayUseParentStock = getStockModes(
		maximum,
		product.sold_individually,
		isVariation,
		isVariation ? context.products.products[ product.parent ] : undefined
	).includes( 'parent' );
	return {
		own: world.lines.filter( ( line ) => line.id === product.id ),
		shared: mayUseParentStock
			? world.lines.filter(
					( line ) =>
						line.id !== product.id &&
						line.type === 'variation' &&
						line.limits.maximum === maximum &&
						line.soldIndividually === product.sold_individually &&
						( line.parentId === undefined ||
							line.parentId === product.parent ) &&
						getStockModes(
							line.limits.maximum,
							line.soldIndividually,
							true,
							line.parentId === undefined
								? undefined
								: context.products.products[ line.parentId ]
						).includes( 'parent' )
				)
			: [],
	};
};

/**
 * Whether the server's stock check passes for an add, as
 * `CartController::validate_add_to_cart` runs it: the quantity of every line
 * that shares the product's stock, plus the added quantity, must not pass the
 * remaining stock. It is open when the facts the inputs don't show, such as
 * how the product and the other variation lines manage their stock, give
 * different answers.
 *
 * @param world    The cart.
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
): CheckResult => {
	const { maximum } = product.add_to_cart;
	const isVariation = product.type === 'variation';
	const modes = getStockModes(
		maximum,
		product.sold_individually,
		isVariation,
		isVariation ? context.products.products[ product.parent ] : undefined
	);
	const { remaining } = getStockProfile( maximum, product.sold_individually );
	const { own, shared } = getStockLines( world, product, context );
	const sum = ( lines: ModelLine[] ) =>
		lines.reduce( ( total, line ) => total + line.quantity, 0 );

	const answers = modes.map( ( mode ): CheckResult => {
		if ( mode === 'unmanaged' ) {
			return true;
		}
		const least = sum( own ) + quantity;
		const most = least + ( mode === 'parent' ? sum( shared ) : 0 );
		if ( remaining.min >= most ) {
			return true;
		}
		return remaining.max < least ? false : 'open';
	} );
	return answers.every( ( answer ) => answer === answers[ 0 ] )
		? answers[ 0 ]
		: 'open';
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

/**
 * Whether the line with a key may be absent from the cart, or present when
 * the model doesn't hold it: the server answers a change to an absent line's
 * key with 409.
 *
 * @param world The cart.
 * @param key   The line's key.
 * @return Whether it may.
 */
const mayBeAbsent = ( world: World, key: string ): boolean =>
	world.unknowns !== null &&
	( world.unknowns.presence || world.unknowns.absent.has( key ) );

const union = < T >(
	a: ReadonlySet< T > | 'all',
	b: ReadonlySet< T > | 'all'
): ReadonlySet< T > | 'all' =>
	a === 'all' || b === 'all' ? 'all' : new Set( [ ...a, ...b ] );

/**
 * Marks what the model can no longer follow.
 *
 * @param world    The cart.
 * @param unknowns What it can no longer follow, besides what it already can't.
 * @return The cart.
 */
const addUnknowns = ( world: World, unknowns: Partial< Unknowns > ): World => {
	const known: Unknowns = world.unknowns ?? {
		itemsCount: false,
		items: false,
		presence: false,
		absent: new Set(),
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
			absent: new Set( [
				...known.absent,
				...( unknowns.absent ?? [] ),
			] ),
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
 * @param world    The cart.
 * @param line     The line.
 * @param quantity Its new quantity.
 * @return The cart after the change.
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
 * Whether the server may hold lines the model doesn't, of the added product
 * or of variations that may share its stock, after a change the model
 * doesn't cover.
 *
 * @param world   The cart.
 * @param product The added product or variation.
 * @param context The model's inputs.
 * @return Whether it may.
 */
const mayHoldUnheldLines = (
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
	return [ ...unknowns.products ].some( ( id ) =>
		isRelated(
			id,
			productVariations[ id ]?.parent ??
				( products[ id ] ? null : undefined )
		)
	);
};

/**
 * An add the model doesn't cover: every value it may change is unknown from
 * then on. A value is predicted through it only when the lists of every way
 * it may go allow it: creating a line, growing each line it may grow, and
 * adding any product type when its type is unknown.
 *
 * @param world   The cart.
 * @param product The product data of the posted ID, if any.
 * @param context The model's inputs.
 * @return The cart after the add.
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
	// It may create a line, or grow a line of its product that the model
	// holds. When the server may hold lines the model doesn't, it may grow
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
 * @param world   The cart.
 * @param input   What was posted.
 * @param context The model's inputs.
 * @return The cart after the add.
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
		const parsed = parent
			? readVariationAttributes( product, parent, input.variation ?? [] )
			: { kind: 'unknown' as const };
		if ( parsed.kind === 'unknown' ) {
			return applyUnknownAdd( world, product, context );
		}
		if ( parsed.kind === 'invalid' ) {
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
		( { attributes, lineAttributes, earlierMatches } = parsed );
	}
	if ( mayHoldUnheldLines( world, product, context ) ) {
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
	// A line an earlier open add would create may be absent, so the add may
	// create it or grow it.
	const mayCreate = ! existing || mayBeAbsent( world, key );
	const ways: ChangeWay[] = [];
	if ( mayCreate ) {
		ways.push( {
			kind: 'add_new',
			lineKey: null,
			productTypes: [ product.type ],
		} );
	}
	if ( existing ) {
		ways.push( {
			kind: 'add_existing',
			lineKey: key,
			productTypes: [ product.type ],
		} );
	}
	const touch: Touch = {
		ways,
		items: mayCreate,
		quantities: getServerKey( context, key ),
		parents: new Set(),
		quantityInCart: ( target ) =>
			countsInQuantity( grownOrNewLine, target, context.products ) !==
			false,
	};
	const rejected: Branch = { world, touch };

	const quantity = product.sold_individually ? 1 : input.quantity;
	if ( ! product.is_purchasable || quantity <= 0 || ! product.is_in_stock ) {
		return rejected;
	}
	// The server rejects the add when an earlier matching variation is
	// available, or the shopper didn't enter the password, and the inputs
	// show neither. Its stock check is open when it counts a line whose
	// quantity is unknown.
	const { own, shared } = getStockLines( world, product, context );
	const checks: CheckResult[] = [
		earlierMatches.length ? 'open' : true,
		[ ...own, ...shared ].some( ( line ) =>
			isQuantityUnknown( world, line.key )
		)
			? 'open'
			: passesStockCheck( world, product, quantity, context ),
		product.is_password_protected === false ? true : 'open',
	];
	if ( checks.includes( false ) ) {
		return rejected;
	}

	let accepted: World;
	if ( existing ) {
		const quantityAfter = existing.quantity + quantity;
		if (
			! isQuantityUnknown( world, key ) &&
			! isValidLineQuantity( quantityAfter, existing.limits )
		) {
			return rejected;
		}
		accepted = setQuantity( world, existing, quantityAfter );
	} else {
		const lineQuantity = getNewLineQuantity(
			quantity,
			product.add_to_cart
		);
		accepted = {
			...world,
			lines: [ ...world.lines, { ...newLine, quantity: lineQuantity } ],
			itemsCount: world.itemsCount + lineQuantity,
		};
	}
	if ( ! checks.includes( 'open' ) ) {
		return { world: accepted, touch };
	}
	// Accepted or rejected: only the values both outcomes give stay known.
	// A line the add may create may be absent.
	return {
		world: addUnknowns( accepted, {
			itemsCount: true,
			items: mayCreate,
			absent: new Set( mayCreate ? [ key ] : [] ),
			quantities: new Set( [ key ] ),
		} ),
		touch,
	};
};

/**
 * An update or removal of a key that is neither a line of the cart nor a
 * server line an earlier change removed: every value it may change is
 * unknown from then on. A removal may drop a line that others name as their
 * parent.
 *
 * @param world The cart.
 * @param kind  The kind of change.
 * @param key   The posted key.
 * @return The cart after the change.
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
 * @param world   The cart.
 * @param input   What was posted.
 * @param context The model's inputs.
 * @return The cart after the update.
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
	// The outcome is unknown when the line may be absent, and for a
	// fractional quantity.
	if (
		mayBeAbsent( world, input.key ) ||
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
 * @param world   The cart.
 * @param input   What was posted.
 * @param context The model's inputs.
 * @return The cart after the removal.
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
	// The outcome is unknown when the line may be absent.
	if ( mayBeAbsent( world, input.key ) ) {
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
 * only when neither the list nor the quantities are allowed. Lines the model
 * doesn't hold may exist only when the list isn't allowed and `items_count` or
 * the quantities aren't either, since such a line changes one of them. A
 * product's quantity in the cart isn't marked: no change reads it.
 *
 * @param world       The cart after the change.
 * @param touch       What the change touches.
 * @param permissions The permissions.
 * @return The cart the next change starts from.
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
 * The model's cart before any change.
 *
 * @param cart     The server cart.
 * @param products The product data.
 * @return The cart.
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
	unknowns: null,
} );

/**
 * Runs a change.
 *
 * @param world   The cart before the change.
 * @param change  The change.
 * @param context The model's inputs.
 * @return The cart after the change, and what the change touches.
 */
const applyChange = (
	world: World,
	change: CartChange,
	context: Context
): Branch => {
	if ( change.kind === 'update' ) {
		return applyUpdate( world, change.input, context );
	}
	if ( change.kind === 'remove' ) {
		return applyRemove( world, change.input, context );
	}
	return applyAdd( world, change.input, context );
};

/** The cart before and after each change. */
export type Path = {
	readonly worlds: readonly World[];
	readonly touches: readonly Touch[];
};

/**
 * Runs changes in order from a server cart. With permissions, each change
 * starts from a cart where the values the earlier change's list doesn't allow
 * are unknown; the cart after a change is what the model computes for it.
 *
 * @param cart        The server cart.
 * @param products    The product data.
 * @param changes     The changes, in the order the server processes them.
 * @param permissions The permissions of a replay, if any.
 * @return The carts and what each change touches.
 */
export const runChanges = (
	cart: ServerCart,
	products: ProductData,
	changes: readonly CartChange[],
	permissions?: Permissions
): Path => {
	const initial = getInitialWorld( cart, products );
	const context: Context = {
		products,
		serverLines: new Map(
			initial.lines.map( ( line ) => [ line.key, line ] )
		),
	};
	const worlds: World[] = [ initial ];
	const touches: Touch[] = [];
	for ( const change of changes ) {
		const last = worlds[ worlds.length - 1 ];
		const start =
			permissions && touches.length
				? markDisallowed(
						last,
						touches[ touches.length - 1 ],
						permissions
					)
				: last;
		const { world, touch } = applyChange( start, change, context );
		worlds.push( world );
		touches.push( touch );
	}
	return { worlds, touches };
};

/**
 * The keys of the server lines the cart holds, in order. A line the server
 * hasn't returned yet makes the list unknown.
 *
 * @param world The cart.
 * @return The keys.
 */
export const getItems = ( world: World ): Known< readonly string[] > =>
	world.unknowns?.items || world.lines.some( ( line ) => ! line.isServerLine )
		? CANT_TELL
		: world.lines.map( ( line ) => line.key );

/**
 * A server line's quantity in the cart, `null` once removed.
 *
 * @param world The cart.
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
 * The key of the line a server line names as its parent in the cart, `null`
 * when it names none or once removed.
 *
 * @param world The cart.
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
 * The cart's `items_count` in the model.
 *
 * @param world The cart.
 * @return The count.
 */
export const getItemsCount = ( world: World ): Known< number > =>
	world.unknowns?.itemsCount ? CANT_TELL : world.itemsCount;

/**
 * Whether a selection's quantity in the cart reads how the
 * server shows a line's attributes: whether the cart holds a line it
 * matches against the selection, or may hold lines of the target the model doesn't.
 *
 * @param world    The cart.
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
 * A product's quantity in the cart, as the Product Button
 * counts it, including lines the server hasn't returned yet.
 *
 * @param world    The cart.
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
