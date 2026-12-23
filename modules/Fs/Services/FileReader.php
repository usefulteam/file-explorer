<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use Usefulteam\FileExplorer\Modules\Fs\Dto\DownloadData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FileContentData;
use WP_Error;
use WP_Filesystem_Base;

defined( 'ABSPATH' ) || exit;

/**
 * Reads file contents for `FileSystemService::readText()` and `FileSystemService::download()`.
 *
 * Files that usually hold secrets (`PathPolicy::isSecretFile()`: `wp-config.php`, `.env` and their
 * variants) can't be read, for the same reason they can't be copied or archived. The site owner can
 * make an exception for the root's own `wp-config.php` (`WpConfigEditing`).
 */
final readonly class FileReader
{
	/** Default of the `file_explorer_max_text_bytes` filter. */
	public const int DEFAULT_MAX_TEXT_BYTES = 2 * 1024 * 1024;

	public function __construct(
		private WP_Filesystem_Base $wpfs,
		private PathSandbox $sandbox,
		private PathPolicy $policy,
		private WpConfigEditing $wpConfig,
	)
	{
	}

	/**
	 * Read a whole text file.
	 *
	 * @param string $path WP-relative path of the file.
	 *
	 * @return FileContentData|WP_Error `resolveFile()` errors, 413 `file_too_large`, 422 `not_text`
	 *                                  (binary, or not valid UTF-8) or 500 `read_failed`.
	 */
	public function readText( string $path ): FileContentData|WP_Error
	{
		$file = $this->resolveFile( $path );

		if ( $file instanceof WP_Error ) {
			return $file;
		}

		$max = self::maxTextBytes();

		clearstatcache( true, $file );

		// Before reading: if the file changes meanwhile, saving with this time is refused.
		$mtime = @filemtime( $file );

		// One byte more than allowed is enough to notice a file that is too large.
		$content = @file_get_contents( $file, length: $max + 1 );

		if ( $content === false ) {
			return self::readError();
		}

		if ( strlen( $content ) > $max ) {
			return self::tooLargeError( $max );
		}

		if ( ! self::isText( $content ) ) {
			return new WP_Error(
				code: 'not_text',
				message: __( 'This is not a UTF-8 text file. Download it instead.', 'file-explorer' ),
				data: ['status' => 422]
			);
		}

		return new FileContentData(
			name: basename( $file ),
			wppath: $this->sandbox->fsPathToWpPath( $file ),
			size: strlen( $content ),
			lastmodunix: $mtime === false ? null : $mtime,
			content: $content,
			editable: $this->isEditable( $file ),
		);
	}

	/**
	 * Check that a file may be downloaded. The contents are streamed later (`DownloadStreamer`).
	 *
	 * @param string $path WP-relative path of the file.
	 *
	 * @return DownloadData|WP_Error `resolveFile()` errors or 500 `read_failed`.
	 */
	public function download( string $path ): DownloadData|WP_Error
	{
		$file = $this->resolveFile( $path );

		if ( $file instanceof WP_Error ) {
			return $file;
		}

		clearstatcache( true, $file );

		$size = @filesize( $file );

		if ( $size === false || ! $this->wpfs->is_readable( $file ) ) {
			return self::readError();
		}

		return new DownloadData(
			file: $file,
			name: basename( $file ),
			size: $size,
			mtime: (int) @filemtime( $file ),
		);
	}

	/**
	 * Resolve a path to an existing file whose contents may be read.
	 *
	 * @return string|WP_Error Absolute path; or 400 `path_required` / `not_a_file`, 403 (authorisation,
	 *                         sandbox, `protected_path`) or 404 `not_found`.
	 */
	private function resolveFile( string $path ): string|WP_Error
	{
		$denied = Capabilities::check( Capabilities::READ );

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

		$file = $this->sandbox->resolve( $path );

		if ( $file instanceof WP_Error ) {
			return $file;
		}

		if ( $this->wpfs->is_dir( $file ) ) {
			return new WP_Error(
				code: 'not_a_file',
				message: __( 'The path is a directory, not a file.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		if ( $this->policy->checkReadInto( $file ) instanceof WP_Error && ! $this->wpConfig->allows( $file ) ) {
			return self::secretError( $file );
		}

		if ( ! $this->wpfs->is_file( $file ) ) {
			return new WP_Error(
				code: 'not_found',
				message: __( 'File not found.', 'file-explorer' ),
				data: ['status' => 404]
			);
		}

		return $file;
	}

	/**
	 * Whether `FileWriter::saveText()` would accept this file from the current user.
	 */
	private function isEditable( string $file ): bool
	{
		$target = self::realFile( $file );

		return $target !== false
			&& Capabilities::check( Capabilities::WRITE ) === true
			&& Capabilities::check( Capabilities::DELETE ) === true
			&& ( $this->wpConfig->allows( $file ) || (
				$this->policy->checkModify( $file ) === true
				&& $this->policy->checkCreate( $file ) === true
				&& $this->policy->checkCreate( $target ) === true
			) )
			&& $this->wpfs->is_writable( $target )
			// Saving creates a new file next to it.
			&& $this->wpfs->is_writable( dirname( $target ) );
	}

	/**
	 * The file that a path really leads to: symlinks are followed and Windows short names (8.3)
	 * expanded, so its name has the true extension.
	 *
	 * @param string $file Resolved absolute path of an existing file.
	 */
	public static function realFile( string $file ): string|false
	{
		$real = realpath( $file );

		return $real === false ? false : wp_normalize_path( $real );
	}

	/**
	 * Whether contents are text: valid UTF-8 without NUL bytes.
	 */
	public static function isText( string $content ): bool
	{
		return ! str_contains( $content, "\0" ) && preg_match( '//u', $content ) === 1;
	}

	/**
	 * Maximum size of a text file that can be read or saved, filterable with `file_explorer_max_text_bytes`.
	 */
	public static function maxTextBytes(): int
	{
		/**
		 * Filters the maximum size, in bytes, of a text file that can be read or saved as text.
		 *
		 * The whole file is held in memory. Downloads are streamed and have no limit.
		 *
		 * @param int $max_bytes Default 2 MiB.
		 */
		$max = apply_filters( 'file_explorer_max_text_bytes', self::DEFAULT_MAX_TEXT_BYTES );

		// `readText()` adds 1, which must not overflow.
		return is_numeric( $max ) && (int) $max > 0 ? min( (int) $max, PHP_INT_MAX - 1 ) : self::DEFAULT_MAX_TEXT_BYTES;
	}

	/**
	 * A 413 `file_too_large` error for text.
	 */
	public static function tooLargeError( int $max ): WP_Error
	{
		return new WP_Error(
			code: 'file_too_large',
			message: sprintf(
				/* translators: %s: size in MB, e.g. 2 */
				__( 'The text is too large to open or save here (the limit is %s MB).', 'file-explorer' ),
				(string) round( $max / 1024 / 1024, 2 ),
			),
			data: ['status' => 413]
		);
	}

	/**
	 * A 403 `protected_path` error for a file that usually holds secrets.
	 */
	public static function secretError( string $path ): WP_Error
	{
		return new WP_Error(
			code: 'protected_path',
			message: sprintf(
				/* translators: %s: file name */
				__( '"%s" may contain secrets and cannot be read or written.', 'file-explorer' ),
				basename( $path ),
			),
			data: ['status' => 403]
		);
	}

	private static function readError(): WP_Error
	{
		return new WP_Error(
			code: 'read_failed',
			message: __( 'Failed to read the file.', 'file-explorer' ),
			data: ['status' => 500]
		);
	}
}
