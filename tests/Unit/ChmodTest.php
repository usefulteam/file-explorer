<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_Filesystem_Direct;
use WP_REST_Request;

/**
 * Task 08: chmod validates modes strictly, walks recursive trees itself with separate file and
 * directory modes, and reports the permissions read back from the filesystem.
 */
final class ChmodTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );

		$this->makeTree( [
			'wp-content' => [
				'x.txt' => 'x',
				'd'     => [
					'a.txt' => 'a',
					'sub'   => [ 'b.txt' => 'b' ],
				],
			],
		] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function validModes(): array
	{
		return [
			'three digits'      => [ '755' ],
			'with leading zero' => [ '0755' ],
			'file mode'         => [ '0644' ],
		];
	}

	#[DataProvider( 'validModes' )]
	public function testValidModesAreAccepted( string $mode ): void
	{
		$fs     = $this->recordingFs( passThrough: false );
		$result = ( new FileSystemService( $fs ) )->chmod( '/wp-content/x.txt', $mode );

		$this->assertInstanceOf( FsItemData::class, $result );
		$this->assertSame( [ ABSPATH . 'wp-content/x.txt' => octdec( $mode ) ], $fs->chmods );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function invalidModes(): array
	{
		return [
			'single digit'         => [ '9' ],
			'non-octal digits'     => [ '0888' ],
			'letter in the middle' => [ '7a5' ],
			'setuid'               => [ '4755' ],
			'setgid'               => [ '2755' ],
			'sticky'               => [ '1777' ],
			'empty'                => [ '' ],
			'letters'              => [ 'abc' ],
			'trailing newline'     => [ "755\n" ],
			'too long'             => [ '00755' ],
		];
	}

	#[DataProvider( 'invalidModes' )]
	public function testInvalidModesAreRefusedEchoingTheInput( string $mode ): void
	{
		$fs      = $this->recordingFs( passThrough: false );
		$service = new FileSystemService( $fs );

		foreach ( [ 'mode', 'file_mode', 'dir_mode' ] as $param ) {
			$result = match ( $param ) {
				'mode'      => $service->chmod( '/wp-content/x.txt', $mode ),
				'file_mode' => $service->chmod( '/wp-content/d', '0755', recursive: true, fileMode: $mode ),
				'dir_mode'  => $service->chmod( '/wp-content/d', '0755', recursive: true, dirMode: $mode ),
			};

			$this->assertInstanceOf( WP_Error::class, $result, $param );
			$this->assertSame( 'invalid_permission', $result->get_error_code(), $param );
			$this->assertSame( [ 'status' => 400 ], $result->get_error_data(), $param );
			$this->assertStringContainsString( "\"$mode\"", $result->get_error_message(), $param );
		}

		$response = ( new FileSystemController( $service ) )->chmod( $this->request( [ 'path' => '/wp-content/x.txt', 'mode' => $mode ] ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertNoAbsolutePath( $response );
		$this->assertSame( [], $fs->chmods, 'Nothing was changed.' );
	}

	public function testRecursiveChmodGivesFilesAndDirectoriesTheirOwnModes(): void
	{
		$fs     = $this->recordingFs();
		$result = ( new FileSystemService( $fs ) )->chmod( '/wp-content/d', recursive: true, fileMode: '0640', dirMode: '0750' );

		$this->assertInstanceOf( FsItemData::class, $result );
		$this->assertSame( 'd', $result->type );

		$expected = [
			ABSPATH . 'wp-content/d'           => 0750,
			ABSPATH . 'wp-content/d/a.txt'     => 0640,
			ABSPATH . 'wp-content/d/sub'       => 0750,
			ABSPATH . 'wp-content/d/sub/b.txt' => 0640,
		];

		ksort( $fs->chmods );
		$this->assertSame( $expected, $fs->chmods );

		if ( PHP_OS_FAMILY === 'Windows' ) {
			return; // chmod() only toggles the read-only flag on Windows.
		}

		clearstatcache();

		foreach ( $expected as $path => $mode ) {
			$this->assertSame( $mode, fileperms( $path ) & 0o777, $path );
		}
	}

	public function testRecursiveDefaults(): void
	{
		$fs = $this->recordingFs( passThrough: false );

		( new FileSystemService( $fs ) )->chmod( '/wp-content/d', '0750', recursive: true );

		$this->assertSame( 0750, $fs->chmods[ ABSPATH . 'wp-content/d' ], 'mode is the default dir_mode' );
		$this->assertSame( 0750, $fs->chmods[ ABSPATH . 'wp-content/d/sub' ] );
		$this->assertSame( FS_CHMOD_FILE, $fs->chmods[ ABSPATH . 'wp-content/d/a.txt' ], 'files never get mode' );

		$fs = $this->recordingFs( passThrough: false );

		( new FileSystemService( $fs ) )->chmod( '/wp-content/d', recursive: true );

		$this->assertSame( FS_CHMOD_DIR, $fs->chmods[ ABSPATH . 'wp-content/d' ] );
		$this->assertSame( FS_CHMOD_FILE, $fs->chmods[ ABSPATH . 'wp-content/d/sub/b.txt' ] );
	}

	public function testRecursiveOnAFileUsesMode(): void
	{
		$fs = $this->recordingFs( passThrough: false );

		( new FileSystemService( $fs ) )->chmod( '/wp-content/x.txt', '0600', recursive: true, fileMode: '0640' );

		$this->assertSame( [ ABSPATH . 'wp-content/x.txt' => 0600 ], $fs->chmods );
	}

	public function testRecursiveChmodSkipsSymlinks(): void
	{
		$this->makeTree( [ 'outside-target' => [ 'secret.txt' => 's' ] ], FE_TESTS_RUN_DIR );

		if ( ! @symlink( FE_TESTS_RUN_DIR . '/outside-target', ABSPATH . 'wp-content/d/link' ) ) {
			$this->markTestSkipped( 'Cannot create symlinks here.' );
		}

		$fs     = $this->recordingFs( passThrough: false );
		$result = ( new FileSystemService( $fs ) )->chmod( '/wp-content/d', recursive: true, fileMode: '0640', dirMode: '0750' );

		$this->assertInstanceOf( FsItemData::class, $result );
		$this->assertArrayNotHasKey( ABSPATH . 'wp-content/d/link', $fs->chmods );
		$this->assertArrayNotHasKey( ABSPATH . 'wp-content/d/link/secret.txt', $fs->chmods );
		$this->assertCount( 4, $fs->chmods );
	}

	public function testRecursiveChmodOfATreeWithAProtectedNameChangesNothing(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'd' => [ 'sub' => [ '.htaccess' => 'Deny from all' ] ] ] ] );

		$fs     = $this->recordingFs( passThrough: false );
		$result = ( new FileSystemService( $fs ) )->chmod( '/wp-content/d', recursive: true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'protected_path', $result->get_error_code() );
		$this->assertSame( [], $fs->chmods );
	}

	public function testResponseIsReadBackFromTheFilesystem(): void
	{
		$service = new FileSystemService( $GLOBALS['wp_filesystem'] );

		$response = ( new FileSystemController( $service ) )->chmod( $this->request( [ 'path' => '/wp-content/d', 'mode' => '0750' ] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNoAbsolutePath( $response );

		$item = $response->get_data()->data;

		clearstatcache();

		$this->assertSame( 'd', $item->type );
		$this->assertNull( $item->size, 'No size for directories.' );
		$this->assertSame( '/wp-content/d', $item->wppath );
		$this->assertSame( substr( sprintf( '%o', fileperms( ABSPATH . 'wp-content/d' ) ), -4 ), $item->permsn );
		$this->assertSame( filemtime( ABSPATH . 'wp-content/d' ), $item->lastmodunix );

		$file = $service->chmod( '/wp-content/x.txt', '0640' );

		$this->assertSame( 'f', $file->type );
		$this->assertSame( 1, $file->size );

		if ( PHP_OS_FAMILY !== 'Windows' ) {
			$this->assertSame( '0750', $item->permsn );
			$this->assertSame( '0640', $file->permsn );
		}
	}

	public function testSafetyFloorRefusesLockoutModesUnlessForced(): void
	{
		$fs      = $this->recordingFs( passThrough: false );
		$service = new FileSystemService( $fs );

		$refused = [
			'file without owner read'        => $service->chmod( '/wp-content/x.txt', '0200' ),
			'file 000'                       => $service->chmod( '/wp-content/x.txt', '000' ),
			'dir without owner execute'      => $service->chmod( '/wp-content/d', '0600' ),
			'recursive dir_mode'             => $service->chmod( '/wp-content/d', recursive: true, dirMode: '0644' ),
			'recursive file_mode'            => $service->chmod( '/wp-content/d', recursive: true, fileMode: '0044' ),
		];

		foreach ( $refused as $case => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $case );
			$this->assertSame( 'unsafe_permission', $result->get_error_code(), $case );
			$this->assertSame( 400, $result->get_error_data()['status'], $case );
		}

		$this->assertSame( [], $fs->chmods );

		$this->assertInstanceOf( FsItemData::class, $service->chmod( '/wp-content/x.txt', '0200', force: true ) );
		$this->assertSame( [ ABSPATH . 'wp-content/x.txt' => 0200 ], $fs->chmods );

		// A file may lose execute (it never needs it).
		$this->assertInstanceOf( FsItemData::class, $service->chmod( '/wp-content/x.txt', '0400' ) );
	}

	public function testModeIsRequiredWhenNotRecursive(): void
	{
		$service = new FileSystemService( $this->recordingFs( passThrough: false ) );

		$result = $service->chmod( '/wp-content/x.txt' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'mode_required', $result->get_error_code() );

		$this->assertInstanceOf( FsItemData::class, $service->chmod( '/wp-content/d', dirMode: '0755' ) );
	}

	public function testFailedRecursiveChmodReportsWpRelativePaths(): void
	{
		$fs = new class() extends WP_Filesystem_Direct {
			public function chmod( $file, $mode = false, $recursive = false ) {
				return ! str_ends_with( (string) $file, 'b.txt' );
			}
		};

		$result = ( new FileSystemService( $fs ) )->chmod( '/wp-content/d', recursive: true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'chmod_failed', $result->get_error_code() );
		$this->assertSame( [ '/wp-content/d/sub/b.txt' ], $result->get_error_data()['failed'] );
		$this->assertNoAbsolutePath( $result );
	}

	/**
	 * A direct filesystem that records `chmod()` calls (path => mode) and optionally applies them.
	 */
	private function recordingFs( bool $passThrough = true ): WP_Filesystem_Direct
	{
		return new class( $passThrough ) extends WP_Filesystem_Direct {
			/** @var array<string, int|false> */
			public array $chmods = [];

			public function __construct( private bool $passThrough )
			{
				parent::__construct();
			}

			public function chmod( $file, $mode = false, $recursive = false )
			{
				$this->chmods[ wp_normalize_path( $file ) ] = $mode;

				return $this->passThrough ? parent::chmod( $file, $mode, $recursive ) : true;
			}
		};
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request( array $params ): WP_REST_Request
	{
		return new WP_REST_Request( 'PATCH', '/file-explorer/v1/files/chmod', $params );
	}
}
