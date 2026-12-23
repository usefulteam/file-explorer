<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs;

use Usefulteam\FileExplorer\Api\ApiRoutes;

defined( 'ABSPATH' ) || exit;

final readonly class FsSetup
{
	public function __construct()
	{
		// ApiRoutes hooks `rest_api_init` itself.
		new ApiRoutes();
	}
}
