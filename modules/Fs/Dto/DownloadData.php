<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Dto;

defined( 'ABSPATH' ) || exit;

/**
 * A file that may be streamed to the client.
 *
 * Internal: it holds an absolute path, so it must never be put in a response body.
 */
final readonly class DownloadData
{
	/**
	 * @param string $file  Resolved absolute path.
	 * @param string $name  File name to offer to the client.
	 * @param int    $size  Size in bytes.
	 * @param int    $mtime Last modified time as a Unix timestamp.
	 */
	public function __construct(
		public string $file,
		public string $name,
		public int $size,
		public int $mtime,
	) {
	}
}
