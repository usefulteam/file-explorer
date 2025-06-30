<?php

declare( strict_types = 1 );

namespace Usefulteam\FileExplorer\Modules\Base\Utils;

final class TypeUtil
{
	private static self $_instance;

	public static function instance(): self
	{
		if ( !self::$_instance ) {
			self::$_instance = new self();
		}

		return self::$_instance;
	}

	public static function toBool( mixed $char ): bool
	{
		return self::instance()->toBool( $char );
	}

	public static function toBoolOrNull( mixed $char ): ?bool
	{
		return self::instance()->toBoolOrNull( $char );
	}

	private function _toBool( mixed $char ): bool
	{
		if ( is_bool( $char ) ) {
			return $char;
		}

		if ( empty( $char ) ) {
			return false;
		}

		if ( is_numeric( $char ) ) {
			return boolval( absint( $char ) );
		}

		if ( $char === 'true' || $char === 'false' ) {
			return $char === 'true';
		}

		return false;
	}

	private function _toBoolOrNull( mixed $char ): ?bool
	{
		if ( is_null( $char ) ) {
			return null;
		}

		return $this->_toBool( $char );
	}
}
