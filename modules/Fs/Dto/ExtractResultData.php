<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Dto;

defined( 'ABSPATH' ) || exit;

readonly class ExtractResultData
{
	/**
	 * @param string $dir WP-relative path (e.g. `/wp-content/out`) of the directory the files were extracted to.
	 * @param FsItemData[] $items List of top-level extracted items.
	 */
	public function __construct(
		public string $dir,
		public array $items = [],
	) {
	}

	/**
	 * @param array<string, mixed> $data `dir` and `items` (FsItemData or arrays of their fields).
	 */
	public static function fromArray( array $data ): self
	{
		/** @var FsItemData[] $items */
		$items = [];

		if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
			foreach ( $data['items'] as $item ) {
				if ( $item instanceof FsItemData ) {
					$items[] = $item;
					continue;
				}

				if ( is_array( $item ) ) {
					$items[] = FsItemData::fromArray( $item );
					continue;
				}
			}
		}

		return new self(
			dir: isset( $data['dir'] ) && is_string( $data['dir'] ) ? $data['dir'] : '',
			items: $items,
		);
	}
}
