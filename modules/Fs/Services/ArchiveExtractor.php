<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use Usefulteam\FileExplorer\Modules\Fs\Dto\ExtractResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use WP_Error;
use WP_Filesystem_Base;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts zip archives for `FileSystemService::extractArchive()`.
 */
final readonly class ArchiveExtractor
{
	public function __construct(
		private WP_Filesystem_Base $wpfs,
		private PathSandbox $sandbox,
		private PathPolicy $policy,
	)
	{
	}

	/**
	 * Extract a zip archive to a directory.
	 *
	 * The whole archive is checked before anything is written:
	 * - every entry name must be a relative path without `..` segments, NUL/control characters
	 *   or encoded traversal (backslashes count as separators); otherwise 422;
	 * - entry count, total uncompressed size and compression ratio must stay within the
	 *   `file_explorer_extract_limits` filter values; otherwise 413;
	 * - no file entry may have a blocked file type (e.g. `.php`) and no entry may land on a
	 *   protected path (`PathPolicy`); otherwise 403 (`blocked_file_type` / `protected_path`) and
	 *   nothing is written;
	 * - unless `$overwrite` is true, no entry may land on an existing file; otherwise 409 with the
	 *   conflicting top-level names in `data['conflicts']`. A file and a directory never replace
	 *   each other, even with `$overwrite`.
	 *
	 * Missing parent directories are created. Each entry is resolved right before it's written
	 * and must stay inside the destination. Write failures are collected and returned as a 500
	 * (`data['failed']` lists the entry names); entries written before the failure are kept.
	 *
	 * @param string $zipPath     WP-relative path of the zip file.
	 * @param string $destination WP-relative path of the destination directory (created if missing).
	 * @param bool   $overwrite   Optional. Whether to overwrite existing files. Default false.
	 *
	 * @return ExtractResultData|WP_Error
	 */
	public function extract( string $zipPath, string $destination, bool $overwrite = false ): ExtractResultData|WP_Error
	{
		if ( $zipPath === '' ) {
			return new WP_Error(
				code: 'zip_path_required',
				message: __( 'No ZIP file provided.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		if ( $destination === '' ) {
			return new WP_Error(
				code: 'destination_required',
				message: __( 'No destination provided.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		$denied = Capabilities::check( Capabilities::WRITE );

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$zipPath = $this->sandbox->resolve( $zipPath );

		if ( $zipPath instanceof WP_Error ) {
			return $zipPath;
		}

		$destination = $this->sandbox->resolve( $destination );

		if ( $destination instanceof WP_Error ) {
			return $destination;
		}

		if ( ! $this->wpfs->exists( $zipPath ) || ! $this->wpfs->is_file( $zipPath ) ) {
			return new WP_Error(
				code: 'zip_missing',
				message: __( 'ZIP file does not exist.', 'file-explorer' ),
				data: ['status' => 404]
			);
		}

		if ( $this->wpfs->exists( $destination ) && ! $this->wpfs->is_dir( $destination ) ) {
			return new WP_Error(
				code: 'not_a_directory',
				message: __( 'Destination is not a directory.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		// Direct filesystem only (see `FileSystemService`): the zip is read in place.
		$zip = new ZipArchive();

		if ( $zip->open( $zipPath, ZipArchive::RDONLY ) !== true ) {
			return new WP_Error(
				code: 'zip_open_failed',
				message: __( 'Failed to open ZIP file.', 'file-explorer' ),
				data: ['status' => 422]
			);
		}

		try {
			return $this->extractOpenedZip( $zip, $destination, $overwrite );
		} finally {
			$zip->close();
		}
	}

	/**
	 * Check, then extract an opened zip into `$destination` (see `extract()`).
	 *
	 * @param ZipArchive $zip         The opened archive.
	 * @param string     $destination Resolved absolute destination directory.
	 * @param bool       $overwrite   Whether to overwrite existing files.
	 */
	private function extractOpenedZip( ZipArchive $zip, string $destination, bool $overwrite ): ExtractResultData|WP_Error
	{
		$plan = ( new ExtractionPlanner( $this->sandbox, $this->policy ) )->plan( $zip, $destination );

		if ( $plan instanceof WP_Error ) {
			return $plan;
		}

		$free_space = @disk_free_space( $this->wpfs->is_dir( $destination ) ? $destination : $this->sandbox->basePath );

		if ( is_float( $free_space ) && $free_space < $plan['total_bytes'] ) {
			return new WP_Error(
				code: 'insufficient_storage',
				message: __( 'Not enough free disk space to extract the archive.', 'file-explorer' ),
				data: ['status' => 507]
			);
		}

		/** @var array<string, true> $conflicts Top-level names of conflicting entries. */
		$conflicts = [];

		$replaces = false;

		// Nothing can be in the way in a directory that doesn't exist yet, so skip the per-entry checks.
		$is_new = ! $this->wpfs->exists( $destination ) && ! is_link( $destination );

		// Relative paths are array keys, so PHP turns a numeric name (e.g. `2024`) into an int.
		foreach ( $is_new ? [] : $plan['dirs'] as $rel => $_ ) {
			$rel    = (string) $rel;
			$target = "$destination/$rel";

			if ( $this->wpfs->exists( $target ) && ! $this->wpfs->is_dir( $target ) ) {
				$conflicts[ explode( '/', $rel, 2 )[0] ] = true;
			}
		}

		foreach ( $is_new ? [] : $plan['files'] as $rel => $_ ) {
			$rel    = (string) $rel;
			$target = "$destination/$rel";

			if ( ! $this->wpfs->exists( $target ) ) {
				continue;
			}

			if ( ! $overwrite || $this->wpfs->is_dir( $target ) ) {
				$conflicts[ explode( '/', $rel, 2 )[0] ] = true;
			} else {
				$replaces = true;
			}
		}

		if ( $conflicts !== [] ) {
			$names = array_map( strval( ... ), array_keys( $conflicts ) );

			return new WP_Error(
				code: 'target_exists',
				message: sprintf(
					/* translators: %s: list of names */
					__( 'Some archive entries already exist at the destination: %s.', 'file-explorer' ),
					MessageFormat::names( $names ),
				),
				data: ['status' => 409, 'conflicts' => $names]
			);
		}

		// Overwriting destroys the old files, so it needs the delete capability too.
		$denied = $replaces ? Capabilities::check( Capabilities::DELETE ) : true;

		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		if ( ! $this->makeDirectory( $destination ) ) {
			return new WP_Error(
				code: 'extract_failed',
				message: __( 'Failed to create the destination directory.', 'file-explorer' ),
				data: ['status' => 500]
			);
		}

		$real_destination = realpath( $destination );

		if ( $real_destination === false ) {
			return new WP_Error(
				code: 'extract_failed',
				message: __( 'Failed to create the destination directory.', 'file-explorer' ),
				data: ['status' => 500]
			);
		}

		$real_destination = rtrim( wp_normalize_path( $real_destination ), '/' );

		// Every entry must stay inside the destination, including through existing symlinks. A file
		// that doesn't exist yet can only leave it through its directory, and `dirs` has them all.
		// Each file is resolved again right before it's written.
		$existing_files = $is_new ? [] : array_filter(
			array_keys( $plan['files'] ),
			static fn ( int|string $rel ): bool => file_exists( "$destination/$rel" ) || is_link( "$destination/$rel" ),
		);

		foreach ( array_merge( array_keys( $plan['dirs'] ), $existing_files ) as $rel ) {
			if ( $this->resolveArchiveEntry( $destination, $real_destination, (string) $rel ) === null ) {
				return new WP_Error(
					code: 'unsafe_path',
					message: sprintf(
						/* translators: %s: entry name */
						__( 'Archive entry "%s" would be extracted outside the destination.', 'file-explorer' ),
						$rel,
					),
					data: ['status' => 403]
				);
			}
		}

		/** @var string[] $failed */
		$failed = [];

		foreach ( $plan['dirs'] as $rel => $_ ) {
			$rel  = (string) $rel;
			$path = $this->resolveArchiveEntry( $destination, $real_destination, $rel );

			if ( $path === null || ! $this->makeDirectory( $path ) ) {
				$failed[] = "$rel/";
			}
		}

		foreach ( $plan['files'] as $rel => $entry ) {
			$rel  = (string) $rel;
			$path = $this->resolveArchiveEntry( $destination, $real_destination, $rel );

			if (
				$path === null
				|| ! $this->makeDirectory( wp_normalize_path( dirname( $path ) ) )
				|| ! $this->writeZipEntry( $zip, $entry['index'], $entry['size'], $path, $overwrite )
			) {
				$failed[] = $rel;
			}
		}

		if ( $failed !== [] ) {
			return new WP_Error(
				code: 'extract_failed',
				message: sprintf(
					/* translators: %s: list of entry names */
					__( 'Failed to extract some archive entries: %s.', 'file-explorer' ),
					MessageFormat::names( $failed ),
				),
				data: ['status' => 500, 'failed' => $failed]
			);
		}

		clearstatcache();

		/** @var FsItemData[] $top_level_items */
		$top_level_items = [];

		foreach ( $plan['top'] as $name => $type ) {
			$path        = "$destination/$name";
			$permsn      = @fileperms( $path );
			$file_size   = @filesize( $path );
			$lastmodunix = @filemtime( $path );

			$top_level_items[] = new FsItemData(
				name: (string) $name,
				wppath: $this->sandbox->fsPathToWpPath( $path ),
				permsn: $permsn === false ? '' : substr( sprintf( '%o', $permsn ), -4 ),
				size: $file_size === false ? null : $file_size,
				lastmodunix: $lastmodunix === false ? null : $lastmodunix,
				type: $type,
			);
		}

		return new ExtractResultData(
			dir: $this->sandbox->fsPathToWpPath( $destination ) ?? '/',
			items: $top_level_items,
		);
	}

	/**
	 * Resolve an archive entry inside the destination with the sandbox resolver.
	 *
	 * @param string $destination     Resolved absolute destination directory.
	 * @param string $realDestination Canonical (`realpath()`ed, normalized) destination.
	 * @param string $rel             Entry path from `safeArchiveEntryPath()`.
	 *
	 * @return string|null Absolute path, or null if it's rejected by `resolve()`, lies outside the
	 *                     destination, or its longest existing ancestor resolves (through a
	 *                     symlink) outside the canonical destination.
	 */
	private function resolveArchiveEntry( string $destination, string $realDestination, string $rel ): ?string
	{
		$destination_wp = $this->sandbox->fsPathToWpPath( $destination );

		if ( $destination_wp === null ) {
			return null;
		}

		$path = $this->sandbox->resolve( rtrim( $destination_wp, '/' ) . "/$rel" );

		if ( $path instanceof WP_Error || ! $this->sandbox->isInside( $path, $destination ) ) {
			return null;
		}

		$real_ancestor = $this->sandbox->realAncestor( $path );

		if ( $real_ancestor === false || ! $this->sandbox->isInside( $real_ancestor, $realDestination ) ) {
			return null;
		}

		return $path;
	}

	/**
	 * Write one zip entry to `$path`, streamed from the archive (direct filesystem only).
	 *
	 * The entry is read up to its declared size plus one byte, so a lying header can't make it
	 * write more than was checked against the limits. An existing file is only replaced once the
	 * whole entry was written next to it, so a corrupt archive or a full disk never destroys it.
	 * A partial file is removed.
	 *
	 * @return bool Whether exactly `$size` bytes were written.
	 */
	private function writeZipEntry( ZipArchive $zip, int $index, int $size, string $path, bool $overwrite ): bool
	{
		// Re-check right before writing (the tree may have changed since the conflict check).
		$replaces = $this->wpfs->exists( $path );

		if ( $replaces && ( ! $overwrite || $this->wpfs->is_dir( $path ) ) ) {
			return false;
		}

		$in = @$zip->getStreamIndex( $index );

		if ( $in === false ) {
			return false;
		}

		$target = $replaces
			? wp_normalize_path( dirname( $path ) ) . '/.fe-extract-' . bin2hex( random_bytes( 8 ) ) . '.tmp'
			: $path;

		// "x": never write to something that appeared since the check.
		$out = @fopen( $target, 'xb' );

		if ( $out === false ) {
			fclose( $in );
			return false;
		}

		// A corrupt entry raises a warning and ends early, which the size check catches.
		$written = @stream_copy_to_stream( $in, $out, $size + 1 );

		fclose( $in );

		$ok = fclose( $out ) && $written === $size;

		if ( $ok ) {
			$this->wpfs->chmod( $target, FS_CHMOD_FILE );

			$ok = ! $replaces || @rename( $target, $path );
		}

		if ( ! $ok ) {
			@unlink( $target );
		}

		return $ok;
	}

	/**
	 * Create a directory and its missing parents inside the sandbox root.
	 *
	 * @param string $dir Absolute normalized path without trailing slash.
	 */
	private function makeDirectory( string $dir ): bool
	{
		if ( $this->wpfs->is_dir( $dir ) ) {
			return true;
		}

		if ( ! $this->sandbox->isInside( $dir, $this->sandbox->basePath ) || $dir === $this->sandbox->basePath ) {
			return false;
		}

		$parent = wp_normalize_path( dirname( $dir ) );

		if ( $parent !== $dir && ! $this->makeDirectory( $parent ) ) {
			return false;
		}

		return $this->wpfs->mkdir( $dir, FS_CHMOD_DIR ) || $this->wpfs->is_dir( $dir );
	}
}
