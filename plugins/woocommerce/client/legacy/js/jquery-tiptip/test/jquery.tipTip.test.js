/**
 * @jest-environment jest-fixed-jsdom
 */

/**
 * Runs WooCommerce's tipTip against the DOMPurify build that ships as `wc-dompurify`,
 * so a DOMPurify update that changes what tooltips keep or remove fails here.
 */
describe( 'tipTip tooltip sanitization', () => {
	let $;

	beforeAll( () => {
		jest.resetModules();
		$ = require( 'jquery' );
		global.jQuery = $;
		global.DOMPurify = require( 'dompurify' );
		require( '../jquery.tipTip' );
	} );

	afterAll( () => {
		document.body.innerHTML = '';
		delete global.jQuery;
		delete global.DOMPurify;
	} );

	/**
	 * Show a tooltip for the given data-tip value and return the tooltip's HTML.
	 *
	 * @param {string}   tip         The data-tip attribute value.
	 * @param {Function} beforeSetup Optional. Runs just before tipTip() sanitizes the value; returns a cleanup function.
	 * @return {string} The tooltip content HTML.
	 */
	function renderTip( tip, beforeSetup = () => () => {} ) {
		const $el = $( '<span class="woocommerce-help-tip"></span>' );
		$el.attr( 'data-tip', tip );
		$( 'body' ).append( $el );
		const cleanup = beforeSetup();
		$el.tipTip( { attribute: 'data-tip', delay: 0, fadeIn: 0 } );
		cleanup();
		$el.trigger( 'mouseenter' );
		const html = $( '#tiptip_content' ).html();
		$el.trigger( 'mouseleave' ).remove();
		return html;
	}

	test( 'keeps the formatting WooCommerce tooltips use', () => {
		expect(
			renderTip(
				'<strong>Billing:</strong> 1 Main St<br><br><em>Email:</em> <a href="mailto:a@example.com">a@example.com</a>'
			)
		).toBe(
			'<strong>Billing:</strong> 1 Main St<br><br><em>Email:</em> <a href="mailto:a@example.com">a@example.com</a>'
		);
	} );

	test.each( [
		[ 'event handler on an allowed tag', '<img src="x" onerror="alert(1)">', '<img src="x">' ],
		[ 'javascript: link', '<a href="javascript:alert(1)">x</a>', '<a>x</a>' ],
		[ 'script element', 'a<script>alert(1)</script>b', 'ab' ],
		[ 'tag outside the allow-list', '<svg onload="alert(1)"></svg>x', 'x' ],
	] )( 'removes a %s', ( _name, tip, expected ) => {
		expect( renderTip( tip ) ).toBe( expected );
	} );

	test( 'removes custom elements and their handlers when Object.prototype is polluted (CVE-2026-41238)', () => {
		// Pollute only while tipTip() sanitizes: jQuery's own animations break on a polluted prototype.
		const pollute = () => {
			Object.prototype.tagNameCheck = /.*/; // eslint-disable-line no-extend-native
			Object.prototype.attributeNameCheck = /.*/; // eslint-disable-line no-extend-native
			return () => {
				delete Object.prototype.tagNameCheck;
				delete Object.prototype.attributeNameCheck;
			};
		};

		expect(
			renderTip(
				'<x-x onfocus="alert(1)" tabindex="0" autofocus>t</x-x>',
				pollute
			)
		).toBe( 't' );
	} );
} );
