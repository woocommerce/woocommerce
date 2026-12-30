/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { dispatch } from '@wordpress/data';
import { store as coreNoticesStore } from '@wordpress/notices';
import { Icon } from '@wordpress/components';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * Internal dependencies
 */
import { LOCALE, getAdminSetting } from '../../utils/admin-settings';
import { CategoryAPIItem } from '../components/category-selector/types';
import {
	MARKETPLACE_CART_PATH,
	MARKETPLACE_CATEGORY_API_PATH,
	MARKETPLACE_HOST,
	MARKETPLACE_SEARCH_API_PATH,
	MARKETPLACE_RENEW_SUBSCRIPTION_PATH,
} from '../components/constants';
import { Subscription } from '../components/my-subscriptions/types';
import {
	Product,
	ProductCardType,
	ProductType,
	SearchAPIJSONType,
	SearchAPIProductType,
} from '../components/product-list/types';
import { NoticeAction, NoticeOptions, NoticeStatus } from '../contexts/types';
import { noticeStore } from '../contexts/notice-store';

interface ProductGroup {
	id: string;
	title: string;
	description: string;
	items: Product[];
	url: string;
	url_text: string | null;
	url_type: 'wc-admin' | 'wp-admin' | 'external' | undefined; // types defined by Link component
	itemType: ProductType;
	cardType: ProductCardType;
}

// The fetchCache stores the results of GET fetch/apiFetch calls from the Marketplace, in RAM, for performance
const maxFetchCacheSize = 100;
const fetchCache = new Map();

function maybePruneFetchCache() {
	while ( fetchCache.size > maxFetchCacheSize ) {
		fetchCache.delete( fetchCache.keys().next().value );
	}
}

// Wrapper around apiFetch() that caches results in memory
async function apiFetchWithCache( params: object ): Promise< object > {
	// Attempt to fetch from cache:
	const cacheKey = JSON.stringify( params );
	if ( fetchCache.get( cacheKey ) ) {
		return new Promise( ( resolve ) => {
			resolve( fetchCache.get( cacheKey ) );
		} );
	}

	// Failing that, fetch using apiCache:
	return new Promise( ( resolve, reject ) => {
		apiFetch( params )
			.then( ( json ) => {
				fetchCache.set( cacheKey, json );
				maybePruneFetchCache();
				resolve( json as object );
			} )
			.catch( () => {
				reject();
			} );
	} );
}

// Wrapper around fetch() that caches results in memory
async function fetchJsonWithCache(
	url: string,
	headers: Record< string, string > = {},
	abortSignal?: AbortSignal
): Promise< object > {
	// Attempt to fetch from cache:
	if ( fetchCache.get( url ) ) {
		return new Promise( ( resolve ) => {
			resolve( fetchCache.get( url ) );
		} );
	}

	// Failing that, fetch from net:
	return new Promise( ( resolve, reject ) => {
		fetch( url, { signal: abortSignal, headers } )
			.then( ( response ) => {
				if ( ! response.ok ) {
					throw new Error( response.statusText );
				}
				return response.json();
			} )
			.then( ( json ) => {
				fetchCache.set( url, json );
				maybePruneFetchCache();
				resolve( json );
			} )
			.catch( () => {
				reject();
			} );
	} );
}

// Fetch search results for a given set of URLSearchParams from the WooCommerce.com API
async function fetchSearchResults(
	params: URLSearchParams,
	abortSignal?: AbortSignal
): Promise< {
	products: Product[];
	totalPages: number;
	totalProducts: number;
} > {
	// add user locale to search params if not already present
	if ( LOCALE.userLocale && ! params.get( 'locale' ) ) {
		params.set( 'locale', LOCALE.userLocale );
	}

	const wccomSettings = getAdminSetting( 'wccomHelper', {} );
	params.set( 'connection', wccomSettings.isConnected ? '1' : '0' );

	params.set( 'tracking_allowed', wccomSettings.trackingAllowed ? '1' : '0' );

	const url =
		MARKETPLACE_HOST +
		MARKETPLACE_SEARCH_API_PATH +
		'?' +
		params.toString();

	const headers = {
		'X-VIP-Go-Segmentation': wccomSettings.isConnected
			? 'connected'
			: 'no-connection',
	};

	// Fetch data from WCCOM API
	return new Promise( ( resolve, reject ) => {
		fetchJsonWithCache( url, headers, abortSignal )
			.then( ( json ) => {
				/**
				 * Product card component expects a Product type.
				 * So we build that object from the API response.
				 */
				const products = ( json as SearchAPIJSONType ).products.map(
					( product: SearchAPIProductType ): Product => {
						return {
							id: product.id,
							slug: product.slug,
							title: product.title,
							image: product.image,
							type: product.type,
							freemium_type: product.freemium_type,
							description: product.excerpt,
							vendorName: product.vendor_name,
							vendorUrl: product.vendor_url,
							icon: product.icon,
							url: product.link,
							// Due to backwards compatibility, raw_price is from search API, price is from featured API
							price: product.raw_price ?? product.price,
							regularPrice: product.regular_price,
							isOnSale: product.is_on_sale,
							averageRating: product.rating ?? null,
							reviewsCount: product.reviews_count ?? null,
							isInstallable: product.is_installable,
							featuredImage: product.featured_image,
							productCategory: product.product_category,
							color: product.color,
							billingPeriod: product.billing_period,
							billingPeriodInterval:
								product.billing_period_interval,
							currency: product.currency,
							hasQualityBadge: product.has_quality_badge ?? false,
							freeTrialLengthDays:
								product.free_trial_length_days ?? null,
						};
					}
				);
				const totalPages = ( json as SearchAPIJSONType ).total_pages;
				const totalProducts = ( json as SearchAPIJSONType )
					.total_products;
				resolve( { products, totalPages, totalProducts } );
			} )
			.catch( reject );
	} );
}

// Fetch data for the discover page from the WooCommerce.com API
async function fetchDiscoverPageData(): Promise< ProductGroup[] > {
	let url = '/wc/v3/marketplace/featured';

	if ( LOCALE.userLocale ) {
		url = `${ url }?locale=${ LOCALE.userLocale }`;
	}

	try {
		return ( await apiFetchWithCache( {
			path: url.toString(),
		} ) ) as Promise< ProductGroup[] >;
	} catch ( error ) {
		return [];
	}
}

async function fetchProductPreview(
	productId: number
): Promise< { data: { html: string; css: string } } > {
	let url = `/wc/v1/marketplace/product-preview?product_id=${ productId }`;

	if ( LOCALE.userLocale ) {
		url = `${ url }&locale=${ LOCALE.userLocale }`;
	}

	try {
		const response = await apiFetchWithCache( {
			path: url.toString(),
		} );
		return response as { data: { html: string; css: string } };
	} catch ( error ) {
		return { data: { html: '', css: '' } };
	}
}

function getProductType( tab: string ): ProductType {
	switch ( tab ) {
		case 'themes':
			return ProductType.theme;
		case 'business-services':
			return ProductType.businessService;
		default:
			return ProductType.extension;
	}
}

function fetchCategories( type: ProductType ): Promise< CategoryAPIItem[] > {
	const url = new URL( MARKETPLACE_HOST + MARKETPLACE_CATEGORY_API_PATH );

	if ( LOCALE.userLocale ) {
		url.searchParams.set( 'locale', LOCALE.userLocale );
	}

	// We don't define parent for extensions since that is provided by default
	// This is to ensure the old marketplace continues to work when this isn't defined
	if ( type === ProductType.theme ) {
		url.searchParams.set( 'parent', 'themes' );
	} else if ( type === ProductType.businessService ) {
		url.searchParams.set( 'parent', 'business-services' );
	}

	return (
		fetchJsonWithCache( url.toString() ) as Promise< CategoryAPIItem[] >
	 )
		.then( ( json ) => {
			return json;
		} )
		.catch( () => {
			return [];
		} );
}

async function fetchSubscriptions(): Promise< Array< Subscription > > {
	const url = '/wc/v3/marketplace/subscriptions';
	return await apiFetch( { path: url.toString() } );
}

async function refreshSubscriptions(): Promise< Array< Subscription > > {
	const url = '/wc/v3/marketplace/refresh';
	return await apiFetch( {
		path: url.toString(),
		method: 'POST',
	} );
}

function connectProduct( subscription: Subscription ): Promise< void > {
	if ( subscription.active === true ) {
		return Promise.resolve();
	}
	const url = '/wc/v3/marketplace/subscriptions/connect';
	const data = new URLSearchParams();
	data.append( 'product_key', subscription.product_key );
	return apiFetch( {
		path: url.toString(),
		method: 'POST',
		headers: {
			'Content-Type': 'application/x-www-form-urlencoded',
		},
		body: data,
	} );
}

function activateProductPlugin( subscription: Subscription ): Promise< void > {
	if ( subscription.active === true ) {
		return Promise.resolve();
	}
	const url = '/wc/v3/marketplace/subscriptions/activate-plugin';
	const data = new URLSearchParams();
	data.append( 'product_key', subscription.product_key );
	return apiFetch( {
		path: url.toString(),
		method: 'POST',
		headers: {
			'Content-Type': 'application/x-www-form-urlencoded',
		},
		body: data,
	} );
}

/**
 * Turn auto-updates on or off for the plugin or theme backing a subscription.
 *
 * Writes the same `auto_update_plugins` / `auto_update_themes` option the
 * WordPress Plugins and Themes screens write.
 */
function setProductAutoUpdate(
	subscription: Subscription,
	enabled: boolean
): Promise< void > {
	const data = new URLSearchParams();
	data.append( 'product_key', subscription.product_key );
	data.append( 'enabled', enabled ? '1' : '0' );

	return apiFetch( {
		path: '/wc/v3/marketplace/subscriptions/auto-update',
		method: 'POST',
		headers: {
			'Content-Type': 'application/x-www-form-urlencoded',
		},
		body: data,
	} );
}

/**
 * Ask the store for the WooCommerce.com link where the admin can review a subscribed product.
 */
function getReviewUrl( subscription: Subscription ): Promise< string > {
	const data = new URLSearchParams();
	data.append( 'product_key', subscription.product_key );

	return apiFetch< { url: string } >( {
		path: '/wc/v3/marketplace/subscriptions/review-url',
		method: 'POST',
		headers: {
			'Content-Type': 'application/x-www-form-urlencoded',
		},
		body: data,
	} ).then( ( response ) => response.url );
}

function disconnectProduct( subscription: Subscription ): Promise< void > {
	if ( subscription.active === false ) {
		return Promise.resolve();
	}
	const url = '/wc/v3/marketplace/subscriptions/disconnect';
	const data = new URLSearchParams();
	data.append( 'product_key', subscription.product_key );
	return apiFetch( {
		path: url.toString(),
		method: 'POST',
		headers: {
			'Content-Type': 'application/x-www-form-urlencoded',
		},
		body: data,
	} );
}

type WpAjaxResponse = {
	success: boolean;
	data: WpAjaxResponseData;
};

type WpAjaxResponseData = {
	errorCode?: string;
	errorMessage?: string;
	activateUrl?: string;
};

type WpAjaxError = {
	success: false;
	data: { message?: string; code?: string };
};

/** The message and error code of a rejected wpAjax() call, keeping only string values. */
const getWpAjaxErrorData = ( error: unknown ): WpAjaxError[ 'data' ] => {
	const data = ( error as { data?: { message?: unknown; code?: unknown } } )
		?.data;

	return {
		message: typeof data?.message === 'string' ? data.message : undefined,
		code: typeof data?.code === 'string' ? data.code : undefined,
	};
};

/** Core's error code for a package that needs a newer PHP than the site runs. */
const PHP_REQUIREMENT_ERROR_CODE = 'incompatible_php_required_version';

/** WooCommerce's error code for an update that needs a newer WooCommerce than the store runs. */
const WC_REQUIREMENT_ERROR_CODE = 'incompatible_wc_required_version';

function wpAjax(
	action: string,
	data: {
		slug?: string;
		plugin?: string;
		theme?: string;
		success?: boolean;
	}
): Promise< WpAjaxResponse > {
	return new Promise( ( resolve, reject ) => {
		if ( ! window.wp.updates ) {
			reject( __( 'Please reload and try again', 'woocommerce' ) );
			return;
		}

		window.wp.updates.ajax( action, {
			...data,
			success: ( response: WpAjaxResponseData ) => {
				resolve( {
					success: true,
					data: response,
				} );
			},
			error: ( error: WpAjaxResponseData ) => {
				const rejection: WpAjaxError = {
					success: false,
					data: {
						message: error.errorMessage,
						code: error.errorCode,
					},
				};
				reject( rejection );
			},
		} );
	} );
}

function activateProduct( subscription: Subscription ): Promise< void > {
	if ( subscription.local.active === true ) {
		return Promise.resolve();
	}
	const url = '/wc/v3/marketplace/subscriptions/activate';
	const data = new URLSearchParams();
	data.append( 'product_key', subscription.product_key );
	return apiFetch( {
		path: url.toString(),
		method: 'POST',
		headers: {
			'Content-Type': 'application/x-www-form-urlencoded',
		},
		body: data,
	} )
		.then( () => Promise.resolve() )
		.catch( () =>
			Promise.reject( {
				success: false,
				data: {
					message: sprintf(
						// translators: %s is the product name.
						__(
							'%s could not be activated. Please activate it manually.',
							'woocommerce'
						),
						subscription.product_name
					),
				},
			} )
		);
}

function getInstallUrl( subscription: Subscription ): Promise< string > {
	return apiFetch( {
		path:
			'/wc/v3/marketplace/subscriptions/install-url?product_key=' +
			subscription.product_key,
	} ).then( ( response ) => {
		return ( response as { data: { url: string } } )?.data.url;
	} );
}

function downloadProduct( productType: string, zipSlug: string ) {
	return wpAjax( 'install-' + productType, {
		// The slug prefix is required for the install to use WCCOM install filters.
		slug: zipSlug,
	} );
}

function installProduct( subscription: Subscription ): Promise< void > {
	return connectProduct( subscription ).then( () => {
		return downloadProduct(
			subscription.product_type,
			subscription.zip_slug
		)
			.then( () => {
				return activateProduct( subscription );
			} )
			.catch( ( error ) => {
				// If install fails disconnect the product
				return disconnectProduct( subscription ).finally( () =>
					Promise.reject( error )
				);
			} );
	} );
}

function updateProduct(
	subscription: Subscription
): Promise< WpAjaxResponse > {
	return wpAjax( 'update-' + subscription.product_type, {
		slug: subscription.local.slug,
		[ subscription.product_type ]: subscription.local.path,
	} );
}

function addNotice(
	productKey: string,
	message: string,
	status?: NoticeStatus,
	options?: Partial< NoticeOptions >
) {
	// Success notices are snackbars; the others stay on the page until dismissed.
	if ( status && status !== NoticeStatus.Success ) {
		void dispatch( noticeStore ).addNotice(
			productKey,
			message,
			status,
			options
		);
	} else {
		if ( ! options?.icon ) {
			options = {
				...options,
				icon: ( <Icon icon="saved" /> ) as unknown as string,
			};
		}

		void dispatch( coreNoticesStore ).createSuccessNotice(
			message,
			options
		);
	}
}

/**
 * Pull the human-readable message out of a rejected subscriptions request.
 *
 * `/wc/v3/marketplace/refresh` answers failures with `wp_send_json_error()`,
 * which nests the message under `data`, while transport failures and generic
 * REST errors put it at the top level. Reading only one shape renders
 * "undefined" to the merchant.
 *
 * Both candidates are typed `unknown` and checked rather than asserted: they
 * come off the wire, and a `message` that wasn't a string would be handed
 * straight to sprintf and reach the merchant as "[object Object]".
 *
 * @param error The rejection value from apiFetch.
 * @return The best available message.
 */
const getRefreshErrorMessage = ( error: unknown ): string => {
	const candidate = error as
		{ data?: { message?: unknown }; message?: unknown } | undefined;

	const message = [ candidate?.data?.message, candidate?.message ].find(
		( value ): value is string => typeof value === 'string' && value !== ''
	);

	return message ?? __( 'Unexpected error.', 'woocommerce' );
};

/**
 * Build the notice for an install or update that failed because the extension needs a newer WordPress, PHP or WooCommerce.
 *
 * @param operation       Whether an install or an update failed.
 * @param productName     The extension's name.
 * @param error           The error the install or update failed with.
 * @param requiredVersion The version the extension needs, when known.
 * @return The notice, or null when the failure is for another reason.
 */
const getRequirementErrorNotice = (
	operation: 'install' | 'update',
	productName: string,
	error: unknown,
	requiredVersion = ''
): { message: string; actions: NoticeAction[] } | null => {
	const { code } = getWpAjaxErrorData( error );
	const wccomSettings = getAdminSetting( 'wccomHelper', {} );

	const isInstall = operation === 'install';

	switch ( code ) {
		case 'incompatible_wp_required_version': {
			const message = isInstall
				? sprintf(
						// translators: %s is the product name.
						__(
							'%s couldn’t be installed. It requires a newer version of WordPress.',
							'woocommerce'
						),
						productName
					)
				: sprintf(
						// translators: %s is the product name.
						__(
							'%s couldn’t be updated. This version requires a newer version of WordPress.',
							'woocommerce'
						),
						productName
					);

			return {
				message,
				actions: wccomSettings.updateCoreUrl
					? [
							{
								label: __( 'Update WordPress', 'woocommerce' ),
								url: wccomSettings.updateCoreUrl,
							},
						]
					: [],
			};
		}
		case PHP_REQUIREMENT_ERROR_CODE: {
			const message = isInstall
				? sprintf(
						// translators: %s is the product name.
						__(
							'%s couldn’t be installed. It requires a newer version of PHP.',
							'woocommerce'
						),
						productName
					)
				: sprintf(
						// translators: %s is the product name.
						__(
							'%s couldn’t be updated. This version requires a newer version of PHP.',
							'woocommerce'
						),
						productName
					);

			return {
				message,
				actions: wccomSettings.updatePhpUrl
					? [
							{
								label: __( 'Learn more', 'woocommerce' ),
								url: wccomSettings.updatePhpUrl,
								openInNewTab: true,
							},
						]
					: [],
			};
		}
		// Only updates check this requirement.
		case WC_REQUIREMENT_ERROR_CODE: {
			const message = requiredVersion
				? sprintf(
						// translators: %1$s is the product name, %2$s is the WooCommerce version it needs.
						__(
							'%1$s couldn’t be updated. This version requires WooCommerce %2$s or later.',
							'woocommerce'
						),
						productName,
						requiredVersion
					)
				: sprintf(
						// translators: %s is the product name.
						__(
							'%s couldn’t be updated. This version requires a newer version of WooCommerce.',
							'woocommerce'
						),
						productName
					);

			return {
				message,
				actions: wccomSettings.updatePluginsUrl
					? [
							{
								label: __(
									'Update WooCommerce',
									'woocommerce'
								),
								url: wccomSettings.updatePluginsUrl,
							},
						]
					: [],
			};
		}
	}

	return null;
};

/**
 * Build the notice for a failed My Subscriptions update, explaining WordPress, PHP and WooCommerce requirement failures by error code.
 */
const getUpdateErrorNotice = (
	productName: string,
	error: unknown,
	onRetry: () => void,
	requiredVersion = ''
): { message: string; actions: NoticeAction[] } => {
	const requirementNotice = getRequirementErrorNotice(
		'update',
		productName,
		error,
		requiredVersion
	);
	if ( requirementNotice ) {
		return requirementNotice;
	}

	const { message: wpMessage } = getWpAjaxErrorData( error );

	let message: string = sprintf(
		// translators: %s is the product name.
		__( '%s couldn’t be updated.', 'woocommerce' ),
		productName
	);
	if ( wpMessage ) {
		message += ' ' + decodeEntities( wpMessage );
	}

	return {
		message,
		actions: [
			{
				label: __( 'Try again', 'woocommerce' ),
				onClick: onRetry,
			},
		],
	};
};

const removeNotice = ( productKey: string ) => {
	void dispatch( noticeStore ).removeNotice( productKey );
};

const subscriptionToProduct = ( subscription: Subscription ): Product => {
	return {
		id: subscription.product_id,
		title: subscription.product_name,
		image: '',
		type: subscription.product_type as ProductType,
		description: '',
		vendorName: '',
		vendorUrl: '',
		icon: subscription.product_icon,
		url: subscription.product_url,
		price: -1,
		regularPrice: -1,
		isOnSale: false,
		averageRating: null,
		reviewsCount: null,
		isInstallable: false,
		currency: '',
	};
};

// Append UTM parameters to a URL, being aware of existing query parameters
const appendURLParams = (
	url: string,
	utmParams: Array< [ string, string ] >
): string => {
	if ( ! url ) {
		return url;
	}

	const urlObject = new URL( url );
	if ( ! urlObject ) {
		return url;
	}
	utmParams.forEach( ( [ key, value ] ) => {
		urlObject.searchParams.set( key, value );
	} );
	return urlObject.toString();
};

const enableAutorenewalUrl = ( subscription: Subscription ): string => {
	if ( ! subscription.product_key ) {
		// review subscriptions on the Marketplace
		return MARKETPLACE_RENEW_SUBSCRIPTION_PATH;
	}
	return appendURLParams( MARKETPLACE_RENEW_SUBSCRIPTION_PATH, [
		[ 'key', subscription.product_key.toString() ],
	] );
};

const renewUrl = ( subscription: Subscription ): string => {
	return appendURLParams( MARKETPLACE_CART_PATH, [
		[ 'renew_product', subscription.product_id.toString() ],
		[ 'product_key', subscription.product_key ],
		[ 'order_id', subscription.order_id.toString() ],
	] );
};

const subscribeUrl = ( subscription: Subscription ): string => {
	return appendURLParams( MARKETPLACE_CART_PATH, [
		[ 'add-to-cart', subscription.product_id.toString() ],
	] );
};

// If you need to add support for a different page, make sure to
// update WC_Helper::get_source_page() in the backend.
const connectUrl = ( page = 'wc-admin', reconnect = false ): string => {
	const wccomSettings = getAdminSetting( 'wccomHelper', {} );

	if ( ! reconnect && ! wccomSettings.connectURL ) {
		return '';
	} else if ( reconnect && ! wccomSettings.reConnectURL ) {
		return '';
	}

	const url = reconnect
		? wccomSettings.reConnectURL
		: wccomSettings.connectURL;

	// We have to manipulate `page` from the frontend, since `wccomHelper`
	// settings remain static when switching pages on the frontend.
	const updatedHref = new URL( window.location.href );
	updatedHref.searchParams.set( 'page', page );

	return appendURLParams( url, [
		[ 'redirect_admin_url', encodeURIComponent( updatedHref.toString() ) ],
		[ 'page', page ],
	] );
};

export {
	ProductGroup,
	appendURLParams,
	connectProduct,
	activateProductPlugin,
	setProductAutoUpdate,
	getReviewUrl,
	enableAutorenewalUrl,
	fetchCategories,
	fetchDiscoverPageData,
	fetchSearchResults,
	fetchProductPreview,
	getProductType,
	fetchSubscriptions,
	refreshSubscriptions,
	getInstallUrl,
	downloadProduct,
	activateProduct,
	installProduct,
	updateProduct,
	addNotice,
	getRefreshErrorMessage,
	getRequirementErrorNotice,
	getUpdateErrorNotice,
	getWpAjaxErrorData,
	PHP_REQUIREMENT_ERROR_CODE,
	WC_REQUIREMENT_ERROR_CODE,
	removeNotice,
	renewUrl,
	subscribeUrl,
	subscriptionToProduct,
	connectUrl,
};
