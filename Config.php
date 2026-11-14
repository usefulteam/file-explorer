<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer;

final class Config
{
	private static ?self $_instance = null;

	private string $_pluginVersion = '';

	public function __construct()
	{
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_path = self::pluginFile();

		if ( file_exists( $plugin_path ) ) {
			// No markup and no translation: the version may be requested before `init`.
			$plugin_data = get_plugin_data( $plugin_path, false, false );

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

	/**
	 * Absolute path of the plugin's main file.
	 */
	public static function pluginFile(): string
	{
		return defined( 'FILE_EXPLORER_PLUGIN_FILE' )
			? (string) FILE_EXPLORER_PLUGIN_FILE
			: __DIR__ . '/file-explorer.php';
	}

	public static function pluginVersion(): string
	{
		return self::instance()->_pluginVersion;
	}
}
