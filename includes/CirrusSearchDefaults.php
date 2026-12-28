<?php

namespace MediaWiki\Extension\Wanda;

use MediaWiki\WikiMap\WikiMap;

class CirrusSearchDefaults {

	/**
	 * Extension registration callback: if no search engine is configured for Wanda, use the
	 * server that CirrusSearch uses.
	 */
	public static function onRegistration(): void {
		global $wgCirrusSearchClusters, $wgCirrusSearchIndexBaseName, $wgWandaSearchEngineUrl,
			$wgWandaSearchEngineUsername, $wgWandaSearchEnginePassword, $wgWandaSearchEngineCAFile,
			$wgWandaSearchEngineIndex;

		$server = $wgCirrusSearchClusters['default'][0] ?? null;
		if ( $wgWandaSearchEngineUrl !== null || $server === null ) {
			return;
		}
		if ( is_string( $server ) ) {
			$server = [ 'host' => $server ];
		}

		// The transport can also be a class name or an array.
		$transport = $server['transport'] ?? '';
		$scheme = is_string( $transport ) && preg_match( '/https$/i', $transport ) ? 'https' : 'http';
		$host = $server['host'] ?? 'localhost';
		$port = $server['port'] ?? 9200;
		$wgWandaSearchEngineUrl = "$scheme://$host:$port";
		$wgWandaSearchEngineUsername = $server['username'] ?? null;
		$wgWandaSearchEnginePassword = $server['password'] ?? null;
		$wgWandaSearchEngineCAFile = $server['curl'][CURLOPT_CAINFO] ?? null;

		$baseName = $wgCirrusSearchIndexBaseName ?? '__wikiid__';
		if ( $baseName === '__wikiid__' ) {
			$baseName = WikiMap::getCurrentWikiId();
		}
		$wgWandaSearchEngineIndex ??= strtolower( $baseName ) . '_wanda';
	}
}
