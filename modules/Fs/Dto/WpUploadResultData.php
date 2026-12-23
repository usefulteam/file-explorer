<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Dto;

defined( 'ABSPATH' ) || exit;

readonly class WpUploadResultData
{
	/**
	 * @param string $file Absolute path of the newly-uploaded file.
	 * @param string $url  URL of the newly-uploaded file.
	 * @param string $type Mime type of the newly-uploaded file.
	 */
	public function __construct(
		public string $file,
		public string $url,
		public string $type,
	) {
	}

	/**
	 * @param array<string, mixed> $data The array returned by `wp_handle_upload()`.
	 */
	public static function fromArray( array $data ): self
	{
		return new self(
			file: isset( $data['file'] ) && is_string( $data['file'] ) ? $data['file'] : '',
			url: isset( $data['url'] ) && is_string( $data['url'] ) ? $data['url'] : '',
			type: isset( $data['type'] ) && is_string( $data['type'] ) ? $data['type'] : '',
		);
	}
}
