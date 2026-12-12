describe( 'Order refund allocation', () => {
	let $;

	beforeAll( () => {
		jest.useFakeTimers();
		jest.resetModules();
		$ = require( 'jquery' );
		global.jQuery = $;
		global.accounting = require( '../../accounting/accounting' );
		global.woocommerce_admin = { mon_decimal_point: '.' };
		global.woocommerce_admin_meta_boxes = {};
		$.fn.selectWoo = $.fn.stupidtable = function () {
			return this;
		};
		document.body.innerHTML = '<div id="woocommerce-order-items"></div>';
		require( '../meta-boxes-order' );
		jest.runAllTimers();
		jest.useRealTimers();
	} );

	beforeEach( () => {
		Object.assign( global.woocommerce_admin_meta_boxes, {
			round_at_subtotal: 'no',
			currency_format_num_decimals: 2,
			rounding_precision: 4,
		} );
		global.woocommerce_admin.mon_decimal_point = '.';
		$( '#woocommerce-order-items' ).html( `
			<table class="woocommerce_order_items"><tbody></tbody></table>
			<div class="wc-order-refund-items"><input id="refund_amount"></div>
		` );
	} );

	afterAll( () => {
		$( document.body ).off();
		document.body.innerHTML = '';
		delete $.fn.selectWoo;
		delete $.fn.stupidtable;
		delete global.jQuery;
		delete global.accounting;
		delete global.woocommerce_admin;
		delete global.woocommerce_admin_meta_boxes;
		delete window.wcTracks;
	} );

	// Amounts on refund inputs are supplied by PHP, including its tax rounding and filters.
	const addItem = ( total, tax, quantity = 1, refunded = {} ) => {
		const localize = ( value ) => String( value ).replace( '.', global.woocommerce_admin.mon_decimal_point );
		const $row = $( `
			<tr class="item">
				<td><input class="quantity" value="${ quantity }"></td>
				<td><input class="line_total" data-total="${ localize( total ) }"></td>
				<td><input class="line_tax" data-tax_id="1" data-total_tax="${ localize( tax ) }"></td>
				<td class="refund">
					<input class="refund_order_item_qty" max="${ quantity - ( refunded.quantity || 0 ) }">
					<input class="refund_line_total"
						data-total="${ localize( total ) }" data-refunded="${ localize( refunded.total || 0 ) }">
					<input class="refund_line_tax" data-tax_id="1"
						data-total="${ localize( tax ) }" data-refunded="${ localize( refunded.tax || 0 ) }">
				</td>
			</tr>
		` );
		$( '.woocommerce_order_items tbody' ).append( $row );
		return $row;
	};

	test.each( [ 1.22, 1.23, 1.21 ] )( 'uses PHP-provided tax %s without applying a JS tax rounding mode', ( tax ) => {
		const $row = addItem( 0, tax );
		$row.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );

		expect( $row.find( '.refund_line_tax' ).val() ).toBe( String( tax ) );
		expect( $( '#refund_amount' ).val() ).toBe( String( tax ) );
	} );

	test.each( [ '.', ',' ] )( 'refunds a 7.35 item with decimal separator %s', ( decimalPoint ) => {
		global.woocommerce_admin.mon_decimal_point = decimalPoint;
		const $row = addItem( 6.13, 1.22 );
		$row.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );

		expect( $row.find( '.refund_line_tax' ).val() ).toBe( `1${ decimalPoint }22` );
		expect( $( '#refund_amount' ).val() ).toBe( `7${ decimalPoint }35` );
	} );

	test( 'prorates partial refunds from the rounded original line tax', () => {
		const $row = addItem( 10, 0.33, 2 );
		$row.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );

		expect( $row.find( '.refund_line_tax' ).val() ).toBe( '0.17' );
		expect( $( '#refund_amount' ).val() ).toBe( '5.17' );
	} );

	test( 'keeps manually entered refund amounts editable', () => {
		const $row = addItem( 0, 0 );
		$row.find( '.refund_line_total' ).val( '6.13' ).trigger( 'change' );
		$row.find( '.refund_line_tax' ).val( '1.22' ).trigger( 'change' );

		expect( $( '#refund_amount' ).val() ).toBe( '7.35' );
	} );

	test( 'preserves unrounded taxes when rounding at subtotal level', () => {
		global.woocommerce_admin_meta_boxes.round_at_subtotal = 'yes';
		const $row = addItem( 6.125, 1.225 );
		$row.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );

		expect( $row.find( '.refund_line_tax' ).val() ).toBe( '1.225' );
		expect( $( '#refund_amount' ).val() ).toBe( '7.35' );
	} );

	test.each( [
		[ 0, 25, '13' ],
		[ 3, 2.469, '1.235' ],
	] )( 'uses currency precision %s for partial refunds', ( decimals, tax, expected ) => {
		global.woocommerce_admin_meta_boxes.currency_format_num_decimals = decimals;
		const $row = addItem( 0, tax, 2 );
		$row.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );

		expect( $row.find( '.refund_line_tax' ).val() ).toBe( expected );
		expect( $( '#refund_amount' ).val() ).toBe( expected );
	} );

	test.each( [ '.', ',' ] )( 'refunds exclusive-price units successively with separator %s', ( decimalPoint ) => {
		global.woocommerce_admin.mon_decimal_point = decimalPoint;
		const $first = addItem( 12.26, 2.45, 2 );
		$first.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );
		expect( $( '#refund_amount' ).val() ).toBe( `7${ decimalPoint }36` );
		expect( $first.find( '.refund_line_tax' ).val() ).toBe( `1${ decimalPoint }23` );

		$first.remove();
		const $last = addItem( 12.26, 2.45, 2, { quantity: 1, total: 6.13, tax: 1.23 } );
		$last.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );
		expect( $last.find( '.refund_line_tax' ).val() ).toBe( `1${ decimalPoint }22` );
		expect( $( '#refund_amount' ).val() ).toBe( `7${ decimalPoint }35` );
	} );

	test( 'prorates the remaining amounts, not the original per-unit amounts', () => {
		const $row = addItem( 18.39, 3.68, 3, { quantity: 1, total: 7, tax: 1.5 } );
		$row.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );

		expect( $row.find( '.refund_line_total' ).val() ).toBe( '5.7' );
		expect( $row.find( '.refund_line_tax' ).val() ).toBe( '1.09' );
		expect( $( '#refund_amount' ).val() ).toBe( '6.79' );
	} );

	test( 'allocates the remaining line total as well as tax to the final unit', () => {
		const $row = addItem( 10, 0.33, 3, { quantity: 2, total: 6.66, tax: 0.22 } );
		$row.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );

		expect( $row.find( '.refund_line_total' ).val() ).toBe( '3.34' );
		expect( $row.find( '.refund_line_tax' ).val() ).toBe( '0.11' );
		expect( $( '#refund_amount' ).val() ).toBe( '3.45' );
	} );

	test( 'exhausts the original amounts over three successive refunds', () => {
		let refundedTotal = 0;
		let refundedTax = 0;
		for ( let quantity = 0; quantity < 3; quantity++ ) {
			$( '.woocommerce_order_items tbody' ).empty();
			const $row = addItem( 10, 0.05, 3, { quantity, total: refundedTotal, tax: refundedTax } );
			$row.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );

			const total = Number( $row.find( '.refund_line_total' ).val() );
			const tax = Number( $row.find( '.refund_line_tax' ).val() );
			expect( total ).toBeLessThanOrEqual( 10 - refundedTotal + 1e-10 );
			expect( tax ).toBeLessThanOrEqual( 0.05 - refundedTax + 1e-10 );
			refundedTotal += total;
			refundedTax += tax;
		}
		expect( refundedTotal ).toBeCloseTo( 10 );
		expect( refundedTax ).toBeCloseTo( 0.05 );
	} );

	test( 'accounts for amount-only refunds without reducing the remaining quantity', () => {
		const $row = addItem( 12.26, 2.45, 2, { total: 2, tax: 0.4 } );
		$row.find( '.refund_order_item_qty' ).val( 2 ).trigger( 'change' );

		expect( $row.find( '.refund_line_total' ).val() ).toBe( '10.26' );
		expect( $row.find( '.refund_line_tax' ).val() ).toBe( '2.05' );
		expect( $( '#refund_amount' ).val() ).toBe( '12.31' );
	} );

	test.each( [ '', 0, -1, 'invalid' ] )( 'clears amounts for a nonpositive or invalid quantity %s', ( quantity ) => {
		const $row = addItem( 12.26, 2.45, 2 );
		$row.find( '.refund_order_item_qty' ).val( quantity ).trigger( 'change' );
		expect( $( '#refund_amount' ).val() ).toBe( '0.00' );
	} );

	test.each( [
		[ 2, 2, 0, 0 ],
		[ 2, 0, 12.26, 2.45 ],
		[ 2, 1, 13, 3 ],
	] )( 'never suggests more than the remainder (quantity %s, refunded %s/%s/%s)', ( quantity, refundedQuantity, total, tax ) => {
		const $row = addItem( 12.26, 2.45, 2, { quantity: refundedQuantity, total, tax } );
		$row.find( '.refund_order_item_qty' ).val( quantity ).trigger( 'change' );
		expect( $( '#refund_amount' ).val() ).toBe( '0.00' );
	} );

	test( 'caps an excessive quantity at the remaining amounts', () => {
		const $row = addItem( 12.26, 2.45, 2, { quantity: 1, total: 6.13, tax: 1.23 } );
		$row.find( '.refund_order_item_qty' ).val( 10 ).trigger( 'change' );
		expect( $( '#refund_amount' ).val() ).toBe( '7.35' );
	} );

	test( 'supports fractional remaining quantities', () => {
		const $row = addItem( 23, 4.6, 2.3, { quantity: 0.1, total: 1, tax: 0.2 } );
		$row.find( '.refund_order_item_qty' ).val( 2.2 ).trigger( 'change' );
		expect( $( '#refund_amount' ).val() ).toBe( '26.40' );
	} );

	test( 'allocates each tax rate independently', () => {
		const $row = addItem( 12.26, 2.45, 2, { quantity: 1, total: 6.13, tax: 1.23 } );
		$row.find( '.refund' ).append( '<input class="refund_line_tax" data-tax_id="2" data-total="0.61" data-refunded="0.31">' );
		$row.find( '.refund_order_item_qty' ).val( 1 ).trigger( 'change' );

		expect( $row.find( '.refund_line_tax[data-tax_id="1"]' ).val() ).toBe( '1.22' );
		expect( $row.find( '.refund_line_tax[data-tax_id="2"]' ).val() ).toBe( '0.3' );
		expect( $( '#refund_amount' ).val() ).toBe( '7.65' );
	} );
} );
