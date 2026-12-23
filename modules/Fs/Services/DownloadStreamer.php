<?php

declare( strict_types=1 );

namespace Usefulteam\FileExplorer\Modules\Fs\Services;

use Usefulteam\FileExplorer\Modules\Fs\Dto\DownloadData;

defined( 'ABSPATH' ) || exit;

/**
 * Status, headers and body of a file download, with support for a single byte range (which
 * browsers need to seek in videos).
 *
 * The response comes from the same origin as wp-admin, so a file must never run as a page there:
 * only images, audio and video are shown inline (`INLINE_TYPES`), everything else is an
 * `application/octet-stream` attachment, and a sandboxing CSP stops scripts in SVG files.
 */
final readonly class DownloadStreamer
{
	/** Content types of the files that may be shown inline, by lowercase extension. */
	public const array INLINE_TYPES = [
		'png'  => 'image/png',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
		'avif' => 'image/avif',
		'bmp'  => 'image/bmp',
		'ico'  => 'image/x-icon',
		'svg'  => 'image/svg+xml',
		'mp4'  => 'video/mp4',
		'm4v'  => 'video/mp4',
		'webm' => 'video/webm',
		'ogv'  => 'video/ogg',
		'mov'  => 'video/quicktime',
		'mp3'  => 'audio/mpeg',
		'wav'  => 'audio/wav',
		'ogg'  => 'audio/ogg',
		'oga'  => 'audio/ogg',
		'opus' => 'audio/ogg',
		'flac' => 'audio/flac',
		'm4a'  => 'audio/mp4',
		'aac'  => 'audio/aac',
	];

	private const int CHUNK_BYTES = 1024 * 1024;

	/** 200, 206 or 416. */
	public int $status;

	/** @var array<string, string> */
	public array $headers;

	/** First byte to send. */
	public int $start;

	/** Number of bytes to send. */
	public int $length;

	/**
	 * @param DownloadData $file    The file, already checked by `FileReader::download()`.
	 * @param bool         $inline  Whether to show it inline, if its type allows that.
	 * @param string|null  $range   The request's `Range` header.
	 * @param string|null  $ifRange The request's `If-Range` header.
	 */
	public function __construct(
		private DownloadData $file,
		bool $inline = false,
		?string $range = null,
		?string $ifRange = null,
	)
	{
		$type   = $inline ? ( self::INLINE_TYPES[ strtolower( pathinfo( $file->name, PATHINFO_EXTENSION ) ) ] ?? null ) : null;
		$etag   = sprintf( '"%x-%x"', $file->mtime, $file->size );
		$fresh  = $ifRange === null || trim( $ifRange ) === $etag;
		$bounds = $fresh && $range !== null ? self::parseRange( $range, $file->size ) : null;

		$headers = [
			'Content-Type'            => $type ?? 'application/octet-stream',
			'Content-Disposition'     => self::disposition( $type === null ? 'attachment' : 'inline', $file->name ),
			'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:; media-src 'self'; sandbox",
			'X-Content-Type-Options'  => 'nosniff',
			'Accept-Ranges'           => 'bytes',
			'ETag'                    => $etag,
		];

		if ( $bounds === false ) {
			$this->status = 416;
			$this->start  = 0;
			$this->length = 0;

			$headers['Content-Range'] = "bytes */$file->size";
		} else {
			$this->status = $bounds === null ? 200 : 206;
			$this->start  = $bounds[0] ?? 0;
			$this->length = $bounds === null ? $file->size : $bounds[1] - $bounds[0] + 1;

			if ( $bounds !== null ) {
				$headers['Content-Range'] = "bytes $bounds[0]-$bounds[1]/$file->size";
			}
		}

		$headers['Content-Length'] = (string) $this->length;

		$this->headers = $headers;
	}

	/**
	 * Send the body straight to the client, without holding the file in memory.
	 */
	public function send(): void
	{
		// Compression would make the body differ from Content-Length; buffers would hold it all.
		@ini_set( 'zlib.output_compression', '0' );

		while ( ob_get_level() > 0 && @ob_end_clean() ) {
			continue;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}

		$this->output( static function ( string $chunk ): bool {
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw file bytes.
			flush();

			return connection_aborted() === 0;
		} );
	}

	/**
	 * Read the requested bytes in chunks.
	 *
	 * @param callable(string): bool $write Receives each chunk; returns false to stop.
	 */
	public function output( callable $write ): void
	{
		if ( $this->length === 0 ) {
			return;
		}

		$handle = @fopen( $this->file->file, 'rb' );

		if ( $handle === false ) {
			return;
		}

		try {
			if ( fseek( $handle, $this->start ) !== 0 ) {
				return;
			}

			$left = $this->length;

			while ( $left > 0 ) {
				$chunk = fread( $handle, min( self::CHUNK_BYTES, $left ) );

				if ( $chunk === false || $chunk === '' || ! $write( $chunk ) ) {
					return;
				}

				$left -= strlen( $chunk );
			}
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Parse a `Range` header.
	 *
	 * @return array{0: int, 1: int}|false|null First and last byte; false if the range can't be
	 *                                          satisfied (416); null to send the whole file (another
	 *                                          unit, several ranges or a malformed header).
	 */
	private static function parseRange( string $range, int $size ): array|false|null
	{
		if ( preg_match( '/^\s*bytes\s*=\s*(\d{0,18})\s*-\s*(\d{0,18})\s*$/', $range, $match ) !== 1 ) {
			return null;
		}

		[ , $first, $last ] = $match;

		if ( $first === '' && $last === '' ) {
			return null;
		}

		if ( $first === '' ) {
			// The last N bytes.
			return (int) $last === 0 || $size === 0 ? false : [ max( 0, $size - (int) $last ), $size - 1 ];
		}

		if ( $last !== '' && (int) $last < (int) $first ) {
			return null;
		}

		return (int) $first >= $size
			? false
			: [ (int) $first, $last === '' ? $size - 1 : min( (int) $last, $size - 1 ) ];
	}

	/**
	 * `Content-Disposition` with an ASCII fallback and the real UTF-8 name (RFC 6266).
	 */
	private static function disposition( string $kind, string $name ): string
	{
		$ascii = (string) preg_replace( '/[^\x20-\x7E]|["\\\\%]/', '_', $name );

		return "$kind; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode( $name );
	}
}
