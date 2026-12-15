<?php

use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\WikiMap\WikiMap;

/**
 * Authentication envelope for the narrow native pair observation.
 *
 * Not a network endpoint, transport, permission grant or fence. Both
 * runtimes must be provisioned with the same independently reviewed
 * pair and a dedicated private 32-byte random key. Never accept either
 * from the wire or reuse the file-publication secret.
 *
 * A future coordinator must hold the live bilateral lease across
 * challenge creation, actual source/dependent observations and output
 * handoff. No result or challenge is a durable authorization.
 */
final class InterlanguageAuthenticatedPairObservation {
	private const VERSION = 1;
	private const MAX_AGE = 5;
	private const REQUEST_DOMAIN = "wikidebates:interlanguage:direct-pair:request:v1\0";
	private const RESPONSE_DOMAIN = "wikidebates:interlanguage:direct-pair:response:v1\0";

	private static function wiki( mixed $v ): bool {
		return is_string( $v ) && preg_match( '/\A[A-Za-z0-9_][A-Za-z0-9_-]{0,127}\z/D', $v ) === 1;
	}

	private static function language( mixed $v ): bool {
		return is_string( $v ) && preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/D', $v ) === 1;
	}

	private static function hex( mixed $v ): bool {
		return is_string( $v ) && preg_match( '/\A[a-f0-9]{64}\z/D', $v ) === 1;
	}

	private static function title( mixed $v ): bool {
		return is_string( $v ) && $v !== '' && strlen( $v ) <= 255 &&
			preg_match( '/[\x00-\x1f\x7f]/', $v ) === 0 && preg_match( '//u', $v ) === 1;
	}

	/** Fixed ordering, exact schema, no implicit defaults or type coercion. */
	private static function pairTuple( mixed $pair ): ?array {
		if ( !is_array( $pair ) || count( $pair ) !== 6 ||
			!self::wiki( $pair['source_wiki'] ?? null ) ||
			!self::wiki( $pair['dependent_wiki'] ?? null ) ||
			$pair['source_wiki'] === $pair['dependent_wiki'] ||
			!self::language( $pair['source_language'] ?? null ) ||
			!self::language( $pair['dependent_language'] ?? null ) ||
			$pair['source_language'] === $pair['dependent_language'] ||
			!self::hex( $pair['source_epoch'] ?? null ) ||
			!self::hex( $pair['dependent_epoch'] ?? null ) ||
			$pair['source_epoch'] === $pair['dependent_epoch'] ) {
			return null;
		}
		return [ $pair['source_wiki'], $pair['source_language'], $pair['source_epoch'],
			$pair['dependent_wiki'], $pair['dependent_language'], $pair['dependent_epoch'] ];
	}

	private static function runtime( array $pair, bool $source ): bool {
		global $wgLanguageCode;
		$role = $source ? 'source' : 'dependent';
		return self::pairTuple( $pair ) !== null &&
			WikiMap::getCurrentWikiId() === $pair[$role . '_wiki'] &&
			$wgLanguageCode === $pair[$role . '_language'] &&
			ExtensionRegistry::getInstance()->isLoaded( 'Interlanguage' ) === $source;
	}

	private static function mac( string $domain, array $tuple, string $key ): string {
		return hash_hmac( 'sha256', $domain . json_encode(
			$tuple, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		), $key );
	}

	private static function requestTuple( mixed $request, array $pair, int $now ): ?array {
		$approved = self::pairTuple( $pair );
		if ( $approved === null || !is_array( $request ) || count( $request ) !== 7 ||
			( $request['version'] ?? null ) !== self::VERSION ||
			self::pairTuple( $request['pair'] ?? null ) !== $approved ||
			!is_int( $request['source_pageid'] ?? null ) || $request['source_pageid'] <= 0 ||
			!self::title( $request['peer_title'] ?? null ) ||
			!self::hex( $request['nonce'] ?? null ) ||
			!is_int( $request['issued_at'] ?? null ) || $request['issued_at'] <= 0 ||
			$request['issued_at'] > $now || $now - $request['issued_at'] > self::MAX_AGE ||
			!self::hex( $request['mac'] ?? null ) ) {
			return null;
		}
		return [ self::VERSION, $approved, $request['source_pageid'], $request['peer_title'],
			$request['nonce'], $request['issued_at'] ];
	}

	private static function requestValid( mixed $request, array $pair, string $key ): bool {
		$tuple = self::requestTuple( $request, $pair, time() );
		return strlen( $key ) === 32 && $tuple !== null &&
			hash_equals( self::mac( self::REQUEST_DOMAIN, $tuple, $key ), $request['mac'] );
	}

	/** Dependent only; keep the returned challenge private and in memory. */
	public static function challenge( array $pair, int $pageid, string $peerTitle, string $key ): ?array {
		try {
			if ( strlen( $key ) !== 32 || !self::runtime( $pair, false ) ||
				$pageid <= 0 || !self::title( $peerTitle ) ) {
				return null;
			}
			$request = [
				'version' => self::VERSION, 'pair' => $pair, 'source_pageid' => $pageid,
				'peer_title' => $peerTitle, 'nonce' => bin2hex( random_bytes( 32 ) ),
				'issued_at' => time(), 'mac' => str_repeat( '0', 64 ),
			];
			$tuple = self::requestTuple( $request, $pair, time() );
			if ( $tuple === null ) {
				return null;
			}
			$request['mac'] = self::mac( self::REQUEST_DOMAIN, $tuple, $key );
			return $request;
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	private static function observationTuple( mixed $v, array $request, array $pair ): ?array {
		if ( !is_array( $v ) || count( $v ) !== 8 ||
			( $v['version'] ?? null ) !== self::VERSION ||
			( $v['wiki'] ?? null ) !== $pair['source_wiki'] ||
			( $v['language'] ?? null ) !== $pair['source_language'] ||
			( $v['pageid'] ?? null ) !== $request['source_pageid'] ||
			!is_int( $v['revision'] ?? null ) || $v['revision'] <= 0 ||
			!self::title( $v['title'] ?? null ) ||
			( $v['peer_language'] ?? null ) !== $pair['dependent_language'] ||
			( $v['peer_title'] ?? null ) !== $request['peer_title'] ) {
			return null;
		}
		return [ self::VERSION, $v['wiki'], $v['language'], $v['pageid'], $v['revision'],
			$v['title'], $v['peer_language'], $v['peer_title'] ];
	}

	/**
	 * Source only: authenticate the exact request BEFORE native observation.
	 * Never sign a caller-provided observation; the private register and
	 * historical source permission checks remain in the original observer.
	 * The future bounded private transport must reject malformed framing,
	 * including duplicate JSON keys, before calling this method.
	 */
	public static function answer( mixed $request, array $pair, string $key ): ?array {
		try {
			if ( !self::runtime( $pair, true ) || !self::requestValid( $request, $pair, $key ) ) {
				return null;
			}
			$observed = InterlanguageDirectPairObservation::source(
				$request['source_pageid'], $pair['dependent_language'], $request['peer_title']
			);
			$tuple = self::observationTuple( $observed, $request, $pair );
			if ( $tuple === null || !self::requestValid( $request, $pair, $key ) ) {
				return null;
			}
			return [
				'version' => self::VERSION, 'request_mac' => $request['mac'], 'observation' => $observed,
				'mac' => self::mac( self::RESPONSE_DOMAIN, [ $request['mac'], $tuple ], $key ),
			];
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/**
	 * Dependent only. Consume the privately owned outstanding challenge
	 * even on failure. The caller must not retain copies/reuse challenges.
	 * The result still requires native dependent observation, a held live
	 * pair lease and the final V3 admission check before any output.
	 */
	public static function consume( ?array &$pending, mixed $response, array $pair, string $key ): ?array {
		$request = $pending;
		$pending = null;
		try {
			if ( !self::runtime( $pair, false ) || !self::requestValid( $request, $pair, $key ) ||
				!is_array( $response ) || count( $response ) !== 4 ||
				( $response['version'] ?? null ) !== self::VERSION ||
				( $response['request_mac'] ?? null ) !== $request['mac'] ||
				!self::hex( $response['mac'] ?? null ) ) {
				return null;
			}
			$tuple = self::observationTuple( $response['observation'] ?? null, $request, $pair );
			if ( $tuple === null || !hash_equals(
				self::mac( self::RESPONSE_DOMAIN, [ $request['mac'], $tuple ], $key ), $response['mac']
			) ) {
				return null;
			}
			return $response['observation'];
		} catch ( \Throwable $error ) {
			return null;
		}
	}
}
