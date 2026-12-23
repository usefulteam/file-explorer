<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Tests\Unit;

use Brain\Monkey\Functions;
use Usefulteam\FileExplorer\Modules\Spa\UiStrings;

/**
 * The texts in `ui/src` and `UiStrings` must match, or some of them can't be translated.
 */
final class UiStringsTest extends TestCase
{
	public function testListsExactlyTheTextsOfTheUi(): void
	{
		$used = $this->textsInUi();

		$this->assertNotEmpty( $used );
		$this->assertSame( [], array_values( array_diff( $used, array_keys( UiStrings::all() ) ) ), 'Add these to UiStrings.' );
		$this->assertSame( [], array_values( array_diff( array_keys( UiStrings::all() ), $used ) ), 'No longer used: remove these from UiStrings.' );
	}

	public function testEveryTextIsListedUnderItself(): void
	{
		foreach ( UiStrings::all() as $text => $translation ) {
			$this->assertSame( $text, $translation );
		}
	}

	public function testOnlyRealTranslationsAreSent(): void
	{
		$this->assertSame( [], UiStrings::translated() );

		Functions\when( '__' )->alias( static fn ( string $text ): string => $text === 'Delete' ? 'Löschen' : $text );

		$this->assertSame( [ 'Delete' => 'Löschen' ], UiStrings::translated() );
	}

	/**
	 * @return string[]
	 */
	private function textsInUi(): array
	{
		$texts = [];
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/ui/src', \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $files as $file ) {
			$code = (string) file_get_contents( $file->getPathname() );

			// `__(` calls, not the definition of `__`.
			preg_match_all( '/(?<!function )\b__\(\s*("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')?/', $code, $matches );

			foreach ( $matches[1] as $literal ) {
				$this->assertNotSame( '', $literal, $file->getFilename() . ': __() needs a literal text.' );

				$texts[] = stripslashes( substr( $literal, 1, -1 ) );
			}
		}

		return array_values( array_unique( $texts ) );
	}
}
