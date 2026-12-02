<?php

namespace MediaWiki\Extension\Wanda\Tests\Unit;

use MediaWiki\Extension\Wanda\WebSearchHandler;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\Wanda\WebSearchHandler
 * @group Wanda
 */
class WebSearchHandlerTest extends MediaWikiUnitTestCase {

	public function testExtractSearchQueryStripsBoilerplateAndPrependsTargetTitle(): void {
		$this->assertSame(
			'five Thai restaurants in Sao Paulo, Brazil',
			WebSearchHandler::extractSearchQuery(
				"Do a Google search to find five Thai restaurants in Sao Paulo, Brazil, "
				. "and make a bulleted list of their names, with each name as a link, "
				. "in a new page called 'Thai restaurants in Sao Paulo'"
			)
		);

		$this->assertSame(
			'Boston mayor and population',
			WebSearchHandler::extractSearchQuery(
				'Update the mayor and population in the infobox',
				'Boston'
			)
		);

		$this->assertSame(
			'Boston current mayor',
			WebSearchHandler::extractSearchQuery(
				'Update the Boston current mayor in the infobox',
				'Boston'
			)
		);
	}

	public function testUnwrapDuckDuckGoUrlDecodesUddgParam(): void {
		$wrapped = '//duckduckgo.com/l/?uddg=https%3A%2F%2Fwww.boston.gov%2Fmayor&rut=12345';
		$this->assertSame(
			'https://www.boston.gov/mayor',
			WebSearchHandler::unwrapDuckDuckGoUrl( $wrapped )
		);
		$this->assertSame(
			'https://example.org/page',
			WebSearchHandler::unwrapDuckDuckGoUrl( 'https://example.org/page' )
		);
	}

	public function testParseDuckDuckGoHtmlExtractsCleanResultsAndSkipsAds(): void {
		$uddgHref = '//duckduckgo.com/l/?uddg='
			. 'https%3A%2F%2Fwww.boston.gov%2Fdepartments%2Fmayors-office&amp;rut=abc';
		$censusHref = 'https://www.census.gov/quickfacts/bostoncitymassachusetts';
		$html = '<!DOCTYPE html><html><body>'
			. '<div class="result results_links results_links_deep result--ad">'
			. '<a class="result__a" href="https://duckduckgo.com/y.js?ad_domain=spam.example">Sponsored Ad</a>'
			. '<a class="result__snippet">Ad snippet</a></div>'
			. '<div class="result results_links results_links_deep web-result">'
			. '<a class="result__a" href="' . $uddgHref . '">Mayor\'s Office [Official] | Boston.gov</a>'
			. '<a class="result__snippet">Michelle Wu is the Mayor of Boston.</a></div>'
			. '<div class="result results_links results_links_deep web-result">'
			. '<a class="result__a" href="' . $censusHref . '">U.S. Census Bureau QuickFacts: Boston</a>'
			. '<a class="result__snippet">Population estimates and demographics for Boston, MA.</a></div>'
			. '</body></html>';

		$handler = new WebSearchHandler( 'ollama', 'qwen2.5:1.5b', '', '', '', 5, 10 );
		$records = $handler->parseDuckDuckGoHtml( $html );

		$this->assertCount( 2, $records );
		$this->assertSame( "Mayor's Office (Official) | Boston.gov", $records[0]['title'] );
		$this->assertSame( 'https://www.boston.gov/departments/mayors-office', $records[0]['href'] );
		$this->assertSame( 'Michelle Wu is the Mayor of Boston.', $records[0]['content'] );
		$this->assertSame( 'U.S. Census Bureau QuickFacts: Boston', $records[1]['title'] );
	}

	public function testParseDuckDuckGoInstantAnswerExtractsAbstractAndRelatedTopics(): void {
		$payload = [
			'Heading' => 'Boston',
			'AbstractText' => 'Boston is the capital and most populous city of Massachusetts.',
			'AbstractURL' => 'https://en.wikipedia.org/wiki/Boston',
			'Results' => [
				[
					'FirstURL' => 'https://www.boston.gov',
					'Text' => 'Official website of the City of Boston',
				],
			],
			'RelatedTopics' => [
				[
					'FirstURL' => 'https://duckduckgo.com/Michelle_Wu',
					'Text' => 'Michelle Wu - American politician serving as Mayor of Boston since 2021.',
				],
			],
		];

		$handler = new WebSearchHandler();
		$records = $handler->parseDuckDuckGoInstantAnswer( $payload );

		$this->assertCount( 3, $records );
		$this->assertSame( 'Boston', $records[0]['title'] );
		$this->assertSame( 'https://en.wikipedia.org/wiki/Boston', $records[0]['href'] );
		$this->assertSame( 'https://www.boston.gov', $records[1]['href'] );
		$this->assertSame( 'Michelle Wu', $records[2]['title'] );
	}

	public function testParseGeminiGroundingResponseAndOpenAIAndAnthropicPayloads(): void {
		$handler = new WebSearchHandler( 'gemini', 'gemini-2.5-flash', 'test-key', '', '', 2, 10 );

		$geminiData = [
			'candidates' => [
				[
					'content' => [
						'parts' => [
							[ 'text' => 'Michelle Wu is the current mayor of Boston.' ],
						],
					],
					'groundingMetadata' => [
						'groundingChunks' => [
							[
								'web' => [
									'uri' => 'https://www.boston.gov/mayor',
									'title' => 'Mayor [City of Boston]',
								],
							],
							[
								'web' => [
									'uri' => 'https://en.wikipedia.org/wiki/Michelle_Wu',
									'title' => 'Michelle Wu - Wikipedia',
								],
							],
							[
								'web' => [
									'uri' => 'https://extra.example.com/ignored',
									'title' => 'Exceeds maxResults=2',
								],
							],
						],
					],
				],
			],
		];

		$geminiRecords = $handler->parseGeminiGroundingResponse( $geminiData );
		$this->assertCount( 2, $geminiRecords );
		$this->assertSame( 'Mayor (City of Boston)', $geminiRecords[0]['title'] );
		$this->assertSame( 'Michelle Wu is the current mayor of Boston.', $geminiRecords[0]['content'] );

		$openAIData = [
			'output' => [
				[
					'content' => [
						[
							'type' => 'output_text',
							'text' => 'Grounded OpenAI answer.',
							'annotations' => [
								[
									'type' => 'url_citation',
									'url' => 'https://example.com/openai-source',
									'title' => 'OpenAI Cited Page',
								],
							],
						],
					],
				],
			],
		];
		$openAIRecords = $handler->parseOpenAIResponsesPayload( $openAIData );
		$this->assertCount( 1, $openAIRecords );
		$this->assertSame( 'https://example.com/openai-source', $openAIRecords[0]['href'] );
		$this->assertSame( 'Grounded OpenAI answer.', $openAIRecords[0]['content'] );

		$anthropicData = [
			'content' => [
				[
					'type' => 'web_search_tool_result',
					'content' => [
						[
							'type' => 'web_search_result',
							'url' => 'https://example.com/anthropic-source',
							'title' => 'Anthropic Cited Page',
						],
					],
				],
				[
					'type' => 'text',
					'text' => 'Grounded Anthropic answer.',
				],
			],
		];
		$anthropicRecords = $handler->parseAnthropicWebSearchPayload( $anthropicData );
		$this->assertCount( 1, $anthropicRecords );
		$this->assertSame( 'https://example.com/anthropic-source', $anthropicRecords[0]['href'] );
		$this->assertSame( 'Grounded Anthropic answer.', $anthropicRecords[0]['content'] );
	}

	public function testIsSafeExternalUrlAndExtractLocationHeader(): void {
		$this->assertTrue( WebSearchHandler::isSafeExternalUrl( 'https://www.boston.gov/mayor' ) );
		$this->assertFalse( WebSearchHandler::isSafeExternalUrl( '/wiki/Local_Page' ) );
		$this->assertFalse( WebSearchHandler::isSafeExternalUrl( 'http://localhost:8080/secret' ) );
		$this->assertFalse( WebSearchHandler::isSafeExternalUrl( 'http://127.0.0.1/admin' ) );
		$this->assertFalse( WebSearchHandler::isSafeExternalUrl( 'http://169.254.169.254/latest/meta-data/' ) );
		$this->assertFalse( WebSearchHandler::isSafeExternalUrl( 'http://192.168.1.10/internal' ) );
		$this->assertFalse( WebSearchHandler::isSafeExternalUrl( 'javascript:alert(1)' ) );

		$headers = "HTTP/2 302 \r\nlocation: https://mapublichealth.org/mayor-michelle-wu/\r\n\r\n";
		$this->assertSame(
			'https://mapublichealth.org/mayor-michelle-wu/',
			WebSearchHandler::extractLocationHeader( $headers )
		);

		$ssrfHeaders = "HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:9200/_cluster/health\r\n\r\n";
		$this->assertNull( WebSearchHandler::extractLocationHeader( $ssrfHeaders ) );
	}

	public function testQueryCascadesFromEmptyPrimaryToFallbackTier(): void {
		$handler = new class( 'ollama', 'qwen2.5:1.5b' ) extends WebSearchHandler {
			protected function queryDuckDuckGoHtml( string $searchQuery ): array {
				return [];
			}

			protected function queryDuckDuckGoInstantAnswer( string $searchQuery ): array {
				return [
					[
						'title' => 'Boston Summary',
						'href' => 'https://en.wikipedia.org/wiki/Boston',
						'content' => 'Boston is the capital of Massachusetts.',
					],
				];
			}
		};

		$result = $handler->query( 'Update the mayor in the infobox', 'Boston' );
		$this->assertSame( 1, $result['num_results'] );
		$this->assertCount( 2, $result['steps'] );
		$this->assertSame( 'duckduckgo-html', $result['steps'][0]['strategy'] );
		$this->assertSame( 'duckduckgo-instant-answer', $result['steps'][1]['strategy'] );
		$this->assertStringContainsString( 'URL: https://en.wikipedia.org/wiki/Boston', $result['content'] );
		$this->assertSame( 'web', $result['sources'][0]['source'] );
	}

	public function testAllProviderTier1DispatchAndFallbackChains(): void {
		// 1. Gemini with API key cascades through all 5 strategies when each returns empty
		$geminiAllFail = new class( 'gemini', 'gemini-2.5-flash', 'key-123', '', 'https://searx.example.org/search' )
			extends WebSearchHandler {
			protected function queryGeminiGrounding( string $searchQuery, string $userQuery ): array {
				return [];
			}

			protected function queryCustomEndpoint( string $searchQuery ): array {
				return [];
			}

			protected function queryDuckDuckGoHtml( string $searchQuery ): array {
				return [];
			}

			protected function queryDuckDuckGoInstantAnswer( string $searchQuery ): array {
				return [];
			}

			protected function queryWikipediaFallback( string $searchQuery ): array {
				return [];
			}
		};
		$resGeminiFail = $geminiAllFail->query( 'Boston' );
		$this->assertSame( 0, $resGeminiFail['num_results'] );
		$this->assertSame( '', $resGeminiFail['content'] );
		$this->assertSame( [], $resGeminiFail['sources'] );
		$this->assertSame(
			[
				'gemini-google-search',
				'custom-endpoint',
				'duckduckgo-html',
				'duckduckgo-instant-answer',
				'wikipedia-fallback',
			],
			array_column( $resGeminiFail['steps'], 'strategy' )
		);

		// 2. OpenAI with API key tries openai-web-search first, then falls back to Tier 2
		$openaiFallback = new class( 'openai', 'gpt-4o-mini', 'sk-test' ) extends WebSearchHandler {
			protected function queryOpenAIWebSearch( string $searchQuery ): array {
				return [];
			}

			protected function queryDuckDuckGoHtml( string $searchQuery ): array {
				return [];
			}

			protected function queryDuckDuckGoInstantAnswer( string $searchQuery ): array {
				return [];
			}

			protected function queryWikipediaFallback( string $searchQuery ): array {
				return [
					[
						'title' => 'Tokyo (Wikipedia)',
						'href' => 'https://en.wikipedia.org/wiki/Tokyo',
						'content' => 'Tokyo is the capital of Japan.',
					],
				];
			}
		};
		$resOpenAI = $openaiFallback->query( 'Tokyo' );
		$this->assertSame( 1, $resOpenAI['num_results'] );
		$this->assertSame(
			[
				'openai-web-search',
				'duckduckgo-html',
				'duckduckgo-instant-answer',
				'wikipedia-fallback',
			],
			array_column( $resOpenAI['steps'], 'strategy' )
		);

		// 3. Anthropic with API key tries anthropic-web-search first and stops when it succeeds
		$anthropicHit = new class( 'anthropic', 'claude-haiku-4-5-20251001', 'sk-ant-test' ) extends WebSearchHandler {
			protected function queryAnthropicWebSearch( string $searchQuery ): array {
				return [
					[
						'title' => 'Anthropic Result',
						'href' => 'https://example.org/anthropic',
						'content' => 'Direct Anthropic answer.',
					],
				];
			}

			protected function queryDuckDuckGoHtml( string $searchQuery ): array {
				throw new \RuntimeException( 'Tier 2 should not run when Tier 1 succeeded' );
			}
		};
		$resAnthropic = $anthropicHit->query( 'Anthropic test' );
		$this->assertSame( 1, $resAnthropic['num_results'] );
		$this->assertSame( [ 'anthropic-web-search' ], array_column( $resAnthropic['steps'], 'strategy' ) );

		// 4. Azure and Ollama skip Tier 1 completely (even with a key) and go straight to Tier 2
		foreach ( [ 'ollama', 'azure', 'unknown-provider' ] as $prov ) {
			$nonTier1 = new class( $prov, 'model-x', 'some-key' ) extends WebSearchHandler {
				protected function queryGeminiGrounding( string $q, string $u ): array {
					throw new \RuntimeException( 'Gemini must not run for ' . $q );
				}

				protected function queryDuckDuckGoHtml( string $searchQuery ): array {
					return [
						[
							'title' => 'DDG Hit',
							'href' => 'https://example.org/ddg',
							'content' => 'Found via DDG.',
						],
					];
				}
			};
			$res = $nonTier1->query( 'test query' );
			$this->assertSame( 1, $res['num_results'] );
			$this->assertSame( [ 'duckduckgo-html' ], array_column( $res['steps'], 'strategy' ) );
		}

		// 5. Gemini/OpenAI/Anthropic WITHOUT API key skip Tier 1 completely
		$noKeyGemini = new class( 'gemini', 'gemini-2.5-flash', '' ) extends WebSearchHandler {
			protected function queryGeminiGrounding( string $q, string $u ): array {
				throw new \RuntimeException( 'Tier 1 must not run without API key' );
			}

			protected function queryDuckDuckGoHtml( string $searchQuery ): array {
				return [
					[
						'title' => 'No-Key Fallback',
						'href' => 'https://example.org/nokey',
						'content' => 'Fallback worked.',
					],
				];
			}
		};
		$resNoKey = $noKeyGemini->query( 'test' );
		$this->assertSame( [ 'duckduckgo-html' ], array_column( $resNoKey['steps'], 'strategy' ) );
	}

	public function testGeminiModelFallbackThinkingFilterAndRedirectResolution(): void {
		$handler = new class( 'gemini', 'gemini-3-flash-preview', 'api-key', 'generativelanguage.googleapis.com/v1' )
			extends WebSearchHandler {
			/** @var string[] */
			public array $calledUrls = [];

			protected function httpPostJson( string $url, array $payload, array $extraHeaders = [] ): ?array {
				$this->calledUrls[] = $url;
				// Simulate configured preview model returning 429 (null)
				if ( strpos( $url, 'gemini-3-flash-preview' ) !== false ) {
					return null;
				}
				// Simulate gemini-2.5-flash returning thought part + unsafe first chunk + safe redirect chunk
				return [
					'candidates' => [
						[
							'content' => [
								'parts' => [
									[ 'text' => 'Internal secret chain of thought', 'thought' => true ],
									[ 'text' => 'Michelle Wu is the Mayor of Boston.' ],
								],
							],
							'groundingMetadata' => [
								'groundingChunks' => [
									[
										'web' => [
											'uri' => 'http://127.0.0.1/private',
											'title' => 'Private Internal',
										],
									],
									[
										'web' => [
											'uri' => 'https://vertexaisearch.cloud.google.com/'
												. 'grounding-api-redirect/abc',
											'title' => 'boston.gov',
										],
									],
									[
										'web' => [
											'uri' => 'https://vertexaisearch.cloud.google.com/'
												. 'grounding-api-redirect/ssrf',
											'title' => 'ssrf.example',
										],
									],
								],
							],
						],
					],
				];
			}

			protected function resolveGroundingRedirects( array $urls ): array {
				$prefix = 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/';
				return [
					$prefix . 'abc' => 'https://www.boston.gov/mayor',
					$prefix . 'ssrf' => 'http://169.254.169.254/latest',
				];
			}
		};

		$result = $handler->query( 'Current mayor of Boston' );
		$this->assertCount( 2, $handler->calledUrls );
		$this->assertStringStartsWith(
			'https://generativelanguage.googleapis.com/v1beta/models/gemini-3-flash-preview',
			$handler->calledUrls[0]
		);
		$this->assertStringStartsWith(
			'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash',
			$handler->calledUrls[1]
		);
		$this->assertSame( 2, $result['num_results'] );
		// First valid record (after unsafe chunk 0 was skipped) MUST still receive summaryText, without thought text
		$this->assertSame( 'https://www.boston.gov/mayor', $result['records'][0]['href'] );
		$this->assertSame( 'Michelle Wu is the Mayor of Boston.', $result['records'][0]['content'] );
		$this->assertStringNotContainsString( 'Internal secret chain of thought', $result['content'] );
		// Unsafe redirect target must NOT overwrite the URL
		$this->assertSame(
			'https://vertexaisearch.cloud.google.com/grounding-api-redirect/ssrf',
			$result['records'][1]['href']
		);
	}

	public function testOpenAIAndAnthropicMultiBlockAndCitationCornerCases(): void {
		$handler = new WebSearchHandler( 'openai', 'gpt-4o-mini', 'key', '', '', 5, 10 );

		// OpenAI: multiple text blocks, duplicate URLs, unsafe URL skipped before valid citation
		$openAIData = [
			'output' => [
				[
					'content' => [
						[
							'type' => 'output_text',
							'text' => 'Part one summary.',
							'annotations' => [
								[ 'type' => 'url_citation', 'url' => 'http://10.0.0.1/bad', 'title' => 'Bad' ],
								[ 'type' => 'url_citation', 'url' => 'https://example.org/a', 'title' => '' ],
								[ 'type' => 'url_citation', 'url' => 'https://example.org/a', 'title' => 'Duplicate' ],
							],
						],
						[
							'type' => 'output_text',
							'text' => 'Part two details.',
							'annotations' => [
								[ 'type' => 'url_citation', 'url' => 'https://example.org/b', 'title' => 'Source B' ],
							],
						],
					],
				],
			],
		];
		$oRecords = $handler->parseOpenAIResponsesPayload( $openAIData );
		$this->assertCount( 2, $oRecords );
		$this->assertSame( 'example.org', $oRecords[0]['title'] );
		$this->assertSame( "Part one summary.\nPart two details.", $oRecords[0]['content'] );
		$this->assertSame( 'https://example.org/b', $oRecords[1]['href'] );

		// Anthropic: unsafe first web_search_result skipped, inline web_search_result_location captured
		$anthropicData = [
			'content' => [
				[
					'type' => 'web_search_tool_result',
					'content' => [
						[ 'type' => 'web_search_result', 'url' => 'http://localhost/internal', 'title' => 'Local' ],
						[ 'type' => 'web_search_result', 'url' => 'https://example.org/ant1', 'title' => 'Ant 1' ],
					],
				],
				[
					'type' => 'text',
					'text' => 'Anthropic combined answer.',
					'citations' => [
						[
							'type' => 'web_search_result_location',
							'url' => 'https://example.org/ant2',
							'title' => 'Ant 2 Inline',
						],
					],
				],
			],
		];
		$aRecords = $handler->parseAnthropicWebSearchPayload( $anthropicData );
		$this->assertCount( 2, $aRecords );
		$this->assertSame( 'https://example.org/ant1', $aRecords[0]['href'] );
		$this->assertSame( 'Anthropic combined answer.', $aRecords[0]['content'] );
		$this->assertSame( 'https://example.org/ant2', $aRecords[1]['href'] );
	}

	public function testCustomEndpointFormatsAndWikipediaFallbackParsing(): void {
		$handler = new WebSearchHandler(
			'ollama',
			'llama3',
			'',
			'',
			'https://searx.example.org/search?lang=en',
			2,
			10
		);

		// SearXNG format
		$searx = $handler->parseCustomSearchJson( [
			'results' => [
				[ 'url' => 'http://192.168.0.1/bad', 'title' => 'Private', 'content' => 'Skip' ],
				[ 'url' => 'https://example.org/r1', 'title' => 'Result 1', 'content' => 'Snippet 1' ],
				[ 'url' => 'https://example.org/r1', 'title' => 'Dup', 'content' => 'Dup' ],
				[ 'url' => 'https://example.org/r2', 'title' => 'Result 2', 'content' => '' ],
				[ 'url' => 'https://example.org/r3', 'title' => 'Result 3', 'content' => 'Over cap' ],
			],
		] );
		$this->assertCount( 2, $searx );
		$this->assertSame( 'Snippet 1', $searx[0]['content'] );
		$this->assertSame( 'Result 2', $searx[1]['content'] );

		// Brave web.results format
		$brave = $handler->parseCustomSearchJson( [
			'web' => [
				'results' => [
					[ 'url' => 'https://example.org/b1', 'title' => 'Brave 1', 'description' => 'Desc 1' ],
				],
			],
		] );
		$this->assertCount( 1, $brave );
		$this->assertSame( 'Desc 1', $brave[0]['content'] );

		// Wikipedia Action API JSON sorting & missing-page filtering
		$wiki = $handler->parseWikipediaSearchJson( [
			'query' => [
				'pages' => [
					'10' => [
						'index' => 2,
						'title' => 'Second Page',
						'fullurl' => 'https://en.wikipedia.org/wiki/Second_Page',
						'extract' => 'Second extract.',
					],
					'11' => [
						'index' => 1,
						'title' => 'First Page',
						'fullurl' => 'https://en.wikipedia.org/wiki/First_Page',
						'extract' => 'First extract.',
					],
					'12' => [
						'index' => 3,
						'missing' => true,
						'title' => 'Missing',
						'fullurl' => 'https://en.wikipedia.org/wiki/Missing',
						'extract' => 'Should skip.',
					],
				],
			],
		] );
		$this->assertCount( 2, $wiki );
		$this->assertSame( 'First Page (Wikipedia)', $wiki[0]['title'] );
		$this->assertSame( 'Second Page (Wikipedia)', $wiki[1]['title'] );
	}

	public function testSsrfHardeningBlocksAllUnsafeUrlVariants(): void {
		$unsafe = [
			'',
			'/wiki/Local_Page',
			'javascript:alert(1)',
			'file:///etc/passwd',
			'ftp://example.com/file',
			'data:text/html,<h1>x</h1>',
			'http://localhost/admin',
			'http://sub.localhost/admin',
			'http://service.local/api',
			'http://metadata.google.internal/computeMetadata/v1/',
			'http://redis:6379/',
			'http://elasticsearch:9200/',
			'http://127.0.0.1/admin',
			'http://10.0.0.1/secret',
			'http://172.16.0.5/secret',
			'http://192.168.1.10/internal',
			'http://169.254.169.254/latest/meta-data/',
			'http://0.0.0.0/',
			'http://[::1]/',
			'http://[::ffff:127.0.0.1]/',
			'http://[::ffff:169.254.169.254]/',
			'http://2130706433/',
			'http://0x7f000001/',
			'http://0177.0.0.1/',
			'http://127.1/',
			'https://user:pass@example.com/secret',
			"https://example.com/path\nHeader: injected",
		];
		foreach ( $unsafe as $badUrl ) {
			$this->assertFalse(
				WebSearchHandler::isSafeExternalUrl( $badUrl ),
				"Expected unsafe URL to be rejected: {$badUrl}"
			);
		}

		$safe = [
			'https://www.boston.gov/mayor',
			'https://en.wikipedia.org/wiki/S%C3%A3o_Paulo',
			'http://example.com:8080/path?a=1&b=2#section',
			'https://93.184.216.34/page',
		];
		foreach ( $safe as $goodUrl ) {
			$this->assertTrue(
				WebSearchHandler::isSafeExternalUrl( $goodUrl ),
				"Expected safe URL to be allowed: {$goodUrl}"
			);
		}
	}

	public function testQueryAndParserEdgeCases(): void {
		$handler = new WebSearchHandler();

		// Empty query returns empty result with 0 steps
		$emptyRes = $handler->query( '   ', '' );
		$this->assertSame( 0, $emptyRes['num_results'] );
		$this->assertSame( [], $emptyRes['steps'] );

		// Empty instruction with target page falls back to target page
		$this->assertSame( 'São Paulo', WebSearchHandler::extractSearchQuery( '  ', 'São Paulo' ) );

		// Long UTF-8 query truncated cleanly <= 200 chars
		$longQuery = str_repeat( 'São Paulo restaurantes tailandeses ', 10 );
		$extracted = WebSearchHandler::extractSearchQuery( $longQuery );
		$this->assertTrue( mb_strlen( $extracted, 'UTF-8' ) <= 200 );
		$this->assertTrue( mb_check_encoding( $extracted, 'UTF-8' ) );

		// Relative /l/?uddg=... unwrap
		$this->assertSame(
			'https://example.org/thai',
			WebSearchHandler::unwrapDuckDuckGoUrl( '/l/?uddg=https%3A%2F%2Fexample.org%2Fthai' )
		);
		$this->assertSame( '', WebSearchHandler::unwrapDuckDuckGoUrl( '   ' ) );

		// Nested RelatedTopics[].Topics[] in DuckDuckGo Instant Answer
		$nestedDdg = $handler->parseDuckDuckGoInstantAnswer( [
			'RelatedTopics' => [
				[
					'Name' => 'Cities',
					'Topics' => [
						[
							'FirstURL' => 'https://duckduckgo.com/Sao_Paulo',
							'Text' => 'São Paulo - Largest city in Brazil.',
						],
					],
				],
			],
		] );
		$this->assertCount( 1, $nestedDdg );
		$this->assertSame( 'São Paulo', $nestedDdg[0]['title'] );
	}

	public function testResolveFollowUpQueryUsesConversationHistory(): void {
		$history = [
			[ 'role' => 'user', 'content' => 'Who is the current mayor of Boston?' ],
			[
				'role' => 'assistant',
				'content' => 'The current mayor of Boston is Michelle Wu. She assumed office on November 16, 2021.',
			],
		];

		// Pronoun-only follow-up resolves to "Michelle Wu Boston" (NOT bare "Tell more about her")
		$this->assertSame(
			'Michelle Wu Boston',
			WebSearchHandler::resolveFollowUpQuery( 'Tell more about her', $history )
		);

		// Specific follow-up with pronoun keeps the follow-up question + prepends subject
		$this->assertSame(
			'Michelle Wu Boston Where did she go to college?',
			WebSearchHandler::resolveFollowUpQuery( 'Where did she go to college?', $history )
		);

		// Unrelated standalone question is NOT polluted by prior history
		$this->assertSame(
			'What is the population of Tokyo?',
			WebSearchHandler::resolveFollowUpQuery( 'What is the population of Tokyo?', $history )
		);

		// Empty history returns original query untouched
		$this->assertSame(
			'Tell more about her',
			WebSearchHandler::resolveFollowUpQuery( 'Tell more about her', [] )
		);

		// Standalone queries containing expletive/temporal "it"/"this" or their own proper nouns are NOT polluted
		$richHistory = [
			[ 'role' => 'user', 'content' => 'Who is the current mayor of Boston?' ],
			[
				'role' => 'assistant',
				'content' => 'The current mayor of Boston is Michelle Wu. Her political journey began in 2013. '
					. 'During her time she led housing reforms.',
			],
		];
		$this->assertSame(
			'How tall is the Eiffel Tower and when was it built?',
			WebSearchHandler::resolveFollowUpQuery(
				'How tall is the Eiffel Tower and when was it built?',
				$richHistory
			)
		);
		$this->assertSame(
			'Is it going to rain in Paris this weekend?',
			WebSearchHandler::resolveFollowUpQuery(
				'Is it going to rain in Paris this weekend?',
				$richHistory
			)
		);
		// Pronoun follow-up does NOT extract stop words like "Her" or "During" as entities
		$this->assertSame(
			'Michelle Wu Boston',
			WebSearchHandler::resolveFollowUpQuery( 'Tell me more about her', $richHistory )
		);

		// Common English phrases ("Find out...", "Research shows...") are NOT chopped by extractSearchQuery
		$this->assertSame(
			'Find out who won the 2024 Nobel Prize in Physics',
			WebSearchHandler::extractSearchQuery( 'Find out who won the 2024 Nobel Prize in Physics' )
		);
		$this->assertSame(
			'Research shows coffee is healthy',
			WebSearchHandler::extractSearchQuery( 'Research shows coffee is healthy?' )
		);
		$this->assertSame(
			'Michelle Wu',
			WebSearchHandler::extractSearchQuery( 'Can you create a new page with this info', 'Michelle Wu' )
		);
		$this->assertSame(
			'Michelle Wu',
			WebSearchHandler::extractSearchQuery( 'Create a new page about her', 'Michelle Wu' )
		);
		$this->assertSame(
			'Michelle Wu early career',
			WebSearchHandler::extractSearchQuery( 'Create a new page about her early career', 'Michelle Wu' )
		);

		// Edit search disambiguation carries context from prior chat turns without polluting standalone edits
		$chatHistory = [
			[ 'role' => 'user', 'content' => 'Who is the current mayor of Boston?' ],
			[ 'role' => 'assistant', 'content' => 'Michelle Wu is the current Mayor of Boston.' ],
			[ 'role' => 'user', 'content' => 'Where was she born?' ],
			[ 'role' => 'assistant', 'content' => 'She was born in Chicago.' ],
			[ 'role' => 'assistant', 'content' => 'Rate limit exceeded for Gemini API. Please try again.' ],
		];
		$this->assertSame(
			'Michelle Wu',
			WebSearchHandler::extractHistorySubjects( $chatHistory )[0]
		);
		$this->assertSame(
			'Michelle Wu Mayor of Boston Chicago',
			WebSearchHandler::disambiguateEditSearchQuery(
				'Michelle Wu',
				'Can you create a new page with this info',
				$chatHistory
			)
		);
		$this->assertSame(
			'Famous Bridges suspension bridges',
			WebSearchHandler::disambiguateEditSearchQuery(
				'Famous Bridges suspension bridges',
				'Create a new page with a table of suspension bridges',
				$chatHistory
			)
		);

		// Wildcard DNS rebinding domains and relative Location redirects
		$this->assertFalse( WebSearchHandler::isSafeExternalUrl( 'http://127.0.0.1.nip.io/' ) );
		$this->assertFalse( WebSearchHandler::isSafeExternalUrl( 'https://app.localtest.me/admin' ) );
		$this->assertSame(
			'https://html.duckduckgo.com/html/?q=Boston',
			WebSearchHandler::resolveRedirectUrl(
				'https://html.duckduckgo.com/html/',
				'/html/?q=Boston'
			)
		);
	}
}
