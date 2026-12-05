/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { Button } from '@wordpress/components';
import { Component, Fragment } from '@wordpress/element';
import { compose } from '@wordpress/compose';
import PropTypes from 'prop-types';
import { withDispatch, withSelect } from '@wordpress/data';
import { onboardingStore } from '@woocommerce/data';

const getAuthUrlQuery = ( { redirectUrl, from } ) => ( {
	redirectUrl: redirectUrl || window.location.href,
	from,
} );

/**
 * Button redirecting to Jetpack auth flow.
 *
 * Only render this component when the user has accepted Jetpack's Terms of Service.
 * The API endpoint used by this component sets "jetpack_tos_agreed" to true when
 * returning the URL.
 */
export class Connect extends Component {
	constructor( props ) {
		super( props );
		this.state = {
			isAwaitingRedirect: false,
			isRedirecting: false,
			isRetrying: false,
		};

		// Counts Retry requests; Skip and Abort bump it so a pending Retry's result is ignored.
		this.retryRequest = 0;
		this.isUnmounted = false;

		this.connectJetpack = this.connectJetpack.bind( this );
		this.retryConnection = this.retryConnection.bind( this );
		this.skip = this.skip.bind( this );
		this.abort = this.abort.bind( this );
		props.setIsPending( false );
	}

	componentWillUnmount() {
		this.isUnmounted = true;
	}

	componentDidUpdate( prevProps ) {
		const { createNotice, error, onError, isRequesting } = this.props;

		// A retry reports its own outcome.
		if ( error && error !== prevProps.error && ! this.state.isRetrying ) {
			if ( onError ) {
				onError();
			}
			createNotice( 'error', error );
		}

		if (
			this.state.isAwaitingRedirect &&
			! this.state.isRedirecting &&
			! isRequesting &&
			! error
		) {
			this.setState( { isRedirecting: true }, () => {
				window.location = this.props.jetpackAuthUrl;
			} );
		}
	}

	connectJetpack() {
		const { onConnect } = this.props;

		if ( onConnect ) {
			onConnect();
		}

		this.setState( { isAwaitingRedirect: true } );
	}

	skip() {
		this.retryRequest++;
		this.props.onSkip();
	}

	abort() {
		this.retryRequest++;
		this.props.onAbort();
	}

	async retryConnection() {
		const { requestJetpackAuthUrl, onConnect, onError, createNotice } =
			this.props;
		const request = ++this.retryRequest;

		this.setState( { isRetrying: true } );
		// The busy button is only visual; the wait can take seconds.
		speak( __( 'Connecting to WordPress.com…', 'woocommerce' ) );
		// Only a click forces registration; the URL fetched on render stays unforced.
		const response = await requestJetpackAuthUrl( {
			...getAuthUrlQuery( this.props ),
			force: true,
		} );

		if ( this.isUnmounted ) {
			return;
		}
		// The merchant chose Skip or Abort while the request was pending: don't connect or redirect.
		if ( request !== this.retryRequest ) {
			this.setState( { isRetrying: false } );
			return;
		}

		if ( response?.success && response.url ) {
			if ( onConnect ) {
				onConnect();
			}
			this.setState( { isRedirecting: true } );
			window.location = response.url;
			return;
		}

		this.setState( { isRetrying: false } );
		if ( onError ) {
			onError();
		}
		createNotice(
			'error',
			response?.errors?.[ 0 ] ||
				__( 'Error requesting connection URL.', 'woocommerce' )
		);
	}

	render() {
		const { error, onSkip, skipText, onAbort, abortText } = this.props;
		const { isRetrying } = this.state;

		return (
			<Fragment>
				{ /* A successful retry clears the error before the page navigates away. */ }
				{ error || isRetrying ? (
					<Button
						// Each click forces a registration, so a second one must wait for the first.
						accessibleWhenDisabled
						disabled={ isRetrying }
						isBusy={ isRetrying }
						isPrimary
						onClick={ this.retryConnection }
					>
						{ __( 'Retry', 'woocommerce' ) }
					</Button>
				) : (
					<Button
						isBusy={ this.state.isAwaitingRedirect }
						isPrimary
						onClick={ this.connectJetpack }
					>
						{ __( 'Connect', 'woocommerce' ) }
					</Button>
				) }
				{ onSkip && (
					<Button onClick={ this.skip }>
						{ skipText || __( 'No thanks', 'woocommerce' ) }
					</Button>
				) }
				{ onAbort && (
					<Button onClick={ this.abort }>
						{ abortText || __( 'Abort', 'woocommerce' ) }
					</Button>
				) }
			</Fragment>
		);
	}
}

Connect.propTypes = {
	/**
	 * Method to create a displayed notice.
	 */
	createNotice: PropTypes.func.isRequired,
	/**
	 * Human readable error message.
	 *
	 * Also used to determine if the "Retry" button should be displayed.
	 */
	error: PropTypes.string,
	/**
	 * Bool to check if the connection URL is still being requested.
	 */
	isRequesting: PropTypes.bool,
	/**
	 * Generated Jetpack authentication URL.
	 */
	jetpackAuthUrl: PropTypes.string,
	/**
	 * Called before the redirect to Jetpack.
	 */
	onConnect: PropTypes.func,
	/**
	 * Called when the plugin has an error retrieving the jetpackAuthUrl.
	 */
	onError: PropTypes.func,
	/**
	 * Called when the plugin connection is skipped.
	 */
	onSkip: PropTypes.func,
	/**
	 * Redirect URL to encode as a URL param for the connection path.
	 */
	redirectUrl: PropTypes.string,
	/**
	 * Text used for the skip connection button.
	 */
	skipText: PropTypes.string,
	/**
	 * Control the `isPending` logic of the parent containing the Stepper.
	 */
	setIsPending: PropTypes.func,
	/**
	 * Called when the plugin connection is aborted.
	 */
	onAbort: PropTypes.func,
	/**
	 * Text used for the abort connection button.
	 */
	abortText: PropTypes.string,
	/**
	 * Source identifier for the connection.
	 */
	from: PropTypes.string,
	/**
	 * Requests a new authorization URL; Retry uses it to force a fresh registration.
	 */
	requestJetpackAuthUrl: PropTypes.func.isRequired,
};

// No `from` default: withSelect sees only the caller's props, so a default here would make Retry ask for a different flow than Connect.
Connect.defaultProps = {
	setIsPending: () => {},
};

export default compose(
	withSelect( ( select, props ) => {
		const { getJetpackAuthUrl, isResolving, hasFinishedResolution } =
			select( onboardingStore );

		const queryArgs = getAuthUrlQuery( props );

		const jetpackAuthUrlResponse = getJetpackAuthUrl( queryArgs );
		const isRequesting = isResolving( 'getJetpackAuthUrl', [ queryArgs ] );

		let error;

		// The resolver keeps no response when the request itself fails.
		if (
			hasFinishedResolution( 'getJetpackAuthUrl', [ queryArgs ] ) &&
			! jetpackAuthUrlResponse
		) {
			error = __( 'Error requesting connection URL.', 'woocommerce' );
		}

		if ( jetpackAuthUrlResponse?.errors?.length ) {
			// A registration held back after a 5xx failure reports an empty message.
			error =
				jetpackAuthUrlResponse.errors[ 0 ] ||
				__( 'Error requesting connection URL.', 'woocommerce' );
		}

		return {
			error,
			isRequesting,
			jetpackAuthUrl: jetpackAuthUrlResponse.url,
		};
	} ),
	withDispatch( ( dispatch, ownProps, { resolveSelect } ) => {
		const { createNotice } = dispatch( 'core/notices' );
		const { invalidateResolution } = dispatch( onboardingStore );

		return {
			createNotice,
			// Drops the cached result first, so every Retry sends a new request.
			requestJetpackAuthUrl: async ( query ) => {
				await invalidateResolution( 'getJetpackAuthUrl', [ query ] );
				return resolveSelect( onboardingStore ).getJetpackAuthUrl(
					query
				);
			},
		};
	} )
)( Connect );
