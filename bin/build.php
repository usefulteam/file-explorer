<?php

declare( strict_types=1 );

/**
 * Build an installable plugin zip: `composer build`, or `composer build -- v1.2.3` for a tag.
 *
 * Packages a commit (default `HEAD`), never uncommitted changes, so a build can be repeated:
 * 1. `git archive` exports it without the `export-ignore` files of `.gitattributes`.
 * 2. pnpm builds the admin UI from `ui/` into `build/`; `ui/` itself isn't shipped.
 * 3. Composer installs the production dependencies with an optimized autoloader.
 * 4. The result is checked and written to `dist/file-explorer-<version>.zip`.
 *
 * All work happens in a temp directory; the repository's own `vendor/` and `build/` aren't
 * touched. Needs Composer, Node.js and pnpm.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

const SLUG = 'file-explorer';

/** Only needed while building. `composer.json` stays, because `vendor/` is shipped. */
const BUILD_ONLY = [ 'composer.lock' ];

const REQUIRED = [ 'file-explorer.php', 'App.php', 'api/ApiRoutes.php', 'vendor/autoload.php', 'build/manifest.json', 'build/licenses.md', 'readme.txt', 'LICENSE' ];

/** Must never reach a site. A trailing slash means a directory. */
const FORBIDDEN = [
	'tests/', 'bin/', 'dist/', 'ui/', 'node_modules/', 'AGENTS.md', 'package.json', 'composer.lock',
	'vendor/bin/', 'vendor/phpunit/', 'vendor/phpstan/', 'vendor/brain/',
];

/**
 * Run a program (directly, without a shell) and return its output, or throw.
 *
 * @param string[] $command
 */
function run( array $command ): string
{
	$errors  = tmpfile();
	$process = $errors === false ? false : proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => $errors ], $pipes );

	if ( $errors === false || $process === false ) {
		throw new RuntimeException( "Cannot start $command[0]." );
	}

	$output = trim( (string) stream_get_contents( $pipes[1] ) );
	fclose( $pipes[1] );

	if ( proc_close( $process ) !== 0 ) {
		throw new RuntimeException( implode( ' ', $command ) . " failed:\n$output\n" . stream_get_contents( $errors, offset: 0 ) );
	}

	return $output;
}

/**
 * Files below a directory, relative to it, sorted.
 *
 * @return string[]
 */
function files( string $dir ): array
{
	$files = [];

	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) + 1 ) );
	}

	sort( $files );

	return $files;
}

function remove( string $dir ): void
{
	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $items as $item ) {
		$path = $item->getPathname();

		if ( $item->isLink() ) {
			// On Windows, a link to a directory (pnpm makes many) is removed like a directory.
			( PHP_OS_FAMILY === 'Windows' && @rmdir( $path ) ) || unlink( $path );
		} else {
			$item->isDir() ? rmdir( $path ) : unlink( $path );
		}
	}

	rmdir( $dir );
}

/**
 * Full path of pnpm: on Windows it's a `.cmd` or `.exe` file, which `proc_open()` doesn't look up.
 */
function pnpm(): string
{
	$names = PHP_OS_FAMILY === 'Windows' ? [ 'pnpm.exe', 'pnpm.cmd' ] : [ 'pnpm' ];

	foreach ( explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) as $dir ) {
		foreach ( $names as $name ) {
			if ( $dir !== '' && is_file( "$dir/$name" ) ) {
				return "$dir/$name";
			}
		}
	}

	throw new RuntimeException( 'pnpm is needed to build the admin UI: https://pnpm.io/installation' );
}

/**
 * Build the admin UI into `build/` and remove its source.
 */
function build_ui( string $plugin ): void
{
	$pnpm = pnpm();

	run( [ $pnpm, "--dir=$plugin/ui", 'install', '--frozen-lockfile' ] );
	run( [ $pnpm, "--dir=$plugin/ui", 'run', 'build' ] );

	remove( "$plugin/ui" );
}

function build( string $root, string $ref, string $temp ): string
{
	// Set by Composer, so the build uses the same one.
	$composer = getenv( 'COMPOSER_BINARY' );

	if ( ! is_string( $composer ) || ! is_file( $composer ) ) {
		throw new RuntimeException( 'Run it as `composer build`.' );
	}

	$commit = run( [ 'git', '-C', $root, 'rev-parse', '--verify', '--end-of-options', "$ref^{commit}" ] );
	$time   = (int) run( [ 'git', '-C', $root, 'show', '-s', '--format=%ct', $commit ] );

	if ( $ref === 'HEAD' && run( [ 'git', '-C', $root, 'status', '--porcelain' ] ) !== '' ) {
		echo "Warning: uncommitted changes are not included.\n";
	}

	// LF line endings, also when building on Windows.
	run( [
		'git', '-C', $root, '-c', 'core.autocrlf=false', '-c', 'core.eol=lf',
		'archive', '--format=zip', "--output=$temp/source.zip", $commit,
	] );

	$plugin = "$temp/" . SLUG;
	$source = new ZipArchive();

	if ( $source->open( "$temp/source.zip" ) !== true || ! $source->extractTo( $plugin ) ) {
		throw new RuntimeException( 'Cannot unpack the exported source.' );
	}

	$source->close();

	build_ui( $plugin );

	// Authoritative: every class is in the class map, so a missing one never costs a disk lookup.
	run( [
		PHP_BINARY, $composer, 'install', '--no-dev', '--classmap-authoritative', '--prefer-dist',
		'--no-interaction', '--no-progress', "--working-dir=$plugin",
	] );

	foreach ( BUILD_ONLY as $file ) {
		if ( is_file( "$plugin/$file" ) ) {
			unlink( "$plugin/$file" );
		}
	}

	preg_match( '/^ \* Version: (\d+\.\d+\.\d+\S*)\s*$/m', (string) file_get_contents( "$plugin/file-explorer.php" ), $match );

	$version  = $match[1] ?? '';
	$manifest = json_decode( (string) file_get_contents( "$plugin/composer.json" ), true );

	if ( $version === '' || $version !== ( $manifest['version'] ?? null ) ) {
		throw new RuntimeException( 'The versions in file-explorer.php and composer.json are missing or differ.' );
	}

	if ( preg_match( '/^Stable tag: ' . preg_quote( $version, '/' ) . '\s*$/m', (string) file_get_contents( "$plugin/readme.txt" ) ) !== 1 ) {
		throw new RuntimeException( "The stable tag in readme.txt isn't $version." );
	}

	$files = files( $plugin );

	foreach ( REQUIRED as $file ) {
		if ( ! in_array( $file, $files, true ) ) {
			throw new RuntimeException( "Missing from the package: $file" );
		}
	}

	foreach ( $files as $file ) {
		$hidden = str_starts_with( $file, '.' ) || str_contains( $file, '/.' );

		if ( $hidden || array_any( FORBIDDEN, static fn ( string $path ): bool => $file === $path || ( str_ends_with( $path, '/' ) && str_starts_with( $file, $path ) ) ) ) {
			throw new RuntimeException( "Development file in the package: $file (add it to .gitattributes as export-ignore)" );
		}
	}

	$target = "$root/dist/" . SLUG . "-$version.zip";
	$zip    = new ZipArchive();

	if ( ! is_dir( "$root/dist" ) && ! mkdir( "$root/dist" ) ) {
		throw new RuntimeException( 'Cannot create dist/.' );
	}

	if ( $zip->open( "$temp/plugin.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
		throw new RuntimeException( 'Cannot create the zip.' );
	}

	foreach ( $files as $file ) {
		$name = SLUG . "/$file";

		if (
			! $zip->addFile( "$plugin/$file", $name )
			|| ! $zip->setMtimeName( $name, $time )
			|| ! $zip->setExternalAttributesName( $name, ZipArchive::OPSYS_UNIX, 0100644 << 16 )
		) {
			throw new RuntimeException( "Cannot add $file to the zip." );
		}
	}

	// Copied only when complete, so a failed build never leaves a broken zip in dist/.
	if ( ! $zip->close() || ! copy( "$temp/plugin.zip", $target ) ) {
		throw new RuntimeException( "Cannot write $target." );
	}

	return sprintf(
		"Built dist/%s from %s: %d files, %d KB\n",
		basename( $target ),
		substr( $commit, 0, 7 ),
		count( $files ),
		(int) ceil( filesize( $target ) / 1024 )
	);
}

$temp = str_replace( '\\', '/', sys_get_temp_dir() ) . '/' . SLUG . '-build-' . bin2hex( random_bytes( 6 ) );
$code = 0;

mkdir( $temp, 0700 );

try {
	echo build( str_replace( '\\', '/', dirname( __DIR__ ) ), $argv[1] ?? 'HEAD', $temp );
} catch ( Throwable $e ) {
	fwrite( STDERR, 'Build failed. ' . $e->getMessage() . "\n" );
	$code = 1;
} finally {
	remove( $temp );
}

exit( $code );
