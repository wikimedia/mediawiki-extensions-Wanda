# Wanda - AI Chat Assistant for MediaWiki

Wanda is a MediaWiki extension that provides an AI-powered chatbot interface for your wiki. It can answer questions about your wiki content using various LLM providers and includes both a dedicated special page and a floating chat widget.

## Features

- **Multiple LLM Providers**: Support for Ollama (self-hosted), OpenAI, Anthropic Claude, Azure OpenAI, and Google Gemini
- **Vector-Based Semantic Search**: Uses high-dimensional embeddings for intelligent content retrieval with configurable similarity thresholds
- **Dual Search Strategy**: Automatic fallback from vector search to text-based search for reliability
- **Floating Chat Widget**: Always-accessible chat button on all pages
- **Editing**: Allowed users can additionally create and edit pages via natural-language queries
- **Image Analysis**: Ask questions about images that have been uploaded to the wiki
- **Additional Text Querying**: Query text data from local files, or external wikis
- **Structured Data Querying**: Query structured data from the MediaWiki extensions Cargo and Semantic MediaWiki, or Wikibase installations (e.g. Wikidata)
- **Special Page**: Dedicated chat interface at Special:Wanda
- **Responsive Design**: Works on desktop and mobile devices
- **Secure Configuration**: API key management and timeout controls

## Installation

1. Clone or download this extension to your MediaWiki `extensions/` directory
2. Add the following to your `LocalSettings.php`:

```php
wfLoadExtension( 'Wanda' );
```

3. Configure your preferred LLM provider (see Configuration section)
4. Run MediaWiki update script:

```bash
php maintenance/update.php
```

## Configuration

Add these configuration variables to your `LocalSettings.php`:

```php
// Choose your LLM provider
$wgWandaLLMProvider = 'ollama'; // Options: 'ollama', 'openai', 'anthropic', 'azure', 'gemini'

// Provider-specific settings
$wgWandaLLMApiKey = 'your-api-key-here'; // Not needed for Ollama

$wgWandaLLMModel = 'gemma:2b'; // Model name to use for the LLM provider

$wgWandaLLMApiEndpoint = 'http://localhost:11434/api/'; // API endpoint URL for the LLM provider

// Search engine (OpenSearch) configuration
$wgWandaSearchEngineUrl = 'http://localhost:9200';

// $wgWandaSearchEngineIndex = 'my_wiki_content'; // Optional index name, see "Indexing Content"

// $wgWandaSearchEngineUsername = 'wanda'; // Optional login, see "Secured Search Engine"
// $wgWandaSearchEnginePassword = 'your-password';

// Embedding model configuration (for semantic search)
$wgWandaLLMEmbeddingModel = 'text-embedding-004'; // Model for generating embeddings

// Vector search configuration
$wgWandaVectorSearchMinScore = 1.7; // Minimum similarity score threshold (1.0-2.0, default: 1.7)

// UI and interface settings
$wgWandaShowPopup = true; // Show/hide the floating chat widget on all pages

$wgWandaEnableAttachments = true; // Show/hide the "Attach images" icon

// Editing (experimental) — see the "Editing" section below
$wgWandaEnableEditing = false; // Allow authorized users to edit pages via Wanda

// Custom prompt settings
$wgWandaCustomPrompt = ''; // Custom prompt template to override default behavior

$wgWandaCustomPromptTitle = ''; // Wiki page title containing custom prompt template

// LLM behavior settings
$wgWandaLLMMaxTokens = 1000; // Maximum tokens in LLM responses

$wgWandaLLMTemperature = '0.7'; // Creativity/randomness setting (0.0-1.0)

$wgWandaLLMTimeout = 30; // Request timeout in seconds for LLM calls

// Indexing settings
$wgWandaAutoReindex = true; // Automatically reindex content after update.php

// Cargo structured data integration
$wgWandaCargoExcludedTables = []; // Array of Cargo table names to exclude from queries
```

## API Actions

### Wandachat

The Wanda extension provides a MediaWiki API module called `wandachat` for programmatic access to the AI chat functionality. This API allows you to send questions and receive AI-generated responses based on your wiki's content.

**Required Parameters:**

1. `action` (string) - Must be set to `wandachat`
2. `message` (string) - The user's question or query

**Optional Parameters:**

3. `format` (string) - Response format, recommended: `json`
4. `sources` (string) - A pipe-delimited list of sources to query (default: `wiki`)

5. `temperature` (float) - Creativity/randomness setting for this request (0.0-1.0). Ignored when the provider is `gemini`, which no longer accepts sampling parameters

The module must be called with POST and requires the `wanda-chat` user right, which is
granted to everyone by default. To restrict the chatbot to logged-in users:

```php
$wgGroupPermissions['*']['wanda-chat'] = false;
$wgGroupPermissions['user']['wanda-chat'] = true;
```

The LLM provider, model, API key, endpoint, token limit, timeout and custom prompt are
taken only from the wiki configuration and cannot be overridden per request.

### Provider Examples

**Ollama (Self-hosted)**
```php
$wgWandaLLMProvider = 'ollama';
$wgWandaLLMApiEndpoint = 'http://localhost:11434/api/';
$wgWandaLLMModel = 'gemma:2b';
```

**OpenAI**
```php
$wgWandaLLMProvider = 'openai';
$wgWandaLLMApiKey = 'sk-your-openai-api-key';
$wgWandaLLMModel = 'gpt-3.5-turbo';
```

**Anthropic Claude**
```php
$wgWandaLLMProvider = 'anthropic';
$wgWandaLLMApiKey = 'sk-ant-your-anthropic-key';
$wgWandaLLMModel = 'claude-3-haiku-20240307';
```

**Google Gemini (Generative Language API)**
```php
$wgWandaLLMProvider = 'gemini';
$wgWandaLLMApiKey = 'your-gemini-api-key'; // Obtain from Google AI Studio
$wgWandaLLMModel = 'gemini-1.5-flash'; // Or gemini-1.5-pro, etc.
// Optional: override endpoint (default used if omitted)
$wgWandaLLMApiEndpoint = 'https://generativelanguage.googleapis.com/v1';
```

For detailed configuration options, see [LLM-CONFIG.md](LLM-CONFIG.md).

## Usage

### Floating Chat Widget

The floating chat widget appears on all pages (except Special:Wanda) as a blue chat button in the bottom-right corner. Click it to open the chat interface. 

Add the following configuration in LocalSettings.php to show/hide the floating chat widget.

```php
$wgWandaShowPopup = true;
```

### Special Page

Visit `Special:Wanda` on your wiki to access the full-featured chat interface.

### Indexing Content

To enable the chatbot to answer questions about your wiki content, you need to index your pages in OpenSearch. Use the maintenance script:

```bash
php extensions/Wanda/maintenance/ReindexAllPages.php
```

Indexing runs through the MediaWiki [job queue](https://www.mediawiki.org/wiki/Manual:Job_queue) as `wandaIndexPage` jobs. The script queues one job per page, so pages are indexed as your job runner works through the queue, and failed jobs are retried. Each job calls the embedding provider, so on busy wikis set `$wgJobRunRate = 0` and use a dedicated job runner to keep these calls out of web requests.

To index pages in the script's own process instead, for example on a wiki with no job runner, add `--inline`:

```bash
php extensions/Wanda/maintenance/ReindexAllPages.php --inline
```

Redirects are not indexed.

#### Moving from Elasticsearch

Earlier versions of Wanda created the index for Elasticsearch, whose vector field type OpenSearch does not accept. To switch, point `$wgWandaSearchEngineUrl` at an OpenSearch server and run `ReindexAllPages.php`. Wanda creates a new index there. An index on the Elasticsearch server is not read any more and can be deleted.

#### Index Name

By default, Wanda uses the newest index whose name starts with `mediawiki_content_`, creating one if none exists. To choose the name yourself, add this to `LocalSettings.php`:

```php
$wgWandaSearchEngineIndex = 'my_wiki_content';
```

The index is created on first use if it does not exist. The name must be a valid index name, which among other rules means lowercase and without spaces. Wikis that share a search engine should each use a different name.

After setting or changing the name, run `ReindexAllPages.php`. Documents in the previous index are not moved.

#### Using CirrusSearch's Server

If `$wgWandaSearchEngineUrl` is not set and [CirrusSearch](https://www.mediawiki.org/wiki/Extension:CirrusSearch) is configured, Wanda uses the same server and login as CirrusSearch, and an index named after CirrusSearch's index base name followed by `_wanda`. The server must run OpenSearch. To prevent this, set `$wgWandaSearchEngineUrl`, to `''` if there is no server for Wanda.

#### Secured Search Engine

If your search engine requires a login, add the credentials to `LocalSettings.php`:

```php
$wgWandaSearchEngineUrl = 'https://search.example.org:9200';
$wgWandaSearchEngineUsername = 'wanda';
$wgWandaSearchEnginePassword = 'your-password';
```

The credentials are sent with HTTP Basic authentication, so use an `https://` URL unless the connection stays on a trusted network. The server's certificate is verified. If it was issued by a private certificate authority, set `$wgWandaSearchEngineCAFile` to the path of that authority's certificate file (PEM format). It is used only for the search engine, so connections to other services, such as the LLM provider, still use PHP's usual trusted authorities:

```php
$wgWandaSearchEngineCAFile = '/etc/ssl/certs/search-ca.pem';
```

The user needs permission to create, read, write and search Wanda's index, and to view its metadata. Without `$wgWandaSearchEngineIndex`, it also needs permission to list indices, so set an index name if the user is restricted to particular indices.

### Custom Prompt Configuration

You can configure a custom prompt in two ways:

1. Use a custom prompt directly
```php
$wgWandaCustomPrompt = "Custom_Prompt_to_be_used";
```

2. Use a custom prompt from a wiki page
```php
$wgWandaCustomPromptTitle = "Title_of_the_page";
```

**Note**: If both **$wgWandaCustomPrompt** and **$wgWandaCustomPromptTitle** are set, **$wgWandaCustomPrompt** will take precedence.

#### Automatic Reindex After Updates

This extension now queues a full reindex automatically after you run `php maintenance/update.php` by registering the maintenance script as a post-update task. On large wikis the resulting jobs may take a while to finish; unchanged pages are skipped without calling the embedding provider. If you prefer to disable auto reindexing, remove the `LoadExtensionSchemaUpdates` hook entry from `extension.json` or replace the full reindex with a lighter custom script.

To keep indexing continuously fresh without large batch jobs, the extension also queues an index update on page saves, moves, deletions and file uploads via hooks.

You can also control this behavior via a configuration flag. Add to `LocalSettings.php`:

```php
// Disable automatic full reindex after update.php
$wgWandaAutoReindex = false;
```

When set to `false`, the hook will skip scheduling the maintenance script; you can still run it manually:

```bash
php extensions/Wanda/maintenance/ReindexAllPages.php
```

## Cargo Integration

Wanda can query structured data stored in [Cargo](https://www.mediawiki.org/wiki/Extension:Cargo) tables alongside its OpenSearch-based search. When enabled, Wanda uses the LLM to generate structured queries against Cargo tables based on the user's natural language question.

### Setup

1. Install and configure the Cargo extension
2. (Optional) Exclude specific tables in `LocalSettings.php`:

```php
// Optionally exclude specific tables
$wgWandaCargoExcludedTables = ['InternalTable', 'TempData'];
```

### How It Works

1. Wanda auto-discovers all Cargo tables and their schemas
2. When a user asks a question, the LLM receives the table schemas and generates a structured Cargo query (or determines no query is relevant)
3. The query is validated and executed against the Cargo database
4. Results are combined with OpenSearch results and fed to the LLM for the final answer

### Source Citations

Cargo results include source links:
- **Row-level**: Links to `PageName?action=pagevalues` showing the page's stored Cargo data
- **Table-level**: Links to `Special:CargoTables/TableName` showing the full table

### Disabling

To disable Cargo querying, add the following to `LocalSettings.php`:

```php
$wgWandaDisabledSources[] = 'cargo';
```

## Semantic MediaWiki Integration
If the [Semantic MediaWiki](https://www.semantic-mediawiki.org/wiki/Semantic_MediaWiki) (SMW) extension is installed, then by default Wanda will include its data as a source that can be queried.

The following configuration variables exist for SMW querying:

- `$wgWandaSMWExcludedProperties` - an array holding the names of properties to not query on
- `$wgWandaSMWMaxQuerySteps` - the maximum number of steps to use for querying (default is 3)
- `$wgWandaSMWMaxResults` - the maximum number of results to show (default is 50)

To disable Semantic MediaWiki querying, add the following to `LocalSettings.php`:

```php
$wgWandaDisabledSources[] = 'smw';
```

## Approved Revs Integration
If the [Approved Revs](https://www.mediawiki.org/wiki/Extension:Approved_Revs) extension is installed, Wanda can index only the approved revision of each approvable page, so that answers are never based on unreviewed content. To enable this, add the following to `LocalSettings.php`:

```php
$wgWandaIndexApprovedOnly = true;
```

When enabled:

- Approvable pages are indexed using their approved revision; approving a different revision reindexes the page.
- Approvable pages with no approved revision are removed from the index.
- Pages that are not approvable (including files) are indexed using their latest revision, as before.

After changing this setting, run `ReindexAllPages.php` to bring the existing index in line.

## Wikibase Integration
Wanda supports querying Wikibase installations (such as [Wikidata](https://www.wikidata.org)) as sources, allowing users to query facts with natural-language queries.

By default, Wikidata is configured via `$wgWandaWikibaseSources`:

```php
$wgWandaWikibaseSources = [
	'wikidata' => [
		'apiUrl' => 'https://www.wikidata.org/w/api.php',
		'sparqlEndpoint' => 'https://query.wikidata.org/sparql',
		'lang' => 'en',
	],
];
```

## Text (RAG) querying

Wanda can query local files (text, PDF, etc.) using retrieval-augmented generation (RAG). To add a group of files as a single source for querying, add something like the following to `LocalSettings.php`:

```php
$wgWandaRAGSources['Financial records'] = [ '2025 financials.txt', '2026 financials.pdf' ];
```

## Querying external wikis

To add an external wiki as a data source, add something like the following to `LocalSettings.php`:

```php
$wgWandaExternalWikis['Ballotpedia'] = [ 'url' => 'https://ballotpedia.org', 'namespaces' => [0] ];
```

## Image Analysis

The Wanda interface enables users to specify images that have been previously uploaded to the wiki and ask questions about them.

The following configuration variables exist for image analysis:
- `$wgWandaMaxImageSize` - the maxiumum size for an image that can be analyzed, in bytes (default is 5242880)
- `$wgWandaMaxImageCount` - the maximum number of images that can be analyzed at one time (default is 10)

## Web Search

Wanda includes a **Web** source available in both chat and editing workflows. It uses provider-native web search grounding when available (Gemini Google Search, OpenAI Responses `web_search_preview`, Anthropic `web_search_20250305`) and automatically falls back to a provider-agnostic chain (optional custom/SearXNG JSON endpoint, DuckDuckGo HTML search, DuckDuckGo Instant Answer API, and the Wikipedia Action API) so non-Gemini providers such as Ollama and Azure work out of the box.

Optional configuration variables:
- `$wgWandaWebSearchEndpoint` - optional custom or SearXNG JSON search endpoint URL (default: `''`)
- `$wgWandaWebSearchMaxResults` - maximum number of web results to include (1–10, default: `5`)
- `$wgWandaWebSearchTimeout` - HTTP timeout in seconds for web search requests (3–30, default: `15`)

To disable web search:

```php
$wgWandaDisabledSources[] = 'web';
```

## Editing (experimental)

Wanda can edit wiki pages on request. This is delivered incrementally; the current phase
supports **free-text and infobox / template field edits** on a single page
(for example, *"Change the value of John Smith's 'Phone number' field to 555-1212"* or
*"Reword the first sentence to mention she is a marine biologist"*). The page does not
need to contain an infobox. If the target page does not exist yet, Wanda proposes the
full wikitext for the new page and creates it when the user confirms.

Editing is **disabled by default** and gated by two layers:

1. The feature flag `$wgWandaEnableEditing = true;` in `LocalSettings.php`.
2. The `wanda-edit` user right, granted to the `sysop` group by default. Grant it to other
   groups as needed:

   ```php
   $wgGroupPermissions['editor']['wanda-edit'] = true;
   ```

Wanda also respects each page's own edit permissions (protection, Lockdown, etc.), so it can
never edit a page the requesting user could not edit manually.

### How it works

1. In `Special:Wanda` or the floating widget, authorized users see an **Edit mode** checkbox.
2. With edit mode on, a **Page to edit** input appears next to the checkbox, prefilled with
   the current page. The user adjusts it as needed (entering a title that does not exist yet
   creates that page) and types an editing instruction.
3. Wanda asks the LLM for the proposed wikitext and shows a **diff preview**. Nothing is saved yet.
4. The user clicks **Apply edit** to save. The revision is attributed to the requesting user
   with an edit summary noting it was AI-assisted via Wanda.

### `wandaedit` API

A write API module `wandaedit` powers the feature (requires a CSRF token and POST):

| Parameter | Description |
| --------- | ----------- |
| `message` | Natural-language editing instruction |
| `title` | Page to edit (created if it does not exist) |
| `confirm` | `false` (default) returns a preview diff without saving; `true` saves `newtext` |
| `newtext` | The previewed wikitext to save (required when `confirm=true`) |

## Requirements

- MediaWiki 1.36.0 or later
- PHP 7.4 or later
- OpenSearch with the k-NN plugin, which OpenSearch's standard distributions include. Elasticsearch is not supported
- One of the supported LLM providers:
  - Ollama (self-hosted)
  - OpenAI API access
  - Anthropic Claude API access
  - Azure OpenAI service
  - Google Gemini (Generative Language API)
- [Cargo extension](https://www.mediawiki.org/wiki/Extension:Cargo) (optional, for structured data queries)

## Architecture

1. **Content Indexing**: Wiki pages (and extracted PDF text) are chunked and stored in OpenSearch with semantic embeddings
2. **Query Processing**: User queries are converted to embeddings using the configured embedding model
3. **Vector Search**: OpenSearch performs cosine similarity search with configurable threshold
   - **Similarity Score Range**: 1.0 (no similarity) to 2.0 (perfect match)
   - **Default Threshold**: 1.7 (cosine similarity ≥ 0.7)
   - **Configuration**: Adjustable via `$wgWandaVectorSearchMinScore`
4. **Fallback Strategy**: If vector search fails or returns no results, falls back to text-based BM25 search
5. **Cargo Queries**: If enabled, the LLM generates structured queries against Cargo tables in parallel; results are merged with OpenSearch context
6. **Response Generation**: The LLM generates answers based on the combined context from OpenSearch and Cargo
7. **Incremental Updates**: Page and file upload hooks queue jobs that regenerate embeddings and update the index

## Security Considerations

- API keys are stored securely in MediaWiki configuration
- Content is processed by your chosen LLM provider
- For sensitive wikis, consider using self-hosted Ollama
- Configure appropriate timeouts and rate limits

## Contributing

Contributions are welcome! Please feel free to submit issues and pull requests.

## License

This extension is licensed under the MIT License.