<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The path sandbox: turns client-supplied WP-relative paths into absolute paths inside the root.
 *
 * `resolve()` is the only sandbox check of the plugin. Every path a client sends goes through it
 * before the filesystem is touched.
 */
final readonly class PathSandbox
{
	/**
	 * Normalized root (the WordPress installation) without trailing slash.
	 *
	 * Resolved paths are built on this string, so they keep the same form as `ABSPATH`.
	 */
	public string $basePath;

	/**
	 * Canonical (`realpath()`ed, normalized, no trailing slash) form of `$basePath`.
	 *
	 * Used for the symlink check, which compares `realpath()` results: if `ABSPATH` itself
	 * contains a symlink or (on Windows) an 8.3 short name, only a canonical root matches.
	 */
	public string $realBasePath;

	/**
	 * @param string $basePath Root directory of the sandbox.
	 */
	public function __construct( string $basePath )
	{
		$this->basePath = rtrim( wp_normalize_path( $basePath ), '/' );

		$real_base_path     = realpath( $this->basePath );
		$this->realBasePath = $real_base_path === false
			? $this->basePath
			: rtrim( wp_normalize_path( $real_base_path ), '/' );
	}

	/**
	 * Resolve a client-supplied WP-relative path to a canonical absolute path inside the sandbox.
	 *
	 * This is the only sandbox check; every public method runs its paths through it.
	 *
	 * Rules:
	 * - The path is validated, never rewritten: names such as `100% done.txt` or `a  b.txt` stay as sent.
	 * - NUL bytes and other control characters are rejected (400).
	 * - Backslashes count as separators (`wp_normalize_path()`). A leading slash is optional;
	 *   empty, `/` and `.` segments are ignored, so `''` and `/` both mean the root.
	 * - `..` is resolved lexically. A `..` that would climb above the root is rejected (403)
	 *   instead of being clamped, so traversal attempts stay visible.
	 * - A segment that URL-decodes to a separator, `.`, `..` or a control character
	 *   (e.g. `..%2F..`) is rejected (400), in case anything downstream decodes it.
	 * - Symlinks: the longest existing ancestor of the result (the result itself if it exists,
	 *   including a dangling symlink) is `realpath()`ed and must lie inside the canonical root,
	 *   so existing items and new children of a symlink that points outside are treated the same
	 *   way: rejected (403). Hosts whose e.g. `wp-content/uploads` is a symlink can opt in with
	 *   the `file_explorer_allow_symlink_escape` filter.
	 *
	 * @param string $wpPath Path relative to the sandbox root, e.g. `/wp-content/uploads/a.txt`.
	 *
	 * @return string|WP_Error Absolute normalized path (built on the root as given, i.e. `ABSPATH`)
	 *                         without trailing slash, or WP_Error (400 invalid, 403 outside).
	 */
	public function resolve( string $wpPath ): string|WP_Error
	{
		if ( $this->hasControlChars( $wpPath ) ) {
			return new WP_Error(
				code: 'invalid_path',
				message: __( 'Path contains NUL or control characters.', 'file-explorer' ),
				data: ['status' => 400]
			);
		}

		/** @var string[] $segments */
		$segments = [];

		foreach ( explode( '/', wp_normalize_path( $wpPath ) ) as $segment ) {
			if ( $segment === '' || $segment === '.' ) {
				continue;
			}

			if ( $segment === '..' ) {
				if ( $segments === [] ) {
					return new WP_Error(
						code: 'unsafe_path',
						message: __( 'Path is not within the allowed directory.', 'file-explorer' ),
						data: ['status' => 403]
					);
				}

				array_pop( $segments );
				continue;
			}

			if ( $this->isEncodedTraversal( $segment ) ) {
				return new WP_Error(
					code: 'invalid_path',
					message: __( 'Path contains an encoded separator or traversal sequence.', 'file-explorer' ),
					data: ['status' => 400]
				);
			}

			$segments[] = $segment;
		}

		$path = $segments === []
			? $this->basePath
			: $this->basePath . '/' . implode( '/', $segments );

		if ( ! $this->realPathAllowed( $path ) ) {
			return new WP_Error(
				code: 'unsafe_path',
				message: __( 'Path is not within the allowed directory.', 'file-explorer' ),
				data: ['status' => 403]
			);
		}

		return $path;
	}

	/**
	 * Convert absolute file system path to semi-absolute path relative to WP installation dir.
	 *
	 * Only a leading root prefix (the root as given, or its canonical form) is stripped, on a
	 * directory boundary. The result always starts with a slash and never ends with one
	 * (the root itself is `/`). A path outside the root gives null, so it can never leak
	 * into a response.
	 *
	 * @param string $fsPath The absolute file system path.
	 * @return string|null WP-relative path, or null if `$fsPath` is outside the root.
	 */
	public function fsPathToWpPath( string $fsPath ): ?string
	{
		$fsPath = untrailingslashit( wp_normalize_path( $fsPath ) );

		foreach ( array_unique( [ $this->basePath, $this->realBasePath ] ) as $root ) {
			if ( $this->isInside( $fsPath, $root ) ) {
				$relative = substr( $fsPath, strlen( $root ) );

				return $relative === '' ? '/' : $relative;
			}
		}

		return null;
	}

	/**
	 * Remove absolute root paths from a message that comes from WordPress or PHP before it's
	 * sent to the client (e.g. `/var/www/html/wp-content/x` → `/wp-content/x`).
	 */
	public function scrubPaths( string $message ): string
	{
		$roots = array_unique( [ $this->basePath, $this->realBasePath ] );

		foreach ( $roots as $root ) {
			$message = str_ireplace( [ $root, str_replace( '/', '\\', $root ) ], '', $message );
		}

		return $message;
	}

	/**
	 * Convert an absolute path inside the sandbox to a URL.
	 *
	 * @param string $path Absolute file system path.
	 *
	 * @return string|null Corresponding URL, or null if not inside WordPress.
	 */
	public function pathToUrl( string $path ): ?string
	{
		$wp_path = $this->fsPathToWpPath( $path );

		if ( $wp_path === null ) {
			return null;
		}

		$url = site_url( $wp_path );

		// Remove trailing slash if it's not root.
		return untrailingslashit( $url );
	}

	/**
	 * Whether the canonical location of `$path` is inside the canonical root (see `resolve()`).
	 *
	 * @param string $path Absolute, lexically resolved path that starts with `$this->basePath`.
	 */
	private function realPathAllowed( string $path ): bool
	{
		$real_probe = $this->realAncestor( $path );

		if ( $real_probe !== false && $this->isInside( $real_probe, $this->realBasePath ) ) {
			return true;
		}

		/**
		 * Filters whether a path may resolve (through a symlink) to a location outside the root.
		 *
		 * Off by default. Enable it on hosts where e.g. `wp-content/uploads` is a symlink to
		 * another mount. `..` traversal is rejected regardless of this filter.
		 *
		 * @param bool   $allow Whether to allow the escape. Default false.
		 * @param string $path  The lexically resolved absolute path.
		 */
		return (bool) apply_filters( 'file_explorer_allow_symlink_escape', false, $path );
	}

	/**
	 * `realpath()` of the longest existing ancestor of `$path` (the path itself if it exists,
	 * including a dangling symlink, which makes `realpath()` fail).
	 *
	 * @param string $path Absolute, lexically resolved path that starts with `$this->basePath`.
	 *
	 * @return string|false Normalized canonical path without trailing slash, or false.
	 */
	public function realAncestor( string $path ): string|false
	{
		$probe = $path;

		while ( $probe !== $this->basePath && ! file_exists( $probe ) && ! is_link( $probe ) ) {
			$parent = wp_normalize_path( dirname( $probe ) );

			if ( $parent === $probe ) {
				break;
			}

			$probe = $parent;
		}

		$real_probe = realpath( $probe );

		return $real_probe === false ? false : rtrim( wp_normalize_path( $real_probe ), '/' );
	}

	/**
	 * Whether `$path` is `$root` or inside it (directory-boundary aware, case-insensitive on Windows).
	 *
	 * Both arguments must be normalized and have no trailing slash.
	 */
	public function isInside( string $path, string $root ): bool
	{
		if ( PHP_OS_FAMILY === 'Windows' ) {
			$path = strtolower( $path );
			$root = strtolower( $root );
		}

		return $path === $root || str_starts_with( $path, $root . '/' );
	}

	public function hasControlChars( string $value ): bool
	{
		return preg_match( '/[\x00-\x1F\x7F]/', $value ) === 1;
	}

	/**
	 * Whether a path segment URL-decodes (one or more times) into a separator, `.`, `..`
	 * or a control character.
	 */
	public function isEncodedTraversal( string $segment ): bool
	{
		for ( $i = 0; $i < 5; $i++ ) {
			$decoded = rawurldecode( $segment );

			if ( $decoded === $segment ) {
				return false;
			}

			if (
				$decoded === '.'
				|| $decoded === '..'
				|| strpbrk( $decoded, '/\\' ) !== false
				|| $this->hasControlChars( $decoded )
			) {
				return true;
			}

			$segment = $decoded;
		}

		// Still changing after several rounds of decoding: refuse rather than guess.
		return true;
	}
}
