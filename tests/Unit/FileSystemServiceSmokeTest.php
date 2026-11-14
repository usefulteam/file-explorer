<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Functions;
use Usefulteam\FileExplorer\Modules\Fs\Dto\WpDirListItemData;
use Usefulteam\FileExplorer\Modules\Fs\Services\FileSystemService;
use WP_Error;

final class FileSystemServiceSmokeTest extends TestCase
{
	private FileSystemService $service;

	protected function setUp(): void
	{
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );

		$this->makeTree( [
			'.htaccess'  => "# hidden\n",
			'index.php'  => "<?php\n",
			'wp-content' => [
				'uploads' => [
					'a.txt' => 'hello',
				],
			],
		] );

		$this->service = new FileSystemService( $GLOBALS['wp_filesystem'] );
	}

	public function testAbspathIsInsideSystemTempDir(): void
	{
		$temp = wp_normalize_path( (string) realpath( sys_get_temp_dir() ) );

		$this->assertStringStartsWith( $temp . '/fe-tests-', ABSPATH );
		$this->assertStringEndsWith( '/wp/', ABSPATH );
	}

	public function testListReturnsEntriesOfRootDirectory(): void
	{
		$result = $this->service->list( '/', includeHidden: true );

		$this->assertNotInstanceOf( WP_Error::class, $result );
		$result = $result->items;
		$this->assertContainsOnlyInstancesOf( WpDirListItemData::class, $result );

		$byName = [];
		foreach ( $result as $item ) {
			$byName[ $item->name ] = $item;
		}

		ksort( $byName );

		$this->assertSame( [ '.htaccess', 'index.php', 'wp-content' ], array_keys( $byName ) );
		$this->assertSame( 'f', $byName['index.php']->type );
		$this->assertSame( 6, $byName['index.php']->size );
		$this->assertSame( 'd', $byName['wp-content']->type );
	}

	public function testListExcludesHiddenEntriesExplicitlyAndByDefault(): void
	{
		foreach ( [ 'explicit' => $this->service->list( '/', includeHidden: false ), 'default' => $this->service->list( '/' ) ] as $case => $result ) {
			$this->assertNotInstanceOf( WP_Error::class, $result, $case );

			$names = array_map( static fn( WpDirListItemData $item ): string => $item->name, $result->items );
			sort( $names );

			$this->assertSame( [ 'index.php', 'wp-content' ], array_values( $names ), $case );
		}
	}

	public function testListRecursesIntoSubdirectories(): void
	{
		$result = $this->service->list( '/wp-content', recursive: true );

		$this->assertNotInstanceOf( WP_Error::class, $result );
		$this->assertCount( 1, $result->items );

		$uploads = $result->items[0];

		$this->assertSame( 'uploads', $uploads->name );
		$this->assertIsArray( $uploads->files );
		$this->assertCount( 1, $uploads->files );
		$this->assertSame( 'a.txt', $uploads->files[0]->name );
	}

	public function testListRejectsUserWithoutCapability(): void
	{
		Functions\when( 'current_user_can' )->justReturn( false );

		$result = $this->service->list( '/' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'capability_not_allowed', $result->get_error_code() );
		$this->assertSame( [ 'status' => 403 ], $result->get_error_data() );
	}

	public function testListRejectsFile(): void
	{
		$result = $this->service->list( '/index.php' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'not_a_directory', $result->get_error_code() );
	}
}
