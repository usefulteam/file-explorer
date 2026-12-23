/** Printed into the page by `Modules\Spa\AdminPage` (PHP). */
export interface AppConfig {
	/** Root of this plugin's REST routes. Has a query string when permalinks are off. */
	restUrl: string;
	/** `wp_rest` nonce. Expires after a day at most; see `api.ts`. */
	nonce: string;
	/** Answers with a fresh `wp_rest` nonce while the user is logged in. */
	nonceUrl: string;
	adminUrl: string;
	/** Prefix of localStorage keys, unique per site and user. */
	storageKey: string;
	/** What the current user may do (the server checks again). */
	can: { write: boolean; delete: boolean; chmod: boolean };
	/** Translations by English text. Untranslated strings are left out. */
	strings: Record<string, string>;
}

export const config = JSON.parse(
	document.getElementById("file-explorer-config")!.textContent!,
) as AppConfig;
