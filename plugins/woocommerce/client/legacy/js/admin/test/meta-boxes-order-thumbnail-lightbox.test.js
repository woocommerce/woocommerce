describe( 'Order item thumbnail lightbox', () => {
	let $;

	const thumbnailSrc = 'http://example.com/uploads/shirt-150x150.jpg';

	const fullSrc = 'http://example.com/uploads/shirt.jpg';

	const renderThumbnail = (
		src = thumbnailSrc,
		alt = 'Shirt',
		full = fullSrc
	) => {
		document.getElementById( 'woocommerce-order-items' ).innerHTML = `
			<table class="woocommerce_order_items">
				<tbody>
					<tr class="item">
						<td class="thumb">
							<div class="wc-order-item-thumbnail"${
								full ? ` data-full-src="${ full }"` : ''
							}>
								<img src="${ src }" alt="${ alt }">
							</div>
						</td>
					</tr>
				</tbody>
			</table>
		`;
	};

	const clickThumbnail = () =>
		$( '.wc-order-item-thumbnail img' ).trigger( 'click' );
	const lightbox = () => document.querySelector( '.wc-order-item-lightbox' );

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
		global.wp = { i18n: { _n: jest.fn(), sprintf: jest.fn() } };
		global.woocommerce_admin_meta_boxes = {
			currency_format_num_decimals: 2,
			rounding_precision: 6,
		};

		document.body.innerHTML = '<div id="woocommerce-order-items"></div>';
		require( '../meta-boxes-order' );
		jest.runAllTimers();
		jest.useRealTimers();
	} );

	afterEach( () => {
		// Close any open lightbox so listeners do not leak between tests.
		document.dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Escape' } ) );
	} );

	afterAll( () => {
		document.body.innerHTML = '';
		delete global.jQuery;
		delete global.accounting;
		delete global.woocommerce_admin;
		delete global.wp;
		delete global.woocommerce_admin_meta_boxes;
	} );

	test( 'opens the original upload when a thumbnail is clicked', () => {
		renderThumbnail();
		clickThumbnail();

		expect( lightbox() ).not.toBeNull();
		const image = lightbox().querySelector( 'img' );
		expect( image.getAttribute( 'src' ) ).toBe(
			'http://example.com/uploads/shirt.jpg'
		);
		expect( image.getAttribute( 'alt' ) ).toBe( 'Shirt' );
	} );

	test( 'falls back to the displayed src if the original does not load', () => {
		renderThumbnail();
		clickThumbnail();
		const image = lightbox().querySelector( 'img' );
		image.dispatchEvent( new Event( 'error' ) );

		expect( image.getAttribute( 'src' ) ).toBe( thumbnailSrc );
	} );

	test( 'uses the displayed src for a filtered thumbnail without a full-size URL', () => {
		const src = 'http://cdn.example.com/shirt-150x150.jpg?resize=150,150';
		renderThumbnail( src, 'Shirt', '' );
		clickThumbnail();

		expect( lightbox().querySelector( 'img' ).getAttribute( 'src' ) ).toBe( src );
	} );

	test( 'does not open when the thumbnail is wrapped in a link', () => {
		renderThumbnail();
		const img = document.querySelector( '.wc-order-item-thumbnail img' );
		const link = document.createElement( 'a' );
		link.href = '#';
		img.parentNode.replaceChild( link, img );
		link.appendChild( img );
		clickThumbnail();

		expect( lightbox() ).toBeNull();
	} );

	test( 'closes when the overlay is clicked', () => {
		renderThumbnail();
		clickThumbnail();
		lightbox().click();

		expect( lightbox() ).toBeNull();
	} );

	test( 'stays open when the enlarged image is clicked', () => {
		renderThumbnail();
		clickThumbnail();
		lightbox().querySelector( 'img' ).click();

		expect( lightbox() ).not.toBeNull();
	} );

	test( 'opens only one lightbox when init() has bound the handler twice', () => {
		renderThumbnail();
		window.dispatchEvent( new CustomEvent( 'wc_meta_boxes_order_items_init' ) );
		clickThumbnail();

		expect(
			document.querySelectorAll( '.wc-order-item-lightbox' )
		).toHaveLength( 1 );
	} );

	test( 'moves focus to the lightbox and restores it on close', () => {
		renderThumbnail();
		const button = document.createElement( 'button' );
		document.body.appendChild( button );
		button.focus();
		clickThumbnail();

		expect( document.activeElement ).toBe( lightbox() );

		document.dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Escape' } ) );
		expect( document.activeElement ).toBe( button );
		button.remove();
	} );

	test( 'closes when Escape is pressed but not for other keys', () => {
		renderThumbnail();
		clickThumbnail();

		document.dispatchEvent( new KeyboardEvent( 'keydown', { key: 'a' } ) );
		expect( lightbox() ).not.toBeNull();

		document.dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Escape' } ) );
		expect( lightbox() ).toBeNull();
	} );
} );
