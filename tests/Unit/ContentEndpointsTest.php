<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Dto\DownloadData;
use Usefulteam\FileExplorer\Modules\Fs\Services\DownloadStreamer;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Creating directories, reading and writing text files, and downloads.
 */
final class ContentEndpointsTest extends TestCase
{
	/** @var string[] Capabilities the current user lacks. */
	private array $missingCaps = [];

	private FileSystemController $controller;

	protected function setUp(): void
	{
		parent::setUp();

		$this->missingCaps = [];

		Functions\when( 'current_user_can' )->alias( fn ( string $cap ): bool => ! in_array( $cap, $this->missingCaps, true ) );

		$this->makeTree( [
			'index.php'     => "<?php\n",
			'wp-config.php' => 'SECRET',
			'wp-admin'      => [ 'about.txt' => 'core' ],
			'wp-content'    => [
				'a.txt'         => 'héllo',
				'plugin.php'    => '<?php // code',
				'binary.txt'    => "a\0b",
				'latin1.txt'    => "caf\xE9",
				'.env'          => 'SECRET',
				'.env.local'    => 'SECRET',
				'page.html'     => '<script>1</script>',
				'pic.SVG'       => '<svg/>',
				'dir'           => [ 'inner.txt' => 'inner' ],
			],
		] );

		$this->controller = new FileSystemController( new FileSystemService( $GLOBALS['wp_filesystem'] ) );
	}

	/**
	 * @return array<string, array{0: string, 1: int}>
	 */
	public static function refusedNewPaths(): array
	{
		return [
			'missing path'        => [ '', 400 ],
			'traversal'           => [ '/wp-content/../../evil', 403 ],
			'root'                => [ '/', 403 ],
			'inside wp-admin'     => [ '/wp-admin/new', 403 ],
			'htaccess'            => [ '/wp-content/.htaccess', 403 ],
			'PHP'                 => [ '/wp-content/shell.php', 403 ],
			'hidden PHP'          => [ '/wp-content/shell.php.txt', 403 ],
			'existing file'       => [ '/wp-content/a.txt', 409 ],
			'existing directory'  => [ '/wp-content/dir', 409 ],
			'missing parent'      => [ '/wp-content/nope/new', 404 ],
			'parent is a file'    => [ '/wp-content/a.txt/new', 404 ],
			'secret'              => [ '/wp-content/dir/.env', 403 ],
		];
	}

	#[DataProvider( 'refusedNewPaths' )]
	public function testCreatingIsRefused( string $path, int $status ): void
	{
		$before = $this->snapshot();

		foreach ( [ 'createDirectory', 'createContent' ] as $method ) {
			$response = $this->call( $method, [ 'path' => $path, 'content' => 'x' ] );

			$this->assertSame( $status, $response->get_status(), $method );
			$this->assertFalse( $response->get_data()->success );
		}

		$this->assertSame( $before, $this->snapshot() );
	}

	public function testCreatesADirectory(): void
	{
		$response = $this->call( 'createDirectory', [ 'path' => '/wp-content/new dir' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '/wp-content/new dir', $response->get_data()->data->wppath );
		$this->assertSame( 'd', $response->get_data()->data->type );
		$this->assertDirectoryExists( ABSPATH . 'wp-content/new dir' );
	}

	public function testCreatesATextFile(): void
	{
		$response = $this->call( 'createContent', [ 'path' => '/wp-content/new.txt', 'content' => 'ünï' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '/wp-content/new.txt', $response->get_data()->data->wppath );
		$this->assertSame( 'ünï', file_get_contents( ABSPATH . 'wp-content/new.txt' ) );

		$this->assertSame( 200, $this->call( 'createContent', [ 'path' => '/wp-content/empty.txt' ] )->get_status() );
		$this->assertSame( '', file_get_contents( ABSPATH . 'wp-content/empty.txt' ) );
	}

	public function testReadsText(): void
	{
		$data = $this->call( 'readContent', [ 'path' => '/wp-content/a.txt' ] )->get_data()->data;

		$this->assertSame( 'héllo', $data->content );
		$this->assertSame( '/wp-content/a.txt', $data->wppath );
		$this->assertSame( 6, $data->size );
		$this->assertTrue( $data->editable );
	}

	public function testPhpAndCoreFilesAreReadableButNotEditable(): void
	{
		foreach ( [ '/wp-content/plugin.php', '/index.php', '/wp-admin/about.txt' ] as $path ) {
			$read = $this->call( 'readContent', [ 'path' => $path ] );

			$this->assertSame( 200, $read->get_status(), $path );
			$this->assertFalse( $read->get_data()->data->editable, $path );

			$before = $this->snapshot();

			$this->assertSame( 403, $this->call( 'saveContent', [ 'path' => $path, 'content' => 'x' ] )->get_status(), $path );
			$this->assertSame( $before, $this->snapshot() );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: int}>
	 */
	public static function unreadablePaths(): array
	{
		return [
			'missing path'      => [ '', 400 ],
			'traversal'         => [ '/../outside.txt', 403 ],
			'directory'         => [ '/wp-content/dir', 400 ],
			'missing file'      => [ '/wp-content/nope.txt', 404 ],
			'wp-config.php'     => [ '/wp-config.php', 403 ],
			'case variant'      => [ '/WP-CONFIG.PHP', 403 ],
			'missing wp-config' => [ '/wp-content/wp-config.php.bak', 403 ],
			'.env'              => [ '/wp-content/.env', 403 ],
			'.env.local'        => [ '/wp-content/.env.local', 403 ],
		];
	}

	#[DataProvider( 'unreadablePaths' )]
	public function testReadingAndDownloadingAreRefused( string $path, int $status ): void
	{
		foreach ( [ 'readContent', 'download' ] as $method ) {
			$response = $this->call( $method, [ 'path' => $path ] );

			$this->assertSame( $status, $response->get_status(), $method );
			$this->assertStringNotContainsString( 'SECRET', (string) json_encode( $response->get_data() ) );
		}
	}

	public function testBinaryFilesAreNotReadAsText(): void
	{
		$this->assertSame( 422, $this->call( 'readContent', [ 'path' => '/wp-content/binary.txt' ] )->get_status() );
		$this->assertSame( 422, $this->call( 'readContent', [ 'path' => '/wp-content/latin1.txt' ] )->get_status() );
	}

	public function testTextLimitAppliesToReadingAndWriting(): void
	{
		Filters\expectApplied( 'file_explorer_max_text_bytes' )->andReturn( 6 );

		$this->assertSame( 200, $this->call( 'readContent', [ 'path' => '/wp-content/a.txt' ] )->get_status() );
		$this->assertSame( 413, $this->call( 'readContent', [ 'path' => '/wp-content/plugin.php' ] )->get_status() );
		$this->assertSame( 413, $this->call( 'saveContent', [ 'path' => '/wp-content/a.txt', 'content' => '1234567' ] )->get_status() );
		$this->assertSame( 413, $this->call( 'createContent', [ 'path' => '/wp-content/n.txt', 'content' => '1234567' ] )->get_status() );
		$this->assertSame( 'héllo', file_get_contents( ABSPATH . 'wp-content/a.txt' ) );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/n.txt' );
	}

	public function testInvalidLimitFallsBackToTheDefault(): void
	{
		Filters\expectApplied( 'file_explorer_max_text_bytes' )->andReturn( 'lots' );

		$this->assertSame( 200, $this->call( 'readContent', [ 'path' => '/wp-content/a.txt' ] )->get_status() );
	}

	public function testSavesTextAndKeepsPermissions(): void
	{
		$file = ABSPATH . 'wp-content/a.txt';

		chmod( $file, 0640 );
		clearstatcache();

		$perms    = fileperms( $file );
		$before   = array_keys( $this->snapshot() );
		$response = $this->call( 'saveContent', [ 'path' => '/wp-content/a.txt', 'content' => 'new' ] );

		clearstatcache();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 3, $response->get_data()->data->size );
		$this->assertSame( 'new', file_get_contents( $file ) );
		$this->assertSame( $perms, fileperms( $file ) );
		$this->assertSame( $before, array_keys( $this->snapshot() ), 'No temporary file is left.' );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: int}>
	 */
	public static function refusedSaves(): array
	{
		return [
			'missing content'   => [ [ 'path' => '/wp-content/a.txt' ], 400 ],
			'content no string' => [ [ 'path' => '/wp-content/a.txt', 'content' => [ 'x' ] ], 400 ],
			'NUL in content'    => [ [ 'path' => '/wp-content/a.txt', 'content' => "a\0" ], 400 ],
			'not UTF-8'         => [ [ 'path' => '/wp-content/a.txt', 'content' => "\xE9" ], 400 ],
			'missing file'      => [ [ 'path' => '/wp-content/nope.txt', 'content' => 'x' ], 404 ],
			'directory'         => [ [ 'path' => '/wp-content/dir', 'content' => 'x' ], 400 ],
			'secret'            => [ [ 'path' => '/wp-content/.env', 'content' => 'x' ], 403 ],
			'wp-config.php'     => [ [ 'path' => '/wp-config.php', 'content' => 'x' ], 403 ],
			'traversal'         => [ [ 'path' => '/../a.txt', 'content' => 'x' ], 403 ],
		];
	}

	/**
	 * @param array<string, mixed> $params
	 */
	#[DataProvider( 'refusedSaves' )]
	public function testSavingIsRefused( array $params, int $status ): void
	{
		$before = $this->snapshot();

		$this->assertSame( $status, $this->call( 'saveContent', $params )->get_status() );
		$this->assertSame( $before, $this->snapshot() );
	}

	public function testReadOnlyFileIsNotReplaced(): void
	{
		$file = ABSPATH . 'wp-content/a.txt';

		chmod( $file, 0444 );
		clearstatcache();

		if ( is_writable( $file ) ) {
			chmod( $file, 0644 );
			$this->markTestSkipped( 'Runs as root.' );
		}

		$read = $this->call( 'readContent', [ 'path' => '/wp-content/a.txt' ] );
		$save = $this->call( 'saveContent', [ 'path' => '/wp-content/a.txt', 'content' => 'new' ] );

		chmod( $file, 0644 );

		$this->assertFalse( $read->get_data()->data->editable );
		$this->assertSame( 500, $save->get_status() );
		$this->assertSame( 'héllo', file_get_contents( $file ) );
	}

	/**
	 * `notes.txt` may be a link to `x.php`, and `VERYLO~1.SHT` another name of `verylongname.shtml`.
	 */
	public function testAliasOfABlockedFileCannotBeSaved(): void
	{
		$this->makeTree( [ 'verylongname.shtml' => 'old', 'target.php' => 'old' ], ABSPATH . 'wp-content' );

		$aliases = [ '/wp-content/VERYLO~1.SHT' => 'verylongname.shtml' ];

		if ( @symlink( ABSPATH . 'wp-content/target.php', ABSPATH . 'wp-content/link.txt' ) ) {
			$aliases['/wp-content/link.txt'] = 'target.php';
		}

		$aliases = array_filter( $aliases, static fn ( string $path ): bool => file_exists( ABSPATH . $path ), ARRAY_FILTER_USE_KEY );

		if ( $aliases === [] ) {
			$this->markTestSkipped( 'Neither symlinks nor short names are available.' );
		}

		foreach ( $aliases as $path => $name ) {
			$this->assertFalse( $this->call( 'readContent', [ 'path' => $path ] )->get_data()->data->editable, $path );
			$this->assertSame( 403, $this->call( 'saveContent', [ 'path' => $path, 'content' => 'new' ] )->get_status(), $path );
			$this->assertSame( 'old', file_get_contents( ABSPATH . "wp-content/$name" ) );
		}
	}

	public function testUnlimitedTextSizeDoesNotOverflow(): void
	{
		Filters\expectApplied( 'file_explorer_max_text_bytes' )->andReturn( PHP_INT_MAX );

		$this->assertSame( 200, $this->call( 'readContent', [ 'path' => '/wp-content/a.txt' ] )->get_status() );
	}

	public function testChangesMadeSinceReadingAreNotOverwritten(): void
	{
		$file  = ABSPATH . 'wp-content/a.txt';
		$mtime = $this->call( 'readContent', [ 'path' => '/wp-content/a.txt' ] )->get_data()->data->lastmodunix;

		file_put_contents( $file, 'theirs' );
		touch( $file, $mtime + 5 );
		clearstatcache();

		// Not $mtime + 5: Patchwork adds a second to the times that tests see.
		$changed = filemtime( $file );

		$save = [ 'path' => '/wp-content/a.txt', 'content' => 'mine' ];

		$this->assertSame( 409, $this->call( 'saveContent', [ ...$save, 'lastmodunix' => $mtime ] )->get_status() );
		$this->assertSame( 'theirs', file_get_contents( $file ) );

		$this->assertSame( 200, $this->call( 'saveContent', [ ...$save, 'lastmodunix' => $changed ] )->get_status() );
		$this->assertSame( 200, $this->call( 'saveContent', $save )->get_status() );
		$this->assertSame( 'mine', file_get_contents( $file ) );
	}

	public function testNewNameCannotBeAHiddenStream(): void
	{
		if ( PHP_OS_FAMILY !== 'Windows' ) {
			$this->markTestSkipped( 'Only Windows has NTFS streams.' );
		}

		foreach ( [ 'createDirectory', 'createContent' ] as $method ) {
			$this->assertSame( 400, $this->call( $method, [ 'path' => '/wp-content/a.txt:hidden', 'content' => 'x' ] )->get_status(), $method );
		}
	}

	public function testSavingAlsoNeedsTheDeleteCapability(): void
	{
		Filters\expectApplied( 'file_explorer_capability' )->andReturnUsing(
			static fn ( string $cap, string $operation ): string => $operation === 'delete' ? 'can_delete' : $cap
		);

		$this->missingCaps = [ 'can_delete' ];

		$this->assertFalse( $this->call( 'readContent', [ 'path' => '/wp-content/a.txt' ] )->get_data()->data->editable );
		$this->assertSame( 403, $this->call( 'saveContent', [ 'path' => '/wp-content/a.txt', 'content' => 'x' ] )->get_status() );
		$this->assertSame( 200, $this->call( 'createContent', [ 'path' => '/wp-content/n.txt', 'content' => 'x' ] )->get_status() );
		$this->assertSame( 'héllo', file_get_contents( ABSPATH . 'wp-content/a.txt' ) );
	}

	public function testLinkedDirectoryCannotLeadOutOfTheRoot(): void
	{
		$outside = sys_get_temp_dir() . '/fe-outside-' . getmypid();

		@mkdir( $outside );
		file_put_contents( "$outside/x.txt", 'OUTSIDE' );

		try {
			$this->linkDirOrSkip( $outside, ABSPATH . 'wp-content/link' );

			foreach ( [ 'readContent', 'download', 'saveContent' ] as $method ) {
				$this->assertSame( 403, $this->call( $method, [ 'path' => '/wp-content/link/x.txt', 'content' => 'x' ] )->get_status(), $method );
			}

			foreach ( [ 'createDirectory', 'createContent' ] as $method ) {
				$this->assertSame( 403, $this->call( $method, [ 'path' => '/wp-content/link/new' ] )->get_status(), $method );
			}

			$this->assertSame( 'OUTSIDE', file_get_contents( "$outside/x.txt" ) );
			$this->assertFileDoesNotExist( "$outside/new" );
		} finally {
			unlink( "$outside/x.txt" );
			rmdir( $outside );
		}
	}

	public function testDownloadStreamsOnlyItsOwnResponse(): void
	{
		$serve = null;

		Functions\when( 'add_filter' )->alias( static function ( string $hook, callable $callback ) use ( &$serve ): bool {
			$serve = $callback;

			return true;
		} );

		$request  = new WP_REST_Request( 'HEAD', '', [ 'path' => '/wp-content/plugin.php', 'inline' => true ] );
		$response = $this->controller->download( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $response->get_data() );
		$this->assertStringNotContainsString( basename( rtrim( ABSPATH, '/\\' ) ), implode( ' ', $response->get_headers() ) );
		$this->assertIsCallable( $serve );
		$this->assertFalse( $serve( false, new WP_REST_Response(), $request ) );

		// HEAD: handled, without a body.
		$this->expectOutputString( '' );
		$this->assertTrue( $serve( false, $response, $request ) );
	}

	public function testDownloadUsesTheRangeHeader(): void
	{
		$request = new WP_REST_Request( 'GET', '', [ 'path' => '/wp-content/plugin.php' ] );
		$request->set_header( 'Range', 'bytes=0-4' );

		$response = $this->controller->download( $request );

		$this->assertSame( 206, $response->get_status() );
		$this->assertSame( 'bytes 0-4/13', $response->get_headers()['Content-Range'] );
	}

	/**
	 * @return array<string, array{0: string|null, 1: int, 2: string}>
	 */
	public static function ranges(): array
	{
		return [
			'none'           => [ null, 200, '0123456789' ],
			'first bytes'    => [ 'bytes=0-3', 206, '0123' ],
			'open end'       => [ 'bytes=7-', 206, '789' ],
			'last bytes'     => [ 'bytes=-2', 206, '89' ],
			'suffix too big' => [ 'bytes=-99', 206, '0123456789' ],
			'end too big'    => [ 'bytes=8-99', 206, '89' ],
			'past the end'   => [ 'bytes=10-', 416, '' ],
			'empty suffix'   => [ 'bytes=-0', 416, '' ],
			'reversed'       => [ 'bytes=5-2', 200, '0123456789' ],
			'several'        => [ 'bytes=0-1,3-4', 200, '0123456789' ],
			'other unit'     => [ 'lines=0-1', 200, '0123456789' ],
		];
	}

	#[DataProvider( 'ranges' )]
	public function testRanges( ?string $range, int $status, string $body ): void
	{
		$streamer = $this->streamer( 'data.bin', '0123456789', range: $range );

		$this->assertSame( $status, $streamer->status );
		$this->assertSame( (string) strlen( $body ), $streamer->headers['Content-Length'] );
		$this->assertSame( $body, $this->bodyOf( $streamer ) );
	}

	public function testRangeIsIgnoredWhenTheFileChanged(): void
	{
		$etag = $this->streamer( 'data.bin', '0123456789' )->headers['ETag'];

		$this->assertSame( 206, $this->streamer( 'data.bin', '0123456789', range: 'bytes=0-1', ifRange: $etag )->status );
		$this->assertSame( 200, $this->streamer( 'data.bin', '0123456789', range: 'bytes=0-1', ifRange: '"old"' )->status );
	}

	public function testOnlyMediaIsShownInline(): void
	{
		$svg = $this->streamer( 'pic.SVG', '<svg/>', inline: true )->headers;

		$this->assertSame( 'image/svg+xml', $svg['Content-Type'] );
		$this->assertStringStartsWith( 'inline;', $svg['Content-Disposition'] );
		$this->assertStringContainsString( 'sandbox', $svg['Content-Security-Policy'] );
		$this->assertStringNotContainsString( 'allow-scripts', $svg['Content-Security-Policy'] );

		foreach ( [ 'page.html', 'x.php', 'x.xml', 'x.js', 'x.pdf', 'noext' ] as $name ) {
			$headers = $this->streamer( $name, 'x', inline: true )->headers;

			$this->assertSame( 'application/octet-stream', $headers['Content-Type'], $name );
			$this->assertStringStartsWith( 'attachment;', $headers['Content-Disposition'], $name );
			$this->assertSame( 'nosniff', $headers['X-Content-Type-Options'], $name );
		}

		$this->assertStringStartsWith( 'attachment;', $this->streamer( 'a.png', 'x' )->headers['Content-Disposition'] );
	}

	public function testFileNameCannotInjectHeaders(): void
	{
		$streamer = new DownloadStreamer( new DownloadData( file: '/x', name: "a\"\r\nX: é.txt", size: 0, mtime: 1 ) );

		$this->assertSame(
			"attachment; filename=\"a___X: __.txt\"; filename*=UTF-8''a%22%0D%0AX%3A%20%C3%A9.txt",
			$streamer->headers['Content-Disposition']
		);
	}

	private function streamer( string $name, string $content, bool $inline = false, ?string $range = null, ?string $ifRange = null ): DownloadStreamer
	{
		$file = ABSPATH . $name;

		file_put_contents( $file, $content );

		return new DownloadStreamer(
			new DownloadData( file: $file, name: $name, size: strlen( $content ), mtime: 1000 ),
			$inline,
			$range,
			$ifRange,
		);
	}

	private function bodyOf( DownloadStreamer $streamer ): string
	{
		$body = '';

		$streamer->output( static function ( string $chunk ) use ( &$body ): bool {
			$body .= $chunk;

			return true;
		} );

		return $body;
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function call( string $method, array $params ): WP_REST_Response
	{
		$response = $this->controller->$method( new WP_REST_Request( 'POST', '', $params ) );

		$this->assertNoAbsolutePath( $response );

		return $response;
	}

	/**
	 * @return array<string, string> Contents by path of everything in the root.
	 */
	private function snapshot(): array
	{
		$items = [];
		$tree  = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( ABSPATH, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $tree as $path => $info ) {
			$items[ (string) $path ] = $info->isDir() ? '' : (string) file_get_contents( (string) $path );
		}

		ksort( $items );

		return $items;
	}
}
