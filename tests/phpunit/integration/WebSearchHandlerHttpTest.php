<?php

namespace MediaWiki\Extension\Wanda\Tests\Integration;

use GuzzleHttp\Psr7\Response;
use MediaWiki\Extension\Wanda\WebSearchHandler;
use MediaWikiIntegrationTestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @covers \MediaWiki\Extension\Wanda\WebSearchHandler
 * @group Wanda
 */
class WebSearchHandlerHttpTest extends MediaWikiIntegrationTestCase {
	use FakeHttpTrait;

	private function newHandler(): WebSearchHandler {
		return new class extends WebSearchHandler {
			public function get( string $url ): ?string {
				return $this->httpGet( $url );
			}

			public function post( string $url ): ?array {
				return $this->httpPostJson( $url, [ 'q' => 'cats' ], [ 'Authorization: Bearer key' ] );
			}

			public function resolve( array $urls ): array {
				return $this->resolveGroundingRedirects( $urls );
			}

			protected function isSafeOutboundUrl( string $url ): bool {
				return self::isSafeExternalUrl( $url );
			}
		};
	}

	public function testGetFollowsSafeRedirects() {
		$history = $this->fakeHttp( static fn ( RequestInterface $r ) => $r->getUri()->getPath() === '/a'
			? new Response( 302, [ 'Location' => '/b' ] )
			: new Response( 200, [], 'found' ) );

		$this->assertSame( 'found', $this->newHandler()->get( 'http://example.org/a' ) );
		$this->assertSame( 'http://example.org/b', (string)$history[1]['request']->getUri() );
		$this->assertSame( 'v4', $history[0]['options']['force_ip_resolve'] );
	}

	public function testGetRefusesUnsafeRedirect() {
		$history = $this->fakeHttp( static fn () => new Response( 302, [ 'Location' => 'http://127.0.0.1/' ] ) );

		$this->assertNull( $this->newHandler()->get( 'http://example.org/a' ) );
		$this->assertCount( 1, $history );
	}

	public function testPostSendsJsonWithinTheTimeLimits() {
		$this->overrideConfigValue( 'HTTPMaxTimeout', 4 );
		$this->overrideConfigValue( 'HTTPMaxConnectTimeout', 3 );
		$history = $this->fakeHttp( static fn () => self::jsonResponse( [ 'ok' => true ] ) );

		$this->assertSame( [ 'ok' => true ], $this->newHandler()->post( 'http://example.org/search' ) );

		$request = $history[0]['request'];
		$this->assertSame( 'POST', $request->getMethod() );
		$this->assertSame( '{"q":"cats"}', (string)$request->getBody() );
		$this->assertSame( 'Bearer key', $request->getHeaderLine( 'Authorization' ) );
		$this->assertStringStartsWith( 'MediaWiki-Wanda-Extension', $request->getHeaderLine( 'User-Agent' ) );
		$this->assertEquals( 4, $history[0]['options']['timeout'] );
		$this->assertEquals( 3, $history[0]['options']['connect_timeout'] );
	}

	public function testGroundingRedirectsAreResolvedWithHeadRequests() {
		$url = 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc';
		$history = $this->fakeHttp(
			static fn () => new Response( 302, [ 'Location' => 'https://example.org/page' ] )
		);

		$this->assertSame( [ $url => 'https://example.org/page' ], $this->newHandler()->resolve( [ $url ] ) );
		$this->assertSame( 'HEAD', $history[0]['request']->getMethod() );
	}
}
