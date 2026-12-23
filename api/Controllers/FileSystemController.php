<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Api\Controllers;

use Usefulteam\FileExplorer\Modules\Base\Response\BaseResponse;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\UploadItemResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpDirListItemData;
use Usefulteam\FileExplorer\Modules\Fs\Response\DirListResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\ExtractResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\FileContentResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\FsItemResponse;
use Usefulteam\FileExplorer\Modules\Fs\Response\UploadMultipleResponse;
use Usefulteam\FileExplorer\Modules\Fs\Services\DownloadStreamer;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * WP REST API controller for managing file system operations.
 *
 * Handles file system interactions through REST endpoints.
 *
 * All paths submitted by clients are WordPress-relative paths (e.g. `/wp-content/uploads`),
 * passed to FileSystemService unchanged. The service resolves them with
 * `PathSandbox::resolve()`, which is the only sandbox check: it rejects traversal above
 * the WordPress root (`ABSPATH`), control characters and symlink escapes.
 *
 * This controller only type-checks request params; it never rewrites paths.
 *
 * Constructing it is cheap (routes are registered on every REST request): the service, which
 * loads `wp-admin/includes/file.php` and initialises `WP_Filesystem`, is only built when an
 * endpoint runs. Without direct filesystem access, every endpoint returns 503
 * `filesystem_unavailable`.
 */
final class FileSystemController extends BaseController
{
	private ?FileSystemService $fsService;

	/**
	 * Why the service couldn't be built, once `fs()` failed.
	 */
	private ?WP_Error $fsError = null;

	/**
	 * @param FileSystemService|null $fsService Optional. Default null (built on first use with
	 *                                          `FileSystemService::fromWordPress()`).
	 */
	public function __construct( ?FileSystemService $fsService = null )
	{
		$this->fsService = $fsService;
	}

	/**
	 * The filesystem service, built on first use.
	 *
	 * @return FileSystemService|WP_Error 503 `filesystem_unavailable` without direct filesystem access.
	 */
	private function fs(): FileSystemService|WP_Error
	{
		if ( $this->fsService === null && $this->fsError === null ) {
			$service = FileSystemService::fromWordPress();

			if ( $service instanceof WP_Error ) {
				$this->fsError = $service;
			} else {
				$this->fsService = $service;
			}
		}

		return $this->fsService ?? $this->fsError ?? FileSystemService::unavailableError();
	}

	/**
	 * Response of an endpoint whose service couldn't be built (see `fs()`).
	 *
	 * @return WP_REST_Response Body: BaseResponse.
	 */
	private function unavailableResponse( WP_Error $error ): WP_REST_Response
	{
		return new WP_REST_Response(
			new BaseResponse(
				success: false,
				message: $error->get_error_message(),
			),
			$this->wpErrorToHttpStatus( $error ),
		);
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
	 * Get a boolean param (`rest_sanitize_boolean()` semantics; missing or non-scalar means false).
	 */
	private function boolParam( WP_REST_Request $request, string $key ): bool
	{
		$value = $request->get_param( $key );

		return is_bool( $value ) || is_string( $value ) || is_int( $value )
			? rest_sanitize_boolean( $value )
			: false;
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
	 * @return WP_REST_Response Body: DirListResponse.
	 */
	public function list( WP_REST_Request $request ): WP_REST_Response
	{
		$path           = $this->pathParam( $request, 'path' ) ?? '/';
		$include_hidden = $this->boolParam( $request, 'include_hidden' );
		$recursive      = $this->boolParam( $request, 'recursive' );
		$depth          = $request->get_param( 'depth' );
		$depth          = is_int( $depth ) || ( is_string( $depth ) && ctype_digit( $depth ) ) ? (int) $depth : null;

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$result = $fs->list(
			path: $path,
			includeHidden: $include_hidden,
			recursive: $recursive,
			depth: $depth,
		);

		// WP-relative path of the listed directory, used to build `wppath` (never an absolute path).
		$listed_dir = $result instanceof WP_Error ? null : $fs->resolve( $path );
		$listed_dir = is_string( $listed_dir ) ? $fs->fsPathToWpPath( $listed_dir ) : null;

		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new DirListResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error
					? $result->get_error_message()
					: __( 'Directory content retrieved successfully.', 'file-explorer' ),
				data: $result instanceof WP_Error
					? null
					: array_map(
						fn ( WpDirListItemData $file ) => FsItemData::fromWpDirListItemData( $file, $listed_dir ),
						$result->items,
					),
				truncated: ! ( $result instanceof WP_Error ) && $result->truncated,
			),
			$status,
		);
	}

	/**
	 * Rename a file or directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: FsItemResponse.
	 */
	public function rename( WP_REST_Request $request ): WP_REST_Response
	{
		$source_path = $this->pathParam( $request, 'path' ) ?? '';
		// Passed as sent: the service refuses separators before sanitizing the name.
		$new_name    = $this->pathParam( $request, 'new_name' ) ?? '';

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$result = $fs->rename( $source_path, $new_name );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : __( 'File or directory renamed successfully.', 'file-explorer' ),
				data: $result instanceof WP_Error ? null : $result,
			),
			$status,
		);
	}

	/**
	 * Delete a file or directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: BaseResponse.
	 */
	public function delete( WP_REST_Request $request ): WP_REST_Response
	{
		$path      = $this->pathParam( $request, 'path' ) ?? '';
		$recursive = $this->boolParam( $request, 'recursive' );

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$result = $fs->delete( $path, $recursive );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new BaseResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : __( 'File or directory deleted successfully.', 'file-explorer' ),
			),
			$status,
		);
	}

	/**
	 * Copy a file or directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: FsItemResponse.
	 */
	public function copy( WP_REST_Request $request ): WP_REST_Response
	{
		$source      = $this->pathParam( $request, 'path' ) ?? '';
		$destination = $this->pathParam( $request, 'destination' ) ?? '';
		$overwrite   = $this->boolParam( $request, 'overwrite' );

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$result = $fs->copy(
			source: $source,
			destination: $destination,
			overwrite: $overwrite,
		);

		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : __( 'File or directory copied successfully.', 'file-explorer' ),
				data: $result instanceof WP_Error ? null : $result,
			),
			$status,
		);
	}

	/**
	 * Move a file or directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: FsItemResponse.
	 */
	public function move( WP_REST_Request $request ): WP_REST_Response
	{
		$source      = $this->pathParam( $request, 'path' ) ?? '';
		$destination = $this->pathParam( $request, 'destination' ) ?? '';
		$overwrite   = $this->boolParam( $request, 'overwrite' );

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$result = $fs->move(
			source: $source,
			destination: $destination,
			overwrite: $overwrite,
		);

		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : __( 'File or directory moved successfully.', 'file-explorer' ),
				data: $result instanceof WP_Error ? null : $result,
			),
			$status,
		);
	}

	/**
	 * Create a directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: FsItemResponse.
	 */
	public function createDirectory( WP_REST_Request $request ): WP_REST_Response
	{
		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		return $this->itemResponse(
			$fs->createDirectory( $this->pathParam( $request, 'path' ) ?? '' ),
			__( 'Directory created successfully.', 'file-explorer' ),
		);
	}

	/**
	 * Create a text file.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: FsItemResponse.
	 */
	public function createContent( WP_REST_Request $request ): WP_REST_Response
	{
		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$content = $request->get_param( 'content' );

		return $this->itemResponse(
			$fs->createText( $this->pathParam( $request, 'path' ) ?? '', is_string( $content ) ? $content : '' ),
			__( 'File created successfully.', 'file-explorer' ),
		);
	}

	/**
	 * Replace the contents of a text file.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: FsItemResponse.
	 */
	public function saveContent( WP_REST_Request $request ): WP_REST_Response
	{
		$content = $request->get_param( 'content' );

		// Never empty a file because the content is missing or malformed.
		if ( ! is_string( $content ) ) {
			return new WP_REST_Response(
				new FsItemResponse( success: false, message: __( 'No content provided.', 'file-explorer' ) ),
				400,
			);
		}

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$last_mod = $request->get_param( 'lastmodunix' );

		return $this->itemResponse(
			$fs->saveText(
				path: $this->pathParam( $request, 'path' ) ?? '',
				content: $content,
				lastModUnix: is_numeric( $last_mod ) ? (int) $last_mod : null,
			),
			__( 'File saved successfully.', 'file-explorer' ),
		);
	}

	/**
	 * Read a text file.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: FileContentResponse.
	 */
	public function readContent( WP_REST_Request $request ): WP_REST_Response
	{
		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$result = $fs->readText( $this->pathParam( $request, 'path' ) ?? '' );

		return new WP_REST_Response(
			new FileContentResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : __( 'File read successfully.', 'file-explorer' ),
				data: $result instanceof WP_Error ? null : $result,
			),
			$result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200,
		);
	}

	/**
	 * Download a file, or show an image, audio or video file inline.
	 *
	 * The bytes don't fit in a JSON response: the returned one carries the status and headers, and
	 * the body is streamed when WordPress is about to send that same response.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: the file, or BaseResponse on failure.
	 */
	public function download( WP_REST_Request $request ): WP_REST_Response
	{
		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$file = $fs->download( $this->pathParam( $request, 'path' ) ?? '' );

		if ( $file instanceof WP_Error ) {
			return $this->unavailableResponse( $file );
		}

		$streamer = new DownloadStreamer(
			$file,
			$this->boolParam( $request, 'inline' ),
			$request->get_header( 'range' ),
			$request->get_header( 'if_range' ),
		);

		$response = new WP_REST_Response( null, $streamer->status, $streamer->headers );

		add_filter(
			'rest_pre_serve_request',
			static function ( mixed $served, mixed $result, mixed $served_request ) use ( $response, $streamer ): mixed {
				if ( $served || $result !== $response ) {
					return $served;
				}

				if ( ! $served_request instanceof WP_REST_Request || $served_request->get_method() !== 'HEAD' ) {
					$streamer->send();
				}

				return true;
			},
			10,
			3,
		);

		return $response;
	}

	/**
	 * @param FsItemData|WP_Error $result  Result of a service call.
	 * @param string              $message Message on success.
	 */
	private function itemResponse( FsItemData|WP_Error $result, string $message ): WP_REST_Response
	{
		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : $message,
				data: $result instanceof WP_Error ? null : $result,
			),
			$result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200,
		);
	}

	/**
	 * Upload a file.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: FsItemResponse.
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

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$result = $fs->upload( $file, $destination );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : __( 'File uploaded successfully.', 'file-explorer' ),
				data: $result instanceof WP_Error
					? null
					// Prevent exposing full path of the uploaded file.
					: $fs->resultItemData( $result ),
			),
			$status,
		);
	}

	/**
	 * Upload multiple files.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: UploadMultipleResponse.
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

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$result = $fs->uploadMultiple( $files, $destination );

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
			$items[] = UploadItemResultData::fromResult(
				(string) ( $names[ $i ] ?? '' ),
				// Never expose the absolute path of the uploaded file.
				$item instanceof WP_Error ? $item : $fs->resultItemData( $item ),
			);

			if ( $item instanceof WP_Error ) {
				$errors[] = $item;
			}
		}

		if ( $errors === [] ) {
			$status  = 200;
			$message = __( 'All files uploaded successfully.', 'file-explorer' );
		} elseif ( count( $errors ) < count( $items ) ) {
			$status  = 207; // Multi-Status: some uploaded, some failed.
			$message = __( 'Some files were uploaded successfully.', 'file-explorer' );
		} else {
			$status  = $this->batchErrorStatus( $errors );
			$message = __( 'No files were uploaded.', 'file-explorer' );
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
	 * @return WP_REST_Response Body: FsItemResponse.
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

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$result = $fs->archive( $paths, $destination );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new FsItemResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : __( 'Files archived successfully.', 'file-explorer' ),
				// Prevent exposing full path of the archive.
				data: $result instanceof WP_Error ? null : $fs->resultItemData( $result ),
			),
			$status,
		);
	}

	/**
	 * Extract a zip archive to a directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: ExtractResponse.
	 */
	public function extractArchive( WP_REST_Request $request ): WP_REST_Response
	{
		$zip_path    = $this->pathParam( $request, 'path' ) ?? '';
		$destination = $this->pathParam( $request, 'destination' ) ?? '';
		$overwrite   = $this->boolParam( $request, 'overwrite' );

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		$result = $fs->extractArchive( $zip_path, $destination, $overwrite );
		$status = $result instanceof WP_Error ? $this->wpErrorToHttpStatus( $result ) : 200;

		return new WP_REST_Response(
			new ExtractResponse(
				success: ! ( $result instanceof WP_Error ),
				message: $result instanceof WP_Error ? $result->get_error_message() : __( 'Archive extracted successfully.', 'file-explorer' ),
				data: $result instanceof WP_Error ? null : $result,
			),
			$status,
		);
	}

	/**
	 * Change the permissions of a file or directory.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return WP_REST_Response Body: FsItemResponse.
	 */
	public function chmod( WP_REST_Request $request ): WP_REST_Response
	{
		$path      = $this->pathParam( $request, 'path' ) ?? '';
		$recursive = $this->boolParam( $request, 'recursive' );
		$force     = $this->boolParam( $request, 'force' );

		$fs = $this->fs();

		if ( $fs instanceof WP_Error ) {
			return $this->unavailableResponse( $fs );
		}

		// Modes are passed as sent; the service validates them and echoes invalid ones.
		$result = $fs->chmod(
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
				message: $result instanceof WP_Error ? $result->get_error_message() : __( 'Permissions updated successfully.', 'file-explorer' ),
				data: $result instanceof WP_Error ? null : $result,
			),
			$status,
		);
	}
}
