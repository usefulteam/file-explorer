<?php
/**
 * Small, faithful stubs of WordPress core functions used by the plugin.
 *
 * Each stub mirrors the WordPress 6.8 implementation unless its docblock says "simplified".
 * Brain Monkey already provides `trailingslashit()`, `untrailingslashit()`, `absint()` and
 * `is_wp_error()`; the guarded fallbacks below only kick in if it ever stops doing so.
 *
 * Functions that depend on the current user or site (e.g. `current_user_can()`, `site_url()`)
 * are intentionally NOT stubbed here: mock them per test with `Brain\Monkey\Functions\when()`.
 *
 * No `strict_types` on purpose: WordPress core runs in coercive mode.
 */

if ( ! function_exists( 'wp_is_stream' ) ) {
	/**
	 * Copy of WP core `wp_is_stream()`.
	 */
	function wp_is_stream( $path ) {
		$scheme_separator = strpos( $path, '://' );

		if ( false === $scheme_separator ) {
			// $path isn't a stream.
			return false;
		}

		$stream = substr( $path, 0, $scheme_separator );

		return in_array( $stream, stream_get_wrappers(), true );
	}
}

if ( ! function_exists( 'wp_normalize_path' ) ) {
	/**
	 * Copy of WP core `wp_normalize_path()`.
	 *
	 * Converts backslashes to slashes, collapses duplicate slashes (except a leading `//` for
	 * network shares) and uppercases a Windows drive letter. It does NOT resolve `.` or `..`.
	 */
	function wp_normalize_path( $path ) {
		$wrapper = '';

		if ( wp_is_stream( $path ) ) {
			list( $wrapper, $path ) = explode( '://', $path, 2 );

			$wrapper .= '://';
		}

		// Standardize all paths to use '/'.
		$path = str_replace( '\\', '/', $path );

		// Replace multiple slashes down to a singular, allowing for network shares having two slashes.
		$path = preg_replace( '|(?<=.)/+|', '/', $path );

		// Windows paths should uppercase the drive letter.
		if ( ':' === substr( $path, 1, 1 ) ) {
			$path = ucfirst( $path );
		}

		return $wrapper . $path;
	}
}

if ( ! function_exists( 'untrailingslashit' ) ) {
	/**
	 * Copy of WP core `untrailingslashit()`.
	 */
	function untrailingslashit( $value ) {
		return rtrim( $value, '/\\' );
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	/**
	 * Copy of WP core `trailingslashit()`.
	 */
	function trailingslashit( $value ) {
		return untrailingslashit( $value ) . '/';
	}
}

if ( ! function_exists( 'absint' ) ) {
	/**
	 * Copy of WP core `absint()`.
	 */
	function absint( $maybeint ) {
		return abs( (int) $maybeint );
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * Copy of WP core `is_wp_error()` (without the `is_wp_error_instance` action).
	 */
	function is_wp_error( $thing ) {
		return ( $thing instanceof WP_Error );
	}
}

if ( ! function_exists( 'wp_basename' ) ) {
	/**
	 * Copy of WP core `wp_basename()` (i18n-friendly basename).
	 */
	function wp_basename( $path, $suffix = '' ) {
		return urldecode( basename( str_replace( array( '%2F', '%5C' ), '/', urlencode( $path ) ), $suffix ) );
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Simplified WP core `__()`: no translations are loaded, so it returns the text as is.
	 */
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
	/**
	 * Copy of WP core `rest_sanitize_boolean()`.
	 */
	function rest_sanitize_boolean( $value ) {
		// String values are translated to `true`; make sure 'false' is false.
		if ( is_string( $value ) ) {
			$value = strtolower( $value );

			if ( in_array( $value, array( 'false', '0' ), true ) ) {
				$value = false;
			}
		}

		// Everything else will map nicely to boolean.
		return (bool) $value;
	}
}

if ( ! function_exists( 'sanitize_file_name' ) ) {
	/**
	 * Simplified WP core `sanitize_file_name()`.
	 *
	 * Keeps the core steps that matter for path safety: strips the same special characters
	 * (including `/`, `\`, `:` and NUL), turns whitespace runs into dashes and trims leading and
	 * trailing `.`, `-` and `_`. Skips the `sanitize_file_name_chars` / `sanitize_file_name`
	 * filters, accent removal and the multi-extension (`file.php.jpg`) mangling.
	 */
	function sanitize_file_name( $filename ) {
		$special_chars = array( '?', '[', ']', '/', '\\', '=', '<', '>', ':', ';', ',', "'", '"', '&', '$', '#', '*', '(', ')', '|', '~', '`', '!', '{', '}', '%', '+', '’', '«', '»', '”', '“', chr( 0 ) );

		$filename = str_replace( $special_chars, '', $filename );
		$filename = str_replace( array( '%20', '+' ), '-', $filename );
		$filename = preg_replace( '/[\r\n\t -]+/', '-', $filename );
		$filename = trim( $filename, '.-_' );

		return $filename;
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	/**
	 * Copy of WP core `is_multisite()` (reads constants only; mock it per test for multisite).
	 */
	function is_multisite() {
		if ( defined( 'MULTISITE' ) ) {
			return MULTISITE;
		}

		if ( defined( 'SUBDOMAIN_INSTALL' ) || defined( 'VHOST' ) || defined( 'SUNRISE' ) ) {
			return true;
		}

		return false;
	}
}

if ( ! function_exists( 'wp_is_file_mod_allowed' ) ) {
	/**
	 * Copy of WP core `wp_is_file_mod_allowed()`.
	 */
	function wp_is_file_mod_allowed( $context ) {
		return apply_filters( 'file_mod_allowed', ! defined( 'DISALLOW_FILE_MODS' ) || ! DISALLOW_FILE_MODS, $context );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Simplified WP core `sanitize_text_field()`.
	 *
	 * Rejects invalid UTF-8, strips tags, removes line breaks / tabs / extra whitespace and
	 * percent-encoded octets. Skips the `<` special-casing and the `sanitize_text_field` filter.
	 */
	function sanitize_text_field( $str ) {
		if ( is_object( $str ) || is_array( $str ) ) {
			return '';
		}

		$str = (string) $str;

		if ( ! preg_match( '//u', $str ) ) {
			return '';
		}

		$filtered = strip_tags( $str );
		$filtered = preg_replace( '/[\r\n\t ]+/', ' ', $filtered );
		$filtered = trim( $filtered );

		// Remove percent-encoded characters.
		$found = false;
		while ( preg_match( '/%[a-f0-9]{2}/i', $filtered, $match ) ) {
			$filtered = str_replace( $match[0], '', $filtered );
			$found    = true;
		}

		if ( $found ) {
			// Strip out the whitespace that may now exist after removing the octets.
			$filtered = trim( preg_replace( '/ +/', ' ', $filtered ) );
		}

		return $filtered;
	}
}
