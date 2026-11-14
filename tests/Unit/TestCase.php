<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use WP_Filesystem_Direct;

/**
 * Base test case: sets up Brain Monkey and gives each test an empty `ABSPATH` directory.
 */
abstract class TestCase extends PhpUnitTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		Monkey\setUp();

		$this->emptyAbspath();
	}

	protected function tearDown(): void
	{
		$this->emptyAbspath();

		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Create files (string content) and directories (array of children) under `ABSPATH`.
	 *
	 * @param array<string, string|array<string, mixed>> $tree   e.g. ['wp-content' => ['a.txt' => 'hi']].
	 * @param string                                     $parent Absolute directory to create the tree in.
	 */
	protected function makeTree( array $tree, string $parent = ABSPATH ): void
	{
		foreach ( $tree as $name => $node ) {
			$path = trailingslashit( $parent ) . $name;

			if ( is_array( $node ) ) {
				if ( ! is_dir( $path ) ) {
					mkdir( $path, 0777, true );
				}

				$this->makeTree( $node, $path );
			} else {
				file_put_contents( $path, $node );
			}
		}
	}

	/**
	 * Assert that a response (DTO, WP_REST_Response, WP_Error, array...) doesn't contain the
	 * absolute path of the WordPress root, in any form. Use it in every endpoint test.
	 */
	protected function assertNoAbsolutePath( mixed $response ): void
	{
		if ( $response instanceof \WP_REST_Response ) {
			$response = $response->get_data();
		}

		$json = (string) json_encode( $response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
		$root = rtrim( wp_normalize_path( ABSPATH ), '/' );

		$this->assertNotSame( '', $json );

		foreach ( [ $root, str_replace( '/', '\\\\', $root ), str_replace( '/', '\\', $root ) ] as $needle ) {
			$this->assertStringNotContainsStringIgnoringCase( $needle, $json, 'Response leaks the absolute root path.' );
		}
	}

	private function emptyAbspath(): void
	{
		$wpfs = new WP_Filesystem_Direct();
		$list = $wpfs->dirlist( ABSPATH, true );

		foreach ( (array) $list as $name => $info ) {
			$wpfs->delete( ABSPATH . $name, true, $info['type'] );
		}
	}
}
