<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Formatting shared by the error messages sent to clients.
 */
final class MessageFormat
{
	/** How many names a message lists before it's cut off. */
	private const int MAX_NAMES = 10;

	/**
	 * A comma-separated list of names, cut off after the first ten (`a, b, ...`).
	 *
	 * @param array<int|string> $names
	 */
	public static function names( array $names ): string
	{
		return implode( ', ', array_slice( $names, 0, self::MAX_NAMES ) )
			. ( count( $names ) > self::MAX_NAMES ? ', ...' : '' );
	}
}
