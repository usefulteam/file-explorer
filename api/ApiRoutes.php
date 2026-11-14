<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Api;

use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use WP_REST_Server;

final readonly class ApiRoutes
{
	/**
	 * The route's namespace + version.
	 *
	 * @var string
	 */
	private readonly string $root;

	/**
	 * @param string $namespace The API namespace.
	 * @param string $version   The API version.
	 */
	public function __construct(
		private readonly string $namespace = 'file-explorer',
		private readonly string $version = 'v1'
	)
	{
		$this->root = $this->namespace . '/' . $this->version;

		add_action( 'rest_api_init', [ $this, 'handleRestApiInit' ] );
	}

	public function handleRestApiInit(): void
	{
		$this->addCorsSupport();
		$this->registerRoutes();
	}

	/**
	 * Add CORs suppot to the request.
	 */
	public function addCorsSupport(): void
	{
		$allowed_headers = 'X-Requested-With, X-WP-Nonce, Content-Type, Content-Disposition, Accept, Origin, Authorization, Cookie';

		header( sprintf( 'Access-Control-Allow-Headers: %s', $allowed_headers ) );

		header( 'Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS' );
		header( 'Access-Control-Allow-Credentials: true' );
		header( 'Access-Control-Expose-Headers: X-WP-Total, X-WP-TotalPages, Link, Content-Disposition' );
		header( 'Access-Control-Allow-Origin: ' . site_url() );
	}

	/**
	 * Register REST API routes.
	 *
	 * Route strings are regexes matched against the request path only (never the query string),
	 * so each action gets its own sub-path.
	 */
	public function registerRoutes(): void
	{
		$fs_controller = new FileSystemController();

		register_rest_route( $this->root, '/files', [
			// List files (optionally in a directory via query param)
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $fs_controller, 'list' ],
				'permission_callback' => $this->permission(),
				'args'                => [
					'path'           => $this->pathArg(
						description: 'Optional relative path (e.g: /wp-content/uploads) to list its content instead of WP root dir.',
						required: false,
					),
					'include_hidden' => $this->boolArg( 'Optionally include details of hidden ("." prefixed) files.' ),
					'recursive'      => $this->boolArg( 'Whether to recursively include file details in nested directories.' ),
				],
			],
			// Delete a file or folder
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $fs_controller, 'delete' ],
				'permission_callback' => $this->permission(),
				'args'                => [
					'path' => $this->pathArg( 'Path (relative to WP root dir) of the file or directory to delete. E.g: /wp-content/docs/doc.pdf' ),
				],
			],
		] );

		// Rename a file or directory
		register_rest_route( $this->root, '/files/rename', [
			'methods'             => 'PATCH',
			'callback'            => [ $fs_controller, 'rename' ],
			'permission_callback' => $this->permission(),
			'args'                => [
				'path'     => $this->pathArg( 'Path (relative to WP root dir) of the file or directory to rename. E.g: /wp-content/docs/doc.pdf' ),
				'new_name' => [
					'description'       => 'The new name for the file or directory.',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_file_name',
					'validate_callback' => fn ( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
			],
		] );

		// Copy a file or folder
		register_rest_route( $this->root, '/files/copy', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'copy' ],
			'permission_callback' => $this->permission(),
			'args'                => [
				'path'        => $this->pathArg( 'Path (relative to WP root dir) of the file or directory to copy. E.g: /wp-content/docs/doc.pdf' ),
				'destination' => $this->pathArg( 'Destination path for the copy operation. E.g: /wp-content/backups/doc.pdf' ),
				'overwrite'   => $this->boolArg( 'Whether to overwrite the destination if it exists.', default: false ),
			],
		] );

		// Move a file or folder
		register_rest_route( $this->root, '/files/move', [
			'methods'             => 'PATCH',
			'callback'            => [ $fs_controller, 'move' ],
			'permission_callback' => $this->permission(),
			'args'                => [
				'path'        => $this->pathArg( 'Path (relative to WP root dir) of the file or directory to move. E.g: /wp-content/docs/doc.pdf' ),
				'destination' => $this->pathArg( 'Destination path (including the new name) for the move operation. E.g: /wp-content/backups/doc.pdf' ),
				'overwrite'   => $this->boolArg( 'Whether to overwrite the destination if it exists.', default: false ),
			],
		] );

		// Change file permissions
		register_rest_route( $this->root, '/files/chmod', [
			'methods'             => 'PATCH',
			'callback'            => [ $fs_controller, 'chmod' ],
			'permission_callback' => $this->permission(),
			'args'                => [
				'path'      => $this->pathArg( 'Path (relative to WP root dir) of the file or directory to change permissions for.' ),
				'mode'      => [
					'description'       => 'Permission mode (e.g., 755, 0755) formatted in string.',
					'type'              => 'string',
					'required'          => true,
					'pattern'           => '^0?[0-7]{3}$',
					'sanitize_callback' => 'sanitize_text_field',
					// Enforces `type` and `pattern` from this schema.
					'validate_callback' => 'rest_validate_request_arg',
				],
				'recursive' => $this->boolArg( 'Whether to apply permissions recursively to subdirectories and files.', default: false ),
			],
		] );

		// Upload a single file
		register_rest_route( $this->root, '/files/upload', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'upload' ],
			'permission_callback' => $this->permission(),
			'args'                => [
				'destination' => $this->pathArg( 'Custom upload directory path (relative to WP root dir).', required: false ),
			],
		] );

		// Upload multiple files
		register_rest_route( $this->root, '/files/batch-upload', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'uploadMultiple' ],
			'permission_callback' => $this->permission(),
			'args'                => [
				'destination' => $this->pathArg( 'Custom upload directory path (relative to WP root dir).', required: false ),
			],
		] );

		// Create an archive from files and directories
		register_rest_route( $this->root, '/archives', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'archive' ],
			'permission_callback' => $this->permission(),
			'args'                => [
				'paths'       => [
					'description'       => 'Array of file/folder paths (relative to WP root dir) to archive.',
					'type'              => 'array',
					'required'          => true,
					'items'             => [
						'type' => 'string',
					],
					'validate_callback' => fn ( $param ) => is_array( $param ) && ! empty( $param ),
				],
				'destination' => $this->pathArg( 'Destination zip file path (including the file name) relative to WP root dir.' ),
			],
		] );

		// Extract a specific archive
		register_rest_route( $this->root, '/archives/extract', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'extractArchive' ],
			'permission_callback' => $this->permission(),
			'args'                => [
				'path'        => $this->pathArg( 'Path (relative to WP root dir) of the archive file to extract. E.g: /wp-content/docs/collection.zip' ),
				'destination' => $this->pathArg( 'Destination directory path (relative to WP root dir) for extraction.' ),
			],
		] );
	}

	/**
	 * Permission callback shared by every route.
	 */
	private function permission(): callable
	{
		return fn () => current_user_can( 'upload_files' );
	}

	/**
	 * Schema for a WP-root-relative path argument.
	 *
	 * @param string $description Argument description.
	 * @param bool   $required    Whether the argument is required. Optional paths also accept null or ''.
	 */
	private function pathArg( string $description, bool $required = true ): array
	{
		return [
			'description'       => $description,
			'type'              => 'string',
			'required'          => $required,
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => $required
				? fn ( $param ) => is_string( $param ) && trim( $param ) !== ''
				: fn ( $param ) => $param === null || $param === '' || ( is_string( $param ) && trim( $param ) !== '' ),
		];
	}

	/**
	 * Schema for a boolean argument (accepts bool, 1/0 and "1"/"0"/"true"/"false").
	 *
	 * @param string    $description Argument description.
	 * @param bool|null $default     Default value, or null for none.
	 */
	private function boolArg( string $description, ?bool $default = null ): array
	{
		$arg = [
			'description'       => $description,
			'type'              => 'boolean',
			'required'          => false,
			'sanitize_callback' => 'rest_sanitize_boolean',
			'validate_callback' => fn ( $param ) => is_bool( $param ) || in_array( $param, [ '1', '0', 'true', 'false', 1, 0 ], true ),
		];

		if ( $default !== null ) {
			$arg['default'] = $default;
		}

		return $arg;
	}
}
