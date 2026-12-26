describe( 'Flat rate class cost validation', () => {
	let $;
	let view;

	beforeAll( () => {
		jest.useFakeTimers();
		$ = require( 'jquery' );
		global.jQuery = $;
		$.fn.sortable = jest.fn();
		global.WCNumberValidation = require( '../utils/number-validation' );
		global.wc = {
			wcSettings: { CURRENCY: { decimalSeparator: '.', thousandSeparator: ',' } },
			currency: { localiseMonetaryValue: ( config, value ) => value },
		};
		global.wp = { template: jest.fn() };
		global.ajaxurl = '';
		global.shippingZoneMethodsLocalizeScript = { strings: { invalid_number_format: 'Invalid price' } };
		global.Backbone = {
			Model: { extend: () => class {} },
			View: {
				extend: ( methods ) => {
					view = methods;
					return class { render() {} };
				},
			},
		};
		require( '../wc-shipping-zone-methods' );
		jest.runAllTimers();
		jest.useRealTimers();
	} );

	afterAll( () => {
		document.body.innerHTML = '';
		delete $.fn.sortable;
		delete global.jQuery;
		delete global.WCNumberValidation;
		delete global.wc;
		delete global.wp;
		delete global.ajaxurl;
		delete global.shippingZoneMethodsLocalizeScript;
		delete global.Backbone;
	} );

	test.each( [ 'none', 'unavailable' ] )( '%s restores the saved formula and checks other prices', ( choice ) => {
		document.body.innerHTML = `
			<div class="wc-backbone-modal-main">
				<input class="wc-shipping-modal-price" id="base">
				<label for="behavior">Class</label>
				<fieldset>
					<select id="behavior" class="wc-flat-rate-class-behavior" data-cost-id="cost">
						<option value="add">Add</option>
						<option value="${ choice }">Hide</option>
					</select>
					<p><span class="wc-flat-rate-unavailable-description"></span></p>
				</fieldset>
				<label for="cost">Cost</label>
				<fieldset><input class="wc-shipping-modal-price" id="cost" value="3 * [qty]"></fieldset>
				<button id="btn-ok">Save</button>
			</div>
		`;
		view.onModalLoaded( { data: { view: { possiblyAddShippingClassLink: jest.fn() } } }, 'wc-modal-shipping-method-settings' );
		const save = document.getElementById( 'btn-ok' );
		const behavior = document.getElementById( 'behavior' );
		$( '#base' ).val( 'bad' ).trigger( 'input' );
		$( '#cost' ).val( 'bad' ).trigger( 'input' );
		expect( save.disabled ).toBe( true );

		behavior.value = choice;
		behavior.dispatchEvent( new Event( 'change' ) );
		expect( $( '#cost' ).val() ).toBe( '3 * [qty]' );
		expect( save.disabled ).toBe( true );
		$( '#base' ).val( '5' ).trigger( 'input' );
		expect( save.disabled ).toBe( false );
	} );
} );
