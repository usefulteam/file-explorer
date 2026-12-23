<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Dto;

defined( 'ABSPATH' ) || exit;

/**
 * A text file with its contents, as sent to REST clients.
 */
final readonly class FileContentData
{
	/**
	 * @param string      $name        File name.
	 * @param string|null $wppath      Path relative to the WP root dir. Never an absolute path.
	 * @param int         $size        Size of `$content` in bytes.
	 * @param int|null    $lastmodunix Last modified time as a Unix timestamp. Null if unknown.
	 * @param string      $content     The whole file, as valid UTF-8.
	 * @param bool        $editable    Whether the current user may save this file.
	 */
	public function __construct(
		public string $name,
		public ?string $wppath,
		public int $size,
		public ?int $lastmodunix,
		public string $content,
		public bool $editable,
	) {
	}
}
