<?php

namespace MediaWiki\Extension\Wanda\Tests\Integration;

use GuzzleHttp\Psr7\Response;
use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\Wanda\WandaSearchEngineRequest;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Wanda\WandaSearchEngineRequest
 * @group Wanda
 */
class WandaSearchEngineRequestTest extends MediaWikiIntegrationTestCase {
	use FakeHttpTrait;

	/**
	 * @dataProvider provideLogins
	 */
	public function testLogin( array $config, string $expected ) {
		$history = $this->fakeHttp( static fn () => new Response() );

		WandaSearchEngineRequest::send( new HashConfig( $config ), 'GET', 'http://search.test/' );

		$this->assertSame( $expected, $history[0]['request']->getHeaderLine( 'Authorization' ) );
	}

	public static function provideLogins() {
		yield 'none' => [ [], '' ];
		yield 'username and password' => [
			[ 'WandaSearchEngineUsername' => 'u', 'WandaSearchEnginePassword' => 'p' ],
			'Basic ' . base64_encode( 'u:p' )
		];
		yield 'username only' => [ [ 'WandaSearchEngineUsername' => 'u' ], 'Basic ' . base64_encode( 'u:' ) ];
	}

	public function testCertificateAuthorityFile() {
		$history = $this->fakeHttp( static fn () => new Response() );

		WandaSearchEngineRequest::send(
			new HashConfig( [ 'WandaSearchEngineCAFile' => ' /etc/ssl/search-ca.pem ' ] ),
			'GET',
			'https://search.test/'
		);

		$this->assertSame( '/etc/ssl/search-ca.pem', $history[0]['options']['verify'] );
	}

	public function testNoCertificateAuthorityFileByDefault() {
		$history = $this->fakeHttp( static fn () => new Response() );

		WandaSearchEngineRequest::send(
			new HashConfig( [ 'WandaSearchEngineCAFile' => '' ] ),
			'GET',
			'https://search.test/'
		);

		$this->assertNotSame( '/etc/ssl/search-ca.pem', $history[0]['options']['verify'] ?? null );
	}

	public function testBodyIsSentAsJsonWithPut() {
		$history = $this->fakeHttp( static fn () => new Response() );

		WandaSearchEngineRequest::send( new HashConfig(), 'PUT', 'http://search.test/i', [ 'a' => 1 ], 7 );

		$request = $history[0]['request'];
		$this->assertSame( 'PUT', $request->getMethod() );
		$this->assertSame( 'application/json', $request->getHeaderLine( 'Content-Type' ) );
		$this->assertSame( '{"a":1}', (string)$request->getBody() );
		$this->assertEquals( 7, $history[0]['options']['timeout'] );
	}
}
