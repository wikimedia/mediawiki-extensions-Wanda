<?php

namespace MediaWiki\Extension\Wanda\Tests\Integration;

use ArrayObject;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Http\HttpRequestFactory;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;

/**
 * Answers the HTTP requests made through HttpRequestFactory's Guzzle client, and records them.
 */
trait FakeHttpTrait {

	/**
	 * @param callable $respond Takes the request and options, returns a Response or a Throwable
	 * @return ArrayObject One array per request, with `request` and `options`
	 */
	private function fakeHttp( callable $respond ): ArrayObject {
		$history = new ArrayObject();
		$handler = HandlerStack::create( static function (
			RequestInterface $request, array $options
		) use ( $respond ) {
			$result = $respond( $request, $options );
			return $result instanceof Response ? Create::promiseFor( $result ) : Create::rejectionFor( $result );
		} );
		$handler->push( Middleware::history( $history ) );

		$options = new ServiceOptions(
			HttpRequestFactory::CONSTRUCTOR_OPTIONS,
			$this->getServiceContainer()->getMainConfig()
		);
		$this->setService( 'HttpRequestFactory', new class( $options, $handler ) extends HttpRequestFactory {
			/** @var HandlerStack */
			private $handler;

			public function __construct( ServiceOptions $options, HandlerStack $handler ) {
				parent::__construct( $options, new NullLogger() );
				$this->handler = $handler;
			}

			public function createGuzzleClient( array $config = [] ): Client {
				return parent::createGuzzleClient( $config + [ 'handler' => $this->handler ] );
			}
		} );

		return $history;
	}

	private static function jsonResponse( array $body, int $status = 200 ): Response {
		return new Response( $status, [ 'Content-Type' => 'application/json' ], json_encode( $body ) );
	}

	private static function connectError( RequestInterface $request, int $errno, string $error ): ConnectException {
		return new ConnectException(
			"$error for " . $request->getUri(), $request, null, [ 'errno' => $errno, 'error' => $error ]
		);
	}
}
