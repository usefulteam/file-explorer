<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Functions;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpUploadResultData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use ZipArchive;

/**
 * Task 10: no response exposes an absolute server path, and `type` is always 'd' / 'f'.
 */
final class ResponsePathLeakTest extends TestCase
{
	private FileSystemService $service;

	private FileSystemController $controller;

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_upload_dir' )->justReturn( [ 'baseurl' => 'https://example.test/wp-content/uploads' ] );
		Functions\when( 'site_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test' . $path );

		$this->makeTree( [
			'index.php'  => "<?php\n",
			'wp-content' => [
				'x.txt'   => 'x',
				'images'  => [
					'a.jpg' => 'jpg',
					'deep'  => [ 'b.jpg' => 'jpg' ],
				],
				'uploads' => [],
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

	public function testListWppathsAreWpRelativeIncludingNestedFiles(): void
	{
		$response = $this->controller->list( $this->request( [ 'path' => '/wp-content', 'recursive' => true ] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );

		$wppaths = $this->collectWppaths( $response->get_data()->data );
		sort( $wppaths );

		$this->assertSame(
			[
				'/wp-content/images',
				'/wp-content/images/a.jpg',
				'/wp-content/images/deep',
				'/wp-content/images/deep/b.jpg',
				'/wp-content/uploads',
				'/wp-content/x.txt',
			],
			$wppaths
		);
	}

	public function testListOfTheRootHasSingleLeadingSlash(): void
	{
		$response = $this->controller->list( $this->request( [ 'path' => '/' ] ) );

		$this->assertNoAbsolutePath( $response );

		$wppaths = $this->collectWppaths( $response->get_data()->data );
		sort( $wppaths );

		$this->assertSame( [ '/index.php', '/wp-content' ], $wppaths );
	}

	public function testListErrorDoesNotLeak(): void
	{
		$response = $this->controller->list( $this->request( [ 'path' => '/../outside' ] ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
	}

	public function testUploadResponseHasFileTypeAndMimeNeverAPath(): void
	{
		$this->fakeUpload( 'up.txt', 'text/plain' );

		$response = $this->controller->upload( $this->uploadRequest() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );

		$item = $response->get_data()->data;

		$this->assertInstanceOf( FsItemData::class, $item );
		$this->assertSame( 'f', $item->type );
		$this->assertSame( 'text/plain', $item->mime );
		$this->assertSame( '/wp-content/uploads/up.txt', $item->wppath );
		$this->assertSame( 2, $item->size );
	}

	public function testUploadErrorMessageIsScrubbed(): void
	{
		$_FILES['file'] = [ 'name' => 'up.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/x', 'size' => 2, 'error' => 0 ];

		Functions\when( 'wp_handle_upload' )->justReturn( [
			'error' => 'The uploaded file could not be moved to ' . ABSPATH . 'wp-content/uploads.',
		] );

		$response = $this->controller->upload( $this->uploadRequest() );

		$this->assertSame( 500, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertStringContainsString( 'wp-content/uploads', $response->get_data()->message );
	}

	public function testUploadResultDataReadsUrlAndTypeFromTheirOwnKeys(): void
	{
		$data = WpUploadResultData::fromArray( [
			'file' => ABSPATH . 'wp-content/uploads/up.txt',
			'url'  => 'https://example.test/wp-content/uploads/up.txt',
			'type' => 'text/plain',
		] );

		$this->assertSame( 'https://example.test/wp-content/uploads/up.txt', $data->url );
		$this->assertSame( 'text/plain', $data->type );
	}

	public function testMultipleUploadResponseDoesNotLeak(): void
	{
		Functions\when( 'wp_handle_upload' )->alias(
			static function ( array $file ): array {
				if ( $file['name'] === 'bad.txt' ) {
					return [ 'error' => 'The uploaded file could not be moved to ' . ABSPATH . 'wp-content/uploads.' ];
				}

				file_put_contents( ABSPATH . 'wp-content/uploads/a.txt', 'a' );

				return [ 'file' => ABSPATH . 'wp-content/uploads/a.txt', 'url' => 'https://example.test/a.txt', 'type' => 'text/plain' ];
			}
		);

		$request = $this->request( [] );
		$request->set_file_params( [ 'files' => [
			'name'     => [ 'a.txt', 'bad.txt' ],
			'type'     => [ 'text/plain', 'text/plain' ],
			'tmp_name' => [ '/tmp/a', '/tmp/b' ],
			'error'    => [ 0, 0 ],
			'size'     => [ 1, 1 ],
		] ] );

		$response = $this->controller->uploadMultiple( $request );

		$this->assertSame( 207, $response->get_status() );
		$this->assertNoAbsolutePath( $response );

		$item = $response->get_data()->data[0]->data;

		$this->assertSame( '/wp-content/uploads/a.txt', $item->wppath );
		$this->assertSame( 'f', $item->type );
		$this->assertSame( 'text/plain', $item->mime );
	}

	public function testExtractResponseDirIsWpRelative(): void
	{
		$zip = new ZipArchive();
		$zip->open( ABSPATH . 'wp-content/z.zip', ZipArchive::CREATE );
		$zip->addFromString( 'a/b.txt', 'b' );
		$zip->close();

		$response = $this->controller->extractArchive( $this->request( [ 'path' => '/wp-content/z.zip', 'destination' => '/wp-content/out' ] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( '/wp-content/out', $response->get_data()->data->dir );
		$this->assertSame( '/wp-content/out/a', $response->get_data()->data->items[0]->wppath );
	}

	public function testExtractToTheRootReportsSlash(): void
	{
		$zip = new ZipArchive();
		$zip->open( ABSPATH . 'wp-content/z.zip', ZipArchive::CREATE );
		$zip->addFromString( 'root.txt', 'r' );
		$zip->close();

		$response = $this->controller->extractArchive( $this->request( [ 'path' => '/wp-content/z.zip', 'destination' => '/' ] ) );

		$this->assertNoAbsolutePath( $response );
		$this->assertSame( '/', $response->get_data()->data->dir );
	}

	public function testArchiveResponseIsWpRelativeWithZipMime(): void
	{
		$response = $this->controller->archive( $this->request( [ 'paths' => [ '/wp-content/images' ], 'destination' => '/wp-content/a.zip' ] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );

		$item = $response->get_data()->data;

		$this->assertSame( '/wp-content/a.zip', $item->wppath );
		$this->assertSame( 'f', $item->type );
		$this->assertSame( 'application/zip', $item->mime );
	}

	public function testTypeVocabularyIsDOrFEverywhere(): void
	{
		$responses = [
			'rename dir'  => [ $this->controller->rename( $this->request( [ 'path' => '/wp-content/images', 'new_name' => 'pics' ] ) ), 'd' ],
			'copy file'   => [ $this->controller->copy( $this->request( [ 'path' => '/wp-content/x.txt', 'destination' => '/wp-content/y.txt' ] ) ), 'f' ],
			'move file'   => [ $this->controller->move( $this->request( [ 'path' => '/wp-content/y.txt', 'destination' => '/wp-content/z.txt' ] ) ), 'f' ],
			'chmod dir'   => [ $this->controller->chmod( $this->request( [ 'path' => '/wp-content/pics', 'mode' => '0755' ] ) ), 'd' ],
			'chmod file'  => [ $this->controller->chmod( $this->request( [ 'path' => '/wp-content/z.txt', 'mode' => '0644' ] ) ), 'f' ],
		];

		foreach ( $responses as $operation => [ $response, $type ] ) {
			$this->assertInstanceOf( WP_REST_Response::class, $response );
			$this->assertSame( 200, $response->get_status(), $operation . ': ' . $response->get_data()->message );
			$this->assertNoAbsolutePath( $response );
			$this->assertSame( $type, $response->get_data()->data->type, $operation );
			$this->assertNull( $response->get_data()->data->mime, $operation );
			$this->assertStringStartsWith( '/wp-content/', $response->get_data()->data->wppath, $operation );
		}
	}

	public function testErrorResponsesDoNotLeak(): void
	{
		$responses = [
			'rename missing' => $this->controller->rename( $this->request( [ 'path' => '/wp-content/nope', 'new_name' => 'x' ] ) ),
			'copy exists'    => $this->controller->copy( $this->request( [ 'path' => '/wp-content/x.txt', 'destination' => '/index.php' ] ) ),
			'delete missing' => $this->controller->delete( $this->request( [ 'path' => '/wp-content/nope' ] ) ),
			'chmod missing'  => $this->controller->chmod( $this->request( [ 'path' => '/wp-content/nope', 'mode' => '0644' ] ) ),
			'extract bad'    => $this->controller->extractArchive( $this->request( [ 'path' => '/index.php', 'destination' => '/wp-content/out' ] ) ),
		];

		foreach ( $responses as $operation => $response ) {
			$this->assertGreaterThanOrEqual( 400, $response->get_status(), $operation );
			$this->assertNoAbsolutePath( $response );
		}
	}

	public function testOutsidePathsMapToNull(): void
	{
		$this->assertNull( $this->service->fsPathToWpPath( FE_TESTS_RUN_DIR . '/elsewhere/x.txt' ) );
		$this->assertNull( $this->service->fsPathToWpPath( '/etc/passwd' ) );
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request( array $params ): WP_REST_Request
	{
		return new WP_REST_Request( 'POST', '/file-explorer/v1/test', $params );
	}

	/**
	 * Request with `$_FILES['file']` as its file params.
	 */
	private function uploadRequest(): WP_REST_Request
	{
		$request = $this->request( [] );
		$request->set_file_params( [ 'file' => $_FILES['file'] ] );

		return $request;
	}

	/**
	 * @param FsItemData[]|null $items
	 *
	 * @return string[]
	 */
	private function collectWppaths( ?array $items ): array
	{
		$paths = [];

		foreach ( $items ?? [] as $item ) {
			$this->assertInstanceOf( FsItemData::class, $item );
			$this->assertContains( $item->type, [ 'd', 'f' ] );

			$paths[] = (string) $item->wppath;
			$paths   = array_merge( $paths, $this->collectWppaths( $item->files ) );
		}

		return $paths;
	}

	/**
	 * Make `wp_handle_upload()` "upload" a 2-byte file into `wp-content/uploads`.
	 */
	private function fakeUpload( string $name, string $mime ): void
	{
		$_FILES['file'] = [ 'name' => $name, 'type' => $mime, 'tmp_name' => '/tmp/x', 'size' => 2, 'error' => 0 ];

		Functions\when( 'wp_handle_upload' )->alias(
			static function () use ( $name, $mime ): array {
				$file = ABSPATH . "wp-content/uploads/$name";
				file_put_contents( $file, 'up' );

				return [ 'file' => $file, 'url' => "https://example.test/wp-content/uploads/$name", 'type' => $mime ];
			}
		);
	}
}
