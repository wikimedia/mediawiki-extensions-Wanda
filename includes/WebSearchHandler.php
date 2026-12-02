<?php

namespace MediaWiki\Extension\Wanda;

use Config;
use DOMDocument;
use DOMXPath;
use MediaWiki\MediaWikiServices;

/**
 * Multi-tier web search handler for Wanda chat and editing workflows.
 *
 * Tier 1 uses provider-native search grounding when available (Gemini Google Search
 * grounding, OpenAI Responses web_search_preview, Anthropic web_search_20250305).
 * Tier 2 falls back to a provider-agnostic chain (configured JSON search endpoint,
 * DuckDuckGo HTML search, DuckDuckGo Instant Answer JSON API, and Wikipedia Action API)
 * so non-Gemini providers such as Ollama and Azure work out of the box.
 */
class WebSearchHandler {

	private const DEFAULT_MAX_RESULTS = 5;
	private const MAX_RESULTS_CAP = 10;
	private const MAX_SNIPPET_CHARS = 3000;
	private const MAX_RESPONSE_BYTES = 524288;
	private const USER_AGENT = 'MediaWiki-Wanda-Extension/1.0 (https://www.mediawiki.org/wiki/Extension:Wanda)';

	/** @var string */
	private string $provider;

	/** @var string */
	private string $model;

	/** @var string */
	private string $apiKey;

	/** @var string */
	private string $apiEndpoint;

	/** @var string */
	private string $searchEndpoint;

	/** @var int */
	private int $maxResults;

	/** @var int */
	private int $timeout;

	/** @var string */
	private string $proxy;

	/**
	 * @param string $provider LLM provider name (gemini, openai, anthropic, ollama, azure)
	 * @param string $model LLM model identifier
	 * @param string $apiKey LLM provider API key
	 * @param string $apiEndpoint Custom LLM API endpoint
	 * @param string $searchEndpoint Optional custom/SearXNG JSON search endpoint
	 * @param int $maxResults Maximum number of web search results to return
	 * @param int $timeout HTTP request timeout in seconds
	 * @param string $proxy Optional HTTP proxy URL
	 */
	public function __construct(
		string $provider = '',
		string $model = '',
		string $apiKey = '',
		string $apiEndpoint = '',
		string $searchEndpoint = '',
		int $maxResults = self::DEFAULT_MAX_RESULTS,
		int $timeout = 15,
		string $proxy = ''
	) {
		$this->provider = strtolower( trim( $provider ) );
		$this->model = trim( $model );
		$this->apiKey = trim( $apiKey );
		$this->apiEndpoint = trim( $apiEndpoint );
		$this->searchEndpoint = trim( $searchEndpoint );
		$this->maxResults = max( 1, min( self::MAX_RESULTS_CAP, $maxResults ) );
		$this->timeout = max( 3, min( 30, $timeout ) );
		$this->proxy = trim( $proxy );
	}

	/**
	 * Construct a WebSearchHandler from MediaWiki configuration.
	 *
	 * @param Config $config
	 * @return self
	 */
	public static function fromConfig( Config $config ): self {
		$provider = (string)( $config->get( 'WandaLLMProvider' ) ?? 'ollama' );
		$model = (string)( $config->get( 'WandaLLMModel' ) ?? '' );
		$apiKey = (string)( $config->get( 'WandaLLMApiKey' ) ?? '' );
		$defaultEndpoint = $provider === 'gemini'
			? 'https://generativelanguage.googleapis.com/v1'
			: 'http://ollama:11434/api/';
		$apiEndpoint = (string)( $config->get( 'WandaLLMApiEndpoint' ) ?? $defaultEndpoint );
		$searchEndpoint = $config->has( 'WandaWebSearchEndpoint' )
			? (string)( $config->get( 'WandaWebSearchEndpoint' ) ?? '' )
			: '';
		$maxResults = $config->has( 'WandaWebSearchMaxResults' )
			? (int)( $config->get( 'WandaWebSearchMaxResults' ) ?? self::DEFAULT_MAX_RESULTS )
			: self::DEFAULT_MAX_RESULTS;
		$timeout = $config->has( 'WandaWebSearchTimeout' )
			? (int)( $config->get( 'WandaWebSearchTimeout' ) ?? 15 )
			: 15;
		$proxy = '';
		if ( $config->has( 'HTTPProxy' ) ) {
			$proxy = (string)( $config->get( 'HTTPProxy' ) ?? '' );
		} else {
			$mainConfig = MediaWikiServices::getInstance()->getMainConfig();
			if ( $mainConfig->has( 'HTTPProxy' ) ) {
				$proxy = (string)( $mainConfig->get( 'HTTPProxy' ) ?? '' );
			}
		}

		return new self(
			$provider,
			$model,
			$apiKey,
			$apiEndpoint,
			$searchEndpoint,
			$maxResults,
			$timeout,
			$proxy
		);
	}

	/**
	 * Extract a focused search engine query from a user instruction and optional target page title.
	 *
	 * Strips conversational/editing boilerplate ("do a Google search to find",
	 * "and make a bulleted list...", "in the infobox") and prepends the target
	 * page title when none of its significant words appear in the instruction.
	 *
	 * @param string $instruction Raw user prompt or edit instruction
	 * @param string $targetTitle Optional target wiki page title for context
	 * @return string Focused search query
	 */
	public static function extractSearchQuery( string $instruction, string $targetTitle = '' ): string {
		$q = trim( $instruction );
		if ( $q === '' ) {
			return trim( $targetTitle );
		}

		$q = preg_replace(
			'/^(?:please\s+|can\s+you\s+|could\s+you\s+)*'
			. '(?:use\s+(?:google|web\s+search|the\s+web)\s+to\s+(?:find|search\s+for|look\s+up)\s+'
			. '|do\s+a\s+(?:google|web|internet)\s+search\s+(?:to\s+find|for|and\s+find|on|about)\s+'
			. '|search\s+(?:the\s+)?(?:web|google|internet)\s+(?:to\s+find|for|and\s+find|on|about)\s+'
			. '|(?:find|look\s+up|research|get)\s+(?:from\s+the\s+web\s+|online\s+)'
			. '|(?:find(?!\s+out\b)|look\s+up)\s+'
			. '|research\s+(?:on|about|for)\s+)/iu',
			'',
			$q
		);

		$q = preg_replace(
			'/^(?:please\s+|can\s+you\s+|could\s+you\s+|would\s+you\s+)*'
			. '(?:(?:update|edit|add|create|make|write|modify|change|fill\s+in|populate|set|replace)\s+'
			. '(?:a\s+|an\s+|the\s+)?(?:new\s+)?)'
			. '(?:(?:wiki\s+)?(?:infobox|table|wikitable|template|section|page|article)'
			. '(?:\s+(?:of|for|on|in|about)\s+(?:the\s+)?)?)?/iu',
			'',
			$q
		);

		$q = preg_replace(
			'/^\s*(?:(?:him|her|it|them|this|that|these|those)\b[\s.?!]*$'
			. '|(?:with|using|from|based\s+on|containing)\s+(?:this|that|the|these|the\s+above)'
			. '(?:\s+(?:info|information|data|details?|content|facts?|summary|conversation|chat))?\b.*$)/isu',
			'',
			$q
		);
		if ( trim( $targetTitle ) !== '' ) {
			$q = preg_replace( '/^\s*(?:her|his|their|its)\s+/iu', '', $q );
		}

		$q = preg_replace(
			'/,?\s+and\s+(?:make|create|put|add|update|write|build|format|insert|turn)\s+'
			. '(?:a\s+|an\s+|the\s+|them\s+|it\s+)?'
			. '(?:bulleted\s+list|numbered\s+list|list|table|wikitable|infobox|section|new\s+page|page)\b.*$/isu',
			'',
			$q
		);

		$q = preg_replace(
			'/\s+(?:in|into|on|to)\s+(?:a\s+new\s+page|the\s+infobox|the\s+table|the\s+wikitable'
			. '|the\s+page|the\s+article|a\s+table|a\s+list)\b.*$/isu',
			'',
			$q
		);

		$q = preg_replace( '/,?\s+with\s+each\s+\w+\s+as\s+a\s+link\b.*$/isu', '', $q );
		$q = trim( (string)preg_replace( '/\s+/u', ' ', $q ), " \t\n\r\0\x0B.,;:!?" );

		$cleanTarget = trim( str_replace( '_', ' ', $targetTitle ) );
		if ( $q === '' ) {
			if ( $cleanTarget !== '' ) {
				return mb_substr( $cleanTarget, 0, 200, 'UTF-8' );
			}
			$q = trim( $instruction );
		}
		if ( $cleanTarget !== '' ) {
			$targetWords = array_filter(
				preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $cleanTarget, 'UTF-8' ) ) ?: [],
				static function ( string $w ): bool {
					return mb_strlen( $w, 'UTF-8' ) >= 3;
				}
			);
			$lowerQ = mb_strtolower( $q, 'UTF-8' );
			$hasTargetWord = false;
			foreach ( $targetWords as $tw ) {
				if ( mb_strpos( $lowerQ, $tw, 0, 'UTF-8' ) !== false ) {
					$hasTargetWord = true;
					break;
				}
			}
			if ( !$hasTargetWord ) {
				$q = $cleanTarget . ' ' . $q;
			}
		}

		$q = trim( (string)preg_replace( '/\s+/u', ' ', $q ) );
		if ( mb_strlen( $q, 'UTF-8' ) > 200 ) {
			$q = trim( mb_substr( $q, 0, 200, 'UTF-8' ) );
		}
		return $q;
	}

	/**
	 * Resolve anaphoric follow-up chat queries (e.g. "Tell more about her") using recent
	 * conversation history so web search queries the actual subject rather than bare pronouns.
	 *
	 * @param string $userQuery
	 * @param array<int,array{role?:string,content?:string}> $conversationHistory
	 * @return string
	 */
	public static function resolveFollowUpQuery( string $userQuery, array $conversationHistory ): string {
		$q = trim( $userQuery );
		if ( $q === '' || !$conversationHistory ) {
			return $q;
		}

		$hasStrongFollowUp = (bool)preg_match(
			'/\b(?:he|him|his|she|her|hers|they|them|their|theirs)\b'
			. '|\b(?:tell\s+(?:me\s+)?(?:more|about)|more\s+(?:about|details?|info|information)'
			. '|elaborate|go\s+on|continue|what\s+else|anything\s+else|who\s+else)\b/iu',
			$q
		);
		$hasWeakDemonstrative = !$hasStrongFollowUp && (bool)preg_match(
			'/\b(?:it|its|this|that|these|those|there)\b/iu',
			$q
		);
		if ( $hasWeakDemonstrative ) {
			// Skip expletive/temporal English idioms ("Is it going to rain", "this weekend", etc.)
			// or standalone queries that already name their own proper-noun subject ("Eiffel Tower").
			$isExpletiveOrTemporal = (bool)preg_match(
				'/\b(?:is|was|will|would|does|did|can|could)\s+it\s+'
				. '(?:going|rain|snow|possible|true|safe|worth|take)\b'
				. '|\b(?:this|that)\s+(?:morning|afternoon|evening|night|week|weekend'
				. '|month|year|century|season|time|way)\b/iu',
				$q
			);
			if ( $isExpletiveOrTemporal || self::extractKeySubjects( $q ) !== [] ) {
				return $q;
			}
		}
		if ( !$hasStrongFollowUp && !$hasWeakDemonstrative ) {
			return $q;
		}

		$recent = array_reverse( array_slice( $conversationHistory, -6 ) );
		$entities = [];
		$fallbackText = '';
		foreach ( $recent as $turn ) {
			if ( !is_array( $turn ) || self::isIgnoredHistoryTurn( $turn ) ) {
				continue;
			}
			$content = trim( (string)( $turn['content'] ?? '' ) );
			if ( $content === '' ) {
				continue;
			}
			if ( $fallbackText === '' ) {
				$fallbackText = $content;
			}
			$found = self::extractKeySubjects( $content );
			if ( $found ) {
				$entities = $found;
				break;
			}
		}
		if ( !$entities && $fallbackText !== '' ) {
			$fallbackSubject = self::extractSearchQuery( $fallbackText );
			if ( $fallbackSubject !== '' ) {
				$entities = [ mb_substr( $fallbackSubject, 0, 80, 'UTF-8' ) ];
			}
		}
		if ( !$entities ) {
			return $q;
		}

		$subjectPrefix = implode( ' ', array_slice( $entities, 0, 4 ) );
		$cleanedFollowUp = trim(
			(string)preg_replace(
				'/^(?:please\s+|can\s+you\s+)?(?:tell\s+(?:me\s+)?(?:more\s+)?(?:about\s+)?'
				. '|give\s+(?:me\s+)?more\s+(?:details?|info|information)\s+(?:about\s+|on\s+)?)'
				. '(?:him|her|it|them|this|that|these|those)?[\s.?!]*$/iu',
				'',
				$q
			)
		);

		$resolved = $cleanedFollowUp !== '' ? $subjectPrefix . ' ' . $cleanedFollowUp : $subjectPrefix;
		$resolved = trim( (string)preg_replace( '/\s+/u', ' ', $resolved ) );
		if ( mb_strlen( $resolved, 'UTF-8' ) > 200 ) {
			$resolved = trim( mb_substr( $resolved, 0, 200, 'UTF-8' ) );
		}
		return $resolved;
	}

	/**
	 * Extract likely proper-noun subject phrases from prior conversation turns.
	 *
	 * @param string $text
	 * @return string[]
	 */
	private static function extractKeySubjects( string $text ): array {
		// Ignore markdown section headings and bold list labels (e.g. "### Historical Significance")
		$cleanText = (string)preg_replace( '/^\s*#{1,6}\s+[^\n]*/mu', ' ', $text );
		$cleanText = (string)preg_replace( '/^\s*[-*+]\s+\*\*[^*\n]{1,60}\*\*\s*:/mu', ' ', $cleanText );
		$stopWords = [
			'the', 'a', 'an', 'she', 'he', 'they', 'it', 'her', 'his', 'him', 'their', 'theirs',
			'its', 'our', 'your', 'my', 'this', 'that', 'these', 'those', 'here', 'there',
			'who', 'what', 'where', 'when', 'why', 'how', 'which', 'yes', 'no', 'is', 'are', 'was',
			'were', 'will', 'would', 'can', 'could', 'should', 'do', 'does', 'did', 'has', 'have',
			'in', 'on', 'at', 'by', 'for', 'as', 'to', 'of', 'from', 'with', 'without', 'into',
			'during', 'before', 'after', 'under', 'over', 'between', 'among', 'through', 'since',
			'until', 'while', 'about', 'against', 'within', 'across', 'around', 'behind', 'beyond',
			'based', 'however', 'also', 'currently', 'according', 'key', 'notable', 'famous',
			'background', 'personal', 'political', 'career', 'education', 'history', 'summary',
			'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
			'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august',
			'september', 'october', 'november', 'december', 'monday', 'tuesday', 'wednesday',
			'thursday', 'friday', 'saturday', 'sunday', 'sources', 'source',
		];

		$entities = [];
		$seen = [];
		if ( preg_match_all(
			'/\b(\p{Lu}[\p{L}\p{N}\'-]+(?:\s+(?:de|da|do|of|the|and|&|in)?\s*\p{Lu}[\p{L}\p{N}\'-]+)*)\b/u',
			$cleanText,
			$matches
		) ) {
			foreach ( $matches[1] as $phrase ) {
				$phrase = trim( preg_replace( '/\s+/u', ' ', $phrase ) );
				$words = explode( ' ', $phrase );
				while ( $words && in_array( mb_strtolower( $words[0], 'UTF-8' ), $stopWords, true ) ) {
					array_shift( $words );
				}
				if ( !$words ) {
					continue;
				}
				$clean = implode( ' ', $words );
				$norm = mb_strtolower( $clean, 'UTF-8' );
				if ( mb_strlen( $clean, 'UTF-8' ) < 2 || isset( $seen[$norm] ) ) {
					continue;
				}
				$seen[$norm] = true;
				$entities[] = $clean;
				if ( count( $entities ) >= 5 ) {
					break;
				}
			}
		}

		// Prefer multi-word proper nouns (e.g. "Michelle Wu") ahead of single-word ones (e.g. "Boston")
		// while preserving original appearance order so the main subject precedes later headings/titles.
		$multiWord = [];
		$singleWord = [];
		foreach ( $entities as $entity ) {
			if ( strpos( $entity, ' ' ) !== false ) {
				$multiWord[] = $entity;
			} else {
				$singleWord[] = $entity;
			}
		}

		return array_merge( $multiWord, $singleWord );
	}

	/**
	 * Extract recent key subjects from conversation history (newest turn's multi-word subjects first).
	 *
	 * @param array<int,array{role?:string,content?:string}> $conversationHistory
	 * @return string[]
	 */
	public static function extractHistorySubjects( array $conversationHistory ): array {
		$recent = array_reverse( array_slice( $conversationHistory, -6 ) );
		$multiWord = [];
		$singleWord = [];
		$seen = [];
		foreach ( $recent as $turn ) {
			if ( !is_array( $turn ) || self::isIgnoredHistoryTurn( $turn ) ) {
				continue;
			}
			$content = trim( (string)( $turn['content'] ?? '' ) );
			if ( $content === '' ) {
				continue;
			}
			foreach ( self::extractKeySubjects( $content ) as $subj ) {
				$norm = mb_strtolower( $subj, 'UTF-8' );
				if ( isset( $seen[$norm] ) ) {
					continue;
				}
				$seen[$norm] = true;
				if ( strpos( $subj, ' ' ) !== false ) {
					$multiWord[] = $subj;
				} else {
					$singleWord[] = $subj;
				}
			}
			if ( $multiWord && count( $multiWord ) + count( $singleWord ) >= 2 ) {
				break;
			}
		}
		return array_slice( array_merge( $multiWord, $singleWord ), 0, 5 );
	}

	/**
	 * Skip assistant error/apology turns so provider error messages (e.g. "Gemini API") never
	 * pollute follow-up queries or inferred edit targets.
	 *
	 * @param array<string,mixed> $turn
	 * @return bool
	 */
	private static function isIgnoredHistoryTurn( array $turn ): bool {
		$role = strtolower( trim( (string)( $turn['role'] ?? '' ) ) );
		if ( $role !== 'assistant' && $role !== 'bot' ) {
			return false;
		}
		$content = trim( (string)( $turn['content'] ?? '' ) );
		return $content === 'NO_MATCHING_CONTEXT' || (bool)preg_match(
			'/\b(?:rate\s+limit\s+exceeded|quota\s+exceeded|error\s+fetching\s+response'
			. '|error\s+connecting\s+to\s+wanda|having\s+trouble\s+generating'
			. '|no\s+relevant\s+information\s+found)\b/iu',
			$content
		);
	}

	/**
	 * Enrich an edit-mode search query with disambiguating context from prior chat turns
	 * when the edit instruction references prior conversation ("this info", "about her", etc.)
	 * or when the search query only contains the bare target title that was just discussed.
	 *
	 * @param string $searchQuery
	 * @param string $instruction
	 * @param array<int,array{role?:string,content?:string}> $conversationHistory
	 * @return string
	 */
	public static function disambiguateEditSearchQuery(
		string $searchQuery,
		string $instruction,
		array $conversationHistory
	): string {
		if ( !$conversationHistory ) {
			return $searchQuery;
		}
		$contextNouns = 'info|information|data|details?|list|table|response|answer'
			. '|content|facts?|summary|person|topic|conversation|chat';
		$refsHistory = (bool)preg_match(
			'/\b(?:he|him|his|she|her|hers|they|them|their)\b'
			. '|\b(?:with|from|using|based\s+on)\s+(?:this|that|these|the\s+above)\b'
			. '|\b(?:this|that|these|the\s+above|previous)\s+(?:' . $contextNouns . ')\b/iu',
			$instruction
		);
		if ( !$refsHistory ) {
			return $searchQuery;
		}
		$subjects = self::extractHistorySubjects( $conversationHistory );
		if ( !$subjects ) {
			return $searchQuery;
		}
		$lowerQ = mb_strtolower( $searchQuery, 'UTF-8' );
		$extras = [];
		foreach ( array_slice( $subjects, 0, 3 ) as $subj ) {
			if ( mb_strpos( $lowerQ, mb_strtolower( $subj, 'UTF-8' ), 0, 'UTF-8' ) === false ) {
				$extras[] = $subj;
			}
		}
		if ( !$extras ) {
			return $searchQuery;
		}
		$combined = trim( $searchQuery . ' ' . implode( ' ', $extras ) );
		if ( mb_strlen( $combined, 'UTF-8' ) > 200 ) {
			$combined = trim( mb_substr( $combined, 0, 200, 'UTF-8' ) );
		}
		return $combined;
	}

	/**
	 * Execute a web search for the given query, optional target page title, and optional chat history.
	 *
	 * @param string $userQuery
	 * @param string $targetTitle
	 * @param array<int,array{role?:string,content?:string}> $conversationHistory
	 * @return array{
	 *   content:string,
	 *   sources:array<int,array{title:string,href:string,source:string}>,
	 *   records:array<int,array{title:string,href:string,content:string}>,
	 *   num_results:int,
	 *   steps:array<int,array{source:string,strategy:string,query:string,results:int}>
	 * }
	 */
	public function query(
		string $userQuery,
		string $targetTitle = '',
		array $conversationHistory = []
	): array {
		$effectiveQuery = $conversationHistory
			? self::resolveFollowUpQuery( $userQuery, $conversationHistory )
			: $userQuery;
		$searchQuery = self::extractSearchQuery( $effectiveQuery, $targetTitle );
		if ( $searchQuery === '' ) {
			return $this->emptyResult();
		}

		$steps = [];
		$records = [];

		// Tier 1: Provider-native search grounding when API key is configured
		if ( $this->apiKey !== '' ) {
			if ( $this->provider === 'gemini' ) {
				$records = $this->queryGeminiGrounding( $searchQuery, $effectiveQuery );
				$steps[] = [
					'source' => 'web',
					'strategy' => 'gemini-google-search',
					'query' => $searchQuery,
					'results' => count( $records ),
				];
			} elseif ( $this->provider === 'openai' ) {
				$records = $this->queryOpenAIWebSearch( $searchQuery );
				$steps[] = [
					'source' => 'web',
					'strategy' => 'openai-web-search',
					'query' => $searchQuery,
					'results' => count( $records ),
				];
			} elseif ( $this->provider === 'anthropic' ) {
				$records = $this->queryAnthropicWebSearch( $searchQuery );
				$steps[] = [
					'source' => 'web',
					'strategy' => 'anthropic-web-search',
					'query' => $searchQuery,
					'results' => count( $records ),
				];
			}
		}

		// Tier 2A: Custom / SearXNG JSON search endpoint if configured
		if ( !$records && $this->searchEndpoint !== '' ) {
			$records = $this->queryCustomEndpoint( $searchQuery );
			$steps[] = [
				'source' => 'web',
				'strategy' => 'custom-endpoint',
				'query' => $searchQuery,
				'results' => count( $records ),
			];
		}

		// Tier 2B: DuckDuckGo HTML search
		if ( !$records ) {
			$records = $this->queryDuckDuckGoHtml( $searchQuery );
			$steps[] = [
				'source' => 'web',
				'strategy' => 'duckduckgo-html',
				'query' => $searchQuery,
				'results' => count( $records ),
			];
		}

		// Tier 2C: DuckDuckGo Instant Answer JSON API
		if ( !$records ) {
			$records = $this->queryDuckDuckGoInstantAnswer( $searchQuery );
			$steps[] = [
				'source' => 'web',
				'strategy' => 'duckduckgo-instant-answer',
				'query' => $searchQuery,
				'results' => count( $records ),
			];
		}

		// Tier 2D: Wikipedia Action API fallback
		if ( !$records ) {
			$records = $this->queryWikipediaFallback( $searchQuery );
			$steps[] = [
				'source' => 'web',
				'strategy' => 'wikipedia-fallback',
				'query' => $searchQuery,
				'results' => count( $records ),
			];
		}

		return $this->formatOutput( $records, $steps );
	}

	/**
	 * Query Gemini generateContent with the native google_search grounding tool.
	 *
	 * @param string $searchQuery
	 * @param string $userQuery
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	protected function queryGeminiGrounding( string $searchQuery, string $userQuery ): array {
		$model = $this->model !== '' ? $this->model : 'gemini-2.5-flash';
		$base = rtrim( $this->apiEndpoint ?: 'https://generativelanguage.googleapis.com/v1beta', '/' );
		if ( strpos( $base, 'http://' ) === 0 ) {
			$base = 'https://' . substr( $base, 7 );
		} elseif ( strpos( $base, 'https://' ) !== 0 ) {
			$base = 'https://' . $base;
		}
		$base = preg_replace( '#/v1$#', '/v1beta', $base );

		$prompt = "Search the web for factual, up-to-date information about: {$searchQuery}\n"
			. ( $userQuery !== '' && $userQuery !== $searchQuery ? "Context of request: {$userQuery}\n" : '' )
			. "Provide a concise, factual summary including specific names, numbers, dates, and details.";

		$payload = [
			'contents' => [
				[
					'parts' => [
						[ 'text' => $prompt ],
					],
				],
			],
			'tools' => [
				[ 'google_search' => (object)[] ],
			],
			'generationConfig' => [
				'maxOutputTokens' => 2048,
			],
		];

		$modelsToTry = array_values( array_unique( [
			$model,
			'gemini-2.5-flash',
			'gemini-2.5-flash-lite',
			'gemini-3.5-flash-lite',
			'gemini-flash-lite-latest',
		] ) );

		$records = [];
		foreach ( $modelsToTry as $tryModel ) {
			$url = $base . '/models/' . rawurlencode( $tryModel )
				. ':generateContent?key=' . urlencode( $this->apiKey );
			$resp = $this->httpPostJson( $url, $payload );
			if ( $resp === null ) {
				continue;
			}
			$records = $this->parseGeminiGroundingResponse( $resp );
			if ( $records ) {
				break;
			}
		}
		if ( !$records ) {
			return [];
		}

		$redirectMap = $this->resolveGroundingRedirects( array_column( $records, 'href' ) );
		foreach ( $records as &$rec ) {
			$href = $rec['href'];
			if ( isset( $redirectMap[$href] ) && self::isSafeExternalUrl( $redirectMap[$href] ) ) {
				$rec['href'] = $redirectMap[$href];
			}
		}
		unset( $rec );

		return $records;
	}

	/**
	 * Parse a Gemini generateContent response containing groundingMetadata.
	 *
	 * @param array $data Decoded JSON response
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	public function parseGeminiGroundingResponse( array $data ): array {
		$candidate = $data['candidates'][0] ?? null;
		if ( !is_array( $candidate ) ) {
			return [];
		}

		$textParts = [];
		foreach ( (array)( $candidate['content']['parts'] ?? [] ) as $part ) {
			if ( !is_array( $part ) || !empty( $part['thought'] ) ) {
				continue;
			}
			if ( isset( $part['text'] ) && is_string( $part['text'] ) && trim( $part['text'] ) !== '' ) {
				$textParts[] = trim( $part['text'] );
			}
		}
		$summaryText = self::cleanSnippet( implode( "\n", $textParts ) );

		$chunks = (array)( $candidate['groundingMetadata']['groundingChunks'] ?? [] );
		$records = [];
		$seen = [];

		foreach ( $chunks as $chunk ) {
			$web = $chunk['web'] ?? null;
			if ( !is_array( $web ) ) {
				continue;
			}
			$uri = trim( (string)( $web['uri'] ?? '' ) );
			$title = self::cleanTitle( (string)( $web['title'] ?? '' ) );
			if ( $uri === '' || !self::isSafeExternalUrl( $uri ) ) {
				continue;
			}
			if ( isset( $seen[$uri] ) ) {
				continue;
			}
			$seen[$uri] = true;
			if ( $title === '' ) {
				$title = parse_url( $uri, PHP_URL_HOST ) ?: 'Web Source';
			}

			$records[] = [
				'title' => $title,
				'href' => $uri,
				'content' => count( $records ) === 0 && $summaryText !== ''
					? $summaryText
					: "Cited web source for: {$title}",
			];
			if ( count( $records ) >= $this->maxResults ) {
				break;
			}
		}

		return $records;
	}

	/**
	 * Query OpenAI /v1/responses endpoint with web_search_preview tool.
	 *
	 * @param string $searchQuery
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	protected function queryOpenAIWebSearch( string $searchQuery ): array {
		$model = $this->model !== '' ? $this->model : 'gpt-4o-mini';
		$url = 'https://api.openai.com/v1/responses';
		$payload = [
			'model' => $model,
			'tools' => [
				[ 'type' => 'web_search_preview' ],
			],
			'input' => "Search the web for factual, up-to-date information about: {$searchQuery}",
		];

		$resp = $this->httpPostJson( $url, $payload, [
			'Authorization: Bearer ' . $this->apiKey,
		] );
		if ( $resp === null ) {
			return [];
		}

		return $this->parseOpenAIResponsesPayload( $resp );
	}

	/**
	 * Parse an OpenAI Responses API payload containing url_citation annotations.
	 *
	 * @param array $data
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	public function parseOpenAIResponsesPayload( array $data ): array {
		$textParts = [];
		$annotations = [];

		foreach ( (array)( $data['output'] ?? [] ) as $item ) {
			if ( !is_array( $item ) ) {
				continue;
			}
			foreach ( (array)( $item['content'] ?? [] ) as $block ) {
				if ( !is_array( $block ) ) {
					continue;
				}
				if ( isset( $block['text'] ) && is_string( $block['text'] ) && trim( $block['text'] ) !== '' ) {
					$textParts[] = trim( $block['text'] );
				}
				foreach ( (array)( $block['annotations'] ?? [] ) as $ann ) {
					if ( is_array( $ann ) && ( $ann['type'] ?? '' ) === 'url_citation' ) {
						$annotations[] = $ann;
					}
				}
			}
		}

		$summaryText = self::cleanSnippet( implode( "\n", $textParts ) );
		$records = [];
		$seen = [];

		foreach ( $annotations as $ann ) {
			$url = trim( (string)( $ann['url'] ?? '' ) );
			$title = self::cleanTitle( (string)( $ann['title'] ?? '' ) );
			if ( $url === '' || isset( $seen[$url] ) || !self::isSafeExternalUrl( $url ) ) {
				continue;
			}
			$seen[$url] = true;
			if ( $title === '' ) {
				$title = parse_url( $url, PHP_URL_HOST ) ?: 'Web Source';
			}
			$records[] = [
				'title' => $title,
				'href' => $url,
				'content' => count( $records ) === 0 && $summaryText !== ''
					? $summaryText
					: "Cited web source: {$title}",
			];
			if ( count( $records ) >= $this->maxResults ) {
				break;
			}
		}

		return $records;
	}

	/**
	 * Query Anthropic /v1/messages endpoint with web_search_20250305 tool.
	 *
	 * @param string $searchQuery
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	protected function queryAnthropicWebSearch( string $searchQuery ): array {
		$model = $this->model !== '' ? $this->model : 'claude-haiku-4-5-20251001';
		$url = 'https://api.anthropic.com/v1/messages';
		$payload = [
			'model' => $model,
			'max_tokens' => 2048,
			'tools' => [
				[
					'type' => 'web_search_20250305',
					'name' => 'web_search',
					'max_uses' => 2,
				],
			],
			'messages' => [
				[
					'role' => 'user',
					'content' => "Search the web for factual, up-to-date information about: {$searchQuery}",
				],
			],
		];

		$resp = $this->httpPostJson( $url, $payload, [
			'x-api-key: ' . $this->apiKey,
			'anthropic-version: 2023-06-01',
		] );
		if ( $resp === null ) {
			return [];
		}

		return $this->parseAnthropicWebSearchPayload( $resp );
	}

	/**
	 * Parse an Anthropic Messages API payload containing web_search_tool_result blocks.
	 *
	 * @param array $data
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	public function parseAnthropicWebSearchPayload( array $data ): array {
		$textParts = [];
		$rawResults = [];

		foreach ( (array)( $data['content'] ?? [] ) as $block ) {
			if ( !is_array( $block ) ) {
				continue;
			}
			$type = $block['type'] ?? '';
			if ( $type === 'text' && isset( $block['text'] ) && is_string( $block['text'] ) ) {
				$textParts[] = trim( $block['text'] );
				foreach ( (array)( $block['citations'] ?? [] ) as $cite ) {
					if ( is_array( $cite ) && ( $cite['type'] ?? '' ) === 'web_search_result_location' ) {
						$rawResults[] = $cite;
					}
				}
			} elseif ( $type === 'web_search_tool_result' ) {
				foreach ( (array)( $block['content'] ?? [] ) as $res ) {
					if ( is_array( $res ) && ( $res['type'] ?? '' ) === 'web_search_result' ) {
						$rawResults[] = $res;
					}
				}
			}
		}

		$summaryText = self::cleanSnippet( implode( "\n", $textParts ) );
		$records = [];
		$seen = [];

		foreach ( $rawResults as $res ) {
			$url = trim( (string)( $res['url'] ?? '' ) );
			$title = self::cleanTitle( (string)( $res['title'] ?? '' ) );
			if ( $url === '' || isset( $seen[$url] ) || !self::isSafeExternalUrl( $url ) ) {
				continue;
			}
			$seen[$url] = true;
			if ( $title === '' ) {
				$title = parse_url( $url, PHP_URL_HOST ) ?: 'Web Source';
			}
			$records[] = [
				'title' => $title,
				'href' => $url,
				'content' => count( $records ) === 0 && $summaryText !== ''
					? $summaryText
					: "Cited web source: {$title}",
			];
			if ( count( $records ) >= $this->maxResults ) {
				break;
			}
		}

		return $records;
	}

	/**
	 * Query a custom/SearXNG JSON search endpoint configured via $wgWandaWebSearchEndpoint.
	 *
	 * @param string $searchQuery
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	protected function queryCustomEndpoint( string $searchQuery ): array {
		$sep = strpos( $this->searchEndpoint, '?' ) === false ? '?' : '&';
		$url = $this->searchEndpoint . $sep . http_build_query( [
			'q' => $searchQuery,
			'format' => 'json',
		] );
		$raw = $this->httpGet( $url, [ 'Accept: application/json' ], false );
		if ( $raw === null ) {
			return [];
		}
		$data = json_decode( $raw, true );
		if ( !is_array( $data ) ) {
			return [];
		}
		return $this->parseCustomSearchJson( $data );
	}

	/**
	 * Parse a SearXNG or generic JSON search payload.
	 *
	 * @param array $data
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	public function parseCustomSearchJson( array $data ): array {
		$items = $data['results'] ?? $data['items'] ?? $data['web']['results'] ?? [];
		if ( !is_array( $items ) ) {
			return [];
		}
		$records = [];
		$seen = [];
		foreach ( $items as $item ) {
			if ( !is_array( $item ) ) {
				continue;
			}
			$url = trim( (string)( $item['url'] ?? $item['link'] ?? $item['href'] ?? '' ) );
			$title = self::cleanTitle( (string)( $item['title'] ?? '' ) );
			$snippet = self::cleanSnippet(
				(string)( $item['content'] ?? $item['snippet'] ?? $item['description'] ?? '' )
			);
			if ( $url === '' || $title === '' || isset( $seen[$url] ) || !self::isSafeExternalUrl( $url ) ) {
				continue;
			}
			$seen[$url] = true;
			$records[] = [
				'title' => $title,
				'href' => $url,
				'content' => $snippet !== '' ? $snippet : $title,
			];
			if ( count( $records ) >= $this->maxResults ) {
				break;
			}
		}
		return $records;
	}

	/**
	 * Query DuckDuckGo's HTML search endpoint.
	 *
	 * @param string $searchQuery
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	protected function queryDuckDuckGoHtml( string $searchQuery ): array {
		$url = 'https://html.duckduckgo.com/html/?' . http_build_query( [ 'q' => $searchQuery ] );
		$html = $this->httpGet( $url, [
			'Accept: text/html,application/xhtml+xml',
			'Accept-Language: en-US,en;q=0.9',
		] );
		if ( $html === null || trim( $html ) === '' ) {
			return [];
		}
		return $this->parseDuckDuckGoHtml( $html );
	}

	/**
	 * Parse DuckDuckGo HTML search results into structured records.
	 *
	 * @param string $html
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	public function parseDuckDuckGoHtml( string $html ): array {
		if ( trim( $html ) === '' ) {
			return [];
		}
		$prevLibxml = libxml_use_internal_errors( true );
		$dom = new DOMDocument();
		$loaded = $dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $prevLibxml );
		if ( !$loaded ) {
			return [];
		}

		$xpath = new DOMXPath( $dom );
		$nodes = $xpath->query( '//div[contains(@class, "result") and not(contains(@class, "result--ad"))]' );
		if ( !$nodes || $nodes->length === 0 ) {
			return [];
		}

		$records = [];
		$seen = [];

		foreach ( $nodes as $node ) {
			$titleNode = $xpath->query( './/a[contains(@class, "result__a")]', $node )->item( 0 );
			$snippetNode = $xpath->query( './/*[contains(@class, "result__snippet")]', $node )->item( 0 );
			if ( !$titleNode ) {
				continue;
			}

			$rawHref = trim( $titleNode->getAttribute( 'href' ) );
			if ( strpos( $rawHref, 'y.js' ) !== false ) {
				continue;
			}
			$href = self::unwrapDuckDuckGoUrl( $rawHref );
			if ( $href === '' || isset( $seen[$href] ) || !self::isSafeExternalUrl( $href ) ) {
				continue;
			}

			$title = self::cleanTitle( $titleNode->textContent );
			$snippet = $snippetNode ? self::cleanSnippet( $snippetNode->textContent ) : '';
			if ( $title === '' ) {
				continue;
			}

			$seen[$href] = true;
			$records[] = [
				'title' => $title,
				'href' => $href,
				'content' => $snippet !== '' ? $snippet : $title,
			];
			if ( count( $records ) >= $this->maxResults ) {
				break;
			}
		}

		return $records;
	}

	/**
	 * Unwrap a DuckDuckGo redirect URL (?uddg=...) to its clean target URL.
	 *
	 * @param string $href
	 * @return string
	 */
	public static function unwrapDuckDuckGoUrl( string $href ): string {
		$href = trim( $href );
		if ( $href === '' ) {
			return '';
		}
		if ( strpos( $href, '//' ) === 0 ) {
			$href = 'https:' . $href;
		}
		$queryStr = parse_url( $href, PHP_URL_QUERY );
		if ( is_string( $queryStr ) && $queryStr !== '' ) {
			parse_str( $queryStr, $qParams );
			if ( !empty( $qParams['uddg'] ) && is_string( $qParams['uddg'] ) ) {
				return trim( $qParams['uddg'] );
			}
		}
		return $href;
	}

	/**
	 * Query DuckDuckGo's official Instant Answer JSON API.
	 *
	 * @param string $searchQuery
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	protected function queryDuckDuckGoInstantAnswer( string $searchQuery ): array {
		$url = 'https://api.duckduckgo.com/?' . http_build_query( [
			'q' => $searchQuery,
			'format' => 'json',
			'no_html' => 1,
			'skip_disambig' => 1,
		] );
		$raw = $this->httpGet( $url, [ 'Accept: application/json' ] );
		if ( $raw === null ) {
			return [];
		}
		$data = json_decode( $raw, true );
		if ( !is_array( $data ) ) {
			return [];
		}
		return $this->parseDuckDuckGoInstantAnswer( $data );
	}

	/**
	 * Parse DuckDuckGo Instant Answer JSON payload into structured records.
	 *
	 * @param array $data
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	public function parseDuckDuckGoInstantAnswer( array $data ): array {
		$records = [];
		$seen = [];

		$abstractText = self::cleanSnippet( (string)( $data['AbstractText'] ?? '' ) );
		$abstractUrl = trim( (string)( $data['AbstractURL'] ?? '' ) );
		$heading = self::cleanTitle( (string)( $data['Heading'] ?? $data['AbstractSource'] ?? '' ) );

		if ( $abstractText !== '' && $abstractUrl !== '' && self::isSafeExternalUrl( $abstractUrl ) ) {
			$seen[$abstractUrl] = true;
			$records[] = [
				'title' => $heading !== '' ? $heading : 'Summary',
				'href' => $abstractUrl,
				'content' => $abstractText,
			];
		}

		foreach ( (array)( $data['Results'] ?? [] ) as $res ) {
			if ( count( $records ) >= $this->maxResults ) {
				break;
			}
			$url = trim( (string)( $res['FirstURL'] ?? '' ) );
			$text = self::cleanSnippet( (string)( $res['Text'] ?? '' ) );
			if ( $url === '' || $text === '' || isset( $seen[$url] ) || !self::isSafeExternalUrl( $url ) ) {
				continue;
			}
			$seen[$url] = true;
			$records[] = [
				'title' => self::cleanTitle( mb_substr( $text, 0, 80, 'UTF-8' ) ),
				'href' => $url,
				'content' => $text,
			];
		}

		foreach ( (array)( $data['RelatedTopics'] ?? [] ) as $topic ) {
			if ( count( $records ) >= $this->maxResults ) {
				break;
			}
			$items = isset( $topic['Topics'] ) && is_array( $topic['Topics'] )
				? $topic['Topics']
				: [ $topic ];
			foreach ( $items as $item ) {
				if ( count( $records ) >= $this->maxResults ) {
					break 2;
				}
				if ( !is_array( $item ) ) {
					continue;
				}
				$url = trim( (string)( $item['FirstURL'] ?? '' ) );
				$text = self::cleanSnippet( (string)( $item['Text'] ?? '' ) );
				if ( $url === '' || $text === '' || isset( $seen[$url] ) || !self::isSafeExternalUrl( $url ) ) {
					continue;
				}
				$seen[$url] = true;
				$titlePart = explode( ' - ', $text, 2 )[0];
				$records[] = [
					'title' => self::cleanTitle( mb_substr( $titlePart, 0, 80, 'UTF-8' ) ),
					'href' => $url,
					'content' => $text,
				];
			}
		}

		return $records;
	}

	/**
	 * Query English Wikipedia Action API as a reliable encyclopedic fallback.
	 *
	 * @param string $searchQuery
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	protected function queryWikipediaFallback( string $searchQuery ): array {
		$url = 'https://en.wikipedia.org/w/api.php?' . http_build_query( [
			'action' => 'query',
			'generator' => 'search',
			'gsrsearch' => $searchQuery,
			'gsrlimit' => $this->maxResults,
			'prop' => 'extracts|info',
			'exintro' => 1,
			'explaintext' => 1,
			'exchars' => self::MAX_SNIPPET_CHARS,
			'inprop' => 'url',
			'format' => 'json',
		] );
		$raw = $this->httpGet( $url, [ 'Accept: application/json' ] );
		if ( $raw === null ) {
			return [];
		}
		$data = json_decode( $raw, true );
		if ( !is_array( $data ) ) {
			return [];
		}
		return $this->parseWikipediaSearchJson( $data );
	}

	/**
	 * Parse a MediaWiki generator=search JSON response into structured web records.
	 *
	 * @param array $data
	 * @return array<int,array{title:string,href:string,content:string}>
	 */
	public function parseWikipediaSearchJson( array $data ): array {
		$pages = $data['query']['pages'] ?? [];
		if ( !is_array( $pages ) || !$pages ) {
			return [];
		}
		usort( $pages, static function ( $a, $b ): int {
			return ( $a['index'] ?? 999 ) <=> ( $b['index'] ?? 999 );
		} );

		$records = [];
		foreach ( $pages as $p ) {
			if ( !is_array( $p ) || !empty( $p['missing'] ) ) {
				continue;
			}
			$title = self::cleanTitle( (string)( $p['title'] ?? '' ) );
			$url = trim( (string)( $p['fullurl'] ?? $p['canonicalurl'] ?? '' ) );
			$extract = self::cleanSnippet( (string)( $p['extract'] ?? '' ) );
			if ( $title === '' || $url === '' || $extract === '' || !self::isSafeExternalUrl( $url ) ) {
				continue;
			}
			$records[] = [
				'title' => $title . ' (Wikipedia)',
				'href' => $url,
				'content' => $extract,
			];
			if ( count( $records ) >= $this->maxResults ) {
				break;
			}
		}

		return $records;
	}

	/**
	 * Extract the first Location redirect URL from raw HTTP response headers.
	 *
	 * @param string $rawHeaders
	 * @return string|null
	 */
	public static function extractLocationHeader( string $rawHeaders, string $baseUrl = '' ): ?string {
		if ( preg_match( '/^location:\s*(\S+)/im', $rawHeaders, $m ) ) {
			$loc = trim( $m[1] );
			$resolved = $baseUrl !== '' ? self::resolveRedirectUrl( $baseUrl, $loc ) : $loc;
			if ( $resolved !== null && self::isSafeExternalUrl( $resolved ) ) {
				return $resolved;
			}
		}
		return null;
	}

	/**
	 * Resolve an HTTP Location header (absolute, protocol-relative, or relative path) against $baseUrl.
	 *
	 * @param string $baseUrl
	 * @param string $location
	 * @return string|null
	 */
	public static function resolveRedirectUrl( string $baseUrl, string $location ): ?string {
		$location = trim( $location );
		if ( $location === '' ) {
			return null;
		}
		if ( preg_match( '~^https?://~i', $location ) ) {
			return $location;
		}
		$base = parse_url( $baseUrl );
		if ( !is_array( $base ) || empty( $base['scheme'] ) || empty( $base['host'] ) ) {
			return null;
		}
		$scheme = strtolower( (string)$base['scheme'] );
		if ( $scheme !== 'http' && $scheme !== 'https' ) {
			return null;
		}
		if ( strpos( $location, '//' ) === 0 ) {
			return $scheme . ':' . $location;
		}
		$origin = $scheme . '://' . $base['host']
			. ( isset( $base['port'] ) ? ':' . $base['port'] : '' );
		if ( $location[0] === '/' ) {
			return $origin . $location;
		}
		$basePath = isset( $base['path'] ) ? (string)$base['path'] : '/';
		$dir = preg_replace( '~/[^/]*$~', '/', $basePath );
		return $origin . $dir . $location;
	}

	/**
	 * Validate that a URL is an external http(s) URL safe for citation and free of SSRF targets.
	 *
	 * @param string $url
	 * @return bool
	 */
	public static function isSafeExternalUrl( string $url ): bool {
		$url = trim( $url );
		if ( $url === '' || $url[0] === '/' ) {
			return false;
		}
		if ( !WandaEditContext::isSafeHref( $url ) ) {
			return false;
		}
		$parts = parse_url( $url );
		if ( !is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$host = rtrim( strtolower( (string)( $parts['host'] ?? '' ) ), '.' );
		if (
			$host === ''
			|| $host === 'localhost'
			|| substr( $host, -6 ) === '.local'
			|| substr( $host, -10 ) === '.localhost'
			|| substr( $host, -9 ) === '.internal'
			|| preg_match( '/\.(?:nip\.io|sslip\.io|xip\.io|localtest\.me|lvh\.me|vcap\.me)$/', $host )
		) {
			return false;
		}
		$ip = trim( $host, '[]' );
		$isIpv6Literal = $host[0] === '[' && substr( $host, -1 ) === ']';
		if ( !$isIpv6Literal && strpos( $host, '.' ) === false ) {
			return false;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) !== false ) {
			return self::isPublicIp( $ip );
		}
		if ( preg_match( '/^(?:0[0-7]*|0x[0-9a-f]+|\d+)(?:\.(?:0[0-7]*|0x[0-9a-f]+|\d+)){1,3}$/i', $ip ) ) {
			// Reject ambiguous octal/hex/shortened IPv4 notations (e.g. 0177.0.0.1, 127.1)
			return false;
		}
		return true;
	}

	/**
	 * Verify an IP literal is globally routable (not private, loopback, link-local, or IPv4-mapped private).
	 *
	 * @param string $ip
	 * @return bool
	 */
	private static function isPublicIp( string $ip ): bool {
		if (
			filter_var(
				$ip,
				FILTER_VALIDATE_IP,
				FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
			) === false
		) {
			return false;
		}
		$packed = inet_pton( $ip );
		if (
			is_string( $packed )
			&& strlen( $packed ) === 16
			&& substr( $packed, 0, 12 ) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"
		) {
			$mappedIpv4 = inet_ntop( substr( $packed, 12, 4 ) );
			if (
				$mappedIpv4 === false
				|| filter_var(
					$mappedIpv4,
					FILTER_VALIDATE_IP,
					FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
				) === false
			) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Verify both syntactic URL safety and that DNS resolution does not point to a private/reserved IP.
	 *
	 * @param string $url
	 * @return bool
	 */
	protected function isSafeOutboundUrl( string $url ): bool {
		if ( !self::isSafeExternalUrl( $url ) ) {
			return false;
		}
		if ( $this->proxy !== '' ) {
			return true;
		}
		$host = rtrim( strtolower( (string)parse_url( $url, PHP_URL_HOST ) ), '.' );
		$ip = trim( $host, '[]' );
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) !== false ) {
			return self::isPublicIp( $ip );
		}
		$ipv4List = gethostbynamel( $host );
		if ( is_array( $ipv4List ) ) {
			foreach ( $ipv4List as $resolvedIp ) {
				if ( !self::isPublicIp( $resolvedIp ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Resolve Gemini grounding redirect URLs in parallel without following redirects.
	 *
	 * @param string[] $urls
	 * @return array<string,string> Map of original redirect URL => resolved Location URL
	 */
	protected function resolveGroundingRedirects( array $urls ): array {
		$toResolve = [];
		foreach ( $urls as $u ) {
			if ( strpos( $u, 'vertexaisearch.cloud.google.com/grounding-api-redirect/' ) !== false ) {
				$toResolve[$u] = $u;
			}
		}
		if ( !$toResolve || !function_exists( 'curl_multi_init' ) ) {
			return [];
		}

		$mh = curl_multi_init();
		$handles = [];
		foreach ( $toResolve as $u ) {
			$ch = curl_init( $u );
			$opts = [
				CURLOPT_HEADER => true,
				CURLOPT_NOBODY => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT => 2,
				CURLOPT_CONNECTTIMEOUT => 2,
				CURLOPT_USERAGENT => self::USER_AGENT,
			];
			if ( defined( 'CURLPROTO_HTTP' ) && defined( 'CURLPROTO_HTTPS' ) ) {
				$opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
			}
			curl_setopt_array( $ch, $opts );
			if ( $this->proxy !== '' ) {
				curl_setopt( $ch, CURLOPT_PROXY, $this->proxy );
			}
			curl_multi_add_handle( $mh, $ch );
			$handles[$u] = $ch;
		}

		$running = null;
		do {
			curl_multi_exec( $mh, $running );
			if ( $running > 0 ) {
				curl_multi_select( $mh, 0.2 );
			}
		} while ( $running > 0 );

		$resolved = [];
		foreach ( $handles as $origUrl => $ch ) {
			$rawHeaders = (string)curl_multi_getcontent( $ch );
			$loc = self::extractLocationHeader( $rawHeaders, $origUrl );
			if ( $loc !== null && $this->isSafeOutboundUrl( $loc ) ) {
				$resolved[$origUrl] = $loc;
			}
			curl_multi_remove_handle( $mh, $ch );
		}
		unset( $handles );
		curl_multi_close( $mh );

		return $resolved;
	}

	/**
	 * Format records and steps into the standard handler response structure.
	 *
	 * @param array<int,array{title:string,href:string,content:string}> $records
	 * @param array $steps
	 * @return array
	 */
	private function formatOutput( array $records, array $steps ): array {
		if ( !$records ) {
			$empty = $this->emptyResult();
			$empty['steps'] = $steps;
			return $empty;
		}

		$blocks = [];
		$sources = [];
		foreach ( $records as $rec ) {
			$title = $rec['title'];
			$href = $rec['href'];
			$content = $rec['content'];
			$blocks[] = "### {$title}\nURL: {$href}\n{$content}";
			$sources[] = [
				'title' => $title,
				'href' => $href,
				'source' => 'web',
			];
		}

		return [
			'content' => implode( "\n\n", $blocks ),
			'sources' => $sources,
			'records' => $records,
			'num_results' => count( $records ),
			'steps' => $steps,
		];
	}

	/**
	 * @return array
	 */
	private function emptyResult(): array {
		return [
			'content' => '',
			'sources' => [],
			'records' => [],
			'num_results' => 0,
			'steps' => [],
		];
	}

	/**
	 * Sanitize a web result title for safe use in prompts and <ref> links.
	 *
	 * @param string $title
	 * @return string
	 */
	private static function cleanTitle( string $title ): string {
		$title = html_entity_decode( strip_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$title = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $title );
		$title = str_replace( [ '[', ']' ], [ '(', ')' ], $title );
		$title = trim( (string)preg_replace( '/\s+/u', ' ', $title ) );
		if ( mb_strlen( $title, 'UTF-8' ) > 160 ) {
			$title = trim( mb_substr( $title, 0, 160, 'UTF-8' ) );
		}
		return $title;
	}

	/**
	 * Sanitize and bound a web result snippet.
	 *
	 * @param string $snippet
	 * @return string
	 */
	private static function cleanSnippet( string $snippet ): string {
		$snippet = html_entity_decode( $snippet, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$snippet = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $snippet );
		$snippet = trim( (string)preg_replace( '/[ \t]+/u', ' ', $snippet ) );
		if ( mb_strlen( $snippet, 'UTF-8' ) > self::MAX_SNIPPET_CHARS ) {
			$snippet = trim( mb_substr( $snippet, 0, self::MAX_SNIPPET_CHARS, 'UTF-8' ) ) . '...';
		}
		return $snippet;
	}

	/**
	 * Perform a bounded HTTP GET request.
	 *
	 * @param string $url
	 * @param string[] $headers
	 * @return string|null
	 */
	protected function httpGet( string $url, array $headers = [], bool $enforcePublicDns = true ): ?string {
		$currentUrl = $url;
		for ( $hop = 0; $hop < 3; $hop++ ) {
			if ( ( $enforcePublicDns || $hop > 0 ) && !$this->isSafeOutboundUrl( $currentUrl ) ) {
				return null;
			}
			$ch = curl_init( $currentUrl );
			if ( $ch === false ) {
				return null;
			}
			$body = '';
			$redirectLocation = null;
			$opts = [
				CURLOPT_RETURNTRANSFER => false,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_TIMEOUT => $this->timeout,
				CURLOPT_CONNECTTIMEOUT => min( 5, $this->timeout ),
				CURLOPT_USERAGENT => self::USER_AGENT,
				CURLOPT_HTTPHEADER => $headers,
				CURLOPT_HEADERFUNCTION => static function ( $ch, string $headerLine ) use ( &$redirectLocation ): int {
					if ( stripos( $headerLine, 'location:' ) === 0 ) {
						$redirectLocation = trim( substr( $headerLine, 9 ) );
					}
					return strlen( $headerLine );
				},
				CURLOPT_WRITEFUNCTION => static function ( $ch, string $chunk ) use ( &$body ): int {
					if ( strlen( $body ) + strlen( $chunk ) > self::MAX_RESPONSE_BYTES ) {
						return 0;
					}
					$body .= $chunk;
					return strlen( $chunk );
				},
			];
			if ( defined( 'CURLPROTO_HTTP' ) && defined( 'CURLPROTO_HTTPS' ) ) {
				$opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
			}
			$host = (string)parse_url( $currentUrl, PHP_URL_HOST );
			if ( $this->proxy === '' && defined( 'CURL_IPRESOLVE_V4' ) && ( $host === '' || $host[0] !== '[' ) ) {
				$opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
			}
			curl_setopt_array( $ch, $opts );
			if ( $this->proxy !== '' ) {
				curl_setopt( $ch, CURLOPT_PROXY, $this->proxy );
			}
			$ok = curl_exec( $ch );
			$httpCode = (int)curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			unset( $ch );

			if ( in_array( $httpCode, [ 301, 302, 303, 307, 308 ], true ) ) {
				if ( $redirectLocation !== null ) {
					$nextUrl = self::resolveRedirectUrl( $currentUrl, $redirectLocation );
					if ( $nextUrl !== null && $this->isSafeOutboundUrl( $nextUrl ) ) {
						$currentUrl = $nextUrl;
						continue;
					}
				}
				return null;
			}
			if ( $ok === false && $body === '' ) {
				return null;
			}
			if ( $httpCode !== 200 ) {
				return null;
			}
			return $body;
		}
		return null;
	}

	/**
	 * Perform a bounded HTTP POST JSON request and return the decoded response array.
	 *
	 * @param string $url
	 * @param array $payload
	 * @param string[] $extraHeaders
	 * @return array|null
	 */
	protected function httpPostJson( string $url, array $payload, array $extraHeaders = [] ): ?array {
		$ch = curl_init( $url );
		if ( $ch === false ) {
			return null;
		}
		$headers = array_merge( [ 'Content-Type: application/json' ], $extraHeaders );
		$body = '';
		$opts = [
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => json_encode( $payload ),
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT => $this->timeout,
			CURLOPT_CONNECTTIMEOUT => min( 5, $this->timeout ),
			CURLOPT_USERAGENT => self::USER_AGENT,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_WRITEFUNCTION => static function ( $ch, string $chunk ) use ( &$body ): int {
				if ( strlen( $body ) + strlen( $chunk ) > self::MAX_RESPONSE_BYTES ) {
					return 0;
				}
				$body .= $chunk;
				return strlen( $chunk );
			},
		];
		if ( defined( 'CURLPROTO_HTTP' ) && defined( 'CURLPROTO_HTTPS' ) ) {
			$opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
		}
		curl_setopt_array( $ch, $opts );
		if ( $this->proxy !== '' ) {
			curl_setopt( $ch, CURLOPT_PROXY, $this->proxy );
		}
		$ok = curl_exec( $ch );
		$httpCode = (int)curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		unset( $ch );

		if ( ( $ok === false && $body === '' ) || $httpCode < 200 || $httpCode >= 300 ) {
			return null;
		}
		$decoded = json_decode( $body, true );
		return is_array( $decoded ) ? $decoded : null;
	}
}
