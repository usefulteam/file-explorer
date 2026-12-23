<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use Usefulteam\FileExplorer\Modules\Fs\Dto\ArchiveResultData;
use WP_Error;
use WP_Filesystem_Base;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Creates zip archives for `FileSystemService::archive()`.
 */
final readonly class ArchiveCreator
{
	/**
	 * @param (\Closure(): ZipArchive) $zipFactory Creates the `ZipArchive` to write with.
	 */
	public function __construct(
		private WP_Filesystem_Base $wpfs,
		private PathSandbox $sandbox,
		private PathPolicy $policy,
		private TreeScanner $scanner,
		private \Closure $zipFactory,
	)
	{
	}

	/**
	 * Create a zip archive from a list of paths.
	 *
	 * The request fails as a whole, and nothing is written, if:
	 * - any path is not a non-empty string (400 `invalid_paths`), is outside the sandbox (403) or
	 *   may not be read into an archive (403, e.g. `wp-config.php` or the root);
	 * - any path doesn't exist (400 `invalid_paths`, `data['missing']` lists them) or is itself a
	 *   symlink (422 `is_symlink`);
	 * - the destination is protected or has a blocked type (403), doesn't end in `.zip` (400
	 *   `invalid_destination`), its parent directory doesn't exist (404 `destination_not_found`;
	 *   it's never created) or it already exists (409 `archive_exists`);
	 * - the archive would exceed the `file_explorer_archive_limits` filter values (413
	 *   `archive_too_many_entries` / `archive_too_large`).
	 *
	 * Each path is stored under its base name; when two share one, the later ones are renamed
	 * (`readme (2).txt`). Directories are archived with everything inside them except symlinks,
	 * which are never followed (so link loops end and nothing outside the tree gets in), and
	 * except the destination itself. Files are streamed from disk, not loaded into memory.
	 * If writing fails (500 `zip_failed`), the partial archive is removed.
	 *
	 * @param mixed[] $paths       List of WP-relative file and directory paths to archive.
	 * @param string  $destination WP-relative path of the destination zip file.
	 *
	 * @return ArchiveResultData|WP_Error
	 */
	public function create( array $paths, string $destination ): ArchiveResultData|WP_Error
	{
		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		if ( empty( $paths ) ) {
			return new WP_Error(
				code: 'invalid_paths',
				message: __( 'No paths provided for archiving.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		if ( $destination === '' ) {
			return new WP_Error(
				code: 'invalid_destination',
				message: __( 'No destination provided.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$destination = $this->sandbox->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		/** @var string[] $resolved_paths */
		$resolved_paths = [];

		foreach ( $paths as $path ) {
			if ( ! is_string( $path ) || $path === '' ) {
				return new WP_Error(
					code: 'invalid_paths',
					message: __( 'Every path to archive must be a non-empty string.', 'file-explorer' ),
					data: ['status' => 400]
				);
			}

			$resolved_path = $this->sandbox->resolve( $path );

			if ( $resolved_path instanceof WP_Error ) {
				return $resolved_path;
			}

			$resolved_paths[] = $resolved_path;
		}

		$denied = PathPolicy::firstError(
			$this->policy->checkCreate( $destination ),
			// No copy of wp-config.php or .env in a zip, e.g. under uploads (directories: `planArchive()`).
			...array_map( $this->policy->checkReadInto( ... ), $resolved_paths ),
		);

		if ( $denied !== null ) {
			return $denied;
		}

		if ( strtolower( pathinfo( $destination, PATHINFO_EXTENSION ) ) !== 'zip' ) {
			return new WP_Error(
				code: 'invalid_destination',
				message: __( 'The destination must be a ".zip" file.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		if ( ! $this->wpfs->is_dir( wp_normalize_path( dirname( $destination ) ) ) ) {
			return new WP_Error(
				code: 'destination_not_found',
				message: __( 'The destination\'s parent directory does not exist.', 'file-explorer' ),
				data: ['status' => 404]
			);
		}

		if ( $this->wpfs->exists( $destination ) || is_link( $destination ) ) {
			return new WP_Error(
				code: 'archive_exists',
				message: __( 'Archive already exists.', 'file-explorer' ),
				data: ['status' => 409]
			);
		}

		$plan = $this->planArchive( array_values( array_unique( $resolved_paths ) ), $destination );

		if ( $plan instanceof WP_Error ) {
			return $plan;
		}

		$written = $this->writeArchive( $destination, $plan );

		if ( $written instanceof WP_Error ) {
			return $written;
		}

		return new ArchiveResultData(
			file: $destination,
			url: $this->sandbox->pathToUrl( $destination ) ?? '',
			type: 'application/zip',
		);
	}

	/**
	 * List every entry of an archive (see `create()`) and check the limits, without writing anything.
	 *
	 * @param string[] $paths       Resolved absolute paths to archive (no duplicates).
	 * @param string   $destination Resolved absolute path of the zip, skipped while walking.
	 *
	 * @return array<string, string|null>|WP_Error Entry name => absolute file path, or null for a
	 *                                             directory entry (its name ends with `/`).
	 */
	private function planArchive( array $paths, string $destination ): array|WP_Error
	{
		/** @var string[] $missing WP-relative paths that don't exist. */
		$missing = [];

		foreach ( $paths as $path ) {
			if ( is_link( $path ) ) {
				return new WP_Error(
					code: 'is_symlink',
					message: sprintf(
						/* translators: %s: path */
						__( 'Symbolic links cannot be archived: %s.', 'file-explorer' ),
						(string) $this->sandbox->fsPathToWpPath( $path ),
					),
					data: ['status' => 422]
				);
			}

			if ( ! $this->wpfs->exists( $path ) ) {
				$missing[] = (string) $this->sandbox->fsPathToWpPath( $path );
			}
		}

		if ( $missing !== [] ) {
			return new WP_Error(
				code: 'invalid_paths',
				message: sprintf(
					/* translators: %s: list of paths */
					__( 'Some paths to archive do not exist: %s.', 'file-explorer' ),
					MessageFormat::names( $missing ),
				),
				data: ['status' => 400, 'missing' => $missing]
			);
		}

		$limits = $this->archiveLimits();

		/** @var array<string, string|null> $entries */
		$entries = [];

		/** @var array<string, true> $top_names Lowercased top-level names already taken. */
		$top_names   = [];
		$total_bytes = 0;

		foreach ( $paths as $path ) {
			$name = $this->uniqueArchiveName( basename( $path ), $top_names );

			if ( ! $this->wpfs->is_dir( $path ) ) {
				$entries[ $name ] = $path;
				$total_bytes     += (int) @filesize( $path );
			} else {
				$room = max( 0, $limits['max_entries'] - count( $entries ) );
				$tree = $this->scanner->scan( $path, $room );

				if ( $tree === null ) {
					return new WP_Error(
						code: 'zip_failed',
						message: sprintf(
							/* translators: %s: path */
							__( 'Failed to list a directory to archive: %s.', 'file-explorer' ),
							(string) $this->sandbox->fsPathToWpPath( $path ),
						),
						data: ['status' => 500]
					);
				}

				if ( count( $tree ) > $room ) {
					return $this->tooManyEntries( $limits['max_entries'] );
				}

				$denied = $this->policy->checkTreeReadInto( $tree );

				if ( $denied instanceof WP_Error ) {
					return $denied;
				}

				$entries[ "$name/" ] = null;

				foreach ( $tree as $rel => $type ) {
					$abs = "$path/$rel";

					// Never follow symlinks (loops, or links out of the tree); never include the zip itself.
					if ( $type === 'l' || $this->sandbox->isInside( $abs, $destination ) ) {
						continue;
					}

					if ( $type === 'd' ) {
						$entries[ "$name/$rel/" ] = null;
					} else {
						$entries[ "$name/$rel" ] = $abs;
						$total_bytes            += (int) @filesize( $abs );
					}
				}
			}

			if ( count( $entries ) > $limits['max_entries'] ) {
				return $this->tooManyEntries( $limits['max_entries'] );
			}

			if ( $total_bytes > $limits['max_total_bytes'] ) {
				return new WP_Error(
					code: 'archive_too_large',
					message: sprintf(
						/* translators: %d: number of bytes */
						__( 'The files to archive exceed %d bytes.', 'file-explorer' ),
						$limits['max_total_bytes'],
					),
					data: ['status' => 413]
				);
			}
		}

		return $entries;
	}

	private function tooManyEntries( int $max ): WP_Error
	{
		return new WP_Error(
			code: 'archive_too_many_entries',
			message: sprintf(
				/* translators: %d: number of entries */
				__( 'The archive would have more than %d entries.', 'file-explorer' ),
				$max,
			),
			data: ['status' => 413]
		);
	}

	/**
	 * `$name`, or `$name (2)`, `$name (3)`... (before the extension of a file) if already taken.
	 *
	 * @param array<string, true> $taken Lowercased names already used; `$name`'s result is added.
	 */
	private function uniqueArchiveName( string $name, array &$taken ): string
	{
		$candidate = $name;
		$dot       = strrpos( $name, '.' );
		$stem      = $dot === false || $dot === 0 ? $name : substr( $name, 0, $dot );
		$extension = $dot === false || $dot === 0 ? '' : substr( $name, $dot );

		for ( $i = 2; isset( $taken[ strtolower( $candidate ) ] ); $i++ ) {
			$candidate = "$stem ($i)$extension";
		}

		$taken[ strtolower( $candidate ) ] = true;

		return $candidate;
	}

	/**
	 * Write a planned archive to `$destination` (must not exist). Files are added with
	 * `ZipArchive::addFile()`, which streams them from disk when the archive is closed.
	 * A partial archive is removed on failure.
	 *
	 * `ZipArchive` works on local paths (direct filesystem only; see `FileSystemService`).
	 *
	 * @param array<string, string|null> $entries From `planArchive()`.
	 */
	private function writeArchive( string $destination, array $entries ): true|WP_Error
	{
		$failed = new WP_Error(
			code: 'zip_failed',
			message: __( 'Failed to create ZIP file.', 'file-explorer' ),
			data: ['status' => 500]
		);

		$zip    = ( $this->zipFactory )();
		$opened = $zip->open( $destination, ZipArchive::CREATE | ZipArchive::EXCL );

		if ( $opened === ZipArchive::ER_EXISTS ) {
			return new WP_Error(
				code: 'archive_exists',
				message: __( 'Archive already exists.', 'file-explorer' ),
				data: ['status' => 409]
			);
		}

		if ( $opened !== true ) {
			return $failed;
		}

		$ok = true;

		foreach ( $entries as $name => $file ) {
			$name = (string) $name;
			$ok   = $file === null
				? $zip->addEmptyDir( rtrim( $name, '/' ) )
				: $zip->addFile( $file, $name );

			if ( ! $ok ) {
				break;
			}
		}

		if ( ! $ok ) {
			$zip->unchangeAll();
		}

		// close() is where the archive is actually written; it can fail (disk full, permissions...).
		$closed = @$zip->close();

		if ( $ok && $closed ) {
			return true;
		}

		clearstatcache( true, $destination );

		if ( is_file( $destination ) ) {
			@unlink( $destination );
		}

		return $failed;
	}

	/**
	 * Archive creation limits, filterable with `file_explorer_archive_limits`.
	 *
	 * @return array{max_entries: int, max_total_bytes: int}
	 */
	private function archiveLimits(): array
	{
		$defaults = [
			'max_entries'     => 10000,
			'max_total_bytes' => 512 * 1024 * 1024,
		];

		/**
		 * Filters the limits applied before creating an archive (checked before anything is written).
		 *
		 * @param array{max_entries: int, max_total_bytes: int} $limits Max entry count (files and
		 *                                                              directories) and max total size
		 *                                                              of the files, in bytes.
		 */
		$limits = apply_filters( 'file_explorer_archive_limits', $defaults );
		$limits = is_array( $limits ) ? $limits : [];

		return [
			'max_entries'     => is_numeric( $limits['max_entries'] ?? null ) ? (int) $limits['max_entries'] : $defaults['max_entries'],
			'max_total_bytes' => is_numeric( $limits['max_total_bytes'] ?? null ) ? (int) $limits['max_total_bytes'] : $defaults['max_total_bytes'],
		];
	}
}
