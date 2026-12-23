<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Api;

use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Services\Capabilities;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

final readonly class ApiRoutes
{
	/**
	 * The route's namespace + version.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * @param string $namespace The API namespace.
	 * @param string $version   The API version.
	 */
	public function __construct(
		private string $namespace = 'file-explorer',
		private string $version = 'v1'
	)
	{
		$this->root = $this->namespace . '/' . $this->version;

		add_action( 'rest_api_init', [ $this, 'handleRestApiInit' ] );
	}

	/**
	 * CORS is left to WordPress core (`rest_send_cors_headers()`); this plugin sends no CORS headers.
	 */
	public function handleRestApiInit(): void
	{
		$this->registerRoutes();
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
				'permission_callback' => $this->permission( Capabilities::LIST ),
				'args'                => [
					'path'           => $this->pathArg(
						description: __( 'Optional relative path (e.g: /wp-content/uploads) to list its content instead of WP root dir.', 'file-explorer' ),
						required: false,
					),
					'include_hidden' => $this->boolArg( __( 'Whether to include hidden ("." prefixed) files and directories.', 'file-explorer' ), default: false ),
					'recursive'      => $this->boolArg( __( 'Whether to include nested directories, down to the maximum depth (filter file_explorer_max_list_depth, default 3). Ignored when depth is sent.', 'file-explorer' ) ),
					'depth'          => [
						'description'       => __( 'How many levels of nested directories to include (0 = none). Clamped to the maximum depth. At most file_explorer_max_list_entries entries (default 5000) are returned; "truncated" is true when that cap is hit. Directories come first, then files, each sorted by name.', 'file-explorer' ),
						'type'              => 'integer',
						'required'          => false,
						'minimum'           => 0,
						'validate_callback' => static fn ( $param ) => ( is_int( $param ) && $param >= 0 ) || ( is_string( $param ) && ctype_digit( $param ) ),
					],
				],
			],
			// Delete a file or folder
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $fs_controller, 'delete' ],
				'permission_callback' => $this->permission( Capabilities::DELETE ),
				'args'                => [
					'path'      => $this->pathArg( __( 'Path (relative to WP root dir) of the file or directory to delete. E.g: /wp-content/docs/doc.pdf. Protected paths (and directories containing them) are refused with 403 protected_path.', 'file-explorer' ) ),
					'recursive' => $this->boolArg( __( 'Whether to delete a non-empty directory with everything inside it (409 directory_not_empty otherwise). Symlinks are removed, never followed.', 'file-explorer' ), default: false ),
				],
			],
		] );

		// Rename a file or directory
		register_rest_route( $this->root, '/files/rename', [
			'methods'             => 'PATCH',
			'callback'            => [ $fs_controller, 'rename' ],
			'permission_callback' => $this->permission( Capabilities::WRITE ),
			'args'                => [
				'path'     => $this->pathArg( __( 'Path (relative to WP root dir) of the file or directory to rename. E.g: /wp-content/docs/doc.pdf', 'file-explorer' ) ),
				'new_name' => [
					'description'       => __( 'The new name for the file or directory (a single segment: "/" and "\\" are refused with 400 invalid_name). It goes through sanitize_file_name(); the response shows the final name. Executable or server-config types (e.g. .php, .htaccess) are refused with 403 blocked_file_type.', 'file-explorer' ),
					'type'              => 'string',
					'required'          => true,
					// Keep the raw value: the service refuses separators before sanitizing.
					'sanitize_callback' => static fn ( $param ) => $param,
					'validate_callback' => fn ( $param ) => is_string( $param ) && trim( $param ) !== '',
				],
			],
		] );

		// Copy a file or folder
		register_rest_route( $this->root, '/files/copy', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'copy' ],
			'permission_callback' => $this->permission( Capabilities::WRITE ),
			'args'                => [
				'path'        => $this->pathArg( __( 'Path (relative to WP root dir) of the file or directory to copy. E.g: /wp-content/docs/doc.pdf', 'file-explorer' ) ),
				'destination' => $this->pathArg( __( 'Destination path for the copy operation. E.g: /wp-content/backups/doc.pdf. Must not be a protected path or create a blocked file type, and must not be the source, inside it or contain it.', 'file-explorer' ) ),
				'overwrite'   => $this->boolArg( __( 'Whether to replace the destination if it exists (a file with a file, a directory with a directory).', 'file-explorer' ), default: false ),
			],
		] );

		// Move a file or folder
		register_rest_route( $this->root, '/files/move', [
			'methods'             => 'PATCH',
			'callback'            => [ $fs_controller, 'move' ],
			'permission_callback' => $this->permission( Capabilities::WRITE ),
			'args'                => [
				'path'        => $this->pathArg( __( 'Path (relative to WP root dir) of the file or directory to move. E.g: /wp-content/docs/doc.pdf', 'file-explorer' ) ),
				'destination' => $this->pathArg( __( 'Destination path (including the new name) for the move operation. E.g: /wp-content/backups/doc.pdf. Must not be a protected path or create a blocked file type, and must not be the source, inside it or contain it.', 'file-explorer' ) ),
				'overwrite'   => $this->boolArg( __( 'Whether to replace the destination if it exists (a file with a file, a directory with a directory).', 'file-explorer' ), default: false ),
			],
		] );

		// Change file permissions
		register_rest_route( $this->root, '/files/chmod', [
			'methods'             => 'PATCH',
			'callback'            => [ $fs_controller, 'chmod' ],
			'permission_callback' => $this->permission( Capabilities::CHMOD ),
			'args'                => [
				'path'      => $this->pathArg( __( 'Path (relative to WP root dir) of the file or directory to change permissions for.', 'file-explorer' ) ),
				'mode'      => $this->modeArg( __( 'Mode of the item itself, e.g. "755" or "0644". Required unless recursive on a directory (or the item\'s type has file_mode / dir_mode). When recursive, also the default dir_mode.', 'file-explorer' ) ),
				'recursive' => $this->boolArg( __( 'Whether to apply permissions to everything inside a directory: directories get dir_mode, files get file_mode. Symlinks are skipped.', 'file-explorer' ), default: false ),
				'file_mode' => $this->modeArg( __( 'Mode of files when recursive. Default FS_CHMOD_FILE (usually 0644).', 'file-explorer' ) ),
				'dir_mode'  => $this->modeArg( __( 'Mode of directories (the target included) when recursive. Default mode, then FS_CHMOD_DIR (usually 0755).', 'file-explorer' ) ),
				'force'     => $this->boolArg( __( 'Apply modes that remove the owner\'s read permission (files) or read/execute permission (directories). Refused with 400 unsafe_permission otherwise.', 'file-explorer' ), default: false ),
			],
		] );

		// Create a directory
		register_rest_route( $this->root, '/files/mkdir', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'createDirectory' ],
			'permission_callback' => $this->permission( Capabilities::WRITE ),
			'args'                => [
				'path' => $this->pathArg( __( 'Path (relative to WP root dir) of the directory to create. Its parent must exist. E.g: /wp-content/uploads/new-folder', 'file-explorer' ) ),
			],
		] );

		register_rest_route( $this->root, '/files/content', [
			// Read a text file
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $fs_controller, 'readContent' ],
				'permission_callback' => $this->permission( Capabilities::READ ),
				'args'                => [
					'path' => $this->pathArg( __( 'Path (relative to WP root dir) of the text file to read. Files that usually hold secrets (e.g. wp-config.php) are refused with 403 protected_path.', 'file-explorer' ) ),
				],
			],
			// Create a text file
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $fs_controller, 'createContent' ],
				'permission_callback' => $this->permission( Capabilities::WRITE ),
				'args'                => [
					'path'    => $this->pathArg( __( 'Path (relative to WP root dir) of the text file to create. It must not exist yet; its parent directory must.', 'file-explorer' ) ),
					'content' => $this->contentArg( __( 'Contents of the new file. Default empty.', 'file-explorer' ), required: false ),
				],
			],
			// Replace the contents of a text file
			[
				'methods'             => 'PUT',
				'callback'            => [ $fs_controller, 'saveContent' ],
				'permission_callback' => $this->permission( Capabilities::WRITE ),
				'args'                => [
					'path'        => $this->pathArg( __( 'Path (relative to WP root dir) of the existing text file to save.', 'file-explorer' ) ),
					'content'     => $this->contentArg( __( 'The new contents, replacing the old ones.', 'file-explorer' ), required: true ),
					'lastmodunix' => [
						'description'       => __( 'The lastmodunix of the file when it was read. If it was modified since, nothing is saved and the answer is 409 file_changed. Without it, the file is always replaced.', 'file-explorer' ),
						'type'              => 'integer',
						'required'          => false,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					],
				],
			],
		] );

		// Download a file
		register_rest_route( $this->root, '/files/download', [
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => [ $fs_controller, 'download' ],
			'permission_callback' => $this->permission( Capabilities::READ ),
			'args'                => [
				'path'   => $this->pathArg( __( 'Path (relative to WP root dir) of the file to download. Files that usually hold secrets (e.g. wp-config.php) are refused with 403 protected_path.', 'file-explorer' ) ),
				'inline' => $this->boolArg( __( 'Whether to show an image, audio or video file instead of downloading it. Ignored for other types.', 'file-explorer' ), default: false ),
			],
		] );

		// Upload a single file
		register_rest_route( $this->root, '/files/upload', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'upload' ],
			'permission_callback' => $this->permission( Capabilities::WRITE ),
			'args'                => [
				'destination' => $this->pathArg( __( 'Custom upload directory path (relative to WP root dir).', 'file-explorer' ), required: false ),
			],
		] );

		// Upload multiple files
		register_rest_route( $this->root, '/files/batch-upload', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'uploadMultiple' ],
			'permission_callback' => $this->permission( Capabilities::WRITE ),
			'args'                => [
				'destination' => $this->pathArg( __( 'Custom upload directory path (relative to WP root dir).', 'file-explorer' ), required: false ),
			],
		] );

		// Create an archive from files and directories
		register_rest_route( $this->root, '/archives', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'archive' ],
			'permission_callback' => $this->permission( Capabilities::WRITE ),
			'args'                => [
				'paths'       => [
					'description'       => __( 'Array of file/folder paths (relative to WP root dir) to archive.', 'file-explorer' ),
					'type'              => 'array',
					'required'          => true,
					'items'             => [
						'type' => 'string',
					],
					'validate_callback' => fn ( $param ) => is_array( $param ) && ! empty( $param ),
				],
				'destination' => $this->pathArg( __( 'Destination zip file path (including the file name) relative to WP root dir.', 'file-explorer' ) ),
			],
		] );

		// Extract a specific archive
		register_rest_route( $this->root, '/archives/extract', [
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => [ $fs_controller, 'extractArchive' ],
			'permission_callback' => $this->permission( Capabilities::WRITE ),
			'args'                => [
				'path'        => $this->pathArg( __( 'Path (relative to WP root dir) of the archive file to extract. E.g: /wp-content/docs/collection.zip', 'file-explorer' ) ),
				'destination' => $this->pathArg( __( 'Destination directory path (relative to WP root dir) for extraction. The whole archive is refused if any entry has a blocked file type or lands on a protected path.', 'file-explorer' ) ),
				'overwrite'   => $this->boolArg( __( 'Whether to overwrite existing files at the destination.', 'file-explorer' ), default: false ),
			],
		] );
	}

	/**
	 * Permission callback for a route, from the same check the service uses (`Capabilities`).
	 *
	 * @param string $operation One of the `Capabilities` operation constants.
	 */
	private function permission( string $operation ): callable
	{
		return Capabilities::permissionCallback( $operation );
	}

	/**
	 * Schema for a WP-root-relative path argument.
	 *
	 * Paths are validated, never rewritten: the raw value reaches the service, whose resolver
	 * is the sandbox check. Running `sanitize_text_field()` here would mangle legitimate names
	 * such as `100% done.txt` or `a  b.txt`.
	 *
	 * @param string $description Argument description.
	 * @param bool   $required    Whether the argument is required. Optional paths also accept null or ''.
	 *
	 * @return array<string, mixed> Argument schema for `register_rest_route()`.
	 */
	private function pathArg( string $description, bool $required = true ): array
	{
		return [
			'description'       => $description,
			'type'              => 'string',
			'required'          => $required,
			// Keep the raw value (WP would otherwise fall back to its schema-based sanitizer).
			'sanitize_callback' => static fn ( $param ) => $param,
			'validate_callback' => static fn ( $param ) => self::isValidPathParam( $param, $required ),
		];
	}

	/**
	 * Whether a request param is acceptable as a path: a string without NUL or control characters.
	 *
	 * @param mixed $param    The raw param value.
	 * @param bool  $required Whether the param is required. If not, null and '' are accepted too.
	 */
	public static function isValidPathParam( mixed $param, bool $required = true ): bool
	{
		if ( ! $required && ( $param === null || $param === '' ) ) {
			return true;
		}

		return is_string( $param )
			&& $param !== ''
			&& preg_match( '/[\x00-\x1F\x7F]/', $param ) !== 1;
	}

	/**
	 * Schema for text contents. The raw value reaches the service: sanitizing would change the file.
	 *
	 * @param string $description Argument description.
	 * @param bool   $required    Whether the argument is required.
	 *
	 * @return array<string, mixed> Argument schema for `register_rest_route()`.
	 */
	private function contentArg( string $description, bool $required ): array
	{
		return [
			'description'       => $description,
			'type'              => 'string',
			'required'          => $required,
			'sanitize_callback' => static fn ( $param ) => $param,
			'validate_callback' => static fn ( $param ) => is_string( $param ),
		];
	}

	/**
	 * Schema for an optional permission mode argument: three octal digits with an optional
	 * leading 0 (no setuid, setgid or sticky bits). The raw value reaches the service, which
	 * validates it again.
	 *
	 * @param string $description Argument description.
	 *
	 * @return array<string, mixed> Argument schema for `register_rest_route()`.
	 */
	private function modeArg( string $description ): array
	{
		return [
			'description'       => $description,
			'type'              => 'string',
			'required'          => false,
			'pattern'           => '^0?[0-7]{3}$',
			'sanitize_callback' => static fn ( $param ) => $param,
			// Enforces `type` and `pattern` from this schema.
			'validate_callback' => 'rest_validate_request_arg',
		];
	}

	/**
	 * Schema for a boolean argument (accepts bool, 1/0 and "1"/"0"/"true"/"false").
	 *
	 * @param string    $description Argument description.
	 * @param bool|null $default     Default value, or null for none.
	 *
	 * @return array<string, mixed> Argument schema for `register_rest_route()`.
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
