<?php

namespace MediaWiki\Extension\Wanda\Tests\Integration;

use GuzzleHttp\Psr7\Response;
use MediaWiki\Extension\Wanda\ExternalWikiSearchHandler;
use MediaWikiIntegrationTestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @covers \MediaWiki\Extension\Wanda\ExternalWikiSearchHandler
 * @group Wanda
 */
class ExternalWikiSearchHandlerHttpTest extends MediaWikiIntegrationTestCase {
	use FakeHttpTrait;

	/**
	 * Wiki capabilities are cached per process, so every test needs its own host names.
	 */
	public function testQueryCombinesWikisWithAndWithoutTextExtracts() {
		$history = $this->fakeHttp( static function ( RequestInterface $request ) {
			$rich = $request->getUri()->getHost() === 'rich.test';
			parse_str( $request->getUri()->getQuery(), $params );

			if ( ( $params['meta'] ?? '' ) === 'siteinfo' ) {
				return $rich
					? self::jsonResponse( [ 'query' => [ 'extensions' => [ [ 'name' => 'TextExtracts' ] ] ] ] )
					: new Response( 500 );
			}
			if ( ( $params['list'] ?? '' ) === 'search' ) {
				return self::jsonResponse( [ 'query' => [ 'search' => [ [ 'title' => 'Cat' ] ] ] ] );
			}
			$page = [ 'title' => 'Cat', 'canonicalurl' => 'http://' . $request->getUri()->getHost() . '/wiki/Cat' ];
			if ( $rich ) {
				$page['extract'] = 'Cats purr.';
			} else {
				$page['revisions'] = [ [ 'slots' => [ 'main' => [ 'content' => "'''Cats''' nap." ] ] ] ];
			}
			return self::jsonResponse( [ 'query' => [ 'pages' => [ $page ] ] ] );
		} );
		$handler = new ExternalWikiSearchHandler(
			[ 'Rich' => [ 'url' => 'http://rich.test' ], 'Plain' => [ 'url' => 'http://plain.test' ] ]
		);

		$result = $handler->query( 'cat' );

		$this->assertSame( 2, $result['num_results'] );
		$this->assertStringContainsString( 'Cats purr.', $result['content'] );
		$this->assertStringContainsString( 'Cats nap.', $result['content'] );
		$this->assertSame( [ 'Rich', 'Plain' ], array_column( $result['sources'], 'wiki' ) );
		$this->assertCount( 6, $history );
		$request = $history[0]['request'];
		$this->assertSame( 'application/json', $request->getHeaderLine( 'Accept' ) );
		$this->assertStringStartsWith( 'Wanda-MediaWiki-Extension/', $request->getHeaderLine( 'User-Agent' ) );
	}

	public function testFailedSearchGivesNoContent() {
		$this->fakeHttp( static fn () => new Response( 503 ) );
		$handler = new ExternalWikiSearchHandler( [ 'Down' => [ 'url' => 'http://down.test' ] ] );

		$this->assertSame( '', $handler->query( 'cat' )['content'] );
	}

	public function testFailedExtractFetchGivesNoContent() {
		$this->fakeHttp( static function ( RequestInterface $request ) {
			return strpos( $request->getUri()->getQuery(), 'list=search' ) !== false
				? self::jsonResponse( [ 'query' => [ 'search' => [ [ 'title' => 'Cat' ] ] ] ] )
				: new Response( 503 );
		} );
		$handler = new ExternalWikiSearchHandler( [ 'Half' => [ 'url' => 'http://half.test' ] ] );

		$this->assertSame( '', $handler->query( 'cat' )['content'] );
	}
}
