<?php

declare( strict_types=1 );

/**
 * Plugin Name: File Manager | File Explorer
 * Description: WordPress file manager / file explorer to manage files and directories without FTP access.
 * Version: 0.2.0
 * Author: Useful Team
 * Author URI: https://usefulteam.com
 * Text Domain: file-explorer
 * Domain Path: /languages/
 * License: GPL-3.0-or-later
 * License URI: https://choosealicense.com/licenses/gpl-3.0/
 * Requires PHP: 8.4
 * Requires at least: 6.8
 * Network: true
 */

defined( 'ABSPATH' ) || exit;

define( 'FILE_EXPLORER_PLUGIN_FILE', __FILE__ );

require_once __DIR__ . '/vendor/autoload.php';

new \Usefulteam\FileExplorer\App();
