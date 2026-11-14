<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Usefulteam\FileExplorer\Api\ApiRoutes;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;
use WP_Filesystem_Direct;

/**
 * Task 04: the path resolver / sandbox.
 */
final class PathSandboxTest extends TestCase
{
	/** Root without trailing slash, as `resolve()` returns it. */
	private string $root;

	/** Directory next to `ABSPATH` (outside the sandbox). */
	private string $outside;

	/** Sibling of `ABSPATH` that shares its name as a prefix (`wp` vs `wp-staging`). */
	private string $sibling;

	private FileSystemService $service;

	/** @var string[] Symlinks created by the current test. */
	private array $links = [];

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );

		$this->root    = rtrim( ABSPATH, '/' );
		$this->outside = FE_TESTS_RUN_DIR . '/outside';
		$this->sibling = $this->root . '-staging';

		$this->makeTree( [
			'index.php'     => "<?php\n",
			'wp-config.php' => "<?php // secrets\n",
			'0'             => [ 'zero.txt' => '0' ],
			'wp-content'    => [
				'uploads' => [
					'a.txt' => 'hello',
				],
			],
		] );

		$this->makeTree( [ 'passwd' => 'root:x:0:0' ], $this->mkdir( $this->outside ) );
		$this->makeTree( [ 'x' => 'staging' ], $this->mkdir( $this->sibling ) );

		$this->service = new FileSystemService( $GLOBALS['wp_filesystem'] );
	}

	protected function tearDown(): void
	{
		// Remove links first: the base class' recursive delete would follow them.
		foreach ( $this->links as $link ) {
			if ( ! @unlink( $link ) ) {
				@rmdir( $link );
			}
		}

		$wpfs = new WP_Filesystem_Direct();

		foreach ( [ $this->outside, $this->sibling ] as $dir ) {
			$wpfs->delete( $dir, true );
		}

		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function hostilePaths(): array
	{
		return [
			'traversal to existing file'     => [ '/../outside/passwd' ],
			'traversal to missing file'      => [ '/../outside/new.txt' ],
			'deep traversal'                 => [ '/../../etc/passwd' ],
			'traversal after a dir'          => [ '/wp-content/../../x' ],
			'bare dot-dot'                   => [ '..' ],
			'dot then dot-dot'               => [ '/./../x' ],
			'backslash traversal'            => [ '\\..\\outside\\passwd' ],
			'literal encoded slash'          => [ 'wp-content/..%2F..' ],
			'literal encoded backslash'      => [ 'wp-content/..%5C..%5Cx' ],
			'literal encoded dots'           => [ '/%2e%2e/outside/passwd' ],
			'double encoded slash'           => [ 'wp-content/..%252F..' ],
			'NUL byte, existing prefix'      => [ "/index.php\0.txt" ],
			'NUL byte, missing target'       => [ "/wp-content/new\0.txt" ],
			'line feed'                      => [ "/wp-content/a\n.txt" ],
			'sibling with shared prefix'     => [ '/../wp-staging/x' ],
		];
	}

	#[DataProvider( 'hostilePaths' )]
	public function testResolveRejectsHostilePaths( string $path ): void
	{
		$result = $this->service->resolve( $path );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertContains( $result->get_error_data()['status'] ?? null, [ 400, 403 ] );
	}

	public function testTraversalAboveRootIsForbiddenNotClamped(): void
	{
		$result = $this->service->resolve( '/../../etc/passwd' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'unsafe_path', $result->get_error_code() );
		$this->assertSame( [ 'status' => 403 ], $result->get_error_data() );
	}

	public function testControlCharactersAreABadRequest(): void
	{
		$result = $this->service->resolve( "/wp-content/new\0.txt" );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_path', $result->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $result->get_error_data() );
	}

	public function testDotDotInsideTheRootIsResolved(): void
	{
		$this->assertSame(
			ABSPATH . 'wp-content/uploads/a.txt',
			$this->service->resolve( '/wp-content/uploads/../uploads/a.txt' )
		);

		$this->assertSame(
			ABSPATH . 'wp-content/new.txt',
			$this->service->resolve( 'wp-content/./uploads/../new.txt' )
		);
	}

	public function testBackslashesAreSeparators(): void
	{
		$this->assertSame( ABSPATH . 'wp-content/uploads/a.txt', $this->service->resolve( '\\wp-content\\uploads\\a.txt' ) );
	}

	#[DataProvider( 'rootPaths' )]
	public function testRootPathsResolveToTheRoot( string $path ): void
	{
		$this->assertSame( $this->root, $this->service->resolve( $path ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function rootPaths(): array
	{
		return [
			'slash'          => [ '/' ],
			'empty'          => [ '' ],
			'dot'            => [ '.' ],
			'dir and back'   => [ '/wp-content/..' ],
			'many slashes'   => [ '///' ],
		];
	}

	public function testDirectoryNamedZeroIsNotTheRoot(): void
	{
		$this->assertSame( ABSPATH . '0', $this->service->resolve( '/0' ) );
		$this->assertSame( ABSPATH . '0', $this->service->resolve( '0' ) );

		$result = $this->service->list( '0' );

		$this->assertNotInstanceOf( WP_Error::class, $result );
		$this->assertSame( [ 'zero.txt' ], array_values( array_map( static fn( $item ): string => $item->name, $result->items ) ) );
	}

	#[DataProvider( 'unusualNames' )]
	public function testUnusualNamesRoundTripUnchanged( string $name ): void
	{
		$resolved = $this->service->resolve( "/wp-content/$name" );

		$this->assertSame( ABSPATH . "wp-content/$name", $resolved );
		$this->assertSame( "/wp-content/$name", $this->service->fsPathToWpPath( $resolved ) );

		// And the real operations use the exact name.
		file_put_contents( $resolved, 'x' );

		$copy = $this->service->copy( "/wp-content/$name", "/wp-content/copy of $name" );

		$this->assertNotInstanceOf( WP_Error::class, $copy );
		$this->assertSame( "/wp-content/copy of $name", $copy->wppath );
		$this->assertFileExists( ABSPATH . "wp-content/copy of $name" );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function unusualNames(): array
	{
		return [
			'percent'        => [ '100% done.txt' ],
			'double space'   => [ 'a  b.txt' ],
			'percent digits' => [ 'rate 50%25.txt' ],
			'leading dash'   => [ '-x  .txt' ],
		];
	}

	public function testSiblingDirectoryWithSharedPrefixIsRejected(): void
	{
		$this->assertFileExists( $this->sibling . '/x' );

		// Via traversal from the root…
		$this->assertInstanceOf( WP_Error::class, $this->service->resolve( '/../' . basename( $this->sibling ) . '/x' ) );

		// …and the boundary-aware prefix strip doesn't treat it as inside the root either
		// (outside paths map to null since task 10, so they can't leak into responses).
		$this->assertNull( $this->service->fsPathToWpPath( $this->sibling . '/x' ) );
	}

	public function testSiblingDirectoryIsRejectedWithExplicitBasePath(): void
	{
		// Root `{run}/wp`, sibling `{run}/wp-staging`.
		$service = new FileSystemService( $GLOBALS['wp_filesystem'], $this->root );

		$this->assertInstanceOf( WP_Error::class, $service->resolve( '/../wp-staging/x' ) );
		$this->assertInstanceOf( WP_Error::class, $service->resolve( '/../wp-staging/missing.txt' ) );
	}

	public function testNonCanonicalRootStillAcceptsPathsInside(): void
	{
		// `wp_normalize_path()` keeps the `..`, so the root string itself isn't canonical.
		$service = new FileSystemService( $GLOBALS['wp_filesystem'], FE_TESTS_RUN_DIR . '/outside/../wp' );

		$existing = $service->resolve( '/wp-content/uploads/a.txt' );
		$missing  = $service->resolve( '/wp-content/uploads/new.txt' );

		$this->assertIsString( $existing );
		$this->assertIsString( $missing );
		$this->assertSame( 'hello', file_get_contents( $existing ) );
		$this->assertSame( '/wp-content/uploads/a.txt', $service->fsPathToWpPath( ABSPATH . 'wp-content/uploads/a.txt' ) );

		$this->assertInstanceOf( WP_Error::class, $service->resolve( '/../outside/passwd' ) );
	}

	public function testFsPathToWpPathStripsOnlyALeadingRoot(): void
	{
		$base = $this->root;

		$this->assertSame( "/foo{$base}/bar", $this->service->fsPathToWpPath( $base . '/foo' . $base . '/bar' ) );
		$this->assertSame( '/', $this->service->fsPathToWpPath( $base ) );
		$this->assertSame( '/', $this->service->fsPathToWpPath( $base . '/' ) );
		$this->assertSame( '/wp-content', $this->service->fsPathToWpPath( $base . '/wp-content/' ) );
	}

	public function testSymlinkPointingOutsideIsRejectedByDefault(): void
	{
		$this->symlinkOrSkip( $this->outside, ABSPATH . 'wp-content/link' );

		$this->assertInstanceOf( WP_Error::class, $this->service->resolve( '/wp-content/link' ) );
		$this->assertInstanceOf( WP_Error::class, $this->service->resolve( '/wp-content/link/passwd' ) );
		$this->assertInstanceOf( WP_Error::class, $this->service->resolve( '/wp-content/link/new.txt' ) );
		$this->assertInstanceOf( WP_Error::class, $this->service->resolve( '/wp-content/link/new-dir/new.txt' ) );

		// A real operation through the link must not touch the outside directory.
		$copy = $this->service->copy( '/index.php', '/wp-content/link/leak.php' );

		$this->assertInstanceOf( WP_Error::class, $copy );
		$this->assertFileDoesNotExist( $this->outside . '/leak.php' );
	}

	public function testSymlinkFileTargetOutsideIsRejected(): void
	{
		$this->symlinkOrSkip( $this->outside . '/passwd', ABSPATH . 'passwd-link', isDir: false );

		$this->assertInstanceOf( WP_Error::class, $this->service->resolve( '/passwd-link' ) );
	}

	public function testDanglingSymlinkIsRejected(): void
	{
		$this->symlinkOrSkip( $this->outside . '/does-not-exist.txt', ABSPATH . 'dangling', isDir: false );

		$this->assertInstanceOf( WP_Error::class, $this->service->resolve( '/dangling' ) );
	}

	public function testSymlinkPointingInsideIsAllowed(): void
	{
		$this->symlinkOrSkip( ABSPATH . 'wp-content/uploads', ABSPATH . 'uploads-link' );

		$this->assertSame( ABSPATH . 'uploads-link/a.txt', $this->service->resolve( '/uploads-link/a.txt' ) );
		$this->assertSame( ABSPATH . 'uploads-link/new.txt', $this->service->resolve( '/uploads-link/new.txt' ) );
	}

	public function testSymlinkEscapeCanBeAllowedWithFilter(): void
	{
		$this->symlinkOrSkip( $this->outside, ABSPATH . 'wp-content/link' );

		Filters\expectApplied( 'file_explorer_allow_symlink_escape' )
			->atLeast()->once()
			->andReturn( true );

		$this->assertSame( ABSPATH . 'wp-content/link/passwd', $this->service->resolve( '/wp-content/link/passwd' ) );
		$this->assertSame( ABSPATH . 'wp-content/link/new.txt', $this->service->resolve( '/wp-content/link/new.txt' ) );
	}

	public function testSymlinkFilterDoesNotAllowDotDotTraversal(): void
	{
		Filters\expectApplied( 'file_explorer_allow_symlink_escape' )->never();

		$this->assertInstanceOf( WP_Error::class, $this->service->resolve( '/../outside/passwd' ) );
	}

	public function testEveryPublicMethodGoesThroughTheResolver(): void
	{
		$evil = '/../outside/passwd';
		$new  = '/../outside/new.txt';
		$file = [ 'name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/x', 'size' => 1, 'error' => 0 ];

		$results = [
			'list'                 => $this->service->list( '/../outside' ),
			'rename source'        => $this->service->rename( $evil, 'renamed.txt' ),
			'delete'               => $this->service->delete( $evil ),
			'copy source'          => $this->service->copy( $evil, '/wp-content/leak.txt' ),
			'copy destination'     => $this->service->copy( '/wp-config.php', $new ),
			'move source'          => $this->service->move( $evil, '/wp-content/leak.txt' ),
			'move destination'     => $this->service->move( '/index.php', $new ),
			'upload'               => $this->service->upload( $file, '/../outside' ),
			'upload multiple'      => $this->service->uploadMultiple( array_map( static fn ( $value ): array => [ $value ], $file ), '/../outside' ),
			'archive destination'  => $this->service->archive( [ '/index.php' ], '/../outside/a.zip' ),
			'archive path'         => $this->service->archive( [ '/index.php', $evil ], '/a.zip' ),
			'extract zip'          => $this->service->extractArchive( '/../outside/a.zip', '/wp-content' ),
			'extract destination'  => $this->service->extractArchive( '/wp-content/a.zip', '/../outside' ),
			'chmod'                => $this->service->chmod( $evil, '0777' ),
		];

		foreach ( $results as $operation => $result ) {
			$this->assertInstanceOf( WP_Error::class, $result, $operation );
			$this->assertSame( 'unsafe_path', $result->get_error_code(), $operation );
			$this->assertSame( [ 'status' => 403 ], $result->get_error_data(), $operation );
		}

		// Nothing was written, moved or removed.
		$this->assertFileExists( $this->outside . '/passwd' );
		$this->assertFileDoesNotExist( $this->outside . '/new.txt' );
		$this->assertFileDoesNotExist( $this->outside . '/a.zip' );
		$this->assertFileDoesNotExist( ABSPATH . 'wp-content/leak.txt' );
		$this->assertFileDoesNotExist( ABSPATH . 'a.zip' );
		$this->assertFileExists( ABSPATH . 'index.php' );
	}

	public function testRenameCannotEscapeThroughTheNewName(): void
	{
		$result = $this->service->rename( '/wp-content/uploads/a.txt', '../../../outside/x.txt' );

		// Task 11: a new name with a separator is refused outright (not sanitized into something else).
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_name', $result->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $result->get_error_data() );
		$this->assertFileDoesNotExist( $this->outside . '/x.txt' );
		$this->assertFileExists( ABSPATH . 'wp-content/uploads/a.txt' );
	}

	public function testRootCannotBeRenamed(): void
	{
		$result = $this->service->rename( '/', 'other' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'unsafe_path', $result->get_error_code() );
	}

	public function testCopyToNewFileInsideTheRootWorks(): void
	{
		$result = $this->service->copy( '/wp-content/uploads/a.txt', 'wp-content/uploads/../b.txt' );

		$this->assertNotInstanceOf( WP_Error::class, $result );
		$this->assertSame( '/wp-content/b.txt', $result->wppath );
		$this->assertSame( 'hello', file_get_contents( ABSPATH . 'wp-content/b.txt' ) );
	}

	/**
	 * @return array<string, array{0: mixed, 1: bool, 2: bool}>
	 */
	public static function pathParams(): array
	{
		return [
			'normal path'               => [ '/wp-content/a.txt', true, true ],
			'percent and spaces'        => [ '/100% done/a  b.txt', true, true ],
			'traversal (service-level)' => [ '/../x', true, true ],
			'empty, required'           => [ '', true, false ],
			'null, required'            => [ null, true, false ],
			'empty, optional'           => [ '', false, true ],
			'null, optional'            => [ null, false, true ],
			'array'                     => [ [ '/a' ], true, false ],
			'int'                       => [ 1, true, false ],
			'NUL byte'                  => [ "/a\0b", true, false ],
			'line feed'                 => [ "/a\nb", false, false ],
			'DEL'                       => [ "/a\x7Fb", true, false ],
		];
	}

	#[DataProvider( 'pathParams' )]
	public function testRoutePathParamValidator( mixed $param, bool $required, bool $expected ): void
	{
		$this->assertSame( $expected, ApiRoutes::isValidPathParam( $param, $required ) );
	}

	private function mkdir( string $dir ): string
	{
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}

		return $dir;
	}

	private function symlinkOrSkip( string $target, string $link, bool $isDir = true ): void
	{
		$target = PHP_OS_FAMILY === 'Windows' ? str_replace( '/', '\\', $target ) : $target;
		$link   = PHP_OS_FAMILY === 'Windows' ? str_replace( '/', '\\', $link ) : $link;

		$created = @symlink( $target, $link );

		// Windows without admin rights: a directory junction behaves the same for `realpath()`.
		if ( ! $created && $isDir && PHP_OS_FAMILY === 'Windows' && is_dir( $target ) ) {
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
