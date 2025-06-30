<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Response;

final readonly class ChmodResponse
{
	/**
	 * @param bool    $success Whether the operation was successful.
	 * @param string  $message The response message.
	 * @param string? $data The permission mode in string-oct format (e.g. '0755') or null if the operation failed.
	 */
	public function __construct(
		public bool $success,
		public string $message,
		public ?string $data = null,
	) {
	}
}
