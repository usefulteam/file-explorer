<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Dto;

readonly class FsResultData
{
	/**
	 * @param string $item Absolute path of the item.
	 * @param string $url URL of the item.
	 * @param string $type The item's type. Can be "dir", "file", the value of item's MIME type, or item's fle extension.
	 */
	public function __construct(
		public string $item,
		public string $url,
		public string $type,
	) {
	}

	public static function fromArray( array $data ): self
	{
		return new self(
			item: isset( $data['fullPath'] ) && is_string( $data['fullPath'] ) ? $data['fullPath'] : '',
			url: isset( $data['url'] ) && is_string( $data['url'] ) ? $data['url'] : '',
			type: isset( $data['type'] ) && is_string( $data['type'] ) ? $data['type'] : '',
		);
	}
}
