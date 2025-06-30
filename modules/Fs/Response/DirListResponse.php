<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;

final readonly class DirListResponse
{
	/**
	 * @param bool                   $success Whether the request was successful.
	 * @param string                 $message Message to display to the user.
	 * @param FsItemData[]|null $data    Data to return to the client.
	 */
	public function __construct(
		public bool $success,
		public string $message,
		public ?array $data = null,
	) {
	}
}
