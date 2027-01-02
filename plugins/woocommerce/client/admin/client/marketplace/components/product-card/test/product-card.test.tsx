/**
 * External dependencies
 */
import { fireEvent, render } from '@testing-library/react';
import React from 'react';
import { recordEvent } from '@woocommerce/tracks';

jest.mock( '@woocommerce/navigation', () => ( {
	getNewPath: jest.fn( () => '/new-path' ),
	navigateTo: jest.fn(),
	useQuery: jest.fn( () => ( {} ) ),
} ) );

jest.mock( '@woocommerce/tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

// The preview modal loads its own data; these tests only care about the card.
jest.mock(
	'../../product-preview-modal/product-preview-modal',
	() => () => null
);

jest.mock( '@woocommerce/data', () => ( {
	useUser: jest.fn( () => ( {
		user: null,
		currentUserCan: jest.fn( () => false ),
	} ) ),
} ) );

/**
 * Internal dependencies
 */
import ProductCard, { ProductCardProps } from '../product-card';
import { MarketplaceContext } from '../../../contexts/marketplace-context';
import { MarketplaceContextType } from '../../../contexts/types';
import {
	Product,
	ProductCardType,
	ProductType,
} from '../../product-list/types';

const context = {
	selectedTab: 'discover',
	isProductInstalled: () => false,
	iamSettings: {
		quality_badge: {
			enabled: true,
			label: 'Excellence Verified',
			tooltip: 'Verified against WooCommerce standards.',
		},
	},
	productPreviewVariation: null,
} as unknown as MarketplaceContextType;

const product: Product = {
	id: 1,
	title: 'Test extension',
	image: '',
	type: ProductType.extension,
	description: '',
	vendorName: '',
	vendorUrl: '',
	icon: '',
	url: 'https://woocommerce.com/products/test-product/',
	price: 0,
	isInstallable: false,
	currency: 'USD',
	isOnSale: false,
	regularPrice: 0,
	averageRating: 4.5,
	reviewsCount: 10,
	hasQualityBadge: true,
};

function renderCard(
	cardType: ProductCardType,
	productOverrides: Partial< Product > = {},
	contextOverrides: Partial< MarketplaceContextType > = {},
	cardProps: Partial< ProductCardProps > = {}
) {
	return render(
		<MarketplaceContext.Provider
			value={ { ...context, ...contextOverrides } }
		>
			<ProductCard
				type={ ProductType.extension }
				product={ { ...product, ...productOverrides } }
				cardType={ cardType }
				tracksData={ { position: 1 } }
				{ ...cardProps }
			/>
		</MarketplaceContext.Provider>
	);
}

function getBadge( container: HTMLElement ) {
	return container.querySelector( '.woocommerce-marketplace__quality-badge' );
}

describe( 'ProductCard quality badge placement', () => {
	it( 'renders the badge between the title and the price on compact cards', () => {
		const { container } = renderCard( ProductCardType.compact );
		const badge = getBadge( container );
		const meta = container.querySelector(
			'.woocommerce-marketplace__product-card__meta'
		);
		const footer = container.querySelector(
			'.woocommerce-marketplace__product-card__footer'
		);

		expect( badge ).not.toBeNull();
		expect( badge?.parentElement ).toBe( meta );
		expect( footer?.contains( badge ) ).toBe( false );

		const title = container.querySelector(
			'.woocommerce-marketplace__product-card__title'
		);
		expect( title?.nextElementSibling ).toBe( badge );
		expect( badge?.nextElementSibling ).toBe( footer );
	} );

	it( 'renders the badge in the footer above the price on regular cards', () => {
		const { container } = renderCard( ProductCardType.regular );
		const badge = getBadge( container );
		const footer = container.querySelector(
			'.woocommerce-marketplace__product-card__footer'
		);
		const price = container.querySelector(
			'.woocommerce-marketplace__product-card__price'
		);

		expect( badge ).not.toBeNull();
		expect( badge?.parentElement ).toBe( footer );
		expect( footer?.firstElementChild ).toBe( badge );
		expect( badge?.nextElementSibling ).toBe( price );
	} );

	it( 'renders no badge when the product does not have one', () => {
		const { container } = renderCard( ProductCardType.compact, {
			hasQualityBadge: false,
		} );

		expect( getBadge( container ) ).toBeNull();
	} );
} );

describe( 'ProductCard sponsored label', () => {
	const sponsoredProduct: Product = {
		...product,
		vendorName: 'Test vendor',
		vendorUrl: 'https://example.com',
		label: 'promoted',
		primary_color: '#720eec',
	};

	function renderSponsoredCard(
		cardType: ProductCardType,
		overrides: Partial< Product > = {}
	) {
		return renderCard( cardType, { ...sponsoredProduct, ...overrides } );
	}

	function getSponsoredLabel( view: ReturnType< typeof render > ) {
		return view.queryByText( 'Sponsored' );
	}

	// The vendor line renders "By <name>" across separate elements, and the
	// vendor link carries screen-reader text of its own. Match the phrase at
	// its shallowest element so ancestors and the link itself don't match.
	const VENDOR_PHRASE = /^By Test vendor/;

	function matchesVendorPhrase( content: string, element: Element | null ) {
		return (
			VENDOR_PHRASE.test( element?.textContent ?? '' ) &&
			! Array.from( element?.children ?? [] ).some( ( child ) =>
				VENDOR_PHRASE.test( child.textContent ?? '' )
			)
		);
	}

	it( 'renders the label on compact cards, without the vendor', () => {
		const view = renderSponsoredCard( ProductCardType.compact );

		expect( view.getByText( 'Sponsored' ) ).toBeVisible();
		expect( view.queryByText( matchesVendorPhrase ) ).toBeNull();
		expect(
			view.container.querySelector(
				'.woocommerce-marketplace__product-card__vendor-details__separator'
			)
		).toBeNull();
	} );

	it( 'renders the vendor, separator and label on regular cards', () => {
		const view = renderSponsoredCard( ProductCardType.regular );

		// The space in "By Test vendor" is the regression guarded against.
		expect( view.getByText( matchesVendorPhrase ) ).toBeVisible();
		expect(
			view.container.querySelector(
				'.woocommerce-marketplace__product-card__vendor-details__separator'
			)
		).not.toBeNull();
		expect( view.getByText( 'Sponsored' ) ).toBeVisible();
	} );

	it( 'renders no label or vendor line on compact cards that are not sponsored', () => {
		const view = renderSponsoredCard( ProductCardType.compact, {
			label: undefined,
		} );

		expect( getSponsoredLabel( view ) ).toBeNull();
		expect(
			view.container.querySelector(
				'.woocommerce-marketplace__product-card__vendor-details'
			)
		).toBeNull();
	} );
} );

describe( 'ProductCard click tracking', () => {
	beforeEach( () => {
		jest.mocked( recordEvent ).mockClear();
	} );

	function clickCard(
		productOverrides: Partial< Product > = {},
		contextOverrides: Partial< MarketplaceContextType > = {}
	) {
		const view = renderCard(
			ProductCardType.regular,
			productOverrides,
			contextOverrides
		);

		fireEvent.click( view.getByRole( 'link' ) );
	}

	// A click records exactly one event, and the mock is cleared before each test.
	function cardClickEvents() {
		return jest.mocked( recordEvent ).mock.calls;
	}

	it( 'reports the badge when the card shows one', () => {
		clickCard();

		expect( cardClickEvents() ).toEqual( [
			[
				'marketplace_product_card_clicked',
				expect.objectContaining( {
					product_id: 1,
					has_quality_badge: true,
				} ),
			],
		] );
	} );

	it( 'reports no badge when the product does not have one', () => {
		clickCard( { hasQualityBadge: false } );

		expect( cardClickEvents()[ 0 ][ 1 ] ).toMatchObject( {
			has_quality_badge: false,
		} );
	} );

	it( 'reports no badge when the badge is disabled for the store', () => {
		clickCard(
			{},
			{
				iamSettings: {
					...context.iamSettings,
					quality_badge: {
						...context.iamSettings.quality_badge,
						enabled: false,
					},
				},
			}
		);

		expect( cardClickEvents()[ 0 ][ 1 ] ).toMatchObject( {
			has_quality_badge: false,
		} );
	} );

	it( 'reports no badge on business service cards, which cannot show one', () => {
		clickCard( { type: ProductType.businessService } );

		expect( cardClickEvents()[ 0 ][ 1 ] ).toMatchObject( {
			product_type: ProductType.businessService,
			has_quality_badge: false,
		} );
	} );

	it( 'records the click once when the card opens a preview modal', () => {
		clickCard( {}, { productPreviewVariation: 'treatment' } );

		expect( cardClickEvents() ).toHaveLength( 1 );
	} );
} );

describe( 'ProductCard title', () => {
	it( 'decodes HTML entities from the API', () => {
		const { container } = renderCard( ProductCardType.compact, {
			title: 'Mondial Relay &amp; Chronopost',
			icon: 'https://example.com/icon.png',
		} );

		expect(
			container.querySelector(
				'.woocommerce-marketplace__product-card__title'
			)?.textContent
		).toContain( 'Mondial Relay & Chronopost' );
		expect(
			container
				.querySelector( '.woocommerce-marketplace__product-card__icon' )
				?.getAttribute( 'alt' )
		).toBe( 'Mondial Relay & Chronopost' );
	} );
} );

describe( 'ProductCard product preview experiment', () => {
	const productUrl = 'https://woocommerce.com/products/test-extension/';

	beforeEach( () => {
		jest.mocked( recordEvent ).mockClear();
	} );

	it.each( [
		{
			name: 'opens the preview instead of the product page in the treatment arm',
			variation: 'treatment',
			opensProductPage: false,
			tag: 'treatment',
		},
		{
			name: 'opens the product page in the control arm',
			variation: 'control',
			opensProductPage: true,
			tag: 'control',
		},
		{
			name: 'leaves the card untagged until the assignment loads',
			variation: null,
			opensProductPage: true,
			tag: undefined,
		},
		{
			name: 'follows the WooCommerce.com setting when the store has no assignment',
			variation: null,
			productPreviews: 'modal' as const,
			opensProductPage: false,
			tag: undefined,
		},
		{
			name: 'ignores the WooCommerce.com setting in the control arm',
			variation: 'control',
			productPreviews: 'modal' as const,
			opensProductPage: true,
			tag: 'control',
		},
		{
			name: 'keeps business service cards out of the experiment',
			variation: 'treatment',
			type: ProductType.businessService,
			opensProductPage: true,
			tag: undefined,
		},
		{
			name: 'keeps theme cards out of the experiment',
			variation: 'treatment',
			cardProps: { type: ProductType.theme },
			opensProductPage: true,
			tag: undefined,
		},
		{
			name: 'keeps the small cards in install modals out of the experiment',
			variation: 'treatment',
			cardProps: { small: true },
			opensProductPage: true,
			tag: undefined,
		},
	] )(
		'$name',
		( {
			variation,
			productPreviews,
			type = ProductType.extension,
			cardProps = {},
			opensProductPage,
			tag,
		} ) => {
			const view = renderCard(
				ProductCardType.regular,
				{ url: productUrl, type },
				{
					productPreviewVariation: variation,
					iamSettings: {
						...context.iamSettings,
						product_previews: productPreviews,
					},
				},
				cardProps
			);
			const link = view.getByRole( 'link' );

			// fireEvent returns false when the click's default action was prevented.
			expect( fireEvent.click( link ) ).toBe( opensProductPage );
			expect(
				jest.mocked( recordEvent ).mock.calls[ 0 ][ 1 ]
					?.preview_variation
			).toBe( tag );
			expect( link ).toHaveAttribute(
				'href',
				tag ? `${ productUrl }?utm_term=${ tag }` : productUrl
			);
		}
	);
} );
