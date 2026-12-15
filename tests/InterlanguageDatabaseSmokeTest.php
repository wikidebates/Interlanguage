<?php
/**
 * Check that foreign DB reads and writes use distinct connections.
 *
 * Run with: php extensions/Interlanguage/tests/InterlanguageDatabaseSmokeTest.php
 */
namespace MediaWiki {
	class InterlanguageTestDbResult implements \IteratorAggregate {
		public function fetchObject() {
			return false;
		}

		public function getIterator(): \Traversable {
			return new \ArrayIterator( [] );
		}
	}

	class InterlanguageTestDatabase {
		public int $selectCalls = 0;

		public function select( $tables, $fields, $conditions, $caller ) {
			$this->selectCalls++;
			return new InterlanguageTestDbResult();
		}

		public function selectRow( $tables, $fields, $conditions, $caller ) {
			$this->selectCalls++;
			return false;
		}
	}

	class InterlanguageTestConnectionProvider {
		public InterlanguageTestDatabase $foreignPrimary;
		public InterlanguageTestDatabase $foreignReplica;
		public InterlanguageTestDatabase $localReplica;
		public int $primaryRequests = 0;
		public int $foreignReplicaRequests = 0;

		public function __construct() {
			$this->foreignPrimary = new InterlanguageTestDatabase();
			$this->foreignReplica = new InterlanguageTestDatabase();
			$this->localReplica = new InterlanguageTestDatabase();
		}

		public function getPrimaryDatabase( $domain = false ): InterlanguageTestDatabase {
			if ( $domain !== 'centralWiki' ) {
				throw new \RuntimeException( 'Unexpected primary database domain' );
			}
			$this->primaryRequests++;
			return $this->foreignPrimary;
		}

		public function getReplicaDatabase( $domain = false ): InterlanguageTestDatabase {
			if ( $domain === 'centralWiki' ) {
				$this->foreignReplicaRequests++;
				return $this->foreignReplica;
			}
			return $this->localReplica;
		}
	}

	class InterlanguageTestNamespaceInfo {
		public function getCanonicalNamespaces(): array {
			return [ 0 => '' ];
		}
	}

	class MediaWikiServices {
		private static ?self $instance = null;
		public InterlanguageTestConnectionProvider $provider;

		private function __construct() {
			$this->provider = new InterlanguageTestConnectionProvider();
		}

		public static function getInstance(): self {
			return self::$instance ??= new self();
		}

		public function getConnectionProvider(): InterlanguageTestConnectionProvider {
			return $this->provider;
		}

		public function getNamespaceInfo(): InterlanguageTestNamespaceInfo {
			return new InterlanguageTestNamespaceInfo();
		}
	}
}

namespace {
	class Title {
		private string $text;

		public function __construct( string $text ) {
			$this->text = $text;
		}

		public static function newFromText( string $text ): self {
			return new self( $text );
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
			return 0;
		}

		public function getText(): string {
			return $this->text;
		}

		public function getDBkey(): string {
			return str_replace( ' ', '_', $this->text );
		}
	}

	// Model the native ParserOutput append/union interface used by the
	// production hook, instead of an untyped placeholder.
	class OriginTestOutput {
		public array $origin = [];
		public array $bindings = [];

		public function appendExtensionData( string $key, string $value ): void {
			if ( $key === \InterlanguageExtension::ORIGIN_DATA ) {
				$this->origin[$value] = true;
			} elseif ( $key === \InterlanguageExtension::ORIGIN_UI_DATA ) {
				$this->bindings[$value] = true;
			} else {
				throw new \RuntimeException( 'Unexpected extension data key' );
			}
		}
	}

	define( 'NS_MAIN', 0 );
	require_once dirname( __DIR__ ) . '/InterlanguageExtension.php';

	function assertInterlanguageDatabase( bool $condition, string $message ): void {
		if ( !$condition ) {
			throw new \RuntimeException( $message );
		}
	}

	$wgDBname = 'dependentWiki';
	$wgDBprefix = '';
	$wgInterlanguageExtensionDB = 'centralWiki';
	$wgLanguageCode = 'fr';
	$wgInterlanguageExtensionInterwiki = 'en:';
	$provider = \MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider();

	// First parse (primary), then read (replica).
	$extension = new \InterlanguageExtension();
	$title = Title::newFromText( 'Sample page' );
	$output = new OriginTestOutput();
	$extension->onContentAlterParserOutput( null, $title, $output );
	assertInterlanguageDatabase(
		count( $output->origin ) === 1 && count( $output->bindings ) === 1 &&
			preg_match( '/\A[0-9a-f]{64}\z/D', array_key_first( $output->bindings ) ) === 1 &&
			preg_match( '/\Aautomatic:no-match:[0-9a-f]{64}\z/D', array_key_first( $output->origin ) ) === 1,
		'The actual automatic producer records its observed absence'
	);
	assertInterlanguageDatabase(
		$provider->primaryRequests === 1,
		'Parsing must acquire a primary database connection'
	);
	$links = $extension->getLinksFromDB( 'Sample page' );
	assertInterlanguageDatabase(
		$provider->foreignReplicaRequests === 1 &&
			$extension->foreignDbr === $provider->foreignReplica,
		'Reads after parsing should use the foreign replica, not the primary'
	);
	assertInterlanguageDatabase(
		isset( $links['query']['pages'][-1]['missing'] ),
		'Missing page result should be retained'
	);

	// First read (replica), then parse (primary).
	$extension = new \InterlanguageExtension();
	$extension->getLinksFromDB( 'Sample page' );
	$primaryBefore = $provider->primaryRequests;
	$output = new OriginTestOutput();
	$extension->onContentAlterParserOutput( null, $title, $output );
	assertInterlanguageDatabase(
		count( $output->origin ) === 1 && count( $output->bindings ) === 1 &&
			preg_match( '/\A[0-9a-f]{64}\z/D', array_key_first( $output->bindings ) ) === 1 &&
			preg_match( '/\Aautomatic:no-match:[0-9a-f]{64}\z/D', array_key_first( $output->origin ) ) === 1,
		'The actual automatic producer records its observed absence'
	);
	assertInterlanguageDatabase(
		$provider->primaryRequests === $primaryBefore + 1,
		'Parsing after a read must not reuse the replica for writes'
	);
	assertInterlanguageDatabase(
		$provider->foreignPrimary->selectCalls > 0 &&
			$provider->foreignReplica->selectCalls > 0,
		'Both foreign database connections must be used independently'
	);

	echo "Interlanguage database smoke tests: OK\n";
}
