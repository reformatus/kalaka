/**
 * Reloads the page. A module of its own, so that a test can watch the reload: jsdom's `location.reload`
 * cannot be replaced.
 */
export function reloadPage() {
	window.location.reload();
}
