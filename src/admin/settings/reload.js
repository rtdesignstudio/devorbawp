/**
 * Reload the current page (its URL, ?section= included). A module of its own so the tests can
 * mock it (jsdom cannot reload).
 */
export function reloadPage() {
	window.location.reload();
}
