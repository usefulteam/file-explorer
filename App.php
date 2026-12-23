<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer;

use Usefulteam\FileExplorer\Modules\Fs\FsSetup;
use Usefulteam\FileExplorer\Modules\Spa\SpaSetup;

defined( 'ABSPATH' ) || exit;

final readonly class App
{
	public function __construct()
	{
		add_action( 'plugins_loaded', [ $this, 'setupModules' ] );
	}

	public function setupModules(): void
	{
		new FsSetup();
		new SpaSetup();
	}
}
