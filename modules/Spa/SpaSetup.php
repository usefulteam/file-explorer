<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Spa;

defined( 'ABSPATH' ) || exit;

final readonly class SpaSetup
{
	public function __construct()
	{
		// The files belong to the whole network, so on multisite the page is in the network admin.
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', [ $this, 'registerPage' ] );
	}

	public function registerPage(): void
	{
		( new AdminPage() )->register();
	}
}
