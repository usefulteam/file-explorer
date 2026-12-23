<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

use Usefulteam\FileExplorer\Modules\Fs\Dto\UploadItemResultData;

defined( 'ABSPATH' ) || exit;

/**
 * Response of the batch upload route.
 *
 * `success` is true when at least one file was uploaded (status 200 or 207); `data` lists one
 * result per file, in input order, or is null when the request as a whole was refused.
 */
final readonly class UploadMultipleResponse
{
	/**
	 * @param bool                        $success Whether at least one file was uploaded.
	 * @param string                      $message The response message.
	 * @param UploadItemResultData[]|null $data    One result per file, or null.
	 */
	public function __construct(
		public bool $success,
		public string $message,
		public ?array $data = null,
	) {
	}
}
