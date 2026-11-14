<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Api\Controllers;

use Usefulteam\FileExplorer\Modules\Base\Response\BaseResponse;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\UploadItemResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpDirListItemData;
use Usefulteam\FileExplorer\Modules\Fs\Response\ArchiveResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\ChmodResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\DirListResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\ExtractResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\FsItemResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\UploadMultipleResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\UploadResponse;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * WP REST API controller for managing file system operations.
 *
 * Handles file system interactions through REST endpoints.
 *
 * All paths submitted by clients are WordPress-relative paths (e.g. `/wp-content/uploads`),
 * passed to FileSystemService unchanged. The service resolves them with
 * `FileSystemService::resolve()`, which is the only sandbox check: it rejects traversal above
 * the WordPress root (`ABSPATH`), control characters and symlink escapes.
 *
 * This controller only type-checks request params; it never rewrites paths.
 */
final class FileSystemController extends BaseController
{
	private FileSystemService $fsService;

	/**
	 * @param FileSystemService|null $fsService Optional. Default null (creates one on the global `$wp_filesystem`).
	 */
	public function __construct( ?FileSystemService $fsService = null )
	{
		$this->fsService = $fsService ?? new FileSystemService();
	}

	/**
	 * Get a path param as sent by the client.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @param string          $key     Param name.
	 *
	 * @return string|null The raw path, or null if the param is missing or not a string.
	 */
	private function pathParam( WP_REST_Request $request, string $key ): ?string
	{
		$value = $request->get_param( $key );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Get a permission mode param as sent by the client.
	 *
	 * @return string|null The raw mode (scalars as strings, so the service can echo them), or null if missing.
	 */
	private function modeParam( WP_REST_Request $request, string $key ): ?string
	{
		$value = $request->get_param( $key );

		if ( $value === null ) {
			return null;
		}

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * List files and directories in given path.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<DirListResponse>
	 */
	public function list( WP_REST_Request $request ): WP_REST_Response
	{
		$path           = $this->pathParam( $request, 'path' ) ?? '/';
		$include_hidden = rest_sanitize_boolean( $request->get_param( 'include_hidden' ) );
		$recursive      = rest_sanitize_boolean( $request->get_param( 'recursive' ) );

		$result = $this->fsService->list(
			path: $path,
			includeHidden: $include_hidden,
			recursive: $recursive,
		);

		// WP-relative path of the listed directory, used to build `wppath` (never an absolute path).
		$listed_dir = $result instanceof WP_Error ? null : $this->fsService->resolve( $path );
		$listed_dir = is_string( $listed_dir ) ? $this->fsService->fsPathToWpPath( $listed_dir ) : null;

		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new DirListResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error
					? $result->get_error_message()
					: 'Directory content retrieved successfully.',
				data: $result instanceof WP_Error
					? null
					: array_map(
						fn ( WpDirListItemData $file ) => FsItemData::fromWpDirListItemData( $file, $listed_dir ),
						$result,
					),
			),
			$status,
		);
	}

	/**
	 * Rename a file or directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<FsItemResponse>
	 */
	public function rename( WP_REST_Request $request ): WP_REST_Response
	{
		$source_path = $this->pathParam( $request, 'path' ) ?? '';
		// Passed as sent: the service refuses separators before sanitizing the name.
		$new_name    = $this->pathParam( $request, 'new_name' ) ?? '';

		$result = $this->fsService->rename( $source_path, $new_name );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : 'File or directory renamed successfully.',
				data: $result instanceof WP_Error ? null : $result,
			),
			$status,
		);
	}

	/**
	 * Delete a file or directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<BaseResponse>
	 */
	public function delete( WP_REST_Request $request ): WP_REST_Response
	{
		$path      = $this->pathParam( $request, 'path' ) ?? '';
		$recursive = rest_sanitize_boolean( $request->get_param( 'recursive' ) );

		$result = $this->fsService->delete( $path, $recursive );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new BaseResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : 'File or directory deleted successfully.',
			),
			$status,
		);
	}

	/**
	 * Copy a file or directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<FsItemResponse>
	 */
	public function copy( WP_REST_Request $request ): WP_REST_Response
	{
		$source      = $this->pathParam( $request, 'path' ) ?? '';
		$destination = $this->pathParam( $request, 'destination' ) ?? '';
		$overwrite   = rest_sanitize_boolean( $request->get_param( 'overwrite' ) );

		$result = $this->fsService->copy(
			source: $source,
			destination: $destination,
			overwrite: $overwrite,
		);

		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : 'File or directory copied successfully.',
				data: $result instanceof WP_Error ? null : $result,
			),
			$status,
		);
	}

	/**
	 * Move a file or directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<FsItemResponse>
	 */
	public function move( WP_REST_Request $request ): WP_REST_Response
	{
		$source      = $this->pathParam( $request, 'path' ) ?? '';
		$destination = $this->pathParam( $request, 'destination' ) ?? '';
		$overwrite   = rest_sanitize_boolean( $request->get_param( 'overwrite' ) );

		$result = $this->fsService->move(
			source: $source,
			destination: $destination,
			overwrite: $overwrite,
		);

		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : 'File or directory moved successfully.',
				data: $result instanceof WP_Error ? null : $result,
			),
			$status,
		);
	}

	/**
	 * Upload a file.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<FsItemResponse>
	 */
	public function upload( WP_REST_Request $request ): WP_REST_Response
	{
		$files = $request->get_file_params();
		$file  = isset( $files['file'] ) && is_array( $files['file'] ) ? $files['file'] : null;

		/**
		 * Custom upload directory path (WP-relative).
		 * Null (missing or '') to upload to the default wp_upload_dir().
		 */
		$destination = $this->pathParam( $request, 'destination' );
		$destination = $destination === '' ? null : $destination;

		$result = $this->fsService->upload( $file, $destination );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : 'File uploaded successfully.',
				data: $result instanceof WP_Error
					? null
					// Prevent exposing full path of the uploaded file.
					: FsItemData::fromWpUploadResultData( $result, $this->fsService ),
			),
			$status,
		);
	}

	/**
	 * Upload multiple files.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<UploadMultipleResponse>
	 */
	public function uploadMultiple( WP_REST_Request $request ): WP_REST_Response
	{
		$file_params = $request->get_file_params();
		$files       = isset( $file_params['files'] ) && is_array( $file_params['files'] ) ? $file_params['files'] : [];

		/**
		 * Custom upload directory path (WP-relative).
		 * Null (missing or '') to upload to the default wp_upload_dir().
		 */
		$destination = $this->pathParam( $request, 'destination' );
		$destination = $destination === '' ? null : $destination;

		$result = $this->fsService->uploadMultiple( $files, $destination );

		if ( $result instanceof WP_Error ) {
			return new WP_REST_Response(
				new UploadMultipleResponse(
					success: false,
					message: $result->get_error_message(),
				),
				$this->wpErrorToHttpStatus( $result ),
			);
		}

		// Same order as the service's results.
		$names = array_column( FileSystemService::normalizeUploadedFiles( $files ) ?? [], 'name' );

		/** @var UploadItemResultData[] $items */
		$items  = [];
		$errors = [];

		foreach ( array_values( $result ) as $i => $item ) {
			$items[] = UploadItemResultData::fromResult( (string) ( $names[ $i ] ?? '' ), $item, $this->fsService );

			if ( $item instanceof WP_Error ) {
				$errors[] = $item;
			}
		}

		if ( $errors === [] ) {
			$status  = 200;
			$message = 'All files uploaded successfully.';
		} elseif ( count( $errors ) < count( $items ) ) {
			$status  = 207; // Multi-Status: some uploaded, some failed.
			$message = 'Some files were uploaded successfully.';
		} else {
			$status  = $this->batchErrorStatus( $errors );
			$message = 'No files were uploaded.';
		}

		return new WP_REST_Response(
			new UploadMultipleResponse(
				success: count( $errors ) < count( $items ),
				message: $message,
				data: $items,
			),
			$status,
		);
	}

	/**
	 * Status of a batch upload in which every file failed: their common status if they all
	 * share one, 400 if they're all client errors, 500 otherwise.
	 *
	 * @param WP_Error[] $errors
	 */
	private function batchErrorStatus( array $errors ): int
	{
		$statuses = array_unique( array_map( $this->wpErrorToHttpStatus( ... ), $errors ) );

		if ( count( $statuses ) === 1 ) {
			return (int) reset( $statuses );
		}

		foreach ( $statuses as $status ) {
			if ( $status >= 500 ) {
				return 500;
			}
		}

		return 400;
	}

	/**
	 * Archive files and directories.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<FsItemResponse>
	 */
	public function archive( WP_REST_Request $request ): WP_REST_Response
	{
		$raw_paths = $request->get_param( 'paths' );

		/**
		 * WP-relative paths, passed through unchanged. The service rejects the whole request
		 * if any of them is not a string or is outside the sandbox.
		 *
		 * @var mixed[] $paths
		 */
		$paths = is_array( $raw_paths ) ? array_values( $raw_paths ) : [];

		$destination = $this->pathParam( $request, 'destination' ) ?? '';

		$result = $this->fsService->archive( $paths, $destination );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : 'Files archived successfully.',
				// Prevent exposing full path of the archive.
				data: $result instanceof WP_Error ? null : FsItemData::fromArchiveResultData( $result, $this->fsService ),
			),
			$status,
		);
	}

	/**
	 * Extract a zip archive to a directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<ExtractResponse>
	 */
	public function extractArchive( WP_REST_Request $request ): WP_REST_Response
	{
		$zip_path    = $this->pathParam( $request, 'path' ) ?? '';
		$destination = $this->pathParam( $request, 'destination' ) ?? '';
		$overwrite   = rest_sanitize_boolean( $request->get_param( 'overwrite' ) );

		$result = $this->fsService->extractArchive( $zip_path, $destination, $overwrite );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new ExtractResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : 'Archive extracted successfully.',
				data: $result instanceof WP_Error ? null : $result,
			),
			$status,
		);
	}

	/**
	 * Change the permissions of a file or directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<FsItemResponse>
	 */
	public function chmod( WP_REST_Request $request ): WP_REST_Response
	{
		$path      = $this->pathParam( $request, 'path' ) ?? '';
		$recursive = rest_sanitize_boolean( $request->get_param( 'recursive' ) );
		$force     = rest_sanitize_boolean( $request->get_param( 'force' ) );

		// Modes are passed as sent; the service validates them and echoes invalid ones.
		$result = $this->fsService->chmod(
			path: $path,
			mode: $this->modeParam( $request, 'mode' ),
			recursive: $recursive,
			fileMode: $this->modeParam( $request, 'file_mode' ),
			dirMode: $this->modeParam( $request, 'dir_mode' ),
			force: $force,
		);
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : 'Permissions updated successfully.',
				data: $result instanceof WP_Error ? null : $result,
			),
			$status,
		);
	}
}
