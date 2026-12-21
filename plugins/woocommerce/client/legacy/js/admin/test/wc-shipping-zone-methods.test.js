describe( 'Shipping method settings modal price validation', () => {
	let $;

	// Only the parts of Backbone and Underscore the script touches while it loads and opens the modal.
	const createBackboneStub = () => {
		const extend = function ( protoProps ) {
			const Parent = this;
			function Child( ...args ) {
				Parent.apply( this, args );
			}
			Child.prototype = Object.assign(
				Object.create( Parent.prototype ),
				protoProps
			);
			return Child;
		};

		function Model( attributes ) {
			this.attributes = Object.assign( {}, attributes );
		}
		Model.prototype.get = function ( key ) {
			return this.attributes[ key ];
		};
		Model.prototype.set = function ( key, value ) {
			this.attributes[ key ] = value;
		};
		Model.prototype.trigger = function () {};
		Model.extend = extend;

		function View( options ) {
			this.model = options.model;
			this.el = options.el;
			this.$el = $( options.el );
			this.initialize( options );
		}
		View.prototype.listenTo = function () {};
		View.extend = extend;

		return { Model, View };
	};

	const underscoreStub = {
		indexBy: ( list, key ) =>
			Object.values( list || {} ).reduce( ( indexed, item ) => {
				indexed[ item[ key ] ] = item;
				return indexed;
			}, {} ),
		size: ( object ) => Object.keys( object || {} ).length,
		sortBy: ( object, iteratee ) =>
			Object.values( object ).sort(
				( a, b ) => iteratee( a ) - iteratee( b )
			),
	};

	beforeAll( () => {
		// jQuery binds document-ready callbacks on a timer once the document is loaded.
		jest.useFakeTimers();
		jest.resetModules();

		$ = require( 'jquery' );
		global.jQuery = $;
		global.Backbone = createBackboneStub();
		global._ = underscoreStub;
		global.ajaxurl = '/wp-admin/admin-ajax.php';
		global.wp = { template: () => () => '' };
		global.WCNumberValidation = require( '../utils/number-validation' );
		global.shippingZoneMethodsLocalizeScript = {
			zone_id: 1,
			zone_name: 'Zone',
			methods: {
				1: {
					instance_id: 1,
					id: 'flat_rate',
					method_order: 1,
					enabled: 'yes',
					has_settings: true,
				},
			},
			strings: {
				yes: 'Yes',
				no: 'No',
				invalid_number_format: 'Invalid number format',
			},
		};
		window.wc = {
			wcSettings: {
				CURRENCY: {
					decimalSeparator: '.',
					thousandSeparator: ',',
					precision: 2,
				},
			},
			currency: { localiseMonetaryValue: ( config, value ) => value },
		};
		[ 'block', 'unblock', 'tipTip', 'sortable' ].forEach( ( plugin ) => {
			$.fn[ plugin ] = function () {
				return this;
			};
		} );

		document.body.innerHTML = `
			<table class="wc-shipping-zone-methods">
				<tbody class="wc-shipping-zone-method-rows"></tbody>
			</table>
			<div class="wc-backbone-modal-main">
				<article class="wc-modal-shipping-method-settings" data-id="1" data-status="existing" data-shipping-classes-count="1">
					<form>
						<fieldset>
							<input type="text" class="wc-shipping-modal-price" id="woocommerce_flat_rate_cost">
						</fieldset>
						<fieldset>
							<input type="text" class="wc-shipping-modal-price" id="woocommerce_flat_rate_no_class_cost">
						</fieldset>
						<a href="#" class="wc-shipping-method-add-class-costs">Add shipping class costs</a>
					</form>
				</article>
				<footer>
					<button id="btn-ok">Save</button>
				</footer>
			</div>
		`;

		require( '../wc-shipping-zone-methods' );
		jest.runAllTimers();
		jest.useRealTimers();

		$( document.body ).trigger( 'wc_backbone_modal_loaded', [
			'wc-modal-shipping-method-settings',
		] );
	} );

	afterAll( () => {
		document.body.innerHTML = '';
		delete global.jQuery;
		delete global.Backbone;
		delete global._;
		delete global.ajaxurl;
		delete global.wp;
		delete global.WCNumberValidation;
		delete global.shippingZoneMethodsLocalizeScript;
		delete window.wc;
	} );

	test( 'keeps Save disabled while another price field is still invalid', () => {
		const saveButton = document.getElementById( 'btn-ok' );
		const classCostsLink = document.querySelector(
			'.wc-shipping-method-add-class-costs'
		);

		$( '#woocommerce_flat_rate_cost' ).val( '1.2.3' ).trigger( 'input' );
		expect( saveButton.disabled ).toBe( true );
		expect( classCostsLink.style.display ).toBe( 'none' );

		// A valid entry in a second field must not unlock Save while the first stays invalid.
		$( '#woocommerce_flat_rate_no_class_cost' )
			.val( '5' )
			.trigger( 'input' );
		expect( saveButton.disabled ).toBe( true );
		expect( classCostsLink.style.display ).toBe( 'none' );

		$( '#woocommerce_flat_rate_cost' ).val( '10.00' ).trigger( 'input' );
		expect( saveButton.disabled ).toBe( false );
		expect( classCostsLink.style.display ).not.toBe( 'none' );
	} );
} );
