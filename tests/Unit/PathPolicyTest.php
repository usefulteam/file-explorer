<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use Usefulteam\FileExplorer\Modules\Fs\Services\PathPolicy;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use ZipArchive;

/**
 * Task 07: protected paths and blocked (executable / server-config) file types.
 */
final class PathPolicyTest extends TestCase
{
	private FileSystemService $service;

	private FileSystemController $controller;

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_upload_dir' )->justReturn( [ 'baseurl' => 'https://example.test/wp-content/uploads' ] );

		$this->makeTree( [
			'index.php'     => "<?php\n",
			'wp-config.php' => "<?php // secrets\n",
			'wp-load.php'   => "<?php\n",
			'wp-includes'   => [ 'version.php' => "<?php\n" ],
			'wp-admin'      => [ 'index.php' => "<?php\n" ],
			'wp-content'    => [
				'.htaccess' => "Deny from all\n",
				'a.jpg'     => 'jpg',
				'x.txt'     => 'x',
				'keep'      => [ 'a.txt' => 'a' ],
				'code'      => [ 'img.jpg' => 'jpg', 'sub' => [ 'run.php' => "<?php\n" ] ],
				'uploads'   => [],
			],
		] );

		$this->service    = new FileSystemService( $GLOBALS['wp_filesystem'] );
		$this->controller = new FileSystemController( $this->service );
	}

	protected function tearDown(): void
	{
		unset( $_FILES['file'] );

		parent::tearDown();
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function blockedNames(): array
	{
		return [
			'php'                => [ 'a.php' ],
			'double extension'   => [ 'a.php.jpg' ],
			'upper case'         => [ 'a.PHP' ],
			'phtml'              => [ 'a.phtml' ],
			'phar in the middle' => [ 'a.phar.txt' ],
			'shell'              => [ 'a.sh' ],
		];
	}

	#[DataProvider( 'blockedNames' )]
	public function testRenameToBlockedFileTypeIsRefused( string $name ): void
	{
		$response = $this->controller->rename( $this->request( [ 'path' => '/wp-content/a.jpg', 'new_name' => $name ] ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( 'blocked_file_type', $this->service->rename( '/wp-content/a.jpg', $name )->get_error_code() );
		$this->assertFileExists( ABSPATH . 'wp-content/a.jpg' );
	}

	public function testBlockedExtensionChecksEveryDotSegmentAndWindowsAliases(): void
	{
		$policy = new PathPolicy( rtrim( ABSPATH, '/' ), rtrim( ABSPATH, '/' ) );

		foreach ( [ 'x.php', 'x.php.jpg', 'x.PhP', 'x.php.', 'x.php ', 'x.php::$DATA', '.htaccess', '.user.ini', 'x.tar.php7' ] as $name ) {
			$this->assertNotNull( $policy->blockedExtension( $name ), $name );
		}

		foreach ( [ 'php.txt', 'a.jpg', 'photo.phpx', 'htaccess.txt', 'user.ini', 'x.zip' ] as $name ) {
			$this->assertNull( $policy->blockedExtension( $name ), $name );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function protectedPaths(): array
	{
		return [
			'wp-config.php'      => [ '/wp-config.php' ],
			'core file'          => [ '/wp-includes/version.php' ],
			'.htaccess anywhere' => [ '/wp-content/.htaccess' ],
		];
	}

	#[DataProvider( 'protectedPaths' )]
	public function testProtectedPathCannotBeChanged( string $path ): void
	{
		$responses = [
			'delete'    => $this->controller->delete( $this->request( [ 'path' => $path ] ) ),
			'move'      => $this->controller->move( $this->request( [ 'path' => $path, 'destination' => '/wp-content/uploads/moved.txt' ] ) ),
			'rename'    => $this->controller->rename( $this->request( [ 'path' => $path, 'new_name' => 'renamed.txt' ] ) ),
			'chmod'     => $this->controller->chmod( $this->request( [ 'path' => $path, 'mode' => '0777' ] ) ),
			'overwrite' => $this->controller->copy( $this->request( [ 'path' => '/wp-content/x.txt', 'destination' => $path, 'overwrite' => true ] ) ),
		];

		foreach ( $responses as $operation => $response ) {
			$this->assertSame( 403, $response->get_status(), $operation );
			$this->assertNoAbsolutePath( $response );
		}

		$this->assertSame( 'protected_path', $this->service->delete( $path )->get_error_code() );
		$this->assertSame( 'protected_path', $this->service->chmod( $path, '0777' )->get_error_code() );
		$this->assertSame( 'protected_path', $this->service->move( $path, '/wp-content/uploads/moved.txt' )->get_error_code() );
		$this->assertSame( 'protected_path', $this->service->copy( '/wp-content/x.txt', $path, overwrite: true )->get_error_code() );

		$this->assertFileExists( ABSPATH . ltrim( $path, '/' ) );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/uploads/moved.txt' );
	}

	public function testWindowsAliasesOfProtectedPathsAreProtected(): void
	{
		foreach ( [ '/WP-CONFIG.PHP', '/wp-config.php.', '/wp-config.php ', '/wp-config.php::$DATA', '/WP-INCLUDES/version.php' ] as $path ) {
			$result = $this->service->delete( $path );

			$this->assertInstanceOf( WP_Error::class, $result, $path );
			$this->assertSame( 403, $result->get_error_data()['status'], $path );
			// On Windows the sandbox may already reject some aliases (`realpath()` of a trailing-dot name).
			$this->assertContains( $result->get_error_code(), [ 'protected_path', 'unsafe_path' ], $path );
		}

		$this->assertFileExists( ABSPATH . 'wp-config.php' );
	}

	public function testAncestorsOfProtectedPathsCannotBeDeletedMovedOrChmoddedRecursively(): void
	{
		$results = [
			'delete wp-includes'   => $this->service->delete( '/wp-includes' ),
			'delete root'          => $this->service->delete( '/' ),
			'move wp-admin'        => $this->service->move( '/wp-admin', '/wp-content/old-admin' ),
			'chmod root'           => $this->service->chmod( '/', '0777' ),
			'chmod root recursive' => $this->service->chmod( '/', '0777', recursive: true ),
		];

		foreach ( $results as $operation => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $operation );
			$this->assertSame( 'protected_path', $result->get_error_code(), $operation );
			$this->assertSame( 403, $result->get_error_data()['status'], $operation );
		}

		$this->assertDirectoryExists( ABSPATH . 'wp-admin' );
	}

	public function testCopyingWpConfigAnywhereIsRefused(): void
	{
		foreach ( [ '/wp-content/uploads/config.txt', '/wp-content/uploads/wp-config.php', '/backup.txt' ] as $destination ) {
			$response = $this->controller->copy( $this->request( [ 'path' => '/wp-config.php', 'destination' => $destination ] ) );

			$this->assertSame( 403, $response->get_status(), $destination );
			$this->assertNoAbsolutePath( $response );
			$this->assertFileDoesNotExist( ABSPATH . ltrim( $destination, '/' ) );
		}

		$this->assertSame( 'protected_path', $this->service->copy( '/wp-config.php', '/wp-content/uploads/c.txt' )->get_error_code() );
		$this->assertSame( 'protected_path', $this->service->archive( [ '/wp-config.php' ], '/wp-content/uploads/c.zip' )->get_error_code() );
		$this->assertSame( 'protected_path', $this->service->archive( [ '/' ], '/wp-content/uploads/site.zip' )->get_error_code() );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/uploads/c.zip' );
	}

	public function testCopyOrMoveCannotCreateBlockedFileTypes(): void
	{
		$results = [
			'copy file'           => $this->service->copy( '/wp-content/x.txt', '/wp-content/x.php' ),
			'copy to .htaccess'   => $this->service->copy( '/wp-content/x.txt', '/wp-content/uploads/.htaccess' ),
			'copy dir with php'   => $this->service->copy( '/wp-content/code', '/wp-content/uploads/code' ),
			'move file'           => $this->service->move( '/wp-content/x.txt', '/wp-content/uploads/x.phtml' ),
			'archive destination' => $this->service->archive( [ '/wp-content/keep' ], '/wp-content/a.php' ),
		];

		foreach ( $results as $operation => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $operation );
			$this->assertSame( 403, $result->get_error_data()['status'], $operation );
		}

		$this->assertSame( 'blocked_file_type', $results['copy file']->get_error_code() );
		$this->assertSame( 'blocked_file_type', $results['copy dir with php']->get_error_code() );
		$this->assertSame( 'blocked_file_type', $results['move file']->get_error_code() );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/uploads/code' );
		$this->assertFileExists( ABSPATH . 'wp-content/x.txt' );

		// Renaming a directory that contains PHP doesn't create new files, so it's allowed.
		$this->assertNotInstanceOf( WP_Error::class, $this->service->rename( '/wp-content/code', 'code2' ) );
	}

	public function testUploadOfBlockedFileTypeIsRefusedBeforeWriting(): void
	{
		$_FILES['file'] = [ 'name' => 'shell.php.jpg', 'type' => 'image/jpeg', 'tmp_name' => '/tmp/x', 'size' => 2, 'error' => 0 ];

		Functions\expect( 'wp_handle_upload' )->never();

		$request = $this->request( [] );
		$request->set_file_params( [ 'file' => $_FILES['file'] ] );

		$response = $this->controller->upload( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertNoAbsolutePath( $response );

		$result = $this->service->upload( $_FILES['file'] );

		$this->assertSame( 'blocked_file_type', $result->get_error_code() );

		$multiple = $this->service->uploadMultiple(
			[ 'name' => [ 'a.php' ], 'type' => [ 'text/plain' ], 'tmp_name' => [ '/tmp/x' ], 'error' => [ 0 ], 'size' => [ 2 ] ]
		);

		$this->assertSame( 'blocked_file_type', $multiple[0]->get_error_code() );
	}

	public function testUploadIntoProtectedDirectoryIsRefused(): void
	{
		$_FILES['file'] = [ 'name' => 'a.jpg', 'type' => 'image/jpeg', 'tmp_name' => '/tmp/x', 'size' => 2, 'error' => 0 ];

		Functions\expect( 'wp_handle_upload' )->never();

		$result = $this->service->upload( $_FILES['file'], '/wp-admin' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'protected_path', $result->get_error_code() );
	}

	public function testUploadRenamedByWordPressIsCheckedAgainAndRemoved(): void
	{
		$_FILES['file'] = [ 'name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/x', 'size' => 2, 'error' => 0 ];

		// e.g. a `wp_handle_upload_prefilter` / `sanitize_file_name` filter changed the name.
		Functions\when( 'wp_handle_upload' )->alias(
			static function (): array {
				file_put_contents( ABSPATH . 'wp-content/uploads/php.ini', 'x' );

				return [ 'file' => ABSPATH . 'wp-content/uploads/php.ini', 'url' => 'https://example.test/php.ini', 'type' => 'text/plain' ];
			}
		);

		$result = $this->service->upload( $_FILES['file'] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'protected_path', $result->get_error_code() );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/uploads/php.ini' );
	}

	public function testExtractingArchiveWithPhpFailsAsAWholeAndWritesNothing(): void
	{
		$this->zip( [ 'ok.txt' => 'ok', 'dir/evil.php' => "<?php system('id');" ] );

		$response = $this->controller->extractArchive( $this->request( [ 'path' => '/wp-content/z.zip', 'destination' => '/wp-content/out' ] ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertNoAbsolutePath( $response );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'blocked_file_type', $result->get_error_code() );
		$this->assertSame( [ 'dir/evil.php' ], $result->get_error_data()['entries'] );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/out' );
	}

	public function testExtractingOntoProtectedPathsIsRefused(): void
	{
		$this->zip( [ 'wp-includes/new.txt' => 'x', 'php.ini' => 'x' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/', overwrite: true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'protected_path', $result->get_error_code() );
		$this->assertEqualsCanonicalizing( [ 'wp-includes/new.txt', 'php.ini' ], $result->get_error_data()['entries'] );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-includes/new.txt' );
		$this->assertFileDoesNotExist( ABSPATH . 'php.ini' );
	}

	public function testListingProtectedDirectoriesStillWorks(): void
	{
		$response = $this->controller->list( $this->request( [ 'path' => '/wp-includes' ] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( [ 'version.php' ], array_values( array_map( static fn ( $item ) => $item->name, $response->get_data()->data ) ) );
	}

	public function testFilterCanAddProtectedPath(): void
	{
		Filters\expectApplied( 'file_explorer_protected_paths' )
			->andReturnUsing( static fn ( array $paths ): array => [ ...$paths, '/wp-content/keep/' ] );

		$this->assertSame( 'protected_path', $this->service->delete( '/wp-content/keep/a.txt' )->get_error_code() );
		$this->assertSame( 'protected_path', $this->service->delete( '/wp-content/keep' )->get_error_code() );
		$this->assertSame( 'protected_path', $this->service->move( '/wp-content', '/moved' )->get_error_code() );
		$this->assertFileExists( ABSPATH . 'wp-content/keep/a.txt' );
	}

	public function testFilterCanAddBlockedExtension(): void
	{
		Filters\expectApplied( 'file_explorer_blocked_extensions' )
			->andReturnUsing( static fn ( array $extensions ): array => [ ...$extensions, 'svg' ] );

		$this->assertSame( 'blocked_file_type', $this->service->copy( '/wp-content/x.txt', '/wp-content/x.svg' )->get_error_code() );
	}

	public function testFiltersCannotRemoveDefaultsWithoutGodMode(): void
	{
		Filters\expectApplied( 'file_explorer_protected_paths' )->andReturn( [] );
		Filters\expectApplied( 'file_explorer_blocked_extensions' )->andReturn( [] );

		$this->assertSame( 'protected_path', $this->service->delete( '/wp-config.php' )->get_error_code() );
		$this->assertSame( 'blocked_file_type', $this->service->copy( '/wp-content/x.txt', '/wp-content/x.php' )->get_error_code() );
	}

	public function testGodModeLetsFiltersRemoveDefaults(): void
	{
		Filters\expectApplied( 'file_explorer_god_mode' )->andReturn( true );
		Filters\expectApplied( 'file_explorer_protected_paths' )->andReturn( [] );
		Filters\expectApplied( 'file_explorer_blocked_extensions' )->andReturn( [] );

		$this->assertTrue( $this->service->delete( '/wp-content/.htaccess' ) );
		$this->assertNotInstanceOf( WP_Error::class, $this->service->copy( '/wp-content/x.txt', '/wp-content/x.php' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testDisallowFileEditDisablesGodMode(): void
	{
		define( 'DISALLOW_FILE_EDIT', true );

		Filters\expectApplied( 'file_explorer_god_mode' )->never();
		Filters\expectApplied( 'file_explorer_protected_paths' )->andReturn( [] );
		Filters\expectApplied( 'file_explorer_blocked_extensions' )->andReturn( [] );

		$this->assertSame( 'protected_path', $this->service->delete( '/wp-content/.htaccess' )->get_error_code() );
		$this->assertSame( 'blocked_file_type', $this->service->copy( '/wp-content/x.txt', '/wp-content/x.php' )->get_error_code() );
	}

	public function testWpConfigOneLevelAboveTheRootIsProtected(): void
	{
		$policy = new PathPolicy( rtrim( ABSPATH, '/' ), rtrim( ABSPATH, '/' ) );

		$this->assertTrue( $policy->isProtected( FE_TESTS_RUN_DIR . '/wp-config.php' ) );
		$this->assertTrue( $policy->isProtected( FE_TESTS_RUN_DIR . '/WP-Config.php' ) );
		$this->assertFalse( $policy->isProtected( FE_TESTS_RUN_DIR . '/other.php' ) );
	}

	public function testPluginDirectoryIsProtectedWhenInsideTheRoot(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'plugins' => [ 'file-explorer' => [ 'file-explorer.php' => "<?php\n" ] ] ] ] );

		$policy = new PathPolicy( rtrim( ABSPATH, '/' ), rtrim( ABSPATH, '/' ), ABSPATH . 'wp-content/plugins/file-explorer' );

		$this->assertTrue( $policy->isProtected( ABSPATH . 'wp-content/plugins/file-explorer' ) );
		$this->assertTrue( $policy->isProtected( ABSPATH . 'wp-content/plugins/file-explorer/file-explorer.php' ) );
		$this->assertTrue( $policy->containsProtected( ABSPATH . 'wp-content/plugins' ) );
		$this->assertFalse( $policy->isProtected( ABSPATH . 'wp-content/plugins/other' ) );
	}

	/**
	 * @param array<string, string> $entries
	 */
	private function zip( array $entries ): void
	{
		$zip = new ZipArchive();
		$zip->open( ABSPATH . 'wp-content/z.zip', ZipArchive::CREATE );

		foreach ( $entries as $name => $content ) {
			$zip->addFromString( $name, $content );
		}

		$zip->close();
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request( array $params ): WP_REST_Request
	{
		return new WP_REST_Request( 'POST', '/file-explorer/v1/test', $params );
	}
}
