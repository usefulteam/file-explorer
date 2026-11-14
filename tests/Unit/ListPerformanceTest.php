<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Usefulteam\FileExplorer\Api\ApiRoutes;
use Usefulteam\FileExplorer\Api\Controllers\FileSystemController;
use Usefulteam\FileExplorer\Modules\Fs\Dto\DirListResultData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\FsItemData;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpDirListItemData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_REST_Request;

/**
 * Task 15: nothing heavy on `rest_api_init`, bounded and sorted listings.
 */
final class ListPerformanceTest extends TestCase
{
	private FileSystemService $service;

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );

		$this->makeTree( [
			'wp-content' => [
				'deep' => [ 'l1' => [ 'l2' => [ 'l3' => [ 'l4' => [ 'l5' => [ 'l6.txt' => '6' ] ] ] ] ] ],
			],
		] );

		$this->service = new FileSystemService( $GLOBALS['wp_filesystem'] );
	}

	public function testRegisteringRoutesDoesNotBuildTheService(): void
	{
		// Building the service would detect the filesystem method and load wp-admin/includes/file.php
		// (which doesn't exist here, so loading it would fatal).
		Functions\expect( 'get_filesystem_method' )->never();
		Functions\expect( 'WP_Filesystem' )->never();
		$this->assertFileDoesNotExist( ABSPATH . 'wp-admin/includes/file.php' );

		$routes = [];

		Functions\when( 'register_rest_route' )->alias(
			static function ( string $namespace, string $route, array $args ) use ( &$routes ): bool {
				foreach ( isset( $args['methods'] ) ? [ $args ] : $args as $handler ) {
					$routes[] = $handler;
				}

				return true;
			}
		);

		( new ApiRoutes() )->handleRestApiInit();

		$this->assertCount( 10, $routes );

		foreach ( $routes as $route ) {
			$this->assertIsArray( $route['callback'] );
			$this->assertInstanceOf( FileSystemController::class, $route['callback'][0] );
		}
	}

	public function testRecursiveListStopsAtTheDefaultMaximumDepth(): void
	{
		$result = $this->service->list( '/wp-content/deep', recursive: true );

		$this->assertInstanceOf( DirListResultData::class, $result );
		$this->assertFalse( $result->truncated );
		$this->assertSame( 3, $this->nestedDepth( $result->items ) );

		// The directory at the cut-off is reported, but not listed.
		$this->assertSame( 'l4', $result->items[0]->files[0]->files[0]->files[0]->name );
		$this->assertFalse( $result->items[0]->files[0]->files[0]->files[0]->files );
	}

	public function testMaximumDepthIsFilterable(): void
	{
		Filters\expectApplied( 'file_explorer_max_list_depth' )->andReturn( 1 );

		$result = $this->service->list( '/wp-content/deep', recursive: true );

		$this->assertSame( 1, $this->nestedDepth( $result->items ) );
	}

	public function testDepthParamIsClampedToTheMaximum(): void
	{
		$this->assertSame( 0, $this->nestedDepth( $this->service->list( '/wp-content/deep', depth: 0 )->items ) );
		$this->assertSame( 2, $this->nestedDepth( $this->service->list( '/wp-content/deep', depth: 2 )->items ) );
		$this->assertSame( 3, $this->nestedDepth( $this->service->list( '/wp-content/deep', depth: 50 )->items ) );
		$this->assertSame( 0, $this->nestedDepth( $this->service->list( '/wp-content/deep', depth: -4 )->items ) );

		// depth wins over recursive.
		$this->assertSame( 1, $this->nestedDepth( $this->service->list( '/wp-content/deep', recursive: true, depth: 1 )->items ) );
	}

	public function testNonRecursiveListDoesNotListSubdirectories(): void
	{
		$result = $this->service->list( '/wp-content' );

		$this->assertSame( 'deep', $result->items[0]->name );
		$this->assertFalse( $result->items[0]->files );
	}

	public function testHittingTheEntryCapTruncatesShallowEntriesFirst(): void
	{
		Filters\expectApplied( 'file_explorer_max_list_entries' )->andReturn( 3 );

		$this->makeTree( [ 'wp-content' => [ 'cap' => [
			'a'     => [ 'x.txt' => 'x', 'y.txt' => 'y' ],
			'b.txt' => 'b',
			'c.txt' => 'c',
			'd.txt' => 'd',
		] ] ] );

		$result = $this->service->list( '/wp-content/cap', recursive: true );

		$this->assertTrue( $result->truncated );
		$this->assertSame( [ 'a', 'b.txt', 'c.txt' ], $this->names( $result->items ) );
		$this->assertFalse( $result->items[0]->files );
	}

	public function testCapIsAppliedAcrossLevels(): void
	{
		Filters\expectApplied( 'file_explorer_max_list_entries' )->andReturn( 3 );

		$this->makeTree( [ 'wp-content' => [ 'cap' => [
			'a'     => [ 'x.txt' => 'x', 'y.txt' => 'y' ],
			'b.txt' => 'b',
		] ] ] );

		$result = $this->service->list( '/wp-content/cap', recursive: true );

		$this->assertTrue( $result->truncated );
		$this->assertSame( [ 'a', 'b.txt' ], $this->names( $result->items ) );
		$this->assertSame( [ 'x.txt' ], $this->names( $result->items[0]->files ) );
	}

	public function testListUnderTheCapIsNotTruncated(): void
	{
		Filters\expectApplied( 'file_explorer_max_list_entries' )->andReturn( 2 );

		$this->makeTree( [ 'wp-content' => [ 'cap' => [ 'a.txt' => 'a', 'b.txt' => 'b' ] ] ] );

		$this->assertFalse( $this->service->list( '/wp-content/cap' )->truncated );
	}

	public function testDirectoriesComeFirstThenNamesCaseInsensitively(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'sort' => [
			'b.txt' => 'b',
			'A.txt' => 'a',
			'Zdir'  => [ 'c.txt' => 'c', 'a' => [], 'B.txt' => 'b' ],
			'adir'  => [],
			'c.TXT' => 'c',
		] ] ] );

		$result = $this->service->list( '/wp-content/sort', recursive: true );

		$this->assertSame( [ 'adir', 'Zdir', 'A.txt', 'b.txt', 'c.TXT' ], $this->names( $result->items ) );
		$this->assertSame( [ 'a', 'B.txt', 'c.txt' ], $this->names( $result->items[1]->files ) );
	}

	public function testEndpointReportsTruncatedAndHonoursIncludeHidden(): void
	{
		$this->makeTree( [ 'wp-content' => [ 'hid' => [
			'.hidden' => 'h',
			'shown'   => [ '.inner' => 'i', 'x.txt' => 'x' ],
		] ] ] );

		$controller = new FileSystemController( $this->service );

		$hidden = $controller->list( $this->request( [ 'path' => '/wp-content/hid', 'include_hidden' => true, 'recursive' => true ] ) );

		$this->assertSame( 200, $hidden->get_status() );
		$this->assertNoAbsolutePath( $hidden );
		$this->assertFalse( $hidden->get_data()->truncated );
		$this->assertSame( [ 'shown', '.hidden' ], $this->names( $hidden->get_data()->data ) );
		$this->assertSame( [ '.inner', 'x.txt' ], $this->names( $hidden->get_data()->data[0]->files ) );

		foreach ( [ [ 'include_hidden' => false ], [] ] as $params ) {
			$shown = $controller->list( $this->request( [ 'path' => '/wp-content/hid', 'recursive' => true ] + $params ) );

			$this->assertSame( [ 'shown' ], $this->names( $shown->get_data()->data ) );
			$this->assertSame( [ 'x.txt' ], $this->names( $shown->get_data()->data[0]->files ) );
		}

		Filters\expectApplied( 'file_explorer_max_list_entries' )->andReturn( 1 );

		$capped = $controller->list( $this->request( [ 'path' => '/wp-content/hid', 'include_hidden' => true, 'depth' => '1' ] ) );

		$this->assertSame( 200, $capped->get_status() );
		$this->assertNoAbsolutePath( $capped );
		$this->assertTrue( $capped->get_data()->truncated );
		$this->assertSame( [ 'shown' ], $this->names( $capped->get_data()->data ) );
		$this->assertNull( $capped->get_data()->data[0]->files );
	}

	/**
	 * Deepest level of nested `files` (0 when no directory was listed).
	 *
	 * @param WpDirListItemData[]|FsItemData[] $items
	 */
	private function nestedDepth( array $items ): int
	{
		$depth = 0;

		foreach ( $items as $item ) {
			if ( is_array( $item->files ) ) {
				$depth = max( $depth, 1 + $this->nestedDepth( $item->files ) );
			}
		}

		return $depth;
	}

	/**
	 * @param WpDirListItemData[]|FsItemData[]|null $items
	 *
	 * @return string[]
	 */
	private function names( ?array $items ): array
	{
		return array_map( static fn ( $item ): string => $item->name, $items ?? [] );
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request( array $params ): WP_REST_Request
	{
		return new WP_REST_Request( 'GET', '/file-explorer/v1/files', $params );
	}
}
