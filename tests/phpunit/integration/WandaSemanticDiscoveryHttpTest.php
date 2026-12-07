<?php

namespace MediaWiki\Extension\Wanda\Tests\Integration;

use MediaWiki\Config\HashConfig;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wanda\WandaSemanticDiscovery;
use MediaWikiIntegrationTestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * @covers \MediaWiki\Extension\Wanda\WandaSemanticDiscovery
 * @group Wanda
 */
class WandaSemanticDiscoveryHttpTest extends MediaWikiIntegrationTestCase {
	use FakeHttpTrait;

	private function newDiscovery(): WandaSemanticDiscovery {
		$context = new RequestContext();
		$context->setConfig( new HashConfig( [
			'WandaSearchEngineUrl' => 'http://search.test/',
			'WandaSearchEngineUsername' => 'u',
			'WandaSearchEnginePassword' => 'p',
			'WandaVectorSearchMinScore' => 1.0,
			'WandaLLMProvider' => 'ollama',
			'WandaLLMModel' => 'm',
			'WandaLLMEmbeddingModel' => 'm',
			'WandaLLMApiEndpoint' => 'http://llm.test/api',
			'WandaLLMApiKey' => '',
			'WandaLLMTimeout' => 30,
		] ) );
		return new WandaSemanticDiscovery( $context );
	}

	public function testSearchUsesTheNewestIndexAndTheLogin() {
		$history = $this->fakeHttp( static function ( RequestInterface $request ) {
			if ( $request->getUri()->getHost() === 'llm.test' ) {
				return self::jsonResponse( [ 'embeddings' => [ [ 0.1, 0.2 ] ] ] );
			}
			if ( $request->getUri()->getPath() === '/_cat/indices' ) {
				return self::jsonResponse( [
					[ 'index' => 'mediawiki_content_1' ], [ 'index' => 'mediawiki_content_2' ], [ 'index' => 'other' ]
				] );
			}
			return self::jsonResponse( [ 'hits' => [ 'hits' => [
				[ '_score' => 2.0, '_source' => [ 'title' => 'Cat', 'content' => 'Cats purr.' ] ]
			] ] ] );
		} );

		$result = $this->newDiscovery()->search( 'cat behaviour', 5 );

		$this->assertSame( [ 'Cat' ], $result['titles'] );
		$searches = 0;
		foreach ( $history as $entry ) {
			$request = $entry['request'];
			if ( $request->getUri()->getHost() !== 'search.test' ) {
				continue;
			}
			$this->assertSame( 'Basic ' . base64_encode( 'u:p' ), $request->getHeaderLine( 'Authorization' ) );
			if ( $request->getMethod() === 'POST' ) {
				$this->assertSame( '/mediawiki_content_2/_search', $request->getUri()->getPath() );
				$searches++;
			}
		}
		$this->assertSame( 2, $searches, 'vector and keyword search' );
	}

	public function testUnreachableSearchEngine() {
		$this->fakeHttp( static fn ( RequestInterface $r ) => self::connectError( $r, 7, 'Refused' ) );

		$this->expectException( RuntimeException::class );
		$this->newDiscovery()->detectIndex();
	}
}
