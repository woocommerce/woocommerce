const $ = require( 'jquery' );

describe( 'Product gallery zoom', () => {
	afterEach( () => {
		jest.restoreAllMocks();
		document.body.replaceChildren();
		delete window.jQuery;
	} );

	it( 'pans the zoomed image with a transform, without changing its position', () => {
		window.jQuery = $;
		require( '../jquery.zoom' );

		// jsdom has no layout, so give the gallery image a size.
		jest.spyOn( $.fn, 'outerWidth' ).mockReturnValue( 100 );
		jest.spyOn( $.fn, 'outerHeight' ).mockReturnValue( 100 );

		const target = document.body.appendChild( document.createElement( 'div' ) );
		const img = document.createElement( 'img' );
		img.width = 300;
		img.height = 300;

		const zoom = $.zoom( target, target, img, 1 );
		zoom.init();
		zoom.move( { pageX: 25, pageY: 40 } );

		expect( img.style.transform ).toBe( 'translate(-50px, -80px)' );
		expect( img.style.left ).toBe( '0px' );
		expect( img.style.top ).toBe( '0px' );
	} );
} );
