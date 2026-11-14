<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Dto\ArchiveResultData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_REST_Request;
use ZipArchive;

/**
 * Task 13: archive creation.
 */
final class ArchiveCreateTest extends TestCase
{
	private FileSystemService $service;

	private FileSystemController $controller;

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'site_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp' . $path );

		$this->makeTree( [
			'wp-content' => [
				'docs' => [
					'readme.txt' => 'docs readme',
					'sub'        => [
						'deep'  => [ 'c.txt' => 'c' ],
						'b.txt' => 'b',
					],
					'empty'      => [],
				],
				'other' => [ 'readme.txt' => 'other readme' ],
				'x.txt' => 'x',
			],
		] );

		$this->service    = new FileSystemService( $GLOBALS['wp_filesystem'] );
		$this->controller = new FileSystemController( $this->service );
	}

	public function testNestedTreeEntriesMatchTheTree(): void
	{
		$response = $this->controller->archive( $this->request( [ '/wp-content/docs', '/wp-content/x.txt' ], '/wp-content/a.zip' ) );

		$this->assertSame( 200, $response->get_status(), $response->get_data()->message );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( '/wp-content/a.zip', $response->get_data()->data->wppath );

		$this->assertSame(
			[
				'docs/',
				'docs/empty/',
				'docs/readme.txt',
				'docs/sub/',
				'docs/sub/b.txt',
				'docs/sub/deep/',
				'docs/sub/deep/c.txt',
				'x.txt',
			],
			$this->entries( ABSPATH . 'wp-content/a.zip' )
		);

		$zip = new ZipArchive();
		$zip->open( ABSPATH . 'wp-content/a.zip' );
		$this->assertSame( 'c', $zip->getFromName( 'docs/sub/deep/c.txt' ) );
		$zip->close();
	}

	public function testResultUrlIsBuiltFromTheZipPath(): void
	{
		$result = $this->service->archive( [ '/wp-content/x.txt' ], '/wp-content/docs/sub/a.zip' );

		$this->assertInstanceOf( ArchiveResultData::class, $result );
		$this->assertSame( 'https://example.test/wp/wp-content/docs/sub/a.zip', $result->url );
	}

	public function testFilesAreStreamedNotLoadedIntoMemory(): void
	{
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/modules/Fs/Services/FileSystemService.php' );

		preg_match( '/function archive\(.*?\R\t}\R/s', $source, $archive );
		preg_match( '/function planArchive\(.*?\R\t}\R/s', $source, $plan );
		preg_match( '/function writeArchive\(.*?\R\t}\R/s', $source, $write );

		$code = $archive[0] . $plan[0] . $write[0];

		$this->assertStringNotContainsString( 'get_contents', $code );
		$this->assertStringNotContainsString( 'addFromString', $code );
		$this->assertStringContainsString( '->addFile(', $code );
		$this->assertStringNotContainsString( 'addDirToZip', $source );
	}

	public function testSymlinkLoopTerminatesAndLinksAreNotFollowed(): void
	{
		$dir = ABSPATH . 'wp-content/docs';

		if ( ! @symlink( $dir, "$dir/loop" ) || ! @symlink( ABSPATH . 'wp-content/x.txt', "$dir/x-link.txt" ) ) {
			$this->markTestSkipped( 'Creating symlinks is not permitted here.' );
		}

		$result = $this->service->archive( [ '/wp-content/docs' ], '/wp-content/a.zip' );

		$this->assertInstanceOf( ArchiveResultData::class, $result );

		$entries = $this->entries( ABSPATH . 'wp-content/a.zip' );

		$this->assertNotContains( 'docs/loop/', $entries );
		$this->assertNotContains( 'docs/x-link.txt', $entries );
		$this->assertContains( 'docs/sub/deep/c.txt', $entries );
	}

	public function testWindowsJunctionLoopTerminates(): void
	{
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			$this->markTestSkipped( 'Junctions only exist on Windows.' );
		}

		$dir  = ABSPATH . 'wp-content/docs';
		$loop = "$dir/loop";

		exec( 'mklink /J ' . escapeshellarg( str_replace( '/', '\\', $loop ) ) . ' ' . escapeshellarg( str_replace( '/', '\\', $dir ) ), $output, $code );

		if ( $code !== 0 ) {
			$this->markTestSkipped( 'Could not create a junction.' );
		}

		try {
			$result = $this->service->archive( [ '/wp-content/docs' ], '/wp-content/a.zip' );

			$this->assertInstanceOf( ArchiveResultData::class, $result );

			$entries = $this->entries( ABSPATH . 'wp-content/a.zip' );

			$this->assertNotContains( 'docs/loop/', $entries );
			$this->assertContains( 'docs/sub/deep/c.txt', $entries );
		} finally {
			@rmdir( $loop ); // Removes the junction only, never its target.
		}

		$this->assertFileExists( "$dir/readme.txt" );
	}

	public function testTopLevelSymlinkIsRefused(): void
	{
		if ( ! @symlink( ABSPATH . 'wp-content/x.txt', ABSPATH . 'wp-content/link.txt' ) ) {
			$this->markTestSkipped( 'Creating symlinks is not permitted here.' );
		}

		$result = $this->service->archive( [ '/wp-content/link.txt' ], '/wp-content/a.zip' );

		$this->assertSame( 'is_symlink', $result->get_error_code() );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/a.zip' );
	}

	public function testDestinationInsideArchivedDirectoryIsNotIncluded(): void
	{
		$response = $this->controller->archive( $this->request( [ '/wp-content/docs' ], '/wp-content/docs/self.zip' ) );

		$this->assertSame( 200, $response->get_status(), $response->get_data()->message );
		$this->assertNoAbsolutePath( $response );

		$entries = $this->entries( ABSPATH . 'wp-content/docs/self.zip' );

		$this->assertNotContains( 'docs/self.zip', $entries );
		$this->assertContains( 'docs/readme.txt', $entries );
	}

	public function testAllPathsInvalidIs400AndNoZipIsLeft(): void
	{
		$response = $this->controller->archive( $this->request( [ '/wp-content/nope', '/wp-content/gone.txt' ], '/wp-content/a.zip' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( $response->get_data()->success );
		$this->assertNoAbsolutePath( $response );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/a.zip' );

		$result = $this->service->archive( [ '/wp-content/nope' ], '/wp-content/a.zip' );

		$this->assertSame( 'invalid_paths', $result->get_error_code() );
		$this->assertSame( [ '/wp-content/nope' ], $result->get_error_data()['missing'] );
	}

	public function testOneMissingPathFailsTheWholeRequest(): void
	{
		$result = $this->service->archive( [ '/wp-content/x.txt', '/wp-content/nope' ], '/wp-content/a.zip' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/a.zip' );
	}

	public function testEmptyPathListIs400(): void
	{
		$response = $this->controller->archive( $this->request( [], '/wp-content/a.zip' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
	}

	public function testDestinationWithoutZipExtensionIs400(): void
	{
		foreach ( [ '/wp-content/a.txt', '/wp-content/a', '/wp-content/a.zip.bak' ] as $destination ) {
			$response = $this->controller->archive( $this->request( [ '/wp-content/x.txt' ], $destination ) );

			$this->assertSame( 400, $response->get_status(), $destination );
			$this->assertNoAbsolutePath( $response );
			$this->assertFileDoesNotExist( ABSPATH . ltrim( $destination, '/' ) );
		}

		$this->assertInstanceOf( ArchiveResultData::class, $this->service->archive( [ '/wp-content/x.txt' ], '/wp-content/UPPER.ZIP' ) );
	}

	public function testExistingDestinationIs409(): void
	{
		file_put_contents( ABSPATH . 'wp-content/a.zip', 'not a zip' );

		$response = $this->controller->archive( $this->request( [ '/wp-content/x.txt' ], '/wp-content/a.zip' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( 'not a zip', file_get_contents( ABSPATH . 'wp-content/a.zip' ) );
	}

	public function testMissingParentDirectoryIs404AndIsNotCreated(): void
	{
		$response = $this->controller->archive( $this->request( [ '/wp-content/x.txt' ], '/wp-content/new-dir/a.zip' ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/new-dir' );
	}

	public function testCloseFailureIs500AndThePartialFileIsRemoved(): void
	{
		$service = new FileSystemService(
			$GLOBALS['wp_filesystem'],
			zipFactory: static fn (): ZipArchive => new class extends ZipArchive {
				public function close(): bool
				{
					parent::close(); // The archive is written...

					return false; // ...but report a failure, as on a full disk.
				}
			},
		);

		$response = ( new FileSystemController( $service ) )->archive( $this->request( [ '/wp-content/docs' ], '/wp-content/a.zip' ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertFalse( $response->get_data()->success );
		$this->assertNoAbsolutePath( $response );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/a.zip' );
	}

	public function testDuplicateBaseNamesAreRenamed(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'other' => [ 'docs' => [ 'z.txt' => 'z' ] ] ] ] );

		$result = $this->service->archive(
			[ '/wp-content/docs/readme.txt', '/wp-content/other/readme.txt', '/wp-content/docs', '/wp-content/other/docs', '/wp-content/docs/readme.txt' ],
			'/wp-content/a.zip'
		);

		$this->assertInstanceOf( ArchiveResultData::class, $result );

		$entries = $this->entries( ABSPATH . 'wp-content/a.zip' );

		$this->assertContains( 'readme.txt', $entries );
		$this->assertContains( 'readme (2).txt', $entries );
		$this->assertNotContains( 'readme (3).txt', $entries ); // The repeated path is archived once.
		$this->assertContains( 'docs/sub/b.txt', $entries );
		$this->assertContains( 'docs (2)/z.txt', $entries );

		$zip = new ZipArchive();
		$zip->open( ABSPATH . 'wp-content/a.zip' );
		$this->assertSame( 'docs readme', $zip->getFromName( 'readme.txt' ) );
		$this->assertSame( 'other readme', $zip->getFromName( 'readme (2).txt' ) );
		$zip->close();
	}

	public function testLimitsAreEnforcedBeforeWriting(): void
	{
		Filters\expectApplied( 'file_explorer_archive_limits' )->andReturn( [ 'max_entries' => 3, 'max_total_bytes' => 1000 ] );

		$result = $this->service->archive( [ '/wp-content/docs' ], '/wp-content/a.zip' );

		$this->assertSame( 'archive_too_many_entries', $result->get_error_code() );
		$this->assertSame( 413, $result->get_error_data()['status'] );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/a.zip' );
	}

	public function testSizeLimitIsEnforced(): void
	{
		Filters\expectApplied( 'file_explorer_archive_limits' )->andReturn( [ 'max_entries' => 100, 'max_total_bytes' => 5 ] );

		$result = $this->service->archive( [ '/wp-content/docs' ], '/wp-content/a.zip' );

		$this->assertSame( 'archive_too_large', $result->get_error_code() );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/a.zip' );
	}

	/**
	 * @param mixed[] $paths
	 */
	private function request( array $paths, string $destination ): WP_REST_Request
	{
		return new WP_REST_Request( 'POST', '/archives', [ 'paths' => $paths, 'destination' => $destination ] );
	}

	/**
	 * @return string[] Sorted entry names.
	 */
	private function entries( string $zipPath ): array
	{
		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( $zipPath, ZipArchive::RDONLY ) );

		$names = [];

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$names[] = (string) $zip->getNameIndex( $i );
		}

		$zip->close();
		sort( $names );

		return $names;
	}
}
