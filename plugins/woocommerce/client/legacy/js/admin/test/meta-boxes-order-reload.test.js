describe( 'Order item recovery after a failed reload', () => {
	let $;

	beforeEach( () => {
		jest.useFakeTimers();
		jest.resetModules();
		$ = require( 'jquery' );
		global.jQuery = $;
		global.woocommerce_admin_meta_boxes = {
			i18n_reload_order_items: 'Reload order items',
		};
		$.fn.selectWoo = $.fn.stupidtable = jest.fn().mockReturnThis();
		$.fn.tipTip = $.fn.block = $.fn.unblock = jest.fn().mockReturnThis();
		document.body.innerHTML = `
			<div id="woocommerce-order-items">
				<div class="inside">
					<input name="stale" value="1">
					<button type="button" class="cancel-action" data-reload="true">Cancel</button>
					<button type="button" class="save-action">Save</button>
				</div>
			</div>`;
		require( '../meta-boxes-order' );
		jest.runAllTimers();
		jest.useRealTimers();
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		document.body.innerHTML = '';
		delete global.jQuery;
		delete global.woocommerce_admin_meta_boxes;
	} );

	test( 'keeps cancelled changes out of later saves when the reload fails', () => {
		const request = jest.spyOn( $, 'ajax' ).mockImplementation( () => {} );
		$( '.cancel-action' ).trigger( 'click' );
		request.mock.calls[ 0 ][ 0 ].error();
		expect( $( '.inside :input' ).serialize() ).toBe( '' );
		expect( document.activeElement.textContent ).toBe( 'Reload order items' );
	} );

	test( 'discards stale refund rows if reloading after deletion fails', () => {
		jest.spyOn( window, 'confirm' ).mockReturnValue( true );
		jest.spyOn( window, 'alert' ).mockImplementation( () => {} );
		const request = jest.spyOn( $, 'ajax' ).mockImplementation( () => {} );
		$( '.inside' ).append(
			'<table><tr class="refund" data-order_refund_id="1"><td><a class="delete_refund">Delete</a></td></tr></table>'
		);
		$( '.delete_refund' ).trigger( 'click' );
		request.mock.calls[ 0 ][ 0 ].success( {
			success: false,
			data: { error: 'Could not save order costs' },
		} );
		request.mock.calls[ 1 ][ 0 ].error();
		expect( $( '.refund' ) ).toHaveLength( 0 );
		expect( document.activeElement.textContent ).toBe( 'Reload order items' );
	} );

	test( 'retries the reload without resubmitting stale fields', () => {
		jest.spyOn( window, 'alert' ).mockImplementation( () => {} );
		const request = jest.spyOn( $, 'ajax' ).mockImplementation( () => {} );
		$( '.save-action' ).trigger( 'click' );
		request.mock.calls[ 0 ][ 0 ].success( {
			success: false,
			data: { error: 'Partial save', reload_items: true },
		} );
		expect( $( '[name=stale]' ).prop( 'disabled' ) ).toBe( true );
		request.mock.calls[ 1 ][ 0 ].error();
		expect( document.activeElement.textContent ).toBe( 'Reload order items' );
		document.activeElement.click();
		const retry = request.mock.calls[ 2 ][ 0 ];
		expect( retry.data.action ).toBe( 'woocommerce_load_order_items' );
		retry.success( '<input name="saved" value="2">' );
		expect( $( '.inside :input' ).serialize() ).toBe( 'saved=2' );
	} );
} );
