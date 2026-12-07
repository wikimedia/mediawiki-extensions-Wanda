<?php

namespace MediaWiki\Extension\Wanda;

use MediaWiki\Config\Config;

class WandaSearchEngineRequest {

	/**
	 * Sends a request to the search engine, with the configured login and certificate authority, if there are any.
	 *
	 * @param Config $config
	 * @param string $method
	 * @param string $url
	 * @param array|null $body Sent as JSON
	 * @param int|null $timeout Seconds, or null for $wgHTTPTimeout
	 * @return array{code:int,body:string} The code is 0 if no response was received
	 */
	public static function send(
		Config $config, string $method, string $url, ?array $body = null, ?int $timeout = null
	): array {
		$options = [];

		$username = $config->has( 'WandaSearchEngineUsername' )
			? (string)$config->get( 'WandaSearchEngineUsername' )
			: '';
		if ( $username !== '' ) {
			$password = $config->has( 'WandaSearchEnginePassword' )
				? (string)$config->get( 'WandaSearchEnginePassword' )
				: '';
			$options['auth'] = [ $username, $password ];
		}
		$caFile = $config->has( 'WandaSearchEngineCAFile' )
			? trim( (string)$config->get( 'WandaSearchEngineCAFile' ) )
			: '';
		if ( $caFile !== '' ) {
			$options['verify'] = $caFile;
		}
		if ( $body !== null ) {
			$options['json'] = $body;
		}
		if ( $timeout !== null ) {
			$options['timeout'] = $timeout;
		}

		return WandaHttp::send( $method, $url, $options );
	}
}
