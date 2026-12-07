<?php

namespace MediaWiki\Extension\Wanda;

use ArrayObject;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils as Psr7Utils;
use InvalidArgumentException;
use MediaWiki\MediaWikiServices;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Outbound HTTP through MediaWiki's HttpRequestFactory.
 *
 * HttpRequestFactory::create() only sends a body with POST and cannot run requests in
 * parallel, so this uses its Guzzle client.
 *
 * Responses are arrays of code, body, location, error and timedOut. The code is 0 and
 * error is non-empty if no response was received.
 */
class WandaHttp {

	/**
	 * @param string $method
	 * @param string $url
	 * @param array $options Guzzle request options
	 * @return array{code:int,body:string,location:string,error:string,timedOut:bool}
	 */
	public static function send( string $method, string $url, array $options = [] ): array {
		return self::settle( $method, [ $url ], $options )[0];
	}

	/**
	 * Like send(), but reads at most $maxBytes of the body. Once headers have arrived,
	 * a transfer that is cut off returns the part of the body that was read.
	 *
	 * @param string $method
	 * @param string $url
	 * @param array $options Guzzle request options
	 * @param int $maxBytes
	 * @return array{code:int,body:string,location:string,error:string,timedOut:bool}
	 */
	public static function sendCapped( string $method, string $url, array $options, int $maxBytes ): array {
		$body = Psr7Utils::streamFor( '' );
		$received = new ArrayObject();
		$options['sink'] = FnStream::decorate( $body, [
			'write' => static function ( string $chunk ) use ( $body, $maxBytes ): int {
				return $body->getSize() + strlen( $chunk ) > $maxBytes ? 0 : $body->write( $chunk );
			},
		] );
		$options['on_headers'] = static function ( ResponseInterface $response ) use ( $received ) {
			$received['response'] = $response;
		};

		$response = self::send( $method, $url, $options );
		if ( $response['error'] === '' || !isset( $received['response'] ) ) {
			return $response;
		}

		return [
			'code' => $received['response']->getStatusCode(),
			'body' => (string)$body,
			'location' => $received['response']->getHeaderLine( 'Location' ),
			'error' => '',
			'timedOut' => false,
		];
	}

	/**
	 * GET several URLs in parallel.
	 *
	 * @param string[] $urls
	 * @param array $options Guzzle request options, applied to every request
	 * @return array[] Responses, with the same keys as $urls
	 */
	public static function getMultiple( array $urls, array $options = [] ): array {
		return self::settle( 'GET', $urls, $options );
	}

	/**
	 * Like getMultiple(), with HEAD requests.
	 *
	 * @param string[] $urls
	 * @param array $options Guzzle request options, applied to every request
	 * @return array[] Responses, with the same keys as $urls
	 */
	public static function headMultiple( array $urls, array $options = [] ): array {
		return self::settle( 'HEAD', $urls, $options );
	}

	private static function settle( string $method, array $urls, array $options ): array {
		// Given to the factory rather than to each request, so that $wgHTTPMaxTimeout
		// and $wgHTTPMaxConnectTimeout apply.
		$timeouts = array_intersect_key( $options, [ 'timeout' => true, 'connect_timeout' => true ] );
		$client = MediaWikiServices::getInstance()->getHttpRequestFactory()->createGuzzleClient( $timeouts );
		$options = array_diff_key( $options, $timeouts );
		$options += [ 'http_errors' => false, 'allow_redirects' => false ];

		$promises = [];
		foreach ( $urls as $key => $url ) {
			$promises[$key] = self::start( $client, $method, $url, $options );
		}

		$results = Utils::settle( $promises )->wait();

		// settle() sorts by key, so rebuild in the order the URLs were given.
		$responses = [];
		foreach ( $urls as $key => $url ) {
			$result = $results[$key];
			if ( $result['state'] === PromiseInterface::FULFILLED ) {
				$responses[$key] = [
					'code' => $result['value']->getStatusCode(),
					'body' => (string)$result['value']->getBody(),
					'location' => $result['value']->getHeaderLine( 'Location' ),
					'error' => '',
					'timedOut' => false,
				];
			} else {
				$responses[$key] = self::failure( $result['reason'] );
			}
		}
		return $responses;
	}

	private static function start( Client $client, string $method, string $url, array $options ): PromiseInterface {
		try {
			return $client->requestAsync( $method, $url, $options );
		} catch ( GuzzleException | InvalidArgumentException $e ) {
			return Create::rejectionFor( $e );
		}
	}

	private static function failure( Throwable $e ): array {
		$context = $e instanceof ConnectException || $e instanceof RequestException
			? $e->getHandlerContext()
			: [];
		// The exception message includes the URL, which can carry an API key.
		$error = ( $context['error'] ?? '' ) ?: get_class( $e );
		wfDebugLog( 'Wanda', "HTTP request failed: $error" );

		return [
			'code' => 0,
			'body' => '',
			'location' => '',
			'error' => $error,
			// Guzzle falls back to PHP streams, and the constant is undefined, without the curl extension.
			'timedOut' => defined( 'CURLE_OPERATION_TIMEDOUT' ) &&
				( $context['errno'] ?? 0 ) === CURLE_OPERATION_TIMEDOUT,
		];
	}
}
