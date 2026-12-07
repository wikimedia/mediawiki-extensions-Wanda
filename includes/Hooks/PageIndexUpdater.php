<?php

namespace MediaWiki\Extension\Wanda\Hooks;

use ApprovedRevs;
use Content;
use ExtensionRegistry;
use MediaWiki\Extension\Wanda\EmbeddingGenerator;
use MediaWiki\Extension\Wanda\WandaIndexPageJob;
use MediaWiki\Extension\Wanda\WandaSemanticDiscovery;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use UploadBase;
use WikiPage;

class PageIndexUpdater {
	/** @var string */
	private static $searchHost;
	/** @var string */
	private static $indexName;
	/** @var string */
	private static $llmModel;
	/** @var string */
	private static $llmEmbeddingModel;
	/** @var string */
	private static $llmProvider;
	/** @var string */
	private static $llmApiKey;
	/** @var string */
	private static $wgproxy;
	/** @var string */
	private static $llmApiEndpoint;
	/** @var int */
	private static $timeout;

	/**
	 * Initializes LLM and search engine settings from MediaWiki config.
	 */
	public static function initialize() {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		self::$searchHost = $config->get( 'WandaSearchEngineUrl' ) ?? "http://localhost:9200";

		self::$llmProvider = strtolower( $config->get( 'WandaLLMProvider' ) ?? 'ollama' );
		self::$llmModel = $config->get( 'WandaLLMModel' ) ?? 'gemma:2b';
		self::$llmEmbeddingModel = $config->get( 'WandaLLMEmbeddingModel' ) ?? self::$llmModel;
		self::$llmApiKey = $config->get( 'WandaLLMApiKey' ) ?? '';
		self::$wgproxy = $config->get( 'HTTPProxy' ) ?? "";
		self::$llmApiEndpoint = $config->get( 'WandaLLMApiEndpoint' ) ?? 'http://ollama:11434/api/';
		self::$timeout = $config->get( 'WandaLLMTimeout' ) ?? 30;

		self::$indexName = self::detectOrCreateSearchEngineIndex();

		if ( !self::$indexName ) {
			wfDebugLog( 'Wanda', "No valid search engine index found. Skipping indexing." );
		}
	}

	/**
	 * @param string $url
	 * @return \CurlHandle|resource
	 */
	private static function initRequest( string $url ) {
		$ch = curl_init( $url );
		WandaSemanticDiscovery::applySearchEngineAuth( $ch, MediaWikiServices::getInstance()->getMainConfig() );
		return $ch;
	}

	/**
	 * Detects or creates a search engine index dynamically.
	 */
	private static function detectOrCreateSearchEngineIndex() {
		$configured = WandaSemanticDiscovery::getConfiguredIndex(
			MediaWikiServices::getInstance()->getMainConfig()
		);
		if ( $configured !== null ) {
			return self::ensureSearchEngineIndex( $configured );
		}

		$ch = self::initRequest( self::$searchHost . "/_cat/indices?v&format=json" );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		$response = curl_exec( $ch );

		$indices = json_decode( (string)$response, true );
		if ( !self::requestSucceeded( $ch ) || !is_array( $indices ) ) {
			$code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			wfDebugLog( 'Wanda', "Failed to retrieve search engine indices: HTTP $code" );
			return null;
		}

		// Filter indices related to Wanda content
		$validIndices = array_filter( $indices, static function ( $index ) {
			return strpos( $index['index'], 'mediawiki_content_' ) === 0;
		} );

		// Sort by index creation order and return the most recent one
		usort( $validIndices, static function ( $a, $b ) {
			return strcmp( $b['index'], $a['index'] );
		} );

		$selectedIndex = $validIndices[0]['index'] ?? null;

		if ( !$selectedIndex ) {
			wfDebugLog( 'Wanda', "No valid search engine index found. Creating a new one." );
			return self::createSearchEngineIndex( "mediawiki_content_" . time() );
		}

		self::verifyIndexMapping( $selectedIndex );
		return $selectedIndex ?: null;
	}

	/**
	 * Returns the named index, creating it first if it does not exist.
	 */
	private static function ensureSearchEngineIndex( string $indexName ): ?string {
		$ch = self::initRequest( self::$searchHost . "/" . rawurlencode( $indexName ) );
		curl_setopt( $ch, CURLOPT_NOBODY, true );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_exec( $ch );
		$code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );

		if ( $code === 200 ) {
			return $indexName;
		}
		if ( $code === 404 ) {
			return self::createSearchEngineIndex( $indexName );
		}

		wfDebugLog( 'Wanda', "Could not check search engine index $indexName: HTTP $code" );
		return null;
	}

	/**
	 * Creates a search engine index with the Wanda mapping.
	 */
	private static function createSearchEngineIndex( string $newIndex ): ?string {
		wfDebugLog( 'Wanda', "Creating index with provider: " . self::$llmProvider );

		$dimensions = EmbeddingGenerator::getDimensions( self::$llmProvider );
		wfDebugLog( 'Wanda', "Using embedding dimensions: $dimensions for provider: " . self::$llmProvider );

		$mapping = [
			"mappings" => [
				"properties" => [
					"title" => [ "type" => "text" ],
					"content" => [ "type" => "text" ],
					"content_hash" => [ "type" => "keyword", "index" => false ],
					"content_chunks" => [ "type" => "text" ],
					"content_vectors" => [
						"type" => "nested",
						"properties" => [
							"vector" => [
								"type" => "dense_vector",
								"dims" => $dimensions,
								"index" => true,
								"similarity" => "cosine"
							],
							"chunk_index" => [ "type" => "integer" ]
						]
					]
				]
			]
		];

		$ch = self::initRequest( self::$searchHost . "/" . rawurlencode( $newIndex ) );
		curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, "PUT" );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, json_encode( $mapping ) );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_HTTPHEADER, [ "Content-Type: application/json" ] );

		$response = curl_exec( $ch );

		// Another job may have created the index in the meantime.
		if ( !self::requestSucceeded( $ch ) &&
			strpos( (string)$response, 'resource_already_exists_exception' ) === false
		) {
			wfDebugLog( 'Wanda', "Failed to create search engine index $newIndex. Response: $response" );
			return null;
		}

		wfDebugLog(
			'Wanda',
			"Created new search engine index: $newIndex with embedding dimensions: $dimensions. Response: $response"
		);
		return $newIndex;
	}

	/**
	 * Verifies and updates the index mapping if needed.
	 */
	private static function verifyIndexMapping( $indexName ) {
		$ch = self::initRequest( self::$searchHost . "/$indexName/_mapping" );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		$response = curl_exec( $ch );

		$mapping = json_decode( $response, true );
	}

	/**
	 * Updates or adds a wiki page's content to the search engine.
	 *
	 * @param Title $title
	 * @param WikiPage $wikiPage
	 * @return bool False if the update should be retried
	 */
	public static function updateIndex( Title $title, WikiPage $wikiPage ): bool {
		self::initialize();
		if ( !self::$indexName ) {
			wfDebugLog( 'Wanda', "Skipping indexing due to missing index." );
			return false;
		}

		$content = self::resolveIndexableContent( $title, $wikiPage );
		if ( !$content ) {
			wfDebugLog( 'Wanda', "No indexable content, removing from index: " . $title->getPrefixedText() );
			return self::deleteDocument( $title );
		}

		$text = $content->getTextForSearchIndex( $content );
		$pdfText = self::extractTextFromPDF( $title );
		$fullText = trim( $text . "\n" . $pdfText );

		// Hash the page content together with the provider and embedding model.
		// If an identical fingerprint is already indexed, the stored vector is
		// mathematically identical to the vector we would generate now: we can
		// safely skip both the expensive embedding API call and the ES update.
		$contentHash = sha1( self::$llmProvider . "\0" . self::$llmEmbeddingModel . "\0" . $fullText );
		$docId = $title->getPrefixedText();
		if ( self::fetchIndexedHash( $docId ) === $contentHash ) {
			wfDebugLog( 'Wanda', "Skipping unchanged page in index: " . $docId );
			return true;
		}

		// Chunk the text semantically
		$chunks = EmbeddingGenerator::chunkText( $fullText, 5000 );
		$logMsg = "[WANDA INDEXING] Split " . $title->getPrefixedText() . " into " . count( $chunks ) . " chunks";
		wfDebugLog( 'Wanda', $logMsg );

		// Generate embeddings for each chunk
		$embeddings = EmbeddingGenerator::generateBatch(
			$chunks,
			self::$llmProvider,
			self::$llmApiKey,
			self::$llmApiEndpoint,
			self::$llmEmbeddingModel,
			self::$timeout,
			self::$wgproxy
		);

		$document = [
			"title" => $title->getPrefixedText(),
			"content" => $fullText,
			"content_chunks" => $chunks
		];

		// The hash marks the vectors as current, so it is only stored with a full set.
		$embeddingsComplete = count( $embeddings ) === count( $chunks );
		if ( $embeddingsComplete ) {
			$document['content_hash'] = $contentHash;
		}

		if ( !empty( $embeddings ) ) {
			// Format embeddings for nested structure
			$vectorObjects = [];
			foreach ( $embeddings as $index => $embedding ) {
				$vectorObjects[] = [
					"vector" => $embedding,
					"chunk_index" => $index
				];
			}
			$document['content_vectors'] = $vectorObjects;
			wfDebugLog(
				'Wanda',
				"Generated " . count( $embeddings ) . " embeddings for: " . $title->getPrefixedText()
			);
		} else {
			wfDebugLog(
				'Wanda',
				"Failed to generate embeddings for: " . $title->getPrefixedText()
			);
		}

		$ch = self::initRequest( self::$searchHost . "/" . rawurlencode( self::$indexName ) . "/_doc/" .
			urlencode( $title->getPrefixedText() ) );
		curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, "POST" );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, json_encode( $document ) );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_HTTPHEADER, [ "Content-Type: application/json" ] );

		$response = curl_exec( $ch );

		wfDebugLog( 'Wanda', "Indexed page: " . $title->getPrefixedText() . " Response: " . $response );

		return $embeddingsComplete && self::requestSucceeded( $ch );
	}

	/**
	 * Returns the content that should be indexed for a page, or null if the page
	 * should not be in the index.
	 */
	public static function resolveIndexableContent( Title $title, WikiPage $wikiPage ): ?Content {
		if ( $wikiPage->isRedirect() ) {
			return null;
		}

		if ( !self::usesApprovedRevisions( $title ) ) {
			return $wikiPage->getContent();
		}

		$revId = ApprovedRevs::getApprovedRevID( $title );
		if ( !$revId ) {
			return null;
		}

		$revision = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById( $revId );
		return $revision ? $revision->getContent( SlotRecord::MAIN ) : null;
	}

	private static function usesApprovedRevisions( Title $title ): bool {
		return self::isApprovedOnlyEnabled() && ApprovedRevs::pageIsApprovable( $title );
	}

	private static function isApprovedOnlyEnabled(): bool {
		return MediaWikiServices::getInstance()->getMainConfig()->get( 'WandaIndexApprovedOnly' )
			&& ExtensionRegistry::getInstance()->isLoaded( 'ApprovedRevs' );
	}

	private static function deleteDocument( Title $title ): bool {
		$ch = self::initRequest( self::$searchHost . "/" . rawurlencode( self::$indexName ) . "/_doc/" .
			urlencode( $title->getPrefixedText() ) );
		curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, "DELETE" );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );

		$response = curl_exec( $ch );

		wfDebugLog( 'Wanda', "Removed page from index: " . $title->getPrefixedText() . " Response: " . $response );

		return self::requestSucceeded( $ch, [ 404 ] );
	}

	private static function requestSucceeded( $ch, array $acceptedErrors = [] ): bool {
		$code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		return !curl_errno( $ch ) && ( ( $code >= 200 && $code < 300 ) || in_array( $code, $acceptedErrors, true ) );
	}

	/**
	 * Fetch the content fingerprint stored on an already-indexed document, if any.
	 *
	 * Used to short-circuit re-embedding when a page's content, provider and embedding
	 * model are all unchanged. Any transport error, missing document, or absent field
	 * yields null, which simply forces a normal (re)index rather than a skip.
	 *
	 * @param string $docId Search engine document id (the page's prefixed title).
	 * @return string|null The stored content_hash, or null when unavailable.
	 */
	private static function fetchIndexedHash( $docId ) {
		$url = self::$searchHost . "/" . rawurlencode( self::$indexName ) . "/_doc/" . urlencode( $docId )
			. "?_source_includes=content_hash";
		$ch = self::initRequest( $url );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 5 );
		$raw = curl_exec( $ch );
		$code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		if ( curl_errno( $ch ) || $code !== 200 || !is_string( $raw ) ) {
			return null;
		}
		$data = json_decode( $raw, true );
		$hash = $data['_source']['content_hash'] ?? null;
		return is_string( $hash ) ? $hash : null;
	}

	private static function queueIndexUpdate( Title $title ) {
		MediaWikiServices::getInstance()->getJobQueueGroup()->lazyPush( new WandaIndexPageJob( $title ) );
	}

	/**
	 * Extracts text from an attached PDF using pdftotext.
	 */
	private static function extractTextFromPDF( Title $title ) {
		$fileRepo = MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo();
		$file = $fileRepo->findFile( $title );

		if ( !$file || $file->getMimeType() !== 'application/pdf' ) {
			return '';
		}

		$pdfPath = $file->getLocalRefPath();
		if ( !$pdfPath || !file_exists( $pdfPath ) ) {
			return '';
		}

		$output = [];
		exec( "pdftotext -layout " . escapeshellarg( $pdfPath ) . " -", $output );

		return implode( "\n", $output );
	}

	/**
	 * Generate embedding vector for text using configured provider
	 */
	private static function generateEmbedding( $text ) {
		return EmbeddingGenerator::generate(
			$text,
			self::$llmProvider,
			self::$llmApiKey,
			self::$llmApiEndpoint,
			self::$llmEmbeddingModel,
			self::$timeout,
			self::$wgproxy
		);
	}

	/**
	 * Hooks to trigger indexing.
	 */
	public static function onPageSaveComplete( $wikiPage, $user, $summary, $flags, $revision, $editResult ) {
		self::queueIndexUpdate( $wikiPage->getTitle() );
	}

	public static function onPageDeleteComplete(
		$page, $deleter, $reason, $pageID, $deletedRev, $logEntry, $archivedRevisionCount
	) {
		self::queueIndexUpdate( Title::castFromPageIdentity( $page ) );
	}

	public static function onPageMoveComplete( $old, $new, $user, $pageid, $redirid, $reason, $revision ) {
		self::queueIndexUpdate( Title::newFromLinkTarget( $old ) );
		self::queueIndexUpdate( Title::newFromLinkTarget( $new ) );
	}

	public static function onApprovedRevsRevisionApproved( $output, $title, $revId, $content ) {
		if ( self::isApprovedOnlyEnabled() ) {
			self::queueIndexUpdate( Title::castFromPageIdentity( $title ) );
		}
	}

	public static function onApprovedRevsRevisionUnapproved( $output, $title, $content ) {
		if ( self::isApprovedOnlyEnabled() ) {
			self::queueIndexUpdate( Title::castFromPageIdentity( $title ) );
		}
	}

	/**
	 * Hook to index files upon upload completion.
	 *
	 * @param UploadBase $uploadBase The uploaded file object.
	 */
	public static function onUploadComplete( UploadBase $uploadBase ) {
		$title = $uploadBase->getTitle();
		if ( $title ) {
			self::queueIndexUpdate( $title );
		}
	}
}
