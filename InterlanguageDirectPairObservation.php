<?php

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Internal observation of a direct native pair in two runtimes.
 *
 * The source's historical manifest and register generation stay private.
 * Only a trusted internal coordinator may transfer the minimal source
 * observation. No endpoint, signature, locking protocol, cache admission
 * or page-serving hook is provided here. Matching observations cannot
 * authorize replay across a revocation race.
 */
final class InterlanguageDirectPairObservation {
	private const VERSION = 1;

	private static function language( mixed $value ): bool {
		return is_string( $value ) && preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/D', $value ) === 1;
	}

	private static function text( mixed $value ): bool {
		return is_string( $value ) && $value !== '' && strlen( $value ) <= 255 &&
			preg_match( '/[\x00-\x1f\x7f]/', $value ) === 0 && preg_match( '//u', $value ) === 1;
	}

	/** Source runtime only, after the native register has been observed. */
	public static function source( int $pageid, string $peerLanguage, string $peerTitle ): ?array {
		global $wgLanguageCode, $wgInterlanguageExtensionDB, $wgInterlanguageExtensionInterwiki;
		try {
			$wiki = WikiMap::getCurrentWikiId();
			// The modern central extension is registered by wfLoadExtension.
			// The legacy dependent bootstrap defines the remote DB and prefix;
			// these globals need not exist in the actual central runtime.
			// Refuse a mixed or dependent configuration rather than invent a
			// central role from the absence of one setting.
			if ( !ExtensionRegistry::getInstance()->isLoaded( 'Interlanguage' ) ||
				!self::text( $wiki ) || !self::language( $wgLanguageCode ) ||
				( !in_array( $wgInterlanguageExtensionDB, [ null, false, '', $wiki ], true ) ) ||
				( !in_array( $wgInterlanguageExtensionInterwiki,
					[ null, false, '', $wgLanguageCode . ':' ], true ) ) ||
				!self::language( $peerLanguage ) || $peerLanguage === $wgLanguageCode ||
				!self::text( $peerTitle ) ) {
				return null;
			}
			$witness = InterlanguageNativeWitnessStore::readObserved( $pageid );
			if ( $witness === null || $witness['namespace'] !== NS_MAIN ||
				!InterlanguageNativeMappingWitness::matchesOnlyNativeLink( $witness, $peerLanguage, $peerTitle ) ) {
				return null;
			}
			return [
				'version' => self::VERSION, 'wiki' => $wiki, 'language' => $wgLanguageCode,
				'pageid' => $witness['pageid'], 'revision' => $witness['revision'],
				'title' => $witness['title'], 'peer_language' => $peerLanguage, 'peer_title' => $peerTitle,
			];
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	private static function matchesContext( array $source, Title $title ): bool {
		global $wgLanguageCode, $wgInterlanguageExtensionDB, $wgInterlanguageExtensionInterwiki;
		// The modern central and legacy dependent bootstraps are distinct.
		return !ExtensionRegistry::getInstance()->isLoaded( 'Interlanguage' ) &&
			count( $source ) === 8 && ( $source['version'] ?? null ) === self::VERSION &&
			self::text( $source['wiki'] ?? null ) && $source['wiki'] === $wgInterlanguageExtensionDB &&
			$source['wiki'] !== WikiMap::getCurrentWikiId() &&
			self::language( $source['language'] ?? null ) &&
			$source['language'] === rtrim( (string)$wgInterlanguageExtensionInterwiki, ':' ) &&
			self::language( $source['peer_language'] ?? null ) && $source['peer_language'] === $wgLanguageCode &&
			$source['language'] !== $source['peer_language'] &&
			is_int( $source['pageid'] ?? null ) && $source['pageid'] > 0 &&
			is_int( $source['revision'] ?? null ) && $source['revision'] > 0 &&
			self::text( $source['title'] ?? null ) && self::text( $source['peer_title'] ?? null ) &&
			$title->canExist() && !$title->isExternal() && $title->getFragment() === '' &&
			$title->getNamespace() === NS_MAIN && $source['peer_title'] === $title->getText();
	}

	/**
	 * Compare the exact original dependent ParserOutput UI producer with a
	 * separately obtained direct-pair observation. No SQL, mutation, parser
	 * invocation, permission decision or replay authority. This is only
	 * projection correspondence: the original automatic marker never
	 * recorded the foreign revision, so equal UI does NOT prove that revision
	 * was observed during rendering. The caller must independently verify
	 * current source/target provenance, permissions, both leases, all local
	 * historical sources and the final HTML/SEO boundary.
	 *
	 * @internal
	 */
	public static function matchesOriginalProjection( ParserOutput $output, Title $title, array $observation ): bool {
		global $wgLanguageCode, $wgInterlanguageExtensionInterwiki;
		try {
			$source = $observation['source'] ?? null;
			if ( count( $observation ) !== 6 || !is_array( $source ) ||
				!self::matchesContext( $source, $title ) ||
				( $observation['wiki'] ?? null ) !== WikiMap::getCurrentWikiId() ||
				( $observation['namespace'] ?? null ) !== NS_MAIN ||
				( $observation['title'] ?? null ) !== $title->getDBkey() ||
				!is_int( $observation['pageid'] ?? null ) || $observation['pageid'] <= 0 ||
				!is_int( $observation['revision'] ?? null ) || $observation['revision'] <= 0 ||
				!$output->isCacheable() || $output->getCacheRevisionId() !== $observation['revision'] ||
				InterlanguageExtension::inspectOriginalAutomaticOutput( $output, $title ) !== 'native' ) {
				return false;
			}

			// Compare the exact data emitted by recordAutomaticOrigin for
			// this positive native pair, not a later page_props lookup.
			$data = [
				'central' => [ $source['pageid'], NS_MAIN, $source['title'] ],
				'links' => [ [ 'lang' => $source['language'], '*' => $source['title'] ] ],
				'centralTitle' => $source['title'],
			];
			$marker = 'automatic:native:' . hash( 'sha256', serialize( [
				$wgLanguageCode, $wgInterlanguageExtensionInterwiki,
				NS_MAIN, $title->getDBkey(), 'native', $data,
			] ) );
			$properties = $output->getPageProperties();
			return $output->getExtensionData( InterlanguageExtension::ORIGIN_DATA ) === [ $marker => true ] &&
				( $properties['wikirouge-langlinks'] ?? null ) === serialize( $data['links'] ) &&
				( $properties['interlanguage_pages'] ?? null ) === serialize( [ $data['centralTitle'] => true ] );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	private static function fresh( IDatabase $db, string $wiki ): bool {
		return $db->getType() === 'mysql' && $db->getDomainID() === $wiki &&
			$db->getReferenceRole() === ILoadBalancer::DB_PRIMARY &&
			!$db->trxLevel() && !$db->getFlag( IDatabase::DBO_TRX );
	}

	/**
	 * Dependent runtime only. Source observation is data, not independently
	 * authenticated here. Observe actual target identity and permission,
	 * plus the same direct native mapping. No access to private source
	 * register or source revision table.
	 */
	public static function dependent( array $source, Title $title ): ?array {
		try {
			if ( !self::matchesContext( $source, $title ) ) {
				return null;
			}
			$services = MediaWikiServices::getInstance();
			$wiki = WikiMap::getCurrentWikiId();
			$local = InterlanguageNativeMappingWitness::observationDatabase();
			$central = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], $source['wiki'], ILoadBalancer::CONN_TRX_AUTOCOMMIT
			);
			if ( !self::fresh( $central, $source['wiki'] ) ) {
				return null;
			}
			$before = self::sample( $local, $central, $source, $title );
			if ( $before === null || !$services->getPermissionManager()->userCan(
				'read', $services->getUserFactory()->newAnonymous(), $title, PermissionManager::RIGOR_SECURE
			) || !self::fresh( $local, $wiki ) || !self::fresh( $central, $source['wiki'] ) ||
				self::sample( $local, $central, $source, $title ) !== $before ) {
				return null;
			}
			return [
				'wiki' => $wiki, 'pageid' => $before[0], 'revision' => $before[1],
				'namespace' => NS_MAIN, 'title' => $title->getDBkey(),
				'source' => $source,
			];
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	private static function sample( IDatabase $local, IDatabase $central, array $source, Title $title ): ?array {
		$row = $local->selectRow(
			[ 'p' => 'page', 'r' => 'revision' ],
			[ 'p.page_id', 'p.page_latest', 'p.page_touched', 'p.page_is_redirect', 'r.rev_deleted' ],
			[ 'p.page_namespace' => NS_MAIN, 'p.page_title' => $title->getDBkey() ],
			__METHOD__, [],
			[ 'r' => [ 'JOIN', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' ] ]
		);
		if ( !$row || (int)$row->page_id <= 0 || (int)$row->page_latest <= 0 ||
			(int)$row->page_is_redirect !== 0 || (int)$row->rev_deleted !== 0 ||
			!preg_match( '/\A[0-9]{14}\z/D', (string)$row->page_touched ) ) {
			return null;
		}
		$sourceRow = $central->selectRow( 'page', [ 'page_id', 'page_latest', 'page_touched' ], [
			'page_id' => $source['pageid'], 'page_latest' => $source['revision'],
			'page_namespace' => NS_MAIN, 'page_title' => $source['title'], 'page_is_redirect' => 0,
		], __METHOD__ );
		if ( !$sourceRow || (int)$sourceRow->page_id !== $source['pageid'] ||
			(int)$sourceRow->page_latest !== $source['revision'] ||
			!preg_match( '/\A[0-9]{14}\z/D', (string)$sourceRow->page_touched ) ) {
			return null;
		}
		// Check the complete raw group. The effective resolver intentionally
		// filters central/self links and merges supplemental rows.
		$native = [];
		foreach ( $central->select( 'langlinks', [ 'll_lang', 'll_title' ],
			[ 'll_from' => $source['pageid'] ], __METHOD__, [ 'LIMIT' => 2 ]
		) as $link ) {
			$native[] = [ $link->ll_lang, $link->ll_title ];
		}
		if ( $native !== [ [ $source['peer_language'], $source['peer_title'] ] ] ||
			$central->selectField( 'interlanguage_links', 'ill_from',
				[ 'ill_from' => $source['pageid'] ], __METHOD__ ) !== false ) {
			return null;
		}
		// Reuse existing alias/ambiguity selection, not another resolver.
		$mapping = ( new InterlanguageExtension() )->inspectAutomaticMapping( $local, $central, $title );
		$expected = [
			'state' => 'native',
			'central' => [ 'pageid' => $source['pageid'], 'namespace' => NS_MAIN, 'title' => $source['title'] ],
			'links' => [ [ 'lang' => $source['language'], '*' => $source['title'] ] ],
			'centralTitle' => $source['title'],
		];
		if ( $mapping !== $expected ) {
			return null;
		}
		return [ (int)$row->page_id, (int)$row->page_latest, (string)$row->page_touched,
			(string)$sourceRow->page_touched ];
	}
}
