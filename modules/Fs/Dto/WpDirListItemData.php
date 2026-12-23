<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Dto;

defined( 'ABSPATH' ) || exit;

/**
 * DTO for item in the list returned by WP_Filesystem_Direct::dirlist()
 *
 * @see https://developer.wordpress.org/reference/classes/wp_filesystem_direct/dirlist/
 * @link https://developer.wordpress.org/reference/classes/wp_filesystem_direct/dirlist/#return
 */
final readonly class WpDirListItemData
{
	/**
	 * @param string                    $name         Name of the file or directory.
	 * @param string                    $perms        *nix representation of permissions.
	 * @param string                    $permsn        Octal representation of permissions.
	 * @param int|string|false          $number       Number of the item. Custom — not in WP core dirlist().
	 * @param string|false              $owner        Owner name or ID. False if unknown.
	 * @param string|false              $group        Group name or ID. False if unknown.
	 * @param int|string|false          $size         Size of the file in bytes. False if unknown.
	 * @param int|string|false          $lastmodunix  Last modified time as a Unix timestamp. False if unknown.
	 * @param string|false              $lastmod      Last modified date in human-readable format. False if unknown.
	 * @param string|false              $time         Last modified time in human-readable format. False if unknown.
	 * @param string                    $type         Type of the item. Either 'f' for file or 'd' for directory.
	 * @param WpDirListItemData[]|false $files        If the item is a directory and recursive is true,
	 *                                                this will contain a nested array of files. False otherwise.
	 */
	public function __construct(
		public string $name = '',
		public string $perms = '',
		public string $permsn = '',
		public int|string|false $number = false,
		public string|false $owner = false,
		public string|false $group = false,
		public int|string|false $size = false,
		public int|string|false $lastmodunix = false,
		public string|false $lastmod = false,
		public string|false $time = false,
		public string $type = 'f',
		public array|false $files = false,
	) {
	}

	/**
	 * @param array<string, mixed> $data One entry of `WP_Filesystem_Base::dirlist()`.
	 */
	public static function fromArray( array $data ): self
	{
		/** @var WpDirListItemData[] $files */
		$files = [];

		if ( !empty( $data['files'] ) && is_array( $data['files'] ) ) {
			foreach ( $data['files'] as $file ) {
				if ( $file instanceof WpDirListItemData ) {
					$files[] = $file;
					continue;
				}

				if ( is_array( $file ) ) {
					$files[] = WpDirListItemData::fromArray( $file );
					continue;
				}
			}
		}

		return new self(
			isset( $data['name'] ) && is_string( $data['name'] ) ? $data['name'] : '',
			perms: isset( $data['perms'] ) && is_string( $data['perms'] ) ? $data['perms'] : '',
			permsn: isset( $data['permsn'] ) && is_string( $data['permsn'] ) ? $data['permsn'] : '',
			number: isset( $data['number'] ) && ( is_int( $data['number'] ) || is_string( $data['number'] ) ) ? $data['number'] : false,
			owner: isset( $data['owner'] ) && ( is_string( $data['owner'] ) || $data['owner'] === false ) ? $data['owner'] : false,
			group: isset( $data['group'] ) && ( is_string( $data['group'] ) || $data['group'] === false ) ? $data['group'] : false,
			size: isset( $data['size'] ) && ( is_int( $data['size'] ) || is_string( $data['size'] ) ) ? $data['size'] : false,
			lastmodunix: isset( $data['lastmodunix'] ) && ( is_int( $data['lastmodunix'] ) || is_string( $data['lastmodunix'] ) ) ? $data['lastmodunix'] : false,
			lastmod: isset( $data['lastmod'] ) && ( is_string( $data['lastmod'] ) || $data['lastmod'] === false ) ? $data['lastmod'] : false,
			time: isset( $data['time'] ) && ( is_string( $data['time'] ) || $data['time'] === false ) ? $data['time'] : false,
			type: isset( $data['type'] ) && $data['type'] === 'd' ? 'd' : 'f',
			files: !isset( $data['files'] ) || $data['files'] === false ? false : $files,
		);
	}

}
