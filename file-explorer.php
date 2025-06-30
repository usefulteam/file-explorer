<?php

declare( strict_types=1 );

use Dotenv\Dotenv;

/**
 * Plugin Name: File Manager | File Explorer
 * Description: WordPress file manager / file explorer for to manage files and directories without FTP access.
 * Version: 0.1.0
 * Author: Useful Team
 * Author URI: https://usefulteam.com
 * Text Domain: file-explorer
 * Domain Path: /languages/
 * License: GPL-3.0-or-later
 * License URI: https://choosealicense.com/licenses/gpl-3.0/
 * Requires PHP: 8.3
 * Requires at least: 6.8
 */

$dotenv = Dotenv::createImmutable( ABSPATH );
$dotenv->load();
