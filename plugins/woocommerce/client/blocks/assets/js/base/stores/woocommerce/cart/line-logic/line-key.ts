/**
 * External dependencies
 */
import md5 from 'md5';

/**
 * Internal dependencies
 */
import type { SelectedAttributes } from '../../types';
import type { ProductAttributeInput, ProductInput } from './types';

/** An attribute of a cart line, as the Store API shows it. */
export type LineAttribute = {
	readonly attribute: string;
	readonly value: string;
};

/**
 * What the server makes of the attributes posted with an add of a variation:
 *
 * - `valid`: the attributes it stores on the line, sorted by meta key, the
 *   line's attributes as the Store API shows them (`null` when the logic
 *   can't reproduce the server's formatting), and the earlier variations of
 *   the product whose attributes match, which make the server reject the
 *   add when they are available.
 * - `invalid`: it rejects them.
 * - `unknown`: the logic can't reproduce how it reads them.
 */
type VariationReading =
	| {
			readonly kind: 'valid';
			readonly attributes: readonly ( readonly [ string, string ] )[];
			readonly lineAttributes: readonly LineAttribute[] | null;
			readonly earlierMatches: readonly number[];
	  }
	| { readonly kind: 'invalid' }
	| { readonly kind: 'unknown' };

/**
 * Builds the key the server gives a line added without item data, as
 * `WC_Cart::generate_cart_id` does.
 *
 * @param productId   The product ID, the parent's for a variation.
 * @param variationId The variation ID, or 0.
 * @param attributes  The line's attributes, sorted by meta key.
 * @return The line key.
 */
export const getLineKey = (
	productId: number,
	variationId: number,
	attributes: readonly ( readonly [ string, string ] )[]
): string => {
	const parts = [ String( productId ) ];
	if ( variationId ) {
		parts.push( String( variationId ) );
	}
	if ( attributes.length ) {
		parts.push(
			attributes.map( ( [ name, value ] ) => name + value ).join( '' )
		);
	}
	return md5( parts.join( '_' ) );
};

/**
 * `sanitize_title`, for the names it returns unchanged apart from case and
 * spaces: ASCII letters, digits, underscores, hyphens and spaces.
 *
 * @param name An attribute name.
 * @return The sanitized name, or `null` for any other name.
 */
const sanitizeName = ( name: string ): string | null => {
	if ( ! /^[A-Za-z0-9_ -]+$/.test( name ) ) {
		return null;
	}
	const sanitized = name
		.toLowerCase()
		.replace( /\s+/g, '-' )
		.replace( /-+/g, '-' )
		.replace( /^-+|-+$/g, '' );
	return sanitized || null;
};

/** PHP's `strtolower`, which only lowercases ASCII letters. */
const asciiLowerCase = ( value: string ): string =>
	value.replace( /[A-Z]/g, ( letter ) => letter.toLowerCase() );

/**
 * The meta key the server stores an attribute's value under on a variation,
 * as `wc_variation_attribute_name` builds it.
 *
 * @param attribute A product attribute.
 * @return The meta key, or `null` when the logic can't build it.
 */
const getMetaKey = ( attribute: ProductAttributeInput ): string | null => {
	const name = sanitizeName( attribute.taxonomy ?? attribute.name );
	return name === null ? null : `attribute_${ name }`;
};

/**
 * What the server makes of a posted value, when it stores it unchanged: an
 * ASCII term slug or an empty value for a taxonomy attribute, which
 * `sanitize_title` keeps, or a value with no markup, entities or surrounding
 * whitespace for a custom one.
 *
 * @param attribute The product attribute.
 * @param value     The posted value.
 * @return The value the server stores, or `null` when the logic can't tell.
 */
const normalizeValue = (
	attribute: ProductAttributeInput,
	value: string
): string | null => {
	if ( attribute.taxonomy !== null ) {
		return /^(?:[a-z0-9_]+(?:-[a-z0-9_]+)*)?$/.test( value ) ? value : null;
	}

	return /[<>&\u0000-\u001f\u007f]|^ | $/.test( value ) ? null : value;
};

/**
 * Whether the Store API shows a string as it is, with nothing for
 * `wptexturize` to change: letters and digits in words separated by single
 * spaces, and no `x` between digits.
 *
 * @param value A label or value.
 * @return Whether the Store API shows it unchanged.
 */
const isShownUnchanged = ( value: string ): boolean =>
	/^[\p{L}\p{N}]+(?: [\p{L}\p{N}]+)*$/u.test( value ) &&
	! /\dx\d/.test( value );

/**
 * The attributes of a new variation line as the Store API shows them, as
 * `format_variation_data` builds them: the attribute's label, and the term's
 * name for a taxonomy value. An empty value is shown empty. A label or value
 * that the Store API's formatting would change makes them unknown.
 *
 * @param stored The line's attributes with the product attribute of each.
 * @return The line's attributes, or `null` when the logic can't tell.
 */
const formatLineAttributes = (
	stored: readonly ( readonly [ ProductAttributeInput, string ] )[]
): LineAttribute[] | null => {
	const formatted: LineAttribute[] = [];
	for ( const [ attribute, value ] of stored ) {
		let shown: string | undefined = value;
		if ( value !== '' && attribute.taxonomy !== null ) {
			shown = attribute.terms.find(
				( term ) => term.slug === value
			)?.name;
		}
		if (
			shown === undefined ||
			( shown !== '' && ! isShownUnchanged( shown ) ) ||
			! isShownUnchanged( attribute.name )
		) {
			return null;
		}
		formatted.push( { attribute: attribute.name, value: shown } );
	}
	return formatted;
};

/**
 * Reads the attributes posted with an add of a variation as the Store API's
 * `parse_variation_data` does: it resolves names and labels to meta keys,
 * fills in the variation's fixed values, and rejects values the variation
 * doesn't accept and missing "any" values.
 *
 * @param variation The variation's product data.
 * @param parent    The parent product's data.
 * @param posted    The posted attributes.
 * @return What the server makes of them.
 */
export const readVariationAttributes = (
	variation: ProductInput,
	parent: ProductInput,
	posted: readonly SelectedAttributes[]
): VariationReading => {
	const index = parent.variations.findIndex(
		( listed ) => listed.id === variation.id
	);
	const productAttributes = parent.attributes.filter(
		( attribute ) => attribute.has_variations
	);
	const names = productAttributes.map( ( attribute ) => attribute.name );
	if ( index === -1 || new Set( names ).size !== names.length ) {
		return { kind: 'unknown' };
	}

	const postedValues = new Map(
		posted.map( ( { attribute, value } ) => [ attribute, value ] )
	);
	const stored: [ string, ProductAttributeInput, string ][] = [];
	let hasAnyValue = false;
	let isInvalid = false;
	let isUnknown = false;

	// Any rejection rejects the add, so a value the server certainly rejects
	// decides, whatever it makes of the values the logic can't read.
	for ( const attribute of productAttributes ) {
		const metaKey = getMetaKey( attribute );
		const expected = parent.variations[ index ].attributes.find(
			( { name } ) => name === attribute.name
		)?.value;
		if ( metaKey === null || expected === undefined ) {
			isUnknown = true;
			continue;
		}
		hasAnyValue ||= ! expected;

		const postedName = [
			metaKey,
			attribute.name,
			asciiLowerCase( attribute.name ),
			attribute.taxonomy ?? attribute.name,
		].find( ( name ) => postedValues.has( name ) );

		if ( postedName === undefined ) {
			if ( expected ) {
				stored.push( [ metaKey, attribute, expected ] );
			} else {
				isInvalid = true;
			}
			continue;
		}

		const value = normalizeValue(
			attribute,
			postedValues.get( postedName ) as string
		);
		if ( value === null ) {
			isUnknown = true;
		} else if (
			// The server compares with the stored value first, which is empty
			// for an "any" attribute, so an empty value is accepted.
			value === ( expected ?? '' ) ||
			( ! expected &&
				attribute.terms.some( ( term ) => term.slug === value ) )
		) {
			stored.push( [ metaKey, attribute, value ] );
		} else {
			isInvalid = true;
		}
	}

	if ( isInvalid ) {
		return { kind: 'invalid' };
	}
	if ( isUnknown ) {
		return { kind: 'unknown' };
	}

	stored.sort( ( [ a ], [ b ] ) => ( a < b ? -1 : 1 ) );
	const attributes = stored.map(
		( [ metaKey, , value ] ) => [ metaKey, value ] as const
	);
	const selected = new Map( attributes );

	const earlierMatches = hasAnyValue
		? parent.variations
				.slice( 0, index )
				.filter( ( earlier ) =>
					earlier.attributes.every( ( { name, value } ) => {
						if ( ! value ) {
							return true;
						}
						const attribute = productAttributes.find(
							( candidate ) => candidate.name === name
						);
						const metaKey = attribute && getMetaKey( attribute );
						// An attribute the logic can't name may match.
						return ! metaKey || selected.get( metaKey ) === value;
					} )
				)
				.map( ( earlier ) => earlier.id )
		: [];

	return {
		kind: 'valid',
		attributes,
		lineAttributes: formatLineAttributes(
			stored.map( ( [ , attribute, value ] ) => [ attribute, value ] )
		),
		earlierMatches,
	};
};
