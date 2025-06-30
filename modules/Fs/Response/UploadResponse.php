<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

use Usefulteam\FileExplorer\Modules\Fs\Dto\WpUploadResultData;

final readonly class UploadResponse
{
	public function __construct(
		public bool $success,
		public string $message,
		public ?WpUploadResultData $data = null,
	) {
	}
}
