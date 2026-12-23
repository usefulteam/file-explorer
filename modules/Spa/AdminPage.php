<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Spa;

use Usefulteam\FileExplorer\Config;
use Usefulteam\FileExplorer\Modules\Fs\Services\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * The "File Explorer" page in wp-admin, which runs the SolidJS app of `ui/`.
 *
 * It's a full-screen document of its own, without the wp-admin menu and styles, so neither can
 * break the other. Vite builds the app into `build/`; its manifest names the files to load.
 *
 * Being able to open the page grants nothing: every request of the app is authorised by the REST
 * API again.
 */
final readonly class AdminPage
{
	public const string SLUG = 'file-explorer';

	/** Entry of the app in Vite's manifest. */
	private const string ENTRY = 'src/main.tsx';

	/** Applies the saved theme before the first paint (see `ui/src/services/theme.ts`). */
	private const string THEME_SCRIPT = 'try{var t=localStorage.getItem("file_explorer_theme");if(t==="light"||t==="dark")document.documentElement.setAttribute("data-theme",t)}catch(e){}';

	private string $buildDir;

	/**
	 * @param string|null $buildDir Directory of the built app. Default null (the plugin's `build/`).
	 */
	public function __construct( ?string $buildDir = null )
	{
		$this->buildDir = $buildDir ?? dirname( Config::pluginFile() ) . '/build';
	}

	/**
	 * Add the menu item. For the `admin_menu` or `network_admin_menu` action.
	 */
	public function register(): void
	{
		$hook = add_menu_page(
			__( 'File Explorer', 'file-explorer' ),
			__( 'File Explorer', 'file-explorer' ),
			Capabilities::requiredCapability( Capabilities::LIST ),
			self::SLUG,
			'__return_null',
			'dashicons-portfolio',
			76
		);

		// Runs after WordPress checked the capability and before it prints the wp-admin header.
		add_action( "load-$hook", [ $this, 'serve' ] );
	}

	/**
	 * Print the page and stop, so the wp-admin header never follows.
	 */
	public function serve(): never
	{
		$html = $this->html();

		if ( $html === null ) {
			wp_die(
				esc_html__( 'The user interface of File Explorer has not been built. Install the plugin from a release zip, or run "pnpm install" and "pnpm build" in its ui directory.', 'file-explorer' ),
				esc_html__( 'File Explorer', 'file-explorer' ),
				[ 'response' => 500, 'back_link' => true ]
			);
		}

		header( 'Content-Type: text/html; charset=UTF-8' );

		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in html().
		exit;
	}

	/**
	 * The whole HTML document, or null if the app hasn't been built.
	 */
	public function html(): ?string
	{
		$assets = $this->assets();

		if ( $assets === null ) {
			return null;
		}

		$tags = '';

		foreach ( $assets['css'] as $file ) {
			$tags .= '<link rel="stylesheet" href="' . esc_url( $this->assetUrl( $file ) ) . '">' . "\n";
		}

		foreach ( $assets['preload'] as $file ) {
			$tags .= '<link rel="modulepreload" href="' . esc_url( $this->assetUrl( $file ) ) . '">' . "\n";
		}

		$tags .= '<script type="module" src="' . esc_url( $this->assetUrl( $assets['js'] ) ) . '"></script>';

		$title = sprintf(
			/* translators: %s: site name */
			__( 'File Explorer ‹ %s', 'file-explorer' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);

		return implode( "\n", [
			'<!DOCTYPE html>',
			'<html ' . get_language_attributes( 'html' ) . '>',
			'<head>',
			'<meta charset="UTF-8">',
			'<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">',
			'<meta name="robots" content="noindex, nofollow">',
			'<title>' . esc_html( $title ) . '</title>',
			'<script>' . self::THEME_SCRIPT . '</script>',
			'<script type="application/json" id="file-explorer-config">' . $this->configJson() . '</script>',
			$tags,
			'</head>',
			'<body><div id="file-explorer"></div></body>',
			'</html>',
			'',
		] );
	}

	/**
	 * Settings of the app (see `ui/src/services/config.ts`), as JSON that is safe inside `<script>`.
	 */
	private function configJson(): string
	{
		$config = [
			'restUrl'    => untrailingslashit( rest_url( 'file-explorer/v1' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'nonceUrl'   => admin_url( 'admin-ajax.php?action=rest-nonce' ),
			'adminUrl'   => is_multisite() ? network_admin_url() : admin_url(),
			// Sites in different directories of one host share their localStorage.
			'storageKey' => 'file_explorer:' . substr( md5( site_url() ), 0, 8 ) . ':' . get_current_user_id(),
			'can'        => [
				'write'  => Capabilities::check( Capabilities::WRITE ) === true,
				'delete' => Capabilities::check( Capabilities::DELETE ) === true,
				'chmod'  => Capabilities::check( Capabilities::CHMOD ) === true,
			],
			// An object, also when nothing is translated.
			'strings'    => (object) UiStrings::translated(),
		];

		return (string) wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * The files the page has to load, from Vite's manifest.
	 *
	 * @return array{js: string, css: string[], preload: string[]}|null Relative to the build directory.
	 */
	private function assets(): ?array
	{
		$file     = $this->buildDir . '/manifest.json';
		$manifest = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
		$entry    = $manifest[ self::ENTRY ] ?? null;

		if ( ! is_array( $entry ) || ! is_string( $entry['file'] ?? null ) ) {
			return null;
		}

		$css     = $entry['css'] ?? [];
		$preload = [];

		foreach ( $entry['imports'] ?? [] as $import ) {
			$preload[] = $manifest[ $import ]['file'];
			$css       = array_merge( $manifest[ $import ]['css'] ?? [], $css );
		}

		return [
			'js'      => $entry['file'],
			'css'     => $css,
			'preload' => $preload,
		];
	}

	private function assetUrl( string $file ): string
	{
		return plugins_url( "build/$file", Config::pluginFile() );
	}
}
