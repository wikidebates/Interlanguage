<?php

use MediaWiki\Deferred\LinksUpdate\LinksDeletionUpdate;
use MediaWiki\Deferred\LinksUpdate\LinksUpdate;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RenderedRevision;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;

/**
 * Optional central native register writer. No work on the page-view path.
 * Enable only after the private schema, database grants, all native mutation
 * paths and deployment/configuration boundary have been reviewed.
 */
final class InterlanguageNativeWitnessProducer {
	/** @var WeakMap<LinksUpdate,array>|null */
	private static ?WeakMap $candidates = null;
	/** @var WeakMap<LinksUpdate,array>|null */
	private static ?WeakMap $pending = null;

	public static function enabled(): bool {
		global $wgInterlanguageNativeWitnessWriterWiki;
		return is_string( $wgInterlanguageNativeWitnessWriterWiki ) &&
			$wgInterlanguageNativeWitnessWriterWiki !== '' &&
			$wgInterlanguageNativeWitnessWriterWiki === WikiMap::getCurrentWikiId() &&
			ExtensionRegistry::getInstance()->isLoaded( 'Interlanguage' );
	}

	/**
	 * DerivedPageDataUpdater has already materialized the canonical output
	 * before constructing its LinksUpdate and invoking this hook in 1.43.
	 * Never construct a new ParserOutput or recover a missing witness from SQL.
	 */
	public static function onRevisionDataUpdates( Title $title, RenderedRevision $rendered, array &$updates ): bool {
		if ( !self::enabled() ) {
			return true;
		}
		self::$candidates ??= new WeakMap();
		$matches = [];
		foreach ( $updates as $update ) {
			if ( $update instanceof LinksUpdate ) {
				unset( self::$candidates[$update] );
				$matches[] = $update;
			}
		}
		if ( $title->getNamespace() !== NS_MAIN || count( $matches ) !== 1 ||
			$matches[0] instanceof LinksDeletionUpdate ) {
			return true;
		}
		$update = $matches[0];
		// In the native caller this returns the existing materialized object;
		// the capture also refuses a different object or contradictory revision.
		try {
			$materialized = $rendered->getRevisionParserOutput( [ 'generate-html' => false ] );
		} catch ( Throwable $error ) {
			// No original output evidence; the native update must still
			// invalidate its previous generation before writing.
			return true;
		}
		$witness = InterlanguageNativeMappingWitness::capture( $title, $rendered, $materialized, $updates );
		if ( $witness !== null ) {
			self::$candidates[$update] = [ 'title' => clone $title, 'rendered' => $rendered,
				'output' => $materialized, 'witness' => $witness ];
		}
		return true;
	}

	/**
	 * Runs inside the native page-update serialization, before link writes.
	 * Every update (including deletion, non-main and unwitnessed updates)
	 * supersedes any previous register generation. A failed begin MUST stop
	 * the native update; do not catch it and keep an old committed witness.
	 */
	public static function onLinksUpdate( LinksUpdate $update ): bool {
		if ( !self::enabled() ) {
			return true;
		}
		self::$pending ??= new WeakMap();
		unset( self::$pending[$update] );
		$candidate = self::$candidates[$update] ?? null;
		if ( self::$candidates !== null ) {
			unset( self::$candidates[$update] );
		}
		$id = $update->getPageId();
		if ( !is_int( $id ) || $id <= 0 ) {
			throw new RuntimeException( 'Native witness update has no page identity' );
		}
		$witness = $candidate === null ? null : self::sameWitness( $update, $candidate, $id );
		$generation = InterlanguageNativeWitnessStore::begin( $id, $witness );
		if ( $witness !== null ) {
			self::$pending[$update] = [ 'pageid' => $id, 'generation' => $generation, 'candidate' => $candidate ];
		}
		return true;
	}

	private static function sameWitness( LinksUpdate $update, array $candidate, int $id ): ?array {
		if ( $update instanceof LinksDeletionUpdate || $update->getTitle()->getNamespace() !== NS_MAIN ||
			$update->getParserOutput() !== $candidate['output'] ||
			!$update->getParserOutput() instanceof ParserOutput ) {
			return null;
		}
		// A later hook or the deferred path may have changed the object.
		// Recheck the exact original witness without invoking the renderer.
		$current = InterlanguageNativeMappingWitness::capture(
			$candidate['title'], $candidate['rendered'], $candidate['output'], [ $update ]
		);
		return $current !== null && $current === $candidate['witness'] &&
			$current['pageid'] === $id ? $current : null;
	}

	/** Native AutoCommitUpdate invokes this after the link update committed. */
	public static function onLinksUpdateComplete( LinksUpdate $update, $ticket ): bool {
		$record = self::$pending[$update] ?? null;
		if ( $record === null ) {
			return true;
		}
		unset( self::$pending[$update] );
		if ( self::enabled() && self::sameWitness( $update, $record['candidate'], $record['pageid'] ) !== null ) {
			// A later native handler may have changed the output after begin.
			// Failure deliberately leaves an unreadable pending generation.
			InterlanguageNativeWitnessStore::complete( $record['pageid'], $record['generation'] );
		}
		return true;
	}
}
