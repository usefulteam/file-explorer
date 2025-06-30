<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer;

final class Config
{
	private const string PLUGIN_FILE = 'legacyhome/legacyhome.php';

	private static ?self $_instance = null;

	private string $_pluginVersion = '';

	public function __construct()
	{
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_path = WP_PLUGIN_DIR . '/' . self::PLUGIN_FILE;

		if ( file_exists( $plugin_path ) ) {
			$plugin_data = get_plugin_data( $plugin_path );

			if ( isset( $plugin_data['Version'] ) ) {
				$this->_pluginVersion = $plugin_data['Version'];
			}
		}
	}

	public static function instance(): self
	{
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}

		return self::$_instance;
	}

	public static function pluginFile(): string
	{
		return self::PLUGIN_FILE;
	}

	public static function pluginVersion(): string
	{
		return self::instance()->_pluginVersion;
	}
}
