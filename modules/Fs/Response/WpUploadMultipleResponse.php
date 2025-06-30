<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

use Usefulteam\FileExplorer\Modules\Fs\Dto\WpUploadResultData;
use WP_Error;

final readonly class WpUploadMultipleResponse
{
	/**
	 * @param bool $success The response success status.
	 * @param string $message The response message.
	 * @param array<WpUploadResultData|WP_Error>|WP_Error $data The response data.
	 */
	public function __construct(
		public bool $success,
		public string $message,
		public array|WP_Error $data = [],
	) {
	}
}
