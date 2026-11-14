<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Functions;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_Filesystem_Direct;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Task 14: direct filesystem only; every endpoint returns 503 `filesystem_unavailable` otherwise.
 */
final class FilesystemAvailabilityTest extends TestCase
{
	private mixed $savedFilesystem;

	protected function setUp(): void
	{
		parent::setUp();

		$this->savedFilesystem = $GLOBALS['wp_filesystem'];

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'site_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test' . $path );

		$this->makeTree( [ 'wp-content' => [ 'x.txt' => 'x' ] ] );
	}

	protected function tearDown(): void
	{
		$GLOBALS['wp_filesystem'] = $this->savedFilesystem;

		parent::tearDown();
	}

	public function testNonDirectMethodMakesEveryEndpointReturn503(): void
	{
		Functions\when( 'get_filesystem_method' )->justReturn( 'ftpext' );
		Functions\expect( 'WP_Filesystem' )->never();

		$this->assertEveryEndpointUnavailable( new FileSystemController() );
		$this->assertFileExists( ABSPATH . 'wp-content/x.txt' );
	}

	public function testFailedInitialisationMakesEveryEndpointReturn503(): void
	{
		$GLOBALS['wp_filesystem'] = null;

		Functions\when( 'get_filesystem_method' )->justReturn( 'direct' );
		Functions\when( 'WP_Filesystem' )->justReturn( false );

		$this->assertEveryEndpointUnavailable( new FileSystemController() );
	}

	public function testFilesystemWithErrorsIsUnavailable(): void
	{
		$wpfs = new WP_Filesystem_Direct();
		$wpfs->errors->add( 'fs_error', 'Something went wrong.' );
		$GLOBALS['wp_filesystem'] = $wpfs;

		Functions\when( 'get_filesystem_method' )->justReturn( 'direct' );
		Functions\expect( 'WP_Filesystem' )->never();

		$result = FileSystemService::fromWordPress();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'filesystem_unavailable', $result->get_error_code() );
	}

	public function testGlobalFilesystemOfAnotherMethodIsUnavailable(): void
	{
		$wpfs         = new WP_Filesystem_Direct();
		$wpfs->method = 'ssh2';
		$GLOBALS['wp_filesystem'] = $wpfs;

		Functions\when( 'get_filesystem_method' )->justReturn( 'direct' );

		$this->assertInstanceOf( WP_Error::class, FileSystemService::fromWordPress() );
	}

	public function testDirectFilesystemIsInitialisedOnFirstUseOnly(): void
	{
		$GLOBALS['wp_filesystem'] = null;

		Functions\expect( 'get_filesystem_method' )->once()->andReturn( 'direct' );
		Functions\expect( 'WP_Filesystem' )->once()->andReturnUsing(
			static function (): bool {
				$GLOBALS['wp_filesystem'] = new WP_Filesystem_Direct();

				return true;
			}
		);

		$controller = new FileSystemController();

		foreach ( [ 1, 2 ] as $call ) {
			$response = $controller->list( $this->request( [ 'path' => '/wp-content' ] ) );

			$this->assertSame( 200, $response->get_status(), "call $call" );
			$this->assertNoAbsolutePath( $response );
		}
	}

	private function assertEveryEndpointUnavailable( FileSystemController $controller ): void
	{
		$upload = $this->request( [] );
		$upload->set_file_params( [ 'file' => [ 'name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/x', 'size' => 1, 'error' => 0 ] ] );

		$batch = $this->request( [] );
		$batch->set_file_params( [ 'files' => [ 'name' => [ 'a.txt' ], 'type' => [ 'text/plain' ], 'tmp_name' => [ '/tmp/x' ], 'error' => [ 0 ], 'size' => [ 1 ] ] ] );

		/** @var array<string, WP_REST_Response> $responses */
		$responses = [
			'list'           => $controller->list( $this->request( [ 'path' => '/wp-content' ] ) ),
			'rename'         => $controller->rename( $this->request( [ 'path' => '/wp-content/x.txt', 'new_name' => 'y.txt' ] ) ),
			'delete'         => $controller->delete( $this->request( [ 'path' => '/wp-content/x.txt' ] ) ),
			'copy'           => $controller->copy( $this->request( [ 'path' => '/wp-content/x.txt', 'destination' => '/wp-content/y.txt' ] ) ),
			'move'           => $controller->move( $this->request( [ 'path' => '/wp-content/x.txt', 'destination' => '/wp-content/y.txt' ] ) ),
			'upload'         => $controller->upload( $upload ),
			'uploadMultiple' => $controller->uploadMultiple( $batch ),
			'archive'        => $controller->archive( $this->request( [ 'paths' => [ '/wp-content/x.txt' ], 'destination' => '/wp-content/a.zip' ] ) ),
			'extractArchive' => $controller->extractArchive( $this->request( [ 'path' => '/wp-content/z.zip', 'destination' => '/wp-content/out' ] ) ),
			'chmod'          => $controller->chmod( $this->request( [ 'path' => '/wp-content/x.txt', 'mode' => '0644' ] ) ),
		];

		foreach ( $responses as $endpoint => $response ) {
			$this->assertSame( 503, $response->get_status(), $endpoint );
			$this->assertFalse( $response->get_data()->success, $endpoint );
			$this->assertStringContainsString( 'FS_METHOD=direct', $response->get_data()->message, $endpoint );
			$this->assertNoAbsolutePath( $response );
		}
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request( array $params ): WP_REST_Request
	{
		return new WP_REST_Request( 'POST', '/file-explorer/v1/test', $params );
	}
}
