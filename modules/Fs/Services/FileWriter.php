<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use WP_Error;
use WP_Filesystem_Base;

defined( 'ABSPATH' ) || exit;

/**
 * Creates directories and writes text files for `FileSystemService::createDirectory()`,
 * `createText()` and `saveText()`.
 *
 * Every method returns the absolute path of the written item (for the service to describe).
 */
final readonly class FileWriter
{
	public function __construct(
		private WP_Filesystem_Base $wpfs,
		private PathSandbox $sandbox,
		private PathPolicy $policy,
		private WpConfigEditing $wpConfig,
	)
	{
	}

	/**
	 * Create one directory. Missing parents are not created.
	 *
	 * @param string $path WP-relative path of the new directory.
	 *
	 * @return string|WP_Error Absolute path; or `resolveNew()` errors or 500 `create_failed`.
	 */
	public function createDirectory( string $path ): string|WP_Error
	{
		$dir = $this->resolveNew( $path );

		if ( $dir instanceof WP_Error ) {
			return $dir;
		}

		return $this->wpfs->mkdir( $dir, FS_CHMOD_DIR ) ? $dir : self::createError();
	}

	/**
	 * Create a text file. An existing file is never touched.
	 *
	 * @param string $path    WP-relative path of the new file.
	 * @param string $content Contents, possibly empty.
	 *
	 * @return string|WP_Error Absolute path; or `resolveNew()` / `checkContent()` errors or 500 `create_failed`.
	 */
	public function createText( string $path, string $content ): string|WP_Error
	{
		$file = $this->resolveNew( $path );

		if ( $file instanceof WP_Error ) {
			return $file;
		}

		$denied = $this->checkContent( $content );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		// "x": fails if the file appeared since it was checked, and never follows a symlink.
		if ( ! $this->write( $file, $content, FS_CHMOD_FILE ) ) {
			return self::createError();
		}

		return $file;
	}

	/**
	 * Replace the contents of an existing text file.
	 *
	 * The new contents go to a hidden sibling first, which then replaces the file, so a failed
	 * write (e.g. a full disk) never destroys the old contents. Permissions are kept. A symlink
	 * stays a symlink: the file it points to is replaced.
	 *
	 * Like every replacement, this needs the delete capability as well as write.
	 *
	 * `wp-config.php` can only be saved when `WpConfigEditing` allows it, and must be valid.
	 *
	 * @param string   $path        WP-relative path of the file.
	 * @param string   $content     New contents, possibly empty.
	 * @param int|null $lastModUnix Only save if the file was last modified at this time, so that a
	 *                              change made since it was read isn't lost. Null to save anyway.
	 *
	 * @return string|WP_Error Absolute path; or 400 `path_required` / `not_a_file` / `checkContent()`
	 *                         errors, 403 (authorisation, sandbox, `protected_path`,
	 *                         `blocked_file_type`), 404 `not_found`, 409 `file_changed`,
	 *                         422 `invalid_wp_config` or 500 `save_failed`.
	 */
	public function saveText( string $path, string $content, ?int $lastModUnix = null ): string|WP_Error
	{
		$file = $this->resolveWritable( $path );

		if ( $file instanceof WP_Error ) {
			return $file;
		}

		$is_wp_config = $this->wpConfig->allows( $file );

		$denied = PathPolicy::firstError(
			Capabilities::check( Capabilities::DELETE ),
			$is_wp_config ? true : $this->policy->checkModify( $file ),
		);

		if ( $denied !== null ) {
			return $denied;
		}

		if ( $this->wpfs->is_dir( $file ) ) {
			return new WP_Error(
				code: 'not_a_file',
				message: __( 'The path is a directory, not a file.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		if ( ! $this->wpfs->is_file( $file ) ) {
			return new WP_Error(
				code: 'not_found',
				message: __( 'File not found.', 'file-explorer' ),
				data: ['status' => 404]
			);
		}

		// The file that is really written: `$file` may be a symlink or a Windows short name (8.3).
		$target = FileReader::realFile( $file );

		$denied = PathPolicy::firstError(
			$target === false || $is_wp_config ? true : $this->policy->checkCreate( $target ),
			$this->checkContent( $content ),
			$is_wp_config ? WpConfigEditing::check( $content ) : true,
		);

		if ( $denied !== null ) {
			return $denied;
		}

		clearstatcache( true, $file );

		if ( $lastModUnix !== null && @filemtime( $file ) !== $lastModUnix ) {
			return new WP_Error(
				code: 'file_changed',
				message: __( 'The file was changed by someone else since you opened it.', 'file-explorer' ),
				data: ['status' => 409]
			);
		}

		// The read-only flag is respected, although replacing the file would get around it.
		if ( $target === false || ! $this->wpfs->is_writable( $target ) || ! $this->replace( $target, $content ) ) {
			return new WP_Error(
				code: 'save_failed',
				message: __( 'Failed to save the file. Check its permissions.', 'file-explorer' ),
				data: ['status' => 500]
			);
		}

		if ( $is_wp_config ) {
			// Otherwise the old version may keep running for a while.
			wp_opcache_invalidate( $target, true );
		}

		return $file;
	}

	/**
	 * Resolve the path of an item to create: it must not exist, and its parent must.
	 *
	 * @return string|WP_Error Absolute path; or `resolveWritable()` errors, 400 `invalid_name`, 404
	 *                         `destination_not_found` or 409 `target_exists`.
	 */
	private function resolveNew( string $path ): string|WP_Error
	{
		// On Windows, `a.txt:b` is a hidden stream of `a.txt` instead of a file.
		if ( PHP_OS_FAMILY === 'Windows' && str_contains( $path, ':' ) ) {
			return new WP_Error(
				code: 'invalid_name',
				message: __( 'The name contains a character that is not allowed.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$item = $this->resolveWritable( $path );

		if ( $item instanceof WP_Error ) {
			return $item;
		}

		if ( $this->wpfs->exists( $item ) || is_link( $item ) ) {
			return new WP_Error(
				code: 'target_exists',
				message: __( 'Target path already exists.', 'file-explorer' ),
				data: ['status' => 409]
			);
		}

		if ( ! $this->wpfs->is_dir( wp_normalize_path( dirname( $item ) ) ) ) {
			return new WP_Error(
				code: 'destination_not_found',
				message: __( 'The destination directory does not exist.', 'file-explorer' ),
				data: ['status' => 404]
			);
		}

		return $item;
	}

	/**
	 * Authorise a write, resolve its path and apply the path policy.
	 *
	 * @return string|WP_Error Absolute path; or 400 `path_required` or 403 (authorisation, sandbox,
	 *                         `protected_path`, `blocked_file_type`).
	 */
	private function resolveWritable( string $path ): string|WP_Error
	{
		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		if ( $path === '' ) {
			return new WP_Error(
				code: 'path_required',
				message: __( 'No path provided', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$item = $this->sandbox->resolve( $path );

		if ( $item instanceof WP_Error ) {
			return $item;
		}

		if ( $this->wpConfig->allows( $item ) ) {
			return $item;
		}

		$denied = $this->policy->checkCreate( $item );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		// Never blindly write a file that can't be read back (e.g. `.env`).
		return $this->policy->checkReadInto( $item ) instanceof WP_Error ? FileReader::secretError( $item ) : $item;
	}

	/**
	 * @return true|WP_Error 413 `file_too_large` or 400 `invalid_content` (not UTF-8 text).
	 */
	private function checkContent( string $content ): true|WP_Error
	{
		$max = FileReader::maxTextBytes();

		if ( strlen( $content ) > $max ) {
			return FileReader::tooLargeError( $max );
		}

		return FileReader::isText( $content ) ? true : new WP_Error(
			code: 'invalid_content',
			message: __( 'The content must be UTF-8 text without NUL characters.', 'file-explorer' ),
			data: ['status' => 400]
		);
	}

	/**
	 * Replace `$file` with a completely written sibling.
	 */
	private function replace( string $file, string $content ): bool
	{
		$perms = @fileperms( $file );
		$temp  = dirname( $file ) . '/.fe-save-' . bin2hex( random_bytes( 6 ) )
			// If a crash leaves it behind, PHP code (`wp-config.php`) must not be served as text.
			. ( str_ends_with( strtolower( $file ), '.php' ) ? '.php' : '.tmp' );

		if ( ! $this->write( $temp, $content, $perms === false ? FS_CHMOD_FILE : $perms & 0o777 ) ) {
			return false;
		}

		// Not `$wpfs->move()`: it deletes the old file first, so it isn't atomic.
		if ( @rename( $temp, $file ) ) {
			return true;
		}

		@unlink( $temp );

		return false;
	}

	/**
	 * Write a file that must not exist yet. A partial file is removed.
	 */
	private function write( string $file, string $content, int $mode ): bool
	{
		$handle = @fopen( $file, 'xb' );

		if ( $handle === false ) {
			return false;
		}

		// Before writing, so that the contents of a private file are never readable by others.
		$this->wpfs->chmod( $file, $mode );

		$written = @fwrite( $handle, $content );
		$closed  = fclose( $handle );

		if ( $written !== strlen( $content ) || ! $closed ) {
			@unlink( $file );

			return false;
		}

		return true;
	}

	private static function createError(): WP_Error
	{
		return new WP_Error(
			code: 'create_failed',
			message: __( 'Failed to create the file or directory.', 'file-explorer' ),
			data: ['status' => 500]
		);
	}
}
