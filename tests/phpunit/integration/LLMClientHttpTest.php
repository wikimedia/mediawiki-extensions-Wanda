<?php

namespace MediaWiki\Extension\Wanda\Tests\Integration;

use MediaWiki\Extension\Wanda\LLMClient;
use MediaWikiIntegrationTestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @covers \MediaWiki\Extension\Wanda\LLMClient
 * @group Wanda
 */
class LLMClientHttpTest extends MediaWikiIntegrationTestCase {
	use FakeHttpTrait;

	private function newClient( string $proxy = '' ): LLMClient {
		return new LLMClient( 'openai', 'm', 'secret', 'http://llm.test/v1', 12, $proxy );
	}

	/**
	 * @dataProvider provideProxies
	 */
	public function testRequest( string $proxy, ?string $expected ) {
		$history = $this->fakeHttp( static fn () => self::jsonResponse( [ 'data' => [ [ 'embedding' => [ 1 ] ] ] ] ) );

		$this->assertSame( [ 1 ], $this->newClient( $proxy )->embed( 'text' ) );

		$request = $history[0]['request'];
		$this->assertSame( 'POST', $request->getMethod() );
		$this->assertSame( 'http://llm.test/v1/embeddings', (string)$request->getUri() );
		$this->assertSame( 'Bearer secret', $request->getHeaderLine( 'Authorization' ) );
		$this->assertSame( 'application/json', $request->getHeaderLine( 'Content-Type' ) );
		$this->assertSame( '{"input":"text","model":"m"}', (string)$request->getBody() );
		$this->assertSame( $expected, $history[0]['options']['proxy'] ?? null );
		$this->assertEquals( 12, $history[0]['options']['timeout'] );
	}

	public static function provideProxies() {
		yield 'no proxy' => [ '', null ];
		yield 'proxy' => [ 'http://proxy.test:3128', 'http://proxy.test:3128' ];
	}

	/**
	 * @dataProvider provideFailures
	 */
	public function testRetries( int $errno, int $attempts ) {
		$history = $this->fakeHttp( static fn ( RequestInterface $r ) => self::connectError( $r, $errno, 'Failed' ) );

		$this->assertNull( $this->newClient()->embed( 'text' ) );
		$this->assertCount( $attempts, $history );
	}

	public static function provideFailures() {
		yield 'a timeout is not retried' => [ 28, 1 ];
		yield 'a refused connection is retried' => [ 7, 3 ];
	}
}
