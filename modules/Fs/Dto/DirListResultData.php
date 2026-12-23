<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Dto;

defined( 'ABSPATH' ) || exit;

/**
 * Result of `FileSystemService::list()`.
 */
final readonly class DirListResultData
{
	/**
	 * @param WpDirListItemData[] $items     Directories first, then files, each sorted by name
	 *                                       (case-insensitive), at every level.
	 * @param bool                $truncated Whether the entry cap was hit: some entries (and the
	 *                                       `files` of some directories) are missing.
	 */
	public function __construct(
		public array $items,
		public bool $truncated = false,
	) {
	}
}
