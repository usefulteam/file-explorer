<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Api\Controllers;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class BaseController
{
	protected function wpErrorToHttpStatus( WP_Error $error ): int
	{
		$error_data = $error->get_error_data();

		if ( is_array( $error_data ) && isset( $error_data['status'] ) ) {
			return (int) $error_data['status'];
		}

		return 500;
	}
}
