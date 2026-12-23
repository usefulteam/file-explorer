<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Usefulteam\FileExplorer\Modules\Spa\AdminPage;
use Usefulteam\FileExplorer\Modules\Spa\SpaSetup;

final class AdminPageTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		Functions\stubEscapeFunctions();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'rest_url' )->alias( static fn ( string $path ): string => "https://example.test/wp-json/$path" );
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => "https://example.test/wp-admin/$path" );
		Functions\when( 'network_admin_url' )->justReturn( 'https://example.test/wp-admin/network/' );
		Functions\when( 'site_url' )->justReturn( 'https://example.test' );
		Functions\when( 'plugins_url' )->alias( static fn ( string $path ): string => "https://example.test/wp-content/plugins/file-explorer/$path" );
		Functions\when( 'wp_create_nonce' )->justReturn( 'abc123' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_language_attributes' )->justReturn( 'lang="en-US"' );
		Functions\when( 'get_bloginfo' )->justReturn( '</title><script>alert(1)</script>' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn ( mixed $data, int $flags = 0 ): string|false => json_encode( $data, $flags ) );

		$this->makeTree( [
			'build' => [
				'manifest.json' => (string) json_encode( [
					'src/main.tsx' => [
						'file'    => 'assets/main-1.js',
						'css'     => [ 'assets/main-1.css' ],
						'imports' => [ '_shared.js' ],
					],
					'_shared.js'   => [ 'file' => 'assets/shared-1.js' ],
				] ),
			],
		] );
	}

	/**
	 * The page is in the network admin on multisite, which doesn't load plugins that are only
	 * active on a subsite.
	 */
	public function testPluginCanOnlyBeActivatedNetworkWide(): void
	{
		$plugin = (string) file_get_contents( dirname( __DIR__, 2 ) . '/file-explorer.php' );

		$this->assertMatchesRegularExpression( '/^ \* Network: true\r?$/m', $plugin );
	}

	public function testPageLoadsTheBuiltAssets(): void
	{
		$html = (string) $this->page()->html();
		$base = 'https://example.test/wp-content/plugins/file-explorer/build/assets';

		$this->assertStringContainsString( "<script type=\"module\" src=\"$base/main-1.js\">", $html );
		$this->assertStringContainsString( "<link rel=\"stylesheet\" href=\"$base/main-1.css\">", $html );
		$this->assertStringContainsString( "<link rel=\"modulepreload\" href=\"$base/shared-1.js\">", $html );
		$this->assertStringContainsString( '<div id="file-explorer"></div>', $html );
	}

	public function testPageEscapesAndLeaksNoServerPath(): void
	{
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/</script><b>&' );

		$html = (string) $this->page()->html();

		$this->assertNoAbsolutePath( $html );
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringNotContainsString( '</script><b>', $html );
		$this->assertSame( 'https://example.test/</script><b>&', $this->config( $html )['adminUrl'] );
	}

	public function testConfigDescribesTheUserAndSite(): void
	{
		$config = $this->config( (string) $this->page()->html() );

		$this->assertSame( 'https://example.test/wp-json/file-explorer/v1', $config['restUrl'] );
		$this->assertSame( 'abc123', $config['nonce'] );
		$this->assertStringEndsWith( ':7', $config['storageKey'] );
		$this->assertSame( [ 'write' => true, 'delete' => true, 'chmod' => true ], $config['can'] );
	}

	public function testReadOnlyModeIsPassedOn(): void
	{
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( false );

		$config = $this->config( (string) $this->page()->html() );

		$this->assertSame( [ 'write' => false, 'delete' => false, 'chmod' => false ], $config['can'] );
	}

	public function testMissingOrBrokenBuildGivesNoPage(): void
	{
		$this->assertNull( ( new AdminPage( ABSPATH . 'nope' ) )->html() );

		file_put_contents( ABSPATH . 'build/manifest.json', '{"other": {}}' );
		$this->assertNull( $this->page()->html() );

		file_put_contents( ABSPATH . 'build/manifest.json', 'not json' );
		$this->assertNull( $this->page()->html() );
	}

	public function testMenuNeedsTheListCapability(): void
	{
		$capability = null;

		Functions\when( 'add_menu_page' )->alias( static function ( string $page, string $menu, string $cap ) use ( &$capability ): string {
			$capability = $cap;

			return 'toplevel_page_file-explorer';
		} );

		Actions\expectAdded( 'load-toplevel_page_file-explorer' )->once();

		$this->page()->register();

		$this->assertSame( 'manage_options', $capability );
	}

	public function testPageIsInTheNetworkAdminOnMultisite(): void
	{
		Actions\expectAdded( 'admin_menu' )->once();
		new SpaSetup();

		Functions\when( 'is_multisite' )->justReturn( true );

		Actions\expectAdded( 'network_admin_menu' )->once();
		new SpaSetup();

		$this->assertSame( 'https://example.test/wp-admin/network/', $this->config( (string) $this->page()->html() )['adminUrl'] );
	}

	private function page(): AdminPage
	{
		return new AdminPage( ABSPATH . 'build' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function config( string $html ): array
	{
		$this->assertSame( 1, preg_match( '~<script type="application/json" id="file-explorer-config">(.*?)</script>~s', $html, $match ) );

		return json_decode( $match[1], true, flags: JSON_THROW_ON_ERROR );
	}
}
