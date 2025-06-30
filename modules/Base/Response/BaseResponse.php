<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Base\Response;

readonly class BaseResponse
{
	public function __construct(
		public bool $success,
		public string $message,
		public mixed $data = null,
	) {
	}
}
