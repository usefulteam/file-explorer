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
	 * @param string                  $type         Type of the item. Can be 'f' for file or 'd' for directory.
	 *                                              Can also be file's mime type when it's a file.
	 * @param FsItemData[]|null  $files        If the item is a directory and recursive is true,
	 *                                              this will contain a nested array of files. Null otherwise.
	 */
	public function __construct(
		public string $name,
		public ?string $wppath = null,
		public string $permsn = '',
		public ?int $size = null,
		public ?int $lastmodunix = null,
		public string $type = 'f',
		public ?array $files = null,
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
		);
	}

	/**
	 * Create FsItemData from WpDirListItemData.
	 *
	 * @param WpDirListItemData $data           Instance of WpDirListItemData.
	 * @param null|string       $contained_path Absolute path which its content is listed to generate the `wppath` property.
	 *                                          This path is supposed to be resolved as being *within* the WP root dir.
	 *                                          The caller is responsible to make sure about it. Default null.
	 *
	 * @return FsItemData 
	 */
	public static function fromWpDirListItemData( WpDirListItemData $data, ?string $contained_path = null ): self
	{
		$wp_dir_path  = null;

		if ( ! is_null( $contained_path ) ) {
			$wp_dir_path  = $data->type === 'd' ? "$contained_path/$data->name" : $contained_path;
		}

		return new self(
			name: $data->name,
			wppath: "$contained_path/$data->name",
			permsn: $data->permsn,
			size: is_numeric( $data->size ) ? intval( $data->size ) : null,
			lastmodunix: is_numeric( $data->lastmodunix ) ? absint( $data->lastmodunix ) : null,
			type: $data->type,
			files: $data->files === false
				? null
				: array_map(
					function ( WpDirListItemData $child_item ) use ( $wp_dir_path ): FsItemData
					{
						return self::fromWpDirListItemData( $child_item, $wp_dir_path );
					},
					$data->files
				),
		);
	}

	public static function fromWpUploadResultData( WpUploadResultData $data ): self
	{
		$file_path       = wp_normalize_path( $data->file );
		$wppath          = ( new FileSystemService() )->fsPathToWpPath( $file_path );
		$permission_mode = substr( sprintf( '%o', fileperms( $file_path ) ), -4 );
		$file_size       = filesize( $file_path );
		$lastmodunix     = filemtime( $file_path );

		return new self(
			name: basename( $file_path ),
			wppath: $wppath,
			permsn: $permission_mode,
			size: $file_size === false ? null : $file_size,
			lastmodunix: $lastmodunix === false ? null : $lastmodunix,
			type: $data->type,
		);
	}

	public static function fromArchiveResultData( ArchiveResultData $data ): self
	{
		return self::fromWpUploadResultData( $data );
	}
}
