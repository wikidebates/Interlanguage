<?php
/** Isolated contract checks. Native integration is a separate gate. */
namespace MediaWiki\WikiMap {
	class WikiMap {
		public static string $wiki = 'centralWiki';
		public static function getCurrentWikiId(): string { return self::$wiki; }
	}
}
namespace MediaWiki\Registration {
	class ExtensionRegistry {
		public static bool $central = true;
		public static function getInstance(): self { return new self(); }
		public function isLoaded( string $name ): bool {
			return $name === 'Interlanguage' && self::$central;
		}
	}
}
namespace MediaWiki\Title {
	class Title {
		public function __construct( public int $ns, public string $key, public string $fragment = '' ) {}
		public static function makeTitleSafe( $ns, $title ): self { return new self( $ns, $title ); }
		public function canExist(): bool { return $this->key !== ''; }
		public function isExternal(): bool { return false; }
		public function getFragment(): string { return $this->fragment; }
		public function getNamespace(): int { return $this->ns; }
		public function getDBkey(): string { return $this->key; }
		public function getText(): string { return str_replace( '_', ' ', $this->key ); }
		public function equals( self $other ): bool {
			return $this->ns === $other->ns && $this->key === $other->key && $this->fragment === $other->fragment;
		}
	}
}
namespace MediaWiki\Parser {
	class ParserOutput {
		public ?int $rev = null;
		public ?string $render = null;
		public bool $cacheable = true;
		public ?array $historicalSources = [];
		public function __construct( public array $links ) {}
		public function getCacheRevisionId(): ?int { return $this->rev; }
		public function getRenderId(): ?string { return $this->render; }
		public function isCacheable(): bool { return $this->cacheable; }
		public function getLanguageLinks(): array { return $this->links; }
	}
}
// Isolate the consumer contract. Real source extraction and permission
// checks are exercised against the pinned Core in Farm's native fixture.
namespace MediaWiki\Extension\Wikidebates\Reading {
	class FileTransclusionWitness {
		public static int $captures = 0;
		public static bool $public = true;
		public static ?array $observed = null;
		public static function capture( \MediaWiki\Parser\ParserOutput $output ): ?array {
			self::$captures++;
			return $output->historicalSources;
		}
		public static function valid( $sources ): bool {
			if ( !is_array( $sources ) || !array_is_list( $sources ) ) {
				return false;
			}
			$previous = 0;
			foreach ( $sources as $source ) {
				if ( !is_array( $source ) || count( $source ) !== 4 ||
					!is_int( $source['pageid'] ?? null ) || $source['pageid'] < 1 ||
					!is_int( $source['revision'] ?? null ) || $source['revision'] <= $previous ||
					!is_int( $source['namespace'] ?? null ) || $source['namespace'] < 0 ||
					!is_string( $source['title'] ?? null ) || $source['title'] === '' ) {
					return false;
				}
				$previous = $source['revision'];
			}
			return true;
		}
		public static function stillPublic( $sources ): bool {
			self::$observed = $sources;
			return self::$public && self::valid( $sources );
		}
	}
}
namespace MediaWiki\Revision {
	class RevisionRecord {
		public int $visibility = 0;
		public $wiki = false;
		public function __construct( public int $id, public int $pageid, public $page ) {}
		public function getId(): int { return $this->id; }
		public function getPageId(): int { return $this->pageid; }
		public function getPage() { return $this->page; }
		public function getVisibility(): int { return $this->visibility; }
		public function getWikiId() { return $this->wiki; }
	}
	class RenderedRevision {
		public bool $interface = false;
		public function __construct( public RevisionRecord $revision ) {}
		public function getRevision(): RevisionRecord { return $this->revision; }
		public function getOptions(): self { return $this; }
		public function getInterfaceMessage(): bool { return $this->interface; }
		// Any attempt to materialize another ParserOutput fails the test.
		public ?\MediaWiki\Parser\ParserOutput $materialized = null;
		public int $materializedRequests = 0;
		public function getRevisionParserOutput( array $hints = [] ): \MediaWiki\Parser\ParserOutput {
			$this->materializedRequests++;
			if ( $this->materialized === null || $hints !== [ 'generate-html' => false ] ) {
				throw new \LogicException( 'Lazy rendering forbidden' );
			}
			return $this->materialized;
		}
	}
}
namespace MediaWiki\Deferred\LinksUpdate {
	class LinksUpdate {
		public $revision = null;
		public function __construct( public $title, public $output, public int $id ) {}
		public function getPageId(): int { return $this->id; }
		public function getTitle() { return $this->title; }
		public function getParserOutput() { return $this->output; }
		public function getRevisionRecord() { return $this->revision; }
	}
	class LinksDeletionUpdate extends LinksUpdate {}
}
namespace Wikimedia\Rdbms {
	interface IDatabase { public const DBO_TRX = 1; }
	class ILoadBalancer {
		public const DB_PRIMARY = -1;
		public const CONN_TRX_AUTOCOMMIT = 1;
	}
}
namespace MediaWiki\Permissions {
	class PermissionManager {
		public const RIGOR_SECURE = 'secure';
		public bool $allowed = true;
		public $during = null;
		public int $checks = 0;
		public function userCan( $action, $user, $title, $rigor ): bool {
			if ( $action !== 'read' || $user !== 'anonymous' || $rigor !== self::RIGOR_SECURE ) {
				throw new \LogicException( 'Wrong permission context' );
			}
			$this->checks++;
			if ( $this->during !== null ) { ( $this->during )(); }
			return $this->allowed;
		}
	}
}
namespace MediaWiki {
	class NativeWitnessDB implements \Wikimedia\Rdbms\IDatabase {
		public string $domain = 'centralWiki';
		public int $role = -1;
		public string $type = 'mysql';
		public int $transaction = 0;
		public bool $implicitTransaction = false;
		public int $revision = 7;
		public int $visibility = 0;
		public int $redirect = 0;
		public string $touched = '20261215010000';
		public array $links = [ 'en:English:Subject', 'de:Deutsches Thema' ];
		public bool $supplemental = false;
		public bool $fail = false;
		public int $samples = 0;
		public array $register = [];
		private int $affected = 0;
		public function getDomainID(): string { return $this->domain; }
		public function getReferenceRole(): int { return $this->role; }
		public function getType(): string { return $this->type; }
		public function trxLevel(): int { return $this->transaction; }
		public function getFlag( $flag ): bool {
			if ( $flag !== \Wikimedia\Rdbms\IDatabase::DBO_TRX ) {
				throw new \LogicException( 'Wrong connection flag' );
			}
			return $this->implicitTransaction;
		}
		public function upsert( $table, $rows, $unique, $set, $caller ): void {
			if ( $this->fail || $table !== 'interlanguage_native_witness' || $unique !== [ 'inw_page' ] ||
				count( $rows ) !== 1 || $rows[0] !== [ 'inw_page' => $rows[0]['inw_page'] ] + $set ) {
				throw new \RuntimeException( 'Invalid register write' );
			}
			$this->register[$rows[0]['inw_page']] = $rows[0];
		}
		public function update( $table, $set, $conds, $caller ): void {
			$this->affected = 0;
			if ( $this->fail || $table !== 'interlanguage_native_witness' ) {
				throw new \RuntimeException( 'Invalid register update' );
			}
			$row = $this->register[$conds['inw_page']] ?? null;
			if ( $row !== null && array_intersect_key( $row, $conds ) === $conds ) {
				$this->register[$conds['inw_page']] = array_replace( $row, $set );
				$this->affected = 1;
			}
		}
		public function affectedRows(): int { return $this->affected; }
		public function selectRow( $tables, $fields, $conds, $caller, $opts = [], $join = [] ) {
			if ( $tables === 'interlanguage_native_witness' ) {
				if ( $this->fail ) { throw new \RuntimeException( 'Register unavailable' ); }
				$row = $this->register[$conds['inw_page']] ?? null;
				return $row === null ? false : (object)$row;
			}
			if ( $tables === 'page' ) {
				if ( $this->fail || $conds !== [ 'page_id' => 4, 'page_latest' => $this->revision,
					'page_namespace' => 0, 'page_title' => 'Central', 'page_is_redirect' => 0 ] || $this->redirect ) {
					return false;
				}
				return (object)[ 'page_id' => 4, 'page_latest' => $this->revision, 'page_touched' => $this->touched ];
			}
			if ( $this->domain === 'dependentWiki' ) {
				if ( $this->fail || $conds !== [ 'p.page_namespace' => 0, 'p.page_title' => 'Peer' ] ) {
					return false;
				}
				return (object)[ 'page_id' => 19, 'page_latest' => $this->revision,
					'page_touched' => $this->touched, 'page_is_redirect' => $this->redirect,
					'rev_deleted' => $this->visibility ];
			}
			$this->samples++;
			if ( $this->fail ) { throw new \RuntimeException( 'DB unavailable' ); }
			if ( $conds['p.page_id'] !== 4 || $conds['p.page_namespace'] !== 0 ||
				$conds['p.page_title'] !== 'Central' || $conds['p.page_latest'] !== $this->revision ) {
				return false;
			}
			return (object)[ 'page_id' => 4, 'page_latest' => $this->revision,
				'page_touched' => $this->touched, 'page_is_redirect' => $this->redirect,
				'rev_deleted' => $this->visibility ];
		}
		public function select( $table, $fields, $conds, $caller, $opts ): array {
			if ( $table !== 'langlinks' || $conds !== [ 'll_from' => 4 ] || !in_array( $opts, [ [ 'LIMIT' => 129 ], [ 'LIMIT' => 2 ] ], true ) ) {
				throw new \LogicException( 'Wrong native row query' );
			}
			return array_map( static function ( $link ) {
				[ $lang, $title ] = explode( ':', $link, 2 );
				return (object)[ 'll_lang' => $lang, 'll_title' => $title ];
			}, array_slice( $this->links, 0, $opts['LIMIT'] ) );
		}
		public function selectField( $table, $field, $conds, $caller ) {
			if ( $table !== 'interlanguage_links' || $field !== 'ill_from' || $conds !== [ 'ill_from' => 4 ] ) {
				throw new \LogicException( 'Wrong supplemental query' );
			}
			return $this->supplemental ? '4' : false;
		}
	}
	class MediaWikiServices {
		public static ?self $instance = null;
		public NativeWitnessDB $db;
		public int $writerRequests = 0;
		public int $observationRequests = 0;
		public ?NativeWitnessDB $writer = null;
		public ?NativeWitnessDB $central = null;
		public \MediaWiki\Permissions\PermissionManager $permissions;
		public function __construct() {
			$this->db = new NativeWitnessDB();
			$this->permissions = new \MediaWiki\Permissions\PermissionManager();
		}
		public static function getInstance(): self { return self::$instance ??= new self(); }
		public function getConnectionProvider(): self { return $this; }
		public function getPrimaryDatabase(): NativeWitnessDB {
			$this->writerRequests++;
			return $this->writer ?? $this->db;
		}
		public function getDBLoadBalancer(): self { return $this; }
		public function getConnection( $role, $groups, $wiki, $flags ): NativeWitnessDB {
			if ( $role !== \Wikimedia\Rdbms\ILoadBalancer::DB_PRIMARY || $groups !== [] ||
				( $wiki !== false && $wiki !== 'centralWiki' ) || $flags !== \Wikimedia\Rdbms\ILoadBalancer::CONN_TRX_AUTOCOMMIT ) {
				throw new \LogicException( 'Observation did not request independent primary autocommit' );
			}
			$this->observationRequests++;
			return $wiki === false ? $this->db : $this->central;
		}
		public function getPermissionManager() { return $this->permissions; }
		public function getUserFactory(): self { return $this; }
		public function newAnonymous(): string { return 'anonymous'; }
	}
}
namespace {
	use MediaWiki\Deferred\LinksUpdate\LinksDeletionUpdate;
	use MediaWiki\Deferred\LinksUpdate\LinksUpdate;
	use MediaWiki\MediaWikiServices;
	use MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness;
	use MediaWiki\Parser\ParserOutput;
	use MediaWiki\Revision\RenderedRevision;
	use MediaWiki\Revision\RevisionRecord;
	use MediaWiki\Title\Title;
	use MediaWiki\WikiMap\WikiMap;

	require_once dirname( __DIR__ ) . '/InterlanguageNativeMappingWitness.php';
	require_once dirname( __DIR__ ) . '/InterlanguageNativeWitnessStore.php';
	require_once dirname( __DIR__ ) . '/InterlanguageNativeWitnessProducer.php';
	require_once dirname( __DIR__ ) . '/InterlanguageDirectPairObservation.php';
	require_once dirname( __DIR__ ) . '/InterlanguageAuthenticatedPairObservation.php';
	require_once dirname( __DIR__ ) . '/InterlanguagePrivatePairTransport.php';
	define( 'NS_MAIN', 0 );
	class InterlanguageExtension {
		public static array $mapping = [];
		public function inspectAutomaticMapping( $local, $central, Title $title ): array {
			return self::$mapping;
		}
	}

	function checkNativeWitness( bool $ok, string $label ): void {
		if ( !$ok ) { throw new \RuntimeException( $label ); }
	}
	$title = new Title( 0, 'Central' );
	$page = new class {
		public function getWikiId() { return false; }
		public function getId(): int { return 4; }
		public function getNamespace(): int { return 0; }
		public function getDBkey(): string { return 'Central'; }
	};
	$revision = new RevisionRecord( 7, 4, $page );
	$rendered = new RenderedRevision( $revision );
	$output = new ParserOutput( [ 'de:Deutsches Thema', 'en:English:Subject' ] );
	$update = new LinksUpdate( $title, $output, 4 );
	$capture = static fn ( $updates = null, $po = null ) =>
		InterlanguageNativeMappingWitness::capture( $title, $rendered, $po ?? $output, $updates ?? [ $update ] );
	$witness = $capture();
	checkNativeWitness( $witness !== null && $witness['revision'] === 7 &&
		$witness['cache_revision'] === null && $witness['render_id'] === null, 'Actual producer before cache publication' );
	$observe = static fn ( $w = null ) => InterlanguageNativeMappingWitness::observesCurrentNativeRows( $w ?? $witness );
	$services = MediaWikiServices::getInstance();
	$db = $services->db;
	$permissions = $services->permissions;
	checkNativeWitness( $observe() && $db->samples === 2 && $permissions->checks === 1, 'Two source observations around local permission' );
	checkNativeWitness( $capture( [ $update, $update ] ) === null, 'Ambiguous update' );
	checkNativeWitness( $capture( [] ) === null, 'No update' );
	checkNativeWitness( $capture( [ new LinksDeletionUpdate( $title, $output, 4 ) ] ) === null, 'Deletion update' );
	checkNativeWitness( $capture( [ new LinksUpdate( $title, $output, 5 ) ] ) === null, 'Wrong page ID' );
	checkNativeWitness( $capture( [ new LinksUpdate( new Title( 0, 'Other' ), $output, 4 ) ] ) === null, 'Wrong title' );
	checkNativeWitness( $capture( [ $update ], clone $output ) === null, 'Not exact materialized output' );
	$output->rev = 6;
	checkNativeWitness( $capture() === null, 'Contradictory cache revision' );
	$output->rev = 7;
	$output->render = 'native-render-id';
	checkNativeWitness( $capture()['render_id'] === 'native-render-id', 'Existing cache identity retained' );
	$update->revision = new RevisionRecord( 6, 4, $page );
	checkNativeWitness( $capture() === null, 'Contradictory LinksUpdate revision' );
	$update->revision = null;
	$revision->visibility = 1;
	checkNativeWitness( $capture() === null, 'Hidden original producer' );
	$revision->visibility = 0;
	$revision->wiki = 'foreignWiki';
	checkNativeWitness( $capture() === null, 'Foreign producer' );
	$revision->wiki = false;
	$rendered->interface = true;
	checkNativeWitness( $capture() === null, 'Interface parse' );
	$rendered->interface = false;
	$output->cacheable = false;
	checkNativeWitness( $capture() === null, 'Uncacheable output' );
	$output->cacheable = true;
	$links = $output->links;
	foreach ( [
		[ 'en:First', 'en:Second' ], [ 'en:' ], [ 'bad language:Topic' ],
		[ 'en:' . str_repeat( 'x', 256 ) ], array_fill( 0, 129, 'en:Topic' ),
		[ 'en:Bad' . "\x00" ], [ 'en:' . "\xff" ],
	] as $bad ) {
		$output->links = $bad;
		checkNativeWitness( $capture() === null, 'Reject invalid native group' );
	}
	$output->links = $links;
	$db->revision = 8;
	checkNativeWitness( !$observe(), 'Old producer refused even if native rows match' );
	$db->revision = 7;
	$db->visibility = 1;
	checkNativeWitness( !$observe(), 'Historical producer no longer public' );
	$db->visibility = 0;
	$db->redirect = 1;
	checkNativeWitness( !$observe(), 'Redirect refused' );
	$db->redirect = 0;
	$db->links = [ 'en:English:Subject', 'de:Deutsches_Thema' ];
	checkNativeWitness( !$observe(), 'Exact row bytes, not title normalization' );
	$db->links = $links;
	$db->supplemental = true;
	checkNativeWitness( !$observe(), 'Supplemental group outside this native scope' );
	$db->supplemental = false;
	$permissions->allowed = false;
	checkNativeWitness( !$observe(), 'Permission denied with unchanged rows' );
	$permissions->allowed = true;
	foreach ( [
		static function () use ( $db ) { $db->revision = 8; },
		static function () use ( $db ) { $db->visibility = 1; },
		static function () use ( $db ) { $db->links = [ 'en:Other' ]; },
		static function () use ( $db ) { $db->touched = '20261215010001'; },
		static function () use ( $db ) { $db->supplemental = true; },
	] as $mutate ) {
		$permissions->during = $mutate;
		checkNativeWitness( !$observe(), 'Change around permission observation' );
		$db->revision = 7;
		$db->visibility = 0;
		$db->links = $links;
		$db->touched = '20261215010000';
		$db->supplemental = false;
	}
	$permissions->during = null;
	$db->role = 0;
	checkNativeWitness( !$observe(), 'Replica refused' );
	$db->role = -1;
	$db->domain = 'otherWiki';
	checkNativeWitness( !$observe(), 'Wrong database domain' );
	$db->domain = 'centralWiki';
	WikiMap::$wiki = 'otherWiki';
	checkNativeWitness( !$observe(), 'Wrong runtime wiki' );
	WikiMap::$wiki = 'centralWiki';
	$db->fail = true;
	checkNativeWitness( !$observe(), 'Unavailable database' );
	$db->fail = false;
	$wrong = $witness;
	$wrong['native_sha256'] = str_repeat( '0', 64 );
	checkNativeWitness( !$observe( $wrong ), 'Wrong binding' );
	checkNativeWitness( $observe(), 'Original observation restored' );
	echo "INTERLANGUAGE_NATIVE_PRODUCER_WITNESS=PASS\n";

	// Private register: no callback or storage is wired to runtime hooks.
	$store = InterlanguageNativeWitnessStore::class;
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Absent register entry' );
	$first = $store::begin( 4, $witness );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Pending generation refuses' );
	checkNativeWitness( $store::complete( 4, $first ), 'Matching completion' );
	checkNativeWitness( $store::readObserved( 4 ) === $witness, 'Committed observation' );
	checkNativeWitness( !$store::complete( 4, $first ), 'Duplicate completion refuses' );
	$second = $store::begin( 4, $witness );
	$third = $store::begin( 4, $witness );
	checkNativeWitness( $first !== $second && $second !== $third, 'Independent generations for identical producer' );
	checkNativeWitness( !$store::complete( 4, $second ), 'Stale completion cannot publish' );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Still pending after stale completion' );
	checkNativeWitness( $store::complete( 4, $third ), 'Current generation completes' );
	$permissions->allowed = false;
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Committed row does not bypass permission' );
	$permissions->allowed = true;
	$null = $store::begin( 4, null );
	checkNativeWitness( !$store::complete( 4, $null ) && $store::readObserved( 4 ) === null,
		'Unwitnessed update invalidates previous observation' );
	$wrong = $store::begin( 4, array_replace( $witness, [ 'pageid' => 5 ] ) );
	checkNativeWitness( !$store::complete( 4, $wrong ), 'Wrong subject cannot publish' );
	$pending = $store::begin( 4, $witness );
	$permissions->during = static function () use ( $store, $witness, $permissions ) {
		$permissions->during = null;
		$store::begin( 4, $witness );
	};
	checkNativeWitness( !$store::complete( 4, $pending ), 'CAS refuses generation replaced during observation' );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Concurrent replacement remains pending' );
	$last = $store::begin( 4, $witness );
	checkNativeWitness( $store::complete( 4, $last ), 'Restore committed observation' );
	$permissions->during = static function () use ( $store, $permissions ) {
		$permissions->during = null;
		$store::begin( 4, null );
	};
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Read refuses generation changed during observation' );
	$last = $store::begin( 4, $witness );
	checkNativeWitness( $store::complete( 4, $last ), 'Restore for corruption check' );
	$db->register[4]['inw_payload'] = '{';
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Corrupt payload refuses' );
	$db->fail = true;
	checkNativeWitness( $store::readObserved( 4 ) === null && !$store::complete( 4, $last ), 'Unavailable register refuses' );
	$threw = false;
	try { $store::begin( 4, $witness ); } catch ( \RuntimeException $error ) { $threw = true; }
	checkNativeWitness( $threw, 'Failed invalidation must propagate to writer' );
	$db->fail = false;
	echo "INTERLANGUAGE_NATIVE_WITNESS_REGISTER=PASS\n";

	// Real production hook class, with the same isolated native DB doubles.
	$producer = InterlanguageNativeWitnessProducer::class;
	$wgInterlanguageNativeWitnessWriterWiki = false;
	$rendered->materialized = $output;
	$updates = [ $update ];
	$before = $services->writerRequests;
	$producer::onRevisionDataUpdates( $title, $rendered, $updates );
	$producer::onLinksUpdate( $update );
	$producer::onLinksUpdateComplete( $update, null );
	checkNativeWitness( $services->writerRequests === $before && $rendered->materializedRequests === 0,
		'Disabled writer performs no work' );
	$wgInterlanguageNativeWitnessWriterWiki = 'otherWiki';
	$producer::onRevisionDataUpdates( $title, $rendered, $updates );
	$producer::onLinksUpdate( $update );
	checkNativeWitness( $services->writerRequests === $before, 'Wrong wiki refuses writer' );
	$wgInterlanguageNativeWitnessWriterWiki = 'centralWiki';
	\MediaWiki\Registration\ExtensionRegistry::$central = false;
	$producer::onLinksUpdate( $update );
	checkNativeWitness( $services->writerRequests === $before, 'Dependent runtime refuses writer' );
	\MediaWiki\Registration\ExtensionRegistry::$central = true;
	$producer::onRevisionDataUpdates( $title, $rendered, $updates );
	$producer::onLinksUpdate( $update );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Native pending before completion' );
	$producer::onLinksUpdateComplete( $update, null );
	checkNativeWitness( $store::readObserved( 4 ) === $capture(), 'Exact native update completes' );
	$committed = $db->register;
	$producer::onLinksUpdateComplete( $update, null );
	checkNativeWitness( $db->register === $committed, 'Duplicate completion no-op' );
	$otherUpdate = new LinksUpdate( $title, $output, 4 );
	$producer::onRevisionDataUpdates( $title, $rendered, $updates );
	$producer::onLinksUpdate( $update );
	$next = [ $otherUpdate ];
	$producer::onRevisionDataUpdates( $title, $rendered, $next );
	$producer::onLinksUpdate( $otherUpdate );
	$producer::onLinksUpdateComplete( $update, null );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Old hook completion cannot publish over new generation' );
	$producer::onLinksUpdateComplete( $otherUpdate, null );
	checkNativeWitness( $store::readObserved( 4 ) !== null, 'Matching newer update completes' );
	$producer::onRevisionDataUpdates( $title, $rendered, $updates );
	$output->historicalSources = [ [ 'pageid' => 6, 'revision' => 10, 'namespace' => 0, 'title' => 'Changed' ] ];
	$producer::onLinksUpdate( $update );
	$producer::onLinksUpdateComplete( $update, null );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Changed original source manifest refuses' );
	$output->historicalSources = [];
	$producer::onRevisionDataUpdates( $title, $rendered, $updates );
	$producer::onLinksUpdate( $update );
	$output->historicalSources = [ [ 'pageid' => 6, 'revision' => 10, 'namespace' => 0, 'title' => 'Late' ] ];
	$producer::onLinksUpdateComplete( $update, null );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Mutation after begin cannot complete' );
	$output->historicalSources = [];
	$rendered->materialized = null;
	$producer::onRevisionDataUpdates( $title, $rendered, $updates );
	$producer::onLinksUpdate( $update );
	$producer::onLinksUpdateComplete( $update, null );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Missing materialized output leaves pending' );
	$rendered->materialized = $output;
	$producer::onRevisionDataUpdates( $title, $rendered, $updates );
	$producer::onLinksUpdate( $update );
	$producer::onLinksUpdateComplete( $update, null );
	checkNativeWitness( $store::readObserved( 4 ) !== null, 'Restore native witness' );
	$producer::onLinksUpdate( $update );
	$producer::onLinksUpdateComplete( $update, null );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Unwitnessed update supersedes register' );
	$producer::onRevisionDataUpdates( $title, $rendered, $updates );
	$producer::onLinksUpdate( $update );
	$producer::onLinksUpdateComplete( $update, null );
	$deletion = new LinksDeletionUpdate( $title, $output, 4 );
	$producer::onLinksUpdate( $deletion );
	$producer::onLinksUpdateComplete( $deletion, null );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Deletion invalidates without completion' );
	$producer::onRevisionDataUpdates( $title, $rendered, $updates );
	$db->fail = true;
	$threw = false;
	try { $producer::onLinksUpdate( $update ); } catch ( \RuntimeException $error ) { $threw = true; }
	checkNativeWitness( $threw, 'Failed begin stops native writer' );
	$db->fail = false;
	$producer::onLinksUpdateComplete( $update, null );
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Failed begin cannot complete' );
	$wgInterlanguageNativeWitnessWriterWiki = false;
	echo "INTERLANGUAGE_NATIVE_WITNESS_PRODUCER_HOOKS=PASS\n";


	// Deliberately give the ordinary writer a separate stale snapshot.
	// No observation, including completion, may consult it or commit it.
	$services->writer = clone $db;
	$services->writer->revision = 6;
	$services->writer->transaction = 1;
	$services->writer->implicitTransaction = true;
	$writerRequests = $services->writerRequests;
	$pending = $store::begin( 4, $witness );
	checkNativeWitness( $services->writerRequests === $writerRequests + 1,
		'Begin uses the caller writer connection' );
	checkNativeWitness( $store::readObserved( 4 ) === null && !$store::complete( 4, $pending ),
		'Uncommitted writer register is not visible on observation connection' );
	$writerRequests = $services->writerRequests;
	checkNativeWitness( $observe(), 'Fresh source observation independent of stale writer' );
	$db->revision = 8;
	checkNativeWitness( !$observe(), 'Fresh connection sees changed revision' );
	$db->revision = 7;
	foreach ( [ 'transaction' => 1, 'implicitTransaction' => true, 'type' => 'sqlite' ] as $field => $value ) {
		$previous = $db->$field;
		$db->$field = $value;
		checkNativeWitness( !$observe() && $store::readObserved( 4 ) === null &&
			!$store::complete( 4, $pending ), 'Unsupported observation connection refuses' );
		$db->$field = $previous;
	}
	checkNativeWitness( $services->writerRequests === $writerRequests &&
		$services->writer->transaction === 1 && $services->writer->implicitTransaction,
		'Observation never touches or commits writer transaction' );
	$services->writer = null;
	$last = $store::begin( 4, $witness );
	$permissions->during = static function () use ( $db ) { $db->implicitTransaction = true; };
	checkNativeWitness( !$store::complete( 4, $last ), 'Permission hook changed observation connection mode' );
	$permissions->during = null;
	$db->implicitTransaction = false;
	checkNativeWitness( $store::complete( 4, $last ) && $store::readObserved( 4 ) === $witness,
		'Autocommit observation and conditional completion' );
	echo "INTERLANGUAGE_NATIVE_WITNESS_AUTOCOMMIT=PASS\n";

	// Original historical dependencies are required even when the
	// original root revision and native link rows are unchanged.
	$legacy = $witness;
	$legacy['version'] = 1;
	unset( $legacy['sources'] );
	checkNativeWitness( !$observe( $legacy ), 'Legacy witness has no original source manifest' );
	$token = $store::begin( 4, $legacy );
	checkNativeWitness( !$store::complete( 4, $token ), 'Legacy register candidate cannot publish' );
	$output->historicalSources = null;
	checkNativeWitness( $capture() === null, 'Core refuses unsupported source boundary' );
	$output->historicalSources = [ [ 'revision' => 11 ] ];
	checkNativeWitness( $capture() === null, 'Malformed original source manifest refused' );
	$sources = [ [ 'pageid' => 9, 'revision' => 11, 'namespace' => 10, 'title' => 'Original' ] ];
	$output->historicalSources = $sources;
	$historical = $capture();
	checkNativeWitness( $historical !== null && $historical['version'] === 2 &&
		$historical['sources'] === $sources, 'Exact Core manifest bound to original producer' );
	$output->historicalSources = [ [ 'pageid' => 9, 'revision' => 12, 'namespace' => 10, 'title' => 'Original' ] ];
	$captures = FileTransclusionWitness::$captures;
	checkNativeWitness( $observe( $historical ) && FileTransclusionWitness::$observed === $sources,
		'Observe original sources instead of reconstructing current ones' );
	$token = $store::begin( 4, $historical );
	FileTransclusionWitness::$public = false;
	checkNativeWitness( !$observe( $historical ) && !$store::complete( 4, $token ) &&
		$store::readObserved( 4 ) === null, 'Revoked original source refuses completion and read' );
	FileTransclusionWitness::$public = true;
	checkNativeWitness( $store::complete( 4, $token ) && $store::readObserved( 4 ) === $historical,
		'Original source public observation restored' );
	FileTransclusionWitness::$public = false;
	checkNativeWitness( $store::readObserved( 4 ) === null, 'Committed register cannot bypass source revocation' );
	FileTransclusionWitness::$public = true;
	checkNativeWitness( FileTransclusionWitness::$captures === $captures &&
		FileTransclusionWitness::$observed === $sources, 'Read path never recaptures source manifest' );
	echo "INTERLANGUAGE_NATIVE_HISTORICAL_SOURCES=PASS\n";

	// Deliberately narrow direct pair. The source observation contains
	// neither the private source manifest nor the register generation.
	$pair = InterlanguageDirectPairObservation::class;
	$wgLanguageCode = 'fr';
	// Real central registration does not define the dependent settings.
	unset( $wgInterlanguageExtensionInterwiki, $wgInterlanguageExtensionDB );
	checkNativeWitness( $pair::source( 4, 'en', 'English:Subject' ) === null,
		'Multiple native links are outside the direct pair scope' );
	$output->links = [ 'en:Peer' ];
	$db->links = [ 'en:Peer' ];
	$one = $capture();
	$token = $store::begin( 4, $one );
	checkNativeWitness( $store::complete( 4, $token ), 'Commit direct producer' );
	$source = $pair::source( 4, 'en', 'Peer' );
	checkNativeWitness( $source === [
		'version' => 1, 'wiki' => 'centralWiki', 'language' => 'fr',
		'pageid' => 4, 'revision' => 7, 'title' => 'Central',
		'peer_language' => 'en', 'peer_title' => 'Peer',
	], 'Minimal source observation, no private fields' );
	checkNativeWitness( $pair::source( 4, 'en', 'Other' ) === null &&
		$pair::source( 4, 'de', 'Peer' ) === null, 'Wrong exact pair refused' );
	$wgInterlanguageExtensionDB = 'foreignWiki';
	checkNativeWitness( $pair::source( 4, 'en', 'Peer' ) === null, 'Mixed central/dependent configuration refused' );
	unset( $wgInterlanguageExtensionDB );
	\MediaWiki\Registration\ExtensionRegistry::$central = false;
	checkNativeWitness( $pair::source( 4, 'en', 'Peer' ) === null, 'Unregistered central role refused' );
	\MediaWiki\Registration\ExtensionRegistry::$central = true;
	FileTransclusionWitness::$public = false;
	checkNativeWitness( $pair::source( 4, 'en', 'Peer' ) === null, 'Source dependency revoked' );
	FileTransclusionWitness::$public = true;
	$central = $db;
	$local = new \MediaWiki\NativeWitnessDB();
	$local->domain = 'dependentWiki';
	$local->revision = 20;
	$services->db = $local;
	$services->central = $central;
	WikiMap::$wiki = 'dependentWiki';
	\MediaWiki\Registration\ExtensionRegistry::$central = false;
	$wgInterlanguageExtensionDB = 'centralWiki';
	$wgInterlanguageExtensionInterwiki = 'fr:';
	$wgLanguageCode = 'en';
	$peer = new Title( 0, 'Peer' );
	InterlanguageExtension::$mapping = [
		'state' => 'native', 'central' => [ 'pageid' => 4, 'namespace' => 0, 'title' => 'Central' ],
		'links' => [ [ 'lang' => 'fr', '*' => 'Central' ] ], 'centralTitle' => 'Central',
	];
	$match = static fn () => $pair::dependent( $source, $peer );
	\MediaWiki\Registration\ExtensionRegistry::$central = true;
	checkNativeWitness( $match() === null, 'Mixed dependent/central registration refused' );
	\MediaWiki\Registration\ExtensionRegistry::$central = false;
	checkNativeWitness( $match() === [
		'wiki' => 'dependentWiki', 'pageid' => 19, 'revision' => 20,
		'namespace' => 0, 'title' => 'Peer', 'source' => $source,
	], 'Independent target identity and exact pair' );
	checkNativeWitness( $pair::dependent( $source, new Title( 0, 'Other' ) ) === null &&
		$pair::dependent( $source + [ 'sources' => [] ], $peer ) === null,
		'Wrong subject and private/extra fields refuse' );
	$permissions->allowed = false;
	checkNativeWitness( $match() === null, 'Target permission denied' );
	$permissions->allowed = true;
	$local->visibility = 1;
	checkNativeWitness( $match() === null, 'Target hidden' );
	$local->visibility = 0;
	$central->revision = 8;
	checkNativeWitness( $match() === null, 'Source revision changed' );
	$central->revision = 7;
	$central->links[] = 'de:Third';
	checkNativeWitness( $match() === null, 'Third language refuses' );
	$central->links = [ 'en:Peer' ];
	$central->supplemental = true;
	checkNativeWitness( $match() === null, 'Supplemental group refuses' );
	$central->supplemental = false;
	$savedMapping = InterlanguageExtension::$mapping;
	InterlanguageExtension::$mapping = [ 'state' => 'ambiguous-native' ];
	checkNativeWitness( $match() === null, 'Resolver ambiguity refuses' );
	InterlanguageExtension::$mapping = $savedMapping;
	$permissions->during = static function () use ( $local ) { $local->revision = 21; };
	checkNativeWitness( $match() === null, 'Target revision changed around permission' );
	$permissions->during = null;
	$local->revision = 20;
	checkNativeWitness( $match() !== null, 'Direct pair restored' );
	echo "INTERLANGUAGE_DIRECT_PAIR_OBSERVATION=PASS\n";

	// Authentication is tested with the existing isolated source/target
	// runtimes. Native transport, shared fence and admission are separate.
	$auth = InterlanguageAuthenticatedPairObservation::class;
	$approvedPair = [
		'source_wiki' => 'centralWiki', 'source_language' => 'fr', 'source_epoch' => str_repeat( 'a', 64 ),
		'dependent_wiki' => 'dependentWiki', 'dependent_language' => 'en', 'dependent_epoch' => str_repeat( 'b', 64 ),
	];
	$key = random_bytes( 32 );
	$otherKey = random_bytes( 32 );
	$beSource = static function () use ( $services, $central ) {
		global $wgLanguageCode, $wgInterlanguageExtensionDB, $wgInterlanguageExtensionInterwiki;
		WikiMap::$wiki = 'centralWiki';
		\MediaWiki\Registration\ExtensionRegistry::$central = true;
		$wgLanguageCode = 'fr';
		$wgInterlanguageExtensionDB = null;
		$wgInterlanguageExtensionInterwiki = null;
		$services->db = $central;
	};
	$beDependent = static function () use ( $services, $local ) {
		global $wgLanguageCode, $wgInterlanguageExtensionDB, $wgInterlanguageExtensionInterwiki;
		WikiMap::$wiki = 'dependentWiki';
		\MediaWiki\Registration\ExtensionRegistry::$central = false;
		$wgLanguageCode = 'en';
		$wgInterlanguageExtensionDB = 'centralWiki';
		$wgInterlanguageExtensionInterwiki = 'fr:';
		$services->db = $local;
	};
	checkNativeWitness( $auth::challenge( $approvedPair, 4, 'Peer', 'short' ) === null,
		'Wrong key length refused' );
	$request = $auth::challenge( $approvedPair, 4, 'Peer', $key );
	$another = $auth::challenge( $approvedPair, 4, 'Peer', $key );
	checkNativeWitness( is_array( $request ) && is_array( $another ) &&
		$request['nonce'] !== $another['nonce'], 'Independent random challenges' );
	checkNativeWitness( $auth::answer( $request, $approvedPair, $key ) === null, 'Dependent cannot answer' );
	$beSource();
	checkNativeWitness( $auth::challenge( $approvedPair, 4, 'Peer', $key ) === null, 'Source cannot challenge' );
	$observations = $services->observationRequests;
	$rotatedPair = $approvedPair;
	$rotatedPair['source_epoch'] = str_repeat( 'c', 64 );
	$tampered = $request;
	$tampered['source_pageid']++;
	$expired = $request;
	$expired['issued_at'] -= 30;
	// Correct MAC on an expired challenge, so this is not just a MAC test.
	$expired['mac'] = hash_hmac( 'sha256', "wikidebates:interlanguage:direct-pair:request:v1\0" .
		json_encode( [ 1, array_values( $approvedPair ), 4, 'Peer', $expired['nonce'], $expired['issued_at'] ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), $key );
	checkNativeWitness( $auth::answer( $request, $approvedPair, $otherKey ) === null &&
		$auth::answer( $request, $rotatedPair, $key ) === null &&
		$auth::answer( $tampered, $approvedPair, $key ) === null &&
		$auth::answer( $expired, $approvedPair, $key ) === null &&
		$auth::answer( $request + [ 'extra' => true ], $approvedPair, $key ) === null &&
		$services->observationRequests === $observations, 'Bad authentication refuses before observing SQL' );
	FileTransclusionWitness::$public = false;
	checkNativeWitness( $auth::answer( $request, $approvedPair, $key ) === null, 'No signed source after historical revocation' );
	FileTransclusionWitness::$public = true;
	$permissions->allowed = false;
	checkNativeWitness( $auth::answer( $request, $approvedPair, $key ) === null, 'No signed source after permission loss' );
	$permissions->allowed = true;
	$response = $auth::answer( $request, $approvedPair, $key );
	checkNativeWitness( is_array( $response ) && $response['observation'] === $source,
		'Source signs only minimal current native observation' );
	$beDependent();
	$pending = $another;
	checkNativeWitness( $auth::consume( $pending, $response, $approvedPair, $key ) === null && $pending === null,
		'Another challenge refuses response and is consumed' );
	$badResponse = $response;
	$badResponse['observation']['revision']++;
	$pending = $request;
	checkNativeWitness( $auth::consume( $pending, $badResponse, $approvedPair, $key ) === null &&
		$pending === null, 'Tampered response refused and challenge consumed' );
	$pending = $request;
	checkNativeWitness( $auth::consume( $pending, $response, $rotatedPair, $key ) === null &&
		$pending === null, 'Changed approved pair refused' );
	$pending = $request;
	checkNativeWitness( $auth::consume( $pending, $response + [ 'extra' => true ], $approvedPair, $key ) === null &&
		$pending === null, 'Extra response fields refused' );
	$pending = $request;
	$verified = $auth::consume( $pending, $response, $approvedPair, $key );
	checkNativeWitness( $verified === $source && $pending === null, 'Exact authenticated observation returned once' );
	checkNativeWitness( $auth::consume( $pending, $response, $approvedPair, $key ) === null,
		'Consumed challenge cannot be replayed' );
	checkNativeWitness( $pair::dependent( $verified, $peer ) !== null, 'Target checks remain separate' );
	$permissions->allowed = false;
	checkNativeWitness( $pair::dependent( $verified, $peer ) === null, 'Authenticated receipt is not target authorization' );
	$permissions->allowed = true;
	echo "INTERLANGUAGE_AUTHENTICATED_PAIR_OBSERVATION=PASS\n";

	// Actual kernel Unix socket + libcurl. A fork exists only in this test
	// server; neither the production client nor the frame adapter forks.
	checkNativeWitness( extension_loaded( 'curl' ) && function_exists( 'pcntl_fork' ), 'Socket test dependencies' );
	$transport = InterlanguagePrivatePairTransport::class;
	$encodeFrame = static fn ( array $v ): string => json_encode(
		$v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
	);
	$pending = $auth::challenge( $approvedPair, 4, 'Peer', $key );
	$wire = $encodeFrame( $pending );
	$beSource();
	$observations = $services->observationRequests;
	foreach ( [ '', str_repeat( 'x', 4097 ), $wire . "\n",
		'{"version":1,' . substr( $wire, 1 ) ] as $bad ) {
		checkNativeWitness( $transport::answerFrame( $bad, $approvedPair, $key ) === null,
			'Refuse noncanonical request frame' );
	}
	checkNativeWitness( $services->observationRequests === $observations, 'Bad frames refused before source SQL' );
	$frame = $transport::answerFrame( $wire, $approvedPair, $key );
	$beDependent();
	checkNativeWitness( is_string( $frame ) && $auth::consume(
		$pending, json_decode( $frame, true, 8, JSON_THROW_ON_ERROR ), $approvedPair, $key
	) === $source, 'Framing retains actual authenticated observation' );

	$root = sys_get_temp_dir() . '/ill-socket-' . bin2hex( random_bytes( 8 ) );
	checkNativeWitness( mkdir( $root, 0700 ), 'Private socket directory' );
	$socket = $root . '/pair.sock';
	try {
		checkNativeWitness( $transport::observe( $socket, $approvedPair, 4, 'Peer', $key ) === null,
			'Missing socket refuses' );
		foreach ( [ 'valid', 'wrong-key', 'duplicate', 'tampered', 'oversize', 'truncated',
			'redirect', 'wrong-type', 'double-length', 'encoded', 'slow' ] as $case ) {
			$listener = stream_socket_server( 'unix://' . $socket, $errno, $errstr );
			checkNativeWitness( is_resource( $listener ) && chmod( $socket, 0600 ), 'Private kernel listener' );
			$pid = pcntl_fork();
			checkNativeWitness( $pid >= 0, 'Start disposable socket server' );
			if ( $pid === 0 ) {
				$client = @stream_socket_accept( $listener, 3 );
				if ( !is_resource( $client ) ) { exit( 2 ); }
				stream_set_timeout( $client, 2 );
				if ( fgets( $client, 4097 ) !== "POST /wd-interlanguage-pair-v1 HTTP/1.1\r\n" ) { exit( 3 ); }
				$length = 0;
				$head = 0;
				while ( ( $line = fgets( $client, 4097 ) ) !== false && $line !== "\r\n" ) {
					$head += strlen( $line );
					if ( $head > 4096 ) { exit( 4 ); }
					if ( preg_match( '/^Content-Length: ([1-9][0-9]{0,3})\r\n$/iD', $line, $m ) ) {
						$length = (int)$m[1];
					}
				}
				if ( $line !== "\r\n" || $length < 1 || $length > 4096 ) { exit( 5 ); }
				$request = stream_get_contents( $client, $length );
				if ( !is_string( $request ) || strlen( $request ) !== $length ) { exit( 6 ); }
				$beSource();
				$answer = $transport::answerFrame( $request, $approvedPair, $case === 'wrong-key' ? $otherKey : $key );
				if ( $case === 'wrong-key' ) {
					if ( $answer !== null ) { exit( 7 ); }
					$answer = 'null';
				} elseif ( $answer === null ) { exit( 8 ); }
				$type = 'application/json';
				$status = '200 OK';
				$extra = '';
				if ( $case === 'duplicate' ) { $answer = '{"version":1,' . substr( $answer, 1 ); }
				if ( $case === 'tampered' ) {
					$changed = json_decode( $answer, true, 8, JSON_THROW_ON_ERROR );
					$changed['observation']['revision']++;
					$answer = $encodeFrame( $changed );
				}
				if ( $case === 'oversize' ) { $answer = str_repeat( 'x', 4097 ); }
				if ( $case === 'redirect' ) {
					$status = '302 Found';
					$extra = "Location: http://localhost/other\r\n";
				}
				if ( $case === 'wrong-type' ) { $type = 'text/html'; }
				if ( $case === 'double-length' ) { $extra = 'Content-Length: ' . strlen( $answer ) . "\r\n"; }
				if ( $case === 'encoded' ) { $extra = "Content-Encoding: gzip\r\n"; }
				if ( $case === 'slow' ) { usleep( 800000 ); }
				$size = strlen( $answer ) + ( $case === 'truncated' ? 1 : 0 );
				@fwrite( $client, "HTTP/1.1 $status\r\nContent-Type: $type\r\nContent-Length: $size\r\n" .
					$extra . "Connection: close\r\n\r\n" . $answer );
				fclose( $client );
				fclose( $listener );
				exit( 0 );
			}
			fclose( $listener );
			$received = $transport::observe( $socket, $approvedPair, 4, 'Peer', $key );
			pcntl_waitpid( $pid, $childStatus );
			unlink( $socket );
			checkNativeWitness( pcntl_wifexited( $childStatus ) && pcntl_wexitstatus( $childStatus ) === 0,
				'Disposable source exchanged the actual challenge: ' . $case );
			checkNativeWitness( $received === ( $case === 'valid' ? $source : null ),
				'Bounded authenticated socket exchange: ' . $case );
		}
		$listener = stream_socket_server( 'unix://' . $socket, $errno, $errstr );
		checkNativeWitness( is_resource( $listener ) && chmod( $socket, 0666 ), 'Public socket negative fixture' );
		checkNativeWitness( $transport::observe( $socket, $approvedPair, 4, 'Peer', $key ) === null,
			'Public socket refused without request' );
		fclose( $listener );
		unlink( $socket );
	} finally {
		if ( file_exists( $socket ) ) { unlink( $socket ); }
		rmdir( $root );
	}
	echo "INTERLANGUAGE_PRIVATE_PAIR_SOCKET=PASS\n";
}

