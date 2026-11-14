<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use RuntimeException;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Dto\UploadItemResultData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_REST_Request;

/**
 * Task 12: single and multiple upload.
 */
final class UploadTest extends TestCase
{
	private FileSystemService $service;

	private FileSystemController $controller;

	/** @var array<int, array<string, mixed>> Files passed to the fake `wp_handle_upload()`. */
	private array $handled = [];

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'site_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp' . $path );

		$this->makeTree( [
			'wp-content' => [
				'uploads' => [],
				'assets'  => [],
				'x.txt'   => 'x',
			],
		] );

		$this->service    = new FileSystemService( $GLOBALS['wp_filesystem'] );
		$this->controller = new FileSystemController( $this->service );
		$this->handled    = [];

		/*
		 * Fake wp_handle_upload(): honours the `upload_dir` filter like core, refuses names that
		 * start with "bad" (as core refuses a type) and writes the file otherwise.
		 */
		Functions\when( 'wp_handle_upload' )->alias( function ( array $file ): array {
			$this->handled[] = $file;

			if ( str_starts_with( $file['name'], 'bad' ) ) {
				return [ 'error' => 'Sorry, you are not allowed to upload this file type.' ];
			}

			$uploads = [
				'path'    => ABSPATH . 'wp-content/uploads',
				'url'     => 'https://example.test/wp/wp-content/uploads',
				'subdir'  => '',
				'basedir' => ABSPATH . 'wp-content/uploads',
				'baseurl' => 'https://example.test/wp/wp-content/uploads',
				'error'   => false,
			];

			// Brain Monkey records filters but doesn't run them: apply the plugin's one by hand.
			if ( has_filter( 'upload_dir', [ $this->service, 'customUploadDir' ] ) !== false ) {
				$uploads = $this->service->customUploadDir( $uploads );
			}

			if ( ! empty( $uploads['error'] ) ) {
				return [ 'error' => $uploads['error'] ];
			}

			$path = rtrim( $uploads['path'], '/' ) . '/' . $file['name'];
			file_put_contents( $path, 'data' );

			return [ 'file' => $path, 'url' => $uploads['url'] . '/' . $file['name'], 'type' => $file['type'] ];
		} );
	}

	public function testSingleUploadWithoutFileIs400NotATypeError(): void
	{
		$response = $this->controller->upload( new WP_REST_Request( 'POST', '/files/upload', [] ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( $response->get_data()->success );
		$this->assertSame( 'No file uploaded.', $response->get_data()->message );
		$this->assertNoAbsolutePath( $response );

		$this->assertSame( 'no_file', $this->service->upload( null )->get_error_code() );
	}

	public function testSingleUploadUsesTheGivenFileArray(): void
	{
		$request = new WP_REST_Request( 'POST', '/files/upload', [ 'destination' => '/wp-content/assets' ] );
		$request->set_file_params( [ 'file' => $this->file( 'pic.jpg' ) ] );

		$response = $this->controller->upload( $request );

		$this->assertSame( 200, $response->get_status(), $response->get_data()->message );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( '/wp-content/assets/pic.jpg', $response->get_data()->data->wppath );
		$this->assertFileExists( ABSPATH . 'wp-content/assets/pic.jpg' );
	}

	public function testSingleUploadRejectsAMultiFileArray(): void
	{
		$request = new WP_REST_Request( 'POST', '/files/upload', [] );
		$request->set_file_params( [ 'file' => $this->files( [ 'a.txt', 'b.txt' ] ) ] );

		$response = $this->controller->upload( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( [], $this->handled );
	}

	public function testServiceDoesNotReadTheFilesSuperglobal(): void
	{
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/modules/Fs/Services/FileSystemService.php' );

		$this->assertStringNotContainsString( '$_FILES', $source );
	}

	public function testPhpUploadErrorsMapToClientStatuses(): void
	{
		$cases = [
			UPLOAD_ERR_INI_SIZE   => [ 413, 'file_too_large' ],
			UPLOAD_ERR_FORM_SIZE  => [ 413, 'file_too_large' ],
			UPLOAD_ERR_PARTIAL    => [ 400, 'upload_partial' ],
			UPLOAD_ERR_NO_FILE    => [ 400, 'no_file' ],
			UPLOAD_ERR_CANT_WRITE => [ 500, 'upload_error' ],
		];

		foreach ( $cases as $php_error => [ $status, $code ] ) {
			$result = $this->service->upload( $this->file( 'a.txt', $php_error ) );

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( $code, $result->get_error_code(), "PHP error $php_error" );
			$this->assertSame( $status, $result->get_error_data()['status'], "PHP error $php_error" );
		}

		$this->assertSame( [], $this->handled );
	}

	public function testRefusedFileTypeIs400(): void
	{
		$request = new WP_REST_Request( 'POST', '/files/upload', [] );
		$request->set_file_params( [ 'file' => $this->file( 'bad.exe' ) ] );

		$response = $this->controller->upload( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
	}

	public function testDestinationMustBeAnExistingDirectory(): void
	{
		$missing = $this->service->upload( $this->file( 'a.txt' ), '/wp-content/nope' );
		$file    = $this->service->upload( $this->file( 'a.txt' ), '/wp-content/x.txt' );

		$this->assertSame( 'destination_not_found', $missing->get_error_code() );
		$this->assertSame( 404, $missing->get_error_data()['status'] );
		$this->assertSame( 'not_a_directory', $file->get_error_code() );
		$this->assertSame( 400, $file->get_error_data()['status'] );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/nope' );
		$this->assertSame( [], $this->handled );
	}

	public function testCustomUploadDirUrlIsBuiltFromSiteUrl(): void
	{
		$result = $this->service->upload( $this->file( 'a.txt' ), '/wp-content/assets' );

		$this->assertSame( 'https://example.test/wp/wp-content/assets/a.txt', $result->url );
		$this->assertFalse( has_filter( 'upload_dir', [ $this->service, 'customUploadDir' ] ) );
	}

	public function testUploadDirFilterIsRemovedWhenWpHandleUploadThrows(): void
	{
		Functions\when( 'wp_handle_upload' )->alias( static function (): never {
			throw new RuntimeException( 'boom' );
		} );

		try {
			$this->service->upload( $this->file( 'a.txt' ), '/wp-content/assets' );
			$this->fail( 'Expected the exception to propagate.' );
		} catch ( RuntimeException ) {
			// Expected.
		}

		$this->assertFalse( has_filter( 'upload_dir', [ $this->service, 'customUploadDir' ] ) );

		try {
			$this->service->uploadMultiple( $this->files( [ 'a.txt' ] ), '/wp-content/assets' );
			$this->fail( 'Expected the exception to propagate.' );
		} catch ( RuntimeException ) {
			// Expected.
		}

		$this->assertFalse( has_filter( 'upload_dir', [ $this->service, 'customUploadDir' ] ) );
	}

	public function testBatchOfValidFilesIs200(): void
	{
		$response = $this->controller->uploadMultiple( $this->batchRequest( [ 'a.txt', 'b.jpg' ] ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertTrue( $data->success );
		$this->assertSame( 'All files uploaded successfully.', $data->message );
		$this->assertCount( 2, $data->data );

		foreach ( [ 'a.txt', 'b.jpg' ] as $i => $name ) {
			$this->assertInstanceOf( UploadItemResultData::class, $data->data[ $i ] );
			$this->assertSame( $name, $data->data[ $i ]->name );
			$this->assertTrue( $data->data[ $i ]->success );
			$this->assertSame( "/wp-content/uploads/$name", $data->data[ $i ]->data->wppath );
		}
	}

	public function testBatchWithOneInvalidFileIs207AndNamesEachItem(): void
	{
		$response = $this->controller->uploadMultiple( $this->batchRequest( [ 'a.txt', 'bad.exe' ] ) );
		$data     = $response->get_data();

		$this->assertSame( 207, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertTrue( $data->success );

		$this->assertSame( 'a.txt', $data->data[0]->name );
		$this->assertTrue( $data->data[0]->success );

		$this->assertSame( 'bad.exe', $data->data[1]->name );
		$this->assertFalse( $data->data[1]->success );
		$this->assertNull( $data->data[1]->data );

		$json = json_decode( (string) json_encode( $data->data[1] ), true );

		$this->assertSame( 'upload_error', $json['code'] );
		$this->assertSame( 'Sorry, you are not allowed to upload this file type.', $json['message'] );
		$this->assertArrayNotHasKey( 'errors', $json );
	}

	public function testBatchWithOnlyInvalidFilesIs4xx(): void
	{
		$response = $this->controller->uploadMultiple( $this->batchRequest( [ 'bad1.exe', 'shell.php' ] ) );
		$data     = $response->get_data();

		// One 400 (type refused by WordPress) and one 403 (blocked by the plugin): mixed 4xx → 400.
		$this->assertSame( 400, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertFalse( $data->success );
		$this->assertSame( 'No files were uploaded.', $data->message );
		$this->assertSame( [ 'bad1.exe', 'shell.php' ], array_column( $data->data, 'name' ) );
		$this->assertSame( 'blocked_file_type', $data->data[1]->code );
	}

	public function testBatchWithOnlyServerFailuresIs500(): void
	{
		Functions\when( 'wp_handle_upload' )->justReturn( [ 'error' => 'The uploaded file could not be moved to ' . ABSPATH . 'wp-content/uploads.' ] );

		$response = $this->controller->uploadMultiple( $this->batchRequest( [ 'a.txt', 'b.txt' ] ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertFalse( $response->get_data()->success );
		$this->assertNoAbsolutePath( $response );
	}

	public function testBatchWithoutFilesIs400(): void
	{
		$response = $this->controller->uploadMultiple( new WP_REST_Request( 'POST', '/files/batch-upload', [] ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( $response->get_data()->success );
		$this->assertNull( $response->get_data()->data );
		$this->assertNoAbsolutePath( $response );
	}

	public function testBatchWithMismatchedArraysIs400(): void
	{
		$files         = $this->files( [ 'a.txt', 'b.txt' ] );
		$files['size'] = [ 1 ];

		$request = new WP_REST_Request( 'POST', '/files/batch-upload', [] );
		$request->set_file_params( [ 'files' => $files ] );

		$response = $this->controller->uploadMultiple( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( [], $this->handled );
	}

	public function testBatchAcceptsASingleFileSentWithoutBrackets(): void
	{
		$request = new WP_REST_Request( 'POST', '/files/batch-upload', [] );
		$request->set_file_params( [ 'files' => $this->file( 'one.txt' ) ] );

		$response = $this->controller->uploadMultiple( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'one.txt', $response->get_data()->data[0]->name );
		$this->assertNoAbsolutePath( $response );
	}

	public function testBatchFileCountIsLimitedAndFilterable(): void
	{
		$names = array_map( static fn ( int $i ): string => "f$i.txt", range( 1, 51 ) );

		$response = $this->controller->uploadMultiple( $this->batchRequest( $names ) );

		$this->assertSame( 413, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( [], $this->handled );

		Filters\expectApplied( 'file_explorer_upload_max_files' )->andReturn( 2 );

		$response = $this->controller->uploadMultiple( $this->batchRequest( [ 'a.txt', 'b.txt', 'c.txt' ] ) );

		$this->assertSame( 413, $response->get_status() );
	}

	public function testBatchUploadsToTheDestinationWithTheFilterAttachedOnce(): void
	{
		$request = $this->batchRequest( [ 'a.txt', 'b.txt' ] );
		$request->set_param( 'destination', '/wp-content/assets' );

		$response = $this->controller->uploadMultiple( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '/wp-content/assets/b.txt', $response->get_data()->data[1]->data->wppath );
		$this->assertFalse( has_filter( 'upload_dir', [ $this->service, 'customUploadDir' ] ) );
	}

	/**
	 * @return array{name: string, type: string, tmp_name: string, error: int, size: int}
	 */
	private function file( string $name, int $error = UPLOAD_ERR_OK ): array
	{
		return [ 'name' => $name, 'type' => 'text/plain', 'tmp_name' => '/tmp/php' . md5( $name ), 'error' => $error, 'size' => 4 ];
	}

	/**
	 * PHP's multi-file shape for `files[]`.
	 *
	 * @param string[] $names
	 *
	 * @return array<string, array<int, string|int>>
	 */
	private function files( array $names ): array
	{
		$files = [ 'name' => [], 'type' => [], 'tmp_name' => [], 'error' => [], 'size' => [] ];

		foreach ( $names as $name ) {
			foreach ( $this->file( $name ) as $key => $value ) {
				$files[ $key ][] = $value;
			}
		}

		return $files;
	}

	/**
	 * @param string[] $names
	 */
	private function batchRequest( array $names ): WP_REST_Request
	{
		$request = new WP_REST_Request( 'POST', '/files/batch-upload', [] );
		$request->set_file_params( [ 'files' => $this->files( $names ) ] );

		return $request;
	}
}
