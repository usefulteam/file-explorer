<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;

defined( 'ABSPATH' ) || exit;

final readonly class DirListResponse
{
	/**
	 * @param bool              $success   Whether the request was successful.
	 * @param string            $message   Message to display to the user.
	 * @param FsItemData[]|null $data      Data to return to the client.
	 * @param bool              $truncated Whether the listing hit the entry cap
	 *                                     (`file_explorer_max_list_entries`) and is incomplete.
	 */
	public function __construct(
		public bool $success,
		public string $message,
		public ?array $data = null,
		public bool $truncated = false,
	) {
	}
}
