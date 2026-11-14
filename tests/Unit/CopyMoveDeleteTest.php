<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Functions;
use ReflectionMethod;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_Filesystem_Direct;
use WP_REST_Request;

/**
 * Task 11: copy / move / delete / rename report failures, honour `overwrite`, copy directory
 * trees, refuse nesting, delete non-empty directories only on request, and build their
 * responses from the filesystem.
 */
final class CopyMoveDeleteTest extends TestCase
{
	private FileSystemService $service;

	private FileSystemController $controller;

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );

		$this->makeTree( [
			'wp-content' => [
				'x.txt' => 'x',
				'old.txt' => 'old',
				'a'     => [
					'one.txt' => '1',
					'sub'     => [ 'two.txt' => '22', 'deeper' => [ 'three.txt' => '333' ] ],
					'empty'   => [],
				],
				'b'     => [ 'stale.txt' => 'stale' ],
				'void'  => [],
			],
		] );

		$this->service    = new FileSystemService( $GLOBALS['wp_filesystem'] );
		$this->controller = new FileSystemController( $this->service );
	}

	// ---- Failures are reported -------------------------------------------------------------

	public function testFailedFileCopyIs500AndLeavesNothing(): void
	{
		$service = new FileSystemService( $this->failingFs( copy: true ) );

		$response = ( new FileSystemController( $service ) )->copy( $this->request( [ 'path' => '/wp-content/x.txt', 'destination' => '/wp-content/y.txt' ] ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( 'copy_failed', $service->copy( '/wp-content/x.txt', '/wp-content/y.txt' )->get_error_code() );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/y.txt' );
	}

	public function testFailedDirectoryCopyRemovesThePartialCopy(): void
	{
		$result = ( new FileSystemService( $this->failingFs( copy: true ) ) )->copy( '/wp-content/a', '/wp-content/c' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'copy_failed', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/c' );
	}

	public function testFailedOverwriteRestoresTheOriginal(): void
	{
		$result = ( new FileSystemService( $this->failingFs( copy: true ) ) )->copy( '/wp-content/x.txt', '/wp-content/old.txt', overwrite: true );

		$this->assertSame( 'copy_failed', $result->get_error_code() );
		$this->assertSame( 'old', file_get_contents( ABSPATH . 'wp-content/old.txt' ) );
		$this->assertNoLeftoverBackups();
	}

	public function testFailedMoveIs500AndKeepsTheSource(): void
	{
		$service = new FileSystemService( $this->failingFs( move: true ) );

		$response = ( new FileSystemController( $service ) )->move( $this->request( [ 'path' => '/wp-content/x.txt', 'destination' => '/wp-content/y.txt' ] ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( 'move_failed', $service->move( '/wp-content/a', '/wp-content/c' )->get_error_code() );
		$this->assertFileExists( ABSPATH . 'wp-content/x.txt' );
		$this->assertDirectoryExists( ABSPATH . 'wp-content/a' );
	}

	// ---- Overwrite -------------------------------------------------------------------------

	public function testExistingDestinationWithoutOverwriteIs409(): void
	{
		$results = [
			'copy file' => $this->service->copy( '/wp-content/x.txt', '/wp-content/old.txt' ),
			'copy dir'  => $this->service->copy( '/wp-content/a', '/wp-content/b' ),
			'move file' => $this->service->move( '/wp-content/x.txt', '/wp-content/old.txt' ),
			'move dir'  => $this->service->move( '/wp-content/a', '/wp-content/b' ),
		];

		foreach ( $results as $case => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $case );
			$this->assertSame( 'target_exists', $result->get_error_code(), $case );
			$this->assertSame( 409, $result->get_error_data()['status'], $case );
		}

		$this->assertSame( 'old', file_get_contents( ABSPATH . 'wp-content/old.txt' ) );
		$this->assertFileExists( ABSPATH . 'wp-content/b/stale.txt' );
	}

	public function testCopyOverwriteReplacesFileAndDirectory(): void
	{
		$file = $this->service->copy( '/wp-content/x.txt', '/wp-content/old.txt', overwrite: true );

		$this->assertInstanceOf( FsItemData::class, $file );
		$this->assertSame( 'x', file_get_contents( ABSPATH . 'wp-content/old.txt' ) );

		$dir = $this->service->copy( '/wp-content/a', '/wp-content/b', overwrite: true );

		$this->assertInstanceOf( FsItemData::class, $dir );
		$this->assertSame( 'd', $dir->type );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/b/stale.txt', 'Replaced, not merged.' );
		$this->assertSame( $this->snapshot( ABSPATH . 'wp-content/a' ), $this->snapshot( ABSPATH . 'wp-content/b' ) );
		$this->assertNoLeftoverBackups();
	}

	public function testMoveOverwriteReplacesFileAndDirectory(): void
	{
		$this->assertInstanceOf( FsItemData::class, $this->service->move( '/wp-content/x.txt', '/wp-content/old.txt', overwrite: true ) );
		$this->assertSame( 'x', file_get_contents( ABSPATH . 'wp-content/old.txt' ) );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/x.txt' );

		$expected = $this->snapshot( ABSPATH . 'wp-content/a' );

		$this->assertInstanceOf( FsItemData::class, $this->service->move( '/wp-content/a', '/wp-content/b', overwrite: true ) );
		$this->assertSame( $expected, $this->snapshot( ABSPATH . 'wp-content/b' ) );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/a' );
		$this->assertNoLeftoverBackups();
	}

	public function testOverwriteNeverReplacesAFileWithADirectoryOrBack(): void
	{
		$results = [
			'copy dir over file' => $this->service->copy( '/wp-content/a', '/wp-content/old.txt', overwrite: true ),
			'copy file over dir' => $this->service->copy( '/wp-content/x.txt', '/wp-content/b', overwrite: true ),
			'move dir over file' => $this->service->move( '/wp-content/a', '/wp-content/old.txt', overwrite: true ),
			'move file over dir' => $this->service->move( '/wp-content/x.txt', '/wp-content/b', overwrite: true ),
		];

		foreach ( $results as $case => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $case );
			$this->assertSame( 'target_type_mismatch', $result->get_error_code(), $case );
			$this->assertSame( 409, $result->get_error_data()['status'], $case );
		}

		$this->assertFileExists( ABSPATH . 'wp-content/b/stale.txt' );
		$this->assertSame( 'old', file_get_contents( ABSPATH . 'wp-content/old.txt' ) );
	}

	public function testOverwritingADirectoryWithAProtectedItemInsideIsRefused(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'b' => [ 'deep' => [ '.htaccess' => 'Deny from all' ] ] ] ] );

		$result = $this->service->copy( '/wp-content/a', '/wp-content/b', overwrite: true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'protected_path', $result->get_error_code() );
		$this->assertFileExists( ABSPATH . 'wp-content/b/deep/.htaccess' );
	}

	// ---- Directory copy --------------------------------------------------------------------

	public function testCopyingADirectoryTreeCopiesEverything(): void
	{
		$response = $this->controller->copy( $this->request( [ 'path' => '/wp-content/a', 'destination' => '/wp-content/c' ] ) );

		$this->assertSame( 200, $response->get_status(), $response->get_data()->message );
		$this->assertNoAbsolutePath( $response );

		$item = $response->get_data()->data;

		$this->assertSame( 'd', $item->type );
		$this->assertSame( '/wp-content/c', $item->wppath );
		$this->assertNull( $item->size );
		$this->assertSame( $this->snapshot( ABSPATH . 'wp-content/a' ), $this->snapshot( ABSPATH . 'wp-content/c' ) );
		$this->assertDirectoryExists( ABSPATH . 'wp-content/c/empty' );
		$this->assertFileExists( ABSPATH . 'wp-content/a/sub/deeper/three.txt', 'Source untouched.' );
	}

	public function testCopyingADirectoryWithASymlinkIsRefused(): void
	{
		$this->makeTree( [ 'outside-target' => [ 'secret.txt' => 's' ] ], FE_TESTS_RUN_DIR );

		if ( ! @symlink( FE_TESTS_RUN_DIR . '/outside-target', ABSPATH . 'wp-content/a/sub/link' ) ) {
			$this->markTestSkipped( 'Cannot create symlinks here.' );
		}

		$result = $this->service->copy( '/wp-content/a', '/wp-content/c' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'contains_symlink', $result->get_error_code() );
		$this->assertSame( 422, $result->get_error_data()['status'] );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/c' );
	}

	// ---- Nesting ---------------------------------------------------------------------------

	public function testCopyingOrMovingIntoItselfIs400(): void
	{
		$results = [
			'copy into child'          => $this->service->copy( '/wp-content/a', '/wp-content/a/sub' ),
			'copy into new child'      => $this->service->copy( '/wp-content/a', '/wp-content/a/new' ),
			'copy onto itself'         => $this->service->copy( '/wp-content/a', '/wp-content/a/', overwrite: true ),
			'copy onto ancestor'       => $this->service->copy( '/wp-content/a/sub', '/wp-content/a', overwrite: true ),
			'move into child'          => $this->service->move( '/wp-content/a', '/wp-content/a/sub' ),
			'move into new grandchild' => $this->service->move( '/wp-content/a', '/wp-content/a/sub/x' ),
			'move onto ancestor'       => $this->service->move( '/wp-content/a/one.txt', '/wp-content/a', overwrite: true ),
			'move file onto itself'    => $this->service->move( '/wp-content/x.txt', '/wp-content/./x.txt', overwrite: true ),
		];

		foreach ( $results as $case => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $case );
			$this->assertSame( 'invalid_destination', $result->get_error_code(), $case );
			$this->assertSame( 400, $result->get_error_data()['status'], $case );
		}

		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/a/new' );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/a/sub/a' );
		$this->assertFileExists( ABSPATH . 'wp-content/a/one.txt' );
		$this->assertFileExists( ABSPATH . 'wp-content/x.txt' );

		// A sibling whose name starts with the source's name is not nested.
		$this->assertInstanceOf( FsItemData::class, $this->service->copy( '/wp-content/a', '/wp-content/ab' ) );
	}

	// ---- Delete ----------------------------------------------------------------------------

	public function testDeletingANonEmptyDirectoryNeedsRecursive(): void
	{
		$response = $this->controller->delete( $this->request( [ 'path' => '/wp-content/a' ] ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( 'directory_not_empty', $this->service->delete( '/wp-content/a' )->get_error_code() );
		$this->assertFileExists( ABSPATH . 'wp-content/a/sub/two.txt' );

		$response = $this->controller->delete( $this->request( [ 'path' => '/wp-content/a', 'recursive' => true ] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/a' );
	}

	public function testEmptyDirectoryAndFileNeedNoRecursive(): void
	{
		$this->assertTrue( $this->service->delete( '/wp-content/void' ) );
		$this->assertTrue( $this->service->delete( '/wp-content/x.txt' ) );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/void' );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/x.txt' );
	}

	public function testTheRootIsNeverDeleted(): void
	{
		foreach ( [ false, true ] as $recursive ) {
			foreach ( [ '/', '.', '/wp-content/..' ] as $path ) {
				$result = $this->service->delete( $path, $recursive );

				$this->assertInstanceOf( WP_Error::class, $result, $path );
				// The root is a protected path (task 07), so it's refused before anything else.
				$this->assertSame( 'protected_path', $result->get_error_code(), $path );
			}
		}

		$empty = $this->service->delete( '' );

		$this->assertSame( 'path_required', $empty->get_error_code() );
		$this->assertSame( 400, $empty->get_error_data()['status'] );
		$this->assertFileExists( ABSPATH . 'wp-content/x.txt' );
	}

	public function testRecursiveDeleteOfATreeWithAProtectedNameDeletesNothing(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'a' => [ 'sub' => [ '.htaccess' => 'Deny from all' ] ] ] ] );

		$result = $this->service->delete( '/wp-content/a', recursive: true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'protected_path', $result->get_error_code() );
		$this->assertFileExists( ABSPATH . 'wp-content/a/one.txt' );
		$this->assertFileExists( ABSPATH . 'wp-content/a/sub/.htaccess' );
	}

	public function testRecursiveDeleteDoesNotFollowSymlinks(): void
	{
		$this->makeTree( [ 'outside-target' => [ 'secret.txt' => 's' ] ], FE_TESTS_RUN_DIR );

		if ( ! @symlink( FE_TESTS_RUN_DIR . '/outside-target', ABSPATH . 'wp-content/a/sub/link' ) ) {
			$this->markTestSkipped( 'Cannot create symlinks here.' );
		}

		$this->assertTrue( $this->service->delete( '/wp-content/a', recursive: true ) );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/a' );
		$this->assertFileExists( FE_TESTS_RUN_DIR . '/outside-target/secret.txt' );
	}

	// ---- Rename ----------------------------------------------------------------------------

	public function testRenameRefusesNamesThatAreNotASingleValidSegment(): void
	{
		foreach ( [ '..', '.', '...', 'a/b', 'a\\b', '/x', '../x' ] as $name ) {
			$response = $this->controller->rename( $this->request( [ 'path' => '/wp-content/x.txt', 'new_name' => $name ] ) );

			$this->assertSame( 400, $response->get_status(), $name );
			$this->assertNoAbsolutePath( $response );
			$this->assertSame( 'invalid_name', $this->service->rename( '/wp-content/x.txt', $name )->get_error_code(), $name );
		}

		$this->assertFileExists( ABSPATH . 'wp-content/x.txt' );
	}

	public function testRenameResponseShowsTheSanitizedName(): void
	{
		$result = $this->service->rename( '/wp-content/x.txt', 'my  file.txt' );

		$this->assertInstanceOf( FsItemData::class, $result );
		$this->assertSame( 'my-file.txt', $result->name );
		$this->assertSame( '/wp-content/my-file.txt', $result->wppath );
		$this->assertSame( 1, $result->size );
		$this->assertFileExists( ABSPATH . 'wp-content/my-file.txt' );
	}

	// ---- Response building -----------------------------------------------------------------

	public function testItemResponsesAreBuiltByOneHelper(): void
	{
		$file  = (string) file_get_contents( ( new ReflectionMethod( FileSystemService::class, 'rename' ) )->getFileName() );
		$lines = explode( "\n", $file );

		foreach ( [ 'rename', 'copy', 'move', 'chmod' ] as $method ) {
			$reflection = new ReflectionMethod( FileSystemService::class, $method );
			$body       = implode( "\n", array_slice( $lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1 ) );

			$this->assertStringContainsString( '$this->buildItemData(', $body, $method );
			$this->assertStringNotContainsString( 'fileperms(', $body, $method );
			$this->assertStringNotContainsString( 'new FsItemData(', $body, $method );
		}

		$moved = $this->service->move( '/wp-content/b', '/wp-content/b2' );

		$this->assertSame( 'd', $moved->type );
		$this->assertNull( $moved->size );
		$this->assertNotSame( '', $moved->permsn );
		$this->assertIsInt( $moved->lastmodunix );
	}

	/**
	 * A direct filesystem whose `copy()` and/or `move()` always fail.
	 */
	private function failingFs( bool $copy = false, bool $move = false ): WP_Filesystem_Direct
	{
		return new class( $copy, $move ) extends WP_Filesystem_Direct {
			public function __construct( private bool $failCopy, private bool $failMove )
			{
				parent::__construct();
			}

			public function copy( $source, $destination, $overwrite = false, $mode = false )
			{
				return $this->failCopy ? false : parent::copy( $source, $destination, $overwrite, $mode );
			}

			public function move( $source, $destination, $overwrite = false )
			{
				return $this->failMove ? false : parent::move( $source, $destination, $overwrite );
			}
		};
	}

	/**
	 * Relative path => content (or `/` for directories) of everything under `$dir`.
	 *
	 * @return array<string, string>
	 */
	private function snapshot( string $dir ): array
	{
		$items    = [];
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $path => $info ) {
			$rel = substr( wp_normalize_path( (string) $path ), strlen( $dir ) + 1 );

			$items[ $rel ] = $info->isDir() ? '/' : (string) file_get_contents( (string) $path );
		}

		ksort( $items );

		return $items;
	}

	private function assertNoLeftoverBackups(): void
	{
		$this->assertSame( [], glob( ABSPATH . 'wp-content/.*fe-replaced-*' ) ?: [] );
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request( array $params ): WP_REST_Request
	{
		return new WP_REST_Request( 'POST', '/file-explorer/v1/test', $params );
	}
}
