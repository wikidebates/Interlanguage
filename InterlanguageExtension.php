<?php

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\MediaWikiServices;

/**
 * MediaWiki Interlanguage extension
 * InterlanguageExtension class
 *
 * Copyright © 2008-2011 Nikola Smolenski <smolensk@eunet.rs> and others
 * @version 1.5
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301, USA.
 *
 * For more information,
 * @see https://www.mediawiki.org/wiki/Extension:Interlanguage
 */

class InterlanguageExtension {
	/**
	 * Original producer observations, merged as a union by MW 1.43.
	 * Not a visibility witness, cache seal, or complete dependency list.
	 * Older outputs without this key must remain unclassified.
	 */
	public const ORIGIN_DATA = 'interlanguage-producer-origin-v1';

	/**
	 * Binds the exact automatic UI properties expected from the producer.
	 * A separate key keeps v1-only historical observations unclassified.
	 * Not a MAC, source-visibility witness or admission decision.
	 */
	public const ORIGIN_UI_DATA = 'interlanguage-automatic-ui-binding-v1';

	private const MAX_REDIRECT_DEPTH = 16;
	private const MAX_REDIRECT_TITLES = 64;

	/**
	 * @var \Wikimedia\Rdbms\IDatabase|false
	 */
	public $foreignDbr = false;

	/**
	 * Keep the primary connection separate from the replica connection.
	 * @var \Wikimedia\Rdbms\IDatabase|false
	 */
	private $foreignDbw = false;

	public static function getCanonicalTitleText( Title $title ) {
		$canonicalNamespaces = MediaWikiServices::getInstance()->getNamespaceInfo()->getCanonicalNamespaces();
		$titleText = $title->getText();
		$titleNamespace = $title->getNamespace();
		if ( $titleNamespace !== 0 ) {
			$titleText = $canonicalNamespaces[$titleNamespace] . ":" . $titleText;
		}
		return $titleText;
	}

	/**
	 * @param OutputPage $outputPage
	 * @param ParserOutput $parserOutput
	 * @return bool
	 */
	function onWikirougeOutputPageParserOutput( $outputPage, $parserOutput ) {
		$a = $parserOutput->getPageProperty( 'wikirouge-langlinks' );
		if ( !$a ) {
			return true;
		}

		$a = @unserialize( $a, [ 'allowed_classes' => false ] );
		if ( !is_array( $a ) ) {
			return true;
		}

		$langLinks = [];
		foreach ( $a as $value ) {
			if ( !is_array( $value ) || !isset( $value['lang'], $value['*'] ) ||
				!is_string( $value['lang'] ) || !is_string( $value['*'] )
			) {
				continue;
			}
			$langLinks[] = "{$value['lang']}:{$value['*']}";
		}
		$outputPage->addLanguageLinks( $langLinks );
		return true;
	}

	/**
	 * @param ParserOutput $parserOutput
	 * @param Title $title
	 * @return bool
	 */
	function onContentAlterParserOutput( $content, $title, $parserOutput ) {
		global $wgInterlanguageExtensionDB, $wgLanguageCode, $wgInterlanguageExtensionInterwiki;

		if ( !isset( $wgInterlanguageExtensionDB ) || !$wgInterlanguageExtensionDB ) {
			return true;
		}
		// The dependent hook must never write a mapping for the central language.
		if ( $wgLanguageCode === rtrim( $wgInterlanguageExtensionInterwiki, ':' ) ) {
			return true;
		}
		// Redirect pages do not themselves establish automatic translation groups.
		if ( !$title->canExist() || ( $content !== null && $content->isRedirect() ) ) {
			return true;
		}

//		$ilp = $parserOutput->getPageProperty( 'interlanguage_pages' );
//		if ( $ilp !== false ) {
//			return true;
//		}

		if ( !$this->foreignDbw ) {
			$this->foreignDbw = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase( $wgInterlanguageExtensionDB );
		}

		$canonicalTitleText = self::getCanonicalTitleText( $title );

		$foreignDB = $this->foreignDbw;
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$selection = $this->resolveAutomaticCandidate( $db, $foreignDB, $title, $wgLanguageCode );
		$row = $selection['row'] ?? false;
		$sameTitleFallback = $selection['state'] === 'same-title';
		if ( !$row ) {
			$this->recordAutomaticOrigin( $parserOutput, $title, $selection['state'], [] );
		}
		if ( $row ) {
			$pageId = $row->page_id;
			$a = $this->readLinksFromCentralDB( $foreignDB, $pageId );

			if ( $sameTitleFallback ) {
				// Never let incidental parsing overwrite an existing mapping.
				// A different page in this edition may already be the translation.
				$existing = $this->findLanguageTarget( $a, $wgLanguageCode );
				if ( $existing !== null && !self::matchesLocalTitle( $existing, $title ) ) {
					$this->recordAutomaticOrigin( $parserOutput, $title, 'same-title-conflict', [] );
					return true;
				}
				if ( $existing === null ) {
					$foreignDB->insert(
						'interlanguage_links',
						[
							'ill_from' => $pageId,
							'ill_lang' => $wgLanguageCode,
							'ill_title' => $canonicalTitleText,
						],
						__METHOD__,
						[ 'IGNORE' ]
					);
					$inserted = $foreignDB->affectedRows() > 0;
					if ( !$inserted ) {
						// Another request won the unique-key race. Its mapping
						// must not be replaced, or misrepresented in this output.
						$a = $this->readLinksFromCentralDB( $foreignDB, $pageId );
						$existing = $this->findLanguageTarget( $a, $wgLanguageCode );
						if ( $existing === null || !self::matchesLocalTitle( $existing, $title ) ) {
							$this->recordAutomaticOrigin( $parserOutput, $title, 'same-title-race', [] );
							return true;
						}
					} else {
						$this->scheduleFallbackPurge( $foreignDB, $title, $row, $a );
					}
				}
			}
			$parserOutput->addModules( [ 'ext.Interlanguage' ] );

			[ $wikirougeLanglinks, $foreignTitle ] = $this->automaticLinkData(
				$row, $a, $wgLanguageCode, substr( $wgInterlanguageExtensionInterwiki, 0, -1 )
			);
			$parserOutput->setPageProperty( 'wikirouge-langlinks', serialize( $wikirougeLanglinks ) );
			$this->addPageLink( $parserOutput, $foreignTitle );
			$this->recordAutomaticOrigin( $parserOutput, $title, $selection['state'], [
				'central' => [ (int)$row->page_id, (int)$row->page_namespace, $row->page_title ],
				'links' => $wikirougeLanglinks,
				'centralTitle' => $foreignTitle,
			] );

//			$this->sortLinks( $a );
//			$this->linksToWiki( $a );
//			$this->addPageLink( $parser->getOutput(), $foreignTitle );
//			$parserOutput->setProperty( 'interlanguage_pages', @serialize( $ilp ) );
		}
		return true;
	}

	/**
	 * Record only the outcome of this actual invocation. The digest binds
	 * the observation to the title, configured languages and original UI
	 * payload without duplicating remote titles in ParserOutput metadata.
	 * It cannot attest absence, freshness, page identity or public access.
	 * Multiple different invocations and magic are retained as a union.
	 */
	private function recordAutomaticOrigin( $output, Title $title, string $state, array $data ): void {
		global $wgLanguageCode, $wgInterlanguageExtensionInterwiki;
		$hash = hash( 'sha256', serialize( [
			$wgLanguageCode, $wgInterlanguageExtensionInterwiki,
			$title->getNamespace(), $title->getDBkey(), $state, $data,
		] ) );
		$marker = 'automatic:' . $state . ':' . $hash;
		$output->appendExtensionData( self::ORIGIN_DATA, $marker );

		// Bind the EXPECTED properties from the actual producer inputs,
		// not arbitrary values already present in the ParserOutput. If
		// another producer contributes page links, inspection must refuse.
		if ( $state === 'no-match' && $data === [] ) {
			$links = $pages = null;
		} elseif ( in_array( $state, [ 'native', 'supplemental', 'same-title' ], true ) &&
			is_array( $data['links'] ?? null ) && is_string( $data['centralTitle'] ?? null ) &&
			$data['links'] !== [] && $data['centralTitle'] !== '' ) {
			$links = serialize( $data['links'] );
			$pages = serialize( [ $data['centralTitle'] => true ] );
		} else {
			return;
		}
		$binding = self::automaticUiBinding( $title, $marker, $links, $pages );
		if ( $binding !== null ) {
			$output->appendExtensionData( self::ORIGIN_UI_DATA, $binding );
		}
	}

	/**
	 * Pure fingerprint of the original automatic UI payload and configured
	 * subject context. Does not read DB, page_props tables, or permissions.
	 * Do not substitute for the authenticated durable-file envelope.
	 */
	private static function automaticUiBinding(
		Title $title, string $marker, ?string $links, ?string $pages
	): ?string {
		global $wgDBname, $wgDBprefix, $wgLanguageCode,
			$wgInterlanguageExtensionDB, $wgInterlanguageExtensionInterwiki;
		if ( !is_string( $wgDBname ) || $wgDBname === '' || !is_string( $wgDBprefix ) ||
			!is_string( $wgLanguageCode ) || $wgLanguageCode === '' ||
			!is_string( $wgInterlanguageExtensionDB ) || $wgInterlanguageExtensionDB === '' ||
			!is_string( $wgInterlanguageExtensionInterwiki ) || $wgInterlanguageExtensionInterwiki === '' ||
			$wgLanguageCode === rtrim( $wgInterlanguageExtensionInterwiki, ':' ) ||
			( $links !== null && strlen( $links ) > 65536 ) ||
			( $pages !== null && strlen( $pages ) > 65536 ) ) {
			return null;
		}
		return hash( 'sha256', serialize( [
			self::ORIGIN_UI_DATA, $wgDBname, $wgDBprefix, $wgInterlanguageExtensionDB,
			$wgLanguageCode, $wgInterlanguageExtensionInterwiki,
			$title->getNamespace(), $title->getDBkey(), $marker, $links, $pages,
		] ) );
	}

	/**
	 * Classify only an original automatic UI observation with matching
	 * producer-bound properties. Missing/legacy/mixed/unknown observations,
	 * native language links and inconsistent module/property data refuse.
	 *
	 * This is a prerequisite for a future split content/UI renderer, NOT
	 * authorization to remove any cache veto or replay any HTML. It does
	 * not establish absence of other body producers, current visibility,
	 * source revisions, completeness of mappings, or a mutation fence.
	 * There is intentionally no call from a production renderer yet.
	 *
	 * @internal
	 */
	public static function inspectOriginalAutomaticOutput( ParserOutput $output, Title $title ): ?string {
		try {
			if ( !$title->canExist() || $title->isExternal() || $title->getFragment() !== '' ||
				$title->getNamespace() < 0 || $output->getLanguageLinks() !== [] ) {
				return null;
			}
			$origin = $output->getExtensionData( self::ORIGIN_DATA );
			$bindings = $output->getExtensionData( self::ORIGIN_UI_DATA );
			if ( !is_array( $origin ) || count( $origin ) !== 1 || reset( $origin ) !== true ||
				!is_array( $bindings ) || count( $bindings ) !== 1 || reset( $bindings ) !== true ) {
				return null;
			}
			$marker = array_key_first( $origin );
			$binding = array_key_first( $bindings );
			if ( !is_string( $marker ) ||
				!preg_match( '/\Aautomatic:(native|supplemental|same-title|no-match):[0-9a-f]{64}\z/D', $marker, $match ) ||
				!is_string( $binding ) || !preg_match( '/\A[0-9a-f]{64}\z/D', $binding ) ) {
				return null;
			}
			$state = $match[1];
			$properties = $output->getPageProperties();
			$hasModule = in_array( 'ext.Interlanguage', $output->getModules(), true );
			$links = $pages = null;
			if ( $state === 'no-match' ) {
				if ( $hasModule || array_key_exists( 'wikirouge-langlinks', $properties ) ||
					array_key_exists( 'interlanguage_pages', $properties ) ) {
					return null;
				}
			} else {
				$links = $properties['wikirouge-langlinks'] ?? null;
				$pages = $properties['interlanguage_pages'] ?? null;
				if ( !$hasModule || !is_string( $links ) || $links === '' ||
					!is_string( $pages ) || $pages === '' ) {
					return null;
				}
			}
			$expected = self::automaticUiBinding( $title, $marker, $links, $pages );
			return $expected !== null && hash_equals( $expected, $binding ) ? $state : null;
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/**
	 * Shared candidate selection for the existing producer and the read-only
	 * inspection. Keep native precedence, bounded aliases and same-title
	 * fallback exactly as in the original producer. No mutation here.
	 *
	 * @return array{state:string,row?:object}
	 */
	private function resolveAutomaticCandidate( $localDb, $centralDb, Title $title, string $language ): array {
		$targets = $this->getLocalRedirectTitles( $localDb, $title );
		if ( $targets === null ) {
			return [ 'state' => 'incomplete-aliases' ];
		}
		$state = 'native';
		$candidates = self::findCentralCandidates( $centralDb, $targets, $language, true );
		if ( $candidates === null || count( $candidates ) > 1 ) {
			return [ 'state' => $candidates === null ? 'incomplete-native' : 'ambiguous-native' ];
		}
		if ( !$candidates ) {
			$state = 'supplemental';
			$candidates = self::findCentralCandidates( $centralDb, $targets, $language, false );
			if ( $candidates === null || count( $candidates ) > 1 ) {
				return [ 'state' => $candidates === null ? 'incomplete-supplemental' : 'ambiguous-supplemental' ];
			}
		}
		$row = reset( $candidates );
		if ( $row && (int)$row->page_is_redirect ) {
			return [ 'state' => 'central-redirect' ];
		}
		if ( !$row ) {
			$state = 'same-title';
			$row = $centralDb->selectRow(
				'page',
				'*',
				[
					'page_namespace' => $title->getNamespace(),
					'page_title' => $title->getDBkey(),
					'page_is_redirect' => 0,
				],
				__METHOD__
			);
		}
		return $row ? [ 'state' => $state, 'row' => $row ] : [ 'state' => 'no-match' ];
	}

	/**
	 * Build the same automatic UI link data as the legacy ParserOutput
	 * producer. This does not read page_props or execute parser magic.
	 *
	 * @return array{0:array,1:string}
	 */
	private function automaticLinkData( object $row, array $a, string $language, string $centralLanguage ): array {
		$foreignLang = $centralLanguage;
		$foreignTitle = null;
		$wikirougeLanglinks = [];
		foreach ( $a as $value ) {
			if ( $value['lang'] === $foreignLang ) {
				$foreignTitle = $value['*'];
			} elseif ( $value['lang'] === $language ) {
				continue;
			}
			$wikirougeLanglinks[] = $value;
		}
		if ( !$foreignTitle ) {
			$foreignNamespace = (int)$row->page_namespace;
			$foreignTitle = $row->page_title;
			if ( $foreignNamespace !== 0 ) {
				$canonicalNamespaces = MediaWikiServices::getInstance()->getNamespaceInfo()->getCanonicalNamespaces();
				$foreignTitle = $canonicalNamespaces[$foreignNamespace] . ":" . $foreignTitle;
			}
			$wikirougeLanglinks[] = [ 'lang' => $foreignLang, '*' => $foreignTitle ];
		}
		return [ $wikirougeLanglinks, $foreignTitle ];
	}

	/**
	 * Experimental internal read-only resolution for a future dynamic
	 * language UI. Callers must provide the configured local and central
	 * primary DB handles, not a replica or another wiki. Never creates a
	 * supplemental row, queues a purge, or reads cached page properties.
	 *
	 * This is an observation of mapping data, NOT public authorization,
	 * an immutable source witness, a consistent cross-wiki snapshot or
	 * proof of absence. Do not expose it as an API or serve these titles
	 * from a durable cache without independent visibility/identity checks
	 * and a reviewed mutation/read fence. The existing producer and cache
	 * admission policy do not call this inspection.
	 *
	 * @internal
	 * @return array{state:string,central?:array,links?:array,centralTitle?:string}
	 */
	public function inspectAutomaticMapping( $localDb, $centralDb, Title $title ): array {
		global $wgInterlanguageExtensionDB, $wgLanguageCode, $wgInterlanguageExtensionInterwiki;

		$centralLanguage = rtrim( (string)$wgInterlanguageExtensionInterwiki, ':' );
		if ( !$wgInterlanguageExtensionDB || $centralLanguage === '' ||
			$wgLanguageCode === $centralLanguage || !$title->canExist() ||
			$title->isExternal() || $title->getFragment() !== '' ) {
			return [ 'state' => 'unsupported-subject' ];
		}
		try {
			$local = $localDb->selectRow( 'page', [ 'page_id', 'page_is_redirect' ], [
				'page_namespace' => $title->getNamespace(),
				'page_title' => $title->getDBkey(),
			], __METHOD__ );
			if ( !$local || (int)$local->page_is_redirect ) {
				return [ 'state' => 'unsupported-subject' ];
			}
			$selection = $this->resolveAutomaticCandidate( $localDb, $centralDb, $title, $wgLanguageCode );
			$row = $selection['row'] ?? null;
			if ( $row === null ) {
				return [ 'state' => $selection['state'] ];
			}
			$links = $this->readLinksFromCentralDB( $centralDb, $row->page_id );
			$existing = $this->findLanguageTarget( $links, $wgLanguageCode );
			// A mapping can change between the reverse lookup and the group
			// read. Detect an observed contradiction without retrying or
			// treating an otherwise matching observation as a snapshot.
			if ( $selection['state'] !== 'same-title' && $existing !== $row->target ) {
				return [ 'state' => 'changed-selection' ];
			}
			if ( $selection['state'] === 'same-title' ) {
				if ( $existing === null ) {
					return [ 'state' => 'same-title-unregistered' ];
				}
				if ( !self::matchesLocalTitle( $existing, $title ) ) {
					return [ 'state' => 'same-title-conflict' ];
				}
			}
			[ $uiLinks, $centralTitle ] = $this->automaticLinkData(
				$row, $links, $wgLanguageCode, $centralLanguage
			);
			return [
				'state' => $selection['state'],
				'central' => [
					'pageid' => (int)$row->page_id,
					'namespace' => (int)$row->page_namespace,
					'title' => $row->page_title,
				],
				'links' => $uiLinks,
				'centralTitle' => $centralTitle,
			];
		} catch ( \Wikimedia\Rdbms\DBError $error ) {
			return [ 'state' => 'unavailable' ];
		}
	}

	/**
	 * Return local titles which redirect to this page, including indirect aliases.
	 * Each step uses the redirect target index; no scan or remote request.
	 * Section and interwiki redirects are not whole-page translation aliases.
	 * Null means the bounded search was incomplete, not that no aliases exist.
	 */
	public function getLocalRedirectTitles( $db, Title $title ): ?array {
		$queue = [ [ $title, 0 ] ];
		$seen = [ $title->getNamespace() . ':' . $title->getDBkey() => true ];
		$targets = self::getLookupTitleTexts( $title );
		if ( !$targets ) {
			return null;
		}

		for ( $i = 0; $i < count( $queue ); $i++ ) {
			[ $current, $depth ] = $queue[$i];
			$rows = $db->select(
				[ 'redirect', 'page' ],
				[ 'page.*', 'rd_interwiki', 'rd_fragment' ],
				[
					'rd_namespace' => $current->getNamespace(),
					'rd_title' => $current->getDBkey(),
					'rd_from = page_id',
					'page_is_redirect' => 1,
				],
				__METHOD__,
				[ 'LIMIT' => self::MAX_REDIRECT_TITLES + 1 ]
			);
			$scanned = 0;
			foreach ( $rows as $redirect ) {
				if ( ++$scanned > self::MAX_REDIRECT_TITLES ) {
					return null;
				}
				if ( (string)$redirect->rd_interwiki !== '' || (string)$redirect->rd_fragment !== '' ) {
					continue;
				}
				$alias = Title::newFromRow( $redirect );
				$key = $alias->getNamespace() . ':' . $alias->getDBkey();
				if ( isset( $seen[$key] ) ) {
					continue;
				}
				if ( $depth >= self::MAX_REDIRECT_DEPTH || count( $seen ) >= self::MAX_REDIRECT_TITLES ) {
					return null;
				}
				$seen[$key] = true;
				$spellings = self::getLookupTitleTexts( $alias );
				if ( !$spellings ) {
					return null;
				}
				$targets = array_merge( $targets, $spellings );
				$queue[] = [ $alias, $depth + 1 ];
			}
		}
		return array_values( array_unique( $targets ) );
	}

	/**
	 * Deliberately limited spellings: canonical/local namespace, spaces or
	 * underscores, and an optional space after a real namespace separator.
	 * Never enumerate arbitrary aliases, capitalization or whitespace.
	 * Verify generated spellings with the receiving wiki's title parser.
	 *
	 * @return string[]
	 */
	public static function getLookupTitleTexts( Title $title ): array {
		$texts = array_unique( [ $title->getText(), $title->getDBkey() ] );
		if ( $title->getNamespace() === NS_MAIN ) {
			$targets = $texts;
		} else {
			$namespaces = MediaWikiServices::getInstance()->getNamespaceInfo()->getCanonicalNamespaces();
			$prefixes = [];
			foreach ( [ $namespaces[$title->getNamespace()] ?? '', $title->getNsText() ] as $prefix ) {
				if ( $prefix !== '' ) {
					$prefixes[] = str_replace( '_', ' ', $prefix );
					$prefixes[] = str_replace( ' ', '_', $prefix );
				}
			}
			$targets = [];
			foreach ( array_unique( $prefixes ) as $prefix ) {
				foreach ( $texts as $text ) {
					$targets[] = $prefix . ':' . $text;
					$targets[] = $prefix . ': ' . $text;
				}
			}
		}
		return array_values( array_filter( array_unique( $targets ), static fn ( $target ) =>
			self::matchesLocalTitle( $target, $title )
		) );
	}

	/**
	 * Indexed exact lookup only. The native/supplemental source-language
	 * key is unique, so two rows prove ambiguity during normal rendering.
	 * Lifecycle callers may collect up to 256 source IDs instead.
	 * Native-shadowed supplemental rows cannot claim a translation.
	 *
	 * @return array<int,object>|null Null means an incomplete lookup.
	 */
	public static function findCentralCandidates(
		$db, array $targets, string $language, bool $native, bool $collectAll = false, bool $includeShadowed = false
	): ?array {
		if ( !$targets ) {
			return null;
		}
		$limit = $collectAll ? 256 : 2;
		$prefix = $native ? 'll' : 'ill';
		$tables = [ 'mapping' => $native ? 'langlinks' : 'interlanguage_links', 'sourcepage' => 'page' ];
		$joins = [ 'sourcepage' => [ 'JOIN', "sourcepage.page_id = mapping.{$prefix}_from" ] ];
		$conditions = [ "mapping.{$prefix}_lang" => $language, "mapping.{$prefix}_title" => $targets ];
		if ( !$native && !$includeShadowed ) {
			$tables['native'] = 'langlinks';
			$joins['native'] = [ 'LEFT JOIN', 'native.ll_from = mapping.ill_from AND native.ll_lang = mapping.ill_lang' ];
			$conditions['native.ll_from'] = null;
		}
		$rows = $db->select( $tables, [
			'page_id' => 'sourcepage.page_id', 'page_namespace' => 'sourcepage.page_namespace',
			'page_title' => 'sourcepage.page_title', 'page_is_redirect' => 'sourcepage.page_is_redirect',
			'target' => "mapping.{$prefix}_title",
		], $conditions, __METHOD__, [ 'LIMIT' => $collectAll ? $limit + 1 : $limit ], $joins );
		$candidates = [];
		foreach ( $rows as $row ) {
			$candidates[(int)$row->page_id] = $row;
			if ( $collectAll && count( $candidates ) > $limit ) {
				return null;
			}
		}
		return $candidates;
	}

	/** @param array $links Effective links read from the central database. */
	private function findLanguageTarget( array $links, string $language ): ?string {
		foreach ( $links as $link ) {
			if ( $link['lang'] === $language ) {
				return $link['*'];
			}
		}
		return null;
	}

	private static function matchesLocalTitle( string $target, Title $title ): bool {
		$other = Title::newFromText( $target );
		return $other !== null && !$other->isExternal() && $other->getFragment() === '' &&
			$other->getNamespace() === $title->getNamespace() &&
			$other->getDBkey() === $title->getDBkey();
	}

	/**
	 * Notify the central page and existing peers only after a new fallback
	 * row is committed. No synchronous remote requests during parsing.
	 * The dependent wiki uses its own registered job queue and interwiki APIs.
	 */
	private function scheduleFallbackPurge( $db, Title $title, $centralRow, array $links ): void {
		global $wgInterlanguageExtensionInterwiki, $wgLanguageCode, $wgInterlanguageExtensionNotifyFallbackChanges;

		if ( !$wgInterlanguageExtensionNotifyFallbackChanges ) {
			return;
		}
		$centralLanguage = rtrim( $wgInterlanguageExtensionInterwiki, ':' );
		$centralTitle = $centralRow->page_title;
		$ns = (int)$centralRow->page_namespace;
		if ( $ns !== NS_MAIN ) {
			$namespaces = MediaWikiServices::getInstance()->getNamespaceInfo()->getCanonicalNamespaces();
			$centralTitle = $namespaces[$ns] . ':' . $centralTitle;
		}
		$affected = [ $centralLanguage => [ $centralTitle => true ] ];
		foreach ( $links as $link ) {
			if ( $link['lang'] !== $wgLanguageCode && $link['lang'] !== $centralLanguage ) {
				$affected[$link['lang']][$link['*']] = true;
			}
		}
		$job = new InterlanguageCentralExtensionPurgeJob( $title, [ 'ill' => $affected ] );
		$db->onTransactionCommitOrIdle( static function () use ( $job ) {
			DeferredUpdates::addCallableUpdate( static function () use ( $job ) {
				MediaWikiServices::getInstance()->getJobQueueGroup()->push( $job );
			} );
		}, __METHOD__ );
	}

	/**
	 * The meat of the extension, the function that handles {{interlanguage:}} magic.
	 *
	 * @param Parser $parser
	 * @param string $param parameter passed to {{interlanguage:}}.
	 * @return string
	 */
	function interlanguage( Parser $parser, $param ) {
		$output = $parser->getOutput();
		// Record invocation before any DB/API lookup or fallback.
		$output->appendExtensionData( self::ORIGIN_DATA, 'magic' );
		$this->addPageLink( $output, $param );
		$parser->getOutput()->addModules( [ 'ext.Interlanguage' ] );

		$a = $this->getLinks( $param );
		list( $res, $a ) = $this->processLinks( $a, $param );

		if ( $res === false ) {
			list( $res, $a ) = $this->preservePageLinks( $parser->getTitle()->getArticleID() );
		}

		if ( $res === true ) {
			$this->sortLinks( $a );
			$res = $this->linksToWiki( $a );
		}

		return $res;
	}

	/**
	 * Get the links
	 *
	 * @param string $param
	 * @return array
	 */
	function getLinks( $param ) {
		global $wgInterlanguageExtensionDB, $wgInterlanguageExtensionApiUrl;
		if ( isset( $wgInterlanguageExtensionDB ) && $wgInterlanguageExtensionDB ) {
			return $this->getLinksFromDB( $param );
		} elseif ( isset( $wgInterlanguageExtensionApiUrl ) && $wgInterlanguageExtensionApiUrl ) {
			return $this->getLinksFromApi( $param );
		} else {
			return array();
		}
	}


	/**
	 * Get the links from a foreign database
	 *
	 * @param string $param
	 * @return array[] crafted to look like an API response
	 */
	function getLinksFromDB( $param ) {
		global $wgInterlanguageExtensionDB;

		if ( !$this->foreignDbr ) {
			$this->foreignDbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase( $wgInterlanguageExtensionDB );
		}

		list( $dbKey, $namespace ) = $this->getKeyNS( $param );

		$row = $this->resolveCentralPage( $this->foreignDbr, $namespace, $dbKey );
		if ( $row === null ) {
			return [ 'query' => [ 'pages' => [ -1 => [ 'missing' => '' ] ] ] ];
		}

		return [ 'query' => [ 'pages' => [
			0 => [ 'langlinks' => $this->readLinksFromCentralDB( $this->foreignDbr, (int)$row->page_id ) ],
		] ] ];
	}

	/**
	 * Resolve local central redirects using indexed page and redirect keys.
	 * Do not follow interwiki redirects, cycles, broken targets or unbounded chains.
	 * An explicit lookup of a section redirect uses its containing page.
	 */
	private function resolveCentralPage( $db, int $namespace, string $dbKey ): ?object {
		$seen = [];
		for ( $depth = 0; $depth <= self::MAX_REDIRECT_DEPTH; $depth++ ) {
			$row = $db->selectRow(
				'page',
				[ 'page_id', 'page_is_redirect' ],
				[ 'page_namespace' => $namespace, 'page_title' => $dbKey ],
				__METHOD__
			);
			if ( !$row || isset( $seen[(int)$row->page_id] ) ) {
				return null;
			}
			if ( !(int)$row->page_is_redirect ) {
				return $row;
			}
			$seen[(int)$row->page_id] = true;
			if ( $depth === self::MAX_REDIRECT_DEPTH ) {
				return null;
			}
			$redirect = $db->selectRow(
				'redirect',
				[ 'rd_namespace', 'rd_title', 'rd_interwiki' ],
				[ 'rd_from' => (int)$row->page_id ],
				__METHOD__
			);
			if ( !$redirect || (string)$redirect->rd_interwiki !== '' || $redirect->rd_title === '' ) {
				return null;
			}
			$namespace = (int)$redirect->rd_namespace;
			$dbKey = $redirect->rd_title;
		}
		return null;
	}

	/**
	 * Get the links from an API
	 *
	 * @param string $param
	 * @return array[] API response
	 */
	function getLinksFromApi( $param ) {
		global $wgInterlanguageExtensionApiUrl;
		$title = $this->translateNamespace( $param );

		$url = $wgInterlanguageExtensionApiUrl .
			"?action=query&prop=langlinks&" .
			"lllimit=500&format=json&formatversion=1&redirects&titles=" .
			urlencode( $title );
		$response = MediaWikiServices::getInstance()->getHttpRequestFactory()->get( $url, [], __METHOD__ );
		$data = is_string( $response ) ? json_decode( $response, true ) : null;
		// Invalid or empty page lists must use the existing local-link fallback.
		if ( !is_array( $data ) || !isset( $data['query']['pages'] ) ||
			!is_array( $data['query']['pages'] ) || !$data['query']['pages']
		) {
			return [];
		}
		return $data;
	}

	/**
	 * Process the links and prepare the result
	 *
	 * @param array[] $a
	 * @param string $param
	 * @return array
	 */
	function processLinks( $a, $param ) {
		global $wgInterlanguageExtensionInterwiki;

		// Be sure to set $res to bool false in case of failure
		$res = false;
		if ( isset( $a['query']['pages'] ) && is_array( $a['query']['pages'] ) ) {
			$a = array_shift( $a['query']['pages'] );
			if ( isset( $a['missing'] ) ) {
				// There is no such article on the central wiki, so we will display a broken link
				// to the article on the central wiki
				$res = [
					Linker::link(
						Title::newFromText( $wgInterlanguageExtensionInterwiki . $this->translateNamespace( $param ) ),
						$wgInterlanguageExtensionInterwiki . $param,
						[],
						[],
						[ 'broken' ]
					),
					'noparse' => true,
					'isHTML' => true
				];
			} else {
				if ( isset( $a['langlinks'] ) ) {
					// Prepare the array for sorting
					$a = $a['langlinks'];
					if ( is_array( $a ) ) {
						$res = true;
					}
				} else {
					// There are no links in the central wiki article, so we display nothing
					$res = '';
				}
			}
		}
		return [ $res, $a ];
	}

	/**
	 * Add a page to the list of page links. It will later be used by pageLinks().
	 *
	 * @param ParserOutput $parserOutput
	 * @param string $param
	 */
	function addPageLink( ParserOutput $parserOutput, $param ) {
		$ilp = $parserOutput->getPageProperty( 'interlanguage_pages' );
		if ( !$ilp ) {
			$ilp = [];
		} else {
			$ilp = @unserialize( $ilp, [ 'allowed_classes' => false ] );
			if ( !is_array( $ilp ) ) {
				$ilp = [];
			}
		}
		if ( !isset( $ilp[$param] ) ) {
			$ilp[$param] = true;
			$parserOutput->setPageProperty( 'interlanguage_pages', serialize( $ilp ) );
		}
	}

	/**
	 * Get the list of page links.
	 *
	 * @param ParserOutput $parserOutput
	 * @return array|false Array of page links. Empty array if there are no links, literal false if links have not
	 * been yet set.
	 */
	function getPageLinks( $parserOutput ) {
		$ilp = $parserOutput->getPageProperty( 'interlanguage_pages' );
		if ( $ilp === false || $ilp === null || $ilp === '' ) {
			return false;
		}

		$ilp = @unserialize( $ilp, [ 'allowed_classes' => false ] );
		if ( !is_array( $ilp ) ) {
			return [];
		}

		return $ilp;
	}

	/**
	 * Copies interlanguage pages from ParserOutput to OutputPage.
	 */
	function onOutputPageParserOutput( &$out, $parserOutput ) {
		$pagelinks = $this->getPageLinks( $parserOutput );
		if ( $pagelinks ) {
			$out->setProperty( 'interlanguage_pages', $pagelinks );
		}
		return true;
	}

	/**
	 * Displays a list of links to pages on the central wiki below the edit box.
	 *
	 * @param EditPage $editPage
	 * @return true
	 */
	function pageLinks( $editPage ) {
		if ( isset( $editPage->mParserOutput ) ) {
			$pagelinks = $this->getPageLinks( $editPage->mParserOutput );
			if ( !$pagelinks ) {
				$pagelinks = [];
			}
		} else {
			// If there is no ParserOutput, it means the article was not parsed, and we should
			// load links from the DB.
			$pagelinks = $this->loadPageLinks( $editPage->getArticle()->getTitle()->getArticleID() );
		}
		$pagelinktitles = $this->makePageLinkTitles( $pagelinks );

		if ( count( $pagelinktitles ) ) {
			$ple = wfMessage( 'interlanguage-pagelinksexplanation' )->escaped();

			$res = <<<THEEND
<div class='interlanguageExtensionEditLinks'>
<div class="mw-interlanguageExtensionEditLinksExplanation"><p>$ple</p></div>
<ul>
THEEND;
			foreach ( $pagelinktitles as $title ) {
				$link = Linker::link( $title,$title->getText(), [], [ 'action' => 'formedit' ] );
				$res .= "<li>$link</li>\n";
			}
			$res .= <<<THEEND
</ul>
</div>
THEEND;

			$editPage->editFormTextBottom = $res;
		}

		return true;
	}

	/**
	 * Get Db key form and namespace of an article title.
	 *
	 * @param string $param Page title
	 * @return array
	 */
	function getKeyNS( $param ) {
		$paramTitle = Title::newFromText( $param );
		if ( $paramTitle ) {
			$dbKey = $paramTitle->getDBkey();
			$namespace = $paramTitle->getNamespace();
		} else {
			//If the title is malformed, try at least this
			$dbKey = strtr( $param, ' ', '_' );
			$namespace = 0;
		}
		return [ $dbKey, $namespace ];
	}

	/**
	 * Translate namespace from localized to the canonical form.
	 *
	 * @param string $param Page title
	 * @return string
	 */
	function translateNamespace( $param ) {
		list( $dbKey, $namespace ) = $this->getKeyNS( $param );
		if ( $namespace == 0 ) {
			return $dbKey;
		} else {
			$canonicalNamespaces = MediaWikiServices::getInstance()->getNamespaceInfo()->getCanonicalNamespaces();
			return $canonicalNamespaces[$namespace] . ":" . $dbKey;
		}
	}

	/**
	 * Displays a list of links to pages on the central wiki at the end of the language box.
	 *
	 * @param SkinTemplate $skin
	 * @param QuickTemplate $template
	 * @return true
	 */
	function onSkinTemplateOutputPageBeforeExec( $sktemplate, &$template ) {
		global $wgInterlanguageExtensionInterwiki;

		$out = $sktemplate->getOutput();
		$pagelinks = $out->getProperty( 'interlanguage_pages' ) ?? [];
		$pagelinktitles = $this->makePageLinkTitles( $pagelinks );

		// Allow quick page creation when the title will be the same
		if ( !$pagelinktitles && $wgInterlanguageExtensionInterwiki ) {
			$pagelinktitles[] = Title::newFromText(
				$wgInterlanguageExtensionInterwiki . self::getCanonicalTitleText( $sktemplate->getTitle() )
			);
		}

		foreach ( $pagelinktitles as $title ) {
			if ( !$title ) {
				continue;
			}
			$template->data['language_urls'][] = [
				'href' => $title->getFullURL( [ 'action' => 'formedit' ] ),
				'text' => wfMessage( 'interlanguage-editlinks' )->text(),
				'title' => $title->getText(),
				'class' => 'interwiki-interlanguage',
			];
		}

		return true;
	}

	/**
	 * Make an array of Titles from the array of links.
	 *
	 * @param array $pagelinks
	 * @return Title[] If there are no page links, an empty array is returned.
	 */
	function makePageLinkTitles( $pagelinks ) {
		global $wgInterlanguageExtensionInterwiki;

		$pagelinktitles = [];
		if ( is_array( $pagelinks ) ) {
			foreach ( $pagelinks as $page => $dummy ) {
				$title = Title::newFromText( $wgInterlanguageExtensionInterwiki . $this->translateNamespace( $page ) );
				if ( $title ) {
					$pagelinktitles[] = $title;
				}
			}
		}

		return $pagelinktitles;
	}

	/**
	 * Returns an array of names of pages on the central wiki which are linked to from a page
	 * on this wiki by {{interlanguage:}} magic. Pagenames are array keys.
	 *
	 * @param int $articleid ID of the article whose links should be returned.
	 * @return array If there are no pages linked, an empty array is returned.
	 */
	function loadPageLinks( $articleid ) {
		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$res = $dbr->select( 'page_props', 'pp_value', [ 'pp_page' => $articleid, 'pp_propname' => 'interlanguage_pages' ], __FUNCTION__);
		$pagelinks = [];
		$row = $res->fetchObject();
		if ( $row ) {
			$pagelinks = @unserialize( $row->pp_value, [ 'allowed_classes' => false ] );
		}

		return $pagelinks;
	}

	/**
	 * Preserve the links that are in the article; this will be called in case of an API error.
	 *
	 * @param int $articleid
	 * @return array
	 */
	function preservePageLinks( $articleid ) {
		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$a = $this->readLinksFromDB( $dbr, $articleid );
		$res = true;
		return [ $res, $a ];
	}

	/**
	 * Read interlanguage links from a database, and return them in the same format that API
	 * uses.
	 *
	 * @param \Wikimedia\Rdbms\IDatabase $dbr
	 * @param int $articleid ID of the article whose links should be returned.
	 * @return array[] The array with the links. If there are no links, an empty array is returned.
	 */
	function readLinksFromDB( $dbr, $articleid ) {
		$res = $dbr->select(
			[ 'langlinks' ],
			[ 'll_lang', 'll_title' ],
			[ 'll_from' => $articleid ],
			__FUNCTION__
		);
		$a = [];
		foreach( $res as $row ) {
			$a[] = [ 'lang' => $row->ll_lang, '*' => $row->ll_title ];
		}
		return $a;
	}

	/**
	 * Read effective central mappings. Native links take precedence, exactly
	 * as in the central LanguageLinks hook. Legacy central self-mappings
	 * must not override the source page's actual title.
	 * Only use this for the central database, not preservePageLinks().
	 */
	function readLinksFromCentralDB( $dbr, $articleid ): array {
		global $wgInterlanguageExtensionInterwiki;
		$centralLang = rtrim( (string)$wgInterlanguageExtensionInterwiki, ':' );
		// Both branches use their indexed source ID and share one SQL round trip.
		$nativeQuery = $dbr->newSelectQueryBuilder()
			->select( [ 'language' => 'll_lang', 'target' => 'll_title', 'is_native' => '1' ] )
			->from( 'langlinks' )
			->where( [ 'll_from' => $articleid ] );
		$fallbackQuery = $dbr->newSelectQueryBuilder()
			->select( [ 'language' => 'ill_lang', 'target' => 'ill_title', 'is_native' => '0' ] )
			->from( 'interlanguage_links' )
			->where( [ 'ill_from' => $articleid ] );
		$res = $dbr->newUnionQueryBuilder()
			->add( $nativeQuery )
			->add( $fallbackQuery )
			->all()
			->caller( __METHOD__ )
			->fetchResultSet();
		$native = [];
		$fallback = [];
		foreach ( $res as $row ) {
			if ( $row->language === $centralLang ) {
				continue;
			}
			$link = [ 'lang' => $row->language, '*' => $row->target ];
			if ( (int)$row->is_native === 1 ) {
				$native[$row->language] = $link;
			} else {
				$fallback[$row->language] = $link;
			}
		}
		return array_values( $native + $fallback );
	}

	/**
	 * Sort an array of links in-place
	 *
	 * @param array[] $a
	 */
	function sortLinks( &$a ) {
		global $wgInterlanguageExtensionSort;
		switch( $wgInterlanguageExtensionSort ) {
			case 'code':
				usort( $a, 'InterlanguageExtension::compareCode' );
				break;
			case 'alphabetic':
				usort( $a, 'InterlanguageExtension::compareAlphabetic' );
				break;
			case 'alphabetic_revised':
				usort( $a, 'InterlanguageExtension::compareAlphabeticRevised' );
				break;
		}
	}

	/**
	 * Convert an array of links to wikitext
	 *
	 * @param array[] $a
	 * @return string
	 */
	function linksToWiki( $a ) {
		global $wgLanguageCode;
		$res = '';
		foreach ( $a as $v ) {
			if ( $v['lang'] != $wgLanguageCode ) {
				$res .= "[[".$v['lang'].':'.$v['*']."]]";
			}
		}
		return $res;
	}

	/**
	 * Compare two interlanguage links by order of alphabet, based on language code.
	 *
	 * @param array $a
	 * @param array $b
	 * @return int
	 */
	static function compareCode( $a, $b ) {
		return strcmp( $a['lang'], $b['lang'] );
	}

	/**
	 * Compare two interlanguage links by order of alphabet, based on local language.
	 *
	 * List from http://meta.wikimedia.org/w/index.php?title=Interwiki_sorting_order&oldid=2022604#By_order_of_alphabet.2C_based_on_local_language
	 *
	 * @param array $a
	 * @param array $b
	 * @return int
	 */
	static function compareAlphabetic( $a, $b ) {
		global $wgInterlanguageExtensionSortPrepend;
		//
		static $order = [
			'ace', 'af', 'ak', 'als', 'am', 'ang', 'ab', 'ar', 'an', 'arc',
			'roa-rup', 'frp', 'as', 'ast', 'gn', 'av', 'ay', 'az', 'bm', 'bn',
			'zh-min-nan', 'nan', 'map-bms', 'ba', 'be', 'be-x-old', 'bh', 'bcl',
			'bi', 'bar', 'bo', 'bs', 'br', 'bg', 'bxr', 'ca', 'cv', 'ceb', 'cs',
			'ch', 'cbk-zam', 'ny', 'sn', 'tum', 'cho', 'co', 'cy', 'da', 'dk',
			'pdc', 'de', 'dv', 'nv', 'dsb', 'dz', 'mh', 'et', 'el', 'eml', 'en',
			'myv', 'es', 'eo', 'ext', 'eu', 'ee', 'fa', 'hif', 'fo', 'fr', 'fy',
			'ff', 'fur', 'ga', 'gv', 'gd', 'gl', 'gan', 'ki', 'glk', 'gu',
			'got', 'hak', 'xal', 'ko', 'ha', 'haw', 'hy', 'hi', 'ho', 'hsb',
			'hr', 'io', 'ig', 'ilo', 'bpy', 'id', 'ia', 'ie', 'iu', 'ik', 'os',
			'xh', 'zu', 'is', 'it', 'he', 'jv', 'kl', 'kn', 'kr', 'pam', 'krc',
			'ka', 'ks', 'csb', 'kk', 'kw', 'rw', 'ky', 'rn', 'sw', 'kv', 'kg',
			'ht', 'ku', 'kj', 'lad', 'lbe', 'lo', 'la', 'lv', 'lb', 'lt', 'lij',
			'li', 'ln', 'jbo', 'lg', 'lmo', 'hu', 'mk', 'mg', 'ml', 'mt', 'mi',
			'mr', 'arz', 'mzn', 'ms', 'cdo', 'mwl', 'mdf', 'mo', 'mn', 'mus',
			'my', 'nah', 'na', 'fj', 'nl', 'nds-nl', 'cr', 'ne', 'new', 'ja',
			'nap', 'ce', 'pih', 'no', 'nb', 'nn', 'nrm', 'nov', 'ii', 'oc',
			'mhr', 'or', 'om', 'ng', 'hz', 'uz', 'pa', 'pi', 'pag', 'pnb',
			'pap', 'ps', 'km', 'pcd', 'pms', 'tpi', 'nds', 'pl', 'tokipona',
			'tp', 'pnt', 'pt', 'aa', 'kaa', 'crh', 'ty', 'ksh', 'ro', 'rmy',
			'rm', 'qu', 'ru', 'sah', 'se', 'sm', 'sa', 'sg', 'sc', 'sco', 'stq',
			'st', 'tn', 'sq', 'scn', 'si', 'simple', 'sd', 'ss', 'sk', 'cu',
			'sl', 'szl', 'so', 'ckb', 'srn', 'sr', 'sh', 'su', 'fi', 'sv', 'tl',
			'ta', 'kab', 'roa-tara', 'tt', 'te', 'tet', 'th', 'ti', 'tg', 'to',
			'chr', 'chy', 've', 'tr', 'tk', 'tw', 'udm', 'bug', 'uk', 'ur',
			'ug', 'za', 'vec', 'vi', 'vo', 'fiu-vro', 'wa', 'zh-classical',
			'vls', 'war', 'wo', 'wuu', 'ts', 'yi', 'yo', 'zh-yue', 'diq', 'zea',
			'bat-smg', 'zh', 'zh-tw', 'zh-cn', ];

		if ( isset( $wgInterlanguageExtensionSortPrepend ) && is_array( $wgInterlanguageExtensionSortPrepend ) ) {
			$order = array_merge( $wgInterlanguageExtensionSortPrepend, $order );
			unset( $wgInterlanguageExtensionSortPrepend );
		}

		$a = array_search( $a['lang'], $order );
		$b = array_search( $b['lang'], $order );

		return ( $a > $b ) ? 1 : ( ( $a < $b ) ? - 1 : 0 );
	}

	/**
	 * Compare two interlanguage links by order of alphabet, based on local language (by first
	 * word).
	 *
	 * List from http://meta.wikimedia.org/w/index.php?title=Interwiki_sorting_order&oldid=2022604#By_order_of_alphabet.2C_based_on_local_language_.28by_first_word.29
	 *
	 * @param array $a
	 * @param array $b
	 * @return int
	 */
	static function compareAlphabeticRevised( $a, $b ) {
		global $wgInterlanguageExtensionSortPrepend;
		static $order = [
			'ace', 'af', 'ak', 'als', 'am', 'ang', 'ab', 'ar', 'an', 'arc',
			'roa-rup', 'frp', 'as', 'ast', 'gn', 'av', 'ay', 'az', 'id', 'ms',
			'bm', 'bn', 'zh-min-nan', 'nan', 'map-bms', 'jv', 'su', 'ba', 'be',
			'be-x-old', 'bh', 'bcl', 'bi', 'bar', 'bo', 'bs', 'br', 'bug', 'bg',
			'bxr', 'ca', 'ceb', 'cv', 'cs', 'ch', 'cbk-zam', 'ny', 'sn', 'tum',
			'cho', 'co', 'cy', 'da', 'dk', 'pdc', 'de', 'dv', 'nv', 'dsb', 'na',
			'dz', 'mh', 'et', 'el', 'eml', 'en', 'myv', 'es', 'eo', 'ext', 'eu',
			'ee', 'fa', 'hif', 'fo', 'fr', 'fy', 'ff', 'fur', 'ga', 'gv', 'sm',
			'gd', 'gl', 'gan', 'ki', 'glk', 'gu', 'got', 'hak', 'xal', 'ko',
			'ha', 'haw', 'hy', 'hi', 'ho', 'hsb', 'hr', 'io', 'ig', 'ilo',
			'bpy', 'ia', 'ie', 'iu', 'ik', 'os', 'xh', 'zu', 'is', 'it', 'he',
			'kl', 'kn', 'kr', 'pam', 'ka', 'ks', 'csb', 'kk', 'kw', 'rw', 'ky',
			'rn', 'sw', 'kv', 'kg', 'ht', 'ku', 'kj', 'lad', 'lbe', 'lo', 'la',
			'lv', 'to', 'lb', 'lt', 'lij', 'li', 'ln', 'jbo', 'lg', 'lmo', 'hu',
			'mk', 'mg', 'ml', 'krc', 'mt', 'mi', 'mr', 'arz', 'mzn', 'cdo',
			'mwl', 'mdf', 'mo', 'mn', 'mus', 'my', 'nah', 'fj', 'nl', 'nds-nl',
			'cr', 'ne', 'new', 'ja', 'nap', 'ce', 'pih', 'no', 'nb', 'nn',
			'nrm', 'nov', 'ii', 'oc', 'mhr', 'or', 'om', 'ng', 'hz', 'uz', 'pa',
			'pi', 'pag', 'pnb', 'pap', 'ps', 'km', 'pcd', 'pms', 'nds', 'pl',
			'pnt', 'pt', 'aa', 'kaa', 'crh', 'ty', 'ksh', 'ro', 'rmy', 'rm',
			'qu', 'ru', 'sah', 'se', 'sa', 'sg', 'sc', 'sco', 'stq', 'st', 'tn',
			'sq', 'scn', 'si', 'simple', 'sd', 'ss', 'sk', 'sl', 'cu', 'szl',
			'so', 'ckb', 'srn', 'sr', 'sh', 'fi', 'sv', 'tl', 'ta', 'kab',
			'roa-tara', 'tt', 'te', 'tet', 'th', 'vi', 'ti', 'tg', 'tpi',
			'tokipona', 'tp', 'chr', 'chy', 've', 'tr', 'tk', 'tw', 'udm', 'uk',
			'ur', 'ug', 'za', 'vec', 'vo', 'fiu-vro', 'wa', 'zh-classical',
			'vls', 'war', 'wo', 'wuu', 'ts', 'yi', 'yo', 'zh-yue', 'diq', 'zea',
			'bat-smg', 'zh', 'zh-tw', 'zh-cn', ];

		if ( isset( $wgInterlanguageExtensionSortPrepend ) && is_array( $wgInterlanguageExtensionSortPrepend ) ) {
			$order = array_merge( $wgInterlanguageExtensionSortPrepend, $order );
			unset( $wgInterlanguageExtensionSortPrepend );
		}

		$a = array_search( $a['lang'], $order );
		$b = array_search( $b['lang'], $order );

		return ( $a > $b ) ? 1 : ( ( $a < $b ) ? - 1 : 0 );
	}
}
