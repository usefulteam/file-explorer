<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

use Usefulteam\FileExplorer\Modules\Fs\Dto\FileContentData;

defined( 'ABSPATH' ) || exit;

final readonly class FileContentResponse
{
	public function __construct(
		public bool $success,
		public string $message,
		public ?FileContentData $data = null,
	) {
	}
}
