<?php

namespace MediaWiki\Extension\Wanda\Tests\Integration;

use MediaWiki\Extension\Wanda\CirrusSearchDefaults;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Wanda\CirrusSearchDefaults
 * @group Wanda
 */
class CirrusSearchDefaultsTest extends MediaWikiIntegrationTestCase {

	private function register( ?array $servers, string $baseName, ?string $url = null ): array {
		$names = [ 'Url', 'Username', 'Password', 'CAFile', 'Index' ];
		foreach ( $names as $name ) {
			$this->setMwGlobals( "wgWandaSearchEngine$name", null );
		}
		$this->setMwGlobals( [
			'wgWandaSearchEngineUrl' => $url,
			'wgCirrusSearchClusters' => $servers ? [ 'default' => $servers ] : null,
			'wgCirrusSearchIndexBaseName' => $baseName,
		] );

		CirrusSearchDefaults::onRegistration();

		return array_map( static fn ( $name ) => $GLOBALS["wgWandaSearchEngine$name"], $names );
	}

	public function testSecuredServer() {
		$server = [
			'host' => 'search.test',
			'port' => 9201,
			'transport' => 'Https',
			'username' => 'u',
			'password' => 'p',
			'curl' => [ CURLOPT_CAINFO => '/ca.pem' ],
		];

		$this->assertSame(
			[ 'https://search.test:9201', 'u', 'p', '/ca.pem', 'wiki_a_wanda' ],
			$this->register( [ $server ], 'Wiki_A' )
		);
	}

	public function testCirrusSearchDefaults() {
		$this->assertSame(
			[ 'http://localhost:9200', null, null, null, strtolower( WikiMap::getCurrentWikiId() ) . '_wanda' ],
			$this->register( [ 'localhost' ], '__wikiid__' )
		);
	}

	public function testTransportThatIsNotAName() {
		$server = [ 'host' => 'search.test', 'transport' => [ 'type' => 'Http' ] ];

		$this->assertSame( 'http://search.test:9200', $this->register( [ $server ], 'wiki' )[0] );
	}

	public function testConfiguredUrlIsKept() {
		$this->assertSame(
			[ 'http://other.test', null, null, null, null ],
			$this->register( [ 'localhost' ], 'wiki', 'http://other.test' )
		);
	}

	public function testWithoutCirrusSearch() {
		$this->assertSame( [ null, null, null, null, null ], $this->register( null, 'wiki' ) );
	}
}
