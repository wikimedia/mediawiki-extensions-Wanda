/* eslint-env jest */
const { mount } = require( '@vue/test-utils' );
global.resetMwMocks();
const ChatApp = require( '../../resources/components/ChatApp.vue' );

function factory() {
	return mount( ChatApp );
}

beforeEach( () => {
	global.resetMwMocks();
} );

describe( 'ChatApp - text helpers', () => {
	test( 'escapeHtml escapes all HTML-significant characters', () => {
		const vm = factory().vm;
		expect( vm.escapeHtml( '<a href="x">&\'' ) )
			.toBe( '&lt;a href=&quot;x&quot;&gt;&amp;&#39;' );
	} );

	test( 'applyInlineMarkdown converts bold and italic', () => {
		const vm = factory().vm;
		expect( vm.applyInlineMarkdown( 'a **b** c' ) ).toBe( 'a <b>b</b> c' );
		expect( vm.applyInlineMarkdown( 'a *i* b' ) ).toBe( 'a <i>i</i> b' );
	} );

	test( 'stripFilePrefix removes a leading File: prefix only', () => {
		const vm = factory().vm;
		expect( vm.stripFilePrefix( 'File:Cat.png' ) ).toBe( 'Cat.png' );
		expect( vm.stripFilePrefix( 'Profile:Cat.png' ) ).toBe( 'Profile:Cat.png' );
	} );

	test( 'sourceLabel maps known sources, strips RAG prefix, returns other keys as-is', () => {
		const vm = factory().vm;
		expect( vm.sourceLabel( 'wiki' ) ).toBe( 'Wiki' );
		expect( vm.sourceLabel( 'publicknowledge' ) ).toBe( 'LLM Knowledge' );
		expect( vm.sourceLabel( 'smw' ) ).toBe( 'Semantic MediaWiki' );
		expect( vm.sourceLabel( 'web' ) ).toBe( 'Web' );
		expect( vm.sourceLabel( 'RAG:Handbook' ) ).toBe( 'Handbook' );
		expect( vm.sourceLabel( 'mystery' ) ).toBe( 'mystery' );
	} );

	test( 'formatFileSize formats across unit boundaries', () => {
		const vm = factory().vm;
		expect( vm.formatFileSize( 0 ) ).toBe( '0 B' );
		expect( vm.formatFileSize( 500 ) ).toBe( '500 B' );
		expect( vm.formatFileSize( 1024 ) ).toBe( '1 KB' );
		expect( vm.formatFileSize( 5242880 ) ).toBe( '5 MB' );
	} );
} );

describe( 'ChatApp - markdown table parsing', () => {
	test( 'isMarkdownTableSeparator recognises separator rows', () => {
		const vm = factory().vm;
		expect( vm.isMarkdownTableSeparator( '|---|---|' ) ).toBe( true );
		expect( vm.isMarkdownTableSeparator( '| :--- | ---: |' ) ).toBe( true );
		expect( vm.isMarkdownTableSeparator( 'not a sep' ) ).toBe( false );
	} );

	test( 'splitMarkdownTableRow trims cells and handles quoted/edge pipes', () => {
		const vm = factory().vm;
		expect( vm.splitMarkdownTableRow( '| a | b |' ) ).toEqual( [ 'a', 'b' ] );
		expect( vm.splitMarkdownTableRow( '"| a | b |"' ) ).toEqual( [ 'a', 'b' ] );
	} );

	test( 'formatBotResponse renders a full markdown table', () => {
		const vm = factory().vm;
		const html = vm.formatBotResponse( '| A | B |\n|---|---|\n| 1 | 2 |' );
		expect( html ).toContain( '<table class="wanda-table">' );
		expect( html ).toContain( '<th>A</th>' );
		expect( html ).toContain( '<td>1</td>' );
		expect( html ).toContain( '<td>2</td>' );
	} );
} );

describe( 'ChatApp - formatBotResponse', () => {
	test( 'returns empty string for blank input', () => {
		const vm = factory().vm;
		expect( vm.formatBotResponse( '' ) ).toBe( '' );
		expect( vm.formatBotResponse( '   ' ) ).toBe( '' );
	} );

	test( 'renders a heading as bold', () => {
		const vm = factory().vm;
		expect( vm.formatBotResponse( '### Hi' ) ).toBe( '<b>Hi</b><br>' );
	} );

	test( 'renders bullet lists', () => {
		const vm = factory().vm;
		expect( vm.formatBotResponse( '- a\n- b' ) )
			.toBe( '<ul><li>a</li><li>b</li></ul>' );
	} );

	test( 'separates paragraphs with double break', () => {
		const vm = factory().vm;
		expect( vm.formatBotResponse( 'Hello\n\nWorld' ) ).toBe( 'Hello<br><br>World' );
	} );

	test( 'escapes HTML in plain content', () => {
		const vm = factory().vm;
		expect( vm.formatBotResponse( '<script>' ) ).toBe( '&lt;script&gt;' );
	} );
} );

describe( 'ChatApp - formatStepDesc', () => {
	test( 'describes a successful cargo query with pluralised rows', () => {
		const vm = factory().vm;
		expect( vm.formatStepDesc( { source: 'cargo', tables: 'Employees', rows: 2 } ) )
			.toBe( 'Queried Employees (2 rows)' );
		expect( vm.formatStepDesc( { source: 'cargo', tables: 'Employees', rows: 1 } ) )
			.toBe( 'Queried Employees (1 row)' );
	} );

	test( 'prefixes the step number when present and appends reasoning', () => {
		const vm = factory().vm;
		expect( vm.formatStepDesc( {
			source: 'cargo', step: 2, tables: 'T', rows: 3, reasoning: 'why'
		} ) ).toBe( 'Step 2: Queried T (3 rows) — why' );
	} );

	test( 'describes a wikibase query', () => {
		const vm = factory().vm;
		expect( vm.formatStepDesc( { source: 'wikibase', wbKey: 'wikidata', rows: 1 } ) )
			.toBe( 'wikidata (1 row)' );
	} );

	test( 'describes an smw query with pluralised rows and reasoning', () => {
		const vm = factory().vm;
		expect( vm.formatStepDesc( { source: 'smw', rows: 1 } ) )
			.toBe( 'Semantic MediaWiki (1 row)' );
		expect( vm.formatStepDesc( { source: 'smw', rows: 3 } ) )
			.toBe( 'Semantic MediaWiki (3 rows)' );
		expect( vm.formatStepDesc( {
			source: 'smw', step: 2, rows: 2, reasoning: 'need capital'
		} ) ).toBe( 'Step 2: Semantic MediaWiki (2 rows) — need capital' );
	} );

	test( 'describes an smw error step', () => {
		const vm = factory().vm;
		expect( vm.formatStepDesc( {
			source: 'smw', type: 'error', message: 'Query failed validation'
		} ) ).toBe( 'Semantic MediaWiki: Query failed validation' );
		// Falls back to a generic message when none is supplied.
		expect( vm.formatStepDesc( { source: 'smw', type: 'error' } ) )
			.toBe( 'Semantic MediaWiki: query failed' );
	} );

	test( 'describes an error step', () => {
		const vm = factory().vm;
		expect( vm.formatStepDesc( {
			source: 'cargo', type: 'error', tables: 'T', message: 'boom'
		} ) ).toBe( 'Failed querying T — boom' );
	} );
} );

describe( 'ChatApp - source selection', () => {
	test( 'defaults to the first available source', () => {
		const vm = factory().vm;
		expect( vm.selectedValues ).toEqual( [ 'wiki' ] );
	} );

	test( 'toggleSource adds and removes without duplicates', () => {
		const vm = factory().vm;
		vm.toggleSource( 'wikidata', true );
		expect( vm.selectedValues ).toEqual( [ 'wiki', 'wikidata' ] );
		// Toggling on again is a no-op.
		vm.toggleSource( 'wikidata', true );
		expect( vm.selectedValues ).toEqual( [ 'wiki', 'wikidata' ] );
		vm.toggleSource( 'wiki', false );
		expect( vm.selectedValues ).toEqual( [ 'wikidata' ] );
	} );
} );

describe( 'ChatApp - image attachment', () => {
	test( 'canAddImage rejects oversized and duplicate images', () => {
		const vm = factory().vm;
		expect( vm.canAddImage( { title: 'a.png', size: 100 } ) ).toBe( true );
		expect( vm.canAddImage( { title: 'big.png', size: vm.maxImageSize + 1 } ) ).toBe( false );
		vm.attachedImages.push( { title: 'a.png' } );
		expect( vm.canAddImage( { title: 'a.png', size: 100 } ) ).toBe( false );
	} );

	test( 'selectImage attaches a valid image and closes the picker', () => {
		const vm = factory().vm;
		vm.imagePickerOpen = true;
		vm.selectImage( { title: 'a.png', url: 'http://x/a.png', size: 100 } );
		expect( vm.attachedImages ).toHaveLength( 1 );
		expect( vm.attachedImages[ 0 ].title ).toBe( 'a.png' );
		expect( vm.imagePickerOpen ).toBe( false );
	} );

	test( 'selectImage rejects oversized images and notifies', () => {
		const vm = factory().vm;
		vm.selectImage( { title: 'big.png', url: 'u', size: vm.maxImageSize + 1 } );
		expect( vm.attachedImages ).toHaveLength( 0 );
		expect( global.mw.notify ).toHaveBeenCalled();
	} );

	test( 'removeImage removes the image at the given index', () => {
		const vm = factory().vm;
		vm.attachedImages.push( { title: 'a.png' }, { title: 'b.png' } );
		vm.removeImage( 0 );
		expect( vm.attachedImages.map( ( i ) => i.title ) ).toEqual( [ 'b.png' ] );
	} );
} );

describe( 'ChatApp - sendMessage', () => {
	test( 'does nothing when the input is empty', async () => {
		const vm = factory().vm;
		vm.inputText = '   ';
		await vm.sendMessage();
		expect( vm.messages ).toHaveLength( 0 );
		expect( global.__mwApiMock.post ).not.toHaveBeenCalled();
	} );

	test( 'posts the message and renders the bot reply with a source link', async () => {
		global.__mwApiMock.post.mockResolvedValue( {
			response: 'Hello there',
			sources: [ { title: 'Help Page' } ]
		} );
		const vm = factory().vm;
		vm.inputText = 'hi';
		await vm.sendMessage();

		expect( global.__mwApiMock.post ).toHaveBeenCalledTimes( 1 );
		expect( vm.messages ).toHaveLength( 2 );
		expect( vm.messages[ 0 ].role ).toBe( 'user' );
		expect( vm.messages[ 1 ].role ).toBe( 'bot' );
		expect( vm.messages[ 1 ].content ).toContain( 'Hello there' );
		expect( vm.messages[ 1 ].content ).toContain(
			'<a target="_blank" rel="noopener noreferrer" href="/wiki/Help_Page">Help Page</a>'
		);
		expect( vm.messages[ 1 ].content ).toContain( '<b>Source</b>' );
		expect( vm.inputText ).toBe( '' );
		expect( vm.conversationHistory ).toHaveLength( 2 );
	} );

	test( 'rejects unsafe script source hrefs and formats winning webSteps cleanly', async () => {
		const unsafeScheme = 'javascript' + ':';
		global.__mwApiMock.post.mockResolvedValue( {
			response: 'Web answer',
			sources: [
				{ title: 'Safe Web', href: 'https://example.org/guide', source: 'web' },
				{ title: 'Evil Link', href: unsafeScheme + 'alert(1)', source: 'web' }
			],
			webSteps: [
				{ strategy: 'gemini-google-search', query: 'Michelle Wu Boston', results: 0 },
				{ strategy: 'duckduckgo-html', query: 'Michelle Wu Boston', results: 2 }
			]
		} );
		const vm = factory().vm;
		vm.inputText = 'test web';
		await vm.sendMessage();

		expect( vm.messages[ 1 ].content ).toContain(
			'<a target="_blank" rel="noopener noreferrer" href="https://example.org/guide">Safe Web</a>'
		);
		expect( vm.messages[ 1 ].content ).not.toContain( unsafeScheme );
		expect( vm.messages[ 1 ].steps ).toHaveLength( 1 );
		expect( vm.formatStepDesc( vm.messages[ 1 ].steps[ 0 ] ) ).toBe(
			'Queried DuckDuckGo for "Michelle Wu Boston" (2 results)'
		);
	} );

	test( 'renders a public-knowledge response with the Public source line', async () => {
		global.__mwApiMock.post.mockResolvedValue( {
			response: '<PUBLIC_KNOWLEDGE>Sky is blue'
		} );
		const vm = factory().vm;
		vm.inputText = 'why';
		await vm.sendMessage();
		expect( vm.messages[ 1 ].content ).toContain( 'Sky is blue' );
		expect( vm.messages[ 1 ].content ).toContain( '<b>Source</b>: Public' );
	} );

	test( 'tags smwSteps with source "smw" and attaches them to the bot message', async () => {
		global.__mwApiMock.post.mockResolvedValue( {
			response: 'Berlin has 3.7M people',
			smwSteps: [ { step: 1, rows: 1, ask: '{{#ask: [[Berlin]] |?Population }}' } ]
		} );
		const vm = factory().vm;
		vm.inputText = 'population of Berlin';
		await vm.sendMessage();

		const botMessage = vm.messages[ vm.messages.length - 1 ];
		expect( botMessage.steps ).toHaveLength( 1 );
		expect( botMessage.steps[ 0 ].source ).toBe( 'smw' );
		expect( botMessage.steps[ 0 ].ask ).toContain( '#ask' );
	} );

	test( 'maps NO_MATCHING_CONTEXT to the localised no-context message', async () => {
		global.__mwApiMock.post.mockResolvedValue( { response: 'NO_MATCHING_CONTEXT' } );
		const vm = factory().vm;
		vm.inputText = 'q';
		await vm.sendMessage();
		expect( vm.messages[ 1 ].content ).toContain( 'wanda-llm-response-nocontext' );
	} );

	test( 'shows an error message when the API call rejects', async () => {
		global.__mwApiMock.post.mockRejectedValue( new Error( 'network' ) );
		const vm = factory().vm;
		vm.inputText = 'hi';
		await vm.sendMessage();
		expect( vm.messages[ vm.messages.length - 1 ].content )
			.toBe( 'Error connecting to Wanda chatbot API.' );
		expect( vm.loading ).toBe( false );
	} );
} );

describe( 'ChatApp - conversation persistence', () => {
	test( 'restores messages and history from sessionStorage on mount', () => {
		sessionStorage.setItem(
			'wanda-conversation-messages',
			JSON.stringify( [ { role: 'user', content: 'prev' } ] )
		);
		sessionStorage.setItem(
			'wanda-conversation-history',
			JSON.stringify( [ { role: 'user', content: 'prev' } ] )
		);
		const vm = factory().vm;
		expect( vm.messages ).toHaveLength( 1 );
		expect( vm.conversationHistory ).toHaveLength( 1 );
	} );

	test( 'clearConversation empties state and persists the cleared state', () => {
		const vm = factory().vm;
		vm.messages.push( { role: 'user', content: 'x' } );
		vm.conversationHistory.push( { role: 'user', content: 'x' } );
		vm.clearConversation();
		expect( vm.messages ).toHaveLength( 0 );
		expect( vm.conversationHistory ).toHaveLength( 0 );
		expect( sessionStorage.getItem( 'wanda-conversation-messages' ) ).toBe( '[]' );
	} );

	test( 'disabling memory clears stored history', () => {
		const vm = factory().vm;
		vm.conversationHistory.push( { role: 'user', content: 'x' } );
		vm.conversationMemoryEnabled = false;
		vm.onMemoryToggleChange();
		expect( vm.conversationHistory ).toHaveLength( 0 );
		expect( sessionStorage.getItem( 'wanda-memory-enabled' ) ).toBe( 'false' );
	} );
} );

describe( 'ChatApp - configurable sources', () => {
	test( 'omits disabled sources from the default and includes RAG sources', () => {
		global.mw.config.set( 'WandaRAGSourceNames', [ 'Handbook' ] );
		global.mw.config.set( 'WandaWikibaseSourceNames', [ 'wikidata' ] );
		global.mw.config.set( 'WandaDisabledSources', [ 'wiki' ] );
		jest.isolateModules( () => {
			// Re-require both within the isolated registry so the component and
			// test-utils share one Vue instance.
			const { mount: isoMount } = require( '@vue/test-utils' );
			const Comp = require( '../../resources/components/ChatApp.vue' );
			const vm = isoMount( Comp ).vm;
			// 'wiki' is disabled, so the first available default is 'publicknowledge'.
			expect( vm.selectedValues ).toEqual( [ 'publicknowledge' ] );
			// Disabled sources are hidden from the checkbox area entirely, not
			// merely deselected by default.
			expect( vm.sourceOptions.some( ( o ) => o.value === 'wiki' ) ).toBe( false );
			// The RAG source is offered as a selectable option.
			expect( vm.sourceOptions.some( ( o ) => o.value === 'RAG:Handbook' ) ).toBe( true );
		} );
	} );

	test( 'hides the SMW and Cargo checkboxes when their extensions are absent', () => {
		// The server adds 'smw'/'cargo' to WandaDisabledSources when Semantic
		// MediaWiki / Cargo are not installed, so those sources must not be offered.
		global.mw.config.set( 'WandaDisabledSources', [ 'smw', 'cargo' ] );
		jest.isolateModules( () => {
			const { mount: isoMount } = require( '@vue/test-utils' );
			const Comp = require( '../../resources/components/ChatApp.vue' );
			const vm = isoMount( Comp ).vm;
			expect( vm.sourceOptions.some( ( o ) => o.value === 'smw' ) ).toBe( false );
			expect( vm.sourceOptions.some( ( o ) => o.value === 'cargo' ) ).toBe( false );
		} );
	} );
} );

describe( 'ChatApp - edit mode', () => {
	test( 'defaults the edit target to the current page name', () => {
		global.mw.config.set( 'wgNamespaceNumber', 0 );
		global.mw.config.set( 'wgPageName', 'John_Smith' );
		expect( factory().vm.editTarget ).toBe( 'John Smith' );
	} );

	test( 'leaves the edit target empty on virtual pages (e.g. special pages)', () => {
		global.mw.config.set( 'wgNamespaceNumber', -1 );
		global.mw.config.set( 'wgPageName', 'Special:AIChat' );
		expect( factory().vm.editTarget ).toBe( '' );
	} );

	test( 'shows the labelled page input only while edit mode is enabled', async () => {
		global.mw.config.set( 'WandaCanEdit', true );
		const wrapper = factory();
		expect( wrapper.find( '.wanda-edit-mode-row' ).exists() ).toBe( true );
		expect( wrapper.find( '.wanda-edit-target-label' ).exists() ).toBe( false );

		wrapper.vm.editModeEnabled = true;
		await wrapper.vm.$nextTick();
		const label = wrapper.find( '.wanda-edit-target-label' );
		expect( label.exists() ).toBe( true );
		expect( label.text() ).toBe( 'wanda-edit-target-label' );
	} );
} );

describe( 'ChatApp - applyEdit', () => {
	async function applyWithResponse( response ) {
		const wrapper = factory();
		const vm = wrapper.vm;
		global.__mwApiMock.postWithToken.mockResolvedValue( response );
		vm.editDialogOpen = true;
		vm.editPlan = { batchid: 'batch', scope: 'single', truncated: false, maxpages: 10 };
		vm.editPages = [ {
			title: 'Some page', proposalid: 'proposal', selected: true, approved: true,
			status: 'ready', sources: []
		} ];
		await vm.applyEdit();
		return wrapper;
	}

	test( 'reports a created page with the created message', async () => {
		const wrapper = await applyWithResponse(
			{ result: 'success', title: 'Some page', new: true, diffurl: '/w/diff' }
		);
		expect( wrapper.text() ).toContain( 'wanda-edit-created' );
		wrapper.unmount();
	} );

	test( 'reports an updated page with the success message', async () => {
		const wrapper = await applyWithResponse(
			{ result: 'success', title: 'Some page', new: false, diffurl: '/w/diff' }
		);
		expect( wrapper.text() ).toContain( 'wanda-edit-success' );
		wrapper.unmount();
	} );
} );

describe( 'ChatApp - send button', () => {
	test( 'canSend needs text and an idle chat', async () => {
		const vm = factory().vm;
		expect( vm.canSend ).toBe( false );
		vm.inputText = '   ';
		expect( vm.canSend ).toBe( false );
		vm.inputText = 'Hello';
		expect( vm.canSend ).toBe( true );
		vm.loading = true;
		expect( vm.canSend ).toBe( false );
	} );
} );

describe( 'message image previews', () => {
	const images = [ { url: 'a.png', title: 'File:A.png' }, { url: 'b.png', title: 'File:B.png' } ];

	test.each( [ [ 'ChatApp', ChatApp ], [ 'FloatingChat', require( '../../resources/components/FloatingChat.vue' ) ] ] )(
		'%s shows them under the question and not under answers',
		async ( name, component ) => {
			const wrapper = mount( component );
			wrapper.vm.messages = [
				{ role: 'user', content: 'Q', images },
				{ role: 'bot', content: 'A', images }
			];
			await wrapper.vm.$nextTick();

			const previews = wrapper.findAll( '.user-wrapper .wanda-message-images .wanda-message-image' );
			expect( previews.map( ( img ) => img.attributes( 'src' ) ) ).toEqual( [ 'a.png', 'b.png' ] );
			expect( previews[ 0 ].attributes( 'alt' ) ).toBe( 'File:A.png' );
			expect( wrapper.find( '.bot-wrapper .wanda-message-image' ).exists() ).toBe( false );
		}
	);
} );
