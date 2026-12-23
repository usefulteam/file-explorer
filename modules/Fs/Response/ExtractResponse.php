<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

use Usefulteam\FileExplorer\Modules\Fs\Dto\ExtractResultData;

defined( 'ABSPATH' ) || exit;

final readonly class ExtractResponse
{
	public function __construct(
		public bool $success,
		public string $message,
		public ?ExtractResultData $data = null,
	) {
	}
}
