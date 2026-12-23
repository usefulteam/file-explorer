<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use Usefulteam\FileExplorer\Config;
use Usefulteam\FileExplorer\Modules\Fs\Dto\ArchiveResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\DirListResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\DownloadData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FileContentData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpDirListItemData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\ExtractResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpUploadResultData;
use WP_Error;
use WP_Filesystem_Base;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Filesystem operations sandboxed to the WordPress root (`ABSPATH` by default).
 *
 * Every public method takes **WP-relative** paths (e.g. `/wp-content/uploads/a.txt`; the leading
 * slash is optional and `''` or `/` means the root) and turns them into absolute paths with
 * `resolve()`, the only sandbox check. See `PathSandbox::resolve()` for the rules.
 *
 * Every public operation also re-checks authorisation with `Capabilities::check()` (the routes
 * already did; this is defence in depth for non-REST callers).
 *
 * After resolving, operations that change or create something apply `PathPolicy` (protected
 * paths, blocked file types; 403 `protected_path` / `blocked_file_type`).
 *
 * **Requires the direct filesystem method** (`get_filesystem_method() === 'direct'`, e.g.
 * `FS_METHOD=direct`). FTP / SSH transports are not supported: the sandbox (`realpath()`), symlink
 * checks (`is_link()`), item stats, `ZipArchive` and `wp_handle_upload()` all work on local paths
 * as the PHP user, so `$wpfs` must act on the same files as the same user. `$wpfs` is still used
 * for its convenience methods (`copy`, `move`, `mkdir`, `delete`...); native PHP filesystem calls
 * are deliberate and safe under that assumption. Build the service with `fromWordPress()`, which
 * returns 503 `filesystem_unavailable` when direct access isn't available; the constructor refuses
 * a non-direct `$wpfs`.
 */
final class FileSystemService
{
	/**
	 * Error code returned (503) when the direct filesystem method isn't available.
	 */
	public const string FILESYSTEM_UNAVAILABLE ='filesystem_unavailable';

	private readonly WP_Filesystem_Base $wpfs;

	private readonly PathSandbox $sandbox;

	private readonly TreeScanner $scanner;

	/**
	 * Protected paths and blocked file types, checked after `resolve()` by every operation that
	 * changes or creates something.
	 */
	private readonly PathPolicy $policy;

	private ?string $uploadDir = null;

	/**
	 * Creates the `ZipArchive` used by `archive()`.
	 *
	 * @var \Closure(): ZipArchive
	 */
	private readonly \Closure $zipFactory;

	/**
	 * Build the service on the global `$wp_filesystem`, initialising it if needed.
	 *
	 * Loads `wp-admin/includes/file.php` and runs `WP_Filesystem()`, so call it only when the
	 * service is actually used (never on `rest_api_init`).
	 *
	 * @return self|WP_Error 503 `filesystem_unavailable` unless the filesystem method is `direct`
	 *                       and `WP_Filesystem()` initialised it without errors.
	 */
	public static function fromWordPress(): self|WP_Error
	{
		if ( ! function_exists( 'get_filesystem_method' ) || ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( get_filesystem_method() !== 'direct' ) {
			return self::unavailableError();
		}

		/** @var WP_Filesystem_Base|null $wp_filesystem */
		global $wp_filesystem;

		if ( ! ( $wp_filesystem instanceof WP_Filesystem_Base ) && WP_Filesystem() !== true ) {
			return self::unavailableError();
		}

		if (
			! ( $wp_filesystem instanceof WP_Filesystem_Base )
			|| $wp_filesystem->method !== 'direct'
			|| ( $wp_filesystem->errors instanceof WP_Error && $wp_filesystem->errors->has_errors() )
		) {
			return self::unavailableError();
		}

		return new self( $wp_filesystem );
	}

	/**
	 * The 503 error returned when the direct filesystem method isn't available.
	 */
	public static function unavailableError(): WP_Error
	{
		return new WP_Error(
			code: self::FILESYSTEM_UNAVAILABLE,
			message: __( 'This plugin requires direct filesystem access (FS_METHOD=direct).', 'file-explorer' ),
			data: ['status' => 503]
		);
	}

	/**
	 * @param WP_Filesystem_Base           $wpfs       Filesystem implementation to use; must be the
	 *                                                 direct method (see the class docblock).
	 *                                                 Use `fromWordPress()` for the global one.
	 * @param string|null                  $basePath   Optional. Root directory of the sandbox.
	 *                                                 Default null (uses `ABSPATH`).
	 * @param (\Closure(): ZipArchive)|null $zipFactory Optional. @internal Test seam: creates the
	 *                                                 `ZipArchive` that `archive()` writes with.
	 *                                                 Default null (`new ZipArchive()`).
	 *
	 * @throws \InvalidArgumentException If `$wpfs` is not the direct method.
	 */
	public function __construct( WP_Filesystem_Base $wpfs, ?string $basePath = null, ?\Closure $zipFactory = null )
	{
		if ( $wpfs->method !== 'direct' ) {
			throw new \InvalidArgumentException( 'FileSystemService requires the direct filesystem method, got "' . $wpfs->method . '".' );
		}

		$this->zipFactory = $zipFactory ?? static fn (): ZipArchive => new ZipArchive();

		$this->wpfs = $wpfs;

		$this->sandbox = new PathSandbox( $basePath ?? ABSPATH );
		$this->scanner = new TreeScanner();
		$this->policy  = new PathPolicy( $this->sandbox->basePath, $this->sandbox->realBasePath, dirname( Config::pluginFile() ) );
	}

	/**
	 * List files and directories in given path.
	 *
	 * Each level is sorted: directories first, then files, each by name (case-insensitive).
	 *
	 * Nested listing is bounded: `$depth` is how many levels below `$path` get their `files`
	 * filled (0 = only the directory's own children). It's clamped to the
	 * `file_explorer_max_list_depth` filter (default 3); `$recursive` without `$depth` means that
	 * maximum. Directories that aren't descended into (too deep, symlinks, unreadable, or cut by
	 * the cap) have `files === false`. At most `file_explorer_max_list_entries` entries (default
	 * 5000) are returned in total, walked level by level (so shallow entries win); when the cap is
	 * hit, the walk stops and `truncated` is true.
	 *
	 * @param string   $path          Optional. WP-relative path of the directory to list its children.
	 *                                Default '/' (the root). `''` also means the root.
	 * @param bool     $includeHidden Optional. Whether to include details of hidden ("." prefixed) files.
	 *                                Default false (same as the REST route).
	 * @param bool     $recursive     Optional. Whether to include nested directories down to the
	 *                                maximum depth. Ignored when `$depth` is given. Default false.
	 * @param int|null $depth         Optional. Nesting depth (clamped to `0..max`). Default null.
	 *
	 * @return DirListResultData|WP_Error List of files and directories, or WP_Error on failure.
	 */
	public function list(
		string $path = '/',
		bool $includeHidden = false,
		bool $recursive = false,
		?int $depth = null,
	): DirListResultData|WP_Error
	{
		$denied = Capabilities::check( Capabilities::LIST );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$path = $this->sandbox->resolve( $path );

		if ( $path instanceof WP_Error ) {
			return $path;
		}

		if ( ! $this->wpfs->is_dir( $path ) ) {
			return new WP_Error(
				code: 'not_a_directory',
				message: __( 'Provided path is not a directory.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$limits = $this->listLimits();
		$depth  = max( 0, min( $depth ?? ( $recursive ? $limits['max_depth'] : 0 ), $limits['max_depth'] ) );

		$listing = $this->walkList( $path, $includeHidden, $depth, $limits['max_entries'] );

		if ( $listing === null ) {
			return new WP_Error(
				code: 'list_failed',
				message: __( 'Failed to list files in the directory.', 'file-explorer' ),
				data: ['status' => 500]
			);
		}

		return new DirListResultData(
			items: array_map( static fn ( array $file ): WpDirListItemData => WpDirListItemData::fromArray( $file ), $listing['items'] ),
			truncated: $listing['truncated'],
		);
	}

	/**
	 * Listing limits, filterable with `file_explorer_max_list_depth` and `file_explorer_max_list_entries`.
	 *
	 * @return array{max_depth: int, max_entries: int}
	 */
	private function listLimits(): array
	{
		/**
		 * Filters the maximum nesting depth of a recursive listing (0 disables nesting).
		 *
		 * @param int $max_depth Default 3.
		 */
		$max_depth = apply_filters( 'file_explorer_max_list_depth', 3 );

		/**
		 * Filters the maximum number of entries (all levels) returned by one listing.
		 *
		 * @param int $max_entries Default 5000.
		 */
		$max_entries = apply_filters( 'file_explorer_max_list_entries', 5000 );

		return [
			'max_depth'   => is_numeric( $max_depth ) && (int) $max_depth >= 0 ? (int) $max_depth : 3,
			'max_entries' => is_numeric( $max_entries ) && (int) $max_entries > 0 ? (int) $max_entries : 5000,
		];
	}

	/**
	 * Walk a directory breadth-first for `list()`, sorting each level and stopping at the cap.
	 *
	 * @param string $dir           Resolved absolute directory.
	 * @param bool   $includeHidden Whether to include "." prefixed entries.
	 * @param int    $depth         Levels below `$dir` whose `files` are filled.
	 * @param int    $maxEntries    Maximum number of entries in total.
	 *
	 * @return array{items: list<array<string, mixed>>, truncated: bool}|null `dirlist()`-shaped
	 *         entries (nested `files`; `false` when not listed), or null if `$dir` can't be listed.
	 */
	private function walkList( string $dir, bool $includeHidden, int $depth, int $maxEntries ): ?array
	{
		/** @var array<int, array{entry: array<string, mixed>, children: int[]|null}> $nodes */
		$nodes = [];

		/** @var int[] $top */
		$top = [];

		/** @var list<array{0: int|null, 1: string, 2: int}> $queue Parent node id (null: top), directory, level. */
		$queue     = [ [ null, $dir, 0 ] ];
		$count     = 0;
		$truncated = false;

		for ( $head = 0; $head < count( $queue ) && ! $truncated; $head++ ) {
			[ $parent, $abs, $level ] = $queue[ $head ];

			// One more than still fits, so hitting the cap is noticed below.
			$entries = $this->listLevel( $abs, $includeHidden, $maxEntries - $count + 1 );

			if ( $entries === null ) {
				if ( $parent === null ) {
					return null;
				}

				continue; // Unreadable subdirectory: its `files` stay false.
			}

			$ids = [];

			foreach ( $entries as $entry ) {
				if ( $count >= $maxEntries ) {
					$truncated = true;
					break;
				}

				$count++;

				$entry['files'] = false;
				$id             = count( $nodes );
				$nodes[ $id ]   = [ 'entry' => $entry, 'children' => null ];
				$ids[]          = $id;

				$child = $abs . '/' . $entry['name'];

				// Never descend into symlinks (loops, or links out of the tree).
				if ( $entry['type'] === 'd' && $level < $depth && ! is_link( $child ) ) {
					$queue[] = [ $id, $child, $level + 1 ];
				}
			}

			if ( $parent === null ) {
				$top = $ids;
			} else {
				$nodes[ $parent ]['children'] = $ids;
			}
		}

		return [
			'items'     => $this->assembleList( $top, $nodes ),
			'truncated' => $truncated,
		];
	}

	/**
	 * The first `$max` entries of one directory level for `walkList()`, in `dirlist()`'s shape:
	 * directories first, then by name.
	 *
	 * `dirlist()` itself would read and keep the details of every entry, however few are returned.
	 *
	 * @return list<array<string, mixed>>|null Null if the directory can't be listed.
	 */
	private function listLevel( string $dir, bool $includeHidden, int $max ): ?array
	{
		$names = @scandir( $dir, SCANDIR_SORT_NONE );

		if ( $names === false ) {
			return null;
		}

		$names = array_filter(
			$names,
			static fn ( string $name ): bool => $name !== '.' && $name !== '..' && ( $includeHidden || $name[0] !== '.' ),
		);

		// If everything fits, read the details along with the type: PHP caches the last stat() only.
		$fits = count( $names ) <= $max;

		/** @var list<array{bool, string, string, array<string, mixed>|null}> $rows Sort keys (is a file, lowercase name, name), details. */
		$rows = [];

		foreach ( $names as $name ) {
			$is_dir = $this->wpfs->is_dir( "$dir/$name" );
			$rows[] = [ ! $is_dir, strtolower( $name ), $name, $fits ? $this->listEntry( $dir, $name, $is_dir ) : null ];
		}

		// Names are unique, so the comparison never reaches the details.
		sort( $rows );

		return array_map(
			fn ( array $row ): array => $row[3] ?? $this->listEntry( $dir, $row[2], ! $row[0] ),
			array_slice( $rows, 0, $max ),
		);
	}

	/**
	 * Details of one directory entry, like an item of `WP_Filesystem_Direct::dirlist()`.
	 *
	 * @return array<string, mixed>
	 */
	private function listEntry( string $dir, string $name, bool $isDir ): array
	{
		$path  = "$dir/$name";
		$perms = $this->wpfs->gethchmod( $path );
		$mtime = $this->wpfs->mtime( $path );

		return [
			'name'        => $name,
			'perms'       => $perms,
			'permsn'      => $this->wpfs->getnumchmodfromh( $perms ),
			'number'      => false,
			'owner'       => $this->wpfs->owner( $path ),
			'group'       => $this->wpfs->group( $path ),
			'size'        => $this->wpfs->size( $path ),
			'lastmodunix' => $mtime,
			'lastmod'     => gmdate( 'M j', (int) $mtime ),
			'time'        => gmdate( 'h:i:s', (int) $mtime ),
			'type'        => $isDir ? 'd' : 'f',
		];
	}

	/**
	 * Turn `walkList()` nodes back into nested `dirlist()`-shaped arrays.
	 *
	 * @param int[]                                                                    $ids
	 * @param array<int, array{entry: array<string, mixed>, children: int[]|null}> $nodes
	 *
	 * @return list<array<string, mixed>>
	 */
	private function assembleList( array $ids, array $nodes ): array
	{
		$items = [];

		foreach ( $ids as $id ) {
			$entry = $nodes[ $id ]['entry'];

			if ( $nodes[ $id ]['children'] !== null ) {
				$entry['files'] = $this->assembleList( $nodes[ $id ]['children'], $nodes );
			}

			$items[] = $entry;
		}

		return $items;
	}

	/**
	 * Rename a file or directory.
	 *
	 * The new name must be a single path segment: a name containing `/` or `\` is refused (400
	 * `invalid_name`). It's then passed through `sanitize_file_name()`; if that leaves nothing
	 * (e.g. `..`), it's refused (400 `invalid_name`). Otherwise the sanitized name is used, and the
	 * response's `name` / `wppath` show the final name, which may differ from the one sent.
	 *
	 * @param string $source   WP-relative path of the source (file/directory).
	 * @param string $new_name The new name for the source (a single path segment).
	 *
	 * @return FsItemData|WP_Error Data of the renamed item.
	 */
	public function rename( string $source, string $new_name ): FsItemData|WP_Error
	{
		if ( $source === '' ) {
			return new WP_Error(
				code: 'source_path_required',
				message: __( 'Source path not provided', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		if ( $new_name === '' ) {
			return new WP_Error(
				code: 'new_name_required',
				message: __( 'New name not provided', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		if ( strpbrk( $new_name, '/\\' ) !== false ) {
			return new WP_Error(
				code: 'invalid_name',
				message: __( 'The new name must not contain "/" or "\\". Use the move route to change directories.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$new_name = sanitize_file_name( $new_name );

		if ( $new_name === '' ) {
			return new WP_Error(
				code: 'invalid_name',
				message: __( 'The new name is not a valid file name.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$source = $this->sandbox->resolve( $source );

		if ( $source instanceof WP_Error ) {
			return $source;
		}

		if ( $source === $this->sandbox->basePath ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: __( 'The root directory cannot be renamed.', 'file-explorer' ),
				data: ['status' => 403]
			);
		}

		$destination = $this->sandbox->resolve( ( $this->sandbox->fsPathToWpPath( dirname( $source ) ) ?? '' ) . "/$new_name" );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		$denied = PathPolicy::firstError(
			$this->policy->checkModify( $source, includeContents: true ),
			$this->policy->checkReadInto( $source ),
			$this->policy->checkCreate( $destination ),
		);

		if ( $denied !== null ) {
			return $denied;
		}

		if ( ! $this->wpfs->exists( $source ) ) {
			return new WP_Error(
				code: 'not_found',
				message: __( 'Source path not found.', 'file-explorer' ),
				data: ['status' => 404]
			);
		}

		if ( $this->wpfs->exists( $destination ) ) {
			return new WP_Error(
				code: 'target_exists',
				message: __( 'Target path already exists.', 'file-explorer' ),
				data: ['status' => 409],
			);
		}

		$result = $this->wpfs->move(
			source: $source,
			destination: $destination,
			overwrite: false,
		);

		if ( ! $result ) {
			return new WP_Error(
				code: 'rename_failed',
				message: __( 'Failed to rename.', 'file-explorer' ),
				data: ['status' => 500]
			);
		}

		return $this->buildItemData( $destination );
	}

	/**
	 * Delete a file or directory.
	 *
	 * A non-empty directory is only deleted with `$recursive` (409 `directory_not_empty`
	 * otherwise). Recursive deletion never follows symlinks: a symlink is removed, not what it
	 * points to (a symlink given as `$path` too). Nothing is deleted if any item in the tree is
	 * protected (403 `protected_path`). The root itself is protected (403).
	 *
	 * @param string $path      WP-relative path of the item (file/directory) to delete.
	 * @param bool   $recursive Optional. Whether to delete a non-empty directory with its contents.
	 *                          Default false.
	 *
	 * @return true|WP_Error
	 */
	public function delete( string $path, bool $recursive = false ): true|WP_Error
	{
		if ( $path === '' ) {
			return new WP_Error(
				code: 'path_required',
				message: __( 'No path provided', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$denied = Capabilities::check( Capabilities::DELETE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$path = $this->sandbox->resolve( $path );

		if ( $path instanceof WP_Error ) {
			return $path;
		}

		$denied = $this->policy->checkModify( $path, includeContents: true );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		if ( ! $this->wpfs->exists( $path ) && ! is_link( $path ) ) {
			return new WP_Error(
				code: 'not_found',
				message: __( 'File or directory not found.', 'file-explorer' ),
				data: ['status' => 404]
			);
		}

		if ( ! is_link( $path ) && $this->wpfs->is_dir( $path ) ) {
			if ( ! $recursive && $this->scanner->isEmpty( $path ) === false ) {
				return new WP_Error(
					code: 'directory_not_empty',
					message: __( 'The directory is not empty. Send recursive=true to delete it with its contents.', 'file-explorer' ),
					data: ['status' => 409],
				);
			}

			$tree   = $this->scanForChange( $path, 'delete_failed' );
			$denied = $tree instanceof WP_Error ? $tree : $this->checkTreeModify( $path, $tree );

			if ( $denied instanceof WP_Error ) {
				return $denied;
			}
		}

		return $this->deleteTree( $path ) ?: new WP_Error(
			code: 'delete_failed',
			message: __( 'Failed to delete.', 'file-explorer' ),
			data: ['status' => 500],
		);
	}

	/**
	 * Copy a file or directory.
	 *
	 * Directories are copied with everything inside them; a directory that contains symlinks is
	 * refused (422 `contains_symlink`) rather than copied partially or through the links.
	 * Copying onto the source, into it or onto one of its ancestors is refused (400
	 * `invalid_destination`). An existing destination gives 409 `target_exists` unless
	 * `$overwrite`, which replaces it (same type only: 409 `target_type_mismatch` otherwise);
	 * the old item is only deleted once the copy succeeded. A failed copy is 500 `copy_failed`.
	 *
	 * @param string $source      WP-relative path of the source (file/directory).
	 * @param string $destination WP-relative path of the copied item.
	 * @param bool   $overwrite   Optional. Whether to overwrite the destination if it exists.
	 *                            Default false.
	 *
	 * @return FsItemData|WP_Error Data of newly copied item, or WP_Error on failure.
	 */
	public function copy(
		string $source,
		string $destination,
		bool $overwrite = false,
	): FsItemData|WP_Error
	{
		if ( $source === '' ) {
			return new WP_Error(
				code: 'source_required',
				message: __( 'No source provided.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		if ( $destination === '' ) {
			return new WP_Error(
				code: 'destination_required',
				message: __( 'No destination provided.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$source = $this->sandbox->resolve( $source );

		if ( $source instanceof WP_Error ) {
			return $source;
		}

		$destination = $this->sandbox->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		$denied = PathPolicy::firstError(
			$this->policy->checkReadInto( $source ),
			$this->policy->checkCreate( $destination ),
		);

		if ( $denied !== null ) {
			return $denied;
		}

		$denied = $this->checkNotNested( $source, $destination );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		if ( ! $this->wpfs->exists( $source ) ) {
			return new WP_Error(
				code: 'not_found',
				message: __( 'Source does not exist.', 'file-explorer' ),
				data: ['status' => 404]
			);
		}

		$source_is_dir = $this->wpfs->is_dir( $source );

		// Copying a directory creates every file inside it too.
		if ( $source_is_dir ) {
			$tree = $this->scanForChange( $source, 'copy_failed' );

			if ( $tree instanceof WP_Error ) {
				return $tree;
			}

			if ( in_array( 'l', $tree, true ) ) {
				return new WP_Error(
					code: 'contains_symlink',
					message: __( 'The directory contains symbolic links, which are not copied. Remove them or copy the items one by one.', 'file-explorer' ),
					data: ['status' => 422]
				);
			}

			$denied = PathPolicy::firstError(
				$this->policy->checkTreeReadInto( $tree ),
				$this->checkTreeCreate( $destination, $tree ),
			);

			if ( $denied !== null ) {
				return $denied;
			}
		}

		$denied = $this->checkReplace( $destination, $source_is_dir, $overwrite );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$write = $source_is_dir
			? fn (): bool => $this->copyTree( $source, $destination, $tree )
			: fn (): bool => $this->wpfs->copy(
				source: $source,
				destination: $destination,
				overwrite: false,
			);

		if ( ! $this->writeReplacing( $destination, $write ) ) {
			return new WP_Error(
				code: 'copy_failed',
				message: __( 'Failed to copy file or directory.', 'file-explorer' ),
				data: ['status' => 500]
			);
		}

		return $this->buildItemData( $destination );
	}

	/**
	 * Move a file or directory.
	 *
	 * Moving onto the source, into it or onto one of its ancestors is refused (400
	 * `invalid_destination`). An existing destination gives 409 `target_exists` unless
	 * `$overwrite`, which replaces it (same type only: 409 `target_type_mismatch` otherwise);
	 * the old item is only deleted once the move succeeded. A failed move is 500 `move_failed`.
	 *
	 * @param string $source      WP-relative path of the source (file/directory).
	 * @param string $destination WP-relative path (including the new name) of the moved item.
	 * @param bool   $overwrite   Optional. Whether to overwrite the destination if it exists.
	 *                            Default false.
	 *
	 * @return FsItemData|WP_Error Data of the moved item, or WP_Error on failure.
	 */
	public function move(
		string $source,
		string $destination,
		bool $overwrite = false
	): FsItemData|WP_Error
	{
		if ( $source === '' ) {
			return new WP_Error(
				code: 'invalid_source',
				message: __( 'No source provided.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		if ( $destination === '' ) {
			return new WP_Error(
				code: 'invalid_destination',
				message: __( 'No destination provided.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$source = $this->sandbox->resolve( $source );

		if ( $source instanceof WP_Error ) {
			return $source;
		}

		$destination = $this->sandbox->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		$denied = PathPolicy::firstError(
			$this->policy->checkModify( $source, includeContents: true ),
			$this->policy->checkReadInto( $source ),
			$this->policy->checkCreate( $destination ),
		);

		if ( $denied !== null ) {
			return $denied;
		}

		$denied = $this->checkNotNested( $source, $destination );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		if ( ! $this->wpfs->exists( $source ) ) {
			return new WP_Error( 'not_found', __( 'Source does not exist.', 'file-explorer' ), ['status' => 404] );
		}

		$denied = $this->checkReplace( $destination, $this->wpfs->is_dir( $source ), $overwrite );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$moved = $this->writeReplacing(
			$destination,
			fn (): bool => $this->wpfs->move(
				source: $source,
				destination: $destination,
				overwrite: false,
			),
		);

		if ( ! $moved ) {
			return new WP_Error(
				code: 'move_failed',
				message: __( 'Failed to move file or directory.', 'file-explorer' ),
				data: ['status' => 500]
			);
		}

		return $this->buildItemData( $destination );
	}

	/**
	 * Upload a file.
	 *
	 * The file goes to `$destination`, which must be an existing directory (404
	 * `destination_not_found` if it's missing, 400 `not_a_directory` if it's a file; it is never
	 * created), or to the default WordPress upload directory when `$destination` is null.
	 *
	 * Errors: 400 `no_file` / `invalid_file` for a missing or malformed file array; PHP upload
	 * errors are mapped before WordPress runs (413 `file_too_large` for `UPLOAD_ERR_INI_SIZE` /
	 * `UPLOAD_ERR_FORM_SIZE`, 400 for a partial or missing file, 500 for server-side failures);
	 * a `wp_handle_upload()` refusal (file type, empty file...) is 400 `upload_error`, and its
	 * failure to write the file is 500 `upload_error`.
	 *
	 * @see https://developer.wordpress.org/reference/functions/wp_handle_upload/
	 * @see https://developer.wordpress.org/reference/functions/_wp_handle_upload/#parameters
	 *
	 * @param array{
	 *     name: string,
	 *     type: string,
	 *     tmp_name: string,
	 *     size: int,
	 *     error: int
	 * }|null $file The file to upload (one entry of the request's file params), or null if none was sent.
	 * @param string|null $destination WP-relative path of the destination directory,
	 *                                 or null to use the default WordPress upload directory.
	 *
	 * @return WpUploadResultData|WP_Error
	 */
	public function upload( ?array $file, ?string $destination = null ): WpUploadResultData|WP_Error
	{
		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		if ( empty( $file ) ) {
			return new WP_Error(
				code: 'no_file',
				message: __( 'No file uploaded.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$file = self::normalizeUploadedFile( $file );

		if ( $file === null ) {
			return new WP_Error(
				code: 'invalid_file',
				message: __( 'The uploaded file is malformed. Send one file in the "file" field.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$destination = $this->uploadDestination( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		return $this->withUploadDir(
			$destination,
			fn (): WpUploadResultData|WP_Error => $this->handleUpload( $file, $destination ),
		);
	}

	/**
	 * Upload multiple files.
	 *
	 * Takes the request's `files` entry in PHP's multi-file shape (`files[]` fields:
	 * `['name' => [...], 'type' => [...], 'tmp_name' => [...], 'error' => [...], 'size' => [...]]`);
	 * a single file sent as `files` (scalar values) is accepted too. Each file is uploaded like
	 * `upload()`; a failure only fails that file.
	 *
	 * At most `file_explorer_upload_max_files` files (default 50) per request: 413 `too_many_files`.
	 *
	 * @param array<string, mixed> $files       The `files` entry of the request's file params.
	 * @param string|null          $destination WP-relative path of the destination directory,
	 *                                          or null to use the default WordPress upload directory.
	 *
	 * @return array<int, WpUploadResultData|WP_Error>|WP_Error One result per file, in input order
	 *                                                          (same order as `normalizeUploadedFiles()`),
	 *                                                          or WP_Error if the request as a whole is refused.
	 */
	public function uploadMultiple( array $files, ?string $destination = null ): array|WP_Error
	{
		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		if ( empty( $files ) ) {
			return new WP_Error(
				code: 'no_files',
				message: __( 'No files uploaded.', 'file-explorer' ),
				data: ['status' => 400],
			);
		}

		$normalized = self::normalizeUploadedFiles( $files );

		if ( $normalized === null ) {
			return new WP_Error(
				code: 'invalid_files',
				message: __( 'The uploaded files are malformed. Send them as "files[]" fields.', 'file-explorer' ),
				data: ['status' => 400],
			);
		}

		if ( $normalized === [] ) {
			return new WP_Error(
				code: 'no_files',
				message: __( 'No files uploaded.', 'file-explorer' ),
				data: ['status' => 400],
			);
		}

		$max_files = $this->maxUploadFiles();

		if ( count( $normalized ) > $max_files ) {
			return new WP_Error(
				code: 'too_many_files',
				message: sprintf(
					/* translators: %d: number of files */
					__( 'Too many files: at most %d can be uploaded per request.', 'file-explorer' ),
					$max_files,
				),
				data: ['status' => 413],
			);
		}

		$destination = $this->uploadDestination( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		return $this->withUploadDir(
			$destination,
			fn (): array => array_map(
				fn ( array $file ): WpUploadResultData|WP_Error => $this->handleUpload( $file, $destination ),
				$normalized,
			),
		);
	}

	/**
	 * Validate one uploaded file array (a file-params entry for a single file).
	 *
	 * @param array<mixed> $file
	 *
	 * @return array{name: string, type: string, tmp_name: string, error: int, size: int}|null
	 *         Null if a key is missing or has the wrong type (e.g. `file[]` sent to the single route).
	 */
	public static function normalizeUploadedFile( array $file ): ?array
	{
		foreach ( [ 'name', 'tmp_name' ] as $key ) {
			if ( ! isset( $file[ $key ] ) || ! is_string( $file[ $key ] ) ) {
				return null;
			}
		}

		if ( ! isset( $file['error'] ) || ! is_numeric( $file['error'] ) ) {
			return null;
		}

		return [
			'name'     => $file['name'],
			'type'     => isset( $file['type'] ) && is_string( $file['type'] ) ? $file['type'] : '',
			'tmp_name' => $file['tmp_name'],
			'error'    => (int) $file['error'],
			'size'     => isset( $file['size'] ) && is_numeric( $file['size'] ) ? (int) $file['size'] : 0,
		];
	}

	/**
	 * Split PHP's multi-file shape (`files[]`) into single-file arrays.
	 *
	 * @param array<mixed> $files The `files` entry of the request's file params.
	 *
	 * @return list<array{name: string, type: string, tmp_name: string, error: int, size: int}>|null
	 *         In input order, or null if the shape is invalid (missing keys, mismatched lengths,
	 *         nested arrays).
	 */
	public static function normalizeUploadedFiles( array $files ): ?array
	{
		$keys = [ 'name', 'type', 'tmp_name', 'error', 'size' ];

		// A single file sent as `files` instead of `files[]`.
		if ( isset( $files['name'] ) && ! is_array( $files['name'] ) ) {
			$file = self::normalizeUploadedFile( $files );

			return $file === null ? null : [ $file ];
		}

		foreach ( $keys as $key ) {
			if ( ! isset( $files[ $key ] ) || ! is_array( $files[ $key ] ) ) {
				return null;
			}
		}

		$indexes = array_keys( $files['name'] );

		if ( ! array_all( $keys, static fn ( string $key ): bool => array_keys( $files[ $key ] ) === $indexes ) ) {
			return null;
		}

		/** @var list<array{name: string, type: string, tmp_name: string, error: int, size: int}> $normalized */
		$normalized = [];

		foreach ( $indexes as $i ) {
			$file = [];

			foreach ( $keys as $key ) {
				$file[ $key ] = $files[ $key ][ $i ];
			}

			$file = self::normalizeUploadedFile( $file );

			if ( $file === null ) {
				return null;
			}

			$normalized[] = $file;
		}

		return $normalized;
	}

	/**
	 * Maximum number of files per batch upload, filterable with `file_explorer_upload_max_files`.
	 */
	private function maxUploadFiles(): int
	{
		/**
		 * Filters the maximum number of files accepted by one batch upload request.
		 *
		 * @param int $max_files Default 50.
		 */
		$max_files = apply_filters( 'file_explorer_upload_max_files', 50 );

		return is_numeric( $max_files ) && (int) $max_files > 0 ? (int) $max_files : 50;
	}

	/**
	 * Resolve and check an upload destination directory.
	 *
	 * @param string|null $destination WP-relative path, or null for the default upload directory.
	 *
	 * @return string|null|WP_Error Resolved absolute directory, null for the default one, or WP_Error
	 *                              (sandbox errors, 404 `destination_not_found`, 400 `not_a_directory`).
	 */
	private function uploadDestination( ?string $destination ): string|null|WP_Error
	{
		if ( $destination === null ) {
			return null;
		}

		$destination = $this->sandbox->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		if ( ! $this->wpfs->exists( $destination ) ) {
			return new WP_Error(
				code: 'destination_not_found',
				message: __( 'The destination directory does not exist.', 'file-explorer' ),
				data: ['status' => 404]
			);
		}

		if ( ! $this->wpfs->is_dir( $destination ) ) {
			return new WP_Error(
				code: 'not_a_directory',
				message: __( 'The destination is not a directory.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		return $destination;
	}

	/**
	 * Run `$upload` with the `upload_dir` filter pointing at `$destination` (when given); the
	 * filter is always removed afterwards, even if `$upload` throws.
	 *
	 * @template T
	 *
	 * @param string|null   $destination Resolved absolute directory, or null for the default one.
	 * @param callable(): T $upload
	 *
	 * @return T
	 */
	private function withUploadDir( ?string $destination, callable $upload ): mixed
	{
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( $destination === null ) {
			return $upload();
		}

		$this->uploadDir = $destination;
		add_filter( 'upload_dir', [ $this, 'customUploadDir' ] );

		try {
			return $upload();
		} finally {
			remove_filter( 'upload_dir', [ $this, 'customUploadDir' ] );
			$this->uploadDir = null;
		}
	}

	/**
	 * Upload one file (shared by `upload()` and `uploadMultiple()`); the `upload_dir` filter is
	 * already in place.
	 *
	 * Mime types: `wp_handle_upload()` with `test_form => false` still runs `test_type`, so the
	 * WordPress mime allow-list applies, except for users with `unfiltered_upload`, who bypass it.
	 * That's why `PathPolicy`'s blocked extensions are checked both before (`checkUploadName()`)
	 * and after the upload, on the final file name (`checkUploadedFile()`).
	 *
	 * @param array{name: string, type: string, tmp_name: string, error: int, size: int} $file
	 * @param string|null $destination Resolved absolute directory, or null for the default one.
	 */
	private function handleUpload( array $file, ?string $destination ): WpUploadResultData|WP_Error
	{
		$php_error = $this->phpUploadError( $file['error'] );

		if ( $php_error instanceof WP_Error ) {
			return $php_error;
		}

		$denied = $this->checkUploadName( $file['name'], $destination );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		/**
		 * @var array{
		 *     file: string,
		 *     url: string,
		 *     type: string
		 * }|array{
		 *     error: string
		 * } $result
		 */
		$result = wp_handle_upload( $file, ['test_form' => false] );

		if ( isset( $result['error'] ) ) {
			$message = (string) $result['error'];

			return new WP_Error(
				code: 'upload_error',
				message: $this->sandbox->scrubPaths( $message ),
				data: ['status' => $this->isServerUploadError( $message ) ? 500 : 400]
			);
		}

		$denied = $this->checkUploadedFile( $result['file'] );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		return WpUploadResultData::fromArray( $result );
	}

	/**
	 * Map a PHP upload error code (the file array's `error`) to a WP_Error with a fitting status.
	 *
	 * WordPress checks it too, but only with generic messages and no status, so it's done here first.
	 */
	private function phpUploadError( int $code ): ?WP_Error
	{
		[ $error_code, $message, $status ] = match ( $code ) {
			UPLOAD_ERR_OK         => [ null, '', 0 ],
			UPLOAD_ERR_INI_SIZE,
			UPLOAD_ERR_FORM_SIZE  => [ 'file_too_large', __( 'The uploaded file exceeds the maximum upload size.', 'file-explorer' ), 413 ],
			UPLOAD_ERR_PARTIAL    => [ 'upload_partial', __( 'The file was only partially uploaded.', 'file-explorer' ), 400 ],
			UPLOAD_ERR_NO_FILE    => [ 'no_file', __( 'No file uploaded.', 'file-explorer' ), 400 ],
			UPLOAD_ERR_NO_TMP_DIR => [ 'upload_error', __( 'The server has no temporary folder for uploads.', 'file-explorer' ), 500 ],
			UPLOAD_ERR_CANT_WRITE => [ 'upload_error', __( 'The server failed to write the file to disk.', 'file-explorer' ), 500 ],
			UPLOAD_ERR_EXTENSION  => [ 'upload_error', __( 'A PHP extension stopped the upload.', 'file-explorer' ), 500 ],
			default               => [ 'upload_error', __( 'Unknown upload error.', 'file-explorer' ), 400 ],
		};

		return $error_code === null ? null : new WP_Error( $error_code, $message, ['status' => $status] );
	}

	/**
	 * Whether a `wp_handle_upload()` error is the server's fault (it couldn't create the
	 * directory or move the file) rather than a refusal of the file.
	 *
	 * `wp_handle_upload()` returns only a (translated) message, so this matches the core strings;
	 * in English and in the current language; any other message (type not allowed, empty file,
	 * size...) is treated as a client error.
	 */
	private function isServerUploadError( string $message ): bool
	{
		// WordPress core's own strings (hence no text domain), up to the path they contain.
		$translated = array_map(
			static fn ( string $format ): string => trim( explode( '%', $format, 2 )[0] ),
			[
				__( 'The uploaded file could not be moved to %s.' ),
				__( 'Unable to create directory %s. Is its parent directory writable by the server?' ),
			],
		);

		return array_any(
			[ 'could not be moved', 'Unable to create directory', 'Could not write file', 'could not be written', ...$translated ],
			static fn ( string $needle ): bool => $needle !== '' && stripos( $message, $needle ) !== false,
		);
	}

	/**
	 * Policy check of an upload before it's written: its file name and its target path.
	 *
	 * @param string      $name        Client file name.
	 * @param string|null $destination Resolved destination directory, or null for the default one.
	 */
	private function checkUploadName( string $name, ?string $destination ): true|WP_Error
	{
		$name = sanitize_file_name( $name );

		$extension = $this->policy->blockedExtension( $name );

		if ( $extension !== null ) {
			return PathPolicy::blockedError( $name, $extension );
		}

		if ( $destination !== null && $name !== '' ) {
			return $this->policy->checkCreate( "$destination/$name" );
		}

		return true;
	}

	/**
	 * Policy check of the file `wp_handle_upload()` actually wrote (it may have renamed it);
	 * removes the file if it's refused.
	 *
	 * @param string $path Absolute path of the uploaded file.
	 */
	private function checkUploadedFile( string $path ): true|WP_Error
	{
		$path    = wp_normalize_path( $path );
		$allowed = $this->sandbox->fsPathToWpPath( $path ) === null
			? true // Outside the root (e.g. an uploads dir on another mount): only the name matters.
			: $this->policy->checkCreate( $path );

		if ( $allowed === true ) {
			$extension = $this->policy->blockedExtension( basename( $path ) );
			$allowed   = $extension === null ? true : PathPolicy::blockedError( basename( $path ), $extension );
		}

		if ( $allowed instanceof WP_Error && $this->wpfs->is_file( $path ) ) {
			$this->wpfs->delete( $path );
		}

		return $allowed;
	}

	/**
	 * Custom upload directory callback (`upload_dir` filter, attached by `withUploadDir()`).
	 *
	 * `subdir` is empty, so no year/month folder is added. The URL comes from `pathToUrl()`,
	 * i.e. `site_url()` plus the WP-relative path, which is right for WordPress in a
	 * subdirectory too (`site_url()` points at `ABSPATH`).
	 *
	 * @param array{
	 *   path: string,
	 *   url: string,
	 *   subdir: string,
	 *   basedir: string,
	 *   baseurl: string,
	 *   error: string|false
	 * } $uploads The uploads directory data.
	 *
	 * @return array<string, mixed>
	 */
	public function customUploadDir( array $uploads ): array
	{
		if ( $this->uploadDir === null || $this->uploadDir === '' ) {
			return $uploads;
		}

		$upload_dir_url = $this->sandbox->pathToUrl( $this->uploadDir );

		if ( ! $upload_dir_url ) {
			// Never fall back to the default directory: make wp_handle_upload() fail instead.
			return [ 'error' => 'The destination directory has no URL.' ] + $uploads;
		}

		return [
			'path'    => $this->uploadDir,
			'url'     => $upload_dir_url,
			'subdir'  => '',
			'basedir' => $this->uploadDir,
			'baseurl' => $upload_dir_url,
			'error'   => false
		];
	}

	/**
	 * Create a zip archive from a list of paths. See `ArchiveCreator::create()` for the rules.
	 *
	 * @param mixed[] $paths       List of WP-relative file and directory paths to archive.
	 * @param string  $destination WP-relative path of the destination zip file.
	 */
	public function archive( array $paths, string $destination ): ArchiveResultData|WP_Error
	{
		return ( new ArchiveCreator( $this->wpfs, $this->sandbox, $this->policy, $this->scanner, $this->zipFactory ) )->create( $paths, $destination );
	}

	/**
	 * Extract a zip archive to a directory. See `ArchiveExtractor::extract()` for the rules.
	 *
	 * @param string $zipPath     WP-relative path of the zip file.
	 * @param string $destination WP-relative path of the destination directory (created if missing).
	 * @param bool   $overwrite   Optional. Whether to overwrite existing files. Default false.
	 */
	public function extractArchive( string $zipPath, string $destination, bool $overwrite = false ): ExtractResultData|WP_Error
	{
		return ( new ArchiveExtractor( $this->wpfs, $this->sandbox, $this->policy ) )->extract( $zipPath, $destination, $overwrite );
	}

	/**
	 * Read a whole text file. See `FileReader::readText()` for the rules.
	 *
	 * @param string $path WP-relative path of the file.
	 */
	public function readText( string $path ): FileContentData|WP_Error
	{
		return ( new FileReader( $this->wpfs, $this->sandbox, $this->policy, new WpConfigEditing( $this->sandbox ) ) )->readText( $path );
	}

	/**
	 * Check that a file may be downloaded. See `FileReader::download()` for the rules.
	 *
	 * @param string $path WP-relative path of the file.
	 */
	public function download( string $path ): DownloadData|WP_Error
	{
		return ( new FileReader( $this->wpfs, $this->sandbox, $this->policy, new WpConfigEditing( $this->sandbox ) ) )->download( $path );
	}

	/**
	 * Create a directory. See `FileWriter::createDirectory()` for the rules.
	 *
	 * @param string $path WP-relative path of the new directory.
	 */
	public function createDirectory( string $path ): FsItemData|WP_Error
	{
		return $this->describeWritten( $this->fileWriter()->createDirectory( $path ) );
	}

	/**
	 * Create a text file. See `FileWriter::createText()` for the rules.
	 *
	 * @param string $path    WP-relative path of the new file.
	 * @param string $content Contents, possibly empty.
	 */
	public function createText( string $path, string $content = '' ): FsItemData|WP_Error
	{
		return $this->describeWritten( $this->fileWriter()->createText( $path, $content ) );
	}

	/**
	 * Replace the contents of a text file. See `FileWriter::saveText()` for the rules.
	 *
	 * @param string   $path        WP-relative path of the file.
	 * @param string   $content     New contents, possibly empty.
	 * @param int|null $lastModUnix Only save if the file was last modified at this time.
	 */
	public function saveText( string $path, string $content, ?int $lastModUnix = null ): FsItemData|WP_Error
	{
		return $this->describeWritten( $this->fileWriter()->saveText( $path, $content, $lastModUnix ) );
	}

	private function fileWriter(): FileWriter
	{
		return new FileWriter( $this->wpfs, $this->sandbox, $this->policy, new WpConfigEditing( $this->sandbox ) );
	}

	/**
	 * @param string|WP_Error $written Absolute path of an item that was just written, or why it wasn't.
	 */
	private function describeWritten( string|WP_Error $written ): FsItemData|WP_Error
	{
		return $written instanceof WP_Error ? $written : $this->buildItemData( $written );
	}

	/**
	 * Policy check for copying a source tree to `$destinationDir`: no file with a blocked type
	 * and nothing that would land on a protected path.
	 *
	 * @param string                     $destinationDir Resolved absolute destination directory.
	 * @param array<string, 'd'|'f'|'l'> $tree           `TreeScanner::scan()` of the source directory.
	 */
	private function checkTreeCreate( string $destinationDir, array $tree ): true|WP_Error
	{
		foreach ( $tree as $rel => $type ) {
			$target = "$destinationDir/$rel";
			$result = $type === 'd' ? $this->policy->checkModify( $target ) : $this->policy->checkCreate( $target );

			if ( $result instanceof WP_Error ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * Refuse copying or moving an item onto itself, into itself (`/a` → `/a/sub`, which would
	 * recurse forever for a copy) or onto one of its ancestors (which `overwrite` would delete).
	 *
	 * Compares the resolved paths and, for existing items, their canonical forms.
	 *
	 * @return true|WP_Error 400 `invalid_destination`.
	 */
	private function checkNotNested( string $source, string $destination ): true|WP_Error
	{
		$forms = static function ( string $path ): array {
			$real = file_exists( $path ) ? realpath( $path ) : false;

			return $real === false ? [ $path ] : [ $path, rtrim( wp_normalize_path( $real ), '/' ) ];
		};

		foreach ( $forms( $source ) as $from ) {
			foreach ( $forms( $destination ) as $to ) {
				if ( $this->sandbox->isInside( $to, $from ) || $this->sandbox->isInside( $from, $to ) ) {
					return new WP_Error(
						code: 'invalid_destination',
						message: __( 'The destination cannot be the source, be inside it, or contain it.', 'file-explorer' ),
						data: ['status' => 400]
					);
				}
			}
		}

		return true;
	}

	/**
	 * Checks before writing to `$destination` with copy or move.
	 *
	 * If it exists: 409 `target_exists` without `$overwrite`; 403 without the delete capability; 409 `target_type_mismatch` if a
	 * file would replace a directory or the other way round; and, since it will be deleted,
	 * the same protected-path checks as `delete()` (403).
	 *
	 * @param string $destination Resolved absolute destination.
	 * @param bool   $sourceIsDir Whether the source is a directory.
	 * @param bool   $overwrite   Whether an existing destination may be replaced.
	 */
	private function checkReplace( string $destination, bool $sourceIsDir, bool $overwrite ): true|WP_Error
	{
		if ( ! $this->wpfs->exists( $destination ) && ! is_link( $destination ) ) {
			return true;
		}

		if ( ! $overwrite ) {
			return new WP_Error(
				code: 'target_exists',
				message: __( 'File or directory already exists at destination.', 'file-explorer' ),
				data: ['status' => 409]
			);
		}

		// Replacing destroys the old item, so it needs the delete capability too.
		$denied = Capabilities::check( Capabilities::DELETE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$destination_is_dir = ! is_link( $destination ) && $this->wpfs->is_dir( $destination );

		if ( $destination_is_dir !== $sourceIsDir ) {
			return new WP_Error(
				code: 'target_type_mismatch',
				message: $sourceIsDir
					? __( 'A file exists at the destination; a directory cannot replace it.', 'file-explorer' )
					: __( 'A directory exists at the destination; a file cannot replace it.', 'file-explorer' ),
				data: ['status' => 409]
			);
		}

		$denied = $this->policy->checkModify( $destination, includeContents: true );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		return $destination_is_dir ? $this->checkTreeModify( $destination ) : true;
	}

	/**
	 * Run `$write` to create `$destination`, replacing what's there (already allowed by
	 * `checkReplace()`).
	 *
	 * An existing destination is first moved aside to a hidden sibling, and only deleted once
	 * `$write` succeeds; if it fails, the partial result is removed and the original put back.
	 * Without an existing destination, a partial result of a failed `$write` is removed.
	 *
	 * @param string          $destination Resolved absolute destination.
	 * @param callable(): bool $write      Creates `$destination`; returns whether it succeeded.
	 */
	private function writeReplacing( string $destination, callable $write ): bool
	{
		if ( ! $this->wpfs->exists( $destination ) && ! is_link( $destination ) ) {
			if ( $write() ) {
				return true;
			}

			// The failed write may have left something behind: don't trust cached stat results.
			clearstatcache();

			if ( $this->wpfs->exists( $destination ) || is_link( $destination ) ) {
				$this->deleteTree( $destination );
			}

			return false;
		}

		$backup = wp_normalize_path( dirname( $destination ) ) . '/.' . basename( $destination ) . '.fe-replaced-' . bin2hex( random_bytes( 6 ) );

		if ( ! $this->wpfs->move( $destination, $backup, false ) ) {
			return false;
		}

		if ( $write() ) {
			$this->deleteTree( $backup );

			return true;
		}

		if ( $this->wpfs->exists( $destination ) || is_link( $destination ) ) {
			$this->deleteTree( $destination );
		}

		$this->wpfs->move( $backup, $destination, false );

		return false;
	}

	/**
	 * Copy a directory tree (from `TreeScanner::scan()`, without symlinks) to a new directory.
	 *
	 * Directories get `FS_CHMOD_DIR` and files `FS_CHMOD_FILE`, like WP core's `copy_dir()`.
	 *
	 * @param string                     $source      Resolved absolute source directory.
	 * @param string                     $destination Resolved absolute destination (must not exist).
	 * @param array<string, 'd'|'f'|'l'> $tree        `TreeScanner::scan( $source )`.
	 *
	 * @return bool Whether everything was copied (a partial copy is left for the caller to remove).
	 */
	private function copyTree( string $source, string $destination, array $tree ): bool
	{
		if ( ! $this->wpfs->mkdir( $destination, FS_CHMOD_DIR ) ) {
			return false;
		}

		foreach ( $tree as $rel => $type ) {
			$from = "$source/$rel";
			$to   = "$destination/$rel";

			// A symlink may have appeared since the scan; never follow one.
			if ( $type === 'l' || is_link( $from ) ) {
				return false;
			}

			$ok = $type === 'd'
				? $this->wpfs->mkdir( $to, FS_CHMOD_DIR )
				: $this->wpfs->copy( $from, $to, false, FS_CHMOD_FILE );

			if ( ! $ok ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Delete a file, a symlink or a directory with everything inside it, without following symlinks.
	 *
	 * Unlike `WP_Filesystem_Direct::delete( recursive: true )`, which descends into a symlink to a
	 * directory and deletes the files it points to.
	 *
	 * @param string $path Resolved absolute path.
	 *
	 * @return bool Whether everything was deleted.
	 */
	private function deleteTree( string $path ): bool
	{
		if ( is_link( $path ) ) {
			return $this->deleteLink( $path );
		}

		if ( ! $this->wpfs->is_dir( $path ) ) {
			return $this->wpfs->delete( $path, false, 'f' );
		}

		$tree = $this->scanner->scan( $path );

		if ( $tree === null ) {
			return false;
		}

		$ok = true;

		// Children first.
		foreach ( array_reverse( $tree, true ) as $rel => $type ) {
			$item = "$path/$rel";

			$ok = match ( $type ) {
				'l'     => $this->deleteLink( $item ),
				'd'     => $this->wpfs->delete( $item, false, 'd' ),
				default => $this->wpfs->delete( $item, false, 'f' ),
			} && $ok;
		}

		return $this->wpfs->delete( $path, false, 'd' ) && $ok;
	}

	/**
	 * Remove a symlink itself (never its target).
	 *
	 * `unlink()` removes file symlinks everywhere and directory symlinks on *nix; Windows needs
	 * `rmdir()` for directory symlinks and junctions.
	 */
	private function deleteLink( string $path ): bool
	{
		return @unlink( $path ) || @rmdir( $path );
	}

	/**
	 * Change the permissions of a file or directory.
	 *
	 * Modes are strings of three octal digits with an optional leading `0` (`'755'`, `'0644'`).
	 * Anything else, including setuid/setgid/sticky bits (`'4755'`), is refused with 400
	 * `invalid_permission` (the message echoes the input).
	 *
	 * - Not recursive, or recursive on a file: the item gets `$mode` (falling back to `$dirMode`
	 *   or `$fileMode` for its type); 400 `mode_required` if none applies.
	 * - Recursive on a directory: the directory and every directory inside it get `$dirMode`
	 *   (default `$mode`, then `FS_CHMOD_DIR`), every file gets `$fileMode` (default
	 *   `FS_CHMOD_FILE`; never `$mode`, which would make files executable). Symlinks are skipped,
	 *   never followed. Nothing is changed if any item in the tree is protected (403).
	 *
	 * Safety floor: unless `$force` is true, a mode that removes the owner's read permission from
	 * a file (`0400`), or the owner's read or execute permission from a directory (`0500`), is
	 * refused with 400 `unsafe_permission`, because it can lock the site (and PHP) out.
	 *
	 * @param string      $path      WP-relative path of the file or directory.
	 * @param string|null $mode      Optional. Mode of the item itself. Default null.
	 * @param bool        $recursive Optional. Whether to apply to everything inside a directory. Default false.
	 * @param string|null $fileMode  Optional. Mode of files when recursive. Default null.
	 * @param string|null $dirMode   Optional. Mode of directories when recursive. Default null.
	 * @param bool        $force     Optional. Whether to skip the safety floor. Default false.
	 *
	 * @return FsItemData|WP_Error The item as read back from the filesystem, or WP_Error.
	 *                             A recursive run that fails on some items returns 500
	 *                             `chmod_failed` with `data['failed']` (WP-relative paths);
	 *                             the items that were changed stay changed.
	 */
	public function chmod(
		string $path,
		?string $mode = null,
		bool $recursive = false,
		?string $fileMode = null,
		?string $dirMode = null,
		bool $force = false,
	): FsItemData|WP_Error
	{
		if ( $path === '' ) {
			return new WP_Error(
				code: 'invalid_path',
				message: __( 'No path provided.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		/** @var array<string, int|null> $modes */
		$modes = [];

		foreach ( [ 'mode' => $mode, 'file_mode' => $fileMode, 'dir_mode' => $dirMode ] as $param => $raw ) {
			$parsed = $raw === null ? null : $this->parseMode( $raw, $param );

			if ( $parsed instanceof WP_Error ) {
				return $parsed;
			}

			$modes[ $param ] = $parsed;
		}

		$denied = Capabilities::check( Capabilities::CHMOD );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$path = $this->sandbox->resolve( $path );

		if ( $path instanceof WP_Error ) {
			return $path;
		}

		$denied = $this->policy->checkModify( $path, includeContents: $recursive );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		if ( ! $this->wpfs->exists( $path ) ) {
			return new WP_Error(
				code: 'not_found',
				message: __( 'Path does not exist.', 'file-explorer' ),
				data: ['status' => 404]
			);
		}

		$is_dir = $this->wpfs->is_dir( $path );

		if ( ! $recursive || ! $is_dir ) {
			$item_mode = $modes['mode'] ?? ( $is_dir ? $modes['dir_mode'] : $modes['file_mode'] );

			if ( $item_mode === null ) {
				return new WP_Error(
					code: 'mode_required',
					message: __( 'No permission mode provided.', 'file-explorer' ),
					data: ['status' => 400]
				);
			}

			$unsafe = $force ? null : $this->unsafeModeError( $item_mode, $is_dir );

			if ( $unsafe !== null ) {
				return $unsafe;
			}

			if ( ! $this->wpfs->chmod( $path, $item_mode, false ) ) {
				return new WP_Error(
					code: 'chmod_failed',
					message: sprintf(
						/* translators: %s: permission mode, e.g. 0755 */
						__( 'Failed to change permissions to %s.', 'file-explorer' ),
						sprintf( '%04o', $item_mode ),
					),
					data: ['status' => 500]
				);
			}

			return $this->buildItemData( $path );
		}

		$dir_mode  = $modes['dir_mode'] ?? $modes['mode'] ?? FS_CHMOD_DIR;
		$file_mode = $modes['file_mode'] ?? FS_CHMOD_FILE;

		$unsafe = $force ? null : ( $this->unsafeModeError( $dir_mode, true ) ?? $this->unsafeModeError( $file_mode, false ) );

		if ( $unsafe !== null ) {
			return $unsafe;
		}

		$tree   = $this->scanForChange( $path, 'chmod_failed' );
		$denied = $tree instanceof WP_Error ? $tree : $this->checkTreeModify( $path, $tree );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		/** @var string[] $failed */
		$failed = [];

		// Children first, so a directory keeps its current permissions while it's walked.
		foreach ( array_reverse( $tree, true ) as $rel => $type ) {
			if ( $type === 'l' ) {
				continue; // chmod() follows symlinks: never change what a link points to.
			}

			$item = "$path/$rel";

			if ( ! $this->wpfs->chmod( $item, $type === 'd' ? $dir_mode : $file_mode, false ) ) {
				$failed[] = (string) $this->sandbox->fsPathToWpPath( $item );
			}
		}

		if ( ! $this->wpfs->chmod( $path, $dir_mode, false ) ) {
			$failed[] = (string) $this->sandbox->fsPathToWpPath( $path );
		}

		if ( $failed !== [] ) {
			return new WP_Error(
				code: 'chmod_failed',
				message: sprintf(
					/* translators: 1: number of items, 2: list of paths */
					__( 'Failed to change permissions of %1$d item(s): %2$s.', 'file-explorer' ),
					count( $failed ),
					MessageFormat::names( $failed ),
				),
				data: ['status' => 500, 'failed' => $failed]
			);
		}

		return $this->buildItemData( $path );
	}

	/**
	 * Parse a client permission mode: three octal digits with an optional leading `0`.
	 *
	 * @param string $raw   The mode as sent.
	 * @param string $param Param name, for the error message.
	 *
	 * @return int|WP_Error The mode (`0..0777`), or 400 `invalid_permission` echoing `$raw`.
	 */
	private function parseMode( string $raw, string $param ): int|WP_Error
	{
		if ( preg_match( '/^0?[0-7]{3}$/D', $raw ) !== 1 ) {
			return new WP_Error(
				code: 'invalid_permission',
				message: sprintf(
					/* translators: 1: parameter name, 2: value sent */
					__( 'Invalid permission value for %1$s: "%2$s". Use three octal digits with an optional leading 0 (e.g. "755" or "0644"). Setuid, setgid and sticky bits are not allowed.', 'file-explorer' ),
					$param,
					$raw,
				),
				data: ['status' => 400]
			);
		}

		return (int) octdec( $raw );
	}

	/**
	 * The safety floor of `chmod()`: files keep owner read, directories owner read and execute.
	 *
	 * @return WP_Error|null 400 `unsafe_permission`, or null if `$mode` is fine.
	 */
	private function unsafeModeError( int $mode, bool $isDir ): ?WP_Error
	{
		$required = $isDir ? 0o500 : 0o400;

		if ( ( $mode & $required ) === $required ) {
			return null;
		}

		return new WP_Error(
			code: 'unsafe_permission',
			message: sprintf(
				$isDir
					/* translators: %s: permission mode, e.g. 0755 */
					? __( '%s would remove the owner\'s read or execute permission from directories, which can lock the site out. Send force=true to apply it anyway.', 'file-explorer' )
					/* translators: %s: permission mode, e.g. 0644 */
					: __( '%s would remove the owner\'s read permission from files, which can lock the site out. Send force=true to apply it anyway.', 'file-explorer' ),
				sprintf( '%04o', $mode ),
			),
			data: ['status' => 400]
		);
	}

	/**
	 * Response data of an item, read from the filesystem (never from what was requested).
	 *
	 * `size` is only reported for files (null for directories).
	 *
	 * @param string      $absPath Resolved absolute path of an existing item.
	 * @param string|null $mime    Optional. Mime type to report, when known. Default null.
	 */
	private function buildItemData( string $absPath, ?string $mime = null ): FsItemData
	{
		$absPath = wp_normalize_path( $absPath );

		clearstatcache( true, $absPath );

		$is_dir      = $this->wpfs->is_dir( $absPath );
		$file_permsn = @fileperms( $absPath );
		$file_size   = $is_dir ? false : @filesize( $absPath );
		$lastmodunix = @filemtime( $absPath );

		return new FsItemData(
			name: basename( $absPath ),
			wppath: $this->sandbox->fsPathToWpPath( $absPath ),
			permsn: $file_permsn === false ? '' : substr( sprintf( '%o', $file_permsn ), -4 ),
			size: $file_size === false ? null : $file_size,
			lastmodunix: $lastmodunix === false ? null : $lastmodunix,
			type: $is_dir ? 'd' : 'f',
			mime: $mime === '' ? null : $mime,
		);
	}

	/**
	 * Response data of an uploaded file or a created archive, without its absolute path
	 * (`wppath` is WP-relative, or null if the file is outside the root).
	 *
	 * @param WpUploadResultData $result Result of `upload()` / `uploadMultiple()` / `archive()`.
	 */
	public function resultItemData( WpUploadResultData $result ): FsItemData
	{
		return $this->buildItemData( $result->file, $result->type );
	}

	/**
	 * Scan a directory that a recursive operation (copy, delete, chmod, overwrite) will process.
	 *
	 * @param string $dir       Resolved absolute directory.
	 * @param string $errorCode Error code to use if the directory can't be listed.
	 *
	 * @return array<string, 'd'|'f'|'l'>|WP_Error `TreeScanner::scan()` result; 500 `$errorCode`; or
	 *                                             413 `too_many_items` above the limit.
	 */
	private function scanForChange( string $dir, string $errorCode ): array|WP_Error
	{
		/**
		 * Filters the maximum number of items (files, directories and symlinks, all levels) that one
		 * recursive copy, delete, chmod or overwrite may process. Checked before anything changes.
		 *
		 * @param int $max_items Default 50000.
		 */
		$max_items = apply_filters( 'file_explorer_max_tree_items', 50000 );
		$max_items = is_numeric( $max_items ) && (int) $max_items > 0 ? (int) $max_items : 50000;

		$tree = $this->scanner->scan( $dir, $max_items );

		if ( $tree === null ) {
			return new WP_Error(
				code: $errorCode,
				message: __( 'Failed to list the directory.', 'file-explorer' ),
				data: ['status' => 500]
			);
		}

		if ( count( $tree ) > $max_items ) {
			return new WP_Error(
				code: 'too_many_items',
				message: sprintf(
					/* translators: %d: number of items */
					__( 'The directory has more than %d items. Process its subdirectories separately.', 'file-explorer' ),
					$max_items,
				),
				data: ['status' => 413]
			);
		}

		return $tree;
	}

	/**
	 * Policy check for changing every item under a directory (recursive chmod, delete, overwrite):
	 * catches protected names anywhere in the tree (e.g. `.htaccess`), which
	 * `PathPolicy::checkModify( includeContents: true )` doesn't scan for.
	 *
	 * @param string                          $dir  Resolved absolute directory.
	 * @param array<string, 'd'|'f'|'l'>|null $tree Optional. `TreeScanner::scan( $dir )`, if already done.
	 *
	 * @return true|WP_Error 403 `protected_path` (or a `scanForChange()` error).
	 */
	private function checkTreeModify( string $dir, ?array $tree = null ): true|WP_Error
	{
		$tree ??= $this->scanForChange( $dir, 'list_failed' );

		if ( $tree instanceof WP_Error ) {
			return $tree;
		}

		foreach ( $tree as $rel => $_ ) {
			$denied = $this->policy->checkModify( "$dir/$rel" );

			if ( $denied instanceof WP_Error ) {
				return $denied;
			}
		}

		return true;
	}

	/**
	 * Resolve a WP-relative path inside the sandbox. See `PathSandbox::resolve()` for the rules.
	 *
	 * @param string $wpPath Path relative to the sandbox root, e.g. `/wp-content/uploads/a.txt`.
	 *
	 * @return string|WP_Error Absolute normalized path, or WP_Error (400 invalid, 403 outside).
	 */
	public function resolve( string $wpPath ): string|WP_Error
	{
		return $this->sandbox->resolve( $wpPath );
	}

	/**
	 * WP-relative form of an absolute path, or null if it's outside the root.
	 * See `PathSandbox::fsPathToWpPath()`.
	 */
	public function fsPathToWpPath( string $fsPath ): ?string
	{
		return $this->sandbox->fsPathToWpPath( $fsPath );
	}
}
