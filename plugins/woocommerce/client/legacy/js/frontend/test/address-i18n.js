const $ = require( 'jquery' );

describe( 'Classic checkout address hints', () => {
	const hint = 'Check that your address includes a house number.';
	const changeCountry = ( country ) => {
		$( document.body ).trigger( 'country_to_state_changing', [ country, $( 'form.checkout' ) ] );
	};

	beforeAll( async () => {
		window.jQuery = $;
		window.wc_address_i18n_params = {
			locale: JSON.stringify( {
				default: { address_1: {}, state: { required: true } },
				DE: {
					address_1: { houseNumberHint: hint },
					state: { required: false, collapsed: true },
				},
			} ),
			locale_fields: JSON.stringify( { address_1: '#billing_address_1_field', state: '#billing_state_field' } ),
			i18n_optional_text: 'optional',
		};
		require( '../address-i18n' );
		await new Promise( resolve => $( () => resolve() ) );
	} );

	beforeEach( () => {
		document.body.innerHTML = `
			<form class="checkout">
				<p class="form-row" id="billing_address_1_field">
					<input id="billing_address_1" aria-describedby="existing" />
				</p>
				<p class="form-row" id="billing_state_field">
					<label>State</label>
					<select><option value=""></option><option value="BE">Berlin</option></select>
				</p>
			</form>`;
	} );

	afterAll( () => {
		$( document.body ).off( 'country_to_state_changing' ).empty();
		delete window.wc_address_i18n_params;
		delete window.jQuery;
	} );

	it( 'shows the reminder on blur and clears it on edit or country change', () => {
		changeCountry( 'DE' );
		const input = $( '#billing_address_1' );
		input.val( 'Hauptstraße' ).trigger( 'blur' );
		expect( $( '[role="status"]' ).text() ).toBe( hint );
		expect( input.attr( 'aria-describedby' ) ).toBe( 'existing billing_address_1-house-number-hint' );
		input.val( 'Hauptstraße 3' ).trigger( 'input' ).trigger( 'blur' );
		expect( $( '[role="status"]' ) ).toHaveLength( 0 );
		expect( input.attr( 'aria-describedby' ) ).toBe( 'existing' );
		input.val( 'Hauptstraße' ).trigger( 'blur' );
		changeCountry( 'US' );
		input.trigger( 'blur' );
		expect( $( '[role="status"]' ) ).toHaveLength( 0 );
	} );

	it( 'collapses only empty optional regions and preserves a selected region', () => {
		changeCountry( 'DE' );
		expect( $( 'details select' ) ).toHaveLength( 1 );
		$( 'select' ).val( 'BE' );
		changeCountry( 'DE' );
		expect( $( 'details' ) ).toHaveLength( 0 );
		expect( $( 'select' ).val() ).toBe( 'BE' );
		changeCountry( 'US' );
		expect( $( 'details' ) ).toHaveLength( 0 );
	} );
} );
