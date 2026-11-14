<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use Usefulteam\FileExplorer\Modules\Fs\Dto\ArchiveResultData;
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
 */
final class FileSystemService
{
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

	/** @var array<string, string> */
	private readonly array $allowedCapabilities;

	private ?string $uploadDir = null;

	/**
	 * @param WP_Filesystem_Base|null $wpfs     Optional. Filesystem implementation to use.
	 *                                          Default null (uses the global `$wp_filesystem`).
	 * @param string|null             $basePath Optional. Root directory of the sandbox.
	 *                                          Default null (uses `ABSPATH`).
	 */
	public function __construct( ?WP_Filesystem_Base $wpfs = null, ?string $basePath = null )
	{
		if ( $wpfs === null ) {
			if ( ! function_exists( 'request_filesystem_credentials' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			/** @var WP_Filesystem_Base $wp_filesystem */
			global $wp_filesystem;

			if ( ! $wp_filesystem ) {
				WP_Filesystem();
			}

			$wpfs = $wp_filesystem;
		}

		$this->wpfs = $wpfs;

		$this->basePath = rtrim( wp_normalize_path( $basePath ?? ABSPATH ), '/' );

		$real_base_path     = realpath( $this->basePath );
		$this->realBasePath = $real_base_path === false
			? $this->basePath
			: rtrim( wp_normalize_path( $real_base_path ), '/' );

		// Only users with 'manage_options' can access the file manager for now.
		$this->allowedCapabilities = [
			'all' => 'manage_options',
		];
	}

	/**
	 * List files and directories in given path.
	 *
	 * @param string $path          Optional. WP-relative path of the directory to list its children.
	 *                              Default '/' (the root). `''` also means the root.
	 * @param bool   $includeHidden Optional. Whether to include details of hidden ("." prefixed) files.
	 *                              Default true.
	 * @param bool   $recursive     Optional. Whether to recursively include file details in nested directories.
	 *                              Default false.
	 *
	 * @return WpDirListItemData[]|WP_Error List of files and directories, or WP_Error on failure.
	 */
	public function list(
		string $path = '/',
		bool $includeHidden = true,
		bool $recursive = false
	): array|WP_Error
	{
		if ( ! $this->capabilityAllowed( 'list_dir' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to list directories.',
				data: ['status' => 403]
			);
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

		$files = $this->wpfs->dirlist(
			path: $path,
			include_hidden: $includeHidden,
			recursive: $recursive,
		);

		if ( ! is_array( $files ) ) {
			return new WP_Error(
				code: 'list_failed',
				message: 'Failed to list files in the directory.',
				data: ['status' => 500]
			);
		}

		return array_map( fn( array $file ) => WpDirListItemData::fromArray( $file ), $files );
	}

	/**
	 * Rename a file or directory.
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

		$new_name = $new_name === '' ? '' : sanitize_file_name( $new_name );

		if ( $new_name === '' ) {
			return new WP_Error(
				code: 'new_name_required',
				message: 'New name not provided',
				data: ['status' => 400]
			);
		}

		if ( ! $this->capabilityAllowed( 'rename_file' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to rename files or directories.',
				data: ['status' => 403]
			);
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

		$destination = $this->resolve( $this->fsPathToWpPath( dirname( $source ) ) . "/$new_name" );

		if ( $destination instanceof WP_Error ) {
			return $destination;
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

		$file_permsn = fileperms( $destination );
		$file_size   = filesize( $destination );
		$lastmodunix = filemtime( $destination );

		return new FsItemData(
			name: basename( $destination ),
			wppath: $this->fsPathToWpPath( $destination ),
			permsn: $file_permsn === false ? null : substr( sprintf( '%o', $file_permsn ), -4 ),
			size: $file_size === false ? null : $file_size,
			lastmodunix: $lastmodunix === false ? null : $lastmodunix,
			type: $this->wpfs->is_dir( $destination ) ? 'dir' : 'file',
		);
	}

	/**
	 * Delete a file or directory.
	 *
	 * @param string $path WP-relative path of the item (file/directory) to delete.
	 *
	 * @return true|WP_Error
	 */
	public function delete( string $path ): true|WP_Error
	{
		if ( $path === '' ) {
			return new WP_Error(
				code: 'path_required',
				message: 'No path provided',
				data: ['status' => 400]
			);
		}

		if ( ! $this->capabilityAllowed( 'delete_file' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to delete files or directories.',
				data: ['status' => 403]
			);
		}

		$path = $this->resolve( $path );

		if ( $path instanceof WP_Error ) {
			return $path;
		}

		if ( ! $this->wpfs->exists( $path ) ) {
			return new WP_Error(
				code: 'not_found',
				message: 'File or directory not found.',
				data: ['status' => 404]
			);
		}

		$success = $this->wpfs->delete(
			file: $path,
			recursive: false,
			type: $this->wpfs->is_dir( $path ) ? 'd' : 'f',
		);

		return $success ?: new WP_Error(
			code: 'delete_failed',
			message: 'Failed to delete.',
			data: ['status' => 500],
		);
	}

	/**
	 * Copy a file or directory.
	 *
	 * @param string          $source      WP-relative path of the source (file/directory).
	 * @param string          $destination WP-relative path of the copied item.
	 * @param bool            $overwrite   Optional. Whether to overwrite the destination if it exists.
	 *                                     Default false.
	 * @param int|string|null $mode        Optional. Octal permission mode.
	 *                                     Accepts mode like 0755, 755, '0755', '755' (will be converted to octal).
	 *                                     Default null.
	 *
	 * @return FsResultData|WP_Error Data of newly copied item, or WP_Error on failure.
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

		if ( ! $this->capabilityAllowed( 'copy_file' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to copy files or directories.',
				data: ['status' => 403]
			);
		}

		$source = $this->resolve( $source );

		if ( $source instanceof WP_Error ) {
			return $source;
		}

		$destination = $this->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		if ( ! $this->wpfs->exists( $source ) ) {
			return new WP_Error(
				code: 'not_found',
				message: 'Source does not exist.',
				data: ['status' => 404]
			);
		}

		if ( $this->wpfs->exists( $destination ) ) {
			return new WP_Error(
				code: 'target_exists',
				message: 'File or directory already exists at destination.',
				data: ['status' => 409]
			);
		}

		$success = $this->wpfs->copy(
			source: $source,
			destination: $destination,
			overwrite: $overwrite,
			mode: $mode ?? false,
		);

		if ( ! $success ) {
			new WP_Error(
				code: 'copy_failed',
				message: 'Failed to copy file or directory.',
				data: ['status' => 500]
			);
		}

		$file_permsn = fileperms( $destination );
		$file_size   = filesize( $destination );
		$lastmodunix = filemtime( $destination );

		return new FsItemData(
			name: basename( $destination ),
			wppath: $this->fsPathToWpPath( $destination ),
			permsn: $file_permsn === false ? null : substr( sprintf( '%o', $file_permsn ), -4 ),
			size: $file_size === false ? null : $file_size,
			lastmodunix: $lastmodunix === false ? null : $lastmodunix,
			type: $this->wpfs->is_dir( $destination ) ? 'dir' : 'file',
		);
	}

	/**
	 * Move a file or directory.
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

		if ( ! $this->capabilityAllowed( 'move_file' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to move files.',
				data: ['status' => 403]
			);
		}

		$source = $this->resolve( $source );

		if ( $source instanceof WP_Error ) {
			return $source;
		}

		$destination = $this->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		if ( ! $this->wpfs->exists( $source ) ) {
			return new WP_Error( 'not_found', 'Source does not exist.', ['status' => 404] );
		}

		if ( $this->wpfs->exists( $destination ) ) {
			return new WP_Error( 'target_exists', 'Destination already exists.', ['status' => 409] );
		}

		$success = $this->wpfs->move(
			source: $source,
			destination: $destination,
			overwrite: $overwrite,
		);

		if ( ! $success ) {
			new WP_Error(
				code: 'move_failed',
				message: 'Failed to move file or directory.',
				data: ['status' => 500]
			);
		}

		$file_permsn = fileperms( $destination );
		$file_size   = filesize( $destination );
		$lastmodunix = filemtime( $destination );

		return new FsItemData(
			name: basename( $destination ),
			wppath: $this->fsPathToWpPath( $destination ),
			permsn: $file_permsn === false ? null : substr( sprintf( '%o', $file_permsn ), -4 ),
			size: $file_size === false ? null : $file_size,
			lastmodunix: $lastmodunix === false ? null : $lastmodunix,
			type: $this->wpfs->is_dir( $destination ) ? 'dir' : 'file',
		);
	}

	/**
	 * Upload a file.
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
	 * }|null $file The file to upload.
	 * @param string|null $destination WP-relative path of the destination directory,
	 *                                 or null to use the default WordPress upload directory.
	 *
	 * @return WpUploadResultData|WP_Error
	 */
	public function upload( array $file, ?string $destination = null ): WpUploadResultData|WP_Error
	{
		if ( ! $this->capabilityAllowed( 'upload_file' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to upload files.',
				data: ['status' => 403]
			);
		}

		if ( empty( $file ) ) {
			return new WP_Error(
				code: 'no_file',
				message: 'No file uploaded.',
				data: ['status' => 400]
			);
		}

		$use_custom_upload_dir = false;

		if ( $destination !== null ) {
			$destination = $this->resolve( $destination );

			if ( $destination instanceof WP_Error ) {
				return $destination;
			}

			$use_custom_upload_dir = true;
		}

		if ( !function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		/**
		 * @var array{
		 *     name: string,
		 *     type: string,
		 *     tmp_name: string,
		 *     size: int,
		 *     error: int
		 * } $file
		 */
		$file = $_FILES['file'];

		if ( $use_custom_upload_dir ) {
			$this->uploadDir = $destination;

			// Override upload directory for wp_handle_upload
			add_filter( 'upload_dir', [ $this, 'customUploadDir' ] );
		}

		$overrides = ['test_form' => false];

		/**
		 * @var array{
		 *     file: string,
		 *     url: string,
		 *     type: string
		 * }|array{
		 *     error: string
		 * } $result
		 */
		$result = wp_handle_upload( $file, $overrides );

		if ( $use_custom_upload_dir ) {
			$this->uploadDir = null;

			// Remove the filter
			remove_filter( 'upload_dir', [ $this, 'customUploadDir' ] );
		}

		if ( isset( $result['error'] ) ) {
			return new WP_Error(
				code: 'upload_error',
				message: $result['error'],
				data: ['status' => 500]
			);
		}

		return WpUploadResultData::fromArray( $result );
	}

	/**
	 * Custom upload directory callback.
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
			return $uploads;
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
	 * Upload multiple files.
	 *
	 * @param array{
	 *     name: string,
	 *     type: string,
	 *     tmp_name: string,
	 *     size: int,
	 *     error: int
	 * }[] $files
	 * @param string|null $destination WP-relative path of the destination directory,
	 *                                 or null to use the default WordPress upload directory.
	 *
	 * @return array<WpUploadResultData|WP_Error>|WP_Error
	 */
	public function uploadMultiple( array $files, ?string $destination = null ): array|WP_Error
	{
		if ( ! $this->capabilityAllowed( 'upload_file' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to upload files.',
				data: ['status' => 403]
			);
		}

		if ( empty( $files ) ) {
			return new WP_Error(
				code: 'no_files',
				message: 'No files uploaded.',
				data: ['status' => 400],
			);
		}

		$use_custom_upload_dir = false;

		if ( $destination !== null ) {
			$destination = $this->resolve( $destination );

			if ( $destination instanceof WP_Error ) {
				return $destination;
			}

			$use_custom_upload_dir = true;
		}

		if ( !function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( $use_custom_upload_dir ) {
			$this->uploadDir = $destination;

			// Override upload directory for wp_handle_upload
			add_filter( 'upload_dir', [ $this, 'customUploadDir' ] );
		}

		/** @var array<WpUploadResultData|WP_Error> $results */
		$results = [];

		$overrides = ['test_form' => false];

		foreach ( $files['name'] as $i => $name ) {
			$single_file = [
				'name'     => $files['name'][$i],
				'type'     => $files['type'][$i],
				'tmp_name' => $files['tmp_name'][$i],
				'error'    => $files['error'][$i],
				'size'     => $files['size'][$i],
			];

			/**
			 * @var array{
			 *     file: string,
			 *     url: string,
			 *     type: string
			 * }|array{
			 *     error: string
			 * } $result
			 */
			$result = wp_handle_upload( $single_file, $overrides );

			$results[] = isset( $result['error'] ) ? new WP_Error(
				code: 'upload_error',
				message: $result['error'],
				data: ['status' => 500]
			) : WpUploadResultData::fromArray( $result );
		}

		if ( $use_custom_upload_dir ) {
			$this->uploadDir = null;

			// Remove the filter
			remove_filter( 'upload_dir', [ $this, 'customUploadDir' ] );
		}

		return $results;
	}

	/**
	 * Create a zip archive from a list of paths.
	 *
	 * Fails as a whole (nothing is written) if any path is not a string or falls outside the sandbox.
	 *
	 * @param string[] $paths       List of WP-relative file and directory paths to archive.
	 * @param string   $destination WP-relative path of the destination zip file.
	 *
	 * @return ArchiveResultData|WP_Error
	 */
	public function archive( array $paths, string $destination ): ArchiveResultData|WP_Error
	{
		if ( ! $this->capabilityAllowed( 'make_archive' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to archive files or directories.',
				data: ['status' => 403]
			);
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

		if ( file_exists( $destination ) ) {
			return new WP_Error(
				code: 'archive_exists',
				message: 'Archive already exists.',
				data: ['status' => 409]
			);
		}

		$zip = new ZipArchive();

		if ( $zip->open( $destination, ZipArchive::CREATE ) !== true ) {
			return new WP_Error(
				code: 'zip_failed',
				message: 'Failed to create ZIP file.',
				data: ['status' => 500]
			);
		}

		foreach ( $resolved_paths as $path ) {
			if ( ! $this->wpfs->exists( $path ) ) {
				continue;
			}

			if ( $this->wpfs->is_dir( $path ) ) {
				$this->addDirToZip( $zip, $path, basename( $path ) );
			} else {
				$content = $this->wpfs->get_contents( $path );

				if ( $content !== false ) {
					$zip->addFromString( basename( $path ), $content );
				}
			}
		}

		$zip->close();

		return new ArchiveResultData(
			file: $destination,
			url: wp_upload_dir()['baseurl'] . '/' . basename( $destination ),
			type: 'application/zip',
		);
	}

	private function addDirToZip( ZipArchive $zip, string $dir, string $internalPath ): void
	{
		$list = $this->wpfs->dirlist( $dir );

		if ( ! is_array( $list ) ) return;

		foreach ( $list as $name => $info ) {
			$src = trailingslashit( $dir ) . $name;
			$dst = trailingslashit( $internalPath ) . $name;

			if ( $info['type'] === 'f' ) {
				$content = $this->wpfs->get_contents( $src );

				if ( $content !== false ) {
					$zip->addFromString( $dst, $content );
				}
			} else {
				$zip->addEmptyDir( $dst );
				$this->addDirToZip( $zip, $src, $dst );
			}

		}
	}

	/**
	 * Extract a zip archive to a directory.
	 *
	 * @param string $zipPath     WP-relative path of the zip file.
	 * @param string $destination WP-relative path of the destination directory.
	 *
	 * @return ExtractResultData|WP_Error
	 */
	public function extractArchive( string $zipPath, string $destination ): ExtractResultData|WP_Error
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

		if ( ! $this->capabilityAllowed( 'extract_archive' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to extract archives.',
				data: ['status' => 403]
			);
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

		$tmp     = wp_tempnam( basename( $zipPath ) );
		$content = $this->wpfs->get_contents( $zipPath );

		if ( $content === false || file_put_contents( $tmp, $content ) === false ) {
			return new WP_Error(
				code: 'extract_failed',
				message: 'Failed to copy ZIP to temp.',
				data: ['status' => 500]
			);
		}

		$zip = new ZipArchive();

		if ( $zip->open( $tmp ) !== true ) {
			return new WP_Error(
				code: 'zip_open_failed',
				message: 'Failed to open ZIP file.',
				data: ['status' => 500]
			);
		}

		/** @var FsItemData[] $top_level_items */
		$top_level_items = [];

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entry = $zip->getNameIndex( $i );

			if ( $entry === false ) {
				continue;
			}

			$fullPath = trailingslashit( $destination ) . $entry;

			// Check if this is a top-level item (no parent directory in the path)
			$is_top_level = strpos( trim( $entry, '/' ), '/' ) === false;

			$permsn      = fileperms( $entry );
			$file_size   = filesize( $entry );
			$lastmodunix = filemtime( $entry );

			if ( str_ends_with( $entry, '/' ) ) {
				$this->wpfs->mkdir( $fullPath, FS_CHMOD_DIR, true );

				// Add to top-level items if it's a top-level directory
				if ( $is_top_level ) {
					$top_level_items[] = new FsItemData(
						name: basename( $entry ),
						wppath: $this->fsPathToWpPath( $entry ),
						permsn: $permsn === false ? null : substr( sprintf( '%o', $permsn ), -4 ),
						size: $file_size === false ? null : $file_size,
						lastmodunix: $lastmodunix === false ? null : $lastmodunix,
						type: 'd',
					);
				}
			} else {
				$content = $zip->getFromIndex( $i );
				$this->wpfs->put_contents( $fullPath, $content, FS_CHMOD_FILE );

				// Add to top-level items if it's a top-level file
				if ( $is_top_level ) {
					$top_level_items[] = new FsItemData(
						name: basename( $entry ),
						wppath: $this->fsPathToWpPath( $entry ),
						permsn: $permsn === false ? null : substr( sprintf( '%o', $permsn ), -4 ),
						size: $file_size === false ? null : $file_size,
						lastmodunix: $lastmodunix === false ? null : $lastmodunix,
						type: 'f',
					);
				}
			}
		}

		$zip->close();
		unlink( $tmp );

		return new ExtractResultData(
			dir: $destination,
			items: $top_level_items,
		);
	}

	/**
	 * Change the permissions of a file or directory.
	 *
	 * @param string $path WP-relative path of the file or directory.
	 * @param int|string $mode Octal permission mode. Accepts mode like 0755, 755, '0755', '755'(will be converted to octal).
	 * @param bool $recursive Whether to apply to subdirectories and files.
	 *
	 * @return FsItemData|WP_Error The updated file data when successful, WP_Error otherwise.
	 */
	public function chmod( string $path, int|string $mode, bool $recursive = false ): FsItemData|WP_Error
	{
		if ( ! $this->capabilityAllowed( 'set_chmod' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to set file or directory permissions.',
				data: ['status' => 403]
			);
		}

		if ( $path === '' ) {
			return new WP_Error(
				code: 'invalid_path',
				message: 'No path provided.',
				data: ['status' => 400]
			);
		}

		$path = $this->resolve( $path );

		if ( $path instanceof WP_Error ) {
			return $path;
		}

		if ( ! $this->wpfs->exists( $path ) ) {
			return new WP_Error(
				code: 'not_found',
				message: 'Path does not exist.',
				data: ['status' => 404]
			);
		}

		// Normalize permission mode to octal integer
		if ( is_string( $mode ) ) {
			// '0755' or '755' → 0755
			$mode = octdec( $mode );
		} elseif ( is_int( $mode ) ) {
			if ( $mode <= 777 && $mode < 512 ) {
				// 755 → 0755
				$mode = octdec( (string) $mode );
			}
		}

		// Validate range (0 to 07777)
		if ( $mode < 0 || $mode > 0o7777 ) {
			return new WP_Error(
				code: 'invalid_permission',
				message: "Invalid permission value: $mode",
				data: ['status' => 400]
			);
		}

		$result = $this->wpfs->chmod( $path, $mode, $recursive );

		if ( ! $result ) {
			return new WP_Error(
				code: 'chmod_failed',
				message: 'Failed to change permissions to ' . sprintf( '%04o', $mode ) . '.',
				data: ['status' => 500]
			);
		}

		// return sprintf( '%04o', $mode );
		return new FsItemData(
			name: basename( $path ),
			wppath: $this->fsPathToWpPath( $path ),
			permsn: sprintf( '%04o', $mode ),
			size: null,
			lastmodunix: null,
			type: 'f',
		);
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
	 * (the root itself is `/`). A path outside the root is returned with a leading slash
	 * but otherwise unchanged.
	 *
	 * @param string $fsPath The absolute file system path.
	 * @return string
	 */
	public function fsPathToWpPath( string $fsPath ): string
	{
		$fsPath = untrailingslashit( wp_normalize_path( $fsPath ) );

		foreach ( array_unique( [ $this->basePath, $this->realBasePath ] ) as $root ) {
			if ( $this->isInside( $fsPath, $root ) ) {
				$relative = substr( $fsPath, strlen( $root ) );

				return $relative === '' ? '/' : $relative;
			}
		}

		return '/' . ltrim( $fsPath, '/' );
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
		$url = site_url( $this->fsPathToWpPath( $path ) );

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
		$probe = $path;

		while ( $probe !== $this->basePath && ! file_exists( $probe ) && ! is_link( $probe ) ) {
			$parent = wp_normalize_path( dirname( $probe ) );

			if ( $parent === $probe ) {
				break;
			}

			$probe = $parent;
		}

		$real_probe = realpath( $probe );

		if ( $real_probe !== false && $this->isInside( wp_normalize_path( $real_probe ), $this->realBasePath ) ) {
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

	private function capabilityAllowed( string $feature = 'all' ): bool
	{
		// Override $feature to 'all' for now.
		$feature = 'all';

		if ( ! array_key_exists( $feature, $this->allowedCapabilities ) ) {
			$feature = 'all';
		}

		$capability_required = $this->allowedCapabilities[$feature] ?? 'manage_options';

		return current_user_can( $capability_required );
	}
}
