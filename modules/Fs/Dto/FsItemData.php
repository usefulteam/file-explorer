<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Dto;

use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;

/**
 * DTO for item in the list returned by FileSystemController::list()
 *
 * This is a simplified & modified version of WpDirListItemData.
 *
 * @see /wp-content/plugins/file-explorer/modules/Fs/Dto/WpDirListItemData.php
 * @see /wp-content/plugins/file-explorer/api/Controllers/FileSystemController.php
 */
final readonly class FsItemData
{
	/**
	 * @param string                  $name         Name of the file or directory.
	 * @param string|null             $wppath       Relative path to the WP root dir path. 
	 *                                              Null if not set, to reduce payload data when sending response.
	 *                                              The clients can however build wppath property easily.
	 * @param string                  $permsn       Octal representation of permissions formatted in string.
	 * @param int|null                $size         Size of the file in bytes. Null if unknown.
	 * @param int|null                $lastmodunix  Last modified time as a Unix timestamp. Null if unknown.
	 * @param 'f'|'d'                 $type         Type of the item: 'f' for file or 'd' for directory.
	 * @param FsItemData[]|null       $files        If the item is a directory and recursive is true,
	 *                                              this will contain a nested array of files. Null otherwise.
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

	/**
	 * Create FsItemData from an upload result, without exposing the absolute path of the file.
	 *
	 * @param WpUploadResultData     $data      The upload result (its `file` is an absolute path).
	 * @param FileSystemService|null $fsService Optional. Service used to make `wppath` WP-relative.
	 *                                          Default null (creates one).
	 */
	public static function fromWpUploadResultData( WpUploadResultData $data, ?FileSystemService $fsService = null ): self
	{
		$file_path   = wp_normalize_path( $data->file );
		$wppath      = ( $fsService ?? new FileSystemService() )->fsPathToWpPath( $file_path );
		$file_permsn = @fileperms( $file_path );
		$file_size   = @filesize( $file_path );
		$lastmodunix = @filemtime( $file_path );

		return new self(
			name: basename( $file_path ),
			wppath: $wppath,
			permsn: $file_permsn === false ? '' : substr( sprintf( '%o', $file_permsn ), -4 ),
			size: $file_size === false ? null : $file_size,
			lastmodunix: $lastmodunix === false ? null : $lastmodunix,
			type: 'f',
			mime: $data->type === '' ? null : $data->type,
		);
	}

	public static function fromArchiveResultData( ArchiveResultData $data, ?FileSystemService $fsService = null ): self
	{
		return self::fromWpUploadResultData( $data, $fsService );
	}
}
