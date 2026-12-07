<?php

namespace MediaWiki\Extension\Wanda\Tests\Integration;

use GuzzleHttp\Psr7\Response;
use MediaWiki\Extension\Wanda\WandaHttp;
use MediaWikiIntegrationTestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @covers \MediaWiki\Extension\Wanda\WandaHttp
 * @group Wanda
 */
class WandaHttpTest extends MediaWikiIntegrationTestCase {
	use FakeHttpTrait;

	public function testErrorStatusIsReturnedRatherThanThrown() {
		$this->fakeHttp( static fn () => new Response( 404, [], 'nope' ) );

		$this->assertSame(
			[ 'code' => 404, 'body' => 'nope', 'location' => '', 'error' => '', 'timedOut' => false ],
			WandaHttp::send( 'GET', 'http://search.test/a' )
		);
	}

	/**
	 * @dataProvider provideConnectionErrors
	 */
	public function testConnectionError( int $errno, bool $timedOut ) {
		$this->fakeHttp( static fn ( RequestInterface $r ) => self::connectError( $r, $errno, 'No answer' ) );

		$response = WandaHttp::send( 'POST', 'http://llm.test/?key=SECRET' );

		$this->assertSame(
			[ 'code' => 0, 'body' => '', 'location' => '', 'error' => 'No answer', 'timedOut' => $timedOut ],
			$response
		);
	}

	public static function provideConnectionErrors() {
		yield 'timeout' => [ 28, true ];
		yield 'refused' => [ 7, false ];
	}

	public function testInvalidUrlDoesNotLeakIntoTheError() {
		$this->fakeHttp( static fn () => new Response() );

		$response = WandaHttp::send( 'GET', 'http://:::/?key=SECRET' );

		$this->assertSame( 0, $response['code'] );
		$this->assertStringNotContainsString( 'SECRET', $response['error'] );
	}

	public function testCappedRequestKeepsWhatWasReadBeforeTheLimit() {
		$this->fakeHttp( static function ( RequestInterface $r, array $options ) {
			$options['on_headers']( new Response( 200 ) );
			$options['sink']->write( 'abc' );
			$options['sink']->write( 'def' );
			return self::connectError( $r, 23, 'Write error' );
		} );

		$response = WandaHttp::sendCapped( 'GET', 'http://x.test/', [], 4 );

		$this->assertSame( 200, $response['code'] );
		$this->assertSame( 'abc', $response['body'] );
	}

	public function testCappedRequestWithNoResponse() {
		$this->fakeHttp( static fn ( RequestInterface $r ) => self::connectError( $r, 7, 'Refused' ) );

		$this->assertSame( 0, WandaHttp::sendCapped( 'GET', 'http://x.test/', [], 4 )['code'] );
	}

	public function testGetMultipleKeepsKeysAndOrder() {
		$history = $this->fakeHttp( static fn ( RequestInterface $r ) => $r->getUri()->getPath() === '/down'
			? self::connectError( $r, 7, 'Refused' )
			: new Response( 200, [], $r->getUri()->getPath() ) );

		$responses = WandaHttp::getMultiple( [ 'b' => 'http://x.test/one', 'a' => 'http://x.test/down' ] );

		$this->assertSame( [ 'b', 'a' ], array_keys( $responses ), 'same order as given' );
		$this->assertSame( '/one', $responses['b']['body'] );
		$this->assertSame( 0, $responses['a']['code'] );
		$this->assertCount( 2, $history );
	}

	public function testGetMultipleWithNoUrls() {
		$this->fakeHttp( static fn () => new Response() );

		$this->assertSame( [], WandaHttp::getMultiple( [] ) );
	}

	/**
	 * @dataProvider provideTimeouts
	 */
	public function testTimeoutIsLimitedByHttpMaxTimeout( int $max, int $expected ) {
		$this->overrideConfigValue( 'HTTPMaxTimeout', $max );
		$history = $this->fakeHttp( static fn () => new Response() );

		WandaHttp::send( 'GET', 'http://x.test/', [ 'timeout' => 90 ] );

		$this->assertEquals( $expected, $history[0]['options']['timeout'] );
	}

	public static function provideTimeouts() {
		yield 'no limit' => [ 0, 90 ];
		yield 'limited' => [ 20, 20 ];
	}

	public function testRedirectsAreNotFollowedByDefault() {
		$history = $this->fakeHttp( static fn () => new Response( 302, [ 'Location' => '/target' ] ) );

		$this->assertSame( 302, WandaHttp::send( 'GET', 'http://x.test/' )['code'] );
		$this->assertCount( 1, $history );
	}
}
