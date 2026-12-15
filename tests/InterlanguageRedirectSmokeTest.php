<?php
/** Exercise indexed redirect lookups independently of a MediaWiki installation. */
namespace MediaWiki {
	class MediaWikiServices {
		public static function getInstance(): self {
			return new self();
		}

		public function getNamespaceInfo(): self {
			return $this;
		}

		public function getCanonicalNamespaces(): array {
			return [ 0 => '', 10 => 'Template' ];
		}
	}
}

namespace Wikimedia\Rdbms {
	class DBError extends \RuntimeException {}
}

namespace {
	class Title {
		public function __construct( private int $ns, private string $key ) {}

		public static function newFromText( string $text ): self {
			if ( preg_match( '/^(Template|Model): *(.*)$/', $text, $match ) ) {
				return new self( 10, str_replace( ' ', '_', $match[2] ) );
			}
			return new self( 0, str_replace( ' ', '_', $text ) );
		}

		public static function newFromRow( object $row ): self {
			return new self( (int)$row->page_namespace, $row->page_title );
		}

		public function getNsText(): string {
			return $this->ns === 10 ? 'Model' : '';
		}

		public function canExist(): bool {
			return true;
		}

		public function isExternal(): bool {
			return false;
		}

		public function getFragment(): string {
			return '';
		}

		public function getNamespace(): int {
			return $this->ns;
		}

		public function getDBkey(): string {
			return $this->key;
		}

		public function getText(): string {
			return str_replace( '_', ' ', $this->key );
		}
	}

	class ParserOutput {
		public array $data = [];
		public array $properties = [];
		public array $modules = [];
		public array $nativeLinks = [];

		public function appendExtensionData( string $key, string $value ): void {
			$this->data[$key][$value] = true;
		}

		public function getExtensionData( string $key ): mixed {
			return $this->data[$key] ?? null;
		}

		public function getPageProperties(): array {
			return $this->properties;
		}

		public function getModules(): array {
			return $this->modules;
		}

		public function getLanguageLinks(): array {
			return $this->nativeLinks;
		}
	}

	define( 'NS_MAIN', 0 );
	require_once dirname( __DIR__ ) . '/InterlanguageExtension.php';

	class RedirectTestDatabase {
		public array $pages = [];
		public array $redirects = [];
		public array $native = [];
		public array $supplemental = [];
		public int $calls = 0;
		public bool $unavailable = false;

		public function page( int $id, int $ns, string $key, bool $redirect = false ): void {
			$this->pages[$ns . ':' . $key] = (object)[
				'page_id' => $id, 'page_namespace' => $ns, 'page_title' => $key,
				'page_is_redirect' => (int)$redirect,
			];
		}

		public function redirect( int $id, int $ns, string $key, ?string $iw = null, ?string $fragment = null ): void {
			$this->redirects[$id] = (object)[
				'rd_namespace' => $ns, 'rd_title' => $key, 'rd_interwiki' => $iw,
				'rd_fragment' => $fragment,
			];
		}

		public function selectRow( $table, $fields, $conditions, $caller ) {
			$this->calls++;
			if ( $this->unavailable ) { throw new \Wikimedia\Rdbms\DBError( 'Fixture DB unavailable' ); }
			if ( $table === 'page' && array_keys( $conditions ) === [ 'page_namespace', 'page_title', 'page_is_redirect' ] ) {
				$row = $this->pages[$conditions['page_namespace'] . ':' . $conditions['page_title']] ?? false;
				return $row && (int)$row->page_is_redirect === $conditions['page_is_redirect'] ? $row : false;
			}
			if ( $table === 'page' && array_keys( $conditions ) === [ 'page_namespace', 'page_title' ] ) {
				return $this->pages[$conditions['page_namespace'] . ':' . $conditions['page_title']] ?? false;
			}
			if ( $table === 'redirect' && array_keys( $conditions ) === [ 'rd_from' ] ) {
				return $this->redirects[$conditions['rd_from']] ?? false;
			}
			throw new \RuntimeException( 'Non-indexed or unexpected forward query' );
		}

		public function select( $tables, $fields, $conditions, $caller, $options, $joins = [] ): array {
			$this->calls++;
			if ( $this->unavailable ) { throw new \Wikimedia\Rdbms\DBError( 'Fixture DB unavailable' ); }
			if ( isset( $tables['mapping'] ) ) {
				$native = $tables['mapping'] === 'langlinks';
				$prefix = $native ? 'll' : 'ill';
				if ( $conditions["mapping.{$prefix}_lang"] !== 'en' ||
					!is_array( $conditions["mapping.{$prefix}_title"] ) ||
					$joins['sourcepage'][1] !== "sourcepage.page_id = mapping.{$prefix}_from" ||
					!in_array( $options, [ [ 'LIMIT' => 2 ], [ 'LIMIT' => 257 ] ], true )
				) {
					throw new \RuntimeException( 'Unexpected reverse query' );
				}
				$matches = [];
				foreach ( $native ? $this->native : $this->supplemental as $target => $page ) {
					if ( !$native && isset( $joins['native'] ) ) {
						if ( $conditions['native.ll_from'] !== null ||
							$joins['native'][1] !== 'native.ll_from = mapping.ill_from AND native.ll_lang = mapping.ill_lang'
						) {
							throw new \RuntimeException( 'Expected native-shadow exclusion' );
						}
						if ( in_array( $page->page_id, array_column( $this->native, 'page_id' ), true ) ) {
							continue;
						}
					}
					if ( in_array( $target, $conditions["mapping.{$prefix}_title"], true ) ) {
						$matches[] = (object)( (array)$page + [ 'target' => $target ] );
					}
				}
				return array_slice( $matches, 0, $options['LIMIT'] );
			}
			if ( $tables !== [ 'redirect', 'page' ] || !isset( $conditions['rd_namespace'], $conditions['rd_title'] ) ||
				!in_array( 'rd_from = page_id', $conditions, true ) || $conditions['page_is_redirect'] !== 1
			) {
				throw new \RuntimeException( 'Non-indexed or unexpected reverse query' );
			}
			$matches = [];
			foreach ( $this->pages as $page ) {
				$redirect = $this->redirects[$page->page_id] ?? null;
				if ( $redirect && $page->page_is_redirect &&
					$redirect->rd_namespace === $conditions['rd_namespace'] &&
					$redirect->rd_title === $conditions['rd_title']
				) {
					$matches[] = (object)( (array)$page + (array)$redirect );
				}
			}
			return array_slice( $matches, 0, $options['LIMIT'] );
		}
	}

	class RedirectTestExtension extends \InterlanguageExtension {
		public array $readIds = [];

		public function readLinksFromCentralDB( $db, $articleid ): array {
			$this->readIds[] = $articleid;
			return [ [ 'lang' => 'en', '*' => 'Resolved ' . $articleid ] ];
		}
	}

	function verifyRedirect( bool $condition, string $message ): void {
		if ( !$condition ) {
			throw new \RuntimeException( $message );
		}
	}

	$db = new RedirectTestDatabase();
	$db->page( 1, 0, 'Origin', true );
	$db->page( 2, 10, 'Middle', true );
	$db->page( 3, 10, 'Destination' );
	$db->page( 4, 0, 'Destination' );
	$db->redirect( 1, 10, 'Middle' );
	$db->redirect( 2, 10, 'Destination' );

	$extension = new RedirectTestExtension();
	$extension->foreignDbr = $db;
	$links = $extension->getLinksFromDB( 'Origin' );
	verifyRedirect( $extension->readIds === [ 3 ], 'Follow a chain in its real namespace, never the same-name main page' );
	verifyRedirect( $links['query']['pages'][0]['langlinks'][0]['*'] === 'Resolved 3', 'Return the effective destination links' );

	$db->page( 5, 0, 'Broken', true );
	$db->redirect( 5, 10, 'Missing' );
	$db->page( 6, 0, 'External', true );
	$db->redirect( 6, 10, 'Destination', 'en' );
	$db->page( 7, 0, 'Loop', true );
	$db->redirect( 7, 0, 'Loop' );
	$db->page( 8, 0, 'No_row', true );
	$db->page( 9, 0, 'Section', true );
	$db->redirect( 9, 10, 'Destination', null, 'Heading' );
	$db->page( 10, 0, 'Cycle_a', true );
	$db->page( 11, 0, 'Cycle_b', true );
	$db->redirect( 10, 0, 'Cycle_b' );
	$db->redirect( 11, 0, 'Cycle_a' );
	for ( $i = 0; $i <= 17; $i++ ) {
		$db->page( 100 + $i, 0, 'Long_' . $i, $i < 17 );
		if ( $i < 17 ) {
			$db->redirect( 100 + $i, 0, 'Long_' . ( $i + 1 ) );
		}
	}

	foreach ( [ 'Broken', 'External', 'Loop', 'No row', 'Cycle a', 'Long 0', 'Absent' ] as $bad ) {
		$result = $extension->getLinksFromDB( $bad );
		verifyRedirect( isset( $result['query']['pages'][-1]['missing'] ), 'Missing result for ' . $bad );
	}
	verifyRedirect( $extension->readIds === [ 3 ], 'Invalid redirects must not read any translation group' );
	$extension->getLinksFromDB( 'Section' );
	verifyRedirect( $extension->readIds === [ 3, 3 ], 'An explicit section lookup reads the containing page' );

	$incoming = new \ReflectionMethod( \InterlanguageExtension::class, 'getLocalRedirectTitles' );
	$targets = $incoming->invoke( $extension, $db, new Title( 10, 'Destination' ) );
	verifyRedirect( $targets === [ 'Template:Destination', 'Template: Destination', 'Model:Destination', 'Model: Destination', 'Template:Middle', 'Template: Middle', 'Model:Middle', 'Model: Middle', 'Origin' ],
		'Reverse lookup includes indirect aliases but excludes interwiki and section redirects' );
	verifyRedirect( $incoming->invoke( $extension, $db, new Title( 0, 'Destination' ) ) === [ 'Destination' ],
		'Reverse aliases must not cross namespaces by title text alone' );
	verifyRedirect( $incoming->invoke( $extension, $db, new Title( 0, 'Long_17' ) ) === null,
		'Overlong reverse chains must be reported as incomplete' );

	$db->native = [ 'Template: Destination' => $db->pages['10:Destination'], 'Origin' => $db->pages['0:Destination'] ];
	verifyRedirect( count( \InterlanguageExtension::findCentralCandidates( $db, $targets, 'en', true ) ) === 2,
		'Direct and redirect matches can reveal competing native sources' );
	$db->native = [ 'Unrelated' => $db->pages['10:Destination'] ];
	$db->supplemental = [ 'Model:Destination' => $db->pages['10:Destination'], 'Origin' => $db->pages['0:Destination'] ];
	$result = \InterlanguageExtension::findCentralCandidates( $db, $targets, 'en', false );
	verifyRedirect( array_keys( $result ) === [ 4 ], 'Only unshadowed supplemental claims are effective' );
	$result = \InterlanguageExtension::findCentralCandidates( $db, $targets, 'en', false, true, true );
	verifyRedirect( array_keys( $result ) === [ 3, 4 ], 'Lifecycle can collect shadowed rows for direct cleanup' );

	$spellings = \InterlanguageExtension::getLookupTitleTexts( new Title( 10, 'An_argument' ) );
	verifyRedirect( $spellings === [ 'Template:An argument', 'Template: An argument', 'Template:An_argument', 'Template: An_argument',
		'Model:An argument', 'Model: An argument', 'Model:An_argument', 'Model: An_argument' ],
		'Bounded common namespace spellings use one exact index predicate' );
	verifyRedirect( \InterlanguageExtension::getLookupTitleTexts( new Title( 0, 'Topic:Same_tail' ) ) ===
		[ 'Topic:Same tail', 'Topic:Same_tail' ], 'Never insert namespace separator whitespace into an ordinary colon title' );
	verifyRedirect( !in_array( 'Template:an__argument', $spellings, true ), 'Unusual spellings remain an audit concern' );

	$wide = new RedirectTestDatabase();
	$wide->page( 1, 0, 'Target' );
	for ( $i = 2; $i <= 66; $i++ ) {
		$wide->page( $i, 0, 'Alias_' . $i, true );
		$wide->redirect( $i, 0, 'Target' );
	}
	verifyRedirect( $incoming->invoke( $extension, $wide, new Title( 0, 'Target' ) ) === null,
		'Overwide alias searches cannot silently claim completeness' );

	// Exercise the shared selector with read-only doubles. There are no
	// insert/update/delete or job methods on these fixture DB handles.
	// The output is a mapping observation, never a public visibility proof.
	$wgInterlanguageExtensionDB = 'centralWiki';
	$wgInterlanguageExtensionInterwiki = 'fr:';
	$wgLanguageCode = 'en';
	$local = new RedirectTestDatabase();
	$central = new RedirectTestDatabase();
	$local->page( 1, 0, 'Target' );
	$local->page( 2, 0, 'Alias', true );
	$local->redirect( 2, 0, 'Target' );
	$central->page( 101, 0, 'French_native' );
	$central->page( 102, 0, 'French_supplemental' );
	$central->page( 103, 0, 'French_redirect', true );
	$inspector = new class extends \InterlanguageExtension {
		public array $effective = [];
		public array $readIds = [];
		public function readLinksFromCentralDB( $db, $articleid ): array {
			$this->readIds[] = (int)$articleid;
			return $this->effective[(int)$articleid] ?? [];
		}
	};
	$subject = new Title( 0, 'Target' );
	$observe = static fn () => $inspector->inspectAutomaticMapping( $local, $central, $subject );
	$state = static function ( string $expected ) use ( $observe ): void {
		$actual = $observe();
		verifyRedirect( $actual === [ 'state' => $expected ], 'Expected observation without link data: ' . $expected );
	};
	$state( 'no-match' );
	verifyRedirect( $inspector->readIds === [], 'No group reads for absent claims' );
	$central->native = [ 'Alias' => $central->pages['0:French_native'] ];
	$central->supplemental = [ 'Target' => $central->pages['0:French_supplemental'] ];
	$inspector->effective[101] = [ [ 'lang' => 'en', '*' => 'Alias' ], [ 'lang' => 'de', '*' => 'German' ] ];
	verifyRedirect( $observe() === [
		'state' => 'native',
		'central' => [ 'pageid' => 101, 'namespace' => 0, 'title' => 'French_native' ],
		'links' => [ [ 'lang' => 'de', '*' => 'German' ], [ 'lang' => 'fr', '*' => 'French_native' ] ],
		'centralTitle' => 'French_native',
	], 'Native alias precedence and exact structured automatic link data' );
	verifyRedirect( $inspector->readIds === [ 101 ], 'Read only the selected central group' );
	$central->native['Target'] = $central->pages['0:French_supplemental'];
	$state( 'ambiguous-native' );
	$central->native = [];
	$state( 'changed-selection' );
	$inspector->effective[102] = [ [ 'lang' => 'en', '*' => 'Target' ] ];
	$actual = $observe();
	verifyRedirect( $actual['state'] === 'supplemental' && $actual['central']['pageid'] === 102,
		'Unshadowed supplemental mapping when native absent' );
	$central->supplemental['Alias'] = $central->pages['0:French_native'];
	$state( 'ambiguous-supplemental' );
	$central->native = [ 'Target' => $central->pages['0:French_redirect'] ];
	$state( 'central-redirect' );
	$central->native = $central->supplemental = [];
	$central->page( 104, 0, 'Target' );
	$state( 'same-title-unregistered' );
	$inspector->effective[104] = [ [ 'lang' => 'en', '*' => 'Another peer' ] ];
	$state( 'same-title-conflict' );
	$inspector->effective[104] = [ [ 'lang' => 'en', '*' => 'Target' ] ];
	verifyRedirect( $observe()['state'] === 'same-title' && $observe()['centralTitle'] === 'Target',
		'Observed same-title group with an existing matching claim' );
	$central->unavailable = true;
	$state( 'unavailable' );
	$central->unavailable = false;
	$local->unavailable = true;
	$state( 'unavailable' );
	$local->unavailable = false;
	verifyRedirect( $inspector->inspectAutomaticMapping( $local, $central, new Title( 0, 'Alias' ) ) ===
		[ 'state' => 'unsupported-subject' ], 'No observation for a local redirect' );
	verifyRedirect( $inspector->inspectAutomaticMapping( $local, $central, new Title( 0, 'Missing' ) ) ===
		[ 'state' => 'unsupported-subject' ], 'No observation for a missing local page' );
	$stateBefore = $central->calls;
	verifyRedirect( $inspector->inspectAutomaticMapping( $wide, $central, $subject ) ===
		[ 'state' => 'incomplete-aliases' ] && $central->calls === $stateBefore,
		'Truncated aliases must not become an absence claim or query the central group' );
	$wgLanguageCode = 'fr';
	$state( 'unsupported-subject' );
	$wgLanguageCode = 'en';

	// Observation markers use MW's append/union contract. Exercise their
	// exact generation without asserting that this is a complete witness.
	$record = new \ReflectionMethod( \InterlanguageExtension::class, 'recordAutomaticOrigin' );
	$output = new ParserOutput();
	$wgDBname = 'dependentWiki';
	$wgDBprefix = '';
	$originKey = \InterlanguageExtension::ORIGIN_DATA;
	$bindingKey = \InterlanguageExtension::ORIGIN_UI_DATA;
	$record->invoke( $inspector, $output, $subject, 'no-match', [] );
	$firstOrigin = $output->data[$originKey];
	$record->invoke( $inspector, $output, $subject, 'no-match', [] );
	verifyRedirect( $output->data[$originKey] === $firstOrigin && count( $firstOrigin ) === 1,
		'Identical original observations deduplicate' );
	$record->invoke( $inspector, $output, $subject, 'ambiguous-native', [] );
	$record->invoke( $inspector, $output, new Title( 0, 'Another' ), 'no-match', [] );
	$record->invoke( $inspector, $output, $subject, 'native', [ 'links' => [ 'fr:First' ] ] );
	$record->invoke( $inspector, $output, $subject, 'native', [ 'links' => [ 'fr:Second' ] ] );
	verifyRedirect( count( $output->data[$originKey] ) === 5, 'Different states, subjects and payloads stay distinct' );
	foreach ( array_keys( $output->data[$originKey] ) as $marker ) {
		verifyRedirect( preg_match( '/\Aautomatic:[a-z-]+:[0-9a-f]{64}\z/D', $marker ) === 1,
			'Marker contains only state and digest, not raw title or remote link data' );
	}

	// An original binding matches only its exact context and UI bytes.
	// These are pure unit controls; they do not simulate public authority.
	$classify = static fn ( ParserOutput $po, ?Title $title = null ) =>
		\InterlanguageExtension::inspectOriginalAutomaticOutput( $po, $title ?? $subject );
	$absent = new ParserOutput();
	$record->invoke( $inspector, $absent, $subject, 'no-match', [] );
	verifyRedirect( $classify( $absent ) === 'no-match', 'Bound no-match observation' );
	$payload = [
		'central' => [ 101, 0, 'French_native' ],
		'links' => [ [ 'lang' => 'fr', '*' => 'French_native' ] ],
		'centralTitle' => 'French_native',
	];
	$present = new ParserOutput();
	$present->modules = [ 'ext.Interlanguage' ];
	$present->properties = [
		'wikirouge-langlinks' => serialize( $payload['links'] ),
		'interlanguage_pages' => serialize( [ 'French_native' => true ] ),
	];
	$record->invoke( $inspector, $present, $subject, 'native', $payload );
	verifyRedirect( $classify( $present ) === 'native', 'Exact original automatic payload' );
	foreach ( [ 'supplemental', 'same-title' ] as $kind ) {
		$copy = clone $present;
		$copy->data = [];
		$record->invoke( $inspector, $copy, $subject, $kind, $payload );
		verifyRedirect( $classify( $copy ) === $kind, 'Supported observed automatic state' );
	}
	$mutations = [
		'old marker only' => static function ( $po ) use ( $bindingKey ) { unset( $po->data[$bindingKey] ); },
		'missing origin' => static function ( $po ) use ( $originKey ) { unset( $po->data[$originKey] ); },
		'mixed magic' => static function ( $po ) use ( $originKey ) { $po->data[$originKey]['magic'] = true; },
		'altered origin' => static function ( $po ) use ( $originKey ) { $po->data[$originKey] = [ 'automatic:native:' . str_repeat( '0', 64 ) => true ]; },
		'multiple bindings' => static function ( $po ) use ( $bindingKey ) { $po->data[$bindingKey][str_repeat( '0', 64 )] = true; },
		'invalid binding value' => static function ( $po ) use ( $bindingKey ) { $po->data[$bindingKey][array_key_first( $po->data[$bindingKey] )] = 1; },
		'modified links' => static function ( $po ) { $po->properties['wikirouge-langlinks'] = 'other'; },
		'added central page' => static function ( $po ) { $po->properties['interlanguage_pages'] = serialize( [ 'French_native' => true, 'Other' => true ] ); },
		'missing properties' => static function ( $po ) { $po->properties = []; },
		'oversized property' => static function ( $po ) { $po->properties['interlanguage_pages'] = str_repeat( 'x', 65537 ); },
		'missing module' => static function ( $po ) { $po->modules = []; },
		'native language link' => static function ( $po ) { $po->nativeLinks = [ 'de:Other' ]; },
	];
	foreach ( $mutations as $name => $mutate ) {
		$copy = clone $present;
		$mutate( $copy );
		verifyRedirect( $classify( $copy ) === null, 'Refuse ' . $name );
	}
	$copy = clone $absent;
	$copy->properties['interlanguage_pages'] = null;
	verifyRedirect( $classify( $copy ) === null, 'Explicit property is not observed absence' );
	$copy = clone $absent;
	$copy->modules = [ 'ext.Interlanguage' ];
	verifyRedirect( $classify( $copy ) === null, 'Unexpected module on absence' );
	verifyRedirect( $classify( $present, new Title( 0, 'Another' ) ) === null, 'Refuse copied subject' );
	verifyRedirect( $classify( $present, new Title( 10, 'Target' ) ) === null, 'Refuse copied namespace' );
	$wgDBprefix = 'other_';
	verifyRedirect( $classify( $present ) === null, 'Refuse changed local DB prefix' );
	$wgDBprefix = '';
	$wgInterlanguageExtensionDB = 'otherCentral';
	verifyRedirect( $classify( $present ) === null, 'Refuse changed central DB context' );
	$wgInterlanguageExtensionDB = 'centralWiki';
	$unknown = new ParserOutput();
	$record->invoke( $inspector, $unknown, $subject, 'ambiguous-native', [] );
	verifyRedirect( $classify( $unknown ) === null, 'Ambiguity is never bound absence' );
	verifyRedirect( $classify( $output ) === null, 'Multiple original observations refuse' );
	verifyRedirect( $classify( new ParserOutput() ) === null, 'Old output without producer observations' );
	echo "INTERLANGUAGE_AUTOMATIC_UI_BINDING=PASS\n";

	echo "Interlanguage redirect and automatic mapping inspection smoke tests: OK\n";
}
