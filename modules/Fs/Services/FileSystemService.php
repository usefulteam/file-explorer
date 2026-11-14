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

final class FileSystemService
{
	private readonly WP_Filesystem_Base $wpfs;

	/**
	 * Normalized base path of the WordPress installation but without the trailing slash.
	 *
	 * @var string
	 */
	private readonly string $basePath;

	private readonly string $allowedPath;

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

		/**
		 * We don't need to call realpath here because:
		 * - ABSPATH is already an absolute path defined by WordPress.
		 * - We are not resolving symbolic links or normalizing filesystem-level canonical paths.
		 * - wp_normalize_path() is sufficient to standardize directory separators across platforms.
		 * - realpath() requires the path to exist and can return false if it doesn't, causing unnecessary errors.
		 */
		$this->basePath = rtrim( wp_normalize_path( $basePath ?? ABSPATH ), '/' );

		// For now, $this->basePath is the allowed path (not changeable for now).
		$this->allowedPath = $this->basePath;

		// Only users with 'manage_options' can access the file manager for now.
		$this->allowedCapabilities = [
			'all' => 'manage_options',
		];
	}

	/**
	 * List files and directories in given path.
	 *
	 * @param string $path          Absolute path of the directory to list its children.
	 * @param bool   $includeHidden Optional. Whether to include details of hidden ("." prefixed) files.
	 *                              Default true.
	 * @param bool   $recursive     Optional. Whether to recursively include file details in nested directories.
	 *                              Default false.
	 *
	 * @return WpDirListItemData[]|WP_Error List of files and directories, or WP_Error on failure.
	 */
	public function list(
		string $path,
		bool $includeHidden = true,
		bool $recursive = false
	): array|WP_Error
	{
		if ( empty( $path ) ) {
			return new WP_Error(
				code: 'path_required',
				message: 'Path not provided.',
				data: ['status' => 400]
			);
		}

		$path = wp_normalize_path( $path );
	
		if ( ! $this->capabilityAllowed( 'list_dir' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to list directories.',
				data: ['status' => 403]
			);
		}

		if ( ! $this->pathAllowed( $path ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Path is not within the allowed directory.',
				data: ['status' => 403]
			);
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
	 * @param string $source   Absolute path of the source (file/directory).
	 * @param string $new_name The new name for the source.
	 *
	 * @return FsItemData|WP_Error Data of the renamed item.
	 */
	public function rename( string $source, string $new_name ): FsItemData|WP_Error
	{
		if ( empty( $source ) ) {
			return new WP_Error(
				code: 'source_path_required',
				message: 'Source path not provided',
				data: ['status' => 400]
			);
		}

		$source = wp_normalize_path( $source );

		if ( empty( $new_name ) ) {
			return new WP_Error(
				code: 'new_name_required',
				message: 'New name not provided',
				data: ['status' => 400]
			);
		}

		$new_name = sanitize_file_name( $new_name );

		if ( ! $this->capabilityAllowed( 'rename_file' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to rename files or directories.',
				data: ['status' => 403]
			);
		}

		if ( ! $this->pathAllowed( $source ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Source path is not within the allowed directory.',
				data: ['status' => 403]
			);
		}

		$destination = dirname( $source ) . "/$new_name";
		$destination = wp_normalize_path( $destination );

		if ( ! $this->pathAllowed( $destination ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Destination path is not within the allowed directory.',
				data: ['status' => 403]
			);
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
	 * @param string $path Absolute path of the item (file/directory) to delete.
	 *
	 * @return true|WP_Error
	 */
	public function delete( string $path ): true|WP_Error
	{
		if ( empty( $path ) ) {
			return new WP_Error(
				code: 'path_required',
				message: 'No path provided',
				data: ['status' => 400]
			);
		}

		$path = wp_normalize_path( $path );

		if ( ! $this->capabilityAllowed( 'delete_file' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to delete files or directories.',
				data: ['status' => 403]
			);
		}

		if ( ! $this->pathAllowed( $path ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Path is not within the allowed directory.',
				data: ['status' => 403]
			);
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
	 * @param string          $source      Absolute path of the source (file/directory).
	 * @param string          $destination Absolute path of the copied item. 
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
		if ( empty( $source ) ) {
			return new WP_Error(
				code: 'source_required',
				message: 'No source provided.',
				data: ['status' => 400]
			);
		}

		$source = wp_normalize_path( $source );

		if ( empty( $destination ) ) {
			return new WP_Error(
				code: 'destination_required',
				message: 'No destination provided.',
				data: ['status' => 400]
			);
		}

		$destination = wp_normalize_path( $destination );

		if ( ! $this->capabilityAllowed( 'copy_file' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to copy files or directories.',
				data: ['status' => 403]
			);
		}

		if ( ! $this->pathAllowed( $source ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Source path is not within the allowed directory.',
				data: ['status' => 403]
			);
		}

		if ( ! $this->pathAllowed( $destination ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Destination path is not within the allowed directory.',
				data: ['status' => 403]
			);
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

	public function move(
		string $source,
		string $destination,
		bool $overwrite = false
	): FsItemData|WP_Error
	{
		if ( ! $this->capabilityAllowed( 'move_file' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to move files.',
				data: ['status' => 403]
			);
		}

		if ( ! $this->pathAllowed( $source ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Source path is not within the allowed directory.',
				data: ['status' => 403]
			);
		}

		if ( ! $this->pathAllowed( $destination ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Destination path is not within the allowed directory.',
				data: ['status' => 403]
			);
		}

		if ( empty( $source ) ) {
			return new WP_Error(
				code: 'invalid_source',
				message: 'No source provided.',
				data: ['status' => 400]
			);
		}

		if ( empty( $destination ) ) {
			return new WP_Error(
				code: 'invalid_destination',
				message: 'No destination provided.',
				data: ['status' => 400]
			);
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
	 * @param string|null $destination The destination directory.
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

		if ( !is_null( $destination ) ) {
			if ( ! $this->pathAllowed( $destination ) ) {
				return new WP_Error(
					code: 'unsafe_path',
					message: 'Destination path is not within the allowed directory.',
					data: ['status' => 403]
				);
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
		if ( empty( $this->uploadDir ) ) {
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
	 * @param string|null $destination The destination directory.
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

		if ( !is_null( $destination ) ) {
			if ( ! $this->pathAllowed( $destination ) ) {
				return new WP_Error(
					code: 'unsafe_path',
					message: 'Destination path is not within the allowed directory.',
					data: ['status' => 403]
				);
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
	 * @param string[] $paths List of file and directory paths to archive.
	 * @param string   $destination Path to the destination zip file.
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

		if ( empty( $destination ) ) {
			return new WP_Error(
				code: 'invalid_destination',
				message: 'No destination provided.',
				data: ['status' => 400]
			);
		}

		if ( file_exists( $destination ) ) {
			return new WP_Error(
				code: 'archive_exists',
				message: 'Archive already exists.',
				data: ['status' => 409]
			);
		}

		if ( ! $this->pathAllowed( $destination ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Destination path is not within the allowed directory.',
				data: ['status' => 403]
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

		foreach ( $paths as $path ) {
			if ( empty( $path ) || !is_string( $path ) ) {
				continue;
			}

			if ( ! $this->wpfs->exists( $path ) ) {
				continue;
			}

			if ( ! $this->pathAllowed( $path ) ) {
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
	 * @param string $zipPath Path to the zip file.
	 * @param string $destination Path to the destination directory.
	 *
	 * @return ExtractResultData|WP_Error
	 */
	public function extractArchive( string $zipPath, string $destination ): ExtractResultData|WP_Error
	{
		if ( empty( $zipPath ) ) {
			return new WP_Error(
				code: 'zip_path_required',
				message: 'No ZIP file provided.',
				data: ['status' => 400]
			);
		}

		$zipPath = wp_normalize_path( $zipPath );

		if ( empty( $destination ) ) {
			return new WP_Error(
				code: 'destination_required',
				message: 'No destination provided.',
				data: ['status' => 400]
			);
		}

		$destination = wp_normalize_path( $destination );

		if ( ! $this->capabilityAllowed( 'extract_archive' ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: 'You are not allowed to extract archives.',
				data: ['status' => 403]
			);
		}

		if ( ! $this->pathAllowed( $zipPath ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Zip path is not within the allowed directory.',
				data: ['status' => 403]
			);
		}

		if ( ! $this->pathAllowed( $destination ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Destination path is not within the allowed directory.',
				data: ['status' => 403]
			);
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
	 * @param string $path Path to the file or directory.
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

		if ( empty( $path ) ) {
			return new WP_Error(
				code: 'invalid_path',
				message: 'No path provided.',
				data: ['status' => 400]
			);
		}

		if ( ! $this->pathAllowed( $path ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: 'Path is not within the allowed directory.',
				data: ['status' => 403]
			);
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
	 * Resolves a semi-absolute path (relative to ABSPATH) to an absolute filesystem path.
	 *
	 * Ensures the resolved path is within the WordPress root directory for security.
	 *
	 * @param string $wppath Path relative to the WordPress installation root.
	 *
	 * @return string|WP_Error The resolved absolute path or WP_Error on failure.
	 */
	public function wpPathToFsPath( string $wppath ): string|WP_Error
	{
		$normalized_wppath = $this->ensureHasLeadingSlash( $wppath );

		$full_path = $this->basePath . $normalized_wppath;

		// Resolve realpath and re-normalize
		$realpath = realpath( $full_path );

		// Invalid path: file or directory does not exist.
		if ( $realpath === false ) {
			return new WP_Error(
				code: 'invalid_path',
				message: 'File or directory does not exist.',
				data: ['status' => 404],
			);
		}

		$realpath = wp_normalize_path( $realpath );

		if ( ! str_starts_with( $realpath, $this->basePath ) ) {
			return new WP_Error(
				code: 'invalid_path',
				message: 'Outside of WordPress root.',
				data: ['status' => 400],
			);
		}

		return $realpath;
	}

	/**
	 * Convert absolute file system path to semi-absolute path relative to WP installation dir.
	 *
	 * This will return path with slash at the beginning pf path,
	 * but without trailing slash at the end of path.
	 *
	 * @param string $fsPath The absolute file system path.
	 * @return string 
	 */
	public function fsPathToWpPath( string $fsPath ): string
	{
		$fsPath = wp_normalize_path( $fsPath );

		return untrailingslashit( str_ireplace( $this->basePath, '', $fsPath ) );
	}

	/**
	 * Convert an absolute directory path to a URL.
	 *
	 * @param string $path Absolute file system path or path relative to WP installation root dir.
	 *
	 * @return string|null Corresponding URL, or null if not inside WordPress.
	 */
	private function pathToUrl( string $path ): ?string
	{
		$path = wp_normalize_path( $path );
		
		if ( str_starts_with( $path, $this->basePath ) ) {
			$relative_path = str_replace( $this->basePath, '', $path );
		} else {
			$relative_path = $path;
		}

		$url = site_url( $relative_path );

		// Remove trailing slash if it's not root.
		return untrailingslashit( $url );
	}

	private function pathAllowed( string $path ): bool
	{
		$real_path = realpath( $path ) ?: $path;
		$real_path = wp_normalize_path( $real_path );

		return str_starts_with( $real_path, $this->allowedPath );
	}

	/**
	 * Ensure a path to have leading slash properly.
	 * 
	 * @param string $path The provided path.
	 *
	 * @return string Normalized path with proper loeading slash.
	 */
	private function ensureHasLeadingSlash( string $path ): string
	{
		$normalized_path = '/' . ltrim( wp_normalize_path( $path ), '/' );

		return wp_normalize_path( $normalized_path );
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
