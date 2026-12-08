/**
 * External dependencies
 */
import { Card, Text } from '@wordpress/ui';
import { Button, Notice } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { trackReadiness } from '../tracks';

/** The connection card's data, from AgenticCommerceSettings::connect_view(). */
export type ConnectView = {
	connected: boolean;
	/** The site URL no longer matches its WordPress.com connection; the Safe Mode notice resolves it. */
	identity_crisis?: boolean;
	/** After a connection attempt: connected, error, or empty. */
	notice: '' | 'connected' | 'error';
	/** admin-post.php. Empty once connected. */
	url: string;
	/** admin-post action. Empty once connected. */
	action: string;
	/** Nonce for that action, posted with it. Empty once connected. */
	nonce: string;
};

/**
 * Manage your store from your own agent: connects the store to WordPress.com, so AI apps can reach
 * it through MCP, and says what to do next once it is connected.
 */
const RESULT_ARG = 'wc_ai_connect';

/**
 * Posts the connect action outside the settings form, which already wraps this card.
 */
function postConnect( connect: ConnectView ) {
	trackReadiness( 'link_clicked', {
		surface: 'overview',
		area: 'agent_connect',
	} );
	const form = document.createElement( 'form' );
	form.method = 'post';
	form.action = connect.url;
	for ( const [ name, value ] of [
		[ 'action', connect.action ],
		[ '_wpnonce', connect.nonce ],
	] as const ) {
		const input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = name;
		input.value = value;
		form.appendChild( input );
	}
	document.body.appendChild( form );
	form.submit();
}

export const AgentConnect = ( { connect }: { connect: ConnectView } ) => {
	const [ notice, setNotice ] = useState( connect.notice );
	// Once per visit: whether the store is connected, and how a connection attempt ended when the
	// merchant comes back from WordPress.com.
	useEffect( () => {
		trackReadiness( 'agent_connect_viewed', {
			surface: 'overview',
			connected: connect.connected,
			result: connect.notice || 'none',
		} );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- Recorded once, for the state the page loaded with.
	}, [] );
	const dismissNotice = () => {
		setNotice( '' );
		const next = new URL( window.location.href );
		next.searchParams.delete( RESULT_ARG );
		window.history.replaceState( null, '', next );
	};

	return (
		<Card.Root className="wc-sales-readiness-card">
			<Card.Header>
				<Card.Title className="wc-sales-readiness-card__title">
					{ __(
						'Manage your store from your own agent',
						'woocommerce'
					) }
				</Card.Title>
			</Card.Header>
			<Card.Content>
				{ notice === 'connected' && (
					<Notice status="success" onRemove={ dismissNotice }>
						<strong>
							{ __( 'Connection successful', 'woocommerce' ) }
						</strong>
						<br />
						{ __(
							'Your store is connected to WordPress.com.',
							'woocommerce'
						) }
					</Notice>
				) }
				{ notice === 'error' && (
					<Notice status="error" onRemove={ dismissNotice }>
						{ __(
							'Your store couldn’t connect to WordPress.com. Try again.',
							'woocommerce'
						) }
					</Notice>
				) }
				{ connect.identity_crisis && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'This store’s address changed since it connected to WordPress.com, so the connection is paused. Choose how to fix it in the Safe Mode notice at the top of the page, or from Safe Mode in the admin bar.',
							'woocommerce'
						) }
					</Notice>
				) }
				{ connect.connected && (
					<Text
						variant="body-md"
						className="wc-sales-readiness__muted"
					>
						{ __(
							'Add the WordPress connector in your AI app and ask it to find this store, then work with your products, orders, and store content from there.',
							'woocommerce'
						) }
					</Text>
				) }
				{ ! connect.connected && ! connect.identity_crisis && (
					<>
						<Text
							variant="body-md"
							className="wc-sales-readiness__muted"
						>
							{ __(
								'Connect this store to WordPress.com so supported AI apps can access your WooCommerce store.',
								'woocommerce'
							) }
						</Text>
						<div className="wc-sales-readiness-card__actions">
							<Button
								variant="primary"
								type="button"
								onClick={ () => postConnect( connect ) }
							>
								{ __(
									'Connect to WordPress.com',
									'woocommerce'
								) }
							</Button>
						</div>
					</>
				) }
			</Card.Content>
		</Card.Root>
	);
};
