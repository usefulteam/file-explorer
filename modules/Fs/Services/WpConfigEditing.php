<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use ParseError;
use PhpToken;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The one exception to `PathPolicy` for file contents: opening and saving the root's own
 * `wp-config.php`, once the site owner has set `FILE_EXPLORER_EDIT_WP_CONFIG` to true.
 *
 * It's a constant instead of a setting on purpose. The file holds the database password, so
 * someone who gets into an administrator account must not be able to switch this on.
 *
 * Everything else about the file (delete, rename, move, copy, archive, chmod) stays refused, and
 * so do its backups and the `wp-config.php` of other directories.
 */
final readonly class WpConfigEditing
{
	public function __construct( private PathSandbox $sandbox )
	{
	}

	/**
	 * Whether the current user may read, download and save this file as the site's `wp-config.php`.
	 *
	 * Needs the constant, an existing file at exactly `/wp-config.php` (not a symlink or an alias),
	 * and a user who may edit PHP files: the write and delete operations plus core's
	 * `edit_plugins`. Always false with `DISALLOW_FILE_EDIT` or `DISALLOW_FILE_MODS`.
	 *
	 * @param string $file Resolved absolute path.
	 */
	public function allows( string $file ): bool
	{
		return defined( 'FILE_EXPLORER_EDIT_WP_CONFIG' )
			&& constant( 'FILE_EXPLORER_EDIT_WP_CONFIG' ) === true
			&& ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT )
			&& $file === $this->sandbox->basePath . '/wp-config.php'
			&& is_file( $file )
			&& FileReader::realFile( $file ) === $this->sandbox->realBasePath . '/wp-config.php'
			// Without it, `check()` can't tell whether the file is valid.
			&& extension_loaded( 'tokenizer' )
			&& Capabilities::check( Capabilities::WRITE ) === true
			&& Capabilities::check( Capabilities::DELETE ) === true
			&& current_user_can( 'edit_plugins' );
	}

	/**
	 * Refuse contents that would certainly take the site down, this plugin included.
	 *
	 * The code is parsed, never run, so wrong values (e.g. a database password) aren't noticed.
	 *
	 * @return true|WP_Error 422 `invalid_wp_config`.
	 */
	public static function check( string $content ): true|WP_Error
	{
		// Anything before it, even a blank line, is sent to the browser on every request.
		if ( preg_match( '/^<\?php\s/', $content ) !== 1 ) {
			return self::error( __( 'Not saved: wp-config.php must start with "<?php".', 'file-explorer' ) );
		}

		try {
			$tokens = PhpToken::tokenize( $content, TOKEN_PARSE );
		} catch ( ParseError $e ) {
			return self::error( sprintf(
				/* translators: 1: line number, 2: PHP error message */
				__( 'Not saved: PHP syntax error on line %1$d (%2$s).', 'file-explorer' ),
				$e->getLine(),
				$e->getMessage(),
			) );
		}

		// Catches an emptied or cut off file. An empty one would let any visitor reinstall the site.
		$loads_wp = array_any(
			$tokens,
			static fn ( PhpToken $token ): bool => $token->is( [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ] )
				&& str_contains( $token->text, 'wp-settings.php' ),
		);

		return $loads_wp ? true : self::error( __( 'Not saved: wp-config.php must load wp-settings.php.', 'file-explorer' ) );
	}

	private static function error( string $message ): WP_Error
	{
		return new WP_Error( code: 'invalid_wp_config', message: $message, data: ['status' => 422] );
	}
}
