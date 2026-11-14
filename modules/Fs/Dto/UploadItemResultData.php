<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Dto;

use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;

/**
 * Result of one file in a batch upload.
 *
 * `name` is always the file name the client sent, so results can be matched to inputs (the
 * stored name, in `data.name`, may differ). On success `data` holds the uploaded item; on
 * failure `code` and `message` describe the error.
 */
final readonly class UploadItemResultData
{
	/**
	 * @param string          $name    Original (client) file name.
	 * @param bool            $success Whether this file was uploaded.
	 * @param FsItemData|null $data    The uploaded item on success, null otherwise.
	 * @param string|null     $code    Error code on failure, null otherwise.
	 * @param string|null     $message Error message on failure, null otherwise.
	 */
	public function __construct(
		public string $name,
		public bool $success,
		public ?FsItemData $data = null,
		public ?string $code = null,
		public ?string $message = null,
	) {
	}

	/**
	 * @param string                        $name      Original (client) file name.
	 * @param WpUploadResultData|WP_Error   $result    The service result for this file.
	 * @param FileSystemService|null        $fsService Optional. Service used to make paths WP-relative. Default null.
	 */
	public static function fromResult( string $name, WpUploadResultData|WP_Error $result, ?FileSystemService $fsService = null ): self
	{
		if ( $result instanceof WP_Error ) {
			return new self(
				name: $name,
				success: false,
				code: (string) $result->get_error_code(),
				message: $result->get_error_message(),
			);
		}

		return new self(
			name: $name,
			success: true,
			// Never expose the absolute path of the uploaded file.
			data: FsItemData::fromWpUploadResultData( $result, $fsService ),
		);
	}
}
