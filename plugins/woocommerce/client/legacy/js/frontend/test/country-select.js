const $ = require( 'jquery' );

const STATES = {
	CA: 'California',
	DE: 'Delaware',
	FL: 'Florida',
	ID: 'Idaho',
	IA: 'Iowa',
	NC: 'North Carolina',
	TX: 'Texas',
	WA: 'Washington',
};
const COUNTRIES = {
	AU: 'Australia',
	CI: "C\u00f4te d'Ivoire",
	PF: 'French Polynesia',
	PL: 'Poland',
	PT: 'Portugal',
	SK: 'Slovakia',
	US: 'United States (US)',
	LV: '\u0141otwa',
};

const addSelect = ( id, className, options ) => {
	const select = document.createElement( 'select' );
	select.id = id;
	select.className = className;
	Object.entries( options ).forEach( ( [ value, text ] ) =>
		select.add( new Option( text, value ) )
	);
	document.body.append( select );
};

const search = ( id, term ) => {
	const $select = $( '#' + id );
	$select.selectWoo( 'open' );
	$( '.select2-search__field' ).val( term ).trigger( 'input' );
	const results = $( '.select2-results__option' )
		.toArray()
		.map( ( option ) => option.textContent );
	$select.selectWoo( 'close' );
	return results;
};

describe( 'State and country search', () => {
	beforeAll( async () => {
		window.jQuery = $;
		window.wc_country_select_params = {
			countries: '{}',
			i18n_no_matches: 'No matches found',
		};
		// jsdom has no layout, so jQuery would treat every select as hidden.
		$.expr.pseudos.visible = () => true;

		require( '../../selectWoo/selectWoo.full' )( window, $ );
		addSelect( 'billing_state', 'state_select', STATES );
		addSelect( 'billing_country', 'country_select', COUNTRIES );
		require( '../country-select' );
		await new Promise( ( resolve ) => $( () => resolve() ) );
	} );

	afterAll( () => {
		document.body.replaceChildren();
		delete window.wc_country_select_params;
		delete window.jQuery;
	} );

	it.each( [
		[ 'id', [ 'Idaho', 'Florida' ] ],
		[ 'WA', [ 'Washington', 'Delaware', 'Iowa' ] ],
		[ 'car', [ 'North Carolina' ] ],
		[ 'ington', [ 'Washington' ] ],
		[ 'tx', [ 'Texas' ] ],
		[ 'zzz', [ 'No matches found' ] ],
		[ '', Object.values( STATES ) ],
	] )( 'lists the closest states first for "%s"', ( term, expected ) => {
		expect( search( 'billing_state', term ) ).toEqual( expected );
	} );

	it.each( [
		[ 'po', [ 'Poland', 'Portugal', 'French Polynesia' ] ],
		[ 'us', [ 'United States (US)', 'Australia' ] ],
		[ 'cote', [ "C\u00f4te d'Ivoire" ] ],
		[ 'lo', [ '\u0141otwa', 'Slovakia' ] ],
		[ 'pf', [ 'No matches found' ] ],
	] )( 'lists the closest countries first for "%s"', ( term, expected ) => {
		expect( search( 'billing_country', term ) ).toEqual( expected );
	} );
} );
