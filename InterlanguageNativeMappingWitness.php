<?php

use MediaWiki\Deferred\LinksUpdate\LinksDeletionUpdate;
use MediaWiki\Deferred\LinksUpdate\LinksUpdate;
use MediaWiki\MediaWikiServices;
use MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Revision\RenderedRevision;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Evidence of the actual native language-link producer, not an admission
 * token. No hooks, remote endpoint, schema, cache writes or serving path
 * are enabled by this class.
 *
 * Capture is intended exclusively for the already-materialized
 * RevisionDataUpdates path in MediaWiki 1.43. It must not be called on a
 * first page view to reconstruct missing evidence.
 */
final class InterlanguageNativeMappingWitness {
	private const VERSION = 2;
	private const MAX_LINKS = 128;

	/**
	 * Native LangLinksTable takes the first link per language. Preserve
	 * exact title bytes (including spaces, underscores and extra colons).
	 * Refuse conflicting duplicates rather than choose an ambiguous source.
	 */
	private static function digest( array $links ): ?string {
		if ( !array_is_list( $links ) || count( $links ) > self::MAX_LINKS ) {
			return null;
		}
		$map = [];
		foreach ( $links as $link ) {
			if ( !is_string( $link ) || !str_contains( $link, ':' ) ) {
				return null;
			}
			[ $language, $target ] = explode( ':', $link, 2 );
			if ( !preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/D', $language ) ||
				$target === '' || strlen( $target ) > 255 ||
				preg_match( '/[\x00-\x1f\x7f]/', $target ) ||
				preg_match( '//u', $target ) !== 1 ||
				( isset( $map[$language] ) && $map[$language] !== $target ) ) {
				return null;
			}
			$map[$language] = $target;
		}
		ksort( $map, SORT_STRING );
		return hash( 'sha256', json_encode( $map, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) );
	}

	/** Exact single native link, not an inference from the effective UI. */
	public static function matchesOnlyNativeLink( array $witness, string $language, string $target ): bool {
		$digest = self::digest( [ $language . ':' . $target ] );
		return self::isValidForWiki( $witness, WikiMap::getCurrentWikiId() ) &&
			$digest !== null && hash_equals( $witness['native_sha256'], $digest );
	}

	private static function local( $wiki, string $expected ): bool {
		return $wiki === false || $wiki === $expected;
	}

	/**
	 * Use ONLY the exact object that is already available in the native
	 * RevisionDataUpdates callback, alongside the update list from that
	 * callback. The caller supplies the materialized output, never a new
	 * parse. This method deliberately never calls the lazy renderer.
	 *
	 * An absent cache revision/render ID can occur before ParserCache
	 * publication: the actual RenderedRevision and exact update object
	 * are the binding here. A contradictory cache revision is refused.
	 * The future storage/transport of this observation is NOT defined.
	 */
	public static function capture(
		Title $title, RenderedRevision $rendered, ParserOutput $materialized, array $updates
	): ?array {
		try {
			$wiki = WikiMap::getCurrentWikiId();
			$revision = $rendered->getRevision();
			if ( !is_string( $wiki ) || $wiki === '' ||
				!$revision instanceof RevisionRecord ||
				!self::local( $revision->getWikiId(), $wiki ) ||
				$revision->getVisibility() !== 0 ||
				!$title->canExist() || $title->isExternal() || $title->getFragment() !== '' ||
				$title->getNamespace() < 0 ||
				$rendered->getOptions()->getInterfaceMessage() ) {
				return null;
			}
			$page = $revision->getPage();
			$id = $revision->getPageId();
			$rev = $revision->getId();
			if ( !is_int( $id ) || $id <= 0 || !is_int( $rev ) || $rev <= 0 ||
				!self::local( $page->getWikiId(), $wiki ) ||
				$page->getId() !== $id || $page->getNamespace() !== $title->getNamespace() ||
				$page->getDBkey() !== $title->getDBkey() ||
				$title->getDBkey() === '' || strlen( $title->getDBkey() ) > 255 ) {
				return null;
			}
			$match = null;
			foreach ( $updates as $update ) {
				if ( !$update instanceof LinksUpdate ) {
					continue;
				}
				if ( $update instanceof LinksDeletionUpdate || $match !== null ||
					$update->getPageId() !== $id || !$update->getTitle()->equals( $title ) ||
					$update->getParserOutput() !== $materialized ) {
					return null;
				}
				$bound = $update->getRevisionRecord();
				if ( $bound !== null && ( !$bound instanceof RevisionRecord ||
					!self::local( $bound->getWikiId(), $wiki ) ||
					$bound->getId() !== $rev || $bound->getPageId() !== $id ||
					$bound->getVisibility() !== 0 ) ) {
					return null;
				}
				$match = $update;
			}
			if ( $match === null || !$materialized->isCacheable() ) {
				return null;
			}
			$cacheRev = $materialized->getCacheRevisionId();
			$renderId = $materialized->getRenderId();
			if ( ( $cacheRev !== null && $cacheRev !== $rev ) ||
				( $renderId !== null && ( $renderId === '' || strlen( $renderId ) > 128 ||
					preg_match( '/[\x00-\x1f\x7f]/', $renderId ) ) ) ) {
				return null;
			}
			$digest = self::digest( $materialized->getLanguageLinks() );
			// Wikidebates owns the historical source contract, including
			// its vetoes for unsupported dynamic sources and media. Do
			// not reconstruct a missing manifest from a later parse, or
			// invent an empty manifest when the optional Core is absent.
			if ( $digest === null || !class_exists( FileTransclusionWitness::class ) ) {
				return null;
			}
			$sources = FileTransclusionWitness::capture( $materialized );
			if ( !FileTransclusionWitness::valid( $sources ) ) {
				return null;
			}
			return [
				'version' => self::VERSION, 'wiki' => $wiki,
				'pageid' => $id, 'revision' => $rev,
				'namespace' => $title->getNamespace(), 'title' => $title->getDBkey(),
				'cache_revision' => $cacheRev, 'render_id' => $renderId,
				'native_sha256' => $digest,
				'sources' => $sources,
			];
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/** Internal structural validation; does not establish provenance or visibility. */
	public static function isValidForWiki( array $witness, string $wiki ): bool {
		return count( $witness ) === 10 &&
			( $witness['version'] ?? null ) === self::VERSION &&
			( $witness['wiki'] ?? null ) === $wiki && $wiki !== '' &&
			is_int( $witness['pageid'] ?? null ) && $witness['pageid'] > 0 &&
			is_int( $witness['revision'] ?? null ) && $witness['revision'] > 0 &&
			is_int( $witness['namespace'] ?? null ) && $witness['namespace'] >= 0 &&
			is_string( $witness['title'] ?? null ) && $witness['title'] !== '' &&
			strlen( $witness['title'] ) <= 255 &&
			array_key_exists( 'cache_revision', $witness ) &&
			( $witness['cache_revision'] === null || $witness['cache_revision'] === $witness['revision'] ) &&
			array_key_exists( 'render_id', $witness ) &&
			( $witness['render_id'] === null || ( is_string( $witness['render_id'] ) &&
				$witness['render_id'] !== '' && strlen( $witness['render_id'] ) <= 128 &&
				!preg_match( '/[\x00-\x1f\x7f]/', $witness['render_id'] ) ) ) &&
			is_string( $witness['native_sha256'] ?? null ) &&
			preg_match( '/\A[a-f0-9]{64}\z/D', $witness['native_sha256'] ) === 1 &&
			array_key_exists( 'sources', $witness ) && class_exists( FileTransclusionWitness::class ) &&
			FileTransclusionWitness::valid( $witness['sources'] );
	}

	/**
	 * Use an explicitly non-transactional primary connection. Never
	 * reuse the caller's consistent-read snapshot or commit its work.
	 * This matches the independent read boundary in Wikidebates'
	 * FileTransclusionWitness. It improves visibility of committed
	 * changes, but is NOT serialization with writers.
	 */
	public static function observationDatabase(): IDatabase {
		$db = MediaWikiServices::getInstance()->getDBLoadBalancer()->getConnection(
			ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT
		);
		if ( $db->getType() !== 'mysql' ||
			$db->getDomainID() !== WikiMap::getCurrentWikiId() ||
			$db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
			$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
			throw new RuntimeException( 'Fresh native witness observation unavailable' );
		}
		return $db;
	}

	/**
	 * Observation in the source wiki's own runtime only. Refuse an older
	 * producer even if langlinks still matches its digest, and refuse
	 * native/supplemental mixtures in this first narrowly scoped predicate.
	 *
	 * Check the original historical manifest with Core's existing local
	 * visibility predicate, between the root/native-row observations.
	 * This is not exhaustive producer coverage, target-wiki rights,
	 * authenticated storage or a mutation fence. Independent statements
	 * cannot establish atomicity with permission or source mutations.
	 */
	public static function observesCurrentNativeRows( array $witness ): bool {
		try {
			$wiki = WikiMap::getCurrentWikiId();
			if ( !self::isValidForWiki( $witness, $wiki ) ) {
				return false;
			}
			$title = Title::makeTitleSafe( $witness['namespace'], $witness['title'] );
			if ( !$title || !$title->canExist() || $title->isExternal() ||
				$title->getFragment() !== '' || $title->getNamespace() !== $witness['namespace'] ||
				$title->getDBkey() !== $witness['title'] ) {
				return false;
			}
			$services = MediaWikiServices::getInstance();
			$db = self::observationDatabase();
			$before = self::sample( $db, $witness );
			if ( $before === null || !$services->getPermissionManager()->userCan(
				'read', $services->getUserFactory()->newAnonymous(), $title, PermissionManager::RIGOR_SECURE
			) ) {
				return false;
			}
			// The witness is private and source-local; never issue this
			// permission check from the dependent wiki or parse a fresh
			// version to infer the original transclusion identities.
			if ( !FileTransclusionWitness::stillPublic( $witness['sources'] ) ) {
				return false;
			}
			// Recheck the connection contract after executing permission hooks.
			return !$db->trxLevel() && !$db->getFlag( IDatabase::DBO_TRX ) &&
				self::sample( $db, $witness ) === $before;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	private static function sample( $db, array $witness ): ?array {
		$row = $db->selectRow(
			[ 'p' => 'page', 'r' => 'revision' ],
			[ 'p.page_id', 'p.page_latest', 'p.page_touched', 'p.page_is_redirect', 'r.rev_deleted' ],
			[ 'p.page_id' => $witness['pageid'], 'p.page_namespace' => $witness['namespace'],
				'p.page_title' => $witness['title'], 'p.page_latest' => $witness['revision'] ],
			__METHOD__, [],
			[ 'r' => [ 'JOIN', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' ] ]
		);
		if ( !$row || (int)$row->page_id !== $witness['pageid'] ||
			(int)$row->page_latest !== $witness['revision'] ||
			(int)$row->page_is_redirect !== 0 || (int)$row->rev_deleted !== 0 ||
			!preg_match( '/\A[0-9]{14}\z/D', (string)$row->page_touched ) ) {
			return null;
		}
		$links = [];
		foreach ( $db->select( 'langlinks', [ 'll_lang', 'll_title' ],
			[ 'll_from' => $witness['pageid'] ], __METHOD__, [ 'LIMIT' => self::MAX_LINKS + 1 ]
		) as $link ) {
			if ( !is_string( $link->ll_lang ) || !is_string( $link->ll_title ) ||
				count( $links ) >= self::MAX_LINKS ) {
				return null;
			}
			$links[] = $link->ll_lang . ':' . $link->ll_title;
		}
		$digest = self::digest( $links );
		if ( $digest === null || !hash_equals( $witness['native_sha256'], $digest ) ||
			$db->selectField( 'interlanguage_links', 'ill_from',
				[ 'ill_from' => $witness['pageid'] ], __METHOD__ ) !== false ) {
			return null;
		}
		return [ (string)$row->page_touched, $digest ];
	}
}
