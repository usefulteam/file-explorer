<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Usefulteam\FileExplorer\Api\ApiRoutes;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Services\Capabilities;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use ZipArchive;

/**
 * Task 06: one capability check for routes and service, multisite, `DISALLOW_FILE_MODS`.
 */
final class CapabilitiesTest extends TestCase
{
	/** @var string[] Capabilities the current user has. */
	private array $userCaps = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->userCaps = [];

		Functions\when( 'current_user_can' )->alias( fn ( string $cap ): bool => in_array( $cap, $this->userCaps, true ) );
		Functions\when( 'wp_upload_dir' )->justReturn( [ 'baseurl' => 'https://example.test/wp-content/uploads' ] );

		$this->makeTree( [
			'index.php'  => "<?php\n",
			'wp-content' => [
				'x.txt'   => 'x',
				'dir'     => [ 'a.txt' => 'a' ],
				'uploads' => [],
			],
		] );

		$zip = new ZipArchive();
		$zip->open( ABSPATH . 'wp-content/z.zip', ZipArchive::CREATE );
		$zip->addFromString( 'in-zip.txt', 'z' );
		$zip->close();
	}

	protected function tearDown(): void
	{
		unset( $_FILES['file'] );

		parent::tearDown();
	}

	public function testSingleSiteUserWithOnlyUploadFilesIsRefusedByEveryRoute(): void
	{
		$this->userCaps = [ 'upload_files' ];

		$routes = $this->registeredRoutes();

		$this->assertCount( 15, $routes );

		foreach ( $routes as $name => $route ) {
			$this->assertFalse( ( $route['permission_callback'] )(), "$name should be refused (rest_forbidden)" );
		}
	}

	public function testSingleSiteAdministratorPassesEveryRoute(): void
	{
		$this->userCaps = [ 'upload_files', 'manage_options' ];

		foreach ( $this->registeredRoutes() as $name => $route ) {
			$this->assertTrue( ( $route['permission_callback'] )(), $name );
		}
	}

	public function testMultisiteSubSiteAdminIsRefused(): void
	{
		Functions\when( 'is_multisite' )->justReturn( true );

		$this->userCaps = [ 'upload_files', 'manage_options' ];

		foreach ( $this->registeredRoutes() as $name => $route ) {
			$this->assertFalse( ( $route['permission_callback'] )(), $name );
		}

		$result = $this->service()->list( '/' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'capability_not_allowed', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function testMultisiteSuperAdminPasses(): void
	{
		Functions\when( 'is_multisite' )->justReturn( true );

		$this->userCaps = [ 'manage_network_options' ];

		foreach ( $this->registeredRoutes() as $name => $route ) {
			$this->assertTrue( ( $route['permission_callback'] )(), $name );
		}

		$this->assertIsArray( $this->service()->list( '/' )->items );
	}

	public function testCapabilityIsFilterablePerOperation(): void
	{
		Filters\expectApplied( 'file_explorer_capability' )
			->with( 'manage_options', Capabilities::LIST )
			->andReturn( 'edit_posts' );

		$this->userCaps = [ 'edit_posts' ];

		$this->assertSame( 'edit_posts', Capabilities::requiredCapability( Capabilities::LIST ) );
		$this->assertTrue( Capabilities::can( Capabilities::LIST ) );
	}

	public function testServiceRefusesUserWithoutCapability(): void
	{
		$this->userCaps = [ 'upload_files' ];

		foreach ( $this->allOperations( $this->controller() ) as $operation => $response ) {
			$this->assertSame( 403, $response->get_status(), $operation );
			$this->assertNoAbsolutePath( $response );
		}
	}

	public function testDisallowFileModsAllowsListButRefusesEveryWrite(): void
	{
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( false );

		$this->userCaps = [ 'manage_options' ];

		$this->assertDisallowFileModsEnforced();
	}

	public function testDisallowFileModsCanBeIgnoredWithFilter(): void
	{
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( false );
		Filters\expectApplied( 'file_explorer_respect_disallow_file_mods' )->andReturn( false );

		$this->userCaps = [ 'manage_options' ];

		$this->assertFalse( Capabilities::fileModsDisallowed() );
		$this->assertTrue( Capabilities::check( Capabilities::WRITE ) );

		$response = $this->controller()->copy( $this->request( [ 'path' => '/wp-content/x.txt', 'destination' => '/wp-content/y.txt' ] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
	}

	/**
	 * Same as above, but with the real constant (it can't be undefined, hence the separate process).
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testRealDisallowFileModsConstantIsHonoured(): void
	{
		define( 'DISALLOW_FILE_MODS', true );

		$this->userCaps = [ 'manage_options' ];

		$this->assertDisallowFileModsEnforced();
	}

	private function assertDisallowFileModsEnforced(): void
	{
		$routes = $this->registeredRoutes();

		$reads = [ 'GET /files', 'GET /files/content', 'GET /files/download' ];

		foreach ( $reads as $name ) {
			$this->assertTrue( ( $routes[ $name ]['permission_callback'] )(), $name );
		}

		foreach ( $routes as $name => $route ) {
			if ( in_array( $name, $reads, true ) ) {
				continue;
			}

			$result = ( $route['permission_callback'] )();

			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertSame( 'file_mods_disallowed', $result->get_error_code(), $name );
			$this->assertSame( 403, $result->get_error_data()['status'], $name );
		}

		$controller = $this->controller();
		$list       = $controller->list( $this->request( [ 'path' => '/wp-content' ] ) );

		$this->assertSame( 200, $list->get_status() );
		$this->assertNoAbsolutePath( $list );

		$read = $controller->readContent( $this->request( [ 'path' => '/wp-content/x.txt' ] ) );

		$this->assertSame( 200, $read->get_status() );
		$this->assertFalse( $read->get_data()->data->editable );
		$this->assertNoAbsolutePath( $read );

		foreach ( $this->allOperations( $controller ) as $operation => $response ) {
			$this->assertSame( 403, $response->get_status(), $operation );
			$this->assertNoAbsolutePath( $response );
		}

		$this->assertFileExists( ABSPATH . 'wp-content/x.txt' );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/y.txt' );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/out' );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/new-dir' );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/new.txt' );
		$this->assertSame( 'x', file_get_contents( ABSPATH . 'wp-content/x.txt' ) );
	}

	/**
	 * Every write, delete and chmod operation through the controller.
	 *
	 * @return array<string, WP_REST_Response>
	 */
	private function allOperations( FileSystemController $controller ): array
	{
		$_FILES['file'] = [ 'name' => 'up.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/x', 'size' => 2, 'error' => 0 ];

		Functions\when( 'wp_handle_upload' )->justReturn( [ 'error' => 'should not be reached' ] );

		$upload = $this->request( [] );
		$upload->set_file_params( [ 'file' => $_FILES['file'] ] );

		$batch = $this->request( [] );
		$batch->set_file_params( [ 'name' => [ 'up.txt' ], 'type' => [ 'text/plain' ], 'tmp_name' => [ '/tmp/x' ], 'error' => [ 0 ], 'size' => [ 2 ] ] );

		return [
			'rename'         => $controller->rename( $this->request( [ 'path' => '/wp-content/x.txt', 'new_name' => 'y.txt' ] ) ),
			'copy'           => $controller->copy( $this->request( [ 'path' => '/wp-content/x.txt', 'destination' => '/wp-content/y.txt' ] ) ),
			'move'           => $controller->move( $this->request( [ 'path' => '/wp-content/x.txt', 'destination' => '/wp-content/y.txt' ] ) ),
			'delete'         => $controller->delete( $this->request( [ 'path' => '/wp-content/x.txt' ] ) ),
			'upload'         => $controller->upload( $upload ),
			'uploadMultiple' => $controller->uploadMultiple( $batch ),
			'archive'        => $controller->archive( $this->request( [ 'paths' => [ '/wp-content/dir' ], 'destination' => '/wp-content/a.zip' ] ) ),
			'extract'        => $controller->extractArchive( $this->request( [ 'path' => '/wp-content/z.zip', 'destination' => '/wp-content/out' ] ) ),
			'chmod'          => $controller->chmod( $this->request( [ 'path' => '/wp-content/x.txt', 'mode' => '0644' ] ) ),
			'createDirectory' => $controller->createDirectory( $this->request( [ 'path' => '/wp-content/new-dir' ] ) ),
			'createContent'   => $controller->createContent( $this->request( [ 'path' => '/wp-content/new.txt' ] ) ),
			'saveContent'     => $controller->saveContent( $this->request( [ 'path' => '/wp-content/x.txt', 'content' => 'changed' ] ) ),
		];
	}

	/**
	 * Register the REST routes and collect their handlers, keyed by "METHOD /route".
	 *
	 * @return array<string, array{permission_callback: callable}>
	 */
	private function registeredRoutes(): array
	{
		$routes = [];

		Functions\when( 'register_rest_route' )->alias(
			static function ( string $namespace, string $route, array $args ) use ( &$routes ): bool {
				foreach ( isset( $args['methods'] ) ? [ $args ] : $args as $handler ) {
					$routes[ $handler['methods'] . ' ' . $route ] = $handler;
				}

				return true;
			}
		);

		( new ApiRoutes() )->registerRoutes();

		return $routes;
	}

	private function service(): FileSystemService
	{
		return new FileSystemService( $GLOBALS['wp_filesystem'] );
	}

	private function controller(): FileSystemController
	{
		return new FileSystemController( $this->service() );
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request( array $params ): WP_REST_Request
	{
		return new WP_REST_Request( 'POST', '/file-explorer/v1/test', $params );
	}
}
