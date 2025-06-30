<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

use Usefulteam\FileExplorer\Modules\Fs\Dto\ArchiveResultData;

final readonly class ArchiveResponse
{
	public function __construct(
		public bool $success,
		public string $message,
		public ?ArchiveResultData $data = null,
	) {
	}
}
