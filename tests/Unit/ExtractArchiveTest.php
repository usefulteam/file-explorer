<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Usefulteam\FileExplorer\Modules\Fs\Dto\ExtractResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_Filesystem_Direct;
use ZipArchive;

/**
 * Task 05: archive extraction (Zip Slip, limits, metadata, overwrite policy, temp files).
 */
final class ExtractArchiveTest extends TestCase
{
	private FileSystemService $service;

	/** @var string[] Symlinks created by the current test. */
	private array $links = [];

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );

		$this->makeTree( [ 'wp-content' => [ 'uploads' => [] ] ] );

		$this->service = new FileSystemService( $GLOBALS['wp_filesystem'] );
	}

	protected function tearDown(): void
	{
		foreach ( $this->links as $link ) {
			if ( ! @unlink( $link ) ) {
				@rmdir( $link );
			}
		}

		foreach ( glob( FE_TESTS_RUN_DIR . '/*' ) ?: [] as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}

		parent::tearDown();
	}

	public function testDotDotEntryIsRejectedAndNothingIsWritten(): void
	{
		$this->makeZip( 'wp-content/z.zip', [
			'ok.txt'            => 'ok',
			'../evil.txt'       => 'evil',
			'../../../evil.txt' => 'evil',
		] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertError( 'unsafe_archive_entry', 422, $result );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/evil.txt' );
		$this->assertFileDoesNotExist( FE_TESTS_RUN_DIR . '/evil.txt' );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/out' );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function unsafeEntryNames(): array
	{
		return [
			'absolute'                => [ '/abs.txt' ],
			'windows drive'           => [ 'C:/abs.txt' ],
			'windows drive backslash' => [ 'C:\\abs.txt' ],
			'drive relative'          => [ 'c:abs.txt' ],
			'UNC'                     => [ '\\\\server\\share\\abs.txt' ],
			'backslash traversal'     => [ 'a\\..\\..\\abs.txt' ],
			'traversal inside'        => [ 'a/../../abs.txt' ],
			'encoded traversal'       => [ 'a/%2e%2e/abs.txt' ],
			'encoded slash'           => [ 'a/..%2Fabs.txt' ],
			// A tab survives libzip's name decoding (e.g. \x01 is decoded from CP437 to "☺").
			'control character'       => [ "a/ab\ts.txt" ],
		];
	}

	#[DataProvider( 'unsafeEntryNames' )]
	public function testUnsafeEntryNamesAreRejected( string $name ): void
	{
		$this->makeZip( 'wp-content/z.zip', [ 'ok.txt' => 'ok', $name => 'evil' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertError( 'unsafe_archive_entry', 422, $result );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/out' );
		$this->assertFileDoesNotExist( FE_TESTS_RUN_DIR . '/abs.txt' );
		$this->assertFileDoesNotExist( ABSPATH . 'abs.txt' );
	}

	public function testEntriesThatCollideAfterNormalizationAreRejected(): void
	{
		$this->makeZip( 'wp-content/z.zip', [ 'a/b.txt' => '1', 'a\\b.txt' => '2' ] );

		$this->assertError( 'unsafe_archive_entry', 422, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' ) );
	}

	public function testFileAndDirectoryWithTheSamePathAreRejected(): void
	{
		$this->makeZip( 'wp-content/z.zip', [ 'a' => 'file', 'a/b.txt' => 'nested' ] );

		$this->assertError( 'unsafe_archive_entry', 422, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' ) );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/out' );
	}

	public function testImplicitDirectoriesAreCreatedAndListed(): void
	{
		$this->makeZip( 'wp-content/z.zip', [ 'a/b/c.txt' => 'deep' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertInstanceOf( ExtractResultData::class, $result );
		$this->assertNoAbsolutePath( $result );
		$this->assertSame( '/wp-content/out', $result->dir );
		$this->assertSame( 'deep', file_get_contents( ABSPATH . 'wp-content/out/a/b/c.txt' ) );
		$this->assertCount( 1, $result->items );
		$this->assertSame( 'a', $result->items[0]->name );
		$this->assertSame( 'd', $result->items[0]->type );
		$this->assertSame( '/wp-content/out/a', $result->items[0]->wppath );
	}

	public function testExtractToTheRootWorks(): void
	{
		$this->makeZip( 'wp-content/z.zip', [ 'root.txt' => 'r' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/' );

		$this->assertInstanceOf( ExtractResultData::class, $result );
		$this->assertSame( 'r', file_get_contents( ABSPATH . 'root.txt' ) );
		$this->assertSame( '/root.txt', $result->items[0]->wppath );
	}

	public function testResponseMetadataMatchesTheExtractedFiles(): void
	{
		$this->makeZip( 'wp-content/z.zip', [ 'hello.txt' => 'hello world', 'sub/' => null, 'sub/x.txt' => 'x' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertInstanceOf( ExtractResultData::class, $result );
		$this->assertNoAbsolutePath( $result );

		$items = [];
		foreach ( $result->items as $item ) {
			$items[ $item->name ] = $item;
		}

		ksort( $items );
		$this->assertSame( [ 'hello.txt', 'sub' ], array_keys( $items ) );

		clearstatcache();

		foreach ( $items as $name => $item ) {
			$path = ABSPATH . "wp-content/out/$name";

			$this->assertInstanceOf( FsItemData::class, $item );
			$this->assertSame( "/wp-content/out/$name", $item->wppath );
			$this->assertSame( filesize( $path ), $item->size, $name );
			$this->assertSame( substr( sprintf( '%o', fileperms( $path ) ), -4 ), $item->permsn, $name );
			$this->assertSame( filemtime( $path ), $item->lastmodunix, $name );
		}

		$this->assertSame( 11, $items['hello.txt']->size );
		$this->assertSame( 'f', $items['hello.txt']->type );
		$this->assertSame( 'd', $items['sub']->type );
	}

	public function testEntryLimitRejectsBeforeWriting(): void
	{
		$this->limits( [ 'max_entries' => 2 ] );
		$this->makeZip( 'wp-content/z.zip', [ 'a.txt' => 'a', 'b.txt' => 'b', 'c.txt' => 'c' ] );

		$this->assertError( 'archive_too_many_entries', 413, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' ) );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/out' );
	}

	public function testSizeLimitRejectsBeforeWriting(): void
	{
		$this->limits( [ 'max_total_bytes' => 10 ] );
		$this->makeZip( 'wp-content/z.zip', [ 'a.txt' => '12345', 'b.txt' => '123456' ] );

		$this->assertError( 'archive_too_large', 413, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' ) );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/out' );
	}

	public function testCompressionRatioLimitRejectsBeforeWriting(): void
	{
		$this->limits( [ 'max_ratio' => 10, 'ratio_threshold_bytes' => 0 ] );
		$this->makeZip( 'wp-content/z.zip', [ 'bomb.txt' => str_repeat( 'a', 100000 ) ] );

		$this->assertError( 'archive_ratio_exceeded', 413, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' ) );
		$this->assertDirectoryDoesNotExist( ABSPATH . 'wp-content/out' );
	}

	public function testDefaultLimitsAllowNormalArchives(): void
	{
		// 100 KB of one repeated byte has a huge ratio but is under the 1 MiB ratio threshold.
		$this->makeZip( 'wp-content/z.zip', [ 'log.txt' => str_repeat( 'a', 100000 ) ] );

		$this->assertInstanceOf( ExtractResultData::class, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' ) );
	}

	public function testExistingFileIsNotOverwrittenByDefault(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'out' => [ 'hello.txt' => 'old' ] ] ] );
		$this->makeZip( 'wp-content/z.zip', [ 'hello.txt' => 'new', 'other.txt' => 'other' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertError( 'target_exists', 409, $result );
		$this->assertSame( [ 'hello.txt' ], $result->get_error_data()['conflicts'] );
		$this->assertSame( 'old', file_get_contents( ABSPATH . 'wp-content/out/hello.txt' ) );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/out/other.txt' );
	}

	public function testConflictsAreReportedByTopLevelName(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'out' => [ 'a' => [ 'b' => [ 'c.txt' => 'old' ] ] ] ] ] );
		$this->makeZip( 'wp-content/z.zip', [ 'a/b/c.txt' => 'new' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertError( 'target_exists', 409, $result );
		$this->assertSame( [ 'a' ], $result->get_error_data()['conflicts'] );
	}

	public function testOverwriteReplacesExistingFiles(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'out' => [ 'hello.txt' => 'old' ] ] ] );
		$this->makeZip( 'wp-content/z.zip', [ 'hello.txt' => 'new' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out', overwrite: true );

		$this->assertInstanceOf( ExtractResultData::class, $result );
		$this->assertSame( 'new', file_get_contents( ABSPATH . 'wp-content/out/hello.txt' ) );
	}

	public function testExtractingIntoAnExistingDirectoryIsNotAConflict(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'out' => [ 'a' => [ 'keep.txt' => 'keep' ] ] ] ] );
		$this->makeZip( 'wp-content/z.zip', [ 'a/' => null, 'a/new.txt' => 'new' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertInstanceOf( ExtractResultData::class, $result );
		$this->assertSame( 'keep', file_get_contents( ABSPATH . 'wp-content/out/a/keep.txt' ) );
		$this->assertSame( 'new', file_get_contents( ABSPATH . 'wp-content/out/a/new.txt' ) );
	}

	public function testFileNeverReplacesDirectoryEvenWithOverwrite(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'out' => [ 'a' => 'i am a file' ] ] ] );
		$this->makeZip( 'wp-content/z.zip', [ 'a/b.txt' => 'nested' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out', overwrite: true );

		$this->assertError( 'target_exists', 409, $result );
		$this->assertSame( 'i am a file', file_get_contents( ABSPATH . 'wp-content/out/a' ) );
	}

	public function testDestinationThatIsAFileIsRejected(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'out' => 'file' ] ] );
		$this->makeZip( 'wp-content/z.zip', [ 'a.txt' => 'a' ] );

		$this->assertError( 'not_a_directory', 400, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' ) );
	}

	public function testNonZipFileIsRejected(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'z.zip' => 'not a zip' ] ] );

		$this->assertError( 'zip_open_failed', 422, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' ) );
	}

	public function testSymlinkInsideTheDestinationCannotRedirectEntries(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'out' => [], 'elsewhere' => [] ] ] );
		$this->symlinkOrSkip( ABSPATH . 'wp-content/elsewhere', ABSPATH . 'wp-content/out/link' );
		$this->makeZip( 'wp-content/z.zip', [ 'link/x.txt' => 'redirected' ] );

		$result = $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		$this->assertError( 'unsafe_path', 403, $result );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/elsewhere/x.txt' );
	}

	public function testDirectFilesystemUsesNoTempFile(): void
	{
		Functions\expect( 'wp_tempnam' )->never();
		$this->makeZip( 'wp-content/z.zip', [ 'a.txt' => 'a' ] );

		$this->assertInstanceOf( ExtractResultData::class, $this->service->extractArchive( '/wp-content/z.zip', '/wp-content/out' ) );
	}

	/**
	 * @return array<string, array{0: array<string, string|null>|string, 1: string|null}>
	 */
	public static function tempFileCases(): array
	{
		return [
			'success'           => [ [ 'a.txt' => 'a' ], null ],
			'unsafe entry'      => [ [ '../evil.txt' => 'evil' ], 'unsafe_archive_entry' ],
			'not a zip'         => [ 'not a zip', 'zip_open_failed' ],
		];
	}

	/**
	 * @param array<string, string|null>|string $zip Entries, or raw file content.
	 */
	#[DataProvider( 'tempFileCases' )]
	public function testTempFileIsRemovedForNonDirectFilesystems( array|string $zip, ?string $errorCode ): void
	{
		$wpfs = new class extends WP_Filesystem_Direct {
			public function __construct()
			{
				parent::__construct();
				$this->method = 'ftpext';
			}
		};

		$temp_files = [];

		Functions\when( 'wp_tempnam' )->alias(
			static function () use ( &$temp_files ): string {
				$temp_files[] = $file = tempnam( FE_TESTS_RUN_DIR, 'zip' );
				return $file;
			}
		);

		if ( is_array( $zip ) ) {
			$this->makeZip( 'wp-content/z.zip', $zip );
		} else {
			$this->makeTree( [ 'wp-content' => [ 'z.zip' => $zip ] ] );
		}

		$result = ( new FileSystemService( $wpfs ) )->extractArchive( '/wp-content/z.zip', '/wp-content/out' );

		if ( $errorCode === null ) {
			$this->assertInstanceOf( ExtractResultData::class, $result );
			$this->assertSame( 'a', file_get_contents( ABSPATH . 'wp-content/out/a.txt' ) );
		} else {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( $errorCode, $result->get_error_code() );
		}

		$this->assertCount( 1, $temp_files );
		$this->assertFileDoesNotExist( $temp_files[0] );
	}

	/**
	 * Build a zip under `ABSPATH`.
	 *
	 * @param string                     $wpRel   Zip path relative to `ABSPATH`.
	 * @param array<string, string|null> $entries Entry name => content, or null for a directory entry.
	 */
	private function makeZip( string $wpRel, array $entries ): void
	{
		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( ABSPATH . $wpRel, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );

		foreach ( $entries as $name => $content ) {
			$ok = $content === null ? $zip->addEmptyDir( (string) $name ) : $zip->addFromString( (string) $name, $content );
			$this->assertTrue( $ok, "Could not add zip entry $name" );
		}

		$this->assertTrue( $zip->close() );
	}

	/**
	 * @param array<string, int|float> $limits
	 */
	private function limits( array $limits ): void
	{
		Filters\expectApplied( 'file_explorer_extract_limits' )
			->once()
			->andReturnUsing( static fn ( array $defaults ): array => array_merge( $defaults, $limits ) );
	}

	private function assertError( string $code, int $status, mixed $result ): void
	{
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code(), (string) $result->get_error_message() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
		$this->assertNoAbsolutePath( $result );
	}

	private function symlinkOrSkip( string $target, string $link ): void
	{
		$target = PHP_OS_FAMILY === 'Windows' ? str_replace( '/', '\\', $target ) : $target;
		$link   = PHP_OS_FAMILY === 'Windows' ? str_replace( '/', '\\', $link ) : $link;

		$created = @symlink( $target, $link );

		// Windows without admin rights: a directory junction behaves the same for `realpath()`.
		if ( ! $created && PHP_OS_FAMILY === 'Windows' && is_dir( $target ) ) {
			exec( 'mklink /J ' . escapeshellarg( $link ) . ' ' . escapeshellarg( $target ) . ' 2>NUL', $output, $code );
			$created = $code === 0 && is_dir( $link );
		}

		if ( ! $created ) {
			$this->markTestSkipped( 'Cannot create symlinks here (on Windows this needs admin rights or Developer Mode).' );
		}

		$this->links[] = $link;

		clearstatcache( true );
	}
}
