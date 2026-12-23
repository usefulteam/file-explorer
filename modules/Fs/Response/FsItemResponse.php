<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;

defined( 'ABSPATH' ) || exit;

final readonly class FsItemResponse
{
	public function __construct(
		public bool $success,
		public string $message,
		public ?FsItemData $data = null,
	) {
	}
}
