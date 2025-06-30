<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Api\Controllers;

use Usefulteam\FileExplorer\Modules\Base\Response\BaseResponse;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpDirListItemData;
use Usefulteam\FileExplorer\Modules\Fs\Response\ArchiveResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\ChmodResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\DirListResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\ExtractResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\FsItemResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\UploadMultipleResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\WpUploadMultipleResponse;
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
 * All paths submitted by clients are treated as WordPress-relative absolute paths,
 * meaning they are always resolved as being *within* the WordPress installation root
 * (`ABSPATH`), regardless of what the client sends.
 *
 * This ensures clients cannot traverse above or outside the WordPress root,
 * providing a secure sandbox for all file system operations.
 *
 * The FileSystemService handles extra validation, including whether the path is allowed.
 * Therefore, this FileSystemController class only sanitizes the data types
 * and convert user provided path to WordPress-relative absolute path.
 */
final class FileSystemController extends BaseController
{
	private FileSystemService $fsService;

	public function __construct()
	{
		$this->fsService = new FileSystemService();
	}

	/**
	 * Convert arbitrary user provided path to WordPress-relative absolute path.
	 *
	 * All paths submitted by clients are treated as WordPress-relative absolute paths,
	 * meaning they are always resolved as being *within* the WordPress installation root
	 * (`ABSPATH`), regardless of what the client sends.
	 *
	 * Example:
	 * Suppose WordPress is installed at `/var/www/html/wordpress`.
	 *
	 * - A normal request with path `/wp-content/uploads` will resolve to:
	 *   `/var/www/html/wordpress/wp-content/uploads`
	 *
	 * - A malicious request with path `/../../../../etc/passwd` will **not** escape `ABSPATH`.
	 *   Instead, it will resolve to:
	 *   `/var/www/html/wordpress/etc/passwd`
	 *
	 * - Another malicious attempt with `/../../../../etc/nginx/nginx.conf` will also **not** escape.
	 *   It will resolve to:
	 *   `/var/www/html/wordpress/etc/nginx/nginx.conf`
	 *
	 * This ensures clients cannot traverse above or outside the WordPress root,
	 * providing a secure sandbox for all file system operations.
	 *
	 * The FileSystemService handles path validation, including whether the path is allowed.
	 * Therefore, this FileSystemController class only sanitizes the data types.
	 *
	 */
	public function sanitize_wp_relative_path( ?string $path ): string
	{
		$normalized_abspath = rtrim( wp_normalize_path( ABSPATH ), '/' );

		if ( empty( $path ) ) {
			return $normalized_abspath;
		}

		/**
		 * Sanitize the path using WordPress built-in function.
		 *
		 * Remove leading slash if present to treat as relative path.
		 *
		 * Use WordPress wp_normalize_path() to normalize directory separators
		 * and resolve relative path components like '..' and '.'
		 */
		$normalized_path = ltrim( wp_normalize_path( sanitize_text_field( $path ) ), '/' );

		/**
		 * Combine with $normalized_abspath and untrailingslashit
		 * to create the final WordPress-relative absolute path.
		 */
		return untrailingslashit( "$normalized_abspath/$normalized_path" );
	}

	public function none( WP_REST_Request $request ): WP_REST_Response
	{
		return new WP_REST_Response(
			new BaseResponse(
				success: false,
				message: 'Nothing to do here',
			)
		);
	}

	/**
	 * List files and directories in given path.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<DirListResponse>
	 */
	public function list( WP_REST_Request $request ): WP_REST_Response
	{
		$path           = $this->sanitize_wp_relative_path( $request->get_param( 'path' ) );
		$include_hidden = rest_sanitize_boolean( $request->get_param( 'include_hidden' ) );
		$recursive      = rest_sanitize_boolean( $request->get_param( 'recursive' ) );

		$result = $this->fsService->list(
			path: $path,
			includeHidden: $include_hidden,
			recursive: $recursive,
		);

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
						fn ( WpDirListItemData $file ) => FsItemData::fromWpDirListItemData( $file, $path ),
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
		$source_path = $this->sanitize_wp_relative_path( $request->get_param( 'path' ) );
		$new_name    = sanitize_file_name( strval( $request->get_param( 'new_name' ) ) );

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
		$path = $this->sanitize_wp_relative_path( $request->get_param( 'path' ) );

		$result = $this->fsService->delete( $path );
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
		$source      = $this->sanitize_wp_relative_path( $request->get_param( 'path' ) );
		$destination = $this->sanitize_wp_relative_path( $request->get_param( 'destination' ) );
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
		$source      = $this->sanitize_wp_relative_path( $request->get_param( 'path' ) );
		$destination = $this->sanitize_wp_relative_path( $request->get_param( 'destination' ) );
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
		 * Custom upload directory path.
		 * Nullable to allow uploading to default wp_upload_dir().
		 *
		 * @var string|null $destination
		 */
		$destination = $request->get_param( 'destination' );
		$destination = ! empty( $destination ) && is_string( $destination )
			? $this->sanitize_wp_relative_path( $request->get_param( 'destination' ) )
			: null;

		$result = $this->fsService->upload( $file, $destination );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : 'File uploaded successfully.',
				data: $result instanceof WP_Error
					? null
					// Prevent exposing full path of the uploaded file.
					: FsItemData::fromWpUploadResultData( $result ),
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
		$files = $request->get_file_params();

		/**
		 * Custom upload directory path.
		 * Nullable to allow uploading to default wp_upload_dir().
		 *
		 * @var string|null $destination
		 */
		$destination = $request->get_param( 'destination' );
		$destination = ! empty( $destination ) && is_string( $destination )
			? $this->sanitize_wp_relative_path( $request->get_param( 'destination' ) )
			: null;

		$result  = $this->fsService->uploadMultiple( $files, $destination );
		$status  = 200;
		$message = 'All files uploaded successfully.';

		if ( $result instanceof WP_Error ) {
			$status  = $this->wpErrorToHttpStatus( $result );
			$message = $result->get_error_message();
		}

		if ( is_array( $result ) ) {
			$all_errors = array_filter( $result, fn ( $item ) => $item instanceof WP_Error );

			if ( count( $all_errors ) === count( $result ) ) {
				$status  = 500;
				$message = 'Files upload failed.';
			} else {
				// 207 Multi-Status (some successful, some failed)
				$status  = 207;
				$message = 'Some files were uploaded successfully.';
			}
		}

		$wp_multiple_upload_response = new WpUploadMultipleResponse(
			success: ! ( $result instanceof WP_Error ),
			message: $message,
			data: $result,
		);

		return new WP_REST_Response(
			// Prevent exposing full path of the uploaded files.
			UploadMultipleResponse::fromWpUploadMultipleResponse( $wp_multiple_upload_response ),
			$status,
		);
	}

	/**
	 * Archive files and directories.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response<FsItemResponse>
	 */
	public function archive( WP_REST_Request $request ): WP_REST_Response
	{
		$unsanitized_paths = $request->get_param( 'paths' );

		/** @var string[] $paths */
		$paths = [];

		if ( !empty( $unsanitized_paths ) && is_array( $unsanitized_paths ) ) {
			foreach ( $unsanitized_paths as $unsanitized_path ) {
				if ( !is_string( $unsanitized_path ) ) {
					continue;
				}

				$paths[] = $this->sanitize_wp_relative_path( $unsanitized_path );
			}
		}

		$destination = $this->sanitize_wp_relative_path( $request->get_param( 'destination' ) );

		$result = $this->fsService->archive( $paths, $destination );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : 'Files archived successfully.',
				// Prevent exposing full path of the archive.
				data: $result instanceof WP_Error ? null : FsItemData::fromArchiveResultData( $result ),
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
		$zip_path    = $this->sanitize_wp_relative_path( $request->get_param( 'path' ) );
		$destination = $this->sanitize_wp_relative_path( $request->get_param( 'destination' ) );

		$result = $this->fsService->extractArchive( $zip_path, $destination );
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
		$path      = $this->sanitize_wp_relative_path( $request->get_param( 'path' ) );
		$mode      = sanitize_text_field( strval( $request->get_param( 'mode' ) ) );
		$recursive = rest_sanitize_boolean( $request->get_param( 'recursive' ) );

		$result = $this->fsService->chmod( $path, $mode, $recursive );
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
