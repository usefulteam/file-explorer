<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpUploadResultData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;

final readonly class UploadMultipleResponse
{
	/**
	 * @param bool $success The response success status.
	 * @param string $message The response message.
	 * @param array<FsItemData|WP_Error>|WP_Error $data The response data.
	 */
	public function __construct(
		public bool $success,
		public string $message,
		public array|WP_Error $data = [],
	) {
	}

	/**
	 * @param WpUploadMultipleResponse $response  The raw upload results (with absolute paths).
	 * @param FileSystemService|null   $fsService Optional. Service used to make paths WP-relative. Default null.
	 */
	public static function fromWpUploadMultipleResponse( WpUploadMultipleResponse $response, ?FileSystemService $fsService = null ): self
	{
		/** @var array<FsItemData|WP_Error> $data */
		$data = [];

		if ( is_array( $response->data ) ) {
			foreach ( $response->data as $item ) {
				if ( $item instanceof WP_Error ) {
					$data[] = $item;
					continue;
				}

				if ( $item instanceof WpUploadResultData ) {
					$data[] = FsItemData::fromWpUploadResultData( $item, $fsService );
					continue;
				}
			}
		}

		return new self(
			success: $response->success,
			message: $response->message,
			data: $data,
		);
	}
}
