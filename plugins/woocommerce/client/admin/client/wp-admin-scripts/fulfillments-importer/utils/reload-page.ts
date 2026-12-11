/**
 * Reload the current page. Kept in its own module so tests can replace it,
 * because jsdom cannot reload a page.
 */
export function reloadPage(): void {
	window.location.reload();
}
