/**
 * Leave the import screen for the orders list. Kept in its own module so tests
 * can replace it, because jsdom cannot navigate.
 */
export function leaveImporter(): void {
	const ordersUrl = window.wcFulfillmentsImporterSettings?.ordersUrl;
	if ( ordersUrl ) {
		window.location.assign( ordersUrl );
	}
}
