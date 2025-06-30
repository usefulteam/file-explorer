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
	 */
	public function registerRoutes(): void
	{
		$fs_controller = new FileSystemController();

		// List files (optionally in a directory via query param)
		register_rest_route( $this->root, '/files', [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [$fs_controller, 'list'],
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'path' => [
					'description'       => 'Optional relative path (e.g: /wp-content/uploads) to list its content instead of WP root dir.',
					'type'              => 'string',
					'required'          => false,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => $param === null || $param === '' || ( is_string( $param ) && trim( $param ) !== '' ),
				],
				'include_hidden' => [
					'description'       => 'Optionally include details of hidden ("." prefixed) files',
					'type'              => 'boolean',
					'required'          => false,
					'sanitize_callback' => 'rest_sanitize_boolean',
					'validate_callback' => fn( $param ) => is_bool( $param ) || in_array( $param, [ '1', '0', 'true', 'false', 1, 0 ], true ),
				],
				'include_hidden' => [
					'description'       => 'Whether to recursively include file details in nested directories.',
					'type'              => 'boolean',
					'required'          => false,
					'sanitize_callback' => 'rest_sanitize_boolean',
					'validate_callback' => fn( $param ) => is_bool( $param ) || in_array( $param, [ '1', '0', 'true', 'false', 1, 0 ], true ),
				],
			],
		] );

		// Rename a file or directory
		register_rest_route( $this->root, '/files?action=rename', [
			'methods'             => 'PATCH',
			'callback'            => [$fs_controller, 'rename'],
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'path' => [
					'description'       => 'Path (relative to WP root dir) of the file or directory to rename. E.g: /wp-content/docs/doc.pdf',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
				'new_name' => [
					'description'       => 'The new name for the file or directory.',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_file_name',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
			],
		] );

		// Delete a file or folder
		register_rest_route( $this->root, '/files', [
			'methods'             => WP_REST_Server::DELETABLE,
			'callback'            => [$fs_controller, 'delete'],
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'path' => [
					'description'       => 'Path (relative to WP root dir) of the file or directory to delete. E.g: /wp-content/docs/doc.pdf',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
			],
		] );

		// Copy a file or folder
		register_rest_route( $this->root, '/files?action=copy', [
			'methods'             => 'POST',
			'callback'            => [$fs_controller, 'copy'],
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'path' => [
					'description'       => 'Path (relative to WP root dir) of the file or directory to copy. E.g: /wp-content/docs/doc.pdf',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
				'destination' => [
					'description'       => 'Destination path for the copy operation. E.g: /wp-content/backups/doc.pdf',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
				'overwrite' => [
					'description'       => 'Whether to overwrite the destination if it exists.', 
					'type'              => 'boolean',
					'required'          => false,
					'default'           => false,
					'sanitize_callback' => 'rest_sanitize_boolean',
					'validate_callback' => fn( $param ) => is_bool( $param ) || in_array( $param, [ '1', '0', 'true', 'false', 1, 0 ], true ),
				],
			],
		] );

		// Move a file or folder
		register_rest_route( $this->root, '/files?action=move', [
			'methods'             => 'PATCH',
			'callback'            => [$fs_controller, 'move'],
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'path' => [
					'description'       => 'Path (relative to WP root dir) of the file or directory to copy. E.g: /wp-content/docs/doc.pdf',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
				'destination' => [
					'description'       => 'Destination path for the copy operation. E.g: /wp-content/backups/doc.pdf',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
				'overwrite' => [
					'description'       => 'Whether to overwrite the destination if it exists.', 
					'type'              => 'boolean',
					'required'          => false,
					'default'           => false,
					'sanitize_callback' => 'rest_sanitize_boolean',
					'validate_callback' => fn( $param ) => is_bool( $param ) || in_array( $param, [ '1', '0', 'true', 'false', 1, 0 ], true ),
				],
			],
		] );

		// Upload a single file
		register_rest_route( $this->root, '/files?action=upload', [
			'methods'             => 'POST',
			'callback'            => [$fs_controller, 'upload'],
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'destination' => [
					'description'       => 'Custom upload directory path (relative to WP root dir).',
					'type'              => 'string',
					'required'          => false,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => $param === null || $param === '' || ( is_string( $param ) && trim( $param ) !== '' ),
				],
			],
		] );

		// Upload multiple files
		register_rest_route( $this->root, '/files?action=batch-upload', [
			'methods'             => 'POST',
			'callback'            => [$fs_controller, 'uploadMultiple'],
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'destination' => [
					'description'       => 'Custom upload directory path (relative to WP root dir).',
					'type'              => 'string',
					'required'          => false,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => $param === null || $param === '' || ( is_string( $param ) && trim( $param ) !== '' ),
				],
			],
		] );

		// Archive files (assumed to come from request body)
		register_rest_route( $this->root, '/archives?action=create', [
			'methods'             => 'POST',
			'callback'            => [$fs_controller, 'archive'],
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'paths'       => [
					'description'       => 'Array of file/folder paths (relative to WP root dir) to archive.',
					'type'              => 'array',
					'required'          => true,
					'items'             => [
						'type' => 'string',
					],
					'validate_callback' => fn( $param ) => is_array( $param ) && !empty( $param ),
				],
				'destination' => [
					'description'       => 'Destination zip file path (including the file name) relative to WP root dir.',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
			],
		] );

		// Extract a specific archive
		register_rest_route( $this->root, '/archives?action=extract', [
			'methods'             => 'POST',
			'callback'            => [$fs_controller, 'extractArchive'],
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'path' => [
					'description'       => 'Path (relative to WP root dir) of the archive file to extract. E.g: /wp-content/docs/collection.zip',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
				'destination' => [
					'description'       => 'Destination directory path (relative to WP root dir) for extraction.',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
			],
		] );

		// Change file permissions
		register_rest_route( $this->root, '/files?action=chmod', [
			'methods'             => 'PATCH',
			'callback'            => [$fs_controller, 'chmod'],
			'permission_callback' => fn() => current_user_can( 'upload_files' ),
			'args'                => [
				'path' => [
					'description'       => 'Path (relative to WP root dir) of the file or directory to change permissions for.',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
				'mode' => [
					'description'       => 'Permission mode (e.g., 755, 0755) formatted in string.',
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
				'recursive' => [
					'description'       => 'Whether to apply permissions recursively to subdirectories and files.',
					'type'              => 'boolean',
					'required'          => false,
					'default'           => false,
					'sanitize_callback' => 'rest_sanitize_boolean',
					'validate_callback' => fn( $param ) => is_bool( $param ) || in_array( $param, [ '1', '0', 'true', 'false', 1, 0 ], true ),
				],
			],
		] );
	}
}
