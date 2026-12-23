<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Spa;

defined( 'ABSPATH' ) || exit;

/**
 * Every text of the user interface, so WordPress can translate it.
 *
 * The app looks them up by their English text (`__()` in `ui/src/services/i18n.ts`). A new text there
 * must be added here too; `UiStringsTest` fails otherwise.
 */
final class UiStrings
{
	/**
	 * @return array<string, string> Translations by English text, only where they differ.
	 */
	public static function translated(): array
	{
		return array_filter(
			self::all(),
			static fn ( string $translation, string $text ): bool => $translation !== $text,
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * @return array<string, string> Translations by English text.
	 */
	public static function all(): array
	{
		return [
			/* translators: added to the name of a copied file, e.g. "photo - Copy.jpg" */
			' - Copy' => __( ' - Copy', 'file-explorer' ),
			/* translators: 1: number of failed items, 2: number of items, 3: error message */
			'%1$d of %2$d items failed: %3$s' => __( '%1$d of %2$d items failed: %3$s', 'file-explorer' ),
			/* translators: %d: number of items */
			'%d items selected' => __( '%d items selected', 'file-explorer' ),
			/* translators: %d: number of items */
			'%d selected' => __( '%d selected', 'file-explorer' ),
			'Actions and View' => __( 'Actions and View', 'file-explorer' ),
			'All' => __( 'All', 'file-explorer' ),
			'Appearance' => __( 'Appearance', 'file-explorer' ),
			'Apply' => __( 'Apply', 'file-explorer' ),
			'Apply to everything inside' => __( 'Apply to everything inside', 'file-explorer' ),
			'Applying...' => __( 'Applying...', 'file-explorer' ),
			'Ascending' => __( 'Ascending', 'file-explorer' ),
			'Audio' => __( 'Audio', 'file-explorer' ),
			'Back' => __( 'Back', 'file-explorer' ),
			'Back to WordPress' => __( 'Back to WordPress', 'file-explorer' ),
			'Cancel' => __( 'Cancel', 'file-explorer' ),
			'Change' => __( 'Change', 'file-explorer' ),
			'Clear filter' => __( 'Clear filter', 'file-explorer' ),
			'Clear search' => __( 'Clear search', 'file-explorer' ),
			'Clear Selection' => __( 'Clear Selection', 'file-explorer' ),
			'Close' => __( 'Close', 'file-explorer' ),
			'Close details pane' => __( 'Close details pane', 'file-explorer' ),
			'Close Editor' => __( 'Close Editor', 'file-explorer' ),
			'Close search' => __( 'Close search', 'file-explorer' ),
			'Close sidebar' => __( 'Close sidebar', 'file-explorer' ),
			'Code' => __( 'Code', 'file-explorer' ),
			'Collapse' => __( 'Collapse', 'file-explorer' ),
			'Compress (Zip)' => __( 'Compress (Zip)', 'file-explorer' ),
			'Confirm' => __( 'Confirm', 'file-explorer' ),
			'Copy' => __( 'Copy', 'file-explorer' ),
			'Copy Paths' => __( 'Copy Paths', 'file-explorer' ),
			'Create New' => __( 'Create New', 'file-explorer' ),
			'Cut' => __( 'Cut', 'file-explorer' ),
			'Date Modified' => __( 'Date Modified', 'file-explorer' ),
			'Date modified' => __( 'Date modified', 'file-explorer' ),
			'Delete' => __( 'Delete', 'file-explorer' ),
			'Delete Permanently' => __( 'Delete Permanently', 'file-explorer' ),
			'Descending' => __( 'Descending', 'file-explorer' ),
			'Details' => __( 'Details', 'file-explorer' ),
			'Details & Properties' => __( 'Details & Properties', 'file-explorer' ),
			'Dismiss' => __( 'Dismiss', 'file-explorer' ),
			'Discard' => __( 'Discard', 'file-explorer' ),
			'Discard changes?' => __( 'Discard changes?', 'file-explorer' ),
			'Download' => __( 'Download', 'file-explorer' ),
			'Drop here to upload' => __( 'Drop here to upload', 'file-explorer' ),
			'Edit' => __( 'Edit', 'file-explorer' ),
			'Edit Operations' => __( 'Edit Operations', 'file-explorer' ),
			'Editing' => __( 'Editing', 'file-explorer' ),
			'Empty' => __( 'Empty', 'file-explorer' ),
			'Expand' => __( 'Expand', 'file-explorer' ),
			'Extract All (Unzip)' => __( 'Extract All (Unzip)', 'file-explorer' ),
			'File' => __( 'File', 'file-explorer' ),
			'File mode' => __( 'File mode', 'file-explorer' ),
			'File saved.' => __( 'File saved.', 'file-explorer' ),
			'Filter folders...' => __( 'Filter folders...', 'file-explorer' ),
			'Folder' => __( 'Folder', 'file-explorer' ),
			'Folder mode' => __( 'Folder mode', 'file-explorer' ),
			'Folders' => __( 'Folders', 'file-explorer' ),
			'Forward' => __( 'Forward', 'file-explorer' ),
			'Grid' => __( 'Grid', 'file-explorer' ),
			'Home' => __( 'Home', 'file-explorer' ),
			'Image' => __( 'Image', 'file-explorer' ),
			'Layout View' => __( 'Layout View', 'file-explorer' ),
			'List' => __( 'List', 'file-explorer' ),
			'Loading...' => __( 'Loading...', 'file-explorer' ),
			'Location' => __( 'Location', 'file-explorer' ),
			'Mode' => __( 'Mode', 'file-explorer' ),
			/* translators: %s: date */
			'Modified: %s' => __( 'Modified: %s', 'file-explorer' ),
			'More' => __( 'More', 'file-explorer' ),
			'More actions' => __( 'More actions', 'file-explorer' ),
			'Multi-Select Mode' => __( 'Multi-Select Mode', 'file-explorer' ),
			'Multi-Select Touch Mode' => __( 'Multi-Select Touch Mode', 'file-explorer' ),
			'Name' => __( 'Name', 'file-explorer' ),
			'New' => __( 'New', 'file-explorer' ),
			'New File' => __( 'New File', 'file-explorer' ),
			'New Folder' => __( 'New Folder', 'file-explorer' ),
			'New Text Document' => __( 'New Text Document', 'file-explorer' ),
			'No subfolders' => __( 'No subfolders', 'file-explorer' ),
			'Nothing here yet.' => __( 'Nothing here yet.', 'file-explorer' ),
			/* translators: %s: search text */
			'Nothing in this folder matches "%s".' => __( 'Nothing in this folder matches "%s".', 'file-explorer' ),
			'Off' => __( 'Off', 'file-explorer' ),
			'On' => __( 'On', 'file-explorer' ),
			'Open' => __( 'Open', 'file-explorer' ),
			'Order' => __( 'Order', 'file-explorer' ),
			'Paste' => __( 'Paste', 'file-explorer' ),
			'Paste clipboard item' => __( 'Paste clipboard item', 'file-explorer' ),
			'Path not found' => __( 'Path not found', 'file-explorer' ),
			'Paths' => __( 'Paths', 'file-explorer' ),
			'Paths copied.' => __( 'Paths copied.', 'file-explorer' ),
			/* translators: %s: file or directory name */
			'Permanently delete "%s"? This cannot be undone.' => __( 'Permanently delete "%s"? This cannot be undone.', 'file-explorer' ),
			/* translators: %d: number of items, always more than one */
			'Permanently delete %d items? This cannot be undone.' => __( 'Permanently delete %d items? This cannot be undone.', 'file-explorer' ),
			'Permissions' => __( 'Permissions', 'file-explorer' ),
			'Permissions updated.' => __( 'Permissions updated.', 'file-explorer' ),
			'Pin to Quick Access' => __( 'Pin to Quick Access', 'file-explorer' ),
			'Preview' => __( 'Preview', 'file-explorer' ),
			'Properties' => __( 'Properties', 'file-explorer' ),
			'Quick Access' => __( 'Quick Access', 'file-explorer' ),
			'Recent' => __( 'Recent', 'file-explorer' ),
			'Refresh' => __( 'Refresh', 'file-explorer' ),
			'Rename' => __( 'Rename', 'file-explorer' ),
			'Replace' => __( 'Replace', 'file-explorer' ),
			'Save Changes' => __( 'Save Changes', 'file-explorer' ),
			'Saving...' => __( 'Saving...', 'file-explorer' ),
			'Search' => __( 'Search', 'file-explorer' ),
			'Search current folder...' => __( 'Search current folder...', 'file-explorer' ),
			'Search folder' => __( 'Search folder', 'file-explorer' ),
			'Select' => __( 'Select', 'file-explorer' ),
			'Select a single item to view details' => __( 'Select a single item to view details', 'file-explorer' ),
			'Select All' => __( 'Select All', 'file-explorer' ),
			'Select an item to see details' => __( 'Select an item to see details', 'file-explorer' ),
			'Selected' => __( 'Selected', 'file-explorer' ),
			'Site root' => __( 'Site root', 'file-explorer' ),
			'Size' => __( 'Size', 'file-explorer' ),
			'Someone else changed this file after you opened it. Replace their version with yours?' => __( 'Someone else changed this file after you opened it. Replace their version with yours?', 'file-explorer' ),
			'Something went wrong' => __( 'Something went wrong', 'file-explorer' ),
			'Sort' => __( 'Sort', 'file-explorer' ),
			'Sort By' => __( 'Sort By', 'file-explorer' ),
			'Sort Order' => __( 'Sort Order', 'file-explorer' ),
			'Subfolders' => __( 'Subfolders', 'file-explorer' ),
			'Switch to dark mode' => __( 'Switch to dark mode', 'file-explorer' ),
			'Switch to light mode' => __( 'Switch to light mode', 'file-explorer' ),
			'Text' => __( 'Text', 'file-explorer' ),
			'Text File' => __( 'Text File', 'file-explorer' ),
			'The explorer failed to load. Please try again.' => __( 'The explorer failed to load. Please try again.', 'file-explorer' ),
			'The file has changed' => __( 'The file has changed', 'file-explorer' ),
			/* translators: %d: HTTP status code */
			'The server could not answer (HTTP %d).' => __( 'The server could not answer (HTTP %d).', 'file-explorer' ),
			'The server sent an invalid response.' => __( 'The server sent an invalid response.', 'file-explorer' ),
			/* translators: %s: new name of a file or directory */
			'The name was changed to "%s".' => __( 'The name was changed to "%s".', 'file-explorer' ),
			'This file is empty.' => __( 'This file is empty.', 'file-explorer' ),
			'This folder is empty. Drop files here or right-click to create something.' => __( 'This folder is empty. Drop files here or right-click to create something.', 'file-explorer' ),
			/* translators: %d: number of items */
			'This folder is too big: only the first %d items are shown.' => __( 'This folder is too big: only the first %d items are shown.', 'file-explorer' ),
			'Toggle Details Pane' => __( 'Toggle Details Pane', 'file-explorer' ),
			'Try again' => __( 'Try again', 'file-explorer' ),
			'Type' => __( 'Type', 'file-explorer' ),
			'Type path and press Enter...' => __( 'Type path and press Enter...', 'file-explorer' ),
			'Unpin from Quick Access' => __( 'Unpin from Quick Access', 'file-explorer' ),
			'Up to parent folder' => __( 'Up to parent folder', 'file-explorer' ),
			'Upload' => __( 'Upload', 'file-explorer' ),
			'Upload complete.' => __( 'Upload complete.', 'file-explorer' ),
			'Upload Files' => __( 'Upload Files', 'file-explorer' ),
			/* translators: 1: number of the current file, 2: number of files */
			'Uploading %1$d of %2$d...' => __( 'Uploading %1$d of %2$d...', 'file-explorer' ),
			'Video' => __( 'Video', 'file-explorer' ),
			'View Subfolders' => __( 'View Subfolders', 'file-explorer' ),
			'Your browser can\'t show this file.' => __( 'Your browser can\'t show this file.', 'file-explorer' ),
			'Your changes to this file have not been saved.' => __( 'Your changes to this file have not been saved.', 'file-explorer' ),
			'Your session has expired. Reload the page to sign in again.' => __( 'Your session has expired. Reload the page to sign in again.', 'file-explorer' ),
		];
	}
}
