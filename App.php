<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer;

use Usefulteam\FileExplorer\Modules\Fs\FsSetup;

final readonly class App
{
	public function __construct()
	{
		add_action( 'plugins_loaded', [ $this, 'setupModules' ] );
	}

	public function setupModules(): void
	{
		new FsSetup();
		// Modules\Spa\SpaSetup (the admin UI) is still a stub; wire it here once it does something.
	}
}
