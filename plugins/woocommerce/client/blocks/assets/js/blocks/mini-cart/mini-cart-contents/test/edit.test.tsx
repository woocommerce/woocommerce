import { render } from '@testing-library/react';
import Edit from '../edit';

jest.mock( '@wordpress/block-editor', () => ( {
	useBlockProps: () => ( {
		className: 'wp-block-woocommerce-mini-cart-contents',
	} ),
	InnerBlocks: () => null,
	InspectorControls: () => null,
} ) );

jest.mock( '@woocommerce/base-context', () => ( {
	EditorProvider: ( { children } ) => <>{ children }</>,
} ) );

jest.mock( '@wordpress/components', () => ( {
	PanelBody: () => null,
	__experimentalUnitControl: () => null,
} ) );

jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

jest.mock( '../../../cart-checkout-shared', () => ( {
	useForcedLayout: jest.fn(),
} ) );

jest.mock( '../../../../shared/hooks/use-theme-colors', () => ( {
	useThemeColors: jest.fn(),
} ) );

jest.mock( '../inner-blocks-style', () => ( {
	MiniCartInnerBlocksStyle: () => null,
} ) );

jest.mock( '../attributes', () => ( {
	attributes: {
		width: {
			default: '480px',
		},
	},
} ) );

describe( 'Mini-Cart contents editor', () => {
	it( 'applies the shared drawer class and keeps its editor wrapper class', () => {
		const { container } = render(
			<Edit
				clientId="mini-cart-contents"
				attributes={ {
					currentView: 'woocommerce/filled-mini-cart-contents-block',
					width: '480px',
				} }
				setAttributes={ jest.fn() }
			/>
		);

		const wrapper = container.querySelector(
			'.wc-block-mini-cart__drawer'
		);

		expect( wrapper ).toHaveClass(
			'wc-block-editor-mini-cart-contents__wrapper'
		);
	} );
} );
