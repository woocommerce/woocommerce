describe( 'Order refund amounts for a refund quantity', () => {
	let $;

	// One line: its price before tax, its tax, its quantity, and the quantity and amounts already refunded. linesLeft and
	// remaining are set for an order whose total may be rounded at the store's precision.
	const renderOrderItems = ( {
		total,
		tax,
		qty,
		refundedQty = 0,
		refundedTotal = 0,
		refundedTax = 0,
		linesLeft,
		remaining,
	} ) => {
		const roundingGap =
			undefined === linesLeft
				? ''
				: `data-lines_left="${ linesLeft }" data-remaining="${ remaining }"`;
		document.getElementById( 'woocommerce-order-items' ).innerHTML = `
			<table class="woocommerce_order_items">
				<tbody>
					<tr class="item" data-order_item_id="1">
						<td class="quantity">
							<input type="number" class="quantity" value="${ qty }">
							<div class="refund">
								<input type="number" class="refund_order_item_qty"
									data-can-restock="no" data-refunded_qty="${ refundedQty }">
							</div>
						</td>
						<td class="line_cost">
							<input type="text" class="line_total" data-total="${ total }">
							<div class="refund">
								<input type="text" class="refund_line_total" data-refunded_total="${ refundedTotal }">
							</div>
						</td>
						<td class="line_tax">
							<input type="text" class="line_tax" data-total_tax="${ tax }" data-tax_id="1">
							<div class="refund">
								<input type="text" class="refund_line_tax" data-tax_id="1" data-refunded_tax="${ refundedTax }">
							</div>
						</td>
					</tr>
				</tbody>
			</table>
			<div class="wc-order-refund-items">
				<input type="checkbox" id="restock_refunded_items">
				<p id="restock_refunded_items_description"></p>
				<input type="text" id="refund_amount" ${ roundingGap }>
			</div>
		`;
	};

	const refund = ( qty ) => {
		$( 'input.refund_order_item_qty' ).val( qty ).trigger( 'change' );

		return {
			total: $( 'input.refund_line_total' ).val(),
			tax: $( 'input.refund_line_tax' ).val(),
			amount: $( '#refund_amount' ).val(),
		};
	};

	// The order's prices include tax, each line rounds its own tax, and unrounded taxes round half up.
	const storeSettings = ( settings = {} ) => {
		Object.assign(
			global.woocommerce_admin_meta_boxes,
			{
				order_prices_include_tax: 'yes',
				round_at_subtotal: 'no',
				tax_rounding_mode: 1,
			},
			settings
		);
	};

	beforeAll( () => {
		// jQuery binds document-ready callbacks on a timer once the document is loaded.
		jest.useFakeTimers();
		jest.resetModules();

		$ = require( 'jquery' );
		global.jQuery = $;
		global.accounting = require( '../../accounting/accounting' );
		$.fn.selectWoo = jest.fn().mockReturnThis();
		$.fn.stupidtable = jest.fn().mockReturnThis();
		global.woocommerce_admin = { mon_decimal_point: '.' };
		global.wp = {
			i18n: {
				_n: ( single, plural, number ) =>
					1 === number ? single : plural,
				sprintf: ( format, value ) => format.replace( '%s', value ),
			},
		};
		global.woocommerce_admin_meta_boxes = {
			currency_format_num_decimals: 2,
			rounding_precision: 6,
		};

		document.body.innerHTML = '<div id="woocommerce-order-items"></div>';
		require( '../meta-boxes-order' );
		jest.runAllTimers();
		jest.useRealTimers();
	} );

	beforeEach( () => storeSettings() );

	afterAll( () => {
		document.body.innerHTML = '';
		delete global.jQuery;
		delete global.accounting;
		delete global.woocommerce_admin;
		delete global.wp;
		delete global.woocommerce_admin_meta_boxes;
	} );

	test( 'refunds one unit of a £2.00 item as £2.00', () => {
		// Two at £2.00 with 20% VAT: £3.33 + £0.67.
		renderOrderItems( { total: '3.33', tax: '0.67', qty: 2 } );

		expect( refund( 1 ) ).toEqual( {
			total: '1.66',
			tax: '0.34',
			amount: '2.00',
		} );
	} );

	test( 'refunds part of a line and then the rest without going over the line', () => {
		// Two units sharing £4.01 (£3.34 + £0.67): the first refund rounds the half penny up, the rest takes what is left.
		renderOrderItems( { total: '3.34', tax: '0.67', qty: 2 } );
		const first = refund( 1 );

		renderOrderItems( {
			total: '3.34',
			tax: '0.67',
			qty: 2,
			refundedQty: 1,
		} );
		const rest = refund( 1 );

		expect( [ first.amount, rest.amount ] ).toEqual( [ '2.01', '2.00' ] );
		expect( Number( first.total ) + Number( rest.total ) ).toBeCloseTo(
			3.34
		);
		expect( Number( first.tax ) + Number( rest.tax ) ).toBeCloseTo( 0.67 );
	} );

	test( 'refunds what is left when an earlier refund was typed by hand', () => {
		// Two untaxed units sharing £4.01. The first refund was typed as £2.00, so £2.01 is left.
		renderOrderItems( {
			total: '4.01',
			tax: '0',
			qty: 2,
			refundedQty: 1,
			refundedTotal: '2.00',
		} );

		expect( refund( 1 ) ).toEqual( {
			total: '2.01',
			tax: '0',
			amount: '2.01',
		} );
	} );

	test( 'refunds what is left of each amount after a smaller refund', () => {
		// 2 x £9.99 (£16.65 + £3.33). The first unit was refunded as £7.50 + £1.50.
		renderOrderItems( {
			total: '16.65',
			tax: '3.33',
			qty: 2,
			refundedQty: 1,
			refundedTotal: '7.50',
			refundedTax: '1.50',
		} );

		expect( refund( 1 ) ).toEqual( {
			total: '9.15',
			tax: '1.83',
			amount: '10.98',
		} );
	} );

	test( 'refunds what is left of the rounded amounts on a line stored unrounded', () => {
		// £3.99 stored as £3.325 + £0.665, charged with tax rounded half down: £3.33 + £0.66.
		storeSettings( { tax_rounding_mode: 2 } );
		renderOrderItems( { total: '3.325', tax: '0.665', qty: 2 } );
		const first = refund( 1 );

		renderOrderItems( {
			total: '3.325',
			tax: '0.665',
			qty: 2,
			refundedQty: 1,
			refundedTotal: first.total,
			refundedTax: first.tax,
		} );

		expect( first ).toEqual( {
			total: '1.67',
			tax: '0.33',
			amount: '2.00',
		} );
		expect( refund( 1 ) ).toEqual( {
			total: '1.66',
			tax: '0.33',
			amount: '1.99',
		} );
	} );

	test( 'refunds each unit of a line with a negative quantity as positive amounts', () => {
		// -2 units sharing -£4.01 (-£3.34 + -£0.67).
		renderOrderItems( { total: '-3.34', tax: '-0.67', qty: -2 } );
		const first = refund( 1 );

		renderOrderItems( {
			total: '-3.34',
			tax: '-0.67',
			qty: -2,
			refundedQty: 1,
			refundedTotal: first.total,
			refundedTax: first.tax,
		} );

		expect( first ).toEqual( {
			total: '1.67',
			tax: '0.34',
			amount: '2.01',
		} );
		expect( refund( 1 ) ).toEqual( {
			total: '1.67',
			tax: '0.33',
			amount: '2.00',
		} );
	} );

	test( 'refunds nothing for a quantity of 0 after every unit was refunded', () => {
		// Two units sharing £4.00, both refunded for £2.00 in total.
		renderOrderItems( {
			total: '4.00',
			tax: '0',
			qty: 2,
			refundedQty: 2,
			refundedTotal: '2.00',
		} );

		expect( refund( 0 ) ).toEqual( {
			total: '0',
			tax: '0',
			amount: '0.00',
		} );
	} );

	test( 'refunds what is left of an untaxed line after tax was refunded on it by hand', () => {
		// Two units sharing £4.00 with no tax. The first unit was refunded as £1.00 + £0.50 tax, so £2.50 is left.
		renderOrderItems( {
			total: '4.00',
			tax: '0',
			qty: 2,
			refundedQty: 1,
			refundedTotal: '1.00',
			refundedTax: '0.50',
		} );

		expect( refund( 1 ) ).toEqual( {
			total: '2.5',
			tax: '0',
			amount: '2.50',
		} );
	} );

	test( 'refunds the last unit as its share when an earlier refund only restocked', () => {
		// 2 x £9.99 (£16.65 + £3.33). The first unit was refunded with no money.
		renderOrderItems( {
			total: '16.65',
			tax: '3.33',
			qty: 2,
			refundedQty: 1,
		} );

		expect( refund( 1 ) ).toEqual( {
			total: '8.33',
			tax: '1.66',
			amount: '9.99',
		} );
	} );

	test( 'refunds the rounded tax of a line whose tax is stored unrounded', () => {
		// A price entered without tax: £3.34 + £0.668 tax, charged £4.01.
		storeSettings( { order_prices_include_tax: 'no' } );
		renderOrderItems( { total: '3.34', tax: '0.668', qty: 2 } );

		expect( refund( 2 ) ).toEqual( {
			total: '3.34',
			tax: '0.67',
			amount: '4.01',
		} );
	} );

	test( 'rounds a half penny of tax up when prices are entered without tax', () => {
		// £6.70 + £1.005 tax, charged £7.71. 1.005 * 100 is 100.49999999999999 as a float.
		storeSettings( { order_prices_include_tax: 'no' } );
		renderOrderItems( { total: '6.70', tax: '1.005', qty: 1 } );

		expect( refund( 1 ) ).toEqual( {
			total: '6.7',
			tax: '1.01',
			amount: '7.71',
		} );
	} );

	test.each( [
		[ 'rounds its tax half up by default', 1, '8.32', '1.67' ],
		[
			'rounds its tax half down when WC_TAX_ROUNDING_MODE is set to it',
			2,
			'8.33',
			'1.66',
		],
	] )(
		'refunds an order placed before prices were split: %s',
		( _name, mode, total, tax ) => {
			// £9.99 stored as £8.325 + £1.665, charged as £8.33 + £1.66.
			storeSettings( { tax_rounding_mode: mode } );
			renderOrderItems( { total: '8.325', tax: '1.665', qty: 1 } );

			expect( refund( 1 ) ).toEqual( { total, tax, amount: '9.99' } );
		}
	);

	test( 'refunds part of a line and then the rest when tax is rounded at subtotal level', () => {
		// £3.99 with 20% VAT, stored unrounded: £3.325 + £0.665. The tax shares stay unrounded.
		storeSettings( { round_at_subtotal: 'yes' } );
		renderOrderItems( { total: '3.325', tax: '0.665', qty: 2 } );
		const first = refund( 1 );

		renderOrderItems( {
			total: '3.325',
			tax: '0.665',
			qty: 2,
			refundedQty: 1,
		} );
		const rest = refund( 1 );

		expect( first ).toEqual( {
			total: '1.6675',
			tax: '0.3325',
			amount: '2.00',
		} );
		expect( rest ).toEqual( {
			total: '1.6575',
			tax: '0.3325',
			amount: '1.99',
		} );
	} );

	test( 'refunds no more than the price before tax when prices exclude tax and tax is rounded at subtotal level', () => {
		// £1.99 + £0.398 tax, kept unrounded until the order's tax total.
		storeSettings( {
			order_prices_include_tax: 'no',
			round_at_subtotal: 'yes',
		} );
		renderOrderItems( { total: '1.99', tax: '0.398', qty: 1 } );

		expect( refund( 1 ) ).toMatchObject( {
			total: '1.99',
			tax: '0.398',
		} );
	} );

	test( 'refunds an order placed before prices were split, whose line is not a whole price, as it was charged', () => {
		// £4.995 stored as £4.1625 + £0.8325 and charged as £4.16 + £0.83.
		renderOrderItems( { total: '4.1625', tax: '0.8325', qty: 1 } );

		expect( refund( 1 ) ).toEqual( {
			total: '4.16',
			tax: '0.83',
			amount: '4.99',
		} );
	} );

	test( 'keeps the price before tax unrounded when prices exclude tax and tax is rounded at subtotal level', () => {
		// £4.995 + £0.999 tax, charged £5.99.
		storeSettings( {
			order_prices_include_tax: 'no',
			round_at_subtotal: 'yes',
		} );
		renderOrderItems( { total: '4.995', tax: '0.999', qty: 1 } );

		expect( refund( 1 ) ).toEqual( {
			total: '4.995',
			tax: '0.999',
			amount: '5.99',
		} );
	} );

	test( 'refunds what is left of a total rounded at the store precision when the refund takes the rest of the lines', () => {
		// A USD order on a JPY store: $9.00 + $0.90 tax, its total calculated as $10.
		storeSettings( { order_prices_include_tax: 'no' } );
		renderOrderItems( {
			total: '9',
			tax: '0.9',
			qty: 1,
			linesLeft: '9.90',
			remaining: '10.00',
		} );

		expect( refund( 1 ) ).toEqual( {
			total: '9',
			tax: '0.9',
			amount: '10.00',
		} );
	} );

	test( 'refunds the line amounts of a total rounded at the store precision while some of the lines are left', () => {
		// Two units sharing $9.00 + $0.90 tax, the order total calculated as $10.
		storeSettings( { order_prices_include_tax: 'no' } );
		renderOrderItems( {
			total: '9',
			tax: '0.9',
			qty: 2,
			linesLeft: '9.90',
			remaining: '10.00',
		} );

		expect( refund( 1 ).amount ).toBe( '4.95' );
	} );
} );
