<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use WP_Error;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a zip archive before `ArchiveExtractor` writes anything: entry names, limits, blocked
 * file types and protected paths.
 */
final readonly class ExtractionPlanner
{
	public function __construct(
		private PathSandbox $sandbox,
		private PathPolicy $policy,
	)
	{
	}

	/**
	 * Validate every entry of a zip and build the extraction plan, without writing anything.
	 *
	 * @return array{
	 *     dirs: array<string, true>,
	 *     files: array<string, array{index: int, size: int}>,
	 *     top: array<string, 'd'|'f'>,
	 *     total_bytes: int
	 * }|WP_Error `dirs` holds explicit and implicit (parent) directories, keyed by relative path.
	 *             The whole archive is refused (nothing is written) if any entry is unsafe (422),
	 *             has a blocked file type (403 `blocked_file_type`) or would land on a protected
	 *             path (403 `protected_path`); `data['entries']` lists the offending entry names.
	 *
	 * @param ZipArchive $zip         The opened archive.
	 * @param string     $destination Resolved absolute destination directory.
	 */
	public function plan( ZipArchive $zip, string $destination ): array|WP_Error
	{
		$limits = $this->extractLimits();

		if ( $zip->numFiles > $limits['max_entries'] ) {
			return new WP_Error(
				code: 'archive_too_many_entries',
				message: sprintf(
					/* translators: %d: number of entries */
					__( 'Archive has more than %d entries.', 'file-explorer' ),
					$limits['max_entries'],
				),
				data: ['status' => 413]
			);
		}

		/** @var array<string, true> $dirs */
		$dirs = [];

		/** @var array<string, array{index: int, size: int}> $files */
		$files = [];

		/** @var array<string, 'd'|'f'> $top */
		$top = [];

		/** @var string[] $unsafe */
		$unsafe = [];

		/** @var string[] $blocked Entries with a blocked file type (`PathPolicy`). */
		$blocked = [];

		/** @var string[] $protected Entries that would land on a protected path. */
		$protected = [];

		$is_protected     = $this->policy->protectedMatcher( $destination );
		$total_bytes      = 0;
		$compressed_bytes = 0;

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );

			// ZIP64 sizes above PHP_INT_MAX come out negative and would lower the total checked below.
			if ( $stat === false || $stat['size'] < 0 || $stat['comp_size'] < 0 ) {
				return new WP_Error(
					code: 'zip_invalid',
					message: __( 'Failed to read an archive entry.', 'file-explorer' ),
					data: ['status' => 422]
				);
			}

			$name = (string) $stat['name'];
			$rel  = $this->safeArchiveEntryPath( $name );

			if ( $rel === null ) {
				$unsafe[] = $name;
				continue;
			}

			if ( $rel === '' ) {
				continue; // e.g. "./"
			}

			$is_dir   = str_ends_with( str_replace( '\\', '/', $name ), '/' );
			$segments = explode( '/', $rel );

			if ( ! $is_dir && $this->policy->blockedExtension( (string) end( $segments ) ) !== null ) {
				$blocked[] = $name;
				continue;
			}

			if ( $is_protected( $rel ) ) {
				$protected[] = $name;
				continue;
			}

			// Every ancestor is an (implicit) directory.
			for ( $depth = 1; $depth < count( $segments ); $depth++ ) {
				$dirs[ implode( '/', array_slice( $segments, 0, $depth ) ) ] = true;
			}

			if ( $is_dir ) {
				$dirs[ $rel ] = true;
			} elseif ( isset( $files[ $rel ] ) ) {
				$unsafe[] = $name; // Duplicate after normalization (e.g. `a/b` and `a\b`).
				continue;
			} else {
				$files[ $rel ] = [ 'index' => $i, 'size' => (int) $stat['size'] ];
				$total_bytes  += (int) $stat['size'];
			}

			$compressed_bytes += (int) $stat['comp_size'];

			$top[ $segments[0] ] = ( count( $segments ) > 1 || $is_dir ) ? 'd' : ( $top[ $segments[0] ] ?? 'f' );
		}

		// A path can't be both a file and a directory.
		foreach ( $files as $rel => $_ ) {
			if ( isset( $dirs[ $rel ] ) ) {
				$unsafe[] = (string) $rel;
			}
		}

		if ( $unsafe !== [] ) {
			return new WP_Error(
				code: 'unsafe_archive_entry',
				message: sprintf(
					/* translators: %s: list of entry names */
					__( 'Archive contains unsafe or conflicting entry names: %s.', 'file-explorer' ),
					MessageFormat::names( $unsafe ),
				),
				data: ['status' => 422, 'entries' => $unsafe]
			);
		}

		if ( $blocked !== [] ) {
			return new WP_Error(
				code: 'blocked_file_type',
				message: sprintf(
					/* translators: %s: list of entry names */
					__( 'Archive contains file types that can be executed or configure the server: %s.', 'file-explorer' ),
					MessageFormat::names( $blocked ),
				),
				data: ['status' => 403, 'entries' => $blocked]
			);
		}

		if ( $protected !== [] ) {
			return new WP_Error(
				code: 'protected_path',
				message: sprintf(
					/* translators: %s: list of entry names */
					__( 'Archive entries would overwrite protected paths: %s.', 'file-explorer' ),
					MessageFormat::names( $protected ),
				),
				data: ['status' => 403, 'entries' => $protected]
			);
		}

		if ( $total_bytes > $limits['max_total_bytes'] ) {
			return new WP_Error(
				code: 'archive_too_large',
				message: sprintf(
					/* translators: %d: number of bytes */
					__( 'Archive uncompressed size exceeds %d bytes.', 'file-explorer' ),
					$limits['max_total_bytes'],
				),
				data: ['status' => 413]
			);
		}

		if (
			$total_bytes > $limits['ratio_threshold_bytes']
			&& ( $compressed_bytes === 0 || $total_bytes / $compressed_bytes > $limits['max_ratio'] )
		) {
			return new WP_Error(
				code: 'archive_ratio_exceeded',
				message: sprintf(
					/* translators: %s: compression ratio */
					__( 'Archive compression ratio exceeds %s.', 'file-explorer' ),
					(string) $limits['max_ratio'],
				),
				data: ['status' => 413]
			);
		}

		return [
			'dirs'        => $dirs,
			'files'       => $files,
			'top'         => $top,
			'total_bytes' => $total_bytes,
		];
	}

	/**
	 * Archive extraction limits, filterable with `file_explorer_extract_limits`.
	 *
	 * @return array{max_entries: int, max_total_bytes: int, max_ratio: float, ratio_threshold_bytes: int}
	 */
	private function extractLimits(): array
	{
		$defaults = [
			'max_entries'           => 10000,
			'max_total_bytes'       => 512 * 1024 * 1024,
			'max_ratio'             => 100.0,
			// The ratio check only applies above this uncompressed size, so small, highly
			// compressible files (e.g. a text file of repeated lines) aren't rejected.
			'ratio_threshold_bytes' => 1024 * 1024,
		];

		/**
		 * Filters the limits applied before extracting an archive (checked before anything is written).
		 *
		 * @param array{
		 *     max_entries: int,
		 *     max_total_bytes: int,
		 *     max_ratio: float,
		 *     ratio_threshold_bytes: int
		 * } $limits Max entry count, max total uncompressed bytes, max uncompressed/compressed
		 *           ratio, and the uncompressed size above which the ratio check applies.
		 */
		$limits = apply_filters( 'file_explorer_extract_limits', $defaults );
		$limits = is_array( $limits ) ? $limits : [];

		return [
			'max_entries'           => is_numeric( $limits['max_entries'] ?? null ) ? (int) $limits['max_entries'] : $defaults['max_entries'],
			'max_total_bytes'       => is_numeric( $limits['max_total_bytes'] ?? null ) ? (int) $limits['max_total_bytes'] : $defaults['max_total_bytes'],
			'max_ratio'             => is_numeric( $limits['max_ratio'] ?? null ) ? (float) $limits['max_ratio'] : $defaults['max_ratio'],
			'ratio_threshold_bytes' => is_numeric( $limits['ratio_threshold_bytes'] ?? null ) ? (int) $limits['ratio_threshold_bytes'] : $defaults['ratio_threshold_bytes'],
		];
	}

	/**
	 * Normalize a zip entry name to a safe relative path.
	 *
	 * Backslashes count as separators; empty and `.` segments are dropped.
	 *
	 * @return string|null The relative path without leading/trailing slashes (`''` for e.g. `./`),
	 *                     or null if the name is unsafe: empty, NUL/control characters, absolute
	 *                     (`/x`, `\\x`, `C:/x`, `C:x`), a `..` segment, an encoded traversal
	 *                     segment, or (on Windows) a `:` anywhere (alternate data streams).
	 */
	private function safeArchiveEntryPath( string $name ): ?string
	{
		if ( $name === '' || $this->sandbox->hasControlChars( $name ) ) {
			return null;
		}

		$name = str_replace( '\\', '/', $name );

		if ( str_starts_with( $name, '/' ) || preg_match( '/^[A-Za-z]:/', $name ) === 1 ) {
			return null;
		}

		if ( PHP_OS_FAMILY === 'Windows' && str_contains( $name, ':' ) ) {
			return null;
		}

		/** @var string[] $segments */
		$segments = [];

		foreach ( explode( '/', $name ) as $segment ) {
			if ( $segment === '' || $segment === '.' ) {
				continue;
			}

			if ( $segment === '..' || $this->sandbox->isEncodedTraversal( $segment ) ) {
				return null;
			}

			$segments[] = $segment;
		}

		return implode( '/', $segments );
	}
}
