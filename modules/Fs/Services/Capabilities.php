<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use Closure;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The single source of truth for who may use the file explorer, and for which operation.
 *
 * Used by both layers: the REST routes' `permission_callback` (so unauthorised users get
 * WordPress's standard `rest_forbidden` before any controller runs) and `FileSystemService`
 * (defence in depth, in case the service is called from non-REST code).
 *
 * - The required capability is `manage_options` on a single site and `manage_network_options`
 *   (super admin) on multisite, because the WordPress root is shared by every site of a network.
 *   Filterable with `file_explorer_capability`.
 * - When file modifications are disallowed (`DISALLOW_FILE_MODS`, see `fileModsDisallowed()`),
 *   every operation except `list` and `read` is refused with a 403 `file_mods_disallowed`.
 */
final class Capabilities
{
	/** List directory contents. */
	public const string LIST = 'list';

	/** Read file contents. */
	public const string READ = 'read';

	/** Create or change files: create, save, rename, copy, move, upload, archive, extract. */
	public const string WRITE = 'write';

	/** Delete files or directories. */
	public const string DELETE = 'delete';

	/** Change permissions. */
	public const string CHMOD = 'chmod';

	/** Operations that don't modify the filesystem. */
	private const array READ_ONLY = [ self::LIST, self::READ ];

	/**
	 * The capability a user needs for `$operation`.
	 *
	 * @param string $operation One of the operation constants.
	 */
	public static function requiredCapability( string $operation ): string
	{
		$capability = is_multisite() ? 'manage_network_options' : 'manage_options';

		/**
		 * Filters the capability required to perform a file explorer operation.
		 *
		 * Lowering it below `manage_options` (or `manage_network_options` on multisite) gives
		 * that role write access to the whole WordPress install, including `wp-config.php`.
		 *
		 * @param string $capability The required capability.
		 * @param string $operation  One of 'list', 'read', 'write', 'delete', 'chmod'.
		 */
		$filtered = apply_filters( 'file_explorer_capability', $capability, $operation );

		return is_string( $filtered ) && $filtered !== '' ? $filtered : $capability;
	}

	/**
	 * Whether the current user has the capability required for `$operation`.
	 *
	 * Ignores `DISALLOW_FILE_MODS`; use `check()` for the full decision.
	 *
	 * @param string $operation One of the operation constants.
	 */
	public static function can( string $operation ): bool
	{
		return current_user_can( self::requiredCapability( $operation ) );
	}

	/**
	 * Whether `$operation` modifies the filesystem.
	 */
	public static function isWrite( string $operation ): bool
	{
		return ! in_array( $operation, self::READ_ONLY, true );
	}

	/**
	 * Whether file modifications are disallowed on this site.
	 *
	 * True when `DISALLOW_FILE_MODS` is true, read through core's `wp_is_file_mod_allowed()`
	 * (so core's `file_mod_allowed` filter, context `file_explorer`, applies too).
	 *
	 * Site owners set `DISALLOW_FILE_MODS` to stop administrators from changing code (no
	 * plugin/theme installs or updates). This plugin can write any file under the WordPress
	 * root, so by default it honours the constant and only allows listing and reading.
	 * Returning false from `file_explorer_respect_disallow_file_mods` re-enables writes, which
	 * defeats the purpose of the constant: anyone with the required capability can then write
	 * PHP code to the server again.
	 */
	public static function fileModsDisallowed(): bool
	{
		if ( wp_is_file_mod_allowed( 'file_explorer' ) ) {
			return false;
		}

		/**
		 * Filters whether the file explorer honours `DISALLOW_FILE_MODS`.
		 *
		 * @param bool $respect Whether to refuse write, delete and chmod operations while file
		 *                      modifications are disallowed. Default true.
		 */
		return (bool) apply_filters( 'file_explorer_respect_disallow_file_mods', true );
	}

	/**
	 * Full authorisation check for `$operation`: capability, then `DISALLOW_FILE_MODS`.
	 *
	 * @param string $operation One of the operation constants.
	 *
	 * @return true|WP_Error 403 `capability_not_allowed` or `file_mods_disallowed`.
	 */
	public static function check( string $operation ): true|WP_Error
	{
		if ( ! self::can( $operation ) ) {
			return new WP_Error(
				code: 'capability_not_allowed',
				message: __( 'You are not allowed to perform this file operation.', 'file-explorer' ),
				data: ['status' => 403]
			);
		}

		return self::fileModsCheck( $operation );
	}

	/**
	 * A REST `permission_callback` for `$operation`.
	 *
	 * Returns false when the capability is missing, so WordPress answers with its standard
	 * `rest_forbidden` (401 when logged out, 403 otherwise), or a 403 `file_mods_disallowed`
	 * WP_Error for write operations while file modifications are disallowed.
	 *
	 * @param string $operation One of the operation constants.
	 *
	 * @return Closure(): (bool|WP_Error)
	 */
	public static function permissionCallback( string $operation ): Closure
	{
		return static function () use ( $operation ): bool|WP_Error {
			if ( ! self::can( $operation ) ) {
				return false;
			}

			return self::fileModsCheck( $operation );
		};
	}

	/**
	 * @return true|WP_Error 403 `file_mods_disallowed` for a write operation while file
	 *                       modifications are disallowed.
	 */
	private static function fileModsCheck( string $operation ): true|WP_Error
	{
		if ( self::isWrite( $operation ) && self::fileModsDisallowed() ) {
			return new WP_Error(
				code: 'file_mods_disallowed',
				message: __( 'File modifications are disallowed on this site (DISALLOW_FILE_MODS).', 'file-explorer' ),
				data: ['status' => 403]
			);
		}

		return true;
	}
}
