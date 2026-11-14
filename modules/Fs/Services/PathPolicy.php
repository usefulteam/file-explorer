<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use WP_Error;

/**
 * What may be changed or created inside the sandbox, on top of `FileSystemService::resolve()`.
 *
 * Two lists:
 * - **Protected paths** can be listed but never written, overwritten, deleted, renamed, moved or
 *   chmodded (see `DEFAULT_PROTECTED_PATHS`; this plugin's own directory is added when it's
 *   inside the root). Filterable with `file_explorer_protected_paths`. Entry syntax, matched
 *   against the WP-relative path:
 *   - `/a/b.php`: exactly that path (`*`, `?` and `[...]` globs are allowed, never across `/`);
 *   - `/a/`: that directory and everything inside it;
 *   - `name` (no slash): a file or directory with that name anywhere.
 *   `wp-config.php` one level above the root (which WordPress supports) is always protected.
 * - **Blocked extensions** can't be created by any route (see `DEFAULT_BLOCKED_EXTENSIONS`).
 *   Every dot-segment of the name counts, not only the last one (`x.php.jpg` runs as PHP on
 *   some Apache setups), and so does a leading-dot name (`.htaccess`). Filterable with
 *   `file_explorer_blocked_extensions`.
 *
 * Both filters can only **add** entries. Removing defaults ("god mode") also needs the
 * `file_explorer_god_mode` filter to return true, and is impossible while `DISALLOW_FILE_EDIT`
 * is true. In god mode anyone with the plugin's capability can run PHP on the server.
 *
 * Paths and names are compared case-insensitively, with each segment's trailing dots and
 * spaces and any `:stream` suffix removed, so Windows aliases such as `WP-CONFIG.PHP`,
 * `wp-config.php.` and `wp-config.php::$DATA` match too. An existing path is also checked
 * through its `realpath()`, which catches symlinks and 8.3 short names.
 */
final class PathPolicy
{
	/** @var string[] */
	public const array DEFAULT_PROTECTED_PATHS = [
		'/wp-config.php',
		'/index.php',
		'/wp-*.php',
		'/wp-admin/',
		'/wp-includes/',
		'.htaccess',
		'.user.ini',
		'php.ini',
	];

	/** @var string[] */
	public const array DEFAULT_BLOCKED_EXTENSIONS = [
		'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps',
		'cgi', 'pl', 'py', 'asp', 'aspx', 'jsp', 'sh', 'htaccess', 'user.ini',
	];

	/** @var string[]|null Normalized protected entries, built on first use. */
	private ?array $protectedPaths = null;

	/** @var string[]|null Normalized blocked extensions, built on first use. */
	private ?array $blockedExtensions = null;

	/**
	 * @param string      $basePath     Normalized sandbox root without trailing slash.
	 * @param string      $realBasePath Canonical form of `$basePath`.
	 * @param string|null $pluginDir    Absolute directory of this plugin, protected when inside the root.
	 */
	public function __construct(
		private readonly string $basePath,
		private readonly string $realBasePath,
		private readonly ?string $pluginDir = null,
	)
	{
	}

	/**
	 * Refuse changing an existing path (write, overwrite, delete, rename, move-from, chmod).
	 *
	 * @param string $path            Resolved absolute path.
	 * @param bool   $includeContents Also refuse if a protected path is inside `$path` (for operations
	 *                                that affect the whole tree: delete, rename, move, recursive chmod).
	 *
	 * @return true|WP_Error 403 `protected_path`.
	 */
	public function checkModify( string $path, bool $includeContents = false ): true|WP_Error
	{
		if ( $this->isProtected( $path ) || $this->isRoot( $path ) || ( $includeContents && $this->containsProtected( $path ) ) ) {
			return $this->protectedError( $path );
		}

		return true;
	}

	/**
	 * Refuse creating (or overwriting) `$path`: protected paths and blocked file types.
	 *
	 * @param string $path Resolved absolute path of the item to create.
	 *
	 * @return true|WP_Error 403 `protected_path` or `blocked_file_type`.
	 */
	public function checkCreate( string $path ): true|WP_Error
	{
		if ( $this->isProtected( $path ) || $this->isRoot( $path ) ) {
			return $this->protectedError( $path );
		}

		$extension = $this->blockedExtension( basename( $path ) );

		if ( $extension !== null ) {
			return self::blockedError( basename( $path ), $extension );
		}

		return true;
	}

	/**
	 * Refuse reading the contents of `$path` into another file (copy source, archive source):
	 * `wp-config.php` and any directory that contains it.
	 *
	 * @param string $path Resolved absolute path.
	 *
	 * @return true|WP_Error 403 `protected_path`.
	 */
	public function checkReadInto( string $path ): true|WP_Error
	{
		foreach ( $this->candidates( $path ) as $candidate ) {
			$wp = $this->toWpPath( $candidate );

			if (
				$this->isParentWpConfig( $candidate )
				|| $wp === '/'
				|| ( $wp !== null && $wp === '/wp-config.php' )
			) {
				return $this->protectedError( $path );
			}
		}

		return true;
	}

	/**
	 * Whether `$path` (or what it resolves to) is a protected path.
	 *
	 * @param string $path Absolute path.
	 */
	public function isProtected( string $path ): bool
	{
		foreach ( $this->candidates( $path ) as $candidate ) {
			if ( $this->isParentWpConfig( $candidate ) ) {
				return true;
			}

			$wp = $this->toWpPath( $candidate );

			if ( $wp !== null && $this->matchesProtected( $wp ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a protected path entry lies (or could lie, for globs) strictly inside `$path`.
	 *
	 * Only path entries count (not names-anywhere entries, which would need a tree scan).
	 *
	 * @param string $path Absolute path.
	 */
	public function containsProtected( string $path ): bool
	{
		foreach ( $this->candidates( $path ) as $candidate ) {
			$wp = $this->toWpPath( $candidate );

			if ( $wp === null ) {
				continue;
			}

			$wp_segments = self::segments( $wp );

			foreach ( $this->protectedPaths() as $entry ) {
				if ( ! str_starts_with( $entry, '/' ) ) {
					continue;
				}

				$entry_segments = self::segments( $entry );

				if ( count( $wp_segments ) >= count( $entry_segments ) ) {
					continue;
				}

				// `$wp` is an ancestor if each of its segments matches the entry's segment at that depth.
				$is_ancestor = true;

				foreach ( $wp_segments as $depth => $segment ) {
					if ( ! $this->globMatch( $entry_segments[ $depth ], $segment ) ) {
						$is_ancestor = false;
						break;
					}
				}

				if ( $is_ancestor ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The blocked extension found in a file name, if any.
	 *
	 * @param string $name File name (a single segment).
	 *
	 * @return string|null The matching blocked extension, or null if the name is allowed.
	 */
	public function blockedExtension( string $name ): ?string
	{
		$haystack = '.' . self::normalizeSegment( $name ) . '.';

		foreach ( $this->blockedExtensions() as $extension ) {
			// Position 0 is the start of the name itself (`php.txt` is fine), not an extension.
			$position = strpos( $haystack, ".$extension.", 1 );

			if ( $position !== false ) {
				return $extension;
			}
		}

		return null;
	}

	/**
	 * A 403 `blocked_file_type` error.
	 */
	public static function blockedError( string $name, string $extension ): WP_Error
	{
		return new WP_Error(
			code: 'blocked_file_type',
			message: "Creating \"$name\" is not allowed: \".$extension\" files can be executed or configure the server.",
			data: ['status' => 403]
		);
	}

	/**
	 * Whether the protected-path and blocked-extension defaults may be removed with filters.
	 *
	 * Never while `DISALLOW_FILE_EDIT` is true.
	 */
	public function godMode(): bool
	{
		if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
			return false;
		}

		/**
		 * Filters whether the file explorer's protected paths and blocked extensions may be relaxed
		 * ("god mode"). Ignored while `DISALLOW_FILE_EDIT` is true.
		 *
		 * When true, `file_explorer_protected_paths` and `file_explorer_blocked_extensions` can
		 * remove default entries, which lets anyone with the plugin's capability upload and run
		 * PHP, or overwrite `wp-config.php`. Default false.
		 *
		 * @param bool $enabled Whether god mode is enabled.
		 */
		return (bool) apply_filters( 'file_explorer_god_mode', false );
	}

	/**
	 * @return string[] Normalized protected entries.
	 */
	public function protectedPaths(): array
	{
		if ( $this->protectedPaths !== null ) {
			return $this->protectedPaths;
		}

		$defaults = self::DEFAULT_PROTECTED_PATHS;

		if ( $this->pluginDir !== null ) {
			$plugin_dir = $this->toWpPath( rtrim( wp_normalize_path( $this->pluginDir ), '/' ) );

			if ( $plugin_dir !== null && $plugin_dir !== '/' ) {
				$defaults[] = $plugin_dir . '/';
			}
		}

		/**
		 * Filters the protected paths: listed, but never written, deleted, renamed, moved or chmodded.
		 *
		 * Entries: `/exact/path.php` (globs allowed), `/directory/` (and everything inside),
		 * or `name` (anywhere). Defaults can only be removed in god mode (`file_explorer_god_mode`).
		 *
		 * @param string[] $paths Protected entries.
		 */
		$filtered = apply_filters( 'file_explorer_protected_paths', $defaults );

		$this->protectedPaths = $this->mergeList( $defaults, $filtered, self::normalizeEntry( ... ) );

		return $this->protectedPaths;
	}

	/**
	 * @return string[] Normalized blocked extensions, without the leading dot.
	 */
	public function blockedExtensions(): array
	{
		if ( $this->blockedExtensions !== null ) {
			return $this->blockedExtensions;
		}

		/**
		 * Filters the file extensions that can't be created (upload, rename, copy, move, extract,
		 * archive). Every dot-segment of a name is checked. Defaults can only be removed in
		 * god mode (`file_explorer_god_mode`).
		 *
		 * @param string[] $extensions Extensions without the leading dot, e.g. 'php', 'user.ini'.
		 */
		$filtered = apply_filters( 'file_explorer_blocked_extensions', self::DEFAULT_BLOCKED_EXTENSIONS );

		$this->blockedExtensions = $this->mergeList(
			self::DEFAULT_BLOCKED_EXTENSIONS,
			$filtered,
			static fn ( string $extension ): string => self::normalizeSegment( ltrim( $extension, '.' ) ),
		);

		return $this->blockedExtensions;
	}

	/**
	 * Normalize a single path segment for comparisons: lowercase, no `:stream` suffix, no
	 * trailing dots or spaces.
	 */
	public static function normalizeSegment( string $segment ): string
	{
		$colon = strpos( $segment, ':' );

		if ( $colon !== false ) {
			$segment = substr( $segment, 0, $colon );
		}

		return strtolower( rtrim( $segment, '. ' ) );
	}

	/**
	 * @param string[]                  $defaults
	 * @param mixed                     $filtered  Filter result.
	 * @param callable(string): string  $normalize
	 *
	 * @return string[] Normalized, unique, non-empty entries; always including the defaults
	 *                  unless god mode is on.
	 */
	private function mergeList( array $defaults, mixed $filtered, callable $normalize ): array
	{
		$entries = is_array( $filtered ) ? array_filter( $filtered, 'is_string' ) : [];

		if ( ! $this->godMode() ) {
			$entries = array_merge( $defaults, $entries );
		}

		$entries = array_filter( array_map( $normalize, $entries ), static fn ( string $entry ): bool => $entry !== '' && $entry !== '/' );

		return array_values( array_unique( $entries ) );
	}

	/**
	 * Normalize a protected entry: names become a single normalized segment; paths get a
	 * leading slash, normalized segments and keep a trailing slash for directories.
	 */
	private static function normalizeEntry( string $entry ): string
	{
		$entry = str_replace( '\\', '/', trim( $entry ) );

		if ( ! str_contains( $entry, '/' ) ) {
			return self::normalizeSegment( $entry );
		}

		$is_dir   = str_ends_with( $entry, '/' );
		$segments = array_filter( array_map( self::normalizeSegment( ... ), explode( '/', $entry ) ), static fn ( string $s ): bool => $s !== '' );

		return '/' . implode( '/', $segments ) . ( $is_dir && $segments !== [] ? '/' : '' );
	}

	/**
	 * Whether a normalized WP-relative path matches a protected entry.
	 */
	private function matchesProtected( string $wp ): bool
	{
		$basename = basename( $wp );

		foreach ( $this->protectedPaths() as $entry ) {
			if ( ! str_starts_with( $entry, '/' ) ) {
				if ( $basename === $entry ) {
					return true;
				}

				continue;
			}

			if ( str_ends_with( $entry, '/' ) ) {
				$dir = rtrim( $entry, '/' );

				if ( $this->globMatch( $dir, $wp ) || $this->globPrefixMatch( $dir, $wp ) ) {
					return true;
				}

				continue;
			}

			if ( $this->globMatch( $entry, $wp ) ) {
				return true;
			}
		}

		return false;
	}

	private function globMatch( string $pattern, string $path ): bool
	{
		return fnmatch( $pattern, $path, FNM_PATHNAME | FNM_NOESCAPE );
	}

	/**
	 * Whether `$path` is inside the directory pattern `$dir` at any depth.
	 */
	private function globPrefixMatch( string $dir, string $path ): bool
	{
		$depth    = substr_count( $dir, '/' );
		$segments = explode( '/', $path );

		return count( $segments ) > $depth + 1
			&& $this->globMatch( $dir, implode( '/', array_slice( $segments, 0, $depth + 1 ) ) );
	}

	/**
	 * Non-empty segments of a normalized path (`/` gives none).
	 *
	 * @return string[]
	 */
	private static function segments( string $path ): array
	{
		return array_values( array_filter( explode( '/', $path ), static fn ( string $s ): bool => $s !== '' ) );
	}

	/**
	 * `$path` itself plus, if it exists, its canonical form (symlinks, 8.3 short names).
	 *
	 * @return string[] Normalized absolute paths without trailing slash.
	 */
	private function candidates( string $path ): array
	{
		$path       = rtrim( wp_normalize_path( $path ), '/' );
		$candidates = [ $path ];

		if ( file_exists( $path ) ) {
			$real = realpath( $path );

			if ( $real !== false ) {
				$candidates[] = rtrim( wp_normalize_path( $real ), '/' );
			}
		}

		return array_unique( $candidates );
	}

	/**
	 * Normalized WP-relative path (`/` for the root), or null if `$path` is outside the root.
	 */
	private function toWpPath( string $path ): ?string
	{
		$lower = strtolower( $path );

		foreach ( array_unique( [ $this->basePath, $this->realBasePath ] ) as $root ) {
			$root = strtolower( $root );

			if ( $lower === $root || str_starts_with( $lower, $root . '/' ) ) {
				$segments = array_filter(
					array_map( self::normalizeSegment( ... ), explode( '/', substr( $path, strlen( $root ) ) ) ),
					static fn ( string $s ): bool => $s !== ''
				);

				return '/' . implode( '/', $segments );
			}
		}

		return null;
	}

	private function isRoot( string $path ): bool
	{
		foreach ( $this->candidates( $path ) as $candidate ) {
			if ( $this->toWpPath( $candidate ) === '/' ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether `$path` is `wp-config.php` one level above the root.
	 */
	private function isParentWpConfig( string $path ): bool
	{
		$dir = strtolower( wp_normalize_path( dirname( $path ) ) );

		return self::normalizeSegment( basename( $path ) ) === 'wp-config.php'
			&& (
				$dir === strtolower( wp_normalize_path( dirname( $this->basePath ) ) )
				|| $dir === strtolower( wp_normalize_path( dirname( $this->realBasePath ) ) )
			);
	}

	private function protectedError( string $path ): WP_Error
	{
		return new WP_Error(
			code: 'protected_path',
			message: '"' . basename( $path ) . '" is protected and cannot be changed.',
			data: ['status' => 403]
		);
	}
}
