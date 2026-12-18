describe( 'Shipping zone method settings modal', () => {
	let $;
	let postSpy;

	// Mirrors @woocommerce/currency: drop thousands separators and use "." as the decimal separator.
	const unformatLocalisedMonetaryValue = ( config, value ) =>
		String( value )
			.split( config.thousandSeparator )
			.join( '' )
			.replace( config.decimalSeparator, '.' );

	beforeAll( () => {
		// jQuery binds document-ready callbacks on a timer once the document is loaded.
		jest.useFakeTimers();
		jest.resetModules();

		$ = require( 'jquery' );
		global.jQuery = $;

		// Minimal stand-ins for the plugins and libraries WordPress loads before this script.
		$.fn.block = jest.fn();
		$.fn.unblock = jest.fn();
		$.fn.tipTip = jest.fn();
		$.fn.sortable = jest.fn();

		global._ = {
			indexBy: ( list, key ) =>
				Object.fromEntries( ( list || [] ).map( ( item ) => [ item[ key ], item ] ) ),
			size: ( obj ) => Object.keys( obj || {} ).length,
			isEmpty: ( obj ) => Object.keys( obj || {} ).length === 0,
			each: ( obj, fn ) => Object.keys( obj || {} ).forEach( ( key ) => fn( obj[ key ], key ) ),
		};

		global.Backbone = {
			Model: {
				extend: ( proto ) =>
					function ( attributes ) {
						Object.assign( this, proto );
						this.attributes = Object.assign( {}, attributes );
						this.get = ( key ) => this.attributes[ key ];
						this.set = ( key, value ) => {
							this.attributes[ key ] = value;
						};
						this.trigger = jest.fn();
					},
			},
			View: {
				extend: ( proto ) =>
					function ( options ) {
						Object.assign( this, proto );
						this.model = options.model;
						this.el = options.el;
						this.$el = options.el;
						this.listenTo = jest.fn();
						this.initialize();
					},
			},
		};

		global.wp = { template: () => () => '' };
		global.ajaxurl = '/wp-admin/admin-ajax.php';
		global.shippingZoneMethodsLocalizeScript = {
			methods: [],
			zone_id: 1,
			zone_name: 'Zone',
			wc_shipping_zones_nonce: 'nonce',
			strings: { default_zone_name: 'Zone' },
		};

		// Store using "." as the thousands separator and no decimals.
		window.wc = {
			wcSettings: {
				CURRENCY: {
					symbol: '€',
					symbolPosition: 'left',
					precision: 0,
					decimalSeparator: ',',
					thousandSeparator: '.',
				},
			},
			currency: { unformatLocalisedMonetaryValue },
		};

		document.body.innerHTML = `
			<table class="wc-shipping-zone-methods">
				<tbody class="wc-shipping-zone-method-rows"></tbody>
			</table>
			<button class="wc-shipping-zone-method-save"></button>
			<button class="wc-shipping-zone-add-method"></button>
		`;

		require( '../wc-shipping-zone-methods' );
		jest.runAllTimers();
		jest.useRealTimers();
	} );

	beforeEach( () => {
		postSpy = jest.spyOn( $, 'post' ).mockReturnValue( { fail: jest.fn() } );
	} );

	afterEach( () => {
		postSpy.mockRestore();
	} );

	afterAll( () => {
		document.body.innerHTML = '';
		delete global.jQuery;
		delete global._;
		delete global.Backbone;
		delete global.wp;
		delete global.ajaxurl;
		delete global.shippingZoneMethodsLocalizeScript;
		delete window.wc;
	} );

	const submitSettings = ( postedData ) => {
		$( document.body ).trigger( 'wc_backbone_modal_response', [
			'wc-modal-shipping-method-settings',
			postedData,
		] );

		return postSpy.mock.calls[ 0 ][ 1 ].data;
	};

	test.each( [
		[ 'woocommerce_local_pickup_cost', '1.000', '1000' ],
		[ 'woocommerce_flat_rate_cost', '1.000', '1000' ],
		[ 'woocommerce_free_shipping_min_amount', '2.500', '2500' ],
	] )(
		'converts %s from the localised format to a plain number before saving',
		( field, localisedValue, expected ) => {
			const savedData = submitSettings( {
				instance_id: '5',
				[ field ]: localisedValue,
			} );

			expect( savedData[ field ] ).toBe( expected );
		}
	);
} );
