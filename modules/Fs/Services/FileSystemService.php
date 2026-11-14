<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use Usefulteam\FileExplorer\Config;
use Usefulteam\FileExplorer\Modules\Fs\Dto\ArchiveResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\DirListResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpDirListItemData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\ExtractResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpUploadResultData;
use WP_Error;
use WP_Filesystem_Base;
use ZipArchive;

/**
 * Filesystem operations sandboxed to the WordPress root (`ABSPATH` by default).
 *
 * Every public method takes **WP-relative** paths (e.g. `/wp-content/uploads/a.txt`; the leading
 * slash is optional and `''` or `/` means the root) and turns them into absolute paths with
 * `resolve()`, which is the only place the sandbox is enforced. See `resolve()` for the rules.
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
 * for its convenience methods (`dirlist`, `copy`, `move`, `mkdir`...); native PHP filesystem calls
 * are deliberate and safe under that assumption. Build the service with `fromWordPress()`, which
 * returns 503 `filesystem_unavailable` when direct access isn't available; the constructor refuses
 * a non-direct `$wpfs`.
 */
final class FileSystemService
{
	/**
	 * Error code returned (503) when the direct filesystem method isn't available.
	 */
	public const FILESYSTEM_UNAVAILABLE = 'filesystem_unavailable';

	private readonly WP_Filesystem_Base $wpfs;

	/**
	 * Normalized base path of the WordPress installation but without the trailing slash.
	 *
	 * Resolved paths are built on this string, so they keep the same form as `ABSPATH`.
	 *
	 * @var string
	 */
	private readonly string $basePath;

	/**
	 * Canonical (`realpath()`ed, normalized, no trailing slash) form of `$basePath`.
	 *
	 * Used for the symlink check, which compares `realpath()` results: if `ABSPATH` itself
	 * contains a symlink or (on Windows) an 8.3 short name, only a canonical root matches.
	 *
	 * @var string
	 */
	private readonly string $realBasePath;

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
			message: 'This plugin requires direct filesystem access (FS_METHOD=direct).',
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

		$this->basePath = rtrim( wp_normalize_path( $basePath ?? ABSPATH ), '/' );

		$real_base_path     = realpath( $this->basePath );
		$this->realBasePath = $real_base_path === false
			? $this->basePath
			: rtrim( wp_normalize_path( $real_base_path ), '/' );

		$this->policy = new PathPolicy( $this->basePath, $this->realBasePath, dirname( Config::pluginFile() ) );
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
	 *                                Default true.
	 * @param bool     $recursive     Optional. Whether to include nested directories down to the
	 *                                maximum depth. Ignored when `$depth` is given. Default false.
	 * @param int|null $depth         Optional. Nesting depth (clamped to `0..max`). Default null.
	 *
	 * @return DirListResultData|WP_Error List of files and directories, or WP_Error on failure.
	 */
	public function list(
		string $path = '/',
		bool $includeHidden = true,
		bool $recursive = false,
		?int $depth = null,
	): DirListResultData|WP_Error
	{
		$denied = Capabilities::check( Capabilities::LIST );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$path = $this->resolve( $path );

		if ( $path instanceof WP_Error ) {
			return $path;
		}

		if ( ! $this->wpfs->is_dir( $path ) ) {
			return new WP_Error(
				code: 'not_a_directory',
				message: 'Provided path is not a directory.',
				data: ['status' => 400]
			);
		}

		$limits = $this->listLimits();
		$depth  = max( 0, min( $depth ?? ( $recursive ? $limits['max_depth'] : 0 ), $limits['max_depth'] ) );

		$listing = $this->walkList( $path, $includeHidden, $depth, $limits['max_entries'] );

		if ( $listing === null ) {
			return new WP_Error(
				code: 'list_failed',
				message: 'Failed to list files in the directory.',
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

			$entries = $this->listLevel( $abs, $includeHidden );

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
	 * One directory level for `walkList()`: `dirlist()` entries, directories first, then by name.
	 *
	 * @return list<array<string, mixed>>|null Null if the directory can't be listed.
	 */
	private function listLevel( string $dir, bool $includeHidden ): ?array
	{
		$list = $this->wpfs->dirlist( $dir, $includeHidden, false );

		if ( ! is_array( $list ) ) {
			return null;
		}

		$entries = [];

		foreach ( $list as $name => $entry ) {
			$entry['name'] = (string) $name;
			$entry['type'] = ( $entry['type'] ?? 'f' ) === 'd' ? 'd' : 'f';
			$entries[]     = $entry;
		}

		usort(
			$entries,
			static fn ( array $a, array $b ): int => [ $a['type'] !== 'd', strtolower( $a['name'] ), $a['name'] ]
				<=> [ $b['type'] !== 'd', strtolower( $b['name'] ), $b['name'] ],
		);

		return $entries;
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
				message: 'Source path not provided',
				data: ['status' => 400]
			);
		}

		if ( $new_name === '' ) {
			return new WP_Error(
				code: 'new_name_required',
				message: 'New name not provided',
				data: ['status' => 400]
			);
		}

		if ( strpbrk( $new_name, '/\\' ) !== false ) {
			return new WP_Error(
				code: 'invalid_name',
				message: 'The new name must not contain "/" or "\\". Use the move route to change directories.',
				data: ['status' => 400]
			);
		}

		$new_name = sanitize_file_name( $new_name );

		if ( $new_name === '' ) {
			return new WP_Error(
				code: 'invalid_name',
				message: 'The new name is not a valid file name.',
				data: ['status' => 400]
			);
		}

		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$source = $this->resolve( $source );

		if ( $source instanceof WP_Error ) {
			return $source;
		}

		if ( $source === $this->basePath ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'The root directory cannot be renamed.',
				data: ['status' => 403]
			);
		}

		$destination = $this->resolve( ( $this->fsPathToWpPath( dirname( $source ) ) ?? '' ) . "/$new_name" );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		$denied = $this->firstError(
			$this->policy->checkModify( $source, includeContents: true ),
			$this->policy->checkCreate( $destination ),
		);

		if ( $denied !== null ) {
			return $denied;
		}

		if ( ! $this->wpfs->exists( $source ) ) {
			return new WP_Error(
				code: 'not_found',
				message: 'Source path not found.',
				data: ['status' => 404]
			);
		}

		if ( $this->wpfs->exists( $destination ) ) {
			return new WP_Error(
				code: 'target_exists',
				message: 'Target path already exists.',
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
				message: 'Failed to rename.',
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
				message: 'No path provided',
				data: ['status' => 400]
			);
		}

		$denied = Capabilities::check( Capabilities::DELETE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$path = $this->resolve( $path );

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
				message: 'File or directory not found.',
				data: ['status' => 404]
			);
		}

		if ( ! is_link( $path ) && $this->wpfs->is_dir( $path ) ) {
			$tree = $this->scanTree( $path );

			if ( $tree === null ) {
				return new WP_Error(
					code: 'delete_failed',
					message: 'Failed to list the directory.',
					data: ['status' => 500],
				);
			}

			if ( $tree !== [] && ! $recursive ) {
				return new WP_Error(
					code: 'directory_not_empty',
					message: 'The directory is not empty. Send recursive=true to delete it with its contents.',
					data: ['status' => 409],
				);
			}

			$denied = $this->checkTreeModify( $path, $tree );

			if ( $denied instanceof WP_Error ) {
				return $denied;
			}
		}

		return $this->deleteTree( $path ) ?: new WP_Error(
			code: 'delete_failed',
			message: 'Failed to delete.',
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
	 * @param string          $source      WP-relative path of the source (file/directory).
	 * @param string          $destination WP-relative path of the copied item.
	 * @param bool            $overwrite   Optional. Whether to overwrite the destination if it exists.
	 *                                     Default false.
	 * @param int|string|null $mode        Optional. Octal permission mode.
	 *                                     Accepts mode like 0755, 755, '0755', '755' (will be converted to octal).
	 *                                     Default null.
	 *
	 * @return FsItemData|WP_Error Data of newly copied item, or WP_Error on failure.
	 */
	public function copy(
		string $source,
		string $destination,
		bool $overwrite = false,
		int|string|null $mode = null,
	): FsItemData|WP_Error
	{
		if ( $source === '' ) {
			return new WP_Error(
				code: 'source_required',
				message: 'No source provided.',
				data: ['status' => 400]
			);
		}

		if ( $destination === '' ) {
			return new WP_Error(
				code: 'destination_required',
				message: 'No destination provided.',
				data: ['status' => 400]
			);
		}

		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$source = $this->resolve( $source );

		if ( $source instanceof WP_Error ) {
			return $source;
		}

		$destination = $this->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		$denied = $this->firstError(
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
				message: 'Source does not exist.',
				data: ['status' => 404]
			);
		}

		$source_is_dir = $this->wpfs->is_dir( $source );

		// Copying a directory creates every file inside it too.
		if ( $source_is_dir ) {
			$tree = $this->scanTree( $source );

			if ( $tree === null ) {
				return new WP_Error(
					code: 'copy_failed',
					message: 'Failed to list the source directory.',
					data: ['status' => 500]
				);
			}

			if ( in_array( 'l', $tree, true ) ) {
				return new WP_Error(
					code: 'contains_symlink',
					message: 'The directory contains symbolic links, which are not copied. Remove them or copy the items one by one.',
					data: ['status' => 422]
				);
			}

			$denied = $this->checkTreeCreate( $destination, $tree );

			if ( $denied instanceof WP_Error ) {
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
				mode: $mode ?? false,
			);

		if ( ! $this->writeReplacing( $destination, $write ) ) {
			return new WP_Error(
				code: 'copy_failed',
				message: 'Failed to copy file or directory.',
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
				message: 'No source provided.',
				data: ['status' => 400]
			);
		}

		if ( $destination === '' ) {
			return new WP_Error(
				code: 'invalid_destination',
				message: 'No destination provided.',
				data: ['status' => 400]
			);
		}

		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$source = $this->resolve( $source );

		if ( $source instanceof WP_Error ) {
			return $source;
		}

		$destination = $this->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		$denied = $this->firstError(
			$this->policy->checkModify( $source, includeContents: true ),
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
			return new WP_Error( 'not_found', 'Source does not exist.', ['status' => 404] );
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
				message: 'Failed to move file or directory.',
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
				message: 'No file uploaded.',
				data: ['status' => 400]
			);
		}

		$file = self::normalizeUploadedFile( $file );

		if ( $file === null ) {
			return new WP_Error(
				code: 'invalid_file',
				message: 'The uploaded file is malformed. Send one file in the "file" field.',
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
				message: 'No files uploaded.',
				data: ['status' => 400],
			);
		}

		$normalized = self::normalizeUploadedFiles( $files );

		if ( $normalized === null ) {
			return new WP_Error(
				code: 'invalid_files',
				message: 'The uploaded files are malformed. Send them as "files[]" fields.',
				data: ['status' => 400],
			);
		}

		if ( $normalized === [] ) {
			return new WP_Error(
				code: 'no_files',
				message: 'No files uploaded.',
				data: ['status' => 400],
			);
		}

		$max_files = $this->maxUploadFiles();

		if ( count( $normalized ) > $max_files ) {
			return new WP_Error(
				code: 'too_many_files',
				message: "Too many files: at most $max_files can be uploaded per request.",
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

		foreach ( $keys as $key ) {
			if ( array_keys( $files[ $key ] ) !== $indexes ) {
				return null;
			}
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

		$destination = $this->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		if ( ! $this->wpfs->exists( $destination ) ) {
			return new WP_Error(
				code: 'destination_not_found',
				message: 'The destination directory does not exist.',
				data: ['status' => 404]
			);
		}

		if ( ! $this->wpfs->is_dir( $destination ) ) {
			return new WP_Error(
				code: 'not_a_directory',
				message: 'The destination is not a directory.',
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
				message: $this->scrubPaths( $message ),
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
			UPLOAD_ERR_FORM_SIZE  => [ 'file_too_large', 'The uploaded file exceeds the maximum upload size.', 413 ],
			UPLOAD_ERR_PARTIAL    => [ 'upload_partial', 'The file was only partially uploaded.', 400 ],
			UPLOAD_ERR_NO_FILE    => [ 'no_file', 'No file uploaded.', 400 ],
			UPLOAD_ERR_NO_TMP_DIR => [ 'upload_error', 'The server has no temporary folder for uploads.', 500 ],
			UPLOAD_ERR_CANT_WRITE => [ 'upload_error', 'The server failed to write the file to disk.', 500 ],
			UPLOAD_ERR_EXTENSION  => [ 'upload_error', 'A PHP extension stopped the upload.', 500 ],
			default               => [ 'upload_error', 'Unknown upload error.', 400 ],
		};

		return $error_code === null ? null : new WP_Error( $error_code, $message, ['status' => $status] );
	}

	/**
	 * Whether a `wp_handle_upload()` error is the server's fault (it couldn't create the
	 * directory or move the file) rather than a refusal of the file.
	 *
	 * `wp_handle_upload()` returns only a (translated) message, so this matches the core strings;
	 * any other message (type not allowed, empty file, size...) is treated as a client error.
	 */
	private function isServerUploadError( string $message ): bool
	{
		foreach ( [ 'could not be moved', 'Unable to create directory', 'Could not write file', 'could not be written' ] as $needle ) {
			if ( stripos( $message, $needle ) !== false ) {
				return true;
			}
		}

		return false;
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
		$allowed = $this->fsPathToWpPath( $path ) === null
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
	 * @return array
	 */
	public function customUploadDir( array $uploads ): array
	{
		if ( $this->uploadDir === null || $this->uploadDir === '' ) {
			return $uploads;
		}

		$upload_dir_url = $this->pathToUrl( $this->uploadDir );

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
	 * Create a zip archive from a list of paths.
	 *
	 * The request fails as a whole, and nothing is written, if:
	 * - any path is not a non-empty string (400 `invalid_paths`), is outside the sandbox (403) or
	 *   may not be read into an archive (403, e.g. `wp-config.php` or the root);
	 * - any path doesn't exist (400 `invalid_paths`, `data['missing']` lists them) or is itself a
	 *   symlink (422 `is_symlink`);
	 * - the destination is protected or has a blocked type (403), doesn't end in `.zip` (400
	 *   `invalid_destination`), its parent directory doesn't exist (404 `destination_not_found`;
	 *   it's never created) or it already exists (409 `archive_exists`);
	 * - the archive would exceed the `file_explorer_archive_limits` filter values (413
	 *   `archive_too_many_entries` / `archive_too_large`).
	 *
	 * Each path is stored under its base name; when two share one, the later ones are renamed
	 * (`readme (2).txt`). Directories are archived with everything inside them except symlinks,
	 * which are never followed (so link loops end and nothing outside the tree gets in), and
	 * except the destination itself. Files are streamed from disk, not loaded into memory.
	 * If writing fails (500 `zip_failed`), the partial archive is removed.
	 *
	 * @param mixed[] $paths       List of WP-relative file and directory paths to archive.
	 * @param string  $destination WP-relative path of the destination zip file.
	 *
	 * @return ArchiveResultData|WP_Error
	 */
	public function archive( array $paths, string $destination ): ArchiveResultData|WP_Error
	{
		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		if ( empty( $paths ) ) {
			return new WP_Error(
				code: 'invalid_paths',
				message: 'No paths provided for archiving.',
				data: ['status' => 400]
			);
		}

		if ( $destination === '' ) {
			return new WP_Error(
				code: 'invalid_destination',
				message: 'No destination provided.',
				data: ['status' => 400]
			);
		}

		$destination = $this->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		/** @var string[] $resolved_paths */
		$resolved_paths = [];

		foreach ( $paths as $path ) {
			if ( ! is_string( $path ) || $path === '' ) {
				return new WP_Error(
					code: 'invalid_paths',
					message: 'Every path to archive must be a non-empty string.',
					data: ['status' => 400]
				);
			}

			$resolved_path = $this->resolve( $path );

			if ( $resolved_path instanceof WP_Error ) {
				return $resolved_path;
			}

			$resolved_paths[] = $resolved_path;
		}

		$denied = $this->firstError(
			$this->policy->checkCreate( $destination ),
			// No copy of wp-config.php (or a directory holding it) in a zip, e.g. under uploads.
			...array_map( $this->policy->checkReadInto( ... ), $resolved_paths ),
		);

		if ( $denied !== null ) {
			return $denied;
		}

		if ( strtolower( pathinfo( $destination, PATHINFO_EXTENSION ) ) !== 'zip' ) {
			return new WP_Error(
				code: 'invalid_destination',
				message: 'The destination must be a ".zip" file.',
				data: ['status' => 400]
			);
		}

		if ( ! $this->wpfs->is_dir( wp_normalize_path( dirname( $destination ) ) ) ) {
			return new WP_Error(
				code: 'destination_not_found',
				message: 'The destination\'s parent directory does not exist.',
				data: ['status' => 404]
			);
		}

		if ( $this->wpfs->exists( $destination ) || is_link( $destination ) ) {
			return new WP_Error(
				code: 'archive_exists',
				message: 'Archive already exists.',
				data: ['status' => 409]
			);
		}

		$plan = $this->planArchive( array_values( array_unique( $resolved_paths ) ), $destination );

		if ( $plan instanceof WP_Error ) {
			return $plan;
		}

		$written = $this->writeArchive( $destination, $plan );

		if ( $written instanceof WP_Error ) {
			return $written;
		}

		return new ArchiveResultData(
			file: $destination,
			url: $this->pathToUrl( $destination ) ?? '',
			type: 'application/zip',
		);
	}

	/**
	 * List every entry of an archive (see `archive()`) and check the limits, without writing anything.
	 *
	 * @param string[] $paths       Resolved absolute paths to archive (no duplicates).
	 * @param string   $destination Resolved absolute path of the zip, skipped while walking.
	 *
	 * @return array<string, string|null>|WP_Error Entry name => absolute file path, or null for a
	 *                                             directory entry (its name ends with `/`).
	 */
	private function planArchive( array $paths, string $destination ): array|WP_Error
	{
		/** @var string[] $missing WP-relative paths that don't exist. */
		$missing = [];

		foreach ( $paths as $path ) {
			if ( is_link( $path ) ) {
				return new WP_Error(
					code: 'is_symlink',
					message: 'Symbolic links cannot be archived: ' . $this->fsPathToWpPath( $path ) . '.',
					data: ['status' => 422]
				);
			}

			if ( ! $this->wpfs->exists( $path ) ) {
				$missing[] = (string) $this->fsPathToWpPath( $path );
			}
		}

		if ( $missing !== [] ) {
			return new WP_Error(
				code: 'invalid_paths',
				message: 'Some paths to archive do not exist: ' . implode( ', ', array_slice( $missing, 0, 10 ) )
					. ( count( $missing ) > 10 ? ', ...' : '' ) . '.',
				data: ['status' => 400, 'missing' => $missing]
			);
		}

		$limits = $this->archiveLimits();

		/** @var array<string, string|null> $entries */
		$entries = [];

		/** @var array<string, true> $top_names Lowercased top-level names already taken. */
		$top_names   = [];
		$total_bytes = 0;

		foreach ( $paths as $path ) {
			$name = $this->uniqueArchiveName( basename( $path ), $top_names );

			if ( ! $this->wpfs->is_dir( $path ) ) {
				$entries[ $name ] = $path;
				$total_bytes     += (int) @filesize( $path );
			} else {
				$tree = $this->scanTree( $path );

				if ( $tree === null ) {
					return new WP_Error(
						code: 'zip_failed',
						message: 'Failed to list a directory to archive: ' . $this->fsPathToWpPath( $path ) . '.',
						data: ['status' => 500]
					);
				}

				$entries[ "$name/" ] = null;

				foreach ( $tree as $rel => $type ) {
					$abs = "$path/$rel";

					// Never follow symlinks (loops, or links out of the tree); never include the zip itself.
					if ( $type === 'l' || $this->isInside( $abs, $destination ) ) {
						continue;
					}

					if ( $type === 'd' ) {
						$entries[ "$name/$rel/" ] = null;
					} else {
						$entries[ "$name/$rel" ] = $abs;
						$total_bytes            += (int) @filesize( $abs );
					}
				}
			}

			if ( count( $entries ) > $limits['max_entries'] ) {
				return new WP_Error(
					code: 'archive_too_many_entries',
					message: "The archive would have more than {$limits['max_entries']} entries.",
					data: ['status' => 413]
				);
			}

			if ( $total_bytes > $limits['max_total_bytes'] ) {
				return new WP_Error(
					code: 'archive_too_large',
					message: "The files to archive exceed {$limits['max_total_bytes']} bytes.",
					data: ['status' => 413]
				);
			}
		}

		return $entries;
	}

	/**
	 * `$name`, or `$name (2)`, `$name (3)`... (before the extension of a file) if already taken.
	 *
	 * @param array<string, true> $taken Lowercased names already used; `$name`'s result is added.
	 */
	private function uniqueArchiveName( string $name, array &$taken ): string
	{
		$candidate = $name;
		$dot       = strrpos( $name, '.' );
		$stem      = $dot === false || $dot === 0 ? $name : substr( $name, 0, $dot );
		$extension = $dot === false || $dot === 0 ? '' : substr( $name, $dot );

		for ( $i = 2; isset( $taken[ strtolower( $candidate ) ] ); $i++ ) {
			$candidate = "$stem ($i)$extension";
		}

		$taken[ strtolower( $candidate ) ] = true;

		return $candidate;
	}

	/**
	 * Write a planned archive to `$destination` (must not exist). Files are added with
	 * `ZipArchive::addFile()`, which streams them from disk when the archive is closed.
	 * A partial archive is removed on failure.
	 *
	 * `ZipArchive` works on local paths (direct filesystem only; see the class docblock).
	 *
	 * @param array<string, string|null> $entries From `planArchive()`.
	 */
	private function writeArchive( string $destination, array $entries ): true|WP_Error
	{
		$failed = new WP_Error(
			code: 'zip_failed',
			message: 'Failed to create ZIP file.',
			data: ['status' => 500]
		);

		$zip    = ( $this->zipFactory )();
		$opened = $zip->open( $destination, ZipArchive::CREATE | ZipArchive::EXCL );

		if ( $opened === ZipArchive::ER_EXISTS ) {
			return new WP_Error(
				code: 'archive_exists',
				message: 'Archive already exists.',
				data: ['status' => 409]
			);
		}

		if ( $opened !== true ) {
			return $failed;
		}

		$ok = true;

		foreach ( $entries as $name => $file ) {
			$name = (string) $name;
			$ok   = $file === null
				? $zip->addEmptyDir( rtrim( $name, '/' ) )
				: $zip->addFile( $file, $name );

			if ( ! $ok ) {
				break;
			}
		}

		if ( ! $ok ) {
			$zip->unchangeAll();
		}

		// close() is where the archive is actually written; it can fail (disk full, permissions...).
		$closed = @$zip->close();

		if ( $ok && $closed ) {
			return true;
		}

		clearstatcache( true, $destination );

		if ( is_file( $destination ) ) {
			@unlink( $destination );
		}

		return $failed;
	}

	/**
	 * Archive creation limits, filterable with `file_explorer_archive_limits`.
	 *
	 * @return array{max_entries: int, max_total_bytes: int}
	 */
	private function archiveLimits(): array
	{
		$defaults = [
			'max_entries'     => 10000,
			'max_total_bytes' => 512 * 1024 * 1024,
		];

		/**
		 * Filters the limits applied before creating an archive (checked before anything is written).
		 *
		 * @param array{max_entries: int, max_total_bytes: int} $limits Max entry count (files and
		 *                                                              directories) and max total size
		 *                                                              of the files, in bytes.
		 */
		$limits = apply_filters( 'file_explorer_archive_limits', $defaults );
		$limits = is_array( $limits ) ? $limits : [];

		return [
			'max_entries'     => is_numeric( $limits['max_entries'] ?? null ) ? (int) $limits['max_entries'] : $defaults['max_entries'],
			'max_total_bytes' => is_numeric( $limits['max_total_bytes'] ?? null ) ? (int) $limits['max_total_bytes'] : $defaults['max_total_bytes'],
		];
	}

	/**
	 * Extract a zip archive to a directory.
	 *
	 * The whole archive is checked before anything is written:
	 * - every entry name must be a relative path without `..` segments, NUL/control characters
	 *   or encoded traversal (backslashes count as separators); otherwise 422;
	 * - entry count, total uncompressed size and compression ratio must stay within the
	 *   `file_explorer_extract_limits` filter values; otherwise 413;
	 * - no file entry may have a blocked file type (e.g. `.php`) and no entry may land on a
	 *   protected path (`PathPolicy`); otherwise 403 (`blocked_file_type` / `protected_path`) and
	 *   nothing is written;
	 * - unless `$overwrite` is true, no entry may land on an existing file; otherwise 409 with the
	 *   conflicting top-level names in `data['conflicts']`. A file and a directory never replace
	 *   each other, even with `$overwrite`.
	 *
	 * Missing parent directories are created. Each entry is resolved right before it's written
	 * and must stay inside the destination. Write failures are collected and returned as a 500
	 * (`data['failed']` lists the entry names); entries written before the failure are kept.
	 *
	 * @param string $zipPath     WP-relative path of the zip file.
	 * @param string $destination WP-relative path of the destination directory (created if missing).
	 * @param bool   $overwrite   Optional. Whether to overwrite existing files. Default false.
	 *
	 * @return ExtractResultData|WP_Error
	 */
	public function extractArchive( string $zipPath, string $destination, bool $overwrite = false ): ExtractResultData|WP_Error
	{
		if ( $zipPath === '' ) {
			return new WP_Error(
				code: 'zip_path_required',
				message: 'No ZIP file provided.',
				data: ['status' => 400]
			);
		}

		if ( $destination === '' ) {
			return new WP_Error(
				code: 'destination_required',
				message: 'No destination provided.',
				data: ['status' => 400]
			);
		}

		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$zipPath = $this->resolve( $zipPath );

		if ( $zipPath instanceof WP_Error ) {
			return $zipPath;
		}

		$destination = $this->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		if ( ! $this->wpfs->exists( $zipPath ) || ! $this->wpfs->is_file( $zipPath ) ) {
			return new WP_Error(
				code: 'zip_missing',
				message: 'ZIP file does not exist.',
				data: ['status' => 404]
			);
		}

		if ( $this->wpfs->exists( $destination ) && ! $this->wpfs->is_dir( $destination ) ) {
			return new WP_Error(
				code: 'not_a_directory',
				message: 'Destination is not a directory.',
				data: ['status' => 400]
			);
		}

		// Direct filesystem only (see the class docblock): the zip is read in place.
		$zip = new ZipArchive();

		if ( $zip->open( $zipPath, ZipArchive::RDONLY ) !== true ) {
			return new WP_Error(
				code: 'zip_open_failed',
				message: 'Failed to open ZIP file.',
				data: ['status' => 422]
			);
		}

		try {
			return $this->extractOpenedZip( $zip, $destination, $overwrite );
		} finally {
			$zip->close();
		}
	}

	/**
	 * Check, then extract an opened zip into `$destination` (see `extractArchive()`).
	 *
	 * @param ZipArchive $zip         The opened archive.
	 * @param string     $destination Resolved absolute destination directory.
	 * @param bool       $overwrite   Whether to overwrite existing files.
	 */
	private function extractOpenedZip( ZipArchive $zip, string $destination, bool $overwrite ): ExtractResultData|WP_Error
	{
		$plan = $this->planExtraction( $zip, $destination );

		if ( $plan instanceof WP_Error ) {
			return $plan;
		}

		$free_space = @disk_free_space( $this->wpfs->is_dir( $destination ) ? $destination : $this->basePath );

		if ( is_float( $free_space ) && $free_space < $plan['total_bytes'] ) {
			return new WP_Error(
				code: 'insufficient_storage',
				message: 'Not enough free disk space to extract the archive.',
				data: ['status' => 507]
			);
		}

		/** @var array<string, true> $conflicts Top-level names of conflicting entries. */
		$conflicts = [];

		foreach ( $plan['dirs'] as $rel => $_ ) {
			$target = "$destination/$rel";

			if ( $this->wpfs->exists( $target ) && ! $this->wpfs->is_dir( $target ) ) {
				$conflicts[ explode( '/', $rel, 2 )[0] ] = true;
			}
		}

		foreach ( $plan['files'] as $rel => $_ ) {
			$target = "$destination/$rel";

			if ( $this->wpfs->exists( $target ) && ( ! $overwrite || $this->wpfs->is_dir( $target ) ) ) {
				$conflicts[ explode( '/', $rel, 2 )[0] ] = true;
			}
		}

		if ( $conflicts !== [] ) {
			$names = array_keys( $conflicts );

			return new WP_Error(
				code: 'target_exists',
				message: 'Some archive entries already exist at the destination: ' . implode( ', ', $names ) . '.',
				data: ['status' => 409, 'conflicts' => $names]
			);
		}

		if ( ! $this->makeDirectory( $destination ) ) {
			return new WP_Error(
				code: 'extract_failed',
				message: 'Failed to create the destination directory.',
				data: ['status' => 500]
			);
		}

		$real_destination = realpath( $destination );

		if ( $real_destination === false ) {
			return new WP_Error(
				code: 'extract_failed',
				message: 'Failed to create the destination directory.',
				data: ['status' => 500]
			);
		}

		$real_destination = rtrim( wp_normalize_path( $real_destination ), '/' );

		// Every entry must stay inside the destination, including through existing symlinks.
		foreach ( array_merge( array_keys( $plan['dirs'] ), array_keys( $plan['files'] ) ) as $rel ) {
			if ( $this->resolveArchiveEntry( $destination, $real_destination, (string) $rel ) === null ) {
				return new WP_Error(
					code: 'unsafe_path',
					message: "Archive entry \"$rel\" would be extracted outside the destination.",
					data: ['status' => 403]
				);
			}
		}

		/** @var string[] $failed */
		$failed = [];

		foreach ( $plan['dirs'] as $rel => $_ ) {
			$rel  = (string) $rel;
			$path = $this->resolveArchiveEntry( $destination, $real_destination, $rel );

			if ( $path === null || ! $this->makeDirectory( $path ) ) {
				$failed[] = "$rel/";
			}
		}

		foreach ( $plan['files'] as $rel => $entry ) {
			$rel  = (string) $rel;
			$path = $this->resolveArchiveEntry( $destination, $real_destination, $rel );

			if (
				$path === null
				|| ! $this->makeDirectory( wp_normalize_path( dirname( $path ) ) )
				|| ! $this->writeZipEntry( $zip, $entry['index'], $entry['size'], $path, $overwrite )
			) {
				$failed[] = $rel;
			}
		}

		if ( $failed !== [] ) {
			return new WP_Error(
				code: 'extract_failed',
				message: 'Failed to extract some archive entries: ' . implode( ', ', array_slice( $failed, 0, 10 ) )
					. ( count( $failed ) > 10 ? ', ...' : '' ) . '.',
				data: ['status' => 500, 'failed' => $failed]
			);
		}

		clearstatcache();

		/** @var FsItemData[] $top_level_items */
		$top_level_items = [];

		foreach ( $plan['top'] as $name => $type ) {
			$path        = "$destination/$name";
			$permsn      = @fileperms( $path );
			$file_size   = @filesize( $path );
			$lastmodunix = @filemtime( $path );

			$top_level_items[] = new FsItemData(
				name: (string) $name,
				wppath: $this->fsPathToWpPath( $path ),
				permsn: $permsn === false ? '' : substr( sprintf( '%o', $permsn ), -4 ),
				size: $file_size === false ? null : $file_size,
				lastmodunix: $lastmodunix === false ? null : $lastmodunix,
				type: $type,
			);
		}

		return new ExtractResultData(
			dir: $this->fsPathToWpPath( $destination ) ?? '/',
			items: $top_level_items,
		);
	}

	/**
	 * Validate every entry of a zip and build the extraction plan, without writing anything.
	 *
	 * @return array{
	 *     dirs: array<string, true>,
	 *     files: array<string, array{index: int, size: int}>,
	 *     top: array<string, 'd'|'f'>,
	 *     total_bytes: int
	 * }|WP_Error `dirs` holds explicit and implicit (parent) directories, keyed by relative path.
	 *             The whole archive is refused (nothing is written) if any entry is unsafe (422),
	 *             has a blocked file type (403 `blocked_file_type`) or would land on a protected
	 *             path (403 `protected_path`); `data['entries']` lists the offending entry names.
	 *
	 * @param ZipArchive $zip         The opened archive.
	 * @param string     $destination Resolved absolute destination directory.
	 */
	private function planExtraction( ZipArchive $zip, string $destination ): array|WP_Error
	{
		$limits = $this->extractLimits();

		if ( $zip->numFiles > $limits['max_entries'] ) {
			return new WP_Error(
				code: 'archive_too_many_entries',
				message: "Archive has more than {$limits['max_entries']} entries.",
				data: ['status' => 413]
			);
		}

		/** @var array<string, true> $dirs */
		$dirs = [];

		/** @var array<string, array{index: int, size: int}> $files */
		$files = [];

		/** @var array<string, 'd'|'f'> $top */
		$top = [];

		/** @var string[] $unsafe */
		$unsafe = [];

		/** @var string[] $blocked Entries with a blocked file type (`PathPolicy`). */
		$blocked = [];

		/** @var string[] $protected Entries that would land on a protected path. */
		$protected = [];

		$total_bytes      = 0;
		$compressed_bytes = 0;

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );

			if ( $stat === false ) {
				return new WP_Error(
					code: 'zip_invalid',
					message: 'Failed to read an archive entry.',
					data: ['status' => 422]
				);
			}

			$name = (string) $stat['name'];
			$rel  = $this->safeArchiveEntryPath( $name );

			if ( $rel === null ) {
				$unsafe[] = $name;
				continue;
			}

			if ( $rel === '' ) {
				continue; // e.g. "./"
			}

			$is_dir   = str_ends_with( str_replace( '\\', '/', $name ), '/' );
			$segments = explode( '/', $rel );

			if ( ! $is_dir && $this->policy->blockedExtension( (string) end( $segments ) ) !== null ) {
				$blocked[] = $name;
				continue;
			}

			if ( $this->policy->isProtected( "$destination/$rel" ) ) {
				$protected[] = $name;
				continue;
			}

			// Every ancestor is an (implicit) directory.
			for ( $depth = 1; $depth < count( $segments ); $depth++ ) {
				$dirs[ implode( '/', array_slice( $segments, 0, $depth ) ) ] = true;
			}

			if ( $is_dir ) {
				$dirs[ $rel ] = true;
			} elseif ( isset( $files[ $rel ] ) ) {
				$unsafe[] = $name; // Duplicate after normalization (e.g. `a/b` and `a\b`).
				continue;
			} else {
				$files[ $rel ] = [ 'index' => $i, 'size' => (int) $stat['size'] ];
				$total_bytes  += (int) $stat['size'];
			}

			$compressed_bytes += (int) $stat['comp_size'];

			$top[ $segments[0] ] = ( count( $segments ) > 1 || $is_dir ) ? 'd' : ( $top[ $segments[0] ] ?? 'f' );
		}

		// A path can't be both a file and a directory.
		foreach ( $files as $rel => $_ ) {
			if ( isset( $dirs[ $rel ] ) ) {
				$unsafe[] = (string) $rel;
			}
		}

		if ( $unsafe !== [] ) {
			return new WP_Error(
				code: 'unsafe_archive_entry',
				message: 'Archive contains unsafe or conflicting entry names: ' . implode( ', ', array_slice( $unsafe, 0, 10 ) )
					. ( count( $unsafe ) > 10 ? ', ...' : '' ) . '.',
				data: ['status' => 422, 'entries' => $unsafe]
			);
		}

		if ( $blocked !== [] ) {
			return new WP_Error(
				code: 'blocked_file_type',
				message: 'Archive contains file types that can be executed or configure the server: '
					. implode( ', ', array_slice( $blocked, 0, 10 ) ) . ( count( $blocked ) > 10 ? ', ...' : '' ) . '.',
				data: ['status' => 403, 'entries' => $blocked]
			);
		}

		if ( $protected !== [] ) {
			return new WP_Error(
				code: 'protected_path',
				message: 'Archive entries would overwrite protected paths: '
					. implode( ', ', array_slice( $protected, 0, 10 ) ) . ( count( $protected ) > 10 ? ', ...' : '' ) . '.',
				data: ['status' => 403, 'entries' => $protected]
			);
		}

		if ( $total_bytes > $limits['max_total_bytes'] ) {
			return new WP_Error(
				code: 'archive_too_large',
				message: "Archive uncompressed size exceeds {$limits['max_total_bytes']} bytes.",
				data: ['status' => 413]
			);
		}

		if (
			$total_bytes > $limits['ratio_threshold_bytes']
			&& ( $compressed_bytes === 0 || $total_bytes / $compressed_bytes > $limits['max_ratio'] )
		) {
			return new WP_Error(
				code: 'archive_ratio_exceeded',
				message: "Archive compression ratio exceeds {$limits['max_ratio']}.",
				data: ['status' => 413]
			);
		}

		return [
			'dirs'        => $dirs,
			'files'       => $files,
			'top'         => $top,
			'total_bytes' => $total_bytes,
		];
	}

	/**
	 * Archive extraction limits, filterable with `file_explorer_extract_limits`.
	 *
	 * @return array{max_entries: int, max_total_bytes: int, max_ratio: float, ratio_threshold_bytes: int}
	 */
	private function extractLimits(): array
	{
		$defaults = [
			'max_entries'           => 10000,
			'max_total_bytes'       => 512 * 1024 * 1024,
			'max_ratio'             => 100.0,
			// The ratio check only applies above this uncompressed size, so small, highly
			// compressible files (e.g. a text file of repeated lines) aren't rejected.
			'ratio_threshold_bytes' => 1024 * 1024,
		];

		/**
		 * Filters the limits applied before extracting an archive (checked before anything is written).
		 *
		 * @param array{
		 *     max_entries: int,
		 *     max_total_bytes: int,
		 *     max_ratio: float,
		 *     ratio_threshold_bytes: int
		 * } $limits Max entry count, max total uncompressed bytes, max uncompressed/compressed
		 *           ratio, and the uncompressed size above which the ratio check applies.
		 */
		$limits = apply_filters( 'file_explorer_extract_limits', $defaults );
		$limits = is_array( $limits ) ? $limits : [];

		return [
			'max_entries'           => is_numeric( $limits['max_entries'] ?? null ) ? (int) $limits['max_entries'] : $defaults['max_entries'],
			'max_total_bytes'       => is_numeric( $limits['max_total_bytes'] ?? null ) ? (int) $limits['max_total_bytes'] : $defaults['max_total_bytes'],
			'max_ratio'             => is_numeric( $limits['max_ratio'] ?? null ) ? (float) $limits['max_ratio'] : $defaults['max_ratio'],
			'ratio_threshold_bytes' => is_numeric( $limits['ratio_threshold_bytes'] ?? null ) ? (int) $limits['ratio_threshold_bytes'] : $defaults['ratio_threshold_bytes'],
		];
	}

	/**
	 * Normalize a zip entry name to a safe relative path.
	 *
	 * Backslashes count as separators; empty and `.` segments are dropped.
	 *
	 * @return string|null The relative path without leading/trailing slashes (`''` for e.g. `./`),
	 *                     or null if the name is unsafe: empty, NUL/control characters, absolute
	 *                     (`/x`, `\\x`, `C:/x`, `C:x`), a `..` segment, an encoded traversal
	 *                     segment, or (on Windows) a `:` anywhere (alternate data streams).
	 */
	private function safeArchiveEntryPath( string $name ): ?string
	{
		if ( $name === '' || $this->hasControlChars( $name ) ) {
			return null;
		}

		$name = str_replace( '\\', '/', $name );

		if ( str_starts_with( $name, '/' ) || preg_match( '/^[A-Za-z]:/', $name ) === 1 ) {
			return null;
		}

		if ( PHP_OS_FAMILY === 'Windows' && str_contains( $name, ':' ) ) {
			return null;
		}

		/** @var string[] $segments */
		$segments = [];

		foreach ( explode( '/', $name ) as $segment ) {
			if ( $segment === '' || $segment === '.' ) {
				continue;
			}

			if ( $segment === '..' || $this->isEncodedTraversal( $segment ) ) {
				return null;
			}

			$segments[] = $segment;
		}

		return implode( '/', $segments );
	}

	/**
	 * Resolve an archive entry inside the destination with the sandbox resolver.
	 *
	 * @param string $destination     Resolved absolute destination directory.
	 * @param string $realDestination Canonical (`realpath()`ed, normalized) destination.
	 * @param string $rel             Entry path from `safeArchiveEntryPath()`.
	 *
	 * @return string|null Absolute path, or null if it's rejected by `resolve()`, lies outside the
	 *                     destination, or its longest existing ancestor resolves (through a
	 *                     symlink) outside the canonical destination.
	 */
	private function resolveArchiveEntry( string $destination, string $realDestination, string $rel ): ?string
	{
		$destination_wp = $this->fsPathToWpPath( $destination );

		if ( $destination_wp === null ) {
			return null;
		}

		$path = $this->resolve( rtrim( $destination_wp, '/' ) . "/$rel" );

		if ( $path instanceof WP_Error || ! $this->isInside( $path, $destination ) ) {
			return null;
		}

		$real_ancestor = $this->realAncestor( $path );

		if ( $real_ancestor === false || ! $this->isInside( $real_ancestor, $realDestination ) ) {
			return null;
		}

		return $path;
	}

	/**
	 * Write one zip entry to `$path`, streamed from the archive (direct filesystem only).
	 *
	 * The entry is read up to its declared size plus one byte, so a lying header can't make it
	 * write more than was checked against the limits. A partial file is removed.
	 *
	 * @return bool Whether exactly `$size` bytes were written.
	 */
	private function writeZipEntry( ZipArchive $zip, int $index, int $size, string $path, bool $overwrite ): bool
	{
		// Re-check right before writing (the tree may have changed since the conflict check).
		if ( $this->wpfs->exists( $path ) && ( ! $overwrite || $this->wpfs->is_dir( $path ) ) ) {
			return false;
		}

		$in = $zip->getStreamIndex( $index );

		if ( $in === false ) {
			return false;
		}

		$out = @fopen( $path, 'wb' );

		if ( $out === false ) {
			fclose( $in );
			return false;
		}

		$written = stream_copy_to_stream( $in, $out, $size + 1 );

		fclose( $in );
		fclose( $out );

		if ( $written !== $size ) {
			if ( $this->wpfs->is_file( $path ) ) {
				$this->wpfs->delete( $path );
			}

			return false;
		}

		$this->wpfs->chmod( $path, FS_CHMOD_FILE );

		return true;
	}

	/**
	 * The first WP_Error among policy check results, or null if all passed.
	 */
	private function firstError( true|WP_Error ...$results ): ?WP_Error
	{
		foreach ( $results as $result ) {
			if ( $result instanceof WP_Error ) {
				return $result;
			}
		}

		return null;
	}

	/**
	 * Policy check for copying a source tree to `$destinationDir`: no file with a blocked type
	 * and nothing that would land on a protected path.
	 *
	 * @param string                     $destinationDir Resolved absolute destination directory.
	 * @param array<string, 'd'|'f'|'l'> $tree           `scanTree()` of the source directory.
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
				if ( $this->isInside( $to, $from ) || $this->isInside( $from, $to ) ) {
					return new WP_Error(
						code: 'invalid_destination',
						message: 'The destination cannot be the source, be inside it, or contain it.',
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
	 * If it exists: 409 `target_exists` without `$overwrite`; 409 `target_type_mismatch` if a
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
				message: 'File or directory already exists at destination.',
				data: ['status' => 409]
			);
		}

		$destination_is_dir = ! is_link( $destination ) && $this->wpfs->is_dir( $destination );

		if ( $destination_is_dir !== $sourceIsDir ) {
			return new WP_Error(
				code: 'target_type_mismatch',
				message: $sourceIsDir
					? 'A file exists at the destination; a directory cannot replace it.'
					: 'A directory exists at the destination; a file cannot replace it.',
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
	 * Copy a directory tree (from `scanTree()`, without symlinks) to a new directory.
	 *
	 * Directories get `FS_CHMOD_DIR` and files `FS_CHMOD_FILE`, like WP core's `copy_dir()`.
	 *
	 * @param string                     $source      Resolved absolute source directory.
	 * @param string                     $destination Resolved absolute destination (must not exist).
	 * @param array<string, 'd'|'f'|'l'> $tree        `scanTree( $source )`.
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

		$tree = $this->scanTree( $path );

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
	 * Create a directory and its missing parents inside the sandbox root.
	 *
	 * @param string $dir Absolute normalized path without trailing slash.
	 */
	private function makeDirectory( string $dir ): bool
	{
		if ( $this->wpfs->is_dir( $dir ) ) {
			return true;
		}

		if ( ! $this->isInside( $dir, $this->basePath ) || $dir === $this->basePath ) {
			return false;
		}

		$parent = wp_normalize_path( dirname( $dir ) );

		if ( $parent !== $dir && ! $this->makeDirectory( $parent ) ) {
			return false;
		}

		return $this->wpfs->mkdir( $dir, FS_CHMOD_DIR ) || $this->wpfs->is_dir( $dir );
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
				message: 'No path provided.',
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

		$path = $this->resolve( $path );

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
				message: 'Path does not exist.',
				data: ['status' => 404]
			);
		}

		$is_dir = $this->wpfs->is_dir( $path );

		if ( ! $recursive || ! $is_dir ) {
			$item_mode = $modes['mode'] ?? ( $is_dir ? $modes['dir_mode'] : $modes['file_mode'] );

			if ( $item_mode === null ) {
				return new WP_Error(
					code: 'mode_required',
					message: 'No permission mode provided.',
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
					message: 'Failed to change permissions to ' . sprintf( '%04o', $item_mode ) . '.',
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

		$tree = $this->scanTree( $path );

		if ( $tree === null ) {
			return new WP_Error(
				code: 'chmod_failed',
				message: 'Failed to list the directory.',
				data: ['status' => 500]
			);
		}

		$denied = $this->checkTreeModify( $path, $tree );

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
				$failed[] = (string) $this->fsPathToWpPath( $item );
			}
		}

		if ( ! $this->wpfs->chmod( $path, $dir_mode, false ) ) {
			$failed[] = (string) $this->fsPathToWpPath( $path );
		}

		if ( $failed !== [] ) {
			return new WP_Error(
				code: 'chmod_failed',
				message: 'Failed to change permissions of ' . count( $failed ) . ' item(s): '
					. implode( ', ', array_slice( $failed, 0, 10 ) ) . ( count( $failed ) > 10 ? ', ...' : '' ) . '.',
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
				message: "Invalid permission value for $param: \"$raw\". Use three octal digits with an optional leading 0 "
					. '(e.g. "755" or "0644"). Setuid, setgid and sticky bits are not allowed.',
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
			message: sprintf( '%04o', $mode ) . ' would remove the owner\'s read' . ( $isDir ? ' or execute' : '' )
				. ' permission from ' . ( $isDir ? 'directories' : 'files' ) . ', which can lock the site out. Send force=true to apply it anyway.',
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
			wppath: $this->fsPathToWpPath( $absPath ),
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
	 * Every item under a directory, parents before children.
	 *
	 * Symlinks are reported as `'l'` and never descended into, so callers can't be led outside
	 * the tree (`dirlist()` reports a symlink to a directory as a directory).
	 *
	 * @param string $dir Resolved absolute directory.
	 *
	 * @return array<string, 'd'|'f'|'l'>|null Types keyed by path relative to `$dir`, or null if a
	 *                                          directory couldn't be listed.
	 */
	private function scanTree( string $dir ): ?array
	{
		$list = $this->wpfs->dirlist( $dir, true, false );

		if ( ! is_array( $list ) ) {
			return null;
		}

		/** @var array<string, 'd'|'f'|'l'> $entries */
		$entries = [];

		$real_dir = PHP_OS_FAMILY === 'Windows' ? realpath( $dir ) : false;

		foreach ( $list as $name => $info ) {
			$name = (string) $name;
			$abs  = "$dir/$name";

			if ( is_link( $abs ) ) {
				$entries[ $name ] = 'l';
				continue;
			}

			if ( ( $info['type'] ?? 'f' ) !== 'd' ) {
				$entries[ $name ] = 'f';
				continue;
			}

			if ( $real_dir !== false && $this->isWindowsJunction( $abs, $real_dir, $name ) ) {
				$entries[ $name ] = 'l';
				continue;
			}

			$entries[ $name ] = 'd';
			$children         = $this->scanTree( $abs );

			if ( $children === null ) {
				return null;
			}

			foreach ( $children as $rel => $type ) {
				$entries[ "$name/$rel" ] = $type;
			}
		}

		return $entries;
	}

	/**
	 * Whether a directory entry is a Windows junction (or other reparse point to a directory).
	 *
	 * PHP's `is_link()` is false for junctions, but `realpath()` resolves them: a plain
	 * subdirectory's real path is its parent's real path plus its name.
	 *
	 * @param string $abs     Absolute path of the entry.
	 * @param string $realDir `realpath()` of the parent directory.
	 * @param string $name    Entry name.
	 */
	private function isWindowsJunction( string $abs, string $realDir, string $name ): bool
	{
		$real = realpath( $abs );

		if ( $real === false ) {
			return true; // A dangling junction.
		}

		$expected = rtrim( wp_normalize_path( $realDir ), '/' ) . '/' . $name;

		return strtolower( wp_normalize_path( $real ) ) !== strtolower( $expected );
	}

	/**
	 * Policy check for changing every item under a directory (recursive chmod, delete, overwrite):
	 * catches protected names anywhere in the tree (e.g. `.htaccess`), which
	 * `PathPolicy::checkModify( includeContents: true )` doesn't scan for.
	 *
	 * @param string                          $dir  Resolved absolute directory.
	 * @param array<string, 'd'|'f'|'l'>|null $tree Optional. `scanTree( $dir )`, if already done.
	 *
	 * @return true|WP_Error 403 `protected_path` (or 500 if the tree can't be listed).
	 */
	private function checkTreeModify( string $dir, ?array $tree = null ): true|WP_Error
	{
		$tree ??= $this->scanTree( $dir );

		if ( $tree === null ) {
			return new WP_Error(
				code: 'list_failed',
				message: 'Failed to list the directory.',
				data: ['status' => 500]
			);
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
	 * Resolve a client-supplied WP-relative path to a canonical absolute path inside the sandbox.
	 *
	 * This is the only sandbox check; every public method runs its paths through it.
	 *
	 * Rules:
	 * - The path is validated, never rewritten: names such as `100% done.txt` or `a  b.txt` stay as sent.
	 * - NUL bytes and other control characters are rejected (400).
	 * - Backslashes count as separators (`wp_normalize_path()`). A leading slash is optional;
	 *   empty, `/` and `.` segments are ignored, so `''` and `/` both mean the root.
	 * - `..` is resolved lexically. A `..` that would climb above the root is rejected (403)
	 *   instead of being clamped, so traversal attempts stay visible.
	 * - A segment that URL-decodes to a separator, `.`, `..` or a control character
	 *   (e.g. `..%2F..`) is rejected (400), in case anything downstream decodes it.
	 * - Symlinks: the longest existing ancestor of the result (the result itself if it exists,
	 *   including a dangling symlink) is `realpath()`ed and must lie inside the canonical root,
	 *   so existing items and new children of a symlink that points outside are treated the same
	 *   way: rejected (403). Hosts whose e.g. `wp-content/uploads` is a symlink can opt in with
	 *   the `file_explorer_allow_symlink_escape` filter.
	 *
	 * @param string $wpPath Path relative to the sandbox root, e.g. `/wp-content/uploads/a.txt`.
	 *
	 * @return string|WP_Error Absolute normalized path (built on the root as given, i.e. `ABSPATH`)
	 *                         without trailing slash, or WP_Error (400 invalid, 403 outside).
	 */
	public function resolve( string $wpPath ): string|WP_Error
	{
		if ( $this->hasControlChars( $wpPath ) ) {
			return new WP_Error(
				code: 'invalid_path',
				message: 'Path contains NUL or control characters.',
				data: ['status' => 400]
			);
		}

		/** @var string[] $segments */
		$segments = [];

		foreach ( explode( '/', wp_normalize_path( $wpPath ) ) as $segment ) {
			if ( $segment === '' || $segment === '.' ) {
				continue;
			}

			if ( $segment === '..' ) {
				if ( $segments === [] ) {
					return new WP_Error(
						code: 'unsafe_path',
						message: 'Path is not within the allowed directory.',
						data: ['status' => 403]
					);
				}

				array_pop( $segments );
				continue;
			}

			if ( $this->isEncodedTraversal( $segment ) ) {
				return new WP_Error(
					code: 'invalid_path',
					message: 'Path contains an encoded separator or traversal sequence.',
					data: ['status' => 400]
				);
			}

			$segments[] = $segment;
		}

		$path = $segments === []
			? $this->basePath
			: $this->basePath . '/' . implode( '/', $segments );

		if ( ! $this->realPathAllowed( $path ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Path is not within the allowed directory.',
				data: ['status' => 403]
			);
		}

		return $path;
	}

	/**
	 * Convert absolute file system path to semi-absolute path relative to WP installation dir.
	 *
	 * Only a leading root prefix (the root as given, or its canonical form) is stripped, on a
	 * directory boundary. The result always starts with a slash and never ends with one
	 * (the root itself is `/`). A path outside the root gives null, so it can never leak
	 * into a response.
	 *
	 * @param string $fsPath The absolute file system path.
	 * @return string|null WP-relative path, or null if `$fsPath` is outside the root.
	 */
	public function fsPathToWpPath( string $fsPath ): ?string
	{
		$fsPath = untrailingslashit( wp_normalize_path( $fsPath ) );

		foreach ( array_unique( [ $this->basePath, $this->realBasePath ] ) as $root ) {
			if ( $this->isInside( $fsPath, $root ) ) {
				$relative = substr( $fsPath, strlen( $root ) );

				return $relative === '' ? '/' : $relative;
			}
		}

		return null;
	}

	/**
	 * Remove absolute root paths from a message that comes from WordPress or PHP before it's
	 * sent to the client (e.g. `/var/www/html/wp-content/x` → `/wp-content/x`).
	 */
	private function scrubPaths( string $message ): string
	{
		$roots = array_unique( [ $this->basePath, $this->realBasePath ] );

		foreach ( $roots as $root ) {
			$message = str_ireplace( [ $root, str_replace( '/', '\\', $root ) ], '', $message );
		}

		return $message;
	}

	/**
	 * Convert an absolute path inside the sandbox to a URL.
	 *
	 * @param string $path Absolute file system path.
	 *
	 * @return string|null Corresponding URL, or null if not inside WordPress.
	 */
	private function pathToUrl( string $path ): ?string
	{
		$wp_path = $this->fsPathToWpPath( $path );

		if ( $wp_path === null ) {
			return null;
		}

		$url = site_url( $wp_path );

		// Remove trailing slash if it's not root.
		return untrailingslashit( $url );
	}

	/**
	 * Whether the canonical location of `$path` is inside the canonical root (see `resolve()`).
	 *
	 * @param string $path Absolute, lexically resolved path that starts with `$this->basePath`.
	 */
	private function realPathAllowed( string $path ): bool
	{
		$real_probe = $this->realAncestor( $path );

		if ( $real_probe !== false && $this->isInside( $real_probe, $this->realBasePath ) ) {
			return true;
		}

		/**
		 * Filters whether a path may resolve (through a symlink) to a location outside the root.
		 *
		 * Off by default. Enable it on hosts where e.g. `wp-content/uploads` is a symlink to
		 * another mount. `..` traversal is rejected regardless of this filter.
		 *
		 * @param bool   $allow Whether to allow the escape. Default false.
		 * @param string $path  The lexically resolved absolute path.
		 */
		return (bool) apply_filters( 'file_explorer_allow_symlink_escape', false, $path );
	}

	/**
	 * `realpath()` of the longest existing ancestor of `$path` (the path itself if it exists,
	 * including a dangling symlink, which makes `realpath()` fail).
	 *
	 * @param string $path Absolute, lexically resolved path that starts with `$this->basePath`.
	 *
	 * @return string|false Normalized canonical path without trailing slash, or false.
	 */
	private function realAncestor( string $path ): string|false
	{
		$probe = $path;

		while ( $probe !== $this->basePath && ! file_exists( $probe ) && ! is_link( $probe ) ) {
			$parent = wp_normalize_path( dirname( $probe ) );

			if ( $parent === $probe ) {
				break;
			}

			$probe = $parent;
		}

		$real_probe = realpath( $probe );

		return $real_probe === false ? false : rtrim( wp_normalize_path( $real_probe ), '/' );
	}

	/**
	 * Whether `$path` is `$root` or inside it (directory-boundary aware, case-insensitive on Windows).
	 *
	 * Both arguments must be normalized and have no trailing slash.
	 */
	private function isInside( string $path, string $root ): bool
	{
		if ( PHP_OS_FAMILY === 'Windows' ) {
			$path = strtolower( $path );
			$root = strtolower( $root );
		}

		return $path === $root || str_starts_with( $path, $root . '/' );
	}

	private function hasControlChars( string $value ): bool
	{
		return preg_match( '/[\x00-\x1F\x7F]/', $value ) === 1;
	}

	/**
	 * Whether a path segment URL-decodes (one or more times) into a separator, `.`, `..`
	 * or a control character.
	 */
	private function isEncodedTraversal( string $segment ): bool
	{
		for ( $i = 0; $i < 5; $i++ ) {
			$decoded = rawurldecode( $segment );

			if ( $decoded === $segment ) {
				return false;
			}

			if (
				$decoded === '.'
				|| $decoded === '..'
				|| strpbrk( $decoded, '/\\' ) !== false
				|| $this->hasControlChars( $decoded )
			) {
				return true;
			}

			$segment = $decoded;
		}

		// Still changing after several rounds of decoding: refuse rather than guess.
		return true;
	}

	/**
	 * Ensure that the given directory exists.
	 *
	 * @param string $dir Absolute path to the directory.
	 * @return void
	 */
	private function ensureDirectory( string $dir ): void {
		if ( ! $this->wpfs->is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
	}

	/**
	 * Get the file name without the path and extension.
	 */
	private function getFileNameWithoutExt( string $filePath ): string
	{
		$filename = wp_basename( $filePath );
		return pathinfo( $filename, PATHINFO_FILENAME );
	}
}
