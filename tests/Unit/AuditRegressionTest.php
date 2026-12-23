<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Dto\ArchiveResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\ExtractResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use Usefulteam\FileExplorer\Modules\Fs\Services\PathPolicy;
use Usefulteam\FileExplorer\Modules\Fs\Services\TreeScanner;
use WP_Error;
use WP_REST_Request;
use ZipArchive;

/**
 * Regression tests for the December 2026 audit: extraction data loss and limit bypass, symlinks
 * into protected directories, secret files, overwrite capability, recursion limits, translations.
 */
final class AuditRegressionTest extends TestCase
{
	private FileSystemService $service;

	private FileSystemController $controller;

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'site_url' )->returnArg();

		$this->makeTree( [
			'wp-admin'   => [ 'core.txt' => 'core' ],
			'wp-content' => [
				'a.txt'   => 'a',
				'b.txt'   => 'b',
				'tree'    => [ 'one.txt' => '1', 'sub' => [ 'two.txt' => '2', 'three.txt' => '3' ] ],
				'uploads' => [],
			],
		] );

		$this->service    = new FileSystemService( $GLOBALS['wp_filesystem'] );
		$this->controller = new FileSystemController( $this->service );
	}

	// ---- Extraction ------------------------------------------------------------------------

	public function testNumericEntryNamesConflictInsteadOfCrashing(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'out' => [ '2024' => 'old', '7' => 'file' ] ] ] );
		$this->zip( [ '2024' => 'new', '7/8' => 'nested' ] );

		$response = $this->controller->extractArchive( $this->request( [ 'path' => '/wp-content/z.zip', 'destination' => '/wp-content/out' ] ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertNoAbsolutePath( $response );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertEqualsCanonicalizing( [ '2024', '7' ], $result->get_error_data()['conflicts'] );
	}

	public function testCorruptEntryNeverDestroysTheFileItWouldReplace(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'out' => [ 'big.txt' => 'ORIGINAL' ] ] ] );

		// Deterministic but hardly compressible, so flipped bytes land inside the deflate stream.
		$content = '';
		for ( $i = 0; $i < 1000; $i++ ) {
			$content .= hash( 'sha256', (string) $i );
		}

		$zip   = $this->zip( [ 'big.txt' => $content ] );
		$bytes = (string) file_get_contents( $zip );

		for ( $i = 5000; $i < 5200; $i++ ) {
			$bytes[ $i ] = chr( ord( $bytes[ $i ] ) ^ 0xFF );
		}

		file_put_contents( $zip, $bytes );

		$response = $this->controller->extractArchive(
			$this->request( [ 'path' => '/wp-content/z.zip', 'destination' => '/wp-content/out', 'overwrite' => true ] )
		);

		$this->assertSame( 500, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( 'ORIGINAL', file_get_contents( ABSPATH . 'wp-content/out/big.txt' ) );
		$this->assertSame( [ '.', '..', 'big.txt' ], scandir( ABSPATH . 'wp-content/out' ), 'No temporary file is left.' );

		// Without a file to protect, the partial file is removed too.
		$this->assertInstanceOf( WP_Error::class, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/new' ) );
		$this->assertSame( [ '.', '..' ], scandir( ABSPATH . 'wp-content/new' ) );
	}

	public function testOverwriteLeavesNoTemporaryFile(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'out' => [ 'a.txt' => 'old' ] ] ] );
		$this->zip( [ 'a.txt' => 'new' ] );

		$this->assertInstanceOf( ExtractResultData::class, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out', overwrite: true ) );
		$this->assertSame( 'new', file_get_contents( ABSPATH . 'wp-content/out/a.txt' ) );
		$this->assertSame( [ '.', '..', 'a.txt' ], scandir( ABSPATH . 'wp-content/out' ) );
	}

	public function testNegativeZip64SizeCannotLowerTheTotal(): void
	{
		Filters\expectApplied( 'file_explorer_extract_limits' )
			->andReturnUsing( static fn ( array $limits ): array => [ 'max_total_bytes' => 1024 ] + $limits );

		$this->zip64WithNegativeSize( str_repeat( 'x', 4096 ), -1024 * 1024 );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertError( 'zip_invalid', 422, $result );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/out' );
	}

	// ---- Path policy -----------------------------------------------------------------------

	public function testNewItemsCannotEnterAProtectedDirectoryThroughALink(): void
	{
		$this->linkDirOrSkip( ABSPATH . 'wp-admin', ABSPATH . 'wp-content/lnk' );
		$this->zip( [ 'zipped.txt' => 'z' ] );

		$results = [
			'copy'    => $this->service->copy( '/wp-content/a.txt', '/wp-content/lnk/copied.txt' ),
			'move'    => $this->service->move( '/wp-content/a.txt', '/wp-content/lnk/moved.txt' ),
			'archive' => $this->service->archive( [ '/wp-content/a.txt' ], '/wp-content/lnk/new.zip' ),
			'extract' => $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/lnk' ),
			'nested'  => $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/lnk/new/dir' ),
		];

		foreach ( $results as $operation => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $operation );
			$this->assertSame( 'protected_path', $result->get_error_code(), $operation );
		}

		$this->assertSame( [ '.', '..', 'core.txt' ], scandir( ABSPATH . 'wp-admin' ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function secretFiles(): array
	{
		return [
			'nested install'   => [ 'wp-config.php' ],
			'config backup'    => [ 'wp-config.php.bak' ],
			'config copy'      => [ 'wp-config-backup.php' ],
			'config no php'    => [ 'WP-Config.bak' ],
			'config swap file' => [ '.wp-config.php.swp' ],
			'config on macOS'  => [ '._wp-config.php' ],
			'dotenv'           => [ '.env' ],
			'dotenv variant'   => [ '.env.local' ],
			'dotenv backup'    => [ '.env~' ],
			'other upper case' => [ '.ENV.Production' ],
		];
	}

	#[DataProvider( 'secretFiles' )]
	public function testSecretFilesCannotBeMadeReadable( string $name ): void
	{
		$this->makeTree( [ 'blog' => [ $name => 'DB_PASSWORD' ] ] );

		$responses = [
			'copy'              => $this->controller->copy( $this->request( [ 'path' => "/blog/$name", 'destination' => '/wp-content/uploads/x.txt' ] ) ),
			'move'              => $this->controller->move( $this->request( [ 'path' => "/blog/$name", 'destination' => '/wp-content/uploads/x.txt' ] ) ),
			'rename'            => $this->controller->rename( $this->request( [ 'path' => "/blog/$name", 'new_name' => 'x.txt' ] ) ),
			'archive'           => $this->controller->archive( $this->request( [ 'paths' => [ "/blog/$name" ], 'destination' => '/wp-content/uploads/x.zip' ] ) ),
			'copy directory'    => $this->controller->copy( $this->request( [ 'path' => '/blog', 'destination' => '/wp-content/uploads/blog' ] ) ),
			'archive directory' => $this->controller->archive( $this->request( [ 'paths' => [ '/blog' ], 'destination' => '/wp-content/uploads/x.zip' ] ) ),
		];

		foreach ( $responses as $operation => $response ) {
			$this->assertSame( 403, $response->get_status(), $operation );
			$this->assertNoAbsolutePath( $response );
		}

		$this->assertFileExists( ABSPATH . "blog/$name" );
		$this->assertSame( [ '.', '..' ], scandir( ABSPATH . 'wp-content/uploads' ) );
	}

	public function testTemplatesAndDirectoriesAreNotSecretFiles(): void
	{
		foreach ( [ '.env.example', '.env.dist', '.environment', 'env.txt', 'wp-config-sample.php', 'my-wp-config.php' ] as $name ) {
			$this->assertFalse( PathPolicy::isSecretFile( $name ), $name );
		}

		// e.g. a Python virtual environment.
		$this->makeTree( [ 'wp-content' => [ 'tool' => [ '.env' => [ 'x.txt' => 'x' ] ] ] ] );

		$this->assertInstanceOf( ArchiveResultData::class, $this->service->archive( [ '/wp-content/tool' ], '/wp-content/tool.zip' ) );
	}

	public function testServerConfigAndMoreExecutableTypesAreRefused(): void
	{
		$this->assertSame( 'protected_path', $this->service->copy( '/wp-content/a.txt', '/wp-content/uploads/Web.config' )->get_error_code() );

		foreach ( [ 'php6', 'phtm', 'shtml', 'fcgi', 'ashx', 'asmx', 'cer', 'asa', 'jspx', 'cfm', 'rb' ] as $extension ) {
			$this->assertSame(
				'blocked_file_type',
				$this->service->copy( '/wp-content/a.txt', "/wp-content/uploads/x.$extension" )->get_error_code(),
				$extension
			);
		}

		$this->assertSame( [ '.', '..' ], scandir( ABSPATH . 'wp-content/uploads' ) );
	}

	// ---- Capabilities ----------------------------------------------------------------------

	public function testReplacingAnItemNeedsTheDeleteCapability(): void
	{
		Functions\when( 'current_user_can' )->alias( static fn ( string $capability ): bool => $capability === 'writer' );
		Filters\expectApplied( 'file_explorer_capability' )
			->andReturnUsing( static fn ( string $capability, string $operation ): string => $operation === 'write' ? 'writer' : 'nobody' );

		$this->zip( [ 'b.txt' => 'zipped' ] );

		$results = [
			'copy'    => $this->service->copy( '/wp-content/a.txt', '/wp-content/b.txt', overwrite: true ),
			'move'    => $this->service->move( '/wp-content/a.txt', '/wp-content/b.txt', overwrite: true ),
			'extract' => $this->service->extractArchive( '/wp-content/z.zip', '/wp-content', overwrite: true ),
		];

		foreach ( $results as $operation => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $operation );
			$this->assertSame( 'capability_not_allowed', $result->get_error_code(), $operation );
		}

		$this->assertSame( 'b', file_get_contents( ABSPATH . 'wp-content/b.txt' ) );

		// `overwrite` alone needs nothing more when there's nothing to replace.
		$this->assertInstanceOf( FsItemData::class, $this->service->copy( '/wp-content/a.txt', '/wp-content/c.txt', overwrite: true ) );
	}

	// ---- Limits ----------------------------------------------------------------------------

	public function testRecursiveOperationsAreCapped(): void
	{
		Filters\expectApplied( 'file_explorer_max_tree_items' )->andReturn( 3 );

		$this->makeTree( [ 'wp-content' => [ 'small' => [ 'x.txt' => 'x' ] ] ] );

		$requests = [
			'delete' => $this->controller->delete( $this->request( [ 'path' => '/wp-content/tree', 'recursive' => true ] ) ),
			'copy'   => $this->controller->copy( $this->request( [ 'path' => '/wp-content/tree', 'destination' => '/wp-content/tree2' ] ) ),
			'chmod'  => $this->controller->chmod( $this->request( [ 'path' => '/wp-content/tree', 'recursive' => true ] ) ),
			'replace' => $this->controller->copy( $this->request( [ 'path' => '/wp-content/small', 'destination' => '/wp-content/tree', 'overwrite' => true ] ) ),
		];

		foreach ( $requests as $operation => $response ) {
			$this->assertSame( 413, $response->get_status(), $operation );
			$this->assertNoAbsolutePath( $response );
		}

		$this->assertFileExists( ABSPATH . 'wp-content/tree/sub/three.txt' );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/tree2' );
	}

	public function testATreeOfExactlyTheMaximumSizeIsAllowed(): void
	{
		Filters\expectApplied( 'file_explorer_max_tree_items' )->andReturn( 4 );

		$this->assertTrue( $this->service->delete( '/wp-content/tree', recursive: true ) );
	}

	public function testArchiveEntryLimitCountsTheTopLevelDirectory(): void
	{
		$max = 5; // tree/, one.txt, sub/, two.txt, three.txt.

		Filters\expectApplied( 'file_explorer_archive_limits' )->andReturnUsing(
			static function ( array $limits ) use ( &$max ): array {
				return [ 'max_entries' => $max ] + $limits;
			}
		);

		$this->assertInstanceOf( ArchiveResultData::class, $this->service->archive( [ '/wp-content/tree' ], '/wp-content/ok.zip' ) );

		$max = 4;

		$this->assertError( 'archive_too_many_entries', 413, $this->service->archive( [ '/wp-content/tree' ], '/wp-content/no.zip' ) );
	}

	public function testScannerStopsRightAfterTheMaximum(): void
	{
		$scanner = new TreeScanner();

		$this->assertCount( 4, $scanner->scan( ABSPATH . 'wp-content/tree' ) );
		$this->assertCount( 3, $scanner->scan( ABSPATH . 'wp-content/tree', 2 ) );
		$this->assertNull( $scanner->scan( ABSPATH . 'missing' ) );
		$this->assertFalse( $scanner->isEmpty( ABSPATH . 'wp-content/tree' ) );
		$this->assertTrue( $scanner->isEmpty( ABSPATH . 'wp-content/uploads' ) );
		$this->assertNull( $scanner->isEmpty( ABSPATH . 'missing' ) );
	}

	public function testListingReadsDetailsOnlyOfTheEntriesItReturns(): void
	{
		$fs = new class() extends \WP_Filesystem_Direct {
			public int $details = 0;

			public function size( $file ) {
				$this->details++;

				return parent::size( $file );
			}
		};

		Filters\expectApplied( 'file_explorer_max_list_entries' )->andReturn( 1 );

		$this->makeTree( [ 'wp-content' => [ 'many' => array_fill_keys( [ 'a.txt', 'b.txt', 'c.txt', 'd.txt', 'e.txt' ], 'x' ) ] ] );

		$result = ( new FileSystemService( $fs ) )->list( '/wp-content/many' );

		$this->assertTrue( $result->truncated );
		$this->assertCount( 1, $result->items );
		$this->assertSame( 2, $fs->details, 'The returned entry, plus one to notice the cap.' );
	}

	// ---- Translations ----------------------------------------------------------------------

	public function testMessagesAreTranslatedWithThePluginTextDomain(): void
	{
		Functions\when( '__' )->alias( static fn ( string $text, string $domain = 'default' ): string => "[$domain] $text" );

		$this->assertSame( '[file-explorer] File or directory not found.', $this->service->delete( '/missing.txt' )->get_error_message() );
		$this->assertSame( '[file-explorer] ".htaccess" is protected and cannot be changed.', $this->service->delete( '/.htaccess' )->get_error_message() );
	}

	public function testTranslatedServerUploadErrorsAre500(): void
	{
		Functions\when( '__' )->alias(
			static fn ( string $text ): string => $text === 'The uploaded file could not be moved to %s.' ? 'Berkas tidak dapat dipindahkan ke %s.' : $text
		);
		Functions\when( 'wp_handle_upload' )->justReturn( [ 'error' => 'Berkas tidak dapat dipindahkan ke wp-content/uploads.' ] );

		$result = $this->service->upload( [ 'name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/x', 'error' => 0, 'size' => 1 ] );

		$this->assertError( 'upload_error', 500, $result );
	}

	// ---- Helpers ---------------------------------------------------------------------------

	private function assertError( string $code, int $status, mixed $result ): void
	{
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code(), (string) $result->get_error_message() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
		$this->assertNoAbsolutePath( $result );
	}

	/**
	 * Create `/wp-content/z.zip`.
	 *
	 * @param array<int|string, string> $entries
	 *
	 * @return string Its absolute path.
	 */
	private function zip( array $entries ): string
	{
		$path = ABSPATH . 'wp-content/z.zip';
		$zip  = new ZipArchive();

		$this->assertTrue( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );

		foreach ( $entries as $name => $content ) {
			$this->assertTrue( $zip->addFromString( (string) $name, $content ) );
		}

		$this->assertTrue( $zip->close() );

		return $path;
	}

	/**
	 * Create `/wp-content/z.zip` by hand (stored entries): a normal file, and one whose ZIP64 size
	 * is above `PHP_INT_MAX`, which PHP reports as `$negative`.
	 */
	private function zip64WithNegativeSize( string $content, int $negative ): void
	{
		$local   = '';
		$central = '';

		foreach ( [ [ 'big.txt', $content, strlen( $content ) ], [ 'neg.txt', '', $negative ] ] as [ $name, $data, $size ] ) {
			$zip64       = $size < 0;
			$offset      = strlen( $local );
			$crc         = crc32( $data );
			$size32      = $zip64 ? 0xFFFFFFFF : $size;
			$local_size  = $zip64 ? 0xFFFFFFFF : strlen( $data );
			$local_extra = $zip64 ? pack( 'vvPP', 1, 16, $size, strlen( $data ) ) : '';
			$extra       = $zip64 ? pack( 'vvP', 1, 8, $size ) : '';

			$local   .= pack( 'VvvvvvVVVvv', 0x04034b50, 45, 0, 0, 0, 0x21, $crc, $local_size, $size32, strlen( $name ), strlen( $local_extra ) )
				. $name . $local_extra . $data;
			$central .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 45, 45, 0, 0, 0, 0x21, $crc, strlen( $data ), $size32, strlen( $name ), strlen( $extra ), 0, 0, 0, 0, $offset )
				. $name . $extra;
		}

		file_put_contents(
			ABSPATH . 'wp-content/z.zip',
			$local . $central . pack( 'VvvvvVVv', 0x06054b50, 0, 0, 2, 2, strlen( $central ), strlen( $local ), 0 )
		);

		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( ABSPATH . 'wp-content/z.zip' ) );
		$this->assertSame( $negative, $zip->statIndex( 1 )['size'] ?? null, 'The fixture must reproduce the negative size.' );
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
