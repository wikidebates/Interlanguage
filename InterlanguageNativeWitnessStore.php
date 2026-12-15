<?php

use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Private source-side register for candidate native producer observations.
 *
 * Not enabled by any runtime hook. The schema must be provisioned and
 * the complete mutation coverage reviewed before wiring this into a
 * deployment. Never call begin/complete from the page-serving path.
 *
 * A committed row is not a cache admission token or a mutation fence.
 * Source dependencies, target permissions, snapshot freshness and the
 * correspondence between a real native update and its completion remain
 * separate obligations. Do not expose this register through an API.
 */
final class InterlanguageNativeWitnessStore {
	private const TABLE = 'interlanguage_native_witness';
	private const PENDING = 0;
	private const COMMITTED = 1;
	private const MAX_PAYLOAD = 2048;

	private static function writerDatabase(): IDatabase {
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		if ( $db->getDomainID() !== WikiMap::getCurrentWikiId() ||
			$db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ) {
			throw new RuntimeException( 'Native witness store requires the local primary' );
		}
		return $db;
	}

	private static function tokenValid( mixed $token ): bool {
		return is_string( $token ) && preg_match( '/\A[a-f0-9]{32}\z/D', $token ) === 1;
	}

	/**
	 * Called by the writer before any native link-table mutation, under
	 * the existing page update serialization. Null/invalid witness still
	 * invalidates the previous generation. Do not catch a failed begin
	 * and proceed with the protected mutation. No independent commit.
	 *
	 * A caller may retain the returned token only for that update object.
	 * An omitted or failed completion leaves a pending (unreadable) row.
	 */
	public static function begin( int $pageid, ?array $witness ): string {
		if ( $pageid <= 0 ) {
			throw new InvalidArgumentException( 'Invalid native witness page' );
		}
		$db = self::writerDatabase();
		$wiki = WikiMap::getCurrentWikiId();
		$payload = null;
		if ( $witness !== null && InterlanguageNativeMappingWitness::isValidForWiki( $witness, $wiki ) &&
			$witness['pageid'] === $pageid ) {
			try {
				$encoded = json_encode( $witness, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
				if ( strlen( $encoded ) <= self::MAX_PAYLOAD ) {
					$payload = $encoded;
				}
			} catch ( JsonException $error ) {
				// Malformed candidate cannot preserve an earlier proof.
			}
		}
		$generation = bin2hex( random_bytes( 16 ) );
		$fields = [
			'inw_generation' => $generation,
			'inw_state' => self::PENDING,
			'inw_payload' => $payload,
		];
		$db->upsert( self::TABLE, [ [ 'inw_page' => $pageid ] + $fields ],
			[ 'inw_page' ], $fields, __METHOD__ );
		return $generation;
	}

	private static function row( IDatabase $db, int $pageid ): ?array {
		$row = $db->selectRow( self::TABLE, [ 'inw_generation', 'inw_state', 'inw_payload' ],
			[ 'inw_page' => $pageid ], __METHOD__ );
		if ( !$row || !self::tokenValid( $row->inw_generation ) ||
			!in_array( $row->inw_state, [ 0, 1, '0', '1' ], true ) ||
			( $row->inw_payload !== null && ( !is_string( $row->inw_payload ) ||
				strlen( $row->inw_payload ) > self::MAX_PAYLOAD ) ) ) {
			return null;
		}
		return [ 'generation' => $row->inw_generation, 'state' => (int)$row->inw_state,
			'payload' => $row->inw_payload ];
	}

	private static function decode( array $row, int $pageid ): ?array {
		if ( $row['payload'] === null ) {
			return null;
		}
		$witness = json_decode( $row['payload'], true, 16, JSON_THROW_ON_ERROR );
		return is_array( $witness ) &&
			InterlanguageNativeMappingWitness::isValidForWiki( $witness, WikiMap::getCurrentWikiId() ) &&
			$witness['pageid'] === $pageid ? $witness : null;
	}

	/**
	 * After the matching native update has committed, compare the actual
	 * native row set and permission, then conditionally commit ONLY that
	 * generation. A delayed or duplicated callback cannot publish over
	 * a new begin, even if both native row sets and revisions are equal.
	 *
	 * The caller must guarantee the native post-commit callback identity.
	 * This method cannot establish it from a naked token.
	 */
	public static function complete( int $pageid, string $generation ): bool {
		if ( $pageid <= 0 || !self::tokenValid( $generation ) ) {
			return false;
		}
		try {
			$db = InterlanguageNativeMappingWitness::observationDatabase();
			$row = self::row( $db, $pageid );
			if ( $row === null || $row['state'] !== self::PENDING ||
				$row['generation'] !== $generation ) {
				return false;
			}
			$witness = self::decode( $row, $pageid );
			if ( $witness === null || !InterlanguageNativeMappingWitness::observesCurrentNativeRows( $witness ) ) {
				return false;
			}
			if ( $db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
				return false;
			}
			$db->update( self::TABLE, [ 'inw_state' => self::COMMITTED ], [
				'inw_page' => $pageid, 'inw_generation' => $generation,
				'inw_state' => self::PENDING, 'inw_payload' => $row['payload'],
			], __METHOD__ );
			return $db->affectedRows() === 1;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Source-local diagnostic observation only, never a serving decision.
	 * Pending/absent/corrupt or changed rows refuse; do not renew or repair
	 * from current langlinks. Double observation is not a locking protocol.
	 */
	public static function readObserved( int $pageid ): ?array {
		if ( $pageid <= 0 ) {
			return null;
		}
		try {
			$db = InterlanguageNativeMappingWitness::observationDatabase();
			$before = self::row( $db, $pageid );
			if ( $before === null || $before['state'] !== self::COMMITTED ) {
				return null;
			}
			$witness = self::decode( $before, $pageid );
			if ( $witness === null ||
				!InterlanguageNativeMappingWitness::observesCurrentNativeRows( $witness ) ||
				$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ||
				self::row( $db, $pageid ) !== $before ) {
				return null;
			}
			return $witness;
		} catch ( \Throwable $error ) {
			return null;
		}
	}
}
