/**
 * External dependencies
 */
import { Icon, check } from '@wordpress/icons';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { WC_ASSET_URL } from '~/utils/admin-settings';

/**
 * Before the first results: what the check is for, beside a product that passed.
 */
export const CheckBanner = () => (
	<div className="wc-sales-readiness-banner">
		<div className="wc-sales-readiness-banner__copy">
			<h2>
				{ __( 'Is your store ready for AI shopping?', 'woocommerce' ) }
			</h2>
			<p>
				{ __(
					'Find out if your products show up, and what you can improve.',
					'woocommerce'
				) }
			</p>
		</div>
		<div className="wc-sales-readiness-banner__art" aria-hidden="true">
			<svg
				className="wc-sales-readiness-banner__blob"
				viewBox="0 0 210 120"
			>
				<path d="M28.5 120C18 109 7.5 90.5 8 76C7 52 29 37 52.5 36C121 29.5 175 22 194 25C197 29 202 36.25 202 45C202.5 55.5 196 61.5 188 65C180 66.75 175.5 69.25 175 73C175 76 176 78 177 78C189 88 201 101.5 209 120.5Z" />
			</svg>
			<div className="wc-sales-readiness-banner__product">
				<img
					src={ `${ WC_ASSET_URL }images/ai-shopping/sweater.jpg` }
					alt=""
				/>
				<span />
				<span />
			</div>
			<span className="wc-sales-readiness-banner__sparkle">
				<svg viewBox="0 0 24 24">
					<path d="M10 4.5l1.4 4.1 4.1 1.4-4.1 1.4L10 15.5l-1.4-4.1L4.5 10l4.1-1.4zM17 13l.8 2.2 2.2.8-2.2.8L17 19l-.8-2.2-2.2-.8 2.2-.8zM17 3.5l.6 1.4 1.4.6-1.4.6L17 7.5l-.6-1.4-1.4-.6 1.4-.6z" />
				</svg>
			</span>
			<span className="wc-sales-readiness-banner__passed">
				<Icon icon={ check } size={ 16 } />
				{ __( 'Passed', 'woocommerce' ) }
			</span>
		</div>
	</div>
);
