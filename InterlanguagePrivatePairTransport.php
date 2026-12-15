<?php

/**
 * Bounded, local HTTP over an independently provisioned private Unix socket.
 *
 * The source adapter is NOT registered as a public MediaWiki route. The
 * enclosing private source runtime must acquire the live bilateral lease
 * before answerFrame() and use only its trusted pair/key configuration.
 * The dependent coordinator must retain both locks through observation,
 * local admission and synchronous handoff. No transport result alone
 * authorizes HTML or Reading replay.
 */
final class InterlanguagePrivatePairTransport {
	private const FRAME_LIMIT = 4096;
	private const HEADER_LIMIT = 4096;
	private const CONNECT_MS = 100;
	private const TOTAL_MS = 500;
	private const URL = 'http://localhost/wd-interlanguage-pair-v1';

	private static function encode( array $value ): ?string {
		$bytes = json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return strlen( $bytes ) <= self::FRAME_LIMIT ? $bytes : null;
	}

	private static function decode( mixed $bytes ): ?array {
		try {
			if ( !is_string( $bytes ) || $bytes === '' || strlen( $bytes ) > self::FRAME_LIMIT ) {
				return null;
			}
			$value = json_decode( $bytes, true, 8, JSON_THROW_ON_ERROR );
			// Exact re-encoding refuses duplicate keys, alternate escapes,
			// whitespace/trailing data and noncanonical numeric syntax.
			return is_array( $value ) && self::encode( $value ) === $bytes ? $value : null;
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/** Source runtime only, inside the caller's live bilateral lease. */
	public static function answerFrame( string $bytes, array $pair, string $key ): ?string {
		try {
			$request = self::decode( $bytes );
			if ( $request === null ) {
				return null;
			}
			$answer = InterlanguageAuthenticatedPairObservation::answer( $request, $pair, $key );
			return $answer === null ? null : self::encode( $answer );
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/** Refuse symlinks, public sockets and noncanonical socket parents. */
	private static function privateSocket( string $path ): bool {
		if ( $path === '' || $path[0] !== '/' || strlen( $path ) > 107 ||
			preg_match( '/[\x00-\x20\x7f]/', $path ) ) {
			return false;
		}
		$parent = dirname( $path );
		clearstatcache( true, $parent );
		clearstatcache( true, $path );
		$dir = @lstat( $parent );
		$socket = @lstat( $path );
		return $parent !== '/' && realpath( $parent ) === $parent &&
			is_array( $dir ) && ( $dir['mode'] & 0170000 ) === 0040000 &&
			( $dir['mode'] & 0077 ) === 0 &&
			is_array( $socket ) && ( $socket['mode'] & 0170000 ) === 0140000 &&
			( $socket['mode'] & 0077 ) === 0;
	}

	/**
	 * Dependent only. Exactly one fresh challenge, one bounded local
	 * exchange and one consumption. No public URL, proxy, fallback socket,
	 * redirects, retries, shell or subprocess. Never log wire bytes.
	 * The socket and key must be chosen by reviewed local configuration,
	 * not by a request, file entry, remote response or wiki page.
	 */
	public static function observe( string $socket, array $pair, int $pageid, string $peerTitle,
		string $key ): ?array {
		try {
			if ( !self::privateSocket( $socket ) || !extension_loaded( 'curl' ) ) {
				return null;
			}
			$pending = InterlanguageAuthenticatedPairObservation::challenge( $pair, $pageid, $peerTitle, $key );
			if ( $pending === null ) {
				return null;
			}
			$response = self::exchange( $socket, self::encode( $pending ) );
			return InterlanguageAuthenticatedPairObservation::consume( $pending, $response, $pair, $key );
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	private static function exchange( string $socket, ?string $frame ): ?array {
		if ( $frame === null ) {
			return null;
		}
		$curl = curl_init( self::URL );
		if ( $curl === false ) {
			return null;
		}
		$body = '';
		$headBytes = 0;
		$status = false;
		$complete = false;
		$headers = [];
		// Only one final, uncompressed fixed-length JSON response. No
		// automatic decoding of compressed content or unknown framing.
		$header = static function ( $handle, string $line ) use (
			&$headBytes, &$status, &$complete, &$headers
		): int {
			$size = strlen( $line );
			$headBytes += $size;
			if ( $headBytes > self::HEADER_LIMIT || $complete || !str_ends_with( $line, "\r\n" ) ) {
				return 0;
			}
			if ( !$status ) {
				if ( !preg_match( '~\AHTTP/1\.[01] 200(?: [^\r\n]*)?\r\n\z~D', $line ) ) {
					return 0;
				}
				$status = true;
				return $size;
			}
			if ( $line === "\r\n" ) {
				$length = $headers['content-length'] ?? null;
				if ( ( $headers['content-type'] ?? null ) !== 'application/json' ||
					!is_string( $length ) || !preg_match( '/\A[1-9][0-9]{0,3}\z/D', $length ) ||
					(int)$length > self::FRAME_LIMIT ) {
					return 0;
				}
				$complete = true;
				return $size;
			}
			if ( !preg_match( '/\A([a-zA-Z0-9-]+):[ \t]*([^\r\n]*)\r\n\z/D', $line, $match ) ) {
				return 0;
			}
			$name = strtolower( $match[1] );
			$value = trim( $match[2] );
			if ( in_array( $name, [ 'transfer-encoding', 'location', 'set-cookie', 'content-encoding' ], true ) ) {
				return 0;
			}
			if ( in_array( $name, [ 'content-type', 'content-length' ], true ) ) {
				if ( isset( $headers[$name] ) ) {
					return 0;
				}
				$headers[$name] = $value;
			}
			return $size;
		};
		$write = static function ( $handle, string $chunk ) use ( &$body, &$complete, &$headers ): int {
			$size = strlen( $chunk );
			if ( !$complete || strlen( $body ) + $size > (int)$headers['content-length'] ||
				strlen( $body ) + $size > self::FRAME_LIMIT ) {
				return 0;
			}
			$body .= $chunk;
			return $size;
		};
		try {
			$ok = curl_setopt_array( $curl, [
				CURLOPT_UNIX_SOCKET_PATH => $socket,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
				CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
				CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
				CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
				CURLOPT_CONNECTTIMEOUT_MS => self::CONNECT_MS, CURLOPT_TIMEOUT_MS => self::TOTAL_MS,
				CURLOPT_NOSIGNAL => true, CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true,
				CURLOPT_POST => true, CURLOPT_POSTFIELDS => $frame,
				CURLOPT_HTTPHEADER => [
					'Content-Type: application/json', 'Accept: application/json',
					'Accept-Encoding: identity', 'Expect:', 'Connection: close',
				],
				CURLOPT_HTTP_CONTENT_DECODING => false,
				CURLOPT_HEADERFUNCTION => $header, CURLOPT_WRITEFUNCTION => $write,
			] );
			if ( !$ok || curl_exec( $curl ) !== true || curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ) !== 200 ||
				!$complete || strlen( $body ) !== (int)$headers['content-length'] ) {
				return null;
			}
			return self::decode( $body );
		} finally {
			curl_close( $curl );
		}
	}
}
