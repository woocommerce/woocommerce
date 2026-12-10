/**
 * External dependencies
 */
import {
	render,
	screen,
	fireEvent,
	waitFor,
	act,
} from '@testing-library/react';
import { useSelect, useDispatch, useRegistry } from '@wordpress/data';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import { MarketingOverviewMultichannel } from '../MarketingOverviewMultichannel';
import { SmartPluginCardBody } from '~/marketing/components/PluginCardBody/SmartPluginCardBody';
import {
	useIntroductionBanner,
	useCampaignTypes,
	useRegisteredChannels,
	useRecommendedChannels,
	useInstalledPluginsWithoutChannels,
} from '~/marketing/hooks';
import { getAdminSetting } from '~/utils/admin-settings';
import { RegisteredChannel, RecommendedPlugin } from '~/marketing/types';

jest.mock( '~/marketing/data', () => ( {} ) );
jest.mock( '~/marketing/data-multichannel', () => ( {} ) );
jest.mock( '@woocommerce/tracks', () => ( { recordEvent: jest.fn() } ) );
jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useSelect: jest.fn(),
	useDispatch: jest.fn(),
	useRegistry: jest.fn(),
} ) );
jest.mock( '@woocommerce/data', () => ( {
	...jest.requireActual( '@woocommerce/data' ),
	useUser: () => ( { currentUserCan: () => true } ),
} ) );
jest.mock( '~/utils/admin-settings', () => ( {
	...jest.requireActual( '~/utils/admin-settings' ),
	getAdminSetting: jest.fn(),
} ) );
jest.mock( '~/marketing/hooks', () => ( {
	useIntroductionBanner: jest.fn(),
	useCampaigns: () => ( { meta: { total: 1 } } ),
	useCampaignTypes: jest.fn(),
	useRegisteredChannels: jest.fn(),
	useRecommendedChannels: jest.fn(),
	useInstalledPluginsWithoutChannels: jest.fn(),
} ) );
jest.mock( '../Campaigns', () => ( {
	Campaigns: () => <div>Campaigns</div>,
} ) );
jest.mock( '../InstalledExtensions', () => ( {
	InstalledExtensions: () => null,
} ) );
jest.mock( '../DiscoverTools', () => ( { DiscoverTools: () => null } ) );
jest.mock( '../LearnMarketing', () => ( { LearnMarketing: () => null } ) );
jest.mock( '~/marketplace/components/promotions/promotions', () => () => null );
jest.mock( '~/lib/in-app-purchase', () => ( {
	getInAppPurchaseUrl: ( url: string ) => url,
} ) );
jest.mock( '~/lib/notices', () => ( {
	createNoticesFromResponse: jest.fn(),
} ) );

const registered: RegisteredChannel = {
	slug: 'example-channel',
	title: 'Example channel',
	description: 'Connect your account',
	icon: 'https://example.com/icon.svg',
	isSetupCompleted: false,
	setupUrl: '#setup',
	manageUrl: '#manage',
	syncStatus: 'synced',
	issueType: 'none',
	issueText: 'No issues to resolve',
};
const recommendation: RecommendedPlugin = {
	section: 'cross-channels',
	title: 'Example cross-channel tool',
	description: 'Understand your advertising',
	url: 'https://woocommerce.com/products/example-tool/',
	direct_install: false,
	icon: 'https://example.com/icon.svg',
	product: 'example-tool',
	plugin: 'example-tool/example-tool.php',
	categories: [ 'marketing' ],
	subcategories: [],
	tags: [],
};

const setChannels = ( data: RegisteredChannel[] | undefined ) =>
	( useRegisteredChannels as jest.Mock ).mockReturnValue( {
		data,
		refetch: jest.fn(),
	} );
const setRecommendations = ( data: RecommendedPlugin[] | undefined ) =>
	( useRecommendedChannels as jest.Mock ).mockReturnValue( { data } );

beforeEach( () => {
	jest.clearAllMocks();
	( useIntroductionBanner as jest.Mock ).mockReturnValue( {
		isIntroductionBannerDismissed: true,
		dismissIntroductionBanner: jest.fn(),
	} );
	( useRegistry as jest.Mock ).mockReturnValue( {
		resolveSelect: () => ( {
			getRegisteredChannels: jest.fn().mockResolvedValue( {} ),
		} ),
	} );
	( useCampaignTypes as jest.Mock ).mockReturnValue( {
		data: [],
		refetch: jest.fn(),
	} );
	setChannels( [ registered ] );
	setRecommendations( [ recommendation ] );
	( getAdminSetting as jest.Mock ).mockReturnValue( true );
	( useSelect as jest.Mock ).mockReturnValue( {
		installState: 'uninstalled',
	} );
	( useDispatch as jest.Mock ).mockReturnValue( {
		installAndActivatePlugins: jest.fn().mockResolvedValue( {} ),
	} );
	( useInstalledPluginsWithoutChannels as jest.Mock ).mockReturnValue( {
		loadInstalledPluginsAfterActivation: jest.fn(),
	} );
} );

describe( 'introduction banner channel shortcut', () => {
	beforeEach( () => {
		( useIntroductionBanner as jest.Mock ).mockReturnValue( {
			isIntroductionBannerDismissed: false,
			dismissIntroductionBanner: jest.fn(),
		} );
		( useCampaignTypes as jest.Mock ).mockReturnValue( {
			data: [ { id: 'example-campaign' } ],
			refetch: jest.fn(),
		} );
	} );

	it.each( [
		[ 'cross-channels', 'cross-channels' ],
		[ 'cross-channels', 'channels' ],
		[ 'channels', 'cross-channels' ],
	] )(
		'keeps campaigns available but hides the shortcut for registered %s and recommended %s',
		( registeredSection, recommendedSection ) => {
			setChannels( [ { ...registered, section: registeredSection } ] );
			setRecommendations( [
				{ ...recommendation, section: recommendedSection },
			] );
			render( <MarketingOverviewMultichannel /> );

			expect(
				screen.queryByRole( 'button', { name: 'Add channels' } )
			).not.toBeInTheDocument();
			expect(
				screen.getByRole( 'button', { name: 'Create a campaign' } )
			).toBeVisible();
			expect( screen.getByText( 'Campaigns' ) ).toBeVisible();
		}
	);

	it( 'expands and focuses the Channels toggle when the banner shortcut is clicked', () => {
		setRecommendations( [ { ...recommendation, section: 'channels' } ] );
		render( <MarketingOverviewMultichannel /> );
		const buttons = screen.getAllByRole( 'button', {
			name: 'Add channels',
		} );
		expect( buttons ).toHaveLength( 2 );
		const [ shortcut, toggle ] = buttons;
		toggle.scrollIntoView = jest.fn();
		expect(
			screen.queryByText( recommendation.title )
		).not.toBeInTheDocument();

		fireEvent.click( shortcut );

		expect( screen.getByText( recommendation.title ) ).toBeVisible();
		expect( toggle ).toHaveFocus();
		expect( toggle.scrollIntoView ).toHaveBeenCalledWith( {
			block: 'center',
		} );
	} );

	it( 'does not count recommendations already registered in another section', () => {
		setChannels( [
			registered,
			{
				...registered,
				slug: recommendation.product,
				section: 'cross-channels',
			},
		] );
		setRecommendations( [ { ...recommendation, section: 'channels' } ] );
		render( <MarketingOverviewMultichannel /> );

		expect(
			screen.queryByRole( 'button', { name: 'Add channels' } )
		).not.toBeInTheDocument();
	} );

	it( 'keeps banner actions hidden without campaign types', () => {
		( useCampaignTypes as jest.Mock ).mockReturnValue( { data: [] } );
		setRecommendations( [ { ...recommendation, section: 'channels' } ] );
		render( <MarketingOverviewMultichannel /> );

		expect(
			screen.queryByRole( 'button', { name: 'Create a campaign' } )
		).not.toBeInTheDocument();
		// Only the Channels card's own toggle remains.
		expect(
			screen.getAllByRole( 'button', { name: 'Add channels' } )
		).toHaveLength( 1 );
	} );
} );

it( 'places cross-channel tools after campaigns and before Channels, with a native marketplace link', () => {
	render( <MarketingOverviewMultichannel /> );
	const heading = screen.getByText( 'Cross-channel tools' );
	expect(
		screen.getByText( 'Campaigns' ).compareDocumentPosition( heading )
	).toBe( window.Node.DOCUMENT_POSITION_FOLLOWING );
	expect(
		heading.compareDocumentPosition( screen.getByText( 'Channels' ) )
	).toBe( window.Node.DOCUMENT_POSITION_FOLLOWING );
	expect(
		screen.getByRole( 'link', { name: 'Get extension' } )
	).toHaveAttribute( 'href', recommendation.url );
	expect( screen.getAllByText( recommendation.title ) ).toHaveLength( 1 );
} );

it( 'collapses cross-channel recommendations alongside registered entries, preserving native setup and manage content', () => {
	setChannels( [ { ...registered, section: 'cross-channels' } ] );
	const { rerender } = render( <MarketingOverviewMultichannel /> );
	expect(
		screen.queryByText( recommendation.title )
	).not.toBeInTheDocument();
	fireEvent.click( screen.getByRole( 'button', { name: 'Add tools' } ) );
	expect( screen.getByText( recommendation.title ) ).toBeVisible();
	expect( screen.getByText( registered.description ) ).toBeVisible();
	fireEvent.click( screen.getByRole( 'link', { name: 'Finish setup' } ) );
	expect( recordEvent ).toHaveBeenCalledWith( 'marketing_channel_action', {
		section: 'cross-channels',
		channel: registered.slug,
		action: 'finish_setup',
	} );

	setChannels( [
		{ ...registered, section: 'cross-channels', isSetupCompleted: true },
	] );
	rerender( <MarketingOverviewMultichannel /> );
	expect( screen.getByText( recommendation.title ) ).toBeVisible();
	expect(
		screen.queryByText( registered.description )
	).not.toBeInTheDocument();
	expect( screen.getByText( registered.issueText ) ).toBeVisible();
	fireEvent.click( screen.getByRole( 'link', { name: 'Manage' } ) );
	expect( recordEvent ).toHaveBeenCalledWith(
		'marketing_channel_action',
		expect.objectContaining( {
			action: 'manage',
			section: 'cross-channels',
		} )
	);
} );

it.each( [ 'channels', 'cross-channels' ] )(
	'keeps recommendations expanded when the first registered channel arrives in %s',
	( section ) => {
		setChannels( [] );
		setRecommendations( [ { ...recommendation, section } ] );
		const { rerender } = render( <MarketingOverviewMultichannel /> );
		expect( screen.getByText( recommendation.title ) ).toBeVisible();
		setChannels( [ { ...registered, section } ] );
		rerender( <MarketingOverviewMultichannel /> );
		expect( screen.getByText( recommendation.title ) ).toBeVisible();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: section === 'channels' ? 'Add channels' : 'Add tools',
			} )
		);
		expect(
			screen.queryByText( recommendation.title )
		).not.toBeInTheDocument();
	}
);

it.each( [ undefined, 'invalid' ] )(
	'keeps %s sections in ordinary Channels and preserves collapsed recommendations',
	( section ) => {
		setChannels( [ { ...registered, section } ] );
		setRecommendations( [ { ...recommendation, section } ] );
		render( <MarketingOverviewMultichannel /> );
		expect(
			screen.queryByText( 'Cross-channel tools' )
		).not.toBeInTheDocument();
		expect( screen.getByText( registered.title ) ).toBeVisible();
		expect(
			screen.queryByText( recommendation.title )
		).not.toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add channels' } )
		);
		expect( screen.getByText( recommendation.title ) ).toBeVisible();
	}
);

it( 'hides cross-channel recommendations when suggestions are disabled, retains registered tools and removes empty sections', () => {
	( getAdminSetting as jest.Mock ).mockReturnValue( false );
	setChannels( [ { ...registered, section: 'cross-channels' } ] );
	const { rerender } = render( <MarketingOverviewMultichannel /> );
	expect( screen.getByText( 'Cross-channel tools' ) ).toBeVisible();
	expect(
		screen.queryByText( recommendation.title )
	).not.toBeInTheDocument();
	setChannels( [] );
	rerender( <MarketingOverviewMultichannel /> );
	expect(
		screen.queryByText( 'Cross-channel tools' )
	).not.toBeInTheDocument();
	expect( screen.queryByText( 'Channels' ) ).not.toBeInTheDocument();
} );

it( 'renders registered tools even without recommendation data', () => {
	setRecommendations( undefined );
	setChannels( [ { ...registered, section: 'cross-channels' } ] );
	render( <MarketingOverviewMultichannel /> );
	expect( screen.getByText( registered.title ) ).toBeVisible();
} );

it( 'does not duplicate a registered tool while recommendation state catches up after activation', () => {
	const { rerender } = render( <MarketingOverviewMultichannel /> );
	setChannels( [
		{
			...registered,
			slug: recommendation.product,
			title: recommendation.title,
			section: 'cross-channels',
		},
	] );
	rerender( <MarketingOverviewMultichannel /> );
	expect( screen.getAllByText( recommendation.title ) ).toHaveLength( 1 );
	expect(
		screen.queryByRole( 'link', { name: 'Get extension' } )
	).not.toBeInTheDocument();
	expect(
		screen.getByRole( 'link', { name: 'Finish setup' } )
	).toBeVisible();
} );

it( 'records each section impression once across rerenders and one recommendation click with its section', () => {
	const { rerender } = render( <MarketingOverviewMultichannel /> );
	rerender( <MarketingOverviewMultichannel /> );
	const impressions = ( recordEvent as jest.Mock ).mock.calls.filter(
		( [ event ] ) => event === 'marketing_channel_section_view'
	);
	expect( impressions ).toHaveLength( 2 );
	expect(
		impressions.map( ( [ , properties ] ) => properties.section )
	).toEqual( [ 'cross-channels', 'channels' ] );
	const detailsLink = screen.getByRole( 'link', { name: 'Get extension' } );
	detailsLink.addEventListener(
		'click',
		( event ) => event.preventDefault(),
		{ once: true }
	);
	fireEvent.click( detailsLink );
	const clicks = ( recordEvent as jest.Mock ).mock.calls.filter(
		( [ event ] ) => event === 'marketing_recommended_extension'
	);
	expect( clicks ).toHaveLength( 1 );
	expect( clicks[ 0 ][ 1 ] ).toEqual(
		expect.objectContaining( {
			section: 'cross-channels',
			action: 'view_details',
			channel: recommendation.product,
		} )
	);
} );

it( 'uses native activation and requests fresh channel data after success', async () => {
	( useSelect as jest.Mock ).mockReturnValue( { installState: 'installed' } );
	const installAndActivatePlugins = jest.fn().mockResolvedValue( {} );
	const refresh = jest.fn();
	const refreshChannels = jest.fn();
	const refreshCampaignTypes = jest.fn();
	( useRegisteredChannels as jest.Mock ).mockReturnValue( {
		data: [ registered ],
		refetch: refreshChannels,
	} );
	( useCampaignTypes as jest.Mock ).mockReturnValue( {
		data: [],
		refetch: refreshCampaignTypes,
	} );
	( useDispatch as jest.Mock ).mockReturnValue( {
		installAndActivatePlugins,
	} );
	( useInstalledPluginsWithoutChannels as jest.Mock ).mockReturnValue( {
		loadInstalledPluginsAfterActivation: refresh,
	} );
	render( <MarketingOverviewMultichannel /> );
	fireEvent.click( screen.getByRole( 'button', { name: 'Activate' } ) );
	await waitFor( () =>
		expect( refresh ).toHaveBeenCalledWith( recommendation.product )
	);
	expect( refreshChannels ).toHaveBeenCalledTimes( 1 );
	expect( refreshCampaignTypes ).toHaveBeenCalledTimes( 1 );
	expect( installAndActivatePlugins ).toHaveBeenCalledWith( [
		recommendation.product,
	] );
	expect( recordEvent ).toHaveBeenCalledWith(
		'marketing_recommended_extension',
		expect.objectContaining( {
			action: 'activate',
			section: 'cross-channels',
		} )
	);
} );

it.each( [ 'constructor', 'toString', 'valueOf' ] )(
	'allows installation when the product name is %s',
	async ( product ) => {
		setChannels( [] );
		setRecommendations( [
			{ ...recommendation, product, direct_install: true },
		] );
		let finishInstall!: () => void;
		const installAndActivatePlugins = jest.fn().mockReturnValue(
			new Promise< void >( ( resolve ) => {
				finishInstall = resolve;
			} )
		);
		( useDispatch as jest.Mock ).mockReturnValue( {
			installAndActivatePlugins,
		} );

		render( <MarketingOverviewMultichannel /> );
		const button = screen.getByRole( 'button', {
			name: 'Install extension',
		} );
		expect( button ).toBeEnabled();
		fireEvent.click( button );
		expect( installAndActivatePlugins ).toHaveBeenCalledWith( [ product ] );
		expect( button ).toBeDisabled();
		await act( async () => finishInstall() );
		expect( button ).toBeEnabled();
	}
);

it.each( [ 'cross-channels', 'channels' ] )(
	'keeps the activating card visible until the registered channel arrives in %s',
	async ( section ) => {
		setChannels( [] );
		( useSelect as jest.Mock ).mockReturnValue( {
			installState: 'installed',
		} );
		let finishRefresh!: () => void;
		const getRegisteredChannels = jest.fn().mockReturnValue(
			new Promise< void >( ( resolve ) => {
				finishRefresh = resolve;
			} )
		);
		( useRegistry as jest.Mock ).mockReturnValue( {
			resolveSelect: () => ( { getRegisteredChannels } ),
		} );
		const { rerender } = render( <MarketingOverviewMultichannel /> );
		const heading = screen.getByText( 'Cross-channel tools' );
		const activate = screen.getByRole( 'button', { name: 'Activate' } );
		fireEvent.click( activate );
		expect( useRecommendedChannels ).toHaveBeenLastCalledWith( [
			recommendation.product,
		] );
		( useSelect as jest.Mock ).mockReturnValue( {
			installState: 'activated',
		} );
		rerender( <MarketingOverviewMultichannel /> );
		await waitFor( () =>
			expect( getRegisteredChannels ).toHaveBeenCalledTimes( 1 )
		);
		expect( screen.getByText( 'Cross-channel tools' ) ).toBe( heading );
		expect( screen.getByText( recommendation.title ) ).toBeVisible();
		expect( activate ).toBeDisabled();

		setChannels( [
			{
				...registered,
				slug: recommendation.product,
				title: recommendation.title,
				section,
			},
		] );
		await act( async () => finishRefresh() );
		rerender( <MarketingOverviewMultichannel /> );
		expect( screen.getAllByText( recommendation.title ) ).toHaveLength( 1 );
		expect(
			screen.getByRole( 'link', { name: 'Finish setup' } )
		).toBeVisible();
		expect( screen.queryByText( 'Cross-channel tools' ) ).toBe(
			section === 'cross-channels' ? heading : null
		);
		expect(
			screen.getByText(
				section === 'cross-channels'
					? 'Cross-channel tools'
					: 'Channels'
			)
		).toBeVisible();
	}
);

it.each( [
	[ 'cross-channels', true, 'unavailable', 'Install extension' ],
	[ 'cross-channels', true, 'installed', 'Activate' ],
	[ 'cross-channels', false, 'installed', 'Activate' ],
	[ 'channels', true, 'unavailable', 'Install extension' ],
	[ 'channels', true, 'installed', 'Activate' ],
	[ 'channels', false, 'installed', 'Activate' ],
] as const )(
	'keeps the clicked action pending across reopening in %s (direct install: %s, state: %s)',
	async ( section, directInstall, installState, actionName ) => {
		setChannels( [ { ...registered, section } ] );
		setRecommendations( [
			{ ...recommendation, section, direct_install: directInstall },
		] );
		( useSelect as jest.Mock ).mockReturnValue( {
			installState,
		} );
		const installAndActivatePlugins = jest.fn().mockResolvedValue( {} );
		( useDispatch as jest.Mock ).mockReturnValue( {
			installAndActivatePlugins,
		} );
		let finishRefresh!: () => void;
		const getRegisteredChannels = jest.fn().mockReturnValue(
			new Promise< void >( ( resolve ) => {
				finishRefresh = resolve;
			} )
		);
		( useRegistry as jest.Mock ).mockReturnValue( {
			resolveSelect: () => ( { getRegisteredChannels } ),
		} );
		const { rerender } = render( <MarketingOverviewMultichannel /> );
		const toggle = screen.getByRole( 'button', {
			name: section === 'channels' ? 'Add channels' : 'Add tools',
		} );
		fireEvent.click( toggle );
		fireEvent.click( screen.getByRole( 'button', { name: actionName } ) );
		await waitFor( () =>
			expect( getRegisteredChannels ).toHaveBeenCalledTimes( 1 )
		);
		( useSelect as jest.Mock ).mockReturnValue( {
			installState: 'installed',
		} );
		rerender( <MarketingOverviewMultichannel /> );
		expect(
			screen.getByRole( 'button', { name: actionName } )
		).toBeDisabled();
		( useSelect as jest.Mock ).mockReturnValue( {
			installState: 'activated',
		} );
		rerender( <MarketingOverviewMultichannel /> );
		expect(
			screen.getByRole( 'button', { name: actionName } )
		).toBeDisabled();
		fireEvent.click( toggle );
		fireEvent.click( toggle );
		const reopened = screen.getByRole( 'button', { name: actionName } );
		expect( reopened ).toBeDisabled();
		fireEvent.click( reopened );
		expect( installAndActivatePlugins ).toHaveBeenCalledTimes( 1 );

		setChannels( [
			{ ...registered, section },
			{
				...registered,
				slug: recommendation.product,
				title: recommendation.title,
				section,
			},
		] );
		await act( async () => finishRefresh() );
		rerender( <MarketingOverviewMultichannel /> );
		expect( useRecommendedChannels ).toHaveBeenLastCalledWith( [] );
		expect( screen.getAllByText( recommendation.title ) ).toHaveLength( 1 );
		expect(
			screen.queryByRole( 'button', { name: actionName } )
		).not.toBeInTheDocument();
	}
);

it.each( [ 'activation', 'refresh' ] )(
	'clears the pending card when %s fails',
	async ( failure ) => {
		setChannels( [] );
		( useSelect as jest.Mock ).mockReturnValue( {
			installState: 'installed',
		} );
		const reject = jest.fn().mockRejectedValue( new Error( failure ) );
		if ( failure === 'activation' ) {
			( useDispatch as jest.Mock ).mockReturnValue( {
				installAndActivatePlugins: reject,
			} );
		} else {
			( useRegistry as jest.Mock ).mockReturnValue( {
				resolveSelect: () => ( { getRegisteredChannels: reject } ),
			} );
		}
		const { rerender } = render( <MarketingOverviewMultichannel /> );
		const activate = screen.getByRole( 'button', { name: 'Activate' } );
		fireEvent.click( activate );
		await waitFor( () => expect( activate ).not.toBeDisabled() );
		expect( reject ).toHaveBeenCalledTimes( 1 );
		setRecommendations( [] );
		rerender( <MarketingOverviewMultichannel /> );
		expect(
			screen.queryByText( 'Cross-channel tools' )
		).not.toBeInTheDocument();
	}
);

it( 'does not repeat an impression when a section disappears and returns', () => {
	setChannels( [] );
	const { rerender } = render( <MarketingOverviewMultichannel /> );
	setRecommendations( [] );
	rerender( <MarketingOverviewMultichannel /> );
	setChannels( [ { ...registered, section: 'cross-channels' } ] );
	rerender( <MarketingOverviewMultichannel /> );
	const impressions = ( recordEvent as jest.Mock ).mock.calls.filter(
		( [ event ] ) => event === 'marketing_channel_section_view'
	);
	expect( impressions ).toHaveLength( 1 );
} );

it.each( [
	[ 'uninstalled', false, 'Get extension', 'view_details' ],
	[ 'uninstalled', true, 'Install extension', 'install' ],
	[ 'installed', false, 'Activate', 'activate' ],
] as const )(
	'tracks %s / %s recommendations without section metadata',
	async ( installState, directInstall, label, action ) => {
		( useSelect as jest.Mock ).mockReturnValue( { installState } );
		render(
			<SmartPluginCardBody
				plugin={ {
					...recommendation,
					url: '#details',
					direct_install: directInstall,
				} }
			/>
		);
		const button = screen.getByText( label );
		fireEvent.click( button );
		await waitFor( () => expect( button ).not.toBeDisabled() );
		expect( recordEvent ).toHaveBeenCalledTimes( 1 );
		expect( recordEvent ).toHaveBeenCalledWith(
			'marketing_recommended_extension',
			{
				name: recommendation.title,
				source: 'woocommerce.com',
				channel: recommendation.product,
				action,
			}
		);
	}
);

it.each( [
	[ 'uninstalled', false, 'Get extension' ],
	[ 'uninstalled', true, 'Install extension' ],
	[ 'installed', false, 'Activate' ],
] )(
	'shows and tracks Learn more alongside %s / %s / %s',
	( installState, directInstall, action ) => {
		setChannels( [] );
		setRecommendations( [
			{
				...recommendation,
				direct_install: directInstall,
				learn_more_url: 'https://example.com/learn',
			},
		] );
		( useSelect as jest.Mock ).mockReturnValue( { installState } );
		render( <MarketingOverviewMultichannel /> );

		const link = screen.getByRole( 'link', { name: /Learn more about/ } );
		expect( link ).toHaveAttribute( 'href', 'https://example.com/learn' );
		expect( link ).toHaveAttribute( 'target', '_blank' );
		expect(
			link.getAttribute( 'rel' )?.split( ' ' ).includes( 'noopener' )
		).toBe( true );
		expect(
			link.getAttribute( 'rel' )?.split( ' ' ).includes( 'noreferrer' )
		).toBe( true );
		expect( link ).toHaveAccessibleName(
			`Learn more about ${ recommendation.title } (opens in a new tab)`
		);
		expect(
			screen.getByRole( action === 'Get extension' ? 'link' : 'button', {
				name: action,
			} )
		).toBeVisible();
		fireEvent.click( link );
		expect( recordEvent ).toHaveBeenCalledWith(
			'marketing_recommended_extension',
			expect.objectContaining( {
				channel: recommendation.product,
				section: 'cross-channels',
				action: 'learn_more',
			} )
		);
	}
);

it( 'shows Learn more during setup and removes it when the channel becomes managed', () => {
	setRecommendations( [] );
	const channel = {
		...registered,
		section: 'cross-channels',
		learnMoreUrl: 'https://example.com/learn',
	};
	setChannels( [ channel ] );
	const { rerender } = render( <MarketingOverviewMultichannel /> );

	const link = screen.getByRole( 'link', { name: /Learn more about/ } );
	expect( link ).toHaveAttribute( 'href', channel.learnMoreUrl );
	expect(
		screen.getByRole( 'link', { name: 'Finish setup' } )
	).toBeVisible();
	fireEvent.click( link );
	expect( recordEvent ).toHaveBeenCalledWith( 'marketing_channel_action', {
		channel: channel.slug,
		section: 'cross-channels',
		action: 'learn_more',
	} );

	setChannels( [ { ...channel, isSetupCompleted: true } ] );
	rerender( <MarketingOverviewMultichannel /> );
	expect(
		screen.queryByRole( 'link', { name: /Learn more about/ } )
	).not.toBeInTheDocument();
	expect( screen.getByRole( 'link', { name: 'Manage' } ) ).toBeVisible();
	expect( screen.getByText( registered.issueText ) ).toBeVisible();
} );

it.each( [ undefined, '' ] )(
	'omits Learn more when the URL is %s',
	( url ) => {
		setChannels( [ { ...registered, learnMoreUrl: url } ] );
		setRecommendations( [ { ...recommendation, learn_more_url: url } ] );
		render( <MarketingOverviewMultichannel /> );
		expect(
			screen.queryByRole( 'link', { name: /Learn more about/ } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'Get extension' } )
		).toBeVisible();
		expect(
			screen.getByRole( 'link', { name: 'Finish setup' } )
		).toBeVisible();
	}
);
