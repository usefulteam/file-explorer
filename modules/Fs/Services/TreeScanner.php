<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Lists directory trees for recursive operations (copy, delete, chmod, archive) without ever
 * following symlinks.
 *
 * Uses native directory functions rather than `WP_Filesystem_Base::dirlist()`, which reads the
 * owner, group, permissions, size and time of every item, none of which is needed here. That's
 * safe because only the direct filesystem method is supported (see `FileSystemService`).
 */
final readonly class TreeScanner
{
	/**
	 * Every item under a directory, parents before children.
	 *
	 * Symlinks are reported as `'l'` and never descended into, so callers can't be led outside
	 * the tree.
	 *
	 * @param string   $dir Resolved absolute directory.
	 * @param int|null $max Optional. Stop scanning after this many items. The result then has
	 *                      `$max + 1` entries, so a count above `$max` means "too many".
	 *                      Default null (no limit).
	 *
	 * @return array<string, 'd'|'f'|'l'>|null Types keyed by path relative to `$dir`, or null if a
	 *                                          directory couldn't be listed.
	 */
	public function scan( string $dir, ?int $max = null ): ?array
	{
		/** @var array<string, 'd'|'f'|'l'> $entries */
		$entries = [];

		return $this->collect( $dir, '', $max, $entries ) ? $entries : null;
	}

	/**
	 * Whether a directory has no entries, or null if it can't be listed. Reads at most three entries.
	 */
	public function isEmpty( string $dir ): ?bool
	{
		$handle = @opendir( $dir );

		if ( $handle === false ) {
			return null;
		}

		do {
			$name = readdir( $handle );
		} while ( $name === '.' || $name === '..' );

		closedir( $handle );

		return $name === false;
	}

	/**
	 * @param string                     $dir     Absolute directory to list.
	 * @param string                     $prefix  Its path relative to the scanned root: `''` or `a/b/`.
	 * @param array<string, 'd'|'f'|'l'> $entries Items found so far; appended to.
	 *
	 * @return bool False if a directory couldn't be listed.
	 */
	private function collect( string $dir, string $prefix, ?int $max, array &$entries ): bool
	{
		$handle = @opendir( $dir );

		if ( $handle === false ) {
			return false;
		}

		$real_dir = PHP_OS_FAMILY === 'Windows' ? realpath( $dir ) : false;

		/** @var string[] $subdirs Listed after closing the handle, so deep trees don't pile up open handles. */
		$subdirs = [];

		while ( ( $name = readdir( $handle ) ) !== false ) {
			if ( $name === '.' || $name === '..' ) {
				continue;
			}

			if ( $max !== null && count( $entries ) > $max ) {
				break;
			}

			$abs = "$dir/$name";

			// Before is_link(): for a Windows junction, is_dir() is wrong once is_link() has filled PHP's stat cache.
			$is_dir = is_dir( $abs );

			if ( is_link( $abs ) ) {
				$type = 'l';
			} elseif ( ! $is_dir ) {
				$type = 'f';
			} elseif ( $real_dir !== false && $this->isWindowsJunction( $abs, $real_dir, $name ) ) {
				$type = 'l';
			} else {
				$type      = 'd';
				$subdirs[] = $name;
			}

			$entries[ $prefix . $name ] = $type;
		}

		closedir( $handle );

		foreach ( $subdirs as $name ) {
			if ( $max !== null && count( $entries ) > $max ) {
				return true;
			}

			if ( ! $this->collect( "$dir/$name", "$prefix$name/", $max, $entries ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a directory entry is a Windows junction (or other reparse point to a directory).
	 *
	 * PHP's `is_link()` is false for junctions, but `realpath()` resolves them: a plain
	 * subdirectory's real path is its parent's real path plus its name.
	 *
	 * @param string $abs     Absolute path of the entry.
	 * @param string $realDir `realpath()` of the parent directory.
	 * @param string $name    Entry name.
	 */
	private function isWindowsJunction( string $abs, string $realDir, string $name ): bool
	{
		$real = realpath( $abs );

		if ( $real === false ) {
			return true; // A dangling junction.
		}

		$expected = rtrim( wp_normalize_path( $realDir ), '/' ) . '/' . $name;

		return strtolower( wp_normalize_path( $real ) ) !== strtolower( $expected );
	}
}
