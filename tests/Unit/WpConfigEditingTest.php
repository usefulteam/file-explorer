<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Dto\DownloadData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use Usefulteam\FileExplorer\Modules\Fs\Services\WpConfigEditing;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Opening and saving `wp-config.php` with `FILE_EXPLORER_EDIT_WP_CONFIG`. The constant can't be
 * unset, so every test that defines it runs in its own process.
 */
final class WpConfigEditingTest extends TestCase
{
	private const string CONFIG = "<?php\ndefine( 'DB_PASSWORD', 'SECRET' );\nrequire_once ABSPATH . 'wp-settings.php';\n";

	/** @var string[] Capabilities the current user lacks. */
	private array $missingCaps = [];

	private FileSystemService $service;

	private FileSystemController $controller;

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->alias( fn ( string $cap ): bool => ! in_array( $cap, $this->missingCaps, true ) );
		Functions\when( 'wp_opcache_invalidate' )->justReturn( true );

		$this->makeTree( [
			'wp-config.php'     => self::CONFIG,
			'wp-config.php.bak' => self::CONFIG,
			'wp-config.bak'     => self::CONFIG,
			'blog'              => [ 'wp-config.php' => self::CONFIG ],
			'wp-content'        => [ 'plugin.php' => "<?php\n", '.env' => 'SECRET' ],
		] );

		$this->service    = new FileSystemService( $GLOBALS['wp_filesystem'] );
		$this->controller = new FileSystemController( $this->service );
	}

	public function testRefusedByDefault(): void
	{
		$this->assertLocked();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testOnlyTrueSwitchesItOn(): void
	{
		define( 'FILE_EXPLORER_EDIT_WP_CONFIG', 'false' );

		$this->assertLocked();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testCanBeOpenedAndSavedWhenSwitchedOn(): void
	{
		define( 'FILE_EXPLORER_EDIT_WP_CONFIG', true );

		$response = $this->read( '/wp-config.php' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( self::CONFIG, $response->get_data()->data->content );
		$this->assertTrue( $response->get_data()->data->editable );
		$this->assertInstanceOf( DownloadData::class, $this->service->download( '/wp-config.php' ) );

		$new      = str_replace( 'SECRET', 'CHANGED', self::CONFIG );
		$response = $this->save( '/wp-config.php', $new );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( $new, file_get_contents( ABSPATH . 'wp-config.php' ) );
		$this->assertSame( [], glob( ABSPATH . '.fe-save-*' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testNothingElseIsUnlocked(): void
	{
		define( 'FILE_EXPLORER_EDIT_WP_CONFIG', true );

		foreach ( [ '/blog/wp-config.php', '/wp-config.php.bak', '/wp-config.bak', '/wp-content/.env', '/WP-CONFIG.PHP', '/wp-config.php.' ] as $path ) {
			$read = $this->read( $path );

			$this->assertNotSame( 200, $read->get_status(), $path );
			$this->assertNoAbsolutePath( $read );
			$this->assertNotSame( 200, $this->save( $path, self::CONFIG )->get_status(), $path );
		}

		$this->assertSame( 403, $this->save( '/wp-content/plugin.php', self::CONFIG )->get_status() );

		$operations = [
			'delete'  => $this->service->delete( '/wp-config.php' ),
			'rename'  => $this->service->rename( '/wp-config.php', 'x.txt' ),
			'copy'    => $this->service->copy( '/wp-config.php', '/wp-content/x.txt' ),
			'move'    => $this->service->move( '/wp-config.php', '/wp-content/x.txt' ),
			'archive' => $this->service->archive( [ '/wp-config.php' ], '/wp-content/x.zip' ),
		];

		foreach ( $operations as $name => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertSame( 'protected_path', $result->get_error_code(), $name );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testBrokenContentIsNotSaved(): void
	{
		define( 'FILE_EXPLORER_EDIT_WP_CONFIG', true );

		$response = $this->save( '/wp-config.php', "<?php\ndefine( 'DB_NAME', 'x' \nrequire ABSPATH . 'wp-settings.php';\n" );

		$this->assertSame( 422, $response->get_status() );
		$this->assertStringContainsString( 'line 3', $response->get_data()->message );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( self::CONFIG, file_get_contents( ABSPATH . 'wp-config.php' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testChangeSinceReadingIsNotOverwritten(): void
	{
		define( 'FILE_EXPLORER_EDIT_WP_CONFIG', true );

		$request = $this->request( [ 'path' => '/wp-config.php', 'content' => self::CONFIG, 'lastmodunix' => 1000 ] );

		$this->assertSame( 409, $this->controller->saveContent( $request )->get_status() );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function neededCapabilities(): array
	{
		return [ 'plugin capability' => [ 'manage_options' ], 'editing PHP' => [ 'edit_plugins' ] ];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'neededCapabilities' )]
	public function testNeedsBothCapabilities( string $cap ): void
	{
		define( 'FILE_EXPLORER_EDIT_WP_CONFIG', true );

		$this->missingCaps = [ $cap ];

		$this->assertLocked();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testDisallowFileEditWins(): void
	{
		define( 'FILE_EXPLORER_EDIT_WP_CONFIG', true );
		define( 'DISALLOW_FILE_EDIT', true );

		$this->assertLocked();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testDisallowFileModsWins(): void
	{
		define( 'FILE_EXPLORER_EDIT_WP_CONFIG', true );
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( false );

		$this->assertLocked();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testSymlinkIsNotFollowed(): void
	{
		define( 'FILE_EXPLORER_EDIT_WP_CONFIG', true );

		rename( ABSPATH . 'wp-config.php', ABSPATH . 'blog/real.php' );

		if ( ! @symlink( ABSPATH . 'blog/real.php', ABSPATH . 'wp-config.php' ) ) {
			$this->markTestSkipped( 'Symlinks cannot be created here.' );
		}

		$this->assertSame( 403, $this->read( '/wp-config.php' )->get_status() );
		$this->assertSame( 403, $this->save( '/wp-config.php', self::CONFIG )->get_status() );
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function contents(): array
	{
		return [
			'normal'               => [ self::CONFIG, true ],
			'windows line endings' => [ str_replace( "\n", "\r\n", self::CONFIG ), true ],
			'double quotes'        => [ "<?php\nrequire \"\$dir/wp-settings.php\";", true ],
			'empty'                => [ '', false ],
			'blank line first'     => [ "\n" . self::CONFIG, false ],
			'byte order mark'      => [ "\u{FEFF}" . self::CONFIG, false ],
			'cut off'              => [ "<?php\ndefine( 'DB_NAME', 'x' );\n", false ],
			'only in a comment'    => [ "<?php\n// require 'wp-settings.php';\n", false ],
			'syntax error'         => [ self::CONFIG . '}', false ],
		];
	}

	#[DataProvider( 'contents' )]
	public function testCheck( string $content, bool $valid ): void
	{
		$this->assertSame( $valid, WpConfigEditing::check( $content ) === true );
	}

	private function assertLocked(): void
	{
		$read = $this->read( '/wp-config.php' );
		$save = $this->save( '/wp-config.php', self::CONFIG . "\n" );

		$this->assertSame( 403, $read->get_status() );
		$this->assertSame( 403, $save->get_status() );
		$this->assertNoAbsolutePath( $read );
		$this->assertNoAbsolutePath( $save );
		$this->assertInstanceOf( WP_Error::class, $this->service->download( '/wp-config.php' ) );
		$this->assertSame( self::CONFIG, file_get_contents( ABSPATH . 'wp-config.php' ) );
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request( array $params ): WP_REST_Request
	{
		return new WP_REST_Request( 'POST', '/file-explorer/v1/test', $params );
	}

	private function read( string $path ): WP_REST_Response
	{
		return $this->controller->readContent( $this->request( [ 'path' => $path ] ) );
	}

	private function save( string $path, string $content ): WP_REST_Response
	{
		return $this->controller->saveContent( $this->request( [ 'path' => $path, 'content' => $content ] ) );
	}
}
