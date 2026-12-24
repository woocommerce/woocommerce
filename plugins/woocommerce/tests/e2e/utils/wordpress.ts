/**
 * Internal dependencies
 */
import { wpCLI } from './cli';

const getInstalledWordPressVersion = async () => {
	try {
		const { stdout } = await wpCLI( 'wp core version' );

		return Number.parseFloat( stdout.trim() );
	} catch ( error ) {
		throw new Error(
			`Error getting WordPress version: ${ error.message }`
		);
	}
};

export { getInstalledWordPressVersion };
