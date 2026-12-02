<?php

namespace MediaWiki\Extension\Wanda\Tests\Unit;

use MediaWiki\Extension\Wanda\WandaEditHandler;
use MediaWiki\Extension\Wanda\WandaEditPlanner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pure contract tests for scope inference; no MediaWiki services or LLM required.
 * @covers \MediaWiki\Extension\Wanda\WandaEditPlanner
 * @group Wanda
 */
class WandaEditPlannerTest extends TestCase {

	private function planner(): WandaEditPlanner {
		// The handler is unused for scope inference; a stub avoids its constructor.
		return new WandaEditPlanner( $this->createMock( WandaEditHandler::class ) );
	}

	private function scope( string $instruction ): array {
		return $this->planner()->plan( $instruction, [ 'wiki' ], false )['scope'];
	}

	public function testSinglePageRequestUsesSingleScopeAndNoResearch(): void {
		$plan = $this->planner()->plan( 'Fix the typo', [ 'wiki' ], true );
		$this->assertSame( [ 'type' => 'single', 'query' => '' ], $plan['scope'] );
		$this->assertSame( '', $plan['researchQuery'] );
		$this->assertSame( [], $plan['sources'] );
	}

	public function testEmptyInstructionRejected(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'wanda-plan-empty' );
		$this->planner()->plan( '   ', [ 'wiki' ], false );
	}

	public function testNonWikiSourcesBecomeResearch(): void {
		$plan = $this->planner()->plan( 'Summarize sales', [ 'wiki', 'cargo' ], false );
		$this->assertSame( 'Summarize sales', $plan['researchQuery'] );
		$this->assertSame( [ 'cargo' ], $plan['sources'] );
	}

	/** @dataProvider provideReplacementInstructions */
	public function testFindReplaceSourceTermDrivesSearchScope( string $instruction, string $expected ): void {
		$this->assertSame( [ 'type' => 'search', 'query' => $expected ], $this->scope( $instruction ) );
	}

	public static function provideReplacementInstructions(): array {
		return [
			'misspelled all-the-occurrence filler stripped' => [
				'Replace all the occurence of Sanjay to Sanjai', 'Sanjay',
			],
			'quoted pair keeps the source token' => [
				"Change 'colour' to 'color' across the wiki", 'colour',
			],
			'bare change verb' => [ 'change colour to color', 'colour' ],
			'occurrences-of filler stripped' => [
				'Replace every occurrence of foo with bar', 'foo',
			],
			'multi-word source retained' => [
				"Change the value of John Smith to 555", 'John Smith',
			],
		];
	}

	public function testCategoryScopeWinsOverReplacementTerm(): void {
		$this->assertSame(
			[ 'type' => 'category', 'query' => 'Plants' ],
			$this->scope( 'Replace foo with bar in Category:Plants' )
		);
		$this->assertSame(
			[ 'type' => 'category', 'query' => 'Prime Ministers of India' ],
			$this->scope( 'Find pages in Category:Prime Ministers of India and add a See also section' )
		);
		$this->assertSame(
			[ 'type' => 'category', 'query' => 'Restaurants' ],
			$this->scope( 'In [[Category:Restaurants]] add [[Category:Dining]]' )
		);
	}

	/** @dataProvider provideSiteWideInstructions */
	public function testTermlessSiteWideRequestsEnumerateAllPages( string $instruction ): void {
		$this->assertSame( [ 'type' => 'allpages', 'query' => '' ], $this->scope( $instruction ) );
	}

	public static function provideSiteWideInstructions(): array {
		return [
			[ 'Add a cleanup notice to every page' ],
			[ 'Append a footer across the wiki' ],
			[ 'Add categories site-wide' ],
			[ 'across all pages in the wiki, add [[Category:Reviewed]] at the bottom' ],
			[ 'On all the articles in the whole wiki, add [[Category:Reviewed]]' ],
		];
	}

	public function testPlainInstructionFallsBackToSemanticScope(): void {
		$this->assertSame(
			[ 'type' => 'semantic', 'query' => 'Fix the spelling errors' ],
			$this->scope( 'Fix the spelling errors' )
		);
	}

	public function testTopicInstructionExtractsCleanTopicAndIgnoresWikitextCategoryTag(): void {
		$this->assertSame(
			[ 'type' => 'semantic', 'query' => 'football players' ],
			$this->scope( 'Find all pages about football players and add [[Category:Footballers]] at the bottom' )
		);
		$this->assertSame(
			[ 'type' => 'semantic', 'query' => 'presidents or prime ministers' ],
			$this->scope( 'Find pages about presidents or prime ministers and add a "== See also ==" section' )
		);
		$this->assertSame(
			[ 'type' => 'semantic', 'query' => 'computer pioneers or mathematicians' ],
			$this->scope( 'Update articles discussing computer pioneers or mathematicians to include a Legacy section' )
		);
		$this->assertSame(
			[ 'type' => 'semantic', 'query' => 'artificial intelligence models' ],
			$this->scope( 'Change all pages about artificial intelligence models by adding [[Category:AI]]' )
		);
	}

	public function testExtractsExplicitTargetPageFromNewPageInstruction(): void {
		$this->assertSame(
			'Thai restaurants in Sao Paulo',
			WandaEditPlanner::extractExplicitTargetPage(
				"Do a Google search to find five Thai restaurants in Sao Paulo, Brazil, "
				. "and make a bulleted list of their names, with each name as a link, "
				. "in a new page called 'Thai restaurants in Sao Paulo'"
			)
		);
		$this->assertSame(
			'Famous Bridges',
			WandaEditPlanner::extractExplicitTargetPage(
				'Create a new page named "Famous Bridges" with a table of suspension bridges'
			)
		);
		$this->assertSame(
			'',
			WandaEditPlanner::extractExplicitTargetPage( 'Find all pages about bridges and add a category' )
		);
		// Link mention ("link to a page called 'Chicago'") must NOT hijack a pre-filled or blank target
		$this->assertSame(
			'',
			WandaEditPlanner::extractExplicitTargetPage(
				"Add a See also link to a page called 'Chicago'",
				true
			)
		);
		$this->assertSame(
			'',
			WandaEditPlanner::extractExplicitTargetPage(
				"Add a See also link to a page called 'Chicago'",
				false
			)
		);
		// Existing-page phrasing matches when blank ($requireNew=false) but not when pre-filled ($requireNew=true)
		$this->assertSame(
			'Boston',
			WandaEditPlanner::extractExplicitTargetPage(
				"Update the mayor in the page called 'Boston'",
				false
			)
		);
		$this->assertSame(
			'',
			WandaEditPlanner::extractExplicitTargetPage(
				"Update the mayor in the page called 'Boston'",
				true
			)
		);
	}

	public function testExtractsHistoryNewPageTargetFromPriorChatTurns(): void {
		$history = [
			[ 'role' => 'user', 'content' => 'Who is the current mayor of Boston?' ],
			[
				'role' => 'assistant',
				'content' => 'Michelle Wu is an American lawyer serving as the Mayor of Boston. '
					. '### Early Life and Education She graduated from Harvard Law School.',
			],
		];

		// Blank target ($requireNew = false): both "create a page" and "create a new page" infer "Michelle Wu"
		$this->assertSame(
			'Michelle Wu',
			WandaEditPlanner::extractHistoryNewPageTarget( 'Create a page about her', $history, false )
		);
		$this->assertSame(
			'Michelle Wu',
			WandaEditPlanner::extractHistoryNewPageTarget(
				'Can you create a new page with this info',
				$history,
				false
			)
		);
		$this->assertSame(
			'Michelle Wu',
			WandaEditPlanner::extractHistoryNewPageTarget( 'Write an article about her', $history, false )
		);

		// Pre-filled target ($requireNew = true): only explicit "new page/article" overrides pre-filled page
		$this->assertSame(
			'Michelle Wu',
			WandaEditPlanner::extractHistoryNewPageTarget( 'Create a new page about her', $history, true )
		);
		$this->assertSame(
			'',
			WandaEditPlanner::extractHistoryNewPageTarget( 'Update this page with this info', $history, true )
		);

		// Unrelated instructions or empty history never invent targets
		$this->assertSame(
			'',
			WandaEditPlanner::extractHistoryNewPageTarget( 'Add a summary section to every page', $history, false )
		);
		$this->assertSame(
			'',
			WandaEditPlanner::extractHistoryNewPageTarget( 'Create a new page about her', [], false )
		);
	}
}
