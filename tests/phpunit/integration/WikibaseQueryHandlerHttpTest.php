<?php

namespace MediaWiki\Extension\Wanda\Tests\Integration;

use GuzzleHttp\Psr7\Response;
use MediaWiki\Extension\Wanda\LLMClient;
use MediaWiki\Extension\Wanda\WikibaseQueryHandler;
use MediaWikiIntegrationTestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @covers \MediaWiki\Extension\Wanda\WikibaseQueryHandler
 * @group Wanda
 */
class WikibaseQueryHandlerHttpTest extends MediaWikiIntegrationTestCase {
	use FakeHttpTrait;

	private function newHandler( string $label ): WikibaseQueryHandler {
		$llm = $this->createMock( LLMClient::class );
		$llm->method( 'complete' )->willReturn( json_encode( [
			'sparql' => 'SELECT ?x WHERE { wd:CAT wdt:P31 ?x }',
			'status' => 'FINAL_ANSWER',
			// Entity lookups are cached per process, so every test needs its own label.
			'entities' => [ [ 'label' => $label, 'type' => 'item', 'placeholder' => 'CAT' ] ],
		] ) );
		return new WikibaseQueryHandler(
			$llm, 5, 'de', 1, 'http://sparql.test/sparql', 'http://wb.test/w/api.php', 9
		);
	}

	private static function entitySearch( RequestInterface $request ): Response {
		parse_str( $request->getUri()->getQuery(), $params );
		// Nothing in German, so the English fallback is used.
		return self::jsonResponse( [ 'search' => $params['language'] === 'en'
			? [ [ 'id' => 'Q146', 'label' => 'cat' ] ]
			: [] ] );
	}

	/**
	 * @dataProvider provideSparqlResponses
	 */
	public function testQuery( array $statuses, int $expectedRows ) {
		$history = $this->fakeHttp( static function ( RequestInterface $request ) use ( &$statuses ) {
			if ( $request->getMethod() === 'GET' ) {
				return self::entitySearch( $request );
			}
			return self::jsonResponse( [ 'results' => [ 'bindings' => [
				[ 'x' => [ 'type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q39201' ] ]
			] ] ], array_shift( $statuses ) );
		} );

		$result = $this->newHandler( 'cat ' . $expectedRows . count( $statuses ) )->query( 'what is a cat' );

		$this->assertSame( $expectedRows, $result['num_results'] );
		$this->assertSame( [], $statuses, 'every SPARQL response was requested' );
		$sparql = $history[count( $history ) - 1];
		$this->assertSame( 'application/x-www-form-urlencoded', $sparql['request']->getHeaderLine( 'Content-Type' ) );
		parse_str( (string)$sparql['request']->getBody(), $body );
		$this->assertStringContainsString( 'wd:Q146', $body['query'] );
		$this->assertEquals( 9, $sparql['options']['timeout'] );
		if ( $expectedRows ) {
			$this->assertContains( 'http://wb.test/wiki/Q39201', array_column( $result['sources'], 'href' ) );
		}
	}

	public static function provideSparqlResponses() {
		yield 'success' => [ [ 200 ], 1 ];
		yield 'retried once after 503' => [ [ 503, 200 ], 1 ];
		yield 'bad query is not retried' => [ [ 400 ], 0 ];
	}
}
