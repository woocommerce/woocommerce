const { writeSection } = require( './pr-comment-sections' );

// A store with no products has little to review, and a preview has nobody to add one.
const CREATE_SAMPLE_PRODUCT_PHP = `<?php
require '/wordpress/wp-load.php';
if ( ! wc_get_products( array( 'limit' => 1 ) ) ) {
	$product = new WC_Product_Simple();
	$product->set_name( 'Sample product' );
	$product->set_regular_price( '10' );
	$product->set_status( 'publish' );
	$product->save();
}
`;

const generateWordpressPlaygroundBlueprint = ( runId, prNumber ) => {
	const defaultSchema = {
		landingPage: '/wp-admin/admin.php?page=wc-admin',

		preferredVersions: {
			php: '8.1',
			wp: 'latest',
		},

		phpExtensionBundles: [ 'kitchen-sink' ],

		features: { networking: true },

		steps: [
			{
				step: 'installPlugin',
				pluginData: {
					resource: 'url',
					url: `https://playground.wordpress.net/plugin-proxy.php?org=woocommerce&repo=woocommerce&workflow=Build%20Live%20Branch&artifact=plugins-${ runId }&pr=${ prNumber }`,
				},
				options: {
					activate: true,
				},
			},
			{
				step: 'installPlugin',
				pluginData: {
					resource: 'url',
					url: 'https://github.com/woocommerce/woocommerce/releases/download/wc-beta-tester-4.0.0/woocommerce-beta-tester.zip',
				},
				options: {
					activate: true,
				},
			},
			{
				step: 'setSiteOptions',
				options: {
					woocommerce_onboarding_profile: {
						skipped: true,
					},
					// A store installed by a Blueprint starts on legacy order storage.
					woocommerce_custom_orders_table_enabled: 'yes',
				},
			},
			{
				step: 'runPHP',
				code: CREATE_SAMPLE_PRODUCT_PHP,
			},
			{
				step: 'login',
				username: 'admin',
				password: 'password',
			},
		],
		plugins: [],
	};

	return defaultSchema;
};

/**
 * Encodes a value for use inside the destination of a Markdown link.
 *
 * encodeURIComponent() leaves parentheses and a few other characters as they
 * are, and a parenthesis can end a Markdown link early.
 *
 * @param {string} value Value to encode.
 * @return {string} Encoded value.
 */
const encodeForMarkdownLink = ( value ) =>
	encodeURIComponent( value ).replace(
		/[!'()*]/g,
		( character ) =>
			`%${ character.charCodeAt( 0 ).toString( 16 ).toUpperCase() }`
	);

/**
 * Builds the Playground link for a Blueprint.
 *
 * The Blueprint is encoded so that no character in it can end the Markdown
 * link early.
 *
 * @param {Object} blueprint Playground Blueprint.
 * @return {string} Link that opens the Blueprint in WordPress Playground.
 */
const generatePlaygroundUrl = ( blueprint ) =>
	`https://playground.wordpress.net/#${ encodeForMarkdownLink(
		JSON.stringify( blueprint )
	) }`;

/**
 * Builds the Jurassic Ninja link that launches a site on a branch's build.
 *
 * Jurassic Ninja installs the build through Jetpack Beta, which serves the
 * builds this workflow reports to the Beta Download webhook.
 *
 * @param {string} branch Head branch of the pull request.
 * @return {string} Link that launches the site.
 */
const generateJurassicNinjaUrl = ( branch ) =>
	`https://jurassic.ninja/create/?jetpack-beta&nojetpack&branches.woocommerce=${ encodeForMarkdownLink(
		branch
	).replace( /%2F/g, '/' ) }`;

const generateCommentBody = ( {
	prNumber,
	branch,
	playgroundUrl,
} ) => `🧪 **[Test this PR in WordPress Playground](${ playgroundUrl })**

<details>
<summary>More ways to test</summary>

**Playground** gives you a store with the setup wizard skipped and a sample product. It runs on SQLite with no public address, so webhooks and payment callbacks cannot reach it. The link works for 30 days after this comment was last updated; push a commit that changes plugin code to refresh it.

**Jetpack Beta**: install [Jetpack Beta](https://jetpack.com/beta/#download-and-install), then search for PR \`${ prNumber }\` or branch \`${ branch }\` in your-test.site/wp-admin/admin.php?page=jetpack-beta&plugin=woocommerce

**Jurassic Ninja**, for logged-in A12s: log in at [jurassic.ninja](https://jurassic.ninja/) first, then [launch a site with this branch](${ generateJurassicNinjaUrl(
	branch
) }).

</details>
`;

async function run( { github, context } ) {
	const playgroundUrl = generatePlaygroundUrl(
		generateWordpressPlaygroundBlueprint(
			context.runId,
			context.issue.number
		)
	);

	await writeSection( {
		github,
		context,
		id: 'build',
		body: generateCommentBody( {
			prNumber: context.issue.number,
			branch: context.payload.pull_request.head.ref,
			playgroundUrl,
		} ),
	} );
}

module.exports = {
	run,
	generateWordpressPlaygroundBlueprint,
	generatePlaygroundUrl,
	generateJurassicNinjaUrl,
	generateCommentBody,
};
