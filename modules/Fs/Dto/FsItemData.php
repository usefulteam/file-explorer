<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Dto;

defined( 'ABSPATH' ) || exit;

/**
 * A file or directory as sent to REST clients (list entries and every single-item result).
 *
 * This is a simplified & modified version of WpDirListItemData. Items built from the filesystem
 * (uploads, archives, copy/move results...) come from `FileSystemService`; this class never
 * touches the filesystem itself.
 *
 * @see WpDirListItemData (modules/Fs/Dto/WpDirListItemData.php)
 * @see \Usefulteam\FileExplorer\Api\Controllers\FileSystemController (api/Controllers/FileSystemController.php)
 */
final readonly class FsItemData
{
	/**
	 * @param string                  $name         Name of the file or directory.
	 * @param string|null             $wppath       Path relative to the WP root dir, with a leading slash
	 *                                              (e.g. `/wp-content/a.txt`). Never an absolute path.
	 *                                              Null if unknown.
	 * @param string                  $permsn       Octal representation of permissions formatted in string.
	 * @param int|null                $size         Size of the file in bytes. Null if unknown.
	 * @param int|null                $lastmodunix  Last modified time as a Unix timestamp. Null if unknown.
	 * @param 'f'|'d'                 $type         Type of the item: 'f' for file or 'd' for directory.
	 * @param FsItemData[]|null       $files        Children of a directory that the listing descended into
	 *                                              (see the list route's `depth`). Null otherwise.
	 * @param string|null             $mime         Mime type of a file when known (e.g. after an upload). Null otherwise.
	 */
	public function __construct(
		public string $name,
		public ?string $wppath = null,
		public string $permsn = '',
		public ?int $size = null,
		public ?int $lastmodunix = null,
		public string $type = 'f',
		public ?array $files = null,
		public ?string $mime = null,
	) {
	}

	/**
	 * @param array<string, mixed> $data Item fields, e.g. from a decoded response.
	 */
	public static function fromArray( array $data ): self
	{
		/** @var FsItemData[] $files */
		$files = [];

		if ( !empty( $data['files'] ) && is_array( $data['files'] ) ) {
			foreach ( $data['files'] as $file ) {
				if ( $file instanceof FsItemData ) {
					$files[] = $file;
					continue;
				}

				if ( is_array( $file ) ) {
					$files[] = FsItemData::fromArray( $file );
					continue;
				}
			}
		}

		return new self(
			name: isset( $data['name'] ) && is_string( $data['name'] ) ? $data['name'] : '',
			wppath: isset( $data['wppath'] ) && is_string( $data['wppath'] ) ? $data['wppath'] : '',
			permsn: isset( $data['permsn'] ) && is_string( $data['permsn'] ) ? $data['permsn'] : '',
			size: ! empty( $data['size'] ) && is_numeric( $data['size'] ) ? intval( $data['size'] ) : null,
			lastmodunix: ! empty( $data['lastmodunix'] ) && is_numeric( $data['lastmodunix'] ) ? absint( $data['lastmodunix'] ) : null,
			type: isset( $data['type'] ) && $data['type'] === 'd' ? 'd' : 'f',
			files: ! empty( $data['files'] ) && is_array( $data['files'] ) ? $files : null,
			mime: isset( $data['mime'] ) && is_string( $data['mime'] ) && $data['mime'] !== '' ? $data['mime'] : null,
		);
	}

	/**
	 * Create FsItemData from WpDirListItemData.
	 *
	 * @param WpDirListItemData $data         Instance of WpDirListItemData.
	 * @param string|null       $parentWpPath WP-relative path of the listed directory (e.g. `/wp-content/images`,
	 *                                        `/` for the root), used to build `wppath` here and in nested `files`.
	 *                                        Null to leave `wppath` null. Never pass an absolute FS path.
	 *
	 * @return FsItemData
	 */
	public static function fromWpDirListItemData( WpDirListItemData $data, ?string $parentWpPath = null ): self
	{
		$wppath = $parentWpPath === null ? null : rtrim( $parentWpPath, '/' ) . '/' . $data->name;

		return new self(
			name: $data->name,
			wppath: $wppath,
			permsn: $data->permsn,
			size: is_numeric( $data->size ) ? intval( $data->size ) : null,
			lastmodunix: is_numeric( $data->lastmodunix ) ? absint( $data->lastmodunix ) : null,
			type: $data->type === 'd' ? 'd' : 'f',
			files: $data->files === false
				? null
				: array_map(
					fn ( WpDirListItemData $child_item ): FsItemData => self::fromWpDirListItemData( $child_item, $wppath ),
					array_values( $data->files )
				),
		);
	}
}
